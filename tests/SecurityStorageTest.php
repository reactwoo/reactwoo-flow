<?php
use PHPUnit\Framework\TestCase;
require_once RWF_PLUGIN_DIR . 'includes/class-rwf-security-storage.php';

final class SecurityStorageTest extends TestCase {
	public function test_schema_has_four_transactional_tables(): void {
		$ddl = RWF_Security_Storage::schema( 'wp_2_' );
		$this->assertCount( 4, $ddl );
		foreach ( $ddl as $sql ) {
			$this->assertStringContainsString( 'CREATE TABLE wp_2_rwf_sec_', $sql );
			$this->assertStringContainsString( 'ENGINE=InnoDB', $sql );
		}
		$this->assertStringContainsString( 'PRIMARY KEY (finding_key)', $ddl[0] );
		$this->assertStringContainsString( 'PRIMARY KEY (finding_key,observed_at_ms)', $ddl[1] );
		$this->assertStringContainsString( 'UNIQUE KEY finding_action (finding_key,revision,action)', $ddl[2] );
		$this->assertStringContainsString( 'UNIQUE KEY finding_review (finding_key,review_id)', $ddl[3] );
		$this->assertStringContainsString( 'UNIQUE KEY action_hold (outbox_id,hold_version)', $ddl[3] );
	}
	public function test_invalid_prefixes_are_rejected(): void {
		foreach ( array( '', 'wp_; DROP', 'wp-foo', str_repeat( 'a', 41 ), null ) as $prefix ) {
			$this->assertSame( array(), RWF_Security_Storage::schema( $prefix ) );
		}
	}
}
