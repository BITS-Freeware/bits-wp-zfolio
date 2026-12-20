<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Plugin;
use Bristlecone\Zfolio\Refs;
use Bristlecone\Zfolio\Store;

// phpcs:disable

/**
 * Uninstalling leaves nothing behind.
 */
final class UninstallTest extends TestCase {

	protected function tearDown(): void {
		global $wpdb;

		parent::tearDown();

		// Dropping the table ended the test's transaction, so clean up for
		// real, then put the table back for the tests that follow.
		bristlecone_zfolio_uninstall_site();
		$wpdb->query( 'COMMIT' );
		Plugin::activate();
		delete_option( Mirror::FLUSH );
		$wpdb->query( 'COMMIT' );
	}

	public function test_uninstall_removes_everything_the_plugin_stored(): void {
		global $wpdb;

		$id = $this->connection( array( 'mirror' => true ) );
		Connections::update_state( $id, array( 'last_error' => 'x' ) );
		update_option( Refs::WIDGETS, array( $id ) );
		update_option( Plugin::VERSION_OPTION, '1.1.1' );
		set_transient( 'bristlecone_zfolio_notice_1', array( 'message' => 'Saved.', 'ok' => true ), 60 );
		set_transient( 'bristlecone_zfolio_evt_' . $id . '_abc', 1, 60 );
		wp_insert_post(
			array(
				'post_type'   => Mirror::TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Mirrored',
			)
		);

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'bristlecone-zfolio/bristlecone-zfolio.php' );
		}
		require BRISTLECONE_ZFOLIO_TESTS_ROOT . '/uninstall.php';
		wp_cache_flush();

		$left = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '%' . $wpdb->esc_like( 'bristlecone_zfolio' ) . '%', '%' . $wpdb->esc_like( 'zfolio' ) . '%' ) );

		$this->assertSame( array(), $left );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Store::table() ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", Mirror::TYPE ) ) );
	}
}
