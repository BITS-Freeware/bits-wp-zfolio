<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Cron;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Plugin;
use Bristlecone\Zfolio\Store;

// phpcs:disable

/**
 * Deactivation and the table's upgrades.
 */
final class LifecycleTest extends TestCase {

	protected function tearDown(): void {
		parent::tearDown();

		if ( ! post_type_exists( Mirror::TYPE ) ) {
			Mirror::register_type();
		}
	}

	public function test_deactivation_removes_the_mirror_addresses_and_events(): void {
		$id = $this->connection( array( 'mirror' => true ) );
		$this->reregister_mirror();
		Cron::schedule( $id, 60 );

		Plugin::deactivate( false );

		$this->assertFalse( post_type_exists( Mirror::TYPE ) );
		$this->assertSame( array(), preg_grep( '#^docs/#', array_keys( (array) get_option( 'rewrite_rules' ) ) ) );
		$this->assertFalse( $this->next_sync( $id ) );
	}

	public function test_the_upgrade_runs_once_per_version(): void {
		update_option( Plugin::VERSION_OPTION, '1.1.0' );
		delete_option( Mirror::FLUSH );

		Plugin::maybe_upgrade();
		$this->assertSame( BRISTLECONE_ZFOLIO_VERSION, get_option( Plugin::VERSION_OPTION ) );
		$this->assertNotEmpty( get_option( Mirror::FLUSH ) );

		delete_option( Mirror::FLUSH );
		Plugin::maybe_upgrade();
		$this->assertFalse( get_option( Mirror::FLUSH ) );
	}

	public function test_install_converts_a_table_created_without_utf8mb4(): void {
		global $wpdb;

		// Schema changes end the test's transaction, so this test leaves the
		// table as it found it: converted back, at the current version.
		$table = Store::table();
		$wpdb->query( "ALTER TABLE {$table} CONVERT TO CHARACTER SET utf8 COLLATE utf8_general_ci" );
		delete_option( 'bristlecone_zfolio_db_version' );

		Store::maybe_install();

		$column = $wpdb->get_row( $wpdb->prepare( "SHOW FULL COLUMNS FROM {$table} LIKE %s", 'html' ) );
		$this->assertStringStartsWith( 'utf8mb4', $column->Collation );
		$this->assertSame( Store::DB_VERSION, get_option( 'bristlecone_zfolio_db_version' ) );

		$noindex = $wpdb->get_row( $wpdb->prepare( "SHOW FULL COLUMNS FROM {$table} LIKE %s", 'noindex' ) );
		$this->assertNotNull( $noindex );
	}
}
