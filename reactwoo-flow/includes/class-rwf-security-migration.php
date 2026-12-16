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
		if ( count( $ddl ) !== 4 ) {
			return false;
		}
		foreach ( $ddl as $sql ) {
			if ( false === $db->query( preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql ) ) ) {
				return false;
			}
		}
		return self::verify( $db );
	}

	/** Check actual engine, column shape and exact unique index column order. */
	public static function verify( $db ) {
		$prefix = $db->prefix ?? null;
		if ( count( RWF_Security_Storage::schema( $prefix ) ) !== 4 ) {
			return false;
		}
		$required = array(
			'rwf_sec_checkpoint' => array( 'PRIMARY' => array( 'finding_key' ) ),
			'rwf_sec_history' => array( 'PRIMARY' => array( 'finding_key', 'observed_at_ms' ) ),
			'rwf_sec_outbox' => array( 'PRIMARY' => array( 'id' ), 'finding_action' => array( 'finding_key', 'revision', 'action' ) ),
			'rwf_sec_reconciliation' => array( 'PRIMARY' => array( 'id' ), 'finding_review' => array( 'finding_key', 'review_id' ), 'action_hold' => array( 'outbox_id', 'hold_version' ) ),
		);
		$definitions = array_combine( array_keys( $required ), RWF_Security_Storage::schema( $prefix ) );
		foreach ( $required as $suffix => $indexes ) {
			$table = $prefix . $suffix;
			$engine = $db->get_var( $db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( ! is_string( $engine ) || 0 !== strcasecmp( $engine, 'InnoDB' ) ) {
				return false;
			}
			if ( ! self::verify_columns( $db, $table, $definitions[ $suffix ] ) ) {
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

	/**
	 * Check the controlled DDL's column types against actual metadata.
	 * Integer display widths differ between MySQL and MariaDB; ignore those
	 * widths only, not signedness, character length, nullability or collation.
	 */
	private static function verify_columns( $db, $table, $definition ) {
		$expected = array();
		foreach ( explode( "\n", $definition ) as $line ) {
			if ( ! preg_match( '/^\s*([a-z_][a-z_0-9]*) (char\(\d+\)|varchar\(\d+\)|(?:bigint|tinyint|int) unsigned)(?=\s)/', $line, $match ) ) {
				continue;
			}
			$expected[ $match[1] ] = array(
				'type' => $match[2],
				'nullable' => false === strpos( $line, 'NOT NULL' ),
				'ascii' => false !== strpos( $line, 'COLLATE ascii_bin' ),
				'auto' => false !== strpos( $line, 'AUTO_INCREMENT' ),
			);
		}
		$columns = $db->get_results( "SHOW FULL COLUMNS FROM `{$table}`", 'ARRAY_A' );
		if ( empty( $expected ) || ! is_array( $columns ) || count( $columns ) !== count( $expected ) ) {
			return false;
		}
		foreach ( $columns as $column ) {
			$name = $column['Field'] ?? '';
			if ( ! isset( $expected[ $name ] ) ) {
				return false;
			}
			$spec = $expected[ $name ];
			$type = preg_replace( '/^(bigint|tinyint|int)\(\d+\)/', '$1', strtolower( (string) ( $column['Type'] ?? '' ) ) );
			if ( $type !== $spec['type'] ||
				( $spec['nullable'] ? 'YES' : 'NO' ) !== ( $column['Null'] ?? null ) ||
				( $spec['auto'] ? 'auto_increment' : '' ) !== ( $column['Extra'] ?? null ) ||
				( $spec['ascii'] && 'ascii_bin' !== ( $column['Collation'] ?? null ) ) ) {
				return false;
			}
			unset( $expected[ $name ] );
		}
		return empty( $expected );
	}
}
