<?php
/** Draft storage schema. No activation or migration hooks. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RWF_Security_Storage {
	/**
	 * Generate DDL for an explicitly selected WordPress site prefix.
	 * No SQL is executed. Migration runner must verify InnoDB and indexes.
	 */
	public static function schema( $prefix ) {
		if ( ! is_string( $prefix ) || ! preg_match( '/\A[A-Za-z0-9_]{1,40}\z/', $prefix ) ) {
			return array();
		}
		$c = $prefix . 'rwf_sec_checkpoint';
		$h = $prefix . 'rwf_sec_history';
		$o = $prefix . 'rwf_sec_outbox';
		$a = $prefix . 'rwf_sec_reconciliation';
		return array(
			"CREATE TABLE {$c} (
				finding_key char(73) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				portal_id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				site_id bigint unsigned NOT NULL,
				observed_at_ms bigint unsigned DEFAULT NULL,
				valid_until_ms bigint unsigned DEFAULT NULL,
				finding_state varchar(16) NOT NULL DEFAULT 'unconfirmed',
				review_required tinyint unsigned NOT NULL DEFAULT 0,
				item_id bigint unsigned DEFAULT NULL,
				revision bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY (finding_key),
				KEY portal_site (portal_id,site_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE {$h} (
				finding_key char(73) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				observed_at_ms bigint unsigned NOT NULL,
				valid_until_ms bigint unsigned NOT NULL,
				decision varchar(16) NOT NULL,
				finding_state varchar(16) NOT NULL,
				review_required tinyint unsigned NOT NULL,
				source_revision varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				payload_digest char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				PRIMARY KEY (finding_key,observed_at_ms)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE {$o} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				finding_key char(73) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				revision bigint unsigned NOT NULL,
				action varchar(32) NOT NULL,
				target_status varchar(32) DEFAULT NULL,
				delivery_state varchar(16) NOT NULL DEFAULT 'pending',
				attempts int unsigned NOT NULL DEFAULT 0,
				available_at_ms bigint unsigned NOT NULL,
				lease_until_ms bigint unsigned DEFAULT NULL,
				lease_token char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
				hold_version bigint unsigned NOT NULL DEFAULT 0,
				hold_reason varchar(32) DEFAULT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY finding_action (finding_key,revision,action),
				KEY ready (delivery_state,available_at_ms)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE {$a} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				finding_key char(73) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				outbox_id bigint unsigned NOT NULL,
				hold_version bigint unsigned NOT NULL,
				action_revision bigint unsigned NOT NULL,
				checkpoint_revision bigint unsigned NOT NULL,
				review_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				actor_id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				evidence_ref varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				decision varchar(32) NOT NULL,
				hold_reason varchar(32) NOT NULL,
				prior_attempts int unsigned NOT NULL,
				verified_item_id bigint unsigned DEFAULT NULL,
				reviewed_at_ms bigint unsigned NOT NULL,
				payload_digest char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY finding_review (finding_key,review_id),
				UNIQUE KEY action_hold (outbox_id,hold_version)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		);
	}
}
