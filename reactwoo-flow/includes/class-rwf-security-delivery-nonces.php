<?php
/**
 * Dormant durable nonce store for authenticated security delivery attempts.
 * No connection creation, migration execution, runtime hooks or pruning job.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RWF_Security_Delivery_Nonces {
	const RETENTION_SECONDS = 120; // >=66s request window, with additional margin.
	private $db;
	private $table;
	private $usable = true;

	private function __construct( PDO $db, $name ) {
		$this->db = $db;
		$this->table = '`' . $name . '`';
	}

	private static function name( $prefix ) {
		return is_string( $prefix ) && preg_match( '/\A[A-Za-z0-9_]{1,40}\z/', $prefix )
			? $prefix . 'rwf_sec_nonce' : null;
	}

	/** DDL for a separately approved migration only; never executed here. */
	public static function schema( $prefix ) {
		$name = self::name( $prefix );
		if ( null === $name ) {
			return null;
		}
		return "CREATE TABLE {$name} (
			installation_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			nonce char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			expires_at datetime(6) NOT NULL,
			PRIMARY KEY (installation_id,nonce),
			KEY expiry (expires_at)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
	}

	private static function query( PDO $db, $sql, $params ) {
		$stmt = $db->prepare( $sql );
		if ( ! $stmt || ! $stmt->execute( $params ) ) {
			throw new RuntimeException( 'nonce_storage_unavailable' );
		}
		return $stmt;
	}

	/**
	 * Dedicated non-reconnecting non-persistent PDO, autocommit enabled.
	 * Verify exact durable engine/column/index prerequisites on this connection.
	 * No concurrent DDL or other use of the connection. Never use a cache.
	 */
	public static function open( PDO $db, $prefix ) {
		$name = self::name( $prefix );
		try {
			if ( null === $name || 'mysql' !== $db->getAttribute( PDO::ATTR_DRIVER_NAME ) ||
				$db->getAttribute( PDO::ATTR_PERSISTENT ) || $db->getAttribute( PDO::ATTR_EMULATE_PREPARES ) ||
				PDO::ERRMODE_EXCEPTION !== $db->getAttribute( PDO::ATTR_ERRMODE ) ||
				$db->inTransaction() || '1' !== (string) $db->query( 'SELECT @@session.autocommit' )->fetchColumn() ) {
				return null;
			}
			$engine = self::query( $db, 'SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', array( $name ) )->fetchColumn();
			if ( 'InnoDB' !== $engine ) {
				return null;
			}
			$cols = self::query( $db, 'SELECT COLUMN_NAME AS col, DATA_TYPE AS dtype, CHARACTER_MAXIMUM_LENGTH AS size, COLLATION_NAME AS coll, IS_NULLABLE AS nullable, DATETIME_PRECISION AS precision_value FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', array( $name ) )->fetchAll( PDO::FETCH_ASSOC );
			if ( 3 !== count( $cols ) ) {
				return null;
			}
			foreach ( array( 'installation_id' => 36, 'nonce' => 32 ) as $field => $length ) {
				$row = array_shift( $cols );
				if ( $field !== $row['col'] || 'char' !== $row['dtype'] || (string) $length !== (string) $row['size'] ||
					'ascii_bin' !== $row['coll'] || 'NO' !== $row['nullable'] ) {
					return null;
				}
			}
			$row = $cols[0];
			if ( 'expires_at' !== $row['col'] || 'datetime' !== $row['dtype'] || '6' !== (string) $row['precision_value'] || 'NO' !== $row['nullable'] ) {
				return null;
			}
			$indexes = self::query( $db, 'SELECT INDEX_NAME AS idx, SEQ_IN_INDEX AS seq, COLUMN_NAME AS col, NON_UNIQUE AS non_unique, SUB_PART AS sub_part FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX', array( $name ) )->fetchAll( PDO::FETCH_ASSOC );
			if ( 3 !== count( $indexes ) ) {
				return null;
			}
			$seen = array();
			foreach ( $indexes as $index ) {
				if ( null !== $index['sub_part'] ) {
					return null;
				}
				$seen[ $index['idx'] . ':' . $index['seq'] ] = $index['col'] . ':' . $index['non_unique'];
			}
			if ( ( $seen['PRIMARY:1'] ?? '' ) !== 'installation_id:0' || ( $seen['PRIMARY:2'] ?? '' ) !== 'nonce:0' ||
				( $seen['expiry:1'] ?? '' ) !== 'expires_at:1' ) {
				return null;
			}
			return new self( $db, $name );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * Call only AFTER verifying the exact signed request. The proof is trusted
	 * server output, not client parameters. Atomic unique INSERT on an
	 * autocommit connection; no check-then-write and no INSERT IGNORE.
	 * Failure or ambiguous acknowledgement is unavailable, never success.
	 * The nonce stays claimed even if subsequent event processing rolls back.
	 * A retry must use a new nonce. No secret, signature or payload is stored.
	 */
	public function claim( $proof ) {
		if ( ! is_array( $proof ) || ! is_string( $proof['installation_id'] ?? null ) ||
			! preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/', $proof['installation_id'] ) ||
			! is_string( $proof['nonce'] ?? null ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $proof['nonce'] ) ) {
			return 'invalid';
		}
		if ( ! $this->usable ) {
			return 'unavailable';
		}
		try {
			if ( $this->db->inTransaction() || '1' !== (string) $this->db->query( 'SELECT @@session.autocommit' )->fetchColumn() ) {
				return 'unavailable';
			}
			$stmt = self::query( $this->db, "INSERT INTO {$this->table} (installation_id,nonce,expires_at) VALUES (?,?,UTC_TIMESTAMP(6) + INTERVAL " . self::RETENTION_SECONDS . " SECOND)", array( $proof['installation_id'], $proof['nonce'] ) );
			if ( 1 !== $stmt->rowCount() ) {
				$this->usable = false;
				return 'unavailable';
			}
			return 'claimed';
		} catch ( PDOException $e ) {
			// 1062 is MySQL/MariaDB duplicate primary key, not any other
			// integrity failure. Never expose SQL/error text.
			if ( '23000' === (string) ( $e->errorInfo[0] ?? '' ) && 1062 === (int) ( $e->errorInfo[1] ?? 0 ) ) {
				return 'replayed';
			}
			$this->usable = false;
			return 'unavailable';
		} catch ( Throwable $e ) {
			$this->usable = false;
			return 'unavailable';
		}
	}
}
