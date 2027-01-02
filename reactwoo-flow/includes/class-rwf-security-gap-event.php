<?php
/**
 * Dormant signed gap event (decision RW-AUTH-2027-01-02-02, option A).
 * An operator disposed of one undeliverable API event. The gap takes its
 * place in the strict revision chain, so later events are still accepted.
 * It carries no evidence. No hooks, endpoint or WordPress effects.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-api-event.php';

final class RWF_Security_Gap_Event {
	const SCHEMA = 'security.flow-gap/v1';
	const FIELDS = array( 'schema', 'event_id', 'installation_id', 'portal_site_id', 'finding_id', 'finding_revision', 'previous_revision', 'expected_observed_at_ms', 'observed_at_ms', 'original_event_sha256', 'operation_id' );

	private static function integer( $value, $min, $max ) {
		return is_int( $value ) && $value >= $min && $value <= $max;
	}

	/** Exact canonical bytes only, as emitted by the API. */
	public static function parse( $wire ) {
		if ( ! is_string( $wire ) || '' === $wire || strlen( $wire ) > 2048 ) {
			return null;
		}
		$e = json_decode( $wire, true, 4 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $e ) || self::FIELDS !== array_keys( $e ) ||
			json_encode( $e, JSON_UNESCAPED_SLASHES ) !== $wire || self::SCHEMA !== $e['schema'] ||
			! is_string( $e['installation_id'] ) || ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $e['installation_id'] ) ||
			! self::integer( $e['portal_site_id'], 1, 9007199254740991 ) || ! self::integer( $e['finding_revision'], 1, 9007199254740991 ) ||
			$e['previous_revision'] !== $e['finding_revision'] - 1 ||
			! in_array( $e['finding_id'], array( 'wp.debug_display_policy', 'wp.file_edit_policy', 'wp.admin_https_policy' ), true ) ||
			! self::integer( $e['observed_at_ms'], 0, 8640000000000000 ) ||
			( 0 === $e['previous_revision'] ) !== ( null === $e['expected_observed_at_ms'] ) ||
			( null !== $e['expected_observed_at_ms'] && ( ! self::integer( $e['expected_observed_at_ms'], 0, 8640000000000000 ) || $e['expected_observed_at_ms'] >= $e['observed_at_ms'] ) ) ||
			! is_string( $e['original_event_sha256'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $e['original_event_sha256'] ) ||
			! is_string( $e['operation_id'] ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $e['operation_id'] ) || str_repeat( '0', 32 ) === $e['operation_id'] ||
			! is_string( $e['event_id'] ) || ! hash_equals( hash( 'sha256', implode( '|', array( self::SCHEMA, $e['installation_id'], $e['portal_site_id'], $e['finding_id'], $e['finding_revision'], $e['operation_id'] ) ) ), $e['event_id'] ) ) {
			return null;
		}
		return $e;
	}

	/** An inner event of either kind: a finding, or a gap in its place. */
	public static function parse_inner( $wire ) {
		$event = RWF_Security_API_Event::parse( $wire );
		return null === $event ? self::parse( $wire ) : $event;
	}

	public static function is_gap( $event ) {
		return is_array( $event ) && self::SCHEMA === ( $event['schema'] ?? null );
	}
}
