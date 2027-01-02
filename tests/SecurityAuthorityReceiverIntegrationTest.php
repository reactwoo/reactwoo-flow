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

	// ---- Gap events (RW-AUTH-2027-01-02-02, option A) ----

	const T1 = 1798617590000;

	/** A finding event at any revision, canonical bytes. */
	private function event_at( $revision, $observed, $expected, $decision = 'open' ) {
		$e                            = json_decode( SecurityAuthorityFixture::event(), true );
		$e['event_id']                = hash( 'sha256', implode( '|', array( 'security.flow-finding/v1', SecurityAuthorityFixture::ID, 42, $e['finding_id'], $revision ) ) );
		$e['finding_revision']        = $revision;
		$e['previous_revision']       = $revision - 1;
		$e['expected_observed_at_ms'] = $expected;
		$e['projection']['decision']  = $decision;
		$e['projection']['checkpoint']['lastObservedAt'] = $observed;
		return json_encode( $e, JSON_UNESCAPED_SLASHES );
	}

	private function gap_for( $original, $op = '1', array $change = array() ) {
		$e   = json_decode( $original, true );
		$gap = array_merge( array( 'schema' => 'security.flow-gap/v1', 'event_id' => '', 'installation_id' => $e['installation_id'], 'portal_site_id' => $e['portal_site_id'],
			'finding_id' => $e['finding_id'], 'finding_revision' => $e['finding_revision'], 'previous_revision' => $e['previous_revision'], 'expected_observed_at_ms' => $e['expected_observed_at_ms'],
			'observed_at_ms' => $e['projection']['checkpoint']['lastObservedAt'], 'original_event_sha256' => hash( 'sha256', $original ), 'operation_id' => str_repeat( $op, 32 ) ), $change );
		$gap['event_id'] = $change['event_id'] ?? hash( 'sha256', implode( '|', array( $gap['schema'], $gap['installation_id'], $gap['portal_site_id'], $gap['finding_id'], $gap['finding_revision'], $gap['operation_id'] ) ) );
		return json_encode( $gap, JSON_UNESCAPED_SLASHES );
	}

	private $attempt = 0;
	private function deliver( $event, $stamp = null ) {
		return $this->receive( SecurityAuthorityFixture::wire( $stamp, $event ), str_pad( dechex( ++$this->attempt ), 32, '0', STR_PAD_LEFT ) );
	}

	private function checkpoint() {
		return $this->pdo->query( 'SELECT observed_at_ms,valid_until_ms,finding_state,review_required,item_id,revision FROM ' . $this->table( 'checkpoint' ) )->fetch( PDO::FETCH_ASSOC );
	}

	public function test_a_skipped_revision_is_refused_until_its_gap_arrives(): void {
		$e1 = $this->event_at( 1, self::T1, null );
		$e2 = $this->event_at( 2, self::T1 + 1000, self::T1, 'retain' );
		$e3 = $this->event_at( 3, self::T1 + 2000, self::T1 + 1000, 'retain' );
		$this->assertSame( 'accepted', $this->deliver( $e1 )['result'] );
		$r = $this->deliver( $e3 );
		$this->assertSame( array( 409, 'checkpoint_changed', '' ), array( $r['status'], $r['result'], $r['wire'] ), 'strict order holds' );
		$actions = $this->rows_in( 'outbox' );
		$wire    = SecurityAuthorityFixture::wire( null, $this->gap_for( $e2 ) );
		$nonce   = str_repeat( 'd', 32 );
		$r       = $this->receive( $wire, $nonce );
		$this->assertSame( array( 200, 'accepted' ), array( $r['status'], $r['result'] ) );
		$this->assertSame( $this->ack_mac( $wire, $nonce, $r['wire'] ), $r['headers']['X-RW-Flow-Ack-Signature'] );
		$c = $this->checkpoint();
		$this->assertSame( array( (string) ( self::T1 + 1000 ), null, 'unconfirmed', '1', null, '2' ), array_map( static function ( $v ) {
			return null === $v ? null : (string) $v;
		}, array_values( $c ) ), 'cursor advanced, no valid evidence, review required' );
		$this->assertSame( $actions, $this->rows_in( 'outbox' ), 'a gap queues no action' );
		$row = $this->pdo->query( 'SELECT decision,source_revision,valid_until_ms-observed_at_ms AS validity FROM ' . $this->table( 'history' ) . " WHERE decision='gap'" )->fetch( PDO::FETCH_ASSOC );
		$this->assertSame( 'gap.v1:' . str_repeat( '1', 32 ) . ':' . hash( 'sha256', $e2 ), $row['source_revision'] );
		$this->assertSame( '0', (string) $row['validity'] );
		$this->assertSame( 'accepted', $this->deliver( $e3 )['result'], 'the chain continues' );
		$this->assertSame( 'open', $this->checkpoint()['finding_state'], 'fresh evidence replaces the unconfirmed state' );
	}

	public function test_original_and_gap_are_mutually_exclusive_and_both_replay(): void {
		$e1 = $this->event_at( 1, self::T1, null );
		// Original first (its ACK was lost): the gap changes nothing and says so.
		$this->assertSame( 'accepted', $this->deliver( $e1 )['result'] );
		$before = $this->checkpoint();
		foreach ( array( '1', '2' ) as $op ) {
			$r = $this->deliver( $this->gap_for( $e1, $op ) );
			$this->assertSame( array( 200, 'original_applied' ), array( $r['status'], $r['result'] ) );
			$this->assertSame( 'original_applied', json_decode( $r['wire'], true )['outcome'] );
		}
		$this->assertSame( $before, $this->checkpoint() );
		// Gap first: the late original never applies, even restamped.
		$e2 = $this->event_at( 2, self::T1 + 1000, self::T1, 'retain' );
		$this->assertSame( 'accepted', $this->deliver( $this->gap_for( $e2, '3' ) )['result'] );
		$after = $this->checkpoint();
		$r     = $this->deliver( $e2 );
		$this->assertSame( array( 409, 'conflict', '' ), array( $r['status'], $r['result'], $r['wire'] ) );
		$this->assertSame( 'replay', $this->deliver( $this->gap_for( $e2, '3' ) )['result'], 'lost gap ACK' );
		$this->assertSame( 'replay', $this->deliver( $this->gap_for( $e2, '4' ) )['result'], 'reissued gap for the same original' );
		$other = $this->gap_for( $e2, '5', array( 'original_event_sha256' => str_repeat( 'e', 64 ) ) );
		$this->assertSame( 'conflict', $this->deliver( $other )['result'], 'a gap for a different original' );
		$this->assertSame( $after, $this->checkpoint() );
		$this->assertSame( 2, $this->rows_in( 'history' ) );
	}

	public function test_gap_needs_current_authority_the_exact_checkpoint_and_canonical_bytes(): void {
		$e1 = $this->event_at( 1, self::T1, null );
		$this->assertSame( 'accepted', $this->deliver( $e1 )['result'] );
		$e2 = $this->event_at( 2, self::T1 + 1000, self::T1, 'retain' );
		$this->assertSame( 'checkpoint_changed', $this->deliver( $this->gap_for( $e2, '1', array( 'expected_observed_at_ms' => self::T1 - 1 ) ) )['result'] );
		$this->assertSame( 'checkpoint_changed', $this->deliver( $this->gap_for( $this->event_at( 3, self::T1 + 2000, self::T1 + 1000, 'retain' ) ) )['result'] );
		$this->assertSame( 'checkpoint_changed', $this->deliver( $this->gap_for( $e2, '1', array( 'observed_at_ms' => self::NOW + 1 ) ) )['result'], 'future cursor' );
		foreach ( array( array( 'event_id' => str_repeat( 'a', 64 ) ), array( 'operation_id' => str_repeat( '0', 32 ) ), array( 'note' => 'x' ), array( 'previous_revision' => 0 ), array( 'original_event_sha256' => 'x' ) ) as $change ) {
			$this->assertSame( 'invalid', $this->deliver( $this->gap_for( $e2, '1', $change ) )['result'] );
		}
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET writes_allowed=0' );
		$r = $this->deliver( $this->gap_for( $e2 ) );
		$this->assertSame( array( 403, 'authority_denied', '' ), array( $r['status'], $r['result'], $r['wire'] ), 'a retired or revoked site gets no gap' );
		$this->pdo->exec( 'UPDATE ' . $this->table( 'authority_site' ) . ' SET writes_allowed=1' );
		$this->assertSame( 'authority_denied', $this->deliver( $this->gap_for( $e2 ), array_merge( SecurityAuthorityFixture::stamp(), array( 'tenant_id' => 10 ) ) )['result'], 'another customer' );
		$this->assertSame( 1, $this->rows_in( 'history' ) );
		// A disposed first event: the chain can start with a gap.
		$this->pdo->exec( 'DELETE FROM ' . $this->table( 'history' ) );
		$this->pdo->exec( 'DELETE FROM ' . $this->table( 'checkpoint' ) );
		$this->assertSame( 'accepted', $this->deliver( $this->gap_for( $e1 ) )['result'] );
		$this->assertSame( 'accepted', $this->deliver( $e2 )['result'] );
	}

	public function test_settled_answers_are_bound_to_the_exact_chain_position(): void {
		// QA RG-1: same original digest and cursor, wrong revision or predecessor.
		$e1 = $this->event_at( 1, self::T1, null );
		$e2 = $this->event_at( 2, self::T1 + 1000, self::T1, 'retain' );
		$e3 = $this->event_at( 3, self::T1 + 2000, self::T1 + 1000, 'retain' );
		$e4 = $this->event_at( 4, self::T1 + 3000, self::T1 + 2000, 'retain' );
		$this->assertSame( 'accepted', $this->deliver( $e1 )['result'] );
		$this->assertSame( 'accepted', $this->deliver( $e2 )['result'] );
		$this->assertSame( 'accepted', $this->deliver( $this->gap_for( $e3 ) )['result'] );
		// Both at the head of the chain and after later events.
		foreach ( array( false, true ) as $later ) {
			if ( $later ) {
				$this->assertSame( 'accepted', $this->deliver( $e4 )['result'] );
			}
			$before = array( $this->checkpoint(), $this->rows_in( 'history' ), $this->rows_in( 'outbox' ) );
			foreach ( array( array( $e2, 'original_applied' ), array( $e3, 'replay' ) ) as $case ) {
				$e = json_decode( $case[0], true );
				foreach ( array(
					array( 'finding_revision' => 7, 'previous_revision' => 6 ),
					array( 'finding_revision' => $e['finding_revision'] + 1, 'previous_revision' => $e['finding_revision'] ),
					array( 'expected_observed_at_ms' => $e['expected_observed_at_ms'] - 1 ),
					array( 'finding_revision' => 1, 'previous_revision' => 0, 'expected_observed_at_ms' => null ),
				) as $change ) {
					$r = $this->deliver( $this->gap_for( $case[0], '8', $change ) );
					$this->assertSame( array( 409, 'conflict', '', array() ), array( $r['status'], $r['result'], $r['wire'], $r['headers'] ) );
				}
				$this->assertSame( $case[1], $this->deliver( $this->gap_for( $case[0], '9' ) )['result'], 'the exact position still gets its answer, for a reissue too' );
			}
			$this->assertSame( $before, array( $this->checkpoint(), $this->rows_in( 'history' ), $this->rows_in( 'outbox' ) ) );
		}
		// The first event of a chain has no predecessor.
		$this->assertSame( 'original_applied', $this->deliver( $this->gap_for( $e1 ) )['result'] );
	}

	public function test_an_incomplete_history_gives_no_settled_answer(): void {
		$events = array( $this->event_at( 1, self::T1, null ) );
		for ( $i = 2; $i <= 5; $i++ ) {
			$events[] = $this->event_at( $i, self::T1 + 1000 * ( $i - 1 ), self::T1 + 1000 * ( $i - 2 ), 'retain' );
		}
		foreach ( $events as $i => $e ) {
			$this->assertSame( 'accepted', $this->deliver( 3 === $i ? $this->gap_for( $e ) : $e )['result'] ); // Revision 4 is a gap.
		}
		$h    = $this->table( 'history' );
		$rows = $this->pdo->query( "SELECT * FROM {$h} ORDER BY observed_at_ms" )->fetchAll( PDO::FETCH_ASSOC );
		$ask  = function ( $i, array $change = array() ) use ( $events ) {
			return $this->deliver( $this->gap_for( $events[ $i ], '6', $change ) );
		};
		$this->assertSame( array( 'original_applied', 'replay' ), array( $ask( 2 )['result'], $ask( 3 )['result'] ) );
		foreach ( array( 0, 1, 4 ) as $missing ) { // An earlier row, a predecessor, a later row.
			$this->pdo->prepare( "DELETE FROM {$h} WHERE observed_at_ms=?" )->execute( array( $rows[ $missing ]['observed_at_ms'] ) );
			$before = array( $this->checkpoint(), $this->rows_in( 'history' ), $this->rows_in( 'outbox' ) );
			foreach ( array( 2, 3 ) as $i ) {
				$n = $i + 1;
				foreach ( array( array(), array( 'expected_observed_at_ms' => self::T1 ), array( 'finding_revision' => $n + 1, 'previous_revision' => $n ) ) as $change ) {
					$r = $ask( $i, $change );
					$this->assertSame( array( 409, 'conflict', '', array() ), array( $r['status'], $r['result'], $r['wire'], $r['headers'] ) );
				}
			}
			$this->assertSame( $before, array( $this->checkpoint(), $this->rows_in( 'history' ), $this->rows_in( 'outbox' ) ) );
			$row = $rows[ $missing ];
			$this->pdo->prepare( "INSERT INTO {$h} (" . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $row ), '?' ) ) . ')' )->execute( array_values( $row ) );
		}
		$this->assertSame( array( 'original_applied', 'replay' ), array( $ask( 2 )['result'], $ask( 3 )['result'] ) );
	}

	public function test_an_incomplete_history_takes_no_new_gap_but_still_takes_findings(): void {
		$events = array();
		for ( $i = 1; $i <= 4; $i++ ) {
			$events[] = $this->event_at( $i, self::T1 + 1000 * ( $i - 1 ), 1 === $i ? null : self::T1 + 1000 * ( $i - 2 ), 1 === $i ? 'open' : 'retain' );
		}
		$this->assertSame( 'accepted', $this->deliver( $events[0] )['result'] );
		$this->assertSame( 'accepted', $this->deliver( $events[1] )['result'] );
		$h = $this->table( 'history' );
		$this->pdo->prepare( "DELETE FROM {$h} WHERE observed_at_ms=?" )->execute( array( self::T1 ) );
		$before = array( $this->checkpoint(), $this->rows_in( 'history' ), $this->rows_in( 'outbox' ) );
		$r      = $this->deliver( $this->gap_for( $events[2] ) );
		$this->assertSame( array( 409, 'conflict', '', array() ), array( $r['status'], $r['result'], $r['wire'], $r['headers'] ) );
		$this->assertSame( $before, array( $this->checkpoint(), $this->rows_in( 'history' ), $this->rows_in( 'outbox' ) ) );
		// A real finding is bound to the checkpoint and is never held back.
		$this->assertSame( 'accepted', $this->deliver( $events[2] )['result'] );
	}

	public function test_gap_bytes_match_the_shared_api_vector(): void {
		// Same digest as reactwoo-api buildFlowGap() for the shared fixture event.
		$this->assertSame( 'edaa3c5ef6f213e3d745944889dd6d89ea05ed70d119c6efa3e925298a8ca739', hash( 'sha256', $this->gap_for( SecurityAuthorityFixture::event() ) ) );
	}

	public function test_only_a_gap_can_be_answered_with_original_applied(): void {
		$proof = array( 'installation_id' => SecurityAuthorityFixture::ID, 'event_id' => str_repeat( 'a', 64 ), 'payload_sha256' => str_repeat( 'b', 64 ), 'timestamp' => '1798617600', 'nonce' => str_repeat( 'c', 32 ) );
		$this->assertNull( RWF_Security_Authority_Delivery_Auth::sign_ack( $proof, 'original_applied', SecurityAuthorityFixture::key() ) );
		$this->assertNull( RWF_Security_Authority_Delivery_Auth::sign_ack( $proof + array( 'gap' => false ), 'original_applied', SecurityAuthorityFixture::key() ) );
		$this->assertNotNull( RWF_Security_Authority_Delivery_Auth::sign_ack( $proof + array( 'gap' => true ), 'original_applied', SecurityAuthorityFixture::key() ) );
	}
}
