<?php
/** Transactional security observation store; not wired to any runtime hook. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-finding.php';
require_once __DIR__ . '/class-rwf-security-migration.php';
require_once __DIR__ . '/class-rwf-security-authority-fence.php';

final class RWF_Security_Persistence {
	private $db;
	private $prefix;
	private $usable = true;

	private function __construct( PDO $db, $prefix ) {
		$this->db = $db;
		$this->prefix = $prefix;
	}

	/**
	 * Caller supplies a dedicated, non-persistent MySQL PDO connection to
	 * the selected site's database. No credentials, connection creation or
	 * migration here. Never substitute WordPress's reconnecting wpdb.
	 * No concurrent DDL or other use of this connection is permitted.
	 */
	public static function open( PDO $db, $prefix ) {
		try {
			if ( PHP_INT_SIZE < 8 || 4 !== count( RWF_Security_Storage::schema( $prefix ) ) ||
				'mysql' !== $db->getAttribute( PDO::ATTR_DRIVER_NAME ) ||
				$db->getAttribute( PDO::ATTR_PERSISTENT ) ||
				PDO::ERRMODE_EXCEPTION !== $db->getAttribute( PDO::ATTR_ERRMODE ) ||
				$db->getAttribute( PDO::ATTR_EMULATE_PREPARES ) ||
				$db->inTransaction() ) {
				return null;
			}
			// Reuse the migration metadata checks on this exact connection.
			$view = new class( $db, $prefix ) {
				public $prefix;
				private $db;
				public function __construct( $db, $prefix ) {
					$this->db = $db;
					$this->prefix = $prefix;
				}
				public function prepare( $sql, $table ) {
					return str_replace( '%s', $this->db->quote( $table ), $sql );
				}
				public function get_var( $sql ) {
					return $this->db->query( $sql )->fetchColumn();
				}
				public function get_results( $sql, $format ) {
					return $this->db->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
				}
			};
			if ( ! RWF_Security_Migration::verify( $view ) ) {
				return null;
			}
			return new self( $db, $prefix );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	private function execute( $sql, array $params ) {
		$stmt = $this->db->prepare( $sql );
		if ( ! $stmt || ! $stmt->execute( $params ) ) {
			throw new RuntimeException( 'security storage write failed' );
		}
		return $stmt;
	}

	private function table( $suffix ) {
		return '`' . $this->prefix . 'rwf_sec_' . $suffix . '`';
	}

	private function abort( $result ) {
		if ( ! $this->db->rollBack() ) {
			throw new RuntimeException( 'security storage rollback failed' );
		}
		return $result;
	}

	/**
	 * Atomically accept one already-authorized API projection.
	 *
	 * $expected_observed_at is the watermark used by the API to derive the
	 * projection (null for first evidence). On checkpoint_changed, reload
	 * and re-project rather than merely replacing that watermark.
	 * $linked_item is null or an ownership-verified snapshot {id,status}.
	 * The delivery worker must recheck item state before any side effect.
	 * Return only a bounded result code, never PDO exception/SQL details.
	 * Optional API event metadata is trusted internal input only, carrying
	 * source predecessor revision and exact wire digest; no external route.
	 */
	public function accept( $portal_id, $site_id, $finding_id, $projection, $source_revision, $expected_observed_at, $linked_item, $now, $api_event = null ) {
		return $this->accept_internal( $portal_id, $site_id, $finding_id, $projection, $source_revision, $expected_observed_at, $linked_item, $now, $api_event, null );
	}

	/**
	 * Dormant fenced entry. Scope is server-authenticated, never client input.
	 * The immutable authority stamp must come from the authenticated envelope.
	 * Unlike the frozen legacy seam, this path cannot commit or replay without
	 * current authority locks held on the persistence connection.
	 */
	public function accept_fenced( $portal_id, $site_id, $finding_id, $projection, $source_revision, $expected_observed_at, $linked_item, $now, $api_event, $stamp, $scope ) {
		if ( ! is_array( $api_event ) || ! RWF_Security_Authority_Fence::valid_stamp( $stamp, $scope ) ||
			$portal_id !== $stamp['installation_id'] || $site_id !== $stamp['portal_site_id'] ) {
			return 'authority_denied';
		}
		return $this->accept_internal( $portal_id, $site_id, $finding_id, $projection, $source_revision, $expected_observed_at, $linked_item, $now, $api_event, array( 'stamp' => $stamp, 'scope' => $scope ) );
	}

	private function accept_internal( $portal_id, $site_id, $finding_id, $projection, $source_revision, $expected_observed_at, $linked_item, $now, $api_event, $authority ) {
		if ( ! $this->usable ) {
			return 'storage_unavailable';
		}
		if ( ! is_string( $source_revision ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $source_revision ) ||
			( null !== $expected_observed_at && ( ! is_int( $expected_observed_at ) || $expected_observed_at < 0 || $expected_observed_at > 9007199254740991 ) ) ||
			( null !== $linked_item && ( ! is_array( $linked_item ) || ! is_int( $linked_item['id'] ?? null ) || $linked_item['id'] <= 0 || ! is_string( $linked_item['status'] ?? null ) ) ) ) {
			return 'invalid';
		}
		// The dormant API event adapter validates the signed wire contract
		// and supplies its exact digest and predecessor. Permit structural
		// planning at the last valid instant only to look up a committed
		// replay. Freshness is checked again under lock before any new write.
		$plan_now = $now;
		if ( null !== $api_event ) {
			if ( ! is_array( $api_event ) || ! is_int( $now ) || $now < 0 ||
				! is_int( $api_event['previous_revision'] ?? null ) || $api_event['previous_revision'] < 0 || $api_event['previous_revision'] >= 9007199254740991 ||
				! is_string( $api_event['payload_sha256'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $api_event['payload_sha256'] ) ||
				! is_int( $projection['checkpoint']['validUntil'] ?? null ) || $projection['checkpoint']['validUntil'] <= 0 ) {
				return 'invalid';
			}
			$plan_now = min( $now, $projection['checkpoint']['validUntil'] - 1 );
		}
		$status = $linked_item['status'] ?? null;
		$plan = RWF_Security_Finding::plan_workflow_update( $portal_id, $site_id, $finding_id, $projection, null, $status, $plan_now );
		if ( null === $plan ) {
			return 'invalid';
		}

		$key = $plan['dedupe_key'];
		$observed = $plan['observed_at_ms'];
		$valid = $plan['valid_until_ms'];
		$review = $plan['review_required'] ? 1 : 0;
		// Digest only canonical redacted evidence fields, not item state,
		// request metadata, secrets or an entire upstream payload.
		$digest = null === $api_event ? hash( 'sha256', json_encode( array( $key, $observed, $valid, $plan['decision'], $plan['finding_state'], $review, $source_revision ) ) ) : $api_event['payload_sha256'];
		$c = $this->table( 'checkpoint' );
		$h = $this->table( 'history' );
		$o = $this->table( 'outbox' );
		$started = false;
		try {
			if ( $this->db->inTransaction() ) {
				return 'storage_unavailable';
			}
			if ( ! $this->db->beginTransaction() ) {
				return 'storage_unavailable';
			}
			$started = true;
			if ( null !== $authority && ! RWF_Security_Authority_Fence::lock_and_match( $this->db, $this->prefix, $authority['stamp'], $authority['scope'] ) ) {
				return $this->abort( 'authority_denied' );
			}
			$this->execute( "INSERT INTO {$c} (finding_key,portal_id,site_id,finding_state,review_required,revision) VALUES (?,?,?,'unconfirmed',0,0) ON DUPLICATE KEY UPDATE finding_key=finding_key", array( $key, $portal_id, $site_id ) );
			$row = $this->execute( "SELECT portal_id,site_id,observed_at_ms,item_id,revision FROM {$c} WHERE finding_key=? FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || $row['portal_id'] !== $portal_id || (string) $row['site_id'] !== (string) $site_id ) {
				return $this->abort( 'scope_mismatch' );
			}
			$prior = $this->execute( "SELECT payload_digest FROM {$h} WHERE finding_key=? AND observed_at_ms=? FOR UPDATE", array( $key, $observed ) )->fetchColumn();
			if ( false !== $prior ) {
				return $this->abort( hash_equals( (string) $prior, $digest ) ? 'replay' : 'conflict' );
			}
			if ( null !== $api_event && ( $observed > $now || $valid <= $now ) ) {
				return $this->abort( 'expired_evidence' );
			}
			if ( null !== $api_event && (string) $row['revision'] !== (string) $api_event['previous_revision'] ) {
				return $this->abort( 'checkpoint_changed' );
			}
			$last = null === $row['observed_at_ms'] ? null : (int) $row['observed_at_ms'];
			if ( null !== $last && $observed <= $last ) {
				return $this->abort( 'stale' );
			}
			if ( $last !== $expected_observed_at ) {
				return $this->abort( 'checkpoint_changed' );
			}
			$item_id = $linked_item['id'] ?? null;
			if ( ( null === $row['item_id'] ? null : (string) $row['item_id'] ) !== ( null === $item_id ? null : (string) $item_id ) ) {
				return $this->abort( 'link_changed' );
			}
			// Re-evaluate against the actual locked watermark.
			$plan = RWF_Security_Finding::plan_workflow_update( $portal_id, $site_id, $finding_id, $projection, $last, $status, $now );
			if ( null === $plan || (int) $row['revision'] >= PHP_INT_MAX ) {
				return $this->abort( 'invalid' );
			}
			$revision = (int) $row['revision'] + 1;
			$this->execute( "INSERT INTO {$h} (finding_key,observed_at_ms,valid_until_ms,decision,finding_state,review_required,source_revision,payload_digest) VALUES (?,?,?,?,?,?,?,?)", array( $key, $observed, $valid, $plan['decision'], $plan['finding_state'], $review, $source_revision, $digest ) );
			$updated = $this->execute( "UPDATE {$c} SET observed_at_ms=?,valid_until_ms=?,finding_state=?,review_required=?,revision=? WHERE finding_key=? AND revision=?", array( $observed, $valid, $plan['finding_state'], $review, $revision, $key, $row['revision'] ) );
			if ( 1 !== $updated->rowCount() ) {
				throw new RuntimeException( 'security checkpoint update failed' );
			}
			if ( 'record_checkpoint' !== $plan['action'] ) {
				$this->execute( "INSERT INTO {$o} (finding_key,revision,action,target_status,delivery_state,attempts,available_at_ms) VALUES (?,?,?,?,'pending',0,?)", array( $key, $revision, $plan['action'], $plan['target_status'], $now ) );
			}
			if ( ! $this->db->commit() ) {
				throw new RuntimeException( 'security storage commit failed' );
			}
			return 'accepted';
		} catch ( Throwable $e ) {
			// A lost COMMIT acknowledgement is ambiguous. Discard the store
			// instance; the caller must reconnect and replay the same evidence.
			$this->usable = false;
			try {
				if ( $started && $this->db->inTransaction() ) {
					$this->db->rollBack();
				}
			} catch ( Throwable $ignored ) {
				// Do not log connection details or SQL.
			}
			return 'storage_error';
		}
	}

	/**
	 * Dormant. Put a disposed event's place in the chain on record, under the
	 * same current-authority fence as an event. The revision and observation
	 * cursor advance so the next event is accepted; nothing else is claimed:
	 * the finding becomes unconfirmed with no valid evidence, review is
	 * required, and no action is queued. The linked item is not touched.
	 *
	 * History keeps the original's digest, so exactly one of the two can ever
	 * commit at this position:
	 * - original first: 'original_applied', nothing changes;
	 * - gap first: a late original finds different bytes here and conflicts.
	 * A reissued gap (new operation) for the same original is a replay.
	 *
	 * @param array  $gap    RWF_Security_Gap_Event::parse() result.
	 * @param string $digest SHA-256 of the exact inner gap bytes.
	 */
	public function accept_gap_fenced( $gap, $digest, $now, $stamp, $scope ) {
		if ( ! $this->usable ) {
			return 'storage_unavailable';
		}
		if ( ! RWF_Security_Authority_Fence::valid_stamp( $stamp, $scope ) || ! is_array( $gap ) ||
			$gap['installation_id'] !== $stamp['installation_id'] || $gap['portal_site_id'] !== $stamp['portal_site_id'] ) {
			return 'authority_denied';
		}
		$key = RWF_Security_Finding::dedupe_key( $gap['installation_id'], $gap['portal_site_id'], $gap['finding_id'] );
		if ( null === $key || ! is_int( $now ) || $now < 1 || ! is_string( $digest ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $digest ) ) {
			return 'invalid';
		}
		$c       = $this->table( 'checkpoint' );
		$h       = $this->table( 'history' );
		$started = false;
		try {
			if ( $this->db->inTransaction() || ! $this->db->beginTransaction() ) {
				return 'storage_unavailable';
			}
			$started = true;
			if ( ! RWF_Security_Authority_Fence::lock_and_match( $this->db, $this->prefix, $stamp, $scope ) ) {
				return $this->abort( 'authority_denied' );
			}
			$this->execute( "INSERT INTO {$c} (finding_key,portal_id,site_id,finding_state,review_required,revision) VALUES (?,?,?,'unconfirmed',0,0) ON DUPLICATE KEY UPDATE finding_key=finding_key", array( $key, $gap['installation_id'], $gap['portal_site_id'] ) );
			$row = $this->execute( "SELECT portal_id,site_id,observed_at_ms,revision FROM {$c} WHERE finding_key=? FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || $row['portal_id'] !== $gap['installation_id'] || (string) $row['site_id'] !== (string) $gap['portal_site_id'] ) {
				return $this->abort( 'scope_mismatch' );
			}
			$source = 'gap.v1:' . $gap['operation_id'] . ':' . $gap['original_event_sha256'];
			$prior  = $this->execute( "SELECT decision,source_revision,payload_digest FROM {$h} WHERE finding_key=? AND observed_at_ms=? FOR UPDATE", array( $key, $gap['observed_at_ms'] ) )->fetch( PDO::FETCH_ASSOC );
			// Every accepted event or gap adds one history row and one revision,
			// in time order. A gap is a signed statement about one position in
			// that chain, so an incomplete history neither takes a new gap nor
			// answers for an old one (QA N19-1).
			$place = $this->execute( "SELECT SUM(observed_at_ms>?) AS later, MAX(CASE WHEN observed_at_ms<? THEN observed_at_ms END) AS before_ms, COUNT(*) AS total, MAX(observed_at_ms) AS latest_ms FROM {$h} WHERE finding_key=?", array( $gap['observed_at_ms'], $gap['observed_at_ms'], $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( (string) $place['total'] !== (string) $row['revision'] || (string) $place['latest_ms'] !== (string) $row['observed_at_ms'] ) {
				return $this->abort( 'conflict' );
			}
			if ( $prior ) {
				// Already settled: confirm only the exact position (QA RG-1).
				// Its revision is the current one less the rows after it, and
				// its predecessor is the row before it.
				if ( (int) $row['revision'] - (int) $place['later'] !== $gap['finding_revision'] ||
					( null === $place['before_ms'] ? null : (int) $place['before_ms'] ) !== $gap['expected_observed_at_ms'] ) {
					return $this->abort( 'conflict' );
				}
				if ( 'gap' === $prior['decision'] ) {
					return $this->abort( substr( $prior['source_revision'], -64 ) === $gap['original_event_sha256'] ? 'replay' : 'conflict' );
				}
				return $this->abort( hash_equals( (string) $prior['payload_digest'], $gap['original_event_sha256'] ) ? 'original_applied' : 'conflict' );
			}
			$last = null === $row['observed_at_ms'] ? null : (int) $row['observed_at_ms'];
			if ( $gap['observed_at_ms'] > $now || (string) $row['revision'] !== (string) $gap['previous_revision'] || $last !== $gap['expected_observed_at_ms'] ) {
				return $this->abort( 'checkpoint_changed' );
			}
			// A zero-length validity: this row is a cursor, never evidence.
			$this->execute( "INSERT INTO {$h} (finding_key,observed_at_ms,valid_until_ms,decision,finding_state,review_required,source_revision,payload_digest) VALUES (?,?,?,'gap','unconfirmed',1,?,?)", array( $key, $gap['observed_at_ms'], $gap['observed_at_ms'], $source, $digest ) );
			$updated = $this->execute( "UPDATE {$c} SET observed_at_ms=?,valid_until_ms=NULL,finding_state='unconfirmed',review_required=1,revision=? WHERE finding_key=? AND revision=?", array( $gap['observed_at_ms'], $gap['finding_revision'], $key, $row['revision'] ) );
			if ( 1 !== $updated->rowCount() ) {
				throw new RuntimeException( 'security gap update failed' );
			}
			if ( ! $this->db->commit() ) {
				throw new RuntimeException( 'security storage commit failed' );
			}
			return 'accepted';
		} catch ( Throwable $e ) {
			$this->usable = false; // As accept_internal(): an ambiguous commit is resolved by a replay.
			try {
				if ( $started && $this->db->inTransaction() ) {
					$this->db->rollBack();
				}
			} catch ( Throwable $ignored ) {
				// Do not log connection details or SQL.
			}
			return 'storage_error';
		}
	}

	/**
	 * Claim the oldest unfinished action for one authenticated finding.
	 * No WordPress work may occur until begin_delivery returns executing.
	 * An expired pre-execution claim can be retried; an expired execution
	 * cannot be retried without explicit reconciliation.
	 */
	public function claim_delivery( $portal_id, $site_id, $finding_id, $now, $lease_ms = 60000 ) {
		if ( ! is_int( $lease_ms ) || $lease_ms < 1000 || $lease_ms > 300000 ) {
			return array( 'result' => 'invalid' );
		}
		return $this->delivery_transaction( $portal_id, $site_id, $finding_id, $now, function ( $checkpoint, $key, $now ) use ( $lease_ms ) {
			$o = $this->table( 'outbox' );
			$row = $this->execute( "SELECT * FROM {$o} WHERE finding_key=? AND delivery_state<>'completed' ORDER BY revision,id LIMIT 1 FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row ) {
				return array( 'result' => 'empty' );
			}
			$state = $row['delivery_state'];
			if ( 'reconcile' === $state ) {
				return array( 'result' => 'reconcile' );
			}
			if ( in_array( $state, array( 'claimed', 'executing' ), true ) && (int) $row['lease_until_ms'] > $now ) {
				return array( 'result' => 'busy' );
			}
			if ( 'executing' === $state ) {
				return $this->mark_reconcile( $row['id'], 'expired_execution' );
			}
			if ( (int) $row['id'] > 9007199254740991 || ! in_array( $state, array( 'pending', 'claimed' ), true ) ) {
				return $this->mark_reconcile( $row['id'], 'invalid_action' );
			}
			if ( ! $this->delivery_current( $checkpoint, $row, $now ) ) {
				return $this->mark_reconcile( $row['id'], 'evidence_changed' );
			}
			if ( (int) $row['attempts'] >= 3 ) {
				return $this->mark_reconcile( $row['id'], 'attempts_exhausted' );
			}
			if ( (int) $row['available_at_ms'] > $now ) {
				return array( 'result' => 'not_ready' );
			}
			$token = bin2hex( random_bytes( 32 ) );
			$until = $now + $lease_ms;
			$this->execute( "UPDATE {$o} SET delivery_state='claimed',attempts=attempts+1,lease_until_ms=?,lease_token=? WHERE id=?", array( $until, $token, $row['id'] ) );
			return array( 'result' => 'claimed', 'id' => (string) $row['id'], 'token' => $token, 'lease_until_ms' => $until, 'action' => $row['action'], 'target_status' => $row['target_status'], 'item_id' => $checkpoint['item_id'] );
		} );
	}

	/**
	 * Fence execution immediately before calling an ownership-verified
	 * side-effect adapter. This is not an exactly-once WordPress guarantee.
	 * A newer observation can still arrive after this transaction commits.
	 */
	public function begin_delivery( $portal_id, $site_id, $finding_id, $id, $token, $now ) {
		return $this->with_delivery_owner( $portal_id, $site_id, $finding_id, $id, $token, $now, 'claimed', function ( $checkpoint, $row, $now ) {
			if ( (int) $row['lease_until_ms'] <= $now ) {
				return array( 'result' => 'expired' );
			}
			if ( ! $this->delivery_current( $checkpoint, $row, $now ) ) {
				return $this->mark_reconcile( $row['id'], 'evidence_changed' );
			}
			$o = $this->table( 'outbox' );
			$this->execute( "UPDATE {$o} SET delivery_state='executing' WHERE id=?", array( $row['id'] ) );
			return array( 'result' => 'executing', 'action' => $row['action'], 'target_status' => $row['target_status'], 'item_id' => $checkpoint['item_id'] );
		} );
	}

	/**
	 * Acknowledge a verified effect, or quarantine an uncertain outcome.
	 * For ensure_item, a trusted adapter must verify the item belongs to
	 * this canonical portal/site/finding and pass its ID; no post creation,
	 * mutation, authorization check or notification is performed here.
	 * Never pass request parameters to this internal method.
	 */
	public function finish_delivery( $portal_id, $site_id, $finding_id, $id, $token, $now, $outcome, $verified_item_id = null ) {
		if ( ! in_array( $outcome, array( 'completed', 'uncertain' ), true ) ||
			( null !== $verified_item_id && ( ! is_int( $verified_item_id ) || $verified_item_id <= 0 ) ) ) {
			return array( 'result' => 'invalid' );
		}
		return $this->with_delivery_owner( $portal_id, $site_id, $finding_id, $id, $token, $now, 'executing', function ( $checkpoint, $row, $now ) use ( $outcome, $verified_item_id ) {
			if ( 'uncertain' === $outcome ) {
				return $this->mark_reconcile( $row['id'], 'uncertain_effect' );
			}
			if ( (int) $row['lease_until_ms'] <= $now ) {
				return $this->mark_reconcile( $row['id'], 'expired_execution' );
			}
			if ( ! $this->delivery_current( $checkpoint, $row, $now ) ) {
				return $this->mark_reconcile( $row['id'], 'executed_stale_evidence' );
			}
			if ( 'ensure_item' === $row['action'] ) {
				if ( null === $verified_item_id || ( null !== $checkpoint['item_id'] && (string) $checkpoint['item_id'] !== (string) $verified_item_id ) ) {
					return $this->mark_reconcile( $row['id'], 'unverified_item' );
				}
				$c = $this->table( 'checkpoint' );
				$this->execute( "UPDATE {$c} SET item_id=? WHERE finding_key=?", array( $verified_item_id, $row['finding_key'] ) );
			} elseif ( null !== $verified_item_id ) {
				return $this->mark_reconcile( $row['id'], 'unverified_item' );
			}
			$o = $this->table( 'outbox' );
			$this->execute( "UPDATE {$o} SET delivery_state='completed',lease_token=NULL,lease_until_ms=NULL WHERE id=?", array( $row['id'] ) );
			return array( 'result' => 'completed' );
		} );
	}

	private function mark_reconcile( $id, $reason ) {
		$o = $this->table( 'outbox' );
		$this->execute( "UPDATE {$o} SET delivery_state='reconcile',lease_token=NULL,lease_until_ms=NULL,hold_version=hold_version+1,hold_reason=? WHERE id=?", array( $reason, $id ) );
		return array( 'result' => 'reconcile' );
	}

	/**
	 * Return the oldest held action and current evidence for an authorized
	 * operator review. No lease tokens, customer data or raw evidence.
	 * The surrounding adapter must authenticate and authorize the reviewer.
	 */
	public function reconciliation_hold( $portal_id, $site_id, $finding_id, $now ) {
		return $this->delivery_transaction( $portal_id, $site_id, $finding_id, $now, function ( $checkpoint, $key, $now ) {
			$o = $this->table( 'outbox' );
			$row = $this->execute( "SELECT * FROM {$o} WHERE finding_key=? AND delivery_state<>'completed' ORDER BY revision,id LIMIT 1 FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || 'reconcile' !== $row['delivery_state'] ) {
				return array( 'result' => 'no_hold' );
			}
			return array(
				'result' => 'reconcile',
				'id' => (string) $row['id'],
				'hold_version' => (int) $row['hold_version'],
				'hold_reason' => $row['hold_reason'],
				'action' => $row['action'],
				'action_revision' => (int) $row['revision'],
				'checkpoint_revision' => (int) $checkpoint['revision'],
				'finding_state' => $checkpoint['finding_state'],
				'review_required' => 1 === (int) $checkpoint['review_required'],
				'valid_until_ms' => (int) $checkpoint['valid_until_ms'],
				'item_id' => null === $checkpoint['item_id'] ? null : (int) $checkpoint['item_id'],
				'attempts' => (int) $row['attempts'],
			);
		} );
	}

	/**
	 * Record an explicit, authorized operator decision using an opaque,
	 * immutable evidence reference. The trusted review adapter must verify
	 * the previous worker is stopped, actual WordPress effect/absence,
	 * ownership, and workflow state before constructing this attestation.
	 * A boolean supplied by a request is NOT proof. No HTTP route exists.
	 *
	 * confirm_effect: effect verified; link only a verified canonical item.
	 * retry_absent: effect proved absent, still current, reset bounded lease.
	 * retire_superseded: effect proved absent and newer evidence reviewed.
	 * The same review ID and canonical decision can be replayed safely.
	 */
	public function reconcile_delivery( $portal_id, $site_id, $finding_id, $id, $review, $now ) {
		if ( ! is_string( $id ) || ! preg_match( '/\A[1-9][0-9]{0,15}\z/', $id ) || (int) $id > 9007199254740991 ||
			! is_array( $review ) || true !== ( $review['worker_stopped'] ?? null ) ||
			! $this->review_identifier( $review['review_id'] ?? null, 128 ) ||
			! $this->review_identifier( $review['actor_id'] ?? null, 64 ) ||
			! $this->review_identifier( $review['evidence_ref'] ?? null, 128 ) ||
			! $this->positive_review_number( $review['hold_version'] ?? null ) ||
			! $this->positive_review_number( $review['checkpoint_revision'] ?? null ) ||
			! array_key_exists( 'expected_item_id', $review ) ||
			( null !== $review['expected_item_id'] && ! $this->positive_review_number( $review['expected_item_id'] ) ) ||
			( isset( $review['verified_item_id'] ) && ! $this->positive_review_number( $review['verified_item_id'] ) ) ||
			! in_array( $review['decision'] ?? null, array( 'confirm_effect', 'retry_absent', 'retire_superseded' ), true ) ) {
			return array( 'result' => 'invalid' );
		}
		$decision = $review['decision'];
		$verified = $review['verified_item_id'] ?? null;
		if ( 'confirm_effect' !== $decision && null !== $verified ) {
			return array( 'result' => 'invalid' );
		}
		return $this->delivery_transaction( $portal_id, $site_id, $finding_id, $now, function ( $checkpoint, $key, $now ) use ( $id, $review, $decision, $verified ) {
			$o = $this->table( 'outbox' );
			$a = $this->table( 'reconciliation' );
			$digest = hash( 'sha256', json_encode( array( $key, $id, $review['review_id'], $review['actor_id'], $review['evidence_ref'], $review['hold_version'], $review['checkpoint_revision'], $review['expected_item_id'], $decision, $verified ) ) );
			$prior = $this->execute( "SELECT payload_digest FROM {$a} WHERE finding_key=? AND review_id=? FOR UPDATE", array( $key, $review['review_id'] ) )->fetchColumn();
			if ( false !== $prior ) {
				return array( 'result' => hash_equals( (string) $prior, $digest ) ? 'review_replay' : 'review_conflict' );
			}
			$row = $this->execute( "SELECT * FROM {$o} WHERE finding_key=? AND delivery_state<>'completed' ORDER BY revision,id LIMIT 1 FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || (string) $row['id'] !== $id || 'reconcile' !== $row['delivery_state'] ) {
				return array( 'result' => 'hold_changed' );
			}
			if ( (string) $row['hold_version'] !== (string) $review['hold_version'] || ! is_string( $row['hold_reason'] ) || '' === $row['hold_reason'] ) {
				return array( 'result' => 'hold_changed' );
			}
			if ( (string) $checkpoint['revision'] !== (string) $review['checkpoint_revision'] ||
				( null === $checkpoint['item_id'] ? null : (string) $checkpoint['item_id'] ) !== ( null === $review['expected_item_id'] ? null : (string) $review['expected_item_id'] ) ||
				(int) $checkpoint['observed_at_ms'] > $now ) {
				return array( 'result' => 'checkpoint_changed' );
			}
			if ( ! in_array( $row['action'], array( 'ensure_item', 'request_triage', 'manual_triage', 'record_recurrence', 'record_verification', 'record_review' ), true ) ||
				(int) $row['revision'] > (int) $checkpoint['revision'] ) {
				return array( 'result' => 'manual_review_required' );
			}
			if ( 'retry_absent' === $decision ) {
				if ( ! $this->delivery_current( $checkpoint, $row, $now ) || ( 'ensure_item' === $row['action'] && null !== $checkpoint['item_id'] ) ) {
					return array( 'result' => 'manual_review_required' );
				}
			} elseif ( 'retire_superseded' === $decision ) {
				if ( (int) $row['revision'] >= (int) $checkpoint['revision'] ) {
					return array( 'result' => 'manual_review_required' );
				}
				// An open unlinked finding must still have a current ensure
				// action before the older, proved-absent action can retire.
				if ( 'ensure_item' === $row['action'] && 'open' === $checkpoint['finding_state'] && null === $checkpoint['item_id'] ) {
					$replacement = $this->execute( "SELECT id FROM {$o} WHERE finding_key=? AND revision=? AND action='ensure_item' AND delivery_state='pending' FOR UPDATE", array( $key, $checkpoint['revision'] ) )->fetchColumn();
					if ( false === $replacement ) {
						return array( 'result' => 'manual_review_required' );
					}
				}
			} elseif ( 'ensure_item' === $row['action'] ) {
				if ( null === $verified || ( null !== $checkpoint['item_id'] && (string) $checkpoint['item_id'] !== (string) $verified ) ) {
					return array( 'result' => 'manual_review_required' );
				}
				$c = $this->table( 'checkpoint' );
				$this->execute( "UPDATE {$c} SET item_id=? WHERE finding_key=?", array( $verified, $key ) );
			} elseif ( null !== $verified ) {
				return array( 'result' => 'manual_review_required' );
			}

			$this->execute( "INSERT INTO {$a} (finding_key,outbox_id,hold_version,action_revision,checkpoint_revision,review_id,actor_id,evidence_ref,decision,hold_reason,prior_attempts,verified_item_id,reviewed_at_ms,payload_digest) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)", array( $key, $id, $row['hold_version'], $row['revision'], $checkpoint['revision'], $review['review_id'], $review['actor_id'], $review['evidence_ref'], $decision, $row['hold_reason'], $row['attempts'], $verified, $now, $digest ) );
			if ( 'retry_absent' === $decision ) {
				$this->execute( "UPDATE {$o} SET delivery_state='pending',attempts=0,available_at_ms=?,hold_reason=NULL,lease_token=NULL,lease_until_ms=NULL WHERE id=?", array( $now, $id ) );
				return array( 'result' => 'requeued' );
			}
			$this->execute( "UPDATE {$o} SET delivery_state='completed',hold_reason=NULL,lease_token=NULL,lease_until_ms=NULL WHERE id=?", array( $id ) );
			return array( 'result' => 'reconciled' );
		} );
	}

	private function positive_review_number( $value ) {
		return is_int( $value ) && $value > 0 && $value <= 9007199254740991;
	}

	private function review_identifier( $value, $max ) {
		return is_string( $value ) && strlen( $value ) <= $max && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/', $value );
	}

	private function delivery_current( $checkpoint, $row, $now ) {
		if ( (string) $row['revision'] !== (string) $checkpoint['revision'] ||
			null === $checkpoint['observed_at_ms'] || (int) $checkpoint['observed_at_ms'] > $now ||
			null === $checkpoint['valid_until_ms'] || (int) $checkpoint['valid_until_ms'] <= $now ) {
			return false;
		}
		$action = $row['action'];
		$target = $row['target_status'];
		if ( 'record_review' === $action ) {
			return 1 === (int) $checkpoint['review_required'] && null === $target;
		}
		if ( 0 !== (int) $checkpoint['review_required'] ) {
			return false;
		}
		if ( 'record_verification' === $action ) {
			return 'resolved' === $checkpoint['finding_state'] && null === $target;
		}
		if ( 'open' !== $checkpoint['finding_state'] ) {
			return false;
		}
		if ( 'ensure_item' === $action ) {
			return null === $target;
		}
		if ( null === $checkpoint['item_id'] ) {
			return false;
		}
		if ( 'request_triage' === $action ) {
			return 'needs_triage' === $target;
		}
		return in_array( $action, array( 'record_recurrence', 'manual_triage' ), true ) && null === $target;
	}

	private function with_delivery_owner( $portal_id, $site_id, $finding_id, $id, $token, $now, $state, $operation ) {
		if ( ! is_string( $id ) || ! preg_match( '/\A[1-9][0-9]{0,15}\z/', $id ) || (int) $id > 9007199254740991 ||
			! is_string( $token ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $token ) ) {
			return array( 'result' => 'invalid' );
		}
		return $this->delivery_transaction( $portal_id, $site_id, $finding_id, $now, function ( $checkpoint, $key, $now ) use ( $id, $token, $state, $operation ) {
			$o = $this->table( 'outbox' );
			$row = $this->execute( "SELECT * FROM {$o} WHERE finding_key=? AND id=? FOR UPDATE", array( $key, $id ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || $state !== $row['delivery_state'] || ! is_string( $row['lease_token'] ) || ! hash_equals( $row['lease_token'], $token ) ) {
				return array( 'result' => 'not_owner' );
			}
			return $operation( $checkpoint, $row, $now );
		} );
	}

	/**
	 * All ingestion and delivery operations lock the checkpoint first and
	 * then its outbox row, so decisions are serialized per finding.
	 */
	private function delivery_transaction( $portal_id, $site_id, $finding_id, $now, $operation ) {
		$key = RWF_Security_Finding::dedupe_key( $portal_id, $site_id, $finding_id );
		if ( null === $key || ! is_int( $now ) || $now < 0 || $now > 9007199254440991 ) {
			return array( 'result' => 'invalid' );
		}
		if ( ! $this->usable ) {
			return array( 'result' => 'storage_unavailable' );
		}
		$started = false;
		try {
			if ( $this->db->inTransaction() || ! $this->db->beginTransaction() ) {
				return array( 'result' => 'storage_unavailable' );
			}
			$started = true;
			$c = $this->table( 'checkpoint' );
			$row = $this->execute( "SELECT * FROM {$c} WHERE finding_key=? FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || $row['portal_id'] !== $portal_id || (string) $row['site_id'] !== (string) $site_id ) {
				return $this->abort( array( 'result' => 'not_found' ) );
			}
			$result = $operation( $row, $key, $now );
			if ( ! $this->db->commit() ) {
				throw new RuntimeException( 'security delivery commit failed' );
			}
			return $result;
		} catch ( Throwable $e ) {
			$this->usable = false;
			try {
				if ( $started && $this->db->inTransaction() ) {
					$this->db->rollBack();
				}
			} catch ( Throwable $ignored ) {
				// Never expose connection details.
			}
			// Commit acknowledgement may have been lost. Never execute a side
			// effect on this result; reopen and reconcile storage first.
			return array( 'result' => 'storage_error' );
		}
	}
}
