<?php
/** Transactional security observation store; not wired to any runtime hook. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-finding.php';
require_once __DIR__ . '/class-rwf-security-migration.php';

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
			if ( PHP_INT_SIZE < 8 || 3 !== count( RWF_Security_Storage::schema( $prefix ) ) ||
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
	 */
	public function accept( $portal_id, $site_id, $finding_id, $projection, $source_revision, $expected_observed_at, $linked_item, $now ) {
		if ( ! $this->usable ) {
			return 'storage_unavailable';
		}
		if ( ! is_string( $source_revision ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $source_revision ) ||
			( null !== $expected_observed_at && ( ! is_int( $expected_observed_at ) || $expected_observed_at < 0 || $expected_observed_at > 9007199254740991 ) ) ||
			( null !== $linked_item && ( ! is_array( $linked_item ) || ! is_int( $linked_item['id'] ?? null ) || $linked_item['id'] <= 0 || ! is_string( $linked_item['status'] ?? null ) ) ) ) {
			return 'invalid';
		}
		$status = $linked_item['status'] ?? null;
		$plan = RWF_Security_Finding::plan_workflow_update( $portal_id, $site_id, $finding_id, $projection, null, $status, $now );
		if ( null === $plan ) {
			return 'invalid';
		}

		$key = $plan['dedupe_key'];
		$observed = $plan['observed_at_ms'];
		$valid = $plan['valid_until_ms'];
		$review = $plan['review_required'] ? 1 : 0;
		// Digest only canonical redacted evidence fields, not item state,
		// request metadata, secrets or an entire upstream payload.
		$digest = hash( 'sha256', json_encode( array( $key, $observed, $valid, $plan['decision'], $plan['finding_state'], $review, $source_revision ) ) );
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
			$this->execute( "INSERT INTO {$c} (finding_key,portal_id,site_id,finding_state,review_required,revision) VALUES (?,?,?,'unconfirmed',0,0) ON DUPLICATE KEY UPDATE finding_key=finding_key", array( $key, $portal_id, $site_id ) );
			$row = $this->execute( "SELECT portal_id,site_id,observed_at_ms,item_id,revision FROM {$c} WHERE finding_key=? FOR UPDATE", array( $key ) )->fetch( PDO::FETCH_ASSOC );
			if ( ! $row || $row['portal_id'] !== $portal_id || (string) $row['site_id'] !== (string) $site_id ) {
				return $this->abort( 'scope_mismatch' );
			}
			$prior = $this->execute( "SELECT payload_digest FROM {$h} WHERE finding_key=? AND observed_at_ms=? FOR UPDATE", array( $key, $observed ) )->fetchColumn();
			if ( false !== $prior ) {
				return $this->abort( hash_equals( (string) $prior, $digest ) ? 'replay' : 'conflict' );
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
			if ( (int) $row['id'] > 9007199254740991 || 'executing' === $state || ! in_array( $state, array( 'pending', 'claimed' ), true ) ||
				! $this->delivery_current( $checkpoint, $row, $now ) || (int) $row['attempts'] >= 3 ) {
				return $this->mark_reconcile( $row['id'] );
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
				return $this->mark_reconcile( $row['id'] );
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
			if ( 'uncertain' === $outcome || (int) $row['lease_until_ms'] <= $now || ! $this->delivery_current( $checkpoint, $row, $now ) ) {
				return $this->mark_reconcile( $row['id'] );
			}
			if ( 'ensure_item' === $row['action'] ) {
				if ( null === $verified_item_id || ( null !== $checkpoint['item_id'] && (string) $checkpoint['item_id'] !== (string) $verified_item_id ) ) {
					return $this->mark_reconcile( $row['id'] );
				}
				$c = $this->table( 'checkpoint' );
				$this->execute( "UPDATE {$c} SET item_id=? WHERE finding_key=?", array( $verified_item_id, $row['finding_key'] ) );
			} elseif ( null !== $verified_item_id ) {
				return $this->mark_reconcile( $row['id'] );
			}
			$o = $this->table( 'outbox' );
			$this->execute( "UPDATE {$o} SET delivery_state='completed',lease_token=NULL,lease_until_ms=NULL WHERE id=?", array( $row['id'] ) );
			return array( 'result' => 'completed' );
		} );
	}

	private function mark_reconcile( $id ) {
		$o = $this->table( 'outbox' );
		$this->execute( "UPDATE {$o} SET delivery_state='reconcile',lease_token=NULL,lease_until_ms=NULL WHERE id=?", array( $id ) );
		return array( 'result' => 'reconcile' );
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
