<?php
/** Explicit schema installer; deliberately not registered on activation. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-rwf-security-storage.php';

class RWF_Security_Migration {
	/**
	 * Install missing tables only, then inspect actual schema. Never alter
	 * existing tables automatically. Caller must serialize maintenance,
	 * authorize the operation and keep ingestion disabled until verified.
	 * @param object $db WordPress database adapter.
	 * @return bool True only when the required storage constraints exist.
	 */
	public static function install( $db ) {
		$prefix = $db->prefix ?? null;
		$ddl = RWF_Security_Storage::schema( $prefix );
		if ( count( $ddl ) !== 3 ) {
			return false;
		}
		foreach ( $ddl as $sql ) {
			if ( false === $db->query( preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql ) ) ) {
				return false;
			}
		}
		return self::verify( $db );
	}

	/** Check actual engine and exact unique index column order. */
	public static function verify( $db ) {
		$prefix = $db->prefix ?? null;
		if ( count( RWF_Security_Storage::schema( $prefix ) ) !== 3 ) {
			return false;
		}
		$required = array(
			'rwf_sec_checkpoint' => array( 'PRIMARY' => array( 'finding_key' ) ),
			'rwf_sec_history' => array( 'PRIMARY' => array( 'finding_key', 'observed_at_ms' ) ),
			'rwf_sec_outbox' => array( 'PRIMARY' => array( 'id' ), 'finding_action' => array( 'finding_key', 'revision', 'action' ) ),
		);
		foreach ( $required as $suffix => $indexes ) {
			$table = $prefix . $suffix;
			$engine = $db->get_var( $db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( ! is_string( $engine ) || 0 !== strcasecmp( $engine, 'InnoDB' ) ) {
				return false;
			}
			$rows = $db->get_results( "SHOW INDEX FROM `{$table}`", 'ARRAY_A' );
			if ( ! is_array( $rows ) ) {
				return false;
			}
			$actual = array();
			foreach ( $rows as $row ) {
				if ( isset( $row['Non_unique'], $row['Key_name'], $row['Seq_in_index'], $row['Column_name'] ) && '0' === (string) $row['Non_unique'] && empty( $row['Sub_part'] ) ) {
					$actual[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = $row['Column_name'];
				}
			}
			foreach ( $indexes as $name => $columns ) {
				if ( ! isset( $actual[ $name ] ) ) {
					return false;
				}
				ksort( $actual[ $name ] );
				if ( array_values( $actual[ $name ] ) !== $columns ) {
					return false;
				}
			}
		}
		return true;
	}
}
