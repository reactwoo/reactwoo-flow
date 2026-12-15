<?php
/**
 * Security finding identity helpers.
 *
 * @package ReactWoo_Flow
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RWF_Security_Finding {
	/**
	 * Build an opaque site-scoped key from trusted, canonical finding identity.
	 *
	 * @param int    $site_id Managed site ID.
	 * @param string $finding_id Canonical finding identifier.
	 * @return string|null Key, or null for invalid inputs.
	 */
	public static function dedupe_key( $site_id, $finding_id ) {
		if ( ! is_int( $site_id ) || $site_id <= 0 || ! is_string( $finding_id ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $finding_id ) ) {
			return null;
		}

		return 'security:' . hash( 'sha256', $site_id . ':' . $finding_id );
	}
}
