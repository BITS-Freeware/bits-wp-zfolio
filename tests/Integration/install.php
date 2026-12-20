<?php
/**
 * Installs a fresh WordPress into the test database. Run in its own process
 * by the bootstrap, because installing needs WP_INSTALLING from the start.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

// phpcs:disable

define( 'WP_INSTALLING', true );

require __DIR__ . '/config.php';
require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

global $wpdb;

foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_prefix ) . '%' ) ) as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}

wp_install( 'zFolio Connector Tests', 'admin', 'admin@' . WP_TESTS_DOMAIN, true, '', 'password' );

update_option( 'permalink_structure', '/%postname%/' );

echo "Installed WordPress {$GLOBALS['wp_version']} for the integration tests.\n";
