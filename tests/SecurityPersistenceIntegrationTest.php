<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-persistence.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-flow-intake.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-api-event.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-delivery-ingress.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-fenced-event.php';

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
			foreach ( array( 'authority_site', 'authority_installation', 'authority_portal', 'nonce', 'reconciliation', 'outbox', 'history', 'checkpoint' ) as $suffix ) {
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
				'validUntil' => 60000,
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


	private function api_scope( $site = 42 ) {
		return array( 'portal_id' => '3f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c', 'site_id' => $site, 'customer_user_id' => 9, 'subscription_id' => 17 );
	}

	private function api_wire( $revision = 1, $observed = 1000, $previous = null, $site = 42, $decision = 'open' ) {
		$scope = $this->api_scope( $site );
		$finding = 'wp.admin_https_policy';
		return json_encode( array(
			'schema' => RWF_Security_API_Event::SCHEMA,
			'event_id' => hash( 'sha256', implode( '|', array( RWF_Security_API_Event::SCHEMA, $scope['portal_id'], $site, $finding, $revision ) ) ),
			'installation_id' => $scope['portal_id'],
			'portal_site_id' => $site,
			'finding_id' => $finding,
			'finding_revision' => $revision,
			'previous_revision' => $revision - 1,
			'expected_observed_at_ms' => $previous,
			'source_revision' => 'native-policy.v1.1',
			'projection' => $this->projection( $observed, $decision ),
		), JSON_UNESCAPED_SLASHES );
	}


	private function authority_fixture() {
		foreach ( RWF_Security_Authority_Fence::schema( $this->prefix ) as $ddl ) {
			$this->pdo->exec( $ddl );
		}
		$scope = $this->api_scope();
		$scope['credential_generation'] = str_repeat( 'a', 32 );
		$stamp = array( 'schema' => RWF_Security_Authority_Fence::SCHEMA, 'installation_id' => $scope['portal_id'],
			'portal_site_id' => 42, 'tenant_id' => 9, 'subscription_id' => 17, 'site_epoch' => 8,
			'portal_epoch' => 3, 'portal_paused' => false, 'credential_generation' => $scope['credential_generation'],
			'security_enabled' => true, 'writes_allowed' => true, 'reasons' => array() );
		$this->pdo->exec( 'INSERT INTO ' . $this->table( 'authority_portal' ) . ' VALUES (1,3,0,1)' );
		$stmt = $this->pdo->prepare( 'INSERT INTO ' . $this->table( 'authority_installation' ) . ' VALUES (?,?,1)' );
		$stmt->execute( array( $scope['portal_id'], $scope['credential_generation'] ) );
		$stmt = $this->pdo->prepare( 'INSERT INTO ' . $this->table( 'authority_site' ) . ' VALUES (42,?,9,17,8,3,?,1,1)' );
		$stmt->execute( array( $scope['portal_id'], $scope['credential_generation'] ) );
		return array( $scope, $stamp );
	}

	private function authority_wire( $stamp, $inner = null ) {
		return json_encode( array( 'schema' => RWF_Security_Fenced_Event::SCHEMA, 'event' => $inner ?? $this->api_wire(), 'authority' => $stamp ), JSON_UNESCAPED_SLASHES );
	}

	private function fenced( $wire, $scope ) {
		return RWF_Security_Fenced_Event::accept_authenticated( $this->store, $wire, $scope, null, 5000 );
	}

	public function test_authority_fence_accept_replay_then_revoke_and_regrant(): void {
		list( $scope, $stamp ) = $this->authority_fixture();
		$wire = $this->authority_wire( $stamp );
		$this->assertSame( array( 'result' => 'accepted' ), $this->fenced( $wire, $scope ) );
		$this->assertSame( array( 'result' => 'replay' ), $this->fenced( $wire, $scope ) );
		$this->assertSame( hash( 'sha256', $this->api_wire() ), $this->rows( 'history' )[0]['payload_digest'], 'replay identity is the inner event digest (RW-AUTH-2027-01-01-01 A)' );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET writes_allowed=0,site_epoch=9' );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $wire, $scope ) );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET writes_allowed=1,site_epoch=10' );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $wire, $scope ) );
		$this->assertCount( 1, $this->rows( 'history' ) );
		$this->assertCount( 1, $this->rows( 'checkpoint' ) );
		$this->assertCount( 1, $this->rows( 'outbox' ) );
	}

	public function test_authority_fence_refuses_stale_and_malformed_before_writes(): void {
		list( $scope, $stamp ) = $this->authority_fixture();
		foreach ( array( 'portal_site_id' => 43, 'tenant_id' => 10, 'subscription_id' => 18, 'site_epoch' => '8', 'portal_epoch' => 0,
			'credential_generation' => str_repeat( 'b', 32 ), 'portal_paused' => true, 'security_enabled' => false, 'writes_allowed' => false,
			'reasons' => array( 'authority_transition' ), 'extra' => 1 ) as $field => $bad ) {
			$changed = $stamp;
			$changed[ $field ] = $bad;
			$this->assertSame( array( 'result' => 'invalid' ), $this->fenced( $this->authority_wire( $changed ), $scope ), $field );
		}
		$missing = $stamp;
		unset( $missing['site_epoch'] );
		$this->assertSame( array( 'result' => 'invalid' ), $this->fenced( $this->authority_wire( $missing ), $scope ) );
		$this->assertSame( array( 'result' => 'invalid' ), $this->fenced( $this->authority_wire( $stamp, $this->api_wire( 1, 1000, null, 43 ) ), $scope ) );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_portal' ) . ' SET paused=1,portal_epoch=4' );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $this->authority_wire( $stamp ), $scope ) );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_portal' ) . ' SET paused=0,portal_epoch=5' );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $this->authority_wire( $stamp ), $scope ) );
		$stamp['portal_epoch'] = 5; // Grant row has not been republished after resume.
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $this->authority_wire( $stamp ), $scope ) );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET portal_epoch=5' );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_installation' ) . " SET enabled=0" );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $this->authority_wire( $stamp ), $scope ) );
		$this->assertCount( 0, $this->rows( 'history' ) );
		$this->assertCount( 0, $this->rows( 'checkpoint' ) );
		$this->assertCount( 0, $this->rows( 'outbox' ) );
	}

	public function test_authority_fence_missing_schema_and_storage_fails_closed(): void {
		$scope = $this->api_scope();
		$scope['credential_generation'] = str_repeat( 'a', 32 );
		list( $scope, $stamp ) = $this->authority_fixture();
		$this->pdo->exec( 'DROP TABLE ' . $this->table( 'authority_installation' ) );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $this->authority_wire( $stamp ), $scope ) );
		$this->assertCount( 0, $this->rows( 'history' ) );
		$this->assertCount( 0, $this->rows( 'checkpoint' ) );
		$this->assertCount( 0, $this->rows( 'outbox' ) );
	}

	public function test_authority_fence_holds_provider_rows_until_transaction_end(): void {
		list( $scope, $stamp ) = $this->authority_fixture();
		$writer = $this->connect();
		$writer->exec( 'SET SESSION innodb_lock_wait_timeout=1' );
		$this->pdo->beginTransaction();
		try {
			$this->assertTrue( RWF_Security_Authority_Fence::lock_and_match( $this->pdo, $this->prefix, $stamp, $scope ) );
			foreach ( array( 'authority_portal' => 'ready=0', 'authority_installation' => 'enabled=0', 'authority_site' => 'writes_allowed=0' ) as $suffix => $update ) {
				try {
					$writer->exec( 'UPDATE ' . $this->table( $suffix ) . ' SET ' . $update );
					$this->fail( 'Provider mutation must wait for admission lock: ' . $suffix );
				} catch ( PDOException $e ) {
					$this->assertSame( 1205, (int) $e->errorInfo[1] );
				}
			}
		} finally {
			$this->pdo->rollBack();
		}
		$writer->exec( 'UPDATE ' . $this->table( 'authority_portal' ) . ' SET ready=0' );
		$this->assertSame( array( 'result' => 'authority_denied' ), $this->fenced( $this->authority_wire( $stamp ), $scope ) );
		$this->assertCount( 0, $this->rows( 'history' ) );
		$this->assertCount( 0, $this->rows( 'checkpoint' ) );
		$this->assertCount( 0, $this->rows( 'outbox' ) );
	}

	public function test_delivery_nonce_claim_is_durable_unique_and_scoped(): void {
		$proof = array( 'installation_id' => $this->api_scope()['portal_id'], 'nonce' => str_repeat( 'a', 32 ) );
		$this->assertNull( RWF_Security_Delivery_Nonces::open( $this->pdo, $this->prefix ) );
		$this->pdo->exec( RWF_Security_Delivery_Nonces::schema( $this->prefix ) );
		$first = RWF_Security_Delivery_Nonces::open( $this->pdo, $this->prefix );
		$other = RWF_Security_Delivery_Nonces::open( $this->connect(), $this->prefix );
		$this->assertInstanceOf( RWF_Security_Delivery_Nonces::class, $first );
		$this->assertInstanceOf( RWF_Security_Delivery_Nonces::class, $other );
		$this->assertSame( 'claimed', $first->claim( $proof ) );
		$this->assertSame( 'replayed', $other->claim( $proof ) );
		$seconds = $this->pdo->query( 'SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) FROM ' . $this->table( 'nonce' ) )->fetchColumn();
		$this->assertGreaterThanOrEqual( 66, (int) $seconds );
		$this->assertSame( 'claimed', $other->claim( array_merge( $proof, array( 'installation_id' => '4f2b6c1e-9a4d-4e2b-8c7a-1d2e3f4a5b6c' ) ) ) );
		$this->assertSame( 'claimed', $first->claim( array_merge( $proof, array( 'nonce' => str_repeat( 'b', 32 ) ) ) ) );
		$this->assertSame( 'invalid', $first->claim( array_merge( $proof, array( 'nonce' => str_repeat( 'A', 32 ) ) ) ) );
		$this->assertCount( 3, $this->rows( 'nonce' ) );
		$this->pdo->beginTransaction();
		$this->assertSame( 'unavailable', $first->claim( array_merge( $proof, array( 'nonce' => str_repeat( 'c', 32 ) ) ) ) );
		$this->pdo->rollBack();
		$this->assertSame( 'replayed', $first->claim( $proof ) );
		$this->pdo->exec( 'DROP TABLE ' . $this->table( 'nonce' ) );
		$this->assertSame( 'unavailable', $other->claim( $proof ) );
		$this->assertSame( 'unavailable', $other->claim( $proof ) );
	}

	public function test_delivery_nonce_store_refuses_nonunique_or_invalid_schema(): void {
		$ddl = RWF_Security_Delivery_Nonces::schema( $this->prefix );
		$this->pdo->exec( str_replace( 'PRIMARY KEY (installation_id,nonce)', 'KEY no_unique (installation_id,nonce)', $ddl ) );
		$this->assertNull( RWF_Security_Delivery_Nonces::open( $this->pdo, $this->prefix ) );
		$this->assertNull( RWF_Security_Delivery_Nonces::schema( 'bad-prefix!' ) );
	}

	public function test_delivery_ingress_authenticates_before_claim_and_never_commits_event(): void {
		$this->pdo->exec( RWF_Security_Delivery_Nonces::schema( $this->prefix ) );
		$nonce_store = RWF_Security_Delivery_Nonces::open( $this->pdo, $this->prefix );
		$this->assertInstanceOf( RWF_Security_Delivery_Nonces::class, $nonce_store );
		$wire = $this->api_wire();
		$portal = $this->api_scope()['portal_id'];
		$nonce = str_repeat( 'b', 32 );
		$ts = '1798617600';
		$key = str_repeat( chr( 0x42 ), 32 ); // public fixture
		$route = RWF_Security_Delivery_Auth::ROUTE;
		$headers = array( 'X-RW-Flow-Installation', $portal, 'X-RW-Flow-Timestamp', $ts, 'X-RW-Flow-Nonce', $nonce,
			'X-RW-Flow-Signature', hash_hmac( 'sha256', implode( '|', array( RWF_Security_Delivery_Auth::REQUEST_DOMAIN,
				'POST', $route, $portal, $ts, $nonce, hash( 'sha256', $wire ) ) ), $key ) );
		$resolve = function ( $id ) use ( $portal, $key ) { return $id === $portal ? $key : null; };
		$attempt = function ( $tls, $body, $h ) use ( $nonce_store, $route, $resolve ) {
			return RWF_Security_Delivery_Ingress::verify_and_claim( $nonce_store, $tls, 'POST', $route, $body, $h, 1798617600000, $resolve );
		};
		$this->assertSame( array( 'result' => 'invalid' ), $attempt( false, $wire, $headers ) );
		$this->assertSame( array( 'result' => 'invalid' ), $attempt( true, $wire . ' ', $headers ) );
		$this->assertSame( array( 'result' => 'invalid' ), $attempt( true, $wire, array_merge( $headers, array( 'x-rw-flow-nonce', $nonce ) ) ) );
		$this->assertSame( array( 'result' => 'invalid' ), $attempt( true, $wire, array_merge( $headers, array( 'X-Filler', str_repeat( 'x', 8192 ) ) ) ) );
		$this->assertCount( 0, $this->rows( 'nonce' ) );
		$verified = $attempt( true, $wire, $headers );
		$this->assertSame( 'claimed', $verified['result'] );
		$this->assertSame( hash( 'sha256', $wire ), $verified['proof']['payload_sha256'] );
		$this->assertArrayNotHasKey( 'key', $verified['proof'] );
		$this->assertSame( array( 'result' => 'replayed' ), $attempt( true, $wire, $headers ) );
		$this->assertCount( 1, $this->rows( 'nonce' ) );
		$this->assertCount( 0, $this->rows( 'history' ) );
		$this->assertCount( 0, $this->rows( 'checkpoint' ) );
		$this->assertCount( 0, $this->rows( 'outbox' ) );
	}

	public function test_api_wire_ack_exact_replay_expired_and_revision_order(): void {
		$wire = $this->api_wire();
		$scope = $this->api_scope();
		$first = RWF_Security_API_Event::accept( $this->store, $wire, $scope, null, 5000 );
		$this->assertSame( 'accepted', $first['result'] );
		$this->assertSame( array(
			'schema' => RWF_Security_API_Event::ACK_SCHEMA,
			'event_id' => RWF_Security_API_Event::parse( $wire )['event_id'],
			'payload_sha256' => hash( 'sha256', $wire ),
			'outcome' => 'accepted',
		), $first['ack'] );
		$replay = RWF_Security_API_Event::accept( $this->store, $wire, $scope, null, 60001 );
		$this->assertSame( array_merge( $first['ack'], array( 'outcome' => 'replay' ) ), $replay['ack'] );
		$this->assertSame( 'checkpoint_changed', RWF_Security_API_Event::accept( $this->store, $this->api_wire( 3, 3000, 1000 ), $scope, null, 5000 )['result'] );
		$this->assertSame( 'expired_evidence', RWF_Security_API_Event::accept( $this->store, $this->api_wire( 2, 2000, 1000 ), $scope, null, 60001 )['result'] );
		$this->assertSame( 'conflict', RWF_Security_API_Event::accept( $this->store, $this->api_wire( 1, 1000, null, 42, 'review' ), $scope, null, 5000 )['result'] );
		$this->assertSame( 'scope_mismatch', RWF_Security_API_Event::accept( $this->store, $wire, $this->api_scope( 43 ), null, 5000 )['result'] );
		$this->assertCount( 1, $this->rows( 'history' ) );
		$this->assertCount( 1, $this->rows( 'outbox' ) );
		$this->assertSame( 'ensure_item', $this->rows( 'outbox' )[0]['action'] );
		$this->assertSame( 'accepted', RWF_Security_API_Event::accept( $this->store, $this->api_wire( 2, 2000, 1000, 42, 'review' ), $scope, null, 5000 )['result'] );
		$this->assertSame( 'accepted', RWF_Security_API_Event::accept( $this->store, $this->api_wire( 1, 1000, null, 43 ), $this->api_scope( 43 ), null, 5000 )['result'] );
		$this->assertCount( 3, $this->rows( 'history' ) );
		$this->assertCount( 2, $this->rows( 'checkpoint' ) );
		$this->assertCount( 3, $this->rows( 'outbox' ) );
	}

	public function test_api_wire_no_ack_on_rollback_and_exact_retry_after_reconnect(): void {
		$wire = $this->api_wire();
		$trigger = $this->prefix . 'fail_api_write';
		$this->pdo->exec( 'CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . $this->table( 'outbox' ) . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test rollback'" );
		$this->assertSame( array( 'result' => 'storage_error' ), RWF_Security_API_Event::accept( $this->store, $wire, $this->api_scope(), null, 5000 ) );
		$this->assertCount( 0, $this->rows( 'history' ) );
		$this->assertCount( 0, $this->rows( 'checkpoint' ) );
		$this->pdo->exec( 'DROP TRIGGER ' . $trigger );
		$this->store = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
		$this->assertSame( 'accepted', RWF_Security_API_Event::accept( $this->store, $wire, $this->api_scope(), null, 5000 )['result'] );
		$this->assertSame( 'replay', RWF_Security_API_Event::accept( $this->store, $wire, $this->api_scope(), null, 5000 )['result'] );
		$this->assertCount( 1, $this->rows( 'outbox' ) );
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

	private function claim( $now = 5000, $lease = 1000, $portal = 'portal-a', $site = 42 ) {
		return $this->store->claim_delivery( $portal, $site, 'finding-1', $now, $lease );
	}

	private function begin( $claim, $now = 5001, $portal = 'portal-a', $site = 42 ) {
		return $this->store->begin_delivery( $portal, $site, 'finding-1', $claim['id'], $claim['token'], $now );
	}

	private function finish( $claim, $now = 5002, $outcome = 'completed', $item = 123 ) {
		return $this->store->finish_delivery( 'portal-a', 42, 'finding-1', $claim['id'], $claim['token'], $now, $outcome, $item );
	}

	public function test_delivery_claim_fencing_scope_and_atomic_link(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$this->assertSame( 'not_found', $this->claim( 5000, 1000, 'portal-b' )['result'] );
		$this->assertSame( 'not_found', $this->claim( 5000, 1000, 'portal-a', 43 )['result'] );
		$claim = $this->claim();
		$this->assertSame( 'claimed', $claim['result'] );
		$this->assertSame( 'ensure_item', $claim['action'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $claim['token'] );
		$other = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
		$this->assertSame( 'busy', $other->claim_delivery( 'portal-a', 42, 'finding-1', 5001, 1000 )['result'] );
		$this->assertSame( 'not_owner', $this->finish( $claim )['result'] );
		$this->assertSame( 'not_found', $this->begin( $claim, 5001, 'portal-b' )['result'] );
		$wrong = $claim;
		$wrong['token'] = str_repeat( 'a', 64 ) === $claim['token'] ? str_repeat( 'b', 64 ) : str_repeat( 'a', 64 );
		$this->assertSame( 'not_owner', $this->begin( $wrong )['result'] );
		$this->assertSame( 'executing', $this->begin( $claim )['result'] );
		$this->assertSame( 'not_owner', $this->begin( $claim )['result'] );
		$this->assertSame( 'completed', $this->finish( $claim )['result'] );
		$this->assertSame( '123', (string) $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertNull( $this->rows( 'outbox' )[0]['lease_token'] );
		$this->assertSame( 'not_owner', $this->finish( $claim )['result'] );
		$this->assertSame( 'empty', $this->claim()['result'] );
	}

	public function test_pre_execution_crash_can_reclaim_but_old_token_is_fenced(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$first = $this->claim();
		$this->assertSame( 'expired', $this->begin( $first, 6000 )['result'] );
		$second = $this->claim( 6000 );
		$this->assertSame( 'claimed', $second['result'] );
		$this->assertNotSame( $first['token'], $second['token'] );
		$this->assertSame( 'not_owner', $this->begin( $first, 6001 )['result'] );
		$this->assertSame( 'executing', $this->begin( $second, 6001 )['result'] );
		$this->assertSame( 'completed', $this->finish( $second, 6002 )['result'] );
		$this->assertSame( '2', (string) $this->rows( 'outbox' )[0]['attempts'] );
	}

	public function test_crash_after_execution_fence_is_quarantined_not_retried(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$claim = $this->claim();
		$this->assertSame( 'executing', $this->begin( $claim )['result'] );
		$this->assertSame( 'reconcile', $this->claim( 6000 )['result'] );
		$this->assertSame( 'not_owner', $this->finish( $claim, 6001 )['result'] );
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'resolve', 'resolved' ) );
		$this->assertSame( 'reconcile', $this->claim( 6002 )['result'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertCount( 2, $this->rows( 'outbox' ) );
	}

	public function test_supersession_and_expiry_block_execution(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$claim = $this->claim();
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'review' ) );
		$this->assertSame( 'reconcile', $this->begin( $claim )['result'] );
		$this->assertSame( 'reconcile', $this->claim()['result'] );
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'open', 'open', 'portal-b' ) );
		$this->assertSame( 'reconcile', $this->claim( 60000, 1000, 'portal-b' )['result'] );
	}

	public function test_superseded_execution_and_missing_item_acknowledgement_are_quarantined(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$claim = $this->claim();
		$this->assertSame( 'executing', $this->begin( $claim )['result'] );
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'resolve', 'resolved' ) );
		$this->assertSame( 'reconcile', $this->finish( $claim )['result'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'open', 'open', 'portal-b' ) );
		$other = $this->claim( 5000, 1000, 'portal-b' );
		$this->assertSame( 'executing', $this->begin( $other, 5001, 'portal-b' )['result'] );
		$this->assertSame( 'reconcile', $this->store->finish_delivery( 'portal-b', 42, 'finding-1', $other['id'], $other['token'], 5002, 'completed' )['result'] );
	}

	public function test_retry_limit_and_ambiguous_outcome(): void {
		$this->assertSame( 'accepted', $this->accept() );
		foreach ( array( 5000, 6000, 7000 ) as $now ) {
			$this->assertSame( 'claimed', $this->claim( $now )['result'] );
		}
		$this->assertSame( 'reconcile', $this->claim( 8000 )['result'] );
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'review', 'open', 'portal-b' ) );
		$claim = $this->claim( 5000, 1000, 'portal-b' );
		$this->assertSame( 'executing', $this->begin( $claim, 5001, 'portal-b' )['result'] );
		$this->assertSame( 'reconcile', $this->store->finish_delivery( 'portal-b', 42, 'finding-1', $claim['id'], $claim['token'], 5002, 'uncertain' )['result'] );
	}

	public function test_delivery_ack_rollback_does_not_link_item(): void {
		$this->assertSame( 'accepted', $this->accept() );
		$claim = $this->claim();
		$this->assertSame( 'executing', $this->begin( $claim )['result'] );
		$trigger = $this->prefix . 'fail_ack';
		$this->pdo->exec( 'CREATE TRIGGER ' . $trigger . ' BEFORE UPDATE ON ' . $this->table( 'outbox' ) . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test rollback'" );
		$this->assertSame( 'storage_error', $this->finish( $claim )['result'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertSame( 'executing', $this->rows( 'outbox' )[0]['delivery_state'] );
		$this->pdo->exec( 'DROP TRIGGER ' . $trigger );
		$this->store = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
		$this->assertSame( 'reconcile', $this->claim( 6000 )['result'] );
	}

	public function test_verification_can_only_acknowledge_evidence_not_close_work(): void {
		$this->assertSame( 'accepted', $this->accept( 1000, null, 'resolve', 'resolved' ) );
		$claim = $this->claim();
		$this->assertSame( 'record_verification', $claim['action'] );
		$this->assertNull( $claim['target_status'] );
		$this->assertSame( 'executing', $this->begin( $claim )['result'] );
		$this->assertSame( 'completed', $this->finish( $claim, 5002, 'completed', null )['result'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
	}

	private function hold( $now = 5003, $portal = 'portal-a', $site = 42 ) {
		return $this->store->reconciliation_hold( $portal, $site, 'finding-1', $now );
	}

	private function review( $hold, $decision, $id = 'review-1', $verified = null ) {
		return array(
			'review_id' => $id,
			'actor_id' => 'operator-1',
			'evidence_ref' => 'verification-1',
			'hold_version' => $hold['hold_version'],
			'checkpoint_revision' => $hold['checkpoint_revision'],
			'expected_item_id' => $hold['item_id'],
			'worker_stopped' => true,
			'decision' => $decision,
			'verified_item_id' => $verified,
		);
	}

	private function reconcile( $hold, $review, $now = 5004, $portal = 'portal-a', $site = 42 ) {
		return $this->store->reconcile_delivery( $portal, $site, 'finding-1', $hold['id'], $review, $now );
	}

	private function uncertain_hold() {
		$this->assertSame( 'accepted', $this->accept() );
		$claim = $this->claim();
		$this->assertSame( 'executing', $this->begin( $claim )['result'] );
		$this->assertSame( 'reconcile', $this->finish( $claim, 5002, 'uncertain', null )['result'] );
		$hold = $this->hold();
		$this->assertSame( 'uncertain_effect', $hold['hold_reason'] );
		$this->assertSame( 1, $hold['hold_version'] );
		$this->assertArrayNotHasKey( 'lease_token', $hold );
		return $hold;
	}

	public function test_review_scope_attestation_and_confirmed_effect_audit(): void {
		$hold = $this->uncertain_hold();
		$review = $this->review( $hold, 'confirm_effect', 'review-1', 123 );
		$this->assertSame( 'not_found', $this->reconcile( $hold, $review, 5004, 'portal-b' )['result'] );
		$this->assertSame( 'not_found', $this->hold( 5004, 'portal-a', 43 )['result'] );
		$invalid = $review;
		$invalid['worker_stopped'] = false;
		$this->assertSame( 'invalid', $this->reconcile( $hold, $invalid )['result'] );
		$invalid = $review;
		$invalid['evidence_ref'] = "raw evidence\nsecret";
		$this->assertSame( 'invalid', $this->reconcile( $hold, $invalid )['result'] );
		$this->assertSame( 'manual_review_required', $this->reconcile( $hold, $this->review( $hold, 'confirm_effect' ) )['result'] );
		$this->assertCount( 0, $this->rows( 'reconciliation' ) );
		$this->assertSame( 'reconciled', $this->reconcile( $hold, $review )['result'] );
		$this->assertSame( 'review_replay', $this->reconcile( $hold, $review, 5005 )['result'] );
		$conflict = $review;
		$conflict['verified_item_id'] = 456;
		$this->assertSame( 'review_conflict', $this->reconcile( $hold, $conflict )['result'] );
		$this->assertSame( '123', (string) $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertSame( 'completed', $this->rows( 'outbox' )[0]['delivery_state'] );
		$audit = $this->rows( 'reconciliation' );
		$this->assertCount( 1, $audit );
		$this->assertSame( 'operator-1', $audit[0]['actor_id'] );
		$this->assertSame( 'verification-1', $audit[0]['evidence_ref'] );
		$this->assertSame( 'uncertain_effect', $audit[0]['hold_reason'] );
		$this->assertSame( '123', (string) $audit[0]['verified_item_id'] );
	}

	public function test_retry_requires_fresh_evidence_and_newer_hold_fences_old_reviews(): void {
		$hold = $this->uncertain_hold();
		$review = $this->review( $hold, 'retry_absent' );
		$this->assertSame( 'manual_review_required', $this->reconcile( $hold, $review, 60000 )['result'] );
		$this->assertSame( 'requeued', $this->reconcile( $hold, $review )['result'] );
		$this->assertSame( '0', (string) $this->rows( 'outbox' )[0]['attempts'] );
		$claim = $this->claim( 5004 );
		$this->assertSame( 'executing', $this->begin( $claim, 5005 )['result'] );
		$this->assertSame( 'reconcile', $this->finish( $claim, 5006, 'uncertain', null )['result'] );
		$second = $this->hold( 5007 );
		$this->assertSame( 2, $second['hold_version'] );
		$this->assertSame( 'review_replay', $this->reconcile( $hold, $review, 5008 )['result'] );
		$review['review_id'] = 'different-old-review';
		$this->assertSame( 'hold_changed', $this->reconcile( $hold, $review, 5008 )['result'] );
		$this->assertSame( 'requeued', $this->reconcile( $second, $this->review( $second, 'retry_absent', 'review-2' ), 5008 )['result'] );
		$this->assertCount( 2, $this->rows( 'reconciliation' ) );
	}

	public function test_changed_checkpoint_requires_fresh_review_and_safe_retirement(): void {
		$hold = $this->uncertain_hold();
		$review = $this->review( $hold, 'retire_superseded' );
		$this->assertSame( 'manual_review_required', $this->reconcile( $hold, $review )['result'] );
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'resolve', 'resolved' ) );
		$this->assertSame( 'checkpoint_changed', $this->reconcile( $hold, $review )['result'] );
		$current = $this->hold();
		$this->assertSame( 2, $current['checkpoint_revision'] );
		$this->assertSame( 'manual_review_required', $this->reconcile( $current, $this->review( $current, 'retry_absent' ) )['result'] );
		$this->assertSame( 'reconciled', $this->reconcile( $current, $this->review( $current, 'retire_superseded' ) )['result'] );
		$this->assertSame( 'record_verification', $this->claim( 5004 )['action'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
	}

	public function test_open_unlinked_finding_cannot_lose_ensure_action_on_retirement(): void {
		$this->uncertain_hold();
		$this->assertSame( 'accepted', $this->accept( 2000, 1000, 'review', 'open' ) );
		$hold = $this->hold();
		$this->assertSame( 'manual_review_required', $this->reconcile( $hold, $this->review( $hold, 'retire_superseded' ) )['result'] );
		$this->assertSame( 'accepted', $this->accept( 3000, 2000, 'retain', 'open' ) );
		$hold = $this->hold();
		$this->assertSame( 'reconciled', $this->reconcile( $hold, $this->review( $hold, 'retire_superseded' ) )['result'] );
		$this->assertCount( 1, $this->rows( 'reconciliation' ) );
		// Old review action still needs reconciliation; the current ensure
		// action remains durable and is not erased or executed prematurely.
		$this->assertSame( 'reconcile', $this->claim( 5004 )['result'] );
		$this->assertCount( 3, $this->rows( 'outbox' ) );
	}

	public function test_mismatched_verified_link_cannot_replace_current_item(): void {
		$hold = $this->uncertain_hold();
		$this->pdo->exec( 'UPDATE ' . $this->table( 'checkpoint' ) . ' SET item_id=123' );
		$this->assertSame( 'checkpoint_changed', $this->reconcile( $hold, $this->review( $hold, 'confirm_effect', 'review-1', 456 ) )['result'] );
		$hold = $this->hold();
		$this->assertSame( 'manual_review_required', $this->reconcile( $hold, $this->review( $hold, 'confirm_effect', 'review-1', 456 ) )['result'] );
		$this->assertSame( '123', (string) $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertCount( 0, $this->rows( 'reconciliation' ) );
		$this->assertSame( 'reconciled', $this->reconcile( $hold, $this->review( $hold, 'confirm_effect', 'review-1', 123 ) )['result'] );
	}

	public function test_audit_and_link_rollback_as_one_transaction(): void {
		$hold = $this->uncertain_hold();
		$review = $this->review( $hold, 'confirm_effect', 'review-1', 123 );
		$trigger = $this->prefix . 'fail_review';
		$this->pdo->exec( 'CREATE TRIGGER ' . $trigger . ' BEFORE UPDATE ON ' . $this->table( 'outbox' ) . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test rollback'" );
		$this->assertSame( 'storage_error', $this->reconcile( $hold, $review )['result'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertCount( 0, $this->rows( 'reconciliation' ) );
		$this->assertSame( 'reconcile', $this->rows( 'outbox' )[0]['delivery_state'] );
		$this->pdo->exec( 'DROP TRIGGER ' . $trigger );
		$this->store = RWF_Security_Persistence::open( $this->connect(), $this->prefix );
		$this->assertSame( 'reconciled', $this->reconcile( $hold, $review )['result'] );
		$this->assertCount( 1, $this->rows( 'reconciliation' ) );
	}

	public function test_old_draft_schema_is_not_accepted_for_reconciliation(): void {
		$this->pdo->exec( 'ALTER TABLE ' . $this->table( 'outbox' ) . ' DROP COLUMN hold_reason' );
		$this->assertNull( RWF_Security_Persistence::open( $this->pdo, $this->prefix ) );
	}

	private function control_scope() {
		$GLOBALS['rwf_test_post_meta'] = array();
		$GLOBALS['rwf_test_posts'] = array();
		$GLOBALS['rwf_test_options'] = array();
		$GLOBALS['rwf_test_insert_fail'] = false;
		$GLOBALS['rwf_test_mail'] = array();
		$GLOBALS['rwf_test_actions'] = array();
		$GLOBALS['rwf_test_filters'] = array();
		return array( 'portal_id' => 'portal-a', 'site_id' => 42, 'customer_user_id' => 9, 'subscription_id' => 17 );
	}
	private function control_claim( $finding = 'wp.debug_display_policy' ) {
		$this->assertSame( 'accepted', $this->store->accept( 'portal-a', 42, $finding, $this->projection( 1000 ), 'control-1', null, null, 5000 ) );
		$claim = $this->store->claim_delivery( 'portal-a', 42, $finding, 5000, 1000 );
		$this->assertSame( 'claimed', $claim['result'] );
		return $claim;
	}
	public function test_control_adapter_uses_existing_intake_and_acks_once(): void {
		$scope = $this->control_scope();
		$finding = 'wp.debug_display_policy';
		$claim = $this->control_claim();
		$clock = static function () { return 5001; };
		$this->assertSame( 'completed', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, $finding, $claim, $clock )['result'] );
		$this->assertCount( 1, $GLOBALS['rwf_test_posts'] );
		$this->assertCount( 0, $GLOBALS['rwf_test_mail'] );
		$item = (int) $this->rows( 'checkpoint' )[0]['item_id'];
		$this->assertSame( 'needs_triage', RWF_CPT::get_meta( $item, 'status' ) );
		$this->assertSame( 'low', RWF_CPT::get_meta( $item, 'priority' ) );
		$this->assertSame( '42', RWF_CPT::get_meta( $item, 'managed_site_id' ) );
		$this->assertSame( '9', RWF_CPT::get_meta( $item, 'customer_user_id' ) );
		$this->assertSame( 'completed', $this->rows( 'outbox' )[0]['delivery_state'] );
		$this->assertSame( 'not_owner', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, $finding, $claim, $clock )['result'] );
		$this->assertCount( 1, $GLOBALS['rwf_test_posts'] );
	}

	public function test_control_adapter_adopts_exact_existing_item_and_rejects_terminal_item(): void {
		$scope = $this->control_scope();
		$finding = 'wp.debug_display_policy';
		$item = RWF_Intake::create_item( RWF_Security_Flow_Intake::control_args( $scope, $finding ) )['item_id'];
		$claim = $this->control_claim();
		$clock = static function () { return 5001; };
		$this->assertSame( 'completed', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, $finding, $claim, $clock )['result'] );
		$this->assertSame( (string) $item, (string) $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertCount( 1, $GLOBALS['rwf_test_posts'] );
		$second = 'wp.file_edit_policy';
		$closed = RWF_Intake::create_item( RWF_Security_Flow_Intake::control_args( $scope, $second ) )['item_id'];
		RWF_CPT::update_meta( $closed, 'status', 'closed' );
		$claim = $this->control_claim( $second );
		$this->assertSame( 'reconcile', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, $second, $claim, $clock )['result'] );
		$this->assertSame( 'closed', RWF_CPT::get_meta( $closed, 'status' ) );
		$this->assertCount( 2, $GLOBALS['rwf_test_posts'] );
	}

	public function test_failed_intake_holds_action_and_non_expiring_guard(): void {
		$scope = $this->control_scope();
		$finding = 'wp.debug_display_policy';
		$claim = $this->control_claim();
		$clock = static function () { return 5001; };
		$GLOBALS['rwf_test_insert_fail'] = true;
		$this->assertSame( 'reconcile', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, $finding, $claim, $clock )['result'] );
		$guard = 'rwf_security_create_' . hash( 'sha256', RWF_Security_Finding::dedupe_key( 'portal-a', 42, $finding ) );
		$this->assertNotEmpty( get_option( $guard ) );
		$this->assertCount( 0, $GLOBALS['rwf_test_posts'] );
		$GLOBALS['rwf_test_insert_fail'] = false;
		$this->assertSame( 'reconcile', $this->store->claim_delivery( 'portal-a', 42, $finding, 7000, 1000 )['result'] );
		$this->assertCount( 0, $GLOBALS['rwf_test_posts'] );
	}

	public function test_wrong_owner_and_legacy_route_cannot_create_duplicate(): void {
		$scope = $this->control_scope();
		$finding = 'wp.debug_display_policy';
		$args = RWF_Security_Flow_Intake::control_args( $scope, $finding );
		$args['customer_user_id'] = 99;
		RWF_Intake::create_item( $args );
		$claim = $this->control_claim();
		$clock = static function () { return 5001; };
		$this->assertSame( 'reconcile', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, $finding, $claim, $clock )['result'] );
		$this->assertCount( 1, $GLOBALS['rwf_test_posts'] );
		$this->assertNull( $this->rows( 'checkpoint' )[0]['item_id'] );
		$this->assertSame( 'invalid', RWF_Security_Flow_Intake::ensure_control( $this->store, $scope, 'wp.component_advisory', $claim, $clock )['result'] );
	}
}
