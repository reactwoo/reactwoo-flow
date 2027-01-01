<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-persistence.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-storage.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-authority-receiver.php';
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-authority-http-adapter.php';
require_once __DIR__ . '/SecurityAuthorityFixture.php';

/**
 * D3 receiver end to end against a disposable CI MySQL database only:
 * signed v2 request -> nonce -> trusted scope -> #15 fence -> ACK.
 * Never point RWF_SECURITY_TEST_DSN at a WordPress/customer database.
 */
final class SecurityAuthorityReceiverIntegrationTest extends TestCase {
	const NOW = 1798617600000;
	private $pdo;
	private $prefix;
	private $store;
	private $nonces;
	private $scope_calls = 0;

	private function connect() {
		return new PDO( getenv( 'RWF_SECURITY_TEST_DSN' ), getenv( 'RWF_SECURITY_TEST_USER' ), getenv( 'RWF_SECURITY_TEST_PASSWORD' ), array(
			PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_EMULATE_PREPARES => false,
			PDO::ATTR_PERSISTENT       => false,
		) );
	}

	protected function setUp(): void {
		if ( ! getenv( 'RWF_SECURITY_TEST_DSN' ) ) {
			$this->markTestSkipped( 'Disposable MySQL integration database not configured.' );
		}
		$this->pdo = $this->connect();
		$this->assertSame( 'rwf_security_test', $this->pdo->query( 'SELECT DATABASE()' )->fetchColumn() );
		$this->prefix = 'qr_' . bin2hex( random_bytes( 6 ) ) . '_';
		foreach ( RWF_Security_Storage::schema( $this->prefix ) as $ddl ) {
			$this->pdo->exec( $ddl );
		}
		foreach ( RWF_Security_Authority_Fence::schema( $this->prefix ) as $ddl ) {
			$this->pdo->exec( $ddl );
		}
		$this->pdo->exec( RWF_Security_Delivery_Nonces::schema( $this->prefix ) );
		$this->pdo->exec( 'INSERT INTO ' . $this->table( 'authority_portal' ) . ' VALUES (1,3,0,1)' );
		$this->pdo->prepare( 'INSERT INTO ' . $this->table( 'authority_installation' ) . ' VALUES (?,?,1)' )
			->execute( array( SecurityAuthorityFixture::ID, SecurityAuthorityFixture::GEN ) );
		$this->pdo->prepare( 'INSERT INTO ' . $this->table( 'authority_site' ) . ' VALUES (42,?,9,17,8,3,?,1,1)' )
			->execute( array( SecurityAuthorityFixture::ID, SecurityAuthorityFixture::GEN ) );
		$this->store  = RWF_Security_Persistence::open( $this->pdo, $this->prefix );
		$this->nonces = RWF_Security_Delivery_Nonces::open( $this->connect(), $this->prefix ); // Own autocommit connection.
		$this->assertInstanceOf( RWF_Security_Persistence::class, $this->store );
		$this->assertInstanceOf( RWF_Security_Delivery_Nonces::class, $this->nonces );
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

	private function rows_in( $suffix ) {
		return (int) $this->pdo->query( 'SELECT COUNT(*) FROM ' . $this->table( $suffix ) )->fetchColumn();
	}

	private function receive( $wire, $nonce, $tls = true, $headers = null, $generation = SecurityAuthorityFixture::GEN ) {
		$headers = $headers ?? SecurityAuthorityFixture::headers( $wire, '1798617600', $nonce );
		return RWF_Security_Authority_Receiver::receive( $this->nonces, $this->store, $tls, 'POST', RWF_Security_Authority_Delivery_Auth::ROUTE,
			$wire, $headers, self::NOW,
			function ( $id ) use ( $generation ) {
				return SecurityAuthorityFixture::ID === $id ? array( 'key' => SecurityAuthorityFixture::key(), 'credential_generation' => $generation ) : null;
			},
			function ( $id, $site ) {
				++$this->scope_calls;
				return SecurityAuthorityFixture::ID === $id && 42 === $site ? array( 'portal_id' => $id, 'site_id' => 42,
					'customer_user_id' => 9, 'subscription_id' => 17, 'credential_generation' => SecurityAuthorityFixture::GEN ) : null;
			} );
	}

	private function ack_mac( $wire, $nonce, $ack ) {
		return hash_hmac( 'sha256', implode( '|', array( RWF_Security_Authority_Delivery_Auth::ACK_DOMAIN, '200', RWF_Security_Authority_Delivery_Auth::ROUTE,
			SecurityAuthorityFixture::ID, '1798617600', $nonce, hash( 'sha256', $wire ), hash( 'sha256', $ack ) ) ), SecurityAuthorityFixture::key() );
	}

	public function test_signed_delivery_commits_then_exact_replay_acks_with_new_nonce(): void {
		$wire = SecurityAuthorityFixture::wire();
		$r    = $this->receive( $wire, str_repeat( 'b', 32 ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( 'accepted', $r['result'] );
		$this->assertSame( SecurityAuthorityFixture::ACK_MAC, $r['headers']['X-RW-Flow-Ack-Signature'], 'same bytes as the API #63 vector' );
		$this->assertSame( 1, $this->rows_in( 'history' ) );
		$r2 = $this->receive( $wire, str_repeat( 'c', 32 ) );
		$this->assertSame( array( 200, 'replay' ), array( $r2['status'], $r2['result'] ) );
		$this->assertSame( 'replay', json_decode( $r2['wire'], true )['outcome'] );
		$this->assertSame( $this->ack_mac( $wire, str_repeat( 'c', 32 ), $r2['wire'] ), $r2['headers']['X-RW-Flow-Ack-Signature'], 'ACK bound to the second attempt' );
		$this->assertSame( 1, $this->rows_in( 'history' ) );
	}

	public function test_reused_nonce_is_refused_without_ack(): void {
		$wire = SecurityAuthorityFixture::wire();
		$this->assertSame( 200, $this->receive( $wire, str_repeat( 'b', 32 ) )['status'] );
		$r = $this->receive( $wire, str_repeat( 'b', 32 ) );
		$this->assertSame( array( 409, 'nonce_replayed', '', array() ), array( $r['status'], $r['result'], $r['wire'], $r['headers'] ) );
	}

	public function test_revoked_or_epoch_moved_authority_denies_accept_and_replay_without_ack(): void {
		$wire = SecurityAuthorityFixture::wire();
		$this->assertSame( 'accepted', $this->receive( $wire, str_repeat( 'b', 32 ) )['result'] );
		// Epoch-only republish (e.g. after an aborted portal save): facts unchanged, old stamp must fail.
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET site_epoch=9' );
		$r = $this->receive( $wire, str_repeat( 'c', 32 ) );
		$this->assertSame( array( 403, 'authority_denied', '', array() ), array( $r['status'], $r['result'], $r['wire'], $r['headers'] ), 'even a replay of committed bytes gets no ACK under stale authority' );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET site_epoch=8, writes_allowed=0' );
		$this->assertSame( 'authority_denied', $this->receive( $wire, str_repeat( 'd', 32 ) )['result'] );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET writes_allowed=1' );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_portal' ) . ' SET ready=0' );
		$this->assertSame( 'authority_denied', $this->receive( $wire, str_repeat( 'e', 32 ) )['result'], 'portal maintenance window' );
		$this->assertSame( 1, $this->rows_in( 'history' ) );
	}

	public function test_fresh_stamp_after_republish_is_accepted_once_eligible(): void {
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET site_epoch=9' );
		$old = SecurityAuthorityFixture::wire();
		$this->assertSame( 'authority_denied', $this->receive( $old, str_repeat( 'b', 32 ) )['result'] );
		$fresh = SecurityAuthorityFixture::wire( array_merge( SecurityAuthorityFixture::stamp(), array( 'site_epoch' => 9 ) ) );
		$r     = $this->receive( $fresh, str_repeat( 'c', 32 ) );
		$this->assertSame( array( 200, 'accepted' ), array( $r['status'], $r['result'] ) );
	}

	public function test_rotated_generation_invalid_signature_and_no_tls_write_nothing(): void {
		$wire = SecurityAuthorityFixture::wire();
		$this->assertSame( 'invalid', $this->receive( $wire, str_repeat( 'b', 32 ), false )['result'] );
		$this->assertSame( 'invalid', $this->receive( $wire, str_repeat( 'b', 32 ), true, null, str_repeat( 'c', 32 ) )['result'] );
		$bad = SecurityAuthorityFixture::headers( $wire, '1798617600', str_repeat( 'b', 32 ), 'rw-security-flow-request/v1' );
		$this->assertSame( 'invalid', $this->receive( $wire, str_repeat( 'b', 32 ), true, $bad )['result'] );
		$this->assertSame( 0, $this->rows_in( 'nonce' ), 'authentication before any nonce write' );
		$this->assertSame( 0, $this->rows_in( 'history' ) );
		$this->assertSame( 0, $this->scope_calls );
	}

	public function test_scope_that_does_not_bind_the_stamp_is_an_authority_denial(): void {
		$wire = SecurityAuthorityFixture::wire();
		$r    = RWF_Security_Authority_Receiver::receive( $this->nonces, $this->store, true, 'POST', RWF_Security_Authority_Delivery_Auth::ROUTE,
			$wire, SecurityAuthorityFixture::headers( $wire, '1798617600', str_repeat( 'b', 32 ) ), self::NOW,
			function () {
				return array( 'key' => SecurityAuthorityFixture::key(), 'credential_generation' => SecurityAuthorityFixture::GEN );
			},
			function ( $id, $site ) {
				return array( 'portal_id' => $id, 'site_id' => $site, 'customer_user_id' => 10, 'subscription_id' => 17,
					'credential_generation' => SecurityAuthorityFixture::GEN ); // Site now belongs to another tenant.
			} );
		$this->assertSame( array( 403, 'authority_denied', '', array() ), array( $r['status'], $r['result'], $r['wire'], $r['headers'] ) );
		$this->assertSame( 0, $this->rows_in( 'history' ) );
	}

	public function test_lost_ack_then_epoch_move_restamped_same_inner_event_replays_once(): void {
		// Condition 5: committed at Flow, ACK lost, then an epoch-only republish.
		$old = SecurityAuthorityFixture::wire();
		$this->assertSame( 'accepted', $this->receive( $old, str_repeat( 'b', 32 ) )['result'] );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET site_epoch=9' );
		$this->assertSame( 'authority_denied', $this->receive( $old, str_repeat( 'c', 32 ) )['result'], 'old stamp still refused' );
		$fresh = SecurityAuthorityFixture::wire( array_merge( SecurityAuthorityFixture::stamp(), array( 'site_epoch' => 9 ) ) );
		$r     = $this->receive( $fresh, str_repeat( 'd', 32 ) );
		$this->assertSame( array( 200, 'replay' ), array( $r['status'], $r['result'] ), 're-authorized envelope with identical inner bytes is a replay, not a conflict' );
		$this->assertSame( hash( 'sha256', $fresh ), json_decode( $r['wire'], true )['payload_sha256'], 'ACK binds the outer digest of THIS attempt' );
		$this->assertSame( $this->ack_mac( $fresh, str_repeat( 'd', 32 ), $r['wire'] ), $r['headers']['X-RW-Flow-Ack-Signature'] );
		$this->assertSame( 1, $this->rows_in( 'history' ), 'exactly once' );
		$this->assertSame( 1, $this->rows_in( 'outbox' ) );
	}

	public function test_restamped_replay_still_requires_current_authority(): void {
		// Condition 2: the replay path locks current authority too.
		$this->assertSame( 'accepted', $this->receive( SecurityAuthorityFixture::wire(), str_repeat( 'b', 32 ) )['result'] );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET site_epoch=9, writes_allowed=0' );
		$fresh = SecurityAuthorityFixture::wire( array_merge( SecurityAuthorityFixture::stamp(), array( 'site_epoch' => 9 ) ) );
		$r     = $this->receive( $fresh, str_repeat( 'c', 32 ) );
		$this->assertSame( array( 403, 'authority_denied', '' ), array( $r['status'], $r['result'], $r['wire'] ) );
	}

	public function test_different_inner_bytes_for_the_same_revision_conflict_not_replay(): void {
		// Condition 1: only identical inner bytes replay.
		$this->assertSame( 'accepted', $this->receive( SecurityAuthorityFixture::wire(), str_repeat( 'b', 32 ) )['result'] );
		$other = str_replace( '"decision":"open"', '"decision":"retain"', SecurityAuthorityFixture::event() );
		$r     = $this->receive( SecurityAuthorityFixture::wire( null, $other ), str_repeat( 'c', 32 ) );
		$this->assertNotSame( 200, $r['status'] );
		$this->assertSame( '', $r['wire'] );
		$this->assertSame( 1, $this->rows_in( 'history' ) );
	}

	public function test_raw_adapter_end_to_end_writes_exact_ack_bytes(): void {
		$wire   = SecurityAuthorityFixture::wire();
		$h      = SecurityAuthorityFixture::headers( $wire );
		$server = array( 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => RWF_Security_Authority_Delivery_Auth::ROUTE, 'HTTPS' => 'on',
			'CONTENT_LENGTH' => (string) strlen( $wire ), 'HTTP_X_RW_FLOW_INSTALLATION' => $h[1], 'HTTP_X_RW_FLOW_TIMESTAMP' => $h[3],
			'HTTP_X_RW_FLOW_NONCE' => $h[5], 'HTTP_X_RW_FLOW_SIGNATURE' => $h[7] );
		$key    = function () {
			return array( 'key' => SecurityAuthorityFixture::key(), 'credential_generation' => SecurityAuthorityFixture::GEN );
		};
		$scope  = function ( $id, $site ) {
			return array( 'portal_id' => $id, 'site_id' => $site, 'customer_user_id' => 9, 'subscription_id' => 17, 'credential_generation' => SecurityAuthorityFixture::GEN );
		};
		$r = RWF_Security_Authority_Http_Adapter::handle( $server, function ( $max ) use ( $wire ) { return substr( $wire, 0, $max ); }, $this->nonces, $this->store, self::NOW, $key, $scope );
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( 'application/json', $r['headers']['Content-Type'], 'no charset suffix (API #64 sender requires exact type)' );
		$this->assertSame( (string) strlen( $r['body'] ), $r['headers']['Content-Length'] );
		$this->assertSame( SecurityAuthorityFixture::ACK_MAC, $r['headers']['X-RW-Flow-Ack-Signature'] );
		$denied = RWF_Security_Authority_Http_Adapter::handle( $server, function ( $max ) use ( $wire ) { return substr( $wire, 0, $max ); }, $this->nonces, $this->store, self::NOW, $key, $scope );
		$this->assertSame( array( 409, '' ), array( $denied['status'], $denied['body'] ), 'same nonce: no ACK' );
		$this->assertArrayNotHasKey( 'X-RW-Flow-Ack-Signature', $denied['headers'] );
	}

	public function test_fence_holds_current_authority_rows_during_commit(): void {
		$wire  = SecurityAuthorityFixture::wire();
		$other = $this->connect();
		$other->exec( 'SET SESSION innodb_lock_wait_timeout=1' );
		$other->beginTransaction();
		$other->query( 'SELECT * FROM ' . $this->table( 'authority_site' ) . ' WHERE site_id=42 FOR UPDATE' )->fetchAll(); // A provider revoke in progress.
		$this->pdo->exec( 'SET SESSION innodb_lock_wait_timeout=1' );
		$r = $this->receive( $wire, str_repeat( 'b', 32 ) );
		$other->rollBack();
		$this->assertNotSame( 200, $r['status'], 'no ACK while the authority row is held by a revoker' );
		$this->assertSame( '', $r['wire'] );
		$this->assertSame( 0, $this->rows_in( 'history' ) );
	}
}
