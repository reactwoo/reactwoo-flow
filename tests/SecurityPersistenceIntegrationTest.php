<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-persistence.php';

/**
 * Integration tests against a disposable CI MySQL database only.
 * Never point RWF_SECURITY_TEST_DSN at a WordPress/customer database.
 */
final class SecurityPersistenceIntegrationTest extends TestCase {
	private $pdo;
	private $prefix;
	private $store;

	private function connect() {
		return new PDO( getenv( 'RWF_SECURITY_TEST_DSN' ), getenv( 'RWF_SECURITY_TEST_USER' ), getenv( 'RWF_SECURITY_TEST_PASSWORD' ), array(
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_EMULATE_PREPARES => false,
			PDO::ATTR_PERSISTENT => false,
		) );
	}

	protected function setUp(): void {
		if ( ! getenv( 'RWF_SECURITY_TEST_DSN' ) ) {
			$this->markTestSkipped( 'Disposable MySQL integration database not configured.' );
		}
		$this->pdo = $this->connect();
		// Deliberately restricted to the dedicated CI database.
		$this->assertSame( 'rwf_security_test', $this->pdo->query( 'SELECT DATABASE()' )->fetchColumn() );
		$this->prefix = 'qa_' . bin2hex( random_bytes( 6 ) ) . '_';
		foreach ( RWF_Security_Storage::schema( $this->prefix ) as $ddl ) {
			$this->pdo->exec( $ddl );
		}
		$this->store = RWF_Security_Persistence::open( $this->pdo, $this->prefix );
		$this->assertInstanceOf( RWF_Security_Persistence::class, $this->store );
	}

	protected function tearDown(): void {
		if ( $this->pdo && $this->prefix ) {
			if ( $this->pdo->inTransaction() ) {
				$this->pdo->rollBack();
			}
			foreach ( array( 'outbox', 'history', 'checkpoint' ) as $suffix ) {
				$this->pdo->exec( 'DROP TABLE IF EXISTS ' . $this->table( $suffix ) );
			}
		}
	}

	private function table( $suffix ) {
		return $this->prefix . 'rwf_sec_' . $suffix;
	}

	private function projection( $observed, $decision = 'open', $state = 'open' ) {
		return array(
			'accepted' => true,
			'decision' => $decision,
			'checkpoint' => array(
				'state' => $state,
				'lastObservedAt' => $observed,
				'validUntil' => 6000,
				'reviewRequired' => 'review' === $decision,
			),
		);
	}

	private function accept( $observed = 1000, $prior = null, $decision = 'open', $state = 'open', $portal = 'portal-a', $site = 42, $revision = 'evidence-1', $linked = null ) {
		return $this->store->accept( $portal, $site, 'finding-1', $this->projection( $observed, $decision, $state ), $revision, $prior, $linked, 5000 );
	}

	private function rows( $suffix ) {
		return $this->pdo->query( 'SELECT * FROM ' . $this->table( $suffix ) )->fetchAll( PDO::FETCH_ASSOC );
	}

	public function test_atomic_acceptance_replay_conflict_and_scope_isolation(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$this->assertSame( 'replay', $this->accept() );
		$this->assertSame( 'conflict', $this->accept( 1000, null, 'open', 'open', 'portal-a', 42, 'different' ) );
		$this->assertSame( 'stale', $this->accept( 999 ) );
		$this->assertSame( 'checkpoint_changed', $this->accept( 2000 ) );
		$this->assertCount( 1, $this->rows( 'history' ) );
		$this->assertCount( 1, $this->rows( 'outbox' ) );
		$this->assertSame( 'ensure_item', $this->rows( 'outbox' )[0]['action'] );
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'review' ) );
		$this->assertSame( 'accepted', $this->accept( 3000, 2000, 'resolve', 'resolved' ) );
		$this->assertSame( 'replay', $this->accept() );
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'open', 'open', 'portal-b', 42 ) );
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'open', 'open', 'portal-a', 43 ) );
		$this->assertCount( 3, $this->rows( 'checkpoint' ) );
		$this->assertCount( 5, $this->rows( 'history' ) );
		$this->assertCount( 5, $this->rows( 'outbox' ) );
		$actions = array_column( $this->rows( 'outbox' ), 'action' );
		$this->assertContains( 'record_review', $actions );
		$this->assertContains( 'record_verification', $actions );
	}

	public function test_link_snapshot_and_noop_action(): void {
		$this->assertSame( 'link_changed', $this->accept( 1000, null, 'open', 'open', 'portal-a', 42, 'evidence-1', array( 'id' => 123, 'status' => 'in_progress' ) ) );
		$this->assertCount( 0, $this->rows( 'checkpoint' ) );
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'ignore', 'unconfirmed' ) );
		$this->assertCount( 1, $this->rows( 'history' ) );
		$this->assertCount( 0, $this->rows( 'outbox' ) );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'checkpoint' ) . ' SET item_id=123' );
		$this->assertSame( 'link_changed', $this->accept( 2000, 1000 ) );
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'reopen', 'open', 'portal-a', 42, 'evidence-2', array( 'id' => 123, 'status' => 'closed' ) ) );
		$this->assertSame( 'request_triage', $this->rows( 'outbox' )[0]['action'] );
		$this->assertSame( 'needs_triage', $this->rows( 'outbox' )[0]['target_status'] );
	}

	public function test_rollback_at_every_write_and_reconnect_replay(): void {
		foreach ( array( array( 'checkpoint', 'INSERT' ), array( 'history', 'INSERT' ), array( 'checkpoint', 'UPDATE' ), array( 'outbox', 'INSERT' ) ) as $failure ) {
			$trigger = $this->prefix . 'fail_write';
			$this->pdo->exec( 'CREATE TRIGGER ' . $trigger . ' BEFORE ' . $failure[1] . ' ON ' . $this->table( $failure[0] ) . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test rollback'" );
			$this->assertSame( 'storage_error', $this->accept(), implode( ':', $failure ) );
			$this->assertSame( 'storage_unavailable', $this->accept() );
			$this->assertCount( 0, $this->rows( 'checkpoint' ) );
			$this->assertCount( 0, $this->rows( 'history' ) );
			$this->assertCount( 0, $this->rows( 'outbox' ) );
			$this->pdo->exec( 'DROP TRIGGER ' . $trigger );
			$this->store = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
			$this->assertInstanceOf( RWF_Security_Persistence::class, $this->store );
		}
		$this->assertSame( 'accepted', $this->accept() );
		$this->store = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
		$this->assertSame( 'replay', $this->accept() );
		$this->assertCount( 1, $this->rows( 'outbox' ) );
	}

	public function test_independent_session_must_reproject_if_watermark_changed(): void {
		$other = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
		$this->assertSame( 'accepted', $this->accept() );
		$this->assertSame( 'checkpoint_changed', $other->accept( 'portal-a', 42, 'finding-1', $this->projection( 2000, 'resolve', 'resolved' ), 'evidence-2', null, null, 5000 ) );
		$this->assertSame( 'accepted', $other->accept( 'portal-a', 42, 'finding-1', $this->projection( 2000, 'resolve', 'resolved' ), 'evidence-2', 1000, null, 5000 ) );
		$this->assertSame( 'checkpoint_changed', $this->accept( 3000, 1000, 'reopen' ) );
		$this->assertCount( 2, $this->rows( 'history' ) );
	}

	public function test_schema_and_existing_transaction_fail_closed(): void {
		$this->assertNull( RWF_Security_Persistence::open( $this->pdo, 'missing_' ) );
		$this->pdo->beginTransaction();
		$this->assertNull( RWF_Security_Persistence::open( $this->pdo, $this->prefix ) );
		$this->assertSame( 'storage_unavailable', $this->accept() );
		$this->assertTrue( $this->pdo->inTransaction() );
		$this->pdo->rollBack();
		$this->pdo->exec( 'ALTER TABLE ' . $this->table( 'history' ) . ' ENGINE=MyISAM' );
		$this->assertNull( RWF_Security_Persistence::open( $this->pdo, $this->prefix ) );
	}
}
