<?php
/**
 * Integration test bootstrap: installs a fresh WordPress into the test
 * database, then loads it with the plugin as a must-use plugin.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

// phpcs:disable

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/install.php' ), $bristlecone_zfolio_status );

if ( 0 !== $bristlecone_zfolio_status ) {
	fwrite( STDERR, "Installing WordPress for the integration tests failed. They need a MySQL or MariaDB database: set WP_TESTS_DB_HOST, WP_TESTS_DB_NAME, WP_TESTS_DB_USER, and WP_TESTS_DB_PASSWORD.\n" );
	exit( 1 );
}

require __DIR__ . '/config.php';
require ABSPATH . 'wp-settings.php';

// The plugin's table, as activation creates it.
\Bristlecone\Zfolio\Plugin::activate();
