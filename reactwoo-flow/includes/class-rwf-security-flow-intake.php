<?php
/**
 * Draft bridge from the security outbox to existing Flow intake.
 * No hooks, routes, scheduling or upstream authentication are registered.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-persistence.php';

final class RWF_Security_Flow_Intake {
	/**
	 * Portal-owned local scope, not request data. The integration MUST
	 * validate that this is the current local portal, site owner and
	 * subscription, and re-check ownership before invoking write methods.
	 * Never use a customer-supplied site/user ID or raw URL.
	 */
	private static function scope_key( $scope, $finding_id ) {
		if ( ! is_array( $scope ) ||
			! is_int( $scope['customer_user_id'] ?? null ) || $scope['customer_user_id'] <= 0 || $scope['customer_user_id'] > 9007199254740991 ||
			! is_int( $scope['subscription_id'] ?? null ) || $scope['subscription_id'] <= 0 || $scope['subscription_id'] > 9007199254740991 ) {
			return null;
		}
		return RWF_Security_Finding::dedupe_key( $scope['portal_id'] ?? null, $scope['site_id'] ?? null, $finding_id );
	}

	/**
	 * Only the three implemented native controls can create new work
	 * here. Content is fixed, redacted and does not imply exploitation.
	 * No arbitrary titles, descriptions, priority, URLs or logs are accepted.
	 */
	public static function control_args( $scope, $finding_id ) {
		$key = self::scope_key( $scope, $finding_id );
		$controls = array(
			'wp.debug_display_policy' => array(
				'Review WordPress debug display',
				'The effective WordPress debug-display policy is not recommended. Review the configuration and disable public debug display if appropriate; retain protected logging if required. This finding does not prove that errors or sensitive information were exposed. Verify the effective policy after any approved change.',
			),
			'wp.admin_https_policy' => array(
				'Review WordPress administrator HTTPS policy',
				'The observed WordPress configuration does not enforce HTTPS for administration. Verify TLS and trusted proxy behaviour before enabling the recommended administrator HTTPS policy. This finding does not prove that credentials or traffic were exposed. Recheck effective access after any approved change.',
			),
			'wp.file_edit_policy' => array(
				'Review WordPress dashboard file editing',
				'Dashboard file editing is not disabled in the observed configuration. Review whether disabling it is compatible with the site administration workflow. This does not prove unauthorized access. Verify the effective policy after any approved change.',
			),
		);
		if ( null === $key || ! isset( $controls[ $finding_id ] ) ) {
			return null;
		}
		return array(
			'title' => $controls[ $finding_id ][0],
			'description' => $controls[ $finding_id ][1],
			'source' => 'system_event',
			'item_type' => 'security_issue',
			'product' => 'managed_maintenance',
			'priority' => 'low',
			'customer_user_id' => $scope['customer_user_id'],
			'subscription_id' => $scope['subscription_id'],
			'managed_site_id' => $scope['site_id'],
			'reporter' => 'ReactWoo security assessment',
			'dedupe_key' => $key,
			'notify' => false,
		);
	}

	/**
	 * Reconstruct PR #65's existing event key from its authenticated
	 * Wordfence internal ID and exact component tuple, never a CVE/title or
	 * installed version. A legacy key is only a candidate, not proof that
	 * an item is the same finding (the historical hash is truncated).
	 */
	public static function legacy_key( $scope, $vendor_id, $type, $slug ) {
		if ( null === self::scope_key( $scope, 'wp.component_advisory' ) ||
			! is_string( $vendor_id ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $vendor_id ) ||
			! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ||
			! is_string( $slug ) || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/', $slug ) ||
			( 'core' === $type && 'wordpress' !== $slug ) ) {
			return null;
		}
		return 'hub:vuln_found:' . $scope['site_id'] . ':' . substr( hash( 'sha256', $vendor_id . '|' . $type . ':' . $slug ), 0, 16 );
	}

	public static function inspect_control( $scope, $finding_id ) {
		$args = self::control_args( $scope, $finding_id );
		if ( null === $args ) {
			return array( 'result' => 'invalid' );
		}
		return self::inspect_key( $scope, $args['dedupe_key'], false );
	}

	/**
	 * Local portal only. Do not automatically adopt or rewrite this key.
	 * An authenticated receipt or operator-reviewed exact advisory mapping
	 * must establish identity before a later reconciliation can link it.
	 * No legacy incident creation path exists here.
	 */
	public static function inspect_legacy( $scope, $vendor_id, $type, $slug ) {
		$key = self::legacy_key( $scope, $vendor_id, $type, $slug );
		if ( null === $key ) {
			return array( 'result' => 'invalid' );
		}
		$result = self::inspect_key( $scope, $key, true );
		if ( 'matched' === $result['result'] ) {
			$result['result'] = 'legacy_candidate';
		}
		return $result;
	}

	private static function inspect_key( $scope, $key, $legacy ) {
		// Include trash and drafts: an unfinished or trashed matching item
		// is a reconciliation problem, not permission to create a duplicate.
		$query = new WP_Query( array(
			'post_type' => RWF_CPT::POST_TYPE,
			'post_status' => array_values( get_post_stati() ),
			'posts_per_page' => 2,
			'fields' => 'ids',
			'no_found_rows' => true,
			'suppress_filters' => true,
			'meta_query' => array( array( 'key' => RWF_CPT::meta_key( 'dedupe_key' ), 'value' => $key ) ),
		) );
		$ids = array_values( array_unique( array_map( 'intval', $query->posts ) ) );
		if ( count( $ids ) > 1 ) {
			return array( 'result' => 'ambiguous' );
		}
		if ( empty( $ids ) ) {
			return array( 'result' => 'missing' );
		}
		$id = $ids[0];
		$post = get_post( $id );
		if ( ! $post || RWF_CPT::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ||
			! self::exact_meta( $id, 'dedupe_key', $key ) ||
			! self::exact_meta( $id, 'managed_site_id', (string) $scope['site_id'] ) ||
			! self::exact_meta( $id, 'customer_user_id', (string) $scope['customer_user_id'] ) ||
			! self::exact_meta( $id, 'subscription_id', (string) $scope['subscription_id'] ) ||
			! self::exact_meta( $id, 'source', 'system_event' ) ||
			! self::exact_meta( $id, 'product', 'managed_maintenance' ) ||
			! self::exact_meta( $id, 'item_type', $legacy ? 'bug_report' : 'security_issue' ) ) {
			return array( 'result' => 'ownership_or_state_mismatch' );
		}
		$status = RWF_CPT::get_meta( $id, 'status' );
		if ( ! isset( RWF_CPT::get_statuses()[ $status ] ) || ! self::exact_meta( $id, 'status', $status ) ) {
			return array( 'result' => 'ownership_or_state_mismatch' );
		}
		return array( 'result' => 'matched', 'item_id' => $id, 'status' => $status );
	}

	private static function exact_meta( $id, $field, $expected ) {
		$values = get_post_meta( $id, RWF_CPT::meta_key( $field ), false );
		return is_array( $values ) && 1 === count( $values ) && is_scalar( $values[0] ) && (string) $values[0] === $expected;
	}

	/**
	 * Execute ONLY a leased ensure_item for the three singleton controls.
	 * The trusted caller supplies a freshly verified local scope and the
	 * claim from the store. No customer endpoints should call this.
	 * A separate non-expiring create guard deliberately survives uncertain
	 * effects; never clear it unless a reviewer has proved worker exit
	 * and reconciled partial WordPress writes. No automatic stale takeover.
	 */
	public static function ensure_control( RWF_Security_Persistence $store, $scope, $finding_id, $claim, $clock ) {
		$args = self::control_args( $scope, $finding_id );
		if ( null === $args || ! is_array( $claim ) || 'claimed' !== ( $claim['result'] ?? null ) ||
			'ensure_item' !== ( $claim['action'] ?? null ) || ! isset( $claim['id'], $claim['token'] ) || ! is_callable( $clock ) ) {
			return array( 'result' => 'invalid' );
		}
		$now = $clock();
		$begin = $store->begin_delivery( $scope['portal_id'], $scope['site_id'], $finding_id, $claim['id'], $claim['token'], $now );
		if ( 'executing' !== $begin['result'] ) {
			return $begin;
		}
		$finish = static function ( $outcome, $item = null ) use ( $store, $scope, $finding_id, $claim, $clock ) {
			return $store->finish_delivery( $scope['portal_id'], $scope['site_id'], $finding_id, $claim['id'], $claim['token'], $clock(), $outcome, $item );
		};
		$lock = 'rwf_security_create_' . hash( 'sha256', $args['dedupe_key'] );
		try {
			if ( 'ensure_item' !== $begin['action'] || null !== $begin['target_status'] ) {
				return $finish( 'uncertain' );
			}
			// Acquire even when adopting a match: a retained guard signals
			// a previous incomplete creation and must be investigated.
			$guard = bin2hex( random_bytes( 32 ) );
			if ( ! add_option( $lock, $guard, '', 'no' ) ) {
				return $finish( 'uncertain' );
			}
			$existing = self::inspect_control( $scope, $finding_id );
			if ( 'missing' === $existing['result'] ) {
				if ( null !== $begin['item_id'] ) {
					return $finish( 'uncertain' );
				}
				$created = RWF_Intake::create_item( $args );
				if ( is_wp_error( $created ) || ! is_array( $created ) || empty( $created['item_id'] ) ) {
					return $finish( 'uncertain' );
				}
				$existing = self::inspect_control( $scope, $finding_id );
				if ( 'matched' !== $existing['result'] || (string) $existing['item_id'] !== (string) $created['item_id'] ) {
					return $finish( 'uncertain' );
				}
			}
			if ( 'matched' !== $existing['result'] ||
				( null !== $begin['item_id'] && (string) $begin['item_id'] !== (string) $existing['item_id'] ) ||
				in_array( $existing['status'], array( 'resolved', 'closed', 'duplicate', 'wont_fix', 'released' ), true ) ) {
				return $finish( 'uncertain' );
			}
			$result = $finish( 'completed', $existing['item_id'] );
			// Acknowledgement and verified ownership must both have succeeded.
			// A failed or ambiguous acknowledgement retains the create guard.
			if ( 'completed' === $result['result'] ) {
				try {
					if ( $guard !== get_option( $lock ) || ! delete_option( $lock ) ) {
						$result['guard_retained'] = true;
					}
				} catch ( Throwable $ignored ) {
					$result['guard_retained'] = true;
				}
			}
			return $result;
		} catch ( Throwable $e ) {
			// Do not retry WordPress effects or expose exception text.
			return $finish( 'uncertain' );
		}
	}
}
