<?php
/**
 * Dormant Security Core API -> Flow contract adapter.
 * No hooks, endpoint, credentials, scheduling or WordPress effects.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-persistence.php';

final class RWF_Security_API_Event {
	const SCHEMA = 'security.flow-finding/v1';
	const ACK_SCHEMA = 'security.flow-finding-ack/v1';

	private static function exact_keys( $value, $keys ) {
		return is_array( $value ) && count( $keys ) === count( $value ) && ! array_diff( $keys, array_keys( $value ) );
	}
	private static function integer( $value, $min = 0, $max = 9007199254740991 ) {
		return is_int( $value ) && $value >= $min && $value <= $max;
	}

	/**
	 * Parse the canonical exact UTF-8 JSON emitted by the API's JSON.stringify.
	 * Round-trip equality rejects duplicate keys, whitespace/escape aliases,
	 * floats and reserialization differences. Exact bytes are hashed separately.
	 * No caller-supplied verification, free text, arbitrary control or resolve.
	 */
	public static function parse( $wire ) {
		if ( ! is_string( $wire ) || strlen( $wire ) > 2048 || '' === $wire ) {
			return null;
		}
		$e = json_decode( $wire, true, 8 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! self::exact_keys( $e, array( 'schema', 'event_id', 'installation_id', 'portal_site_id', 'finding_id', 'finding_revision', 'previous_revision', 'expected_observed_at_ms', 'source_revision', 'projection' ) ) ||
			json_encode( $e, JSON_UNESCAPED_SLASHES ) !== $wire ||
			self::SCHEMA !== $e['schema'] || 'native-policy.v1.1' !== $e['source_revision'] ||
			! is_string( $e['installation_id'] ) || ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $e['installation_id'] ) ||
			! self::integer( $e['portal_site_id'], 1 ) || ! self::integer( $e['finding_revision'], 1 ) ||
			! self::integer( $e['previous_revision'] ) || $e['previous_revision'] !== $e['finding_revision'] - 1 ||
			! in_array( $e['finding_id'], array( 'wp.debug_display_policy', 'wp.file_edit_policy', 'wp.admin_https_policy' ), true ) ||
			! is_string( $e['event_id'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $e['event_id'] ) ||
			! hash_equals( hash( 'sha256', implode( '|', array( self::SCHEMA, $e['installation_id'], $e['portal_site_id'], $e['finding_id'], $e['finding_revision'] ) ) ), $e['event_id'] ) ) {
			return null;
		}
		$p = $e['projection'];
		if ( ! self::exact_keys( $p, array( 'accepted', 'decision', 'checkpoint' ) ) || true !== $p['accepted'] ||
			! in_array( $p['decision'], array( 'open', 'retain', 'reopen', 'review' ), true ) ||
			! self::exact_keys( $p['checkpoint'], array( 'state', 'lastObservedAt', 'validUntil', 'reviewRequired' ) ) ) {
			return null;
		}
		$c = $p['checkpoint'];
		if ( ! in_array( $c['state'], array( 'open', 'resolved', 'unconfirmed' ), true ) ||
			! self::integer( $c['lastObservedAt'], 0, 8640000000000000 ) || ! self::integer( $c['validUntil'], 1, 8640000000000000 ) ||
			$c['validUntil'] <= $c['lastObservedAt'] ||
			$c['reviewRequired'] !== ( 'review' === $p['decision'] ) ||
			( 'review' !== $p['decision'] && 'open' !== $c['state'] ) ||
			( 0 === $e['previous_revision'] ) !== ( null === $e['expected_observed_at_ms'] ) ||
			( null !== $e['expected_observed_at_ms'] && ( ! self::integer( $e['expected_observed_at_ms'], 0, 8640000000000000 ) || $e['expected_observed_at_ms'] >= $c['lastObservedAt'] ) ) ) {
			return null;
		}
		return $e;
	}

	/**
	 * Server-only seam. Caller MUST authenticate API delivery, validate
	 * current installation/site/owner/entitlement independently and provide
	 * an ownership-verified linked item snapshot (or null). The scope is NOT
	 * authentication. A production authority adapter must fence revocation
	 * at commit; do not register an HTTP route or accept client scope here.
	 * Return a wire ACK only for a committed transaction or exact replay.
	 */
	public static function accept( RWF_Security_Persistence $store, $wire, $scope, $linked_item, $now ) {
		$event = self::parse( $wire );
		if ( null === $event || ! self::integer( $now, 1, 8640000000000000 ) ) {
			return array( 'result' => 'invalid' );
		}
		if ( ! is_array( $scope ) || ( $scope['portal_id'] ?? null ) !== $event['installation_id'] ||
			( $scope['site_id'] ?? null ) !== $event['portal_site_id'] ||
			! self::integer( $scope['customer_user_id'] ?? null, 1 ) || ! self::integer( $scope['subscription_id'] ?? null, 1 ) ) {
			return array( 'result' => 'scope_mismatch' );
		}
		$digest = hash( 'sha256', $wire );
		$result = $store->accept( $event['installation_id'], $event['portal_site_id'], $event['finding_id'],
			$event['projection'], $event['source_revision'], $event['expected_observed_at_ms'], $linked_item, $now,
			array( 'previous_revision' => $event['previous_revision'], 'payload_sha256' => $digest ) );
		if ( ! in_array( $result, array( 'accepted', 'replay' ), true ) ) {
			return array( 'result' => $result );
		}
		return array( 'result' => $result, 'ack' => array(
			'schema' => self::ACK_SCHEMA,
			'event_id' => $event['event_id'],
			'payload_sha256' => $digest,
			'outcome' => $result,
		) );
	}
}
