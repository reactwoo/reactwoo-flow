<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-migration.php';

final class SecurityMigrationTest extends TestCase {
	private function database() {
		return new class {
			public $prefix = 'wp_2_';
			public $engine = 'InnoDB';
			public $failure = '';
			public $queries = array();
			public function query( $sql ) {
				$this->queries[] = $sql;
				return 'ddl' === $this->failure ? false : 0;
			}
			public function prepare( $sql, $table ) { return $table; }
			public function get_var( $sql ) { return $this->engine; }
			public function get_results( $sql, $format ) {
				$is_checkpoint = false !== strpos( $sql, 'checkpoint' );
				$is_history = false !== strpos( $sql, 'history' );
				$is_reconciliation = false !== strpos( $sql, 'reconciliation' );
				if ( 0 === strpos( $sql, 'SHOW INDEX' ) ) {
					$indexes = $is_checkpoint ? array( 'PRIMARY' => array( 'finding_key' ) ) : ( $is_history ? array( 'PRIMARY' => array( 'finding_key', 'observed_at_ms' ) ) : ( $is_reconciliation ? array( 'PRIMARY' => array( 'id' ), 'finding_review' => array( 'finding_key', 'review_id' ), 'action_hold' => array( 'outbox_id', 'hold_version' ) ) : array( 'PRIMARY' => array( 'id' ), 'finding_action' => array( 'finding_key', 'revision', 'action' ) ) ) );
					$rows = array();
					foreach ( $indexes as $name => $fields ) {
						foreach ( $fields as $i => $field ) {
							$rows[] = array( 'Non_unique' => 'index' === $this->failure ? 1 : 0, 'Key_name' => $name, 'Seq_in_index' => $i + 1, 'Column_name' => $field, 'Sub_part' => 'prefix_index' === $this->failure ? 5 : null );
						}
					}
					return $rows;
				}
				$fields = $is_checkpoint ? 'finding_key:c73:a,portal_id:v64:a,site_id:b,observed_at_ms:b:n,valid_until_ms:b:n,finding_state:v16,review_required:t,item_id:b:n,revision:b' :
					( $is_history ? 'finding_key:c73:a,observed_at_ms:b,valid_until_ms:b,decision:v16,finding_state:v16,review_required:t,source_revision:v128:a,payload_digest:c64:a' :
					( $is_reconciliation ? 'id:b:i,finding_key:c73:a,outbox_id:b,hold_version:b,action_revision:b,checkpoint_revision:b,review_id:v128:a,actor_id:v64:a,evidence_ref:v128:a,decision:v32,hold_reason:v32,prior_attempts:u,verified_item_id:b:n,reviewed_at_ms:b,payload_digest:c64:a' : 'id:b:i,finding_key:c73:a,revision:b,action:v32,target_status:v32:n,delivery_state:v16,attempts:u,available_at_ms:b,lease_until_ms:b:n,lease_token:c64:an,hold_version:b,hold_reason:v32:n' ) );
				$rows = array();
				foreach ( explode( ',', $fields ) as $field ) {
					$parts = explode( ':', $field );
					$type = $parts[1];
					$flags = $parts[2] ?? '';
					$types = array( 'b' => 'bigint(20) unsigned', 't' => 'tinyint(3) unsigned', 'u' => 'int(10) unsigned' );
					$rows[] = array(
						'Field' => $parts[0],
						'Type' => $types[ $type ] ?? ( ( 'c' === $type[0] ? 'char' : 'varchar' ) . '(' . substr( $type, 1 ) . ')' ),
						'Null' => false !== strpos( $flags, 'n' ) ? 'YES' : 'NO',
						'Extra' => false !== strpos( $flags, 'i' ) ? 'auto_increment' : '',
						'Collation' => false !== strpos( $flags, 'a' ) ? 'ascii_bin' : null,
					);
				}
				if ( 'missing_column' === $this->failure ) { array_pop( $rows ); }
				if ( 'wrong_type' === $this->failure ) { $rows[0]['Type'] = 'int'; }
				if ( 'wrong_null' === $this->failure ) { $rows[0]['Null'] = 'YES'; }
				if ( 'wrong_collation' === $this->failure ) { $rows[0]['Collation'] = 'ascii_general_ci'; }
				return $rows;
			}
		};
	}

	public function test_installer_only_creates_missing_tables_and_checks_metadata(): void {
		$db = $this->database();
		$this->assertTrue( RWF_Security_Migration::install( $db ) );
		$this->assertCount( 4, $db->queries );
		foreach ( $db->queries as $sql ) {
			$this->assertStringStartsWith( 'CREATE TABLE IF NOT EXISTS wp_2_rwf_sec_', $sql );
		}
		$this->assertTrue( RWF_Security_Migration::install( $db ) );
	}

	public function test_incompatible_storage_fails_closed(): void {
		foreach ( array( 'ddl', 'index', 'prefix_index', 'missing_column', 'wrong_type', 'wrong_null', 'wrong_collation' ) as $failure ) {
			$db = $this->database();
			$db->failure = $failure;
			$this->assertFalse( RWF_Security_Migration::install( $db ), $failure );
		}
		$db = $this->database();
		$db->engine = 'MyISAM';
		$this->assertFalse( RWF_Security_Migration::verify( $db ) );
		$db->prefix = 'wp_; DROP';
		$db->queries = array();
		$this->assertFalse( RWF_Security_Migration::install( $db ) );
		$this->assertSame( array(), $db->queries );
	}
}
