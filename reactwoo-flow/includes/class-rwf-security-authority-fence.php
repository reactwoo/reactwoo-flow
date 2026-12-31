<?php
/**
 * Dormant, same-connection admission fence. The tables are the proposed
 * shared serialization point, NOT a cache of a remote preflight.
 * No provisioning, activation, route, scheduler or WordPress effects.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RWF_Security_Authority_Fence {
	const SCHEMA = 'connect.security-authority/v1';
	const MAX = 9007199254740991;
	const FIELDS = array( 'schema', 'installation_id', 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch', 'portal_paused', 'credential_generation', 'security_enabled', 'writes_allowed', 'reasons' );

	private static function prefix( $prefix ) {
		return is_string( $prefix ) && 1 === preg_match( '/\A[A-Za-z0-9_]{1,32}\z/', $prefix );
	}

	private static function table( $prefix, $kind ) {
		return $prefix . 'rwf_sec_authority_' . $kind;
	}

	/** DDL only, for explicit isolated fixtures. No runtime caller. */
	public static function schema( $prefix ) {
		if ( ! self::prefix( $prefix ) ) {
			return array();
		}
		$p = self::table( $prefix, 'portal' );
		$i = self::table( $prefix, 'installation' );
		$s = self::table( $prefix, 'site' );
		return array(
			"CREATE TABLE {$p} (id tinyint unsigned NOT NULL, portal_epoch bigint unsigned NOT NULL, paused tinyint unsigned NOT NULL, ready tinyint unsigned NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB",
			"CREATE TABLE {$i} (installation_id varchar(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, credential_generation varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, enabled tinyint unsigned NOT NULL, PRIMARY KEY (installation_id)) ENGINE=InnoDB",
			"CREATE TABLE {$s} (site_id bigint unsigned NOT NULL, installation_id varchar(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, tenant_id bigint unsigned NOT NULL, subscription_id bigint unsigned NOT NULL, site_epoch bigint unsigned NOT NULL, portal_epoch bigint unsigned NOT NULL, credential_generation varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, security_enabled tinyint unsigned NOT NULL, writes_allowed tinyint unsigned NOT NULL, PRIMARY KEY (site_id)) ENGINE=InnoDB",
		);
	}

	private static function positive( $n ) {
		return is_int( $n ) && $n >= 1 && $n <= self::MAX;
	}

	/** Only a strictly typed, affirmative, complete, bound grant is admissible. */
	public static function valid_stamp( $stamp, $scope ) {
		if ( ! is_array( $stamp ) || count( $stamp ) !== count( self::FIELDS ) || array_diff( self::FIELDS, array_keys( $stamp ) ) ||
			self::SCHEMA !== $stamp['schema'] || ! is_array( $scope ) ||
			! is_string( $stamp['installation_id'] ) || ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $stamp['installation_id'] ) ||
			'00000000-0000-0000-0000-000000000000' === $stamp['installation_id'] ||
			! is_string( $stamp['credential_generation'] ) || ! preg_match( '/\A[0-9a-f]{32}\z/', $stamp['credential_generation'] ) ||
			str_repeat( '0', 32 ) === $stamp['credential_generation'] ||
			false !== $stamp['portal_paused'] || true !== $stamp['security_enabled'] || true !== $stamp['writes_allowed'] || array() !== $stamp['reasons'] ) {
			return false;
		}
		foreach ( array( 'portal_site_id', 'tenant_id', 'subscription_id', 'site_epoch', 'portal_epoch' ) as $field ) {
			if ( ! self::positive( $stamp[ $field ] ) ) {
				return false;
			}
		}
		return $stamp['installation_id'] === ( $scope['portal_id'] ?? null ) &&
			$stamp['portal_site_id'] === ( $scope['site_id'] ?? null ) &&
			$stamp['tenant_id'] === ( $scope['customer_user_id'] ?? null ) &&
			$stamp['subscription_id'] === ( $scope['subscription_id'] ?? null ) &&
			$stamp['credential_generation'] === ( $scope['credential_generation'] ?? null );
	}

	private static function stmt( PDO $db, $sql, array $values ) {
		$stmt = $db->prepare( $sql );
		if ( ! $stmt || ! $stmt->execute( $values ) ) {
			throw new RuntimeException( 'authority storage unavailable' );
		}
		return $stmt;
	}

	/** Check transactional engines and unambiguous primary keys on this DB. */
	private static function verify( PDO $db, $prefix ) {
		foreach ( array( 'portal' => 'id', 'installation' => 'installation_id', 'site' => 'site_id' ) as $kind => $key ) {
			$table = self::table( $prefix, $kind );
			$engine = self::stmt( $db, 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', array( $table ) )->fetchColumn();
			if ( ! is_string( $engine ) || 0 !== strcasecmp( 'InnoDB', $engine ) ) {
				return false;
			}
			$index = self::stmt( $db, "SELECT COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX", array( $table ) )->fetchAll( PDO::FETCH_ASSOC );
			if ( 1 !== count( $index ) || $key !== $index[0]['COLUMN_NAME'] || '0' !== (string) $index[0]['NON_UNIQUE'] || null !== $index[0]['SUB_PART'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Called only inside the persistence transaction on its exact PDO.
	 * Lock order: portal -> installation -> site -> finding/history/outbox.
	 * The provider MUST serialize every revoke/grant on these same rows
	 * before source mutations and never publish from a stale preflight.
	 * Missing/unprovisioned/not-ready rows refuse; this class never writes.
	 * Throws on ambiguous storage failure so persistence rolls back.
	 */
	public static function lock_and_match( PDO $db, $prefix, $stamp, $scope ) {
		if ( ! self::prefix( $prefix ) || ! self::valid_stamp( $stamp, $scope ) || ! $db->inTransaction() ||
			'mysql' !== $db->getAttribute( PDO::ATTR_DRIVER_NAME ) || $db->getAttribute( PDO::ATTR_PERSISTENT ) ||
			PDO::ERRMODE_EXCEPTION !== $db->getAttribute( PDO::ATTR_ERRMODE ) || $db->getAttribute( PDO::ATTR_EMULATE_PREPARES ) ||
			! self::verify( $db, $prefix ) ) {
			return false;
		}
		$p = self::table( $prefix, 'portal' );
		$i = self::table( $prefix, 'installation' );
		$s = self::table( $prefix, 'site' );
		$portal = self::stmt( $db, "SELECT portal_epoch,paused,ready FROM {$p} WHERE id=1 FOR UPDATE", array() )->fetch( PDO::FETCH_ASSOC );
		if ( ! $portal || (string) $stamp['portal_epoch'] !== (string) $portal['portal_epoch'] || '0' !== (string) $portal['paused'] || '1' !== (string) $portal['ready'] ) {
			return false;
		}
		$install = self::stmt( $db, "SELECT installation_id,credential_generation,enabled FROM {$i} WHERE installation_id=? FOR UPDATE", array( $stamp['installation_id'] ) )->fetch( PDO::FETCH_ASSOC );
		if ( ! $install || $stamp['installation_id'] !== $install['installation_id'] || $stamp['credential_generation'] !== $install['credential_generation'] || '1' !== (string) $install['enabled'] ) {
			return false;
		}
		$site = self::stmt( $db, "SELECT site_id,installation_id,tenant_id,subscription_id,site_epoch,portal_epoch,credential_generation,security_enabled,writes_allowed FROM {$s} WHERE site_id=? FOR UPDATE", array( $stamp['portal_site_id'] ) )->fetch( PDO::FETCH_ASSOC );
		if ( ! $site || $stamp['installation_id'] !== $site['installation_id'] || $stamp['credential_generation'] !== $site['credential_generation'] ||
			'1' !== (string) $site['security_enabled'] || '1' !== (string) $site['writes_allowed'] ) {
			return false;
		}
		foreach ( array( 'portal_site_id' => 'site_id', 'tenant_id' => 'tenant_id', 'subscription_id' => 'subscription_id', 'site_epoch' => 'site_epoch', 'portal_epoch' => 'portal_epoch' ) as $field => $column ) {
			if ( (string) $stamp[ $field ] !== (string) $site[ $column ] ) {
				return false;
			}
		}
		return true;
	}
}
