<?php
/** Dormant candidate authority envelope; no route or signing-key resolver. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-api-event.php';
require_once __DIR__ . '/class-rwf-security-gap-event.php';
require_once __DIR__ . '/class-rwf-security-authority-fence.php';

final class RWF_Security_Fenced_Event {
	const SCHEMA = 'security.flow-authority-envelope/v1';

	/**
	 * Inner v1 bytes are retained, not reserialized. The future signed
	 * transport must authenticate the ENTIRE outer envelope and its key
	 * generation. Not compatible with the frozen v1 route/signature.
	 */
	public static function parse( $wire, $scope ) {
		if ( ! is_string( $wire ) || '' === $wire || strlen( $wire ) > 4096 ) {
			return null;
		}
		$e = json_decode( $wire, true, 12 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $e ) || array( 'schema', 'event', 'authority' ) !== array_keys( $e ) ||
			self::SCHEMA !== $e['schema'] || json_encode( $e, JSON_UNESCAPED_SLASHES ) !== $wire ||
			! RWF_Security_Authority_Fence::valid_stamp( $e['authority'], $scope ) ) {
			return null;
		}
		$event = RWF_Security_Gap_Event::parse_inner( $e['event'] );
		if ( null === $event || $event['installation_id'] !== $e['authority']['installation_id'] || $event['portal_site_id'] !== $e['authority']['portal_site_id'] ) {
			return null;
		}
		// Two digests (decision RW-AUTH-2027-01-01-01, option A):
		// - payload_sha256: the exact OUTER bytes; binds transport and ACK.
		// - event_sha256: the exact INNER v1 event bytes; the replay identity.
		// The inner event carries installation, site, finding, revision and
		// event_id, so the same inner bytes re-stamped with current authority
		// replay (after a lost ACK), while any other inner bytes conflict.
		return array( 'event' => $event, 'authority' => $e['authority'], 'payload_sha256' => hash( 'sha256', $wire ), 'event_sha256' => hash( 'sha256', $e['event'] ) );
	}

	/**
	 * Server-only seam for already-authenticated bytes and verified scope.
	 * No ACK is emitted by this primitive. A later versioned signer must
	 * correlate the accepted/replay outcome to the exact outer digest and
	 * the authenticated attempt; never sign a v1 ACK for this envelope.
	 */
	public static function accept_authenticated( RWF_Security_Persistence $store, $wire, $scope, $linked_item, $now ) {
		$parsed = self::parse( $wire, $scope );
		if ( null === $parsed || ! is_int( $now ) || $now < 1 || $now > 8640000000000000 ) {
			return array( 'result' => 'invalid' );
		}
		$e = $parsed['event'];
		if ( RWF_Security_Gap_Event::is_gap( $e ) ) {
			return array( 'result' => $store->accept_gap_fenced( $e, $parsed['event_sha256'], $now, $parsed['authority'], $scope ) );
		}
		$result = $store->accept_fenced( $e['installation_id'], $e['portal_site_id'], $e['finding_id'],
			$e['projection'], $e['source_revision'], $e['expected_observed_at_ms'], $linked_item, $now,
			array( 'previous_revision' => $e['previous_revision'], 'payload_sha256' => $parsed['event_sha256'] ), // Replay identity: inner event bytes.
			$parsed['authority'], $scope );
		return array( 'result' => $result );
	}
}
