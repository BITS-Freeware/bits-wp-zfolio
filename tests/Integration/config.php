<?php
/**
 * WordPress configuration for the integration tests, shared by the installer
 * and the test bootstrap. Database settings come from the environment.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

// phpcs:disable

$bristlecone_zfolio_root = dirname( __DIR__, 2 );

define( 'BRISTLECONE_ZFOLIO_TESTS_ROOT', $bristlecone_zfolio_root );
define( 'ABSPATH', $bristlecone_zfolio_root . '/vendor/roots/wordpress-no-content/' );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/bristlecone-zfolio-tests-' . md5( $bristlecone_zfolio_root ) . '/wp-content' );
define( 'WP_CONTENT_URL', 'http://example.org/wp-content' );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'wordpress_test' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: '' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_DEFAULT_THEME', 'default' );
define( 'AUTOMATIC_UPDATER_DISABLED', true );

$table_prefix = 'zftests_';

$_SERVER['HTTP_HOST']       = WP_TESTS_DOMAIN;
$_SERVER['SERVER_NAME']     = WP_TESTS_DOMAIN;
$_SERVER['SERVER_PORT']     = '80';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';

// Mail never leaves the tests.
function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
	return true;
}

foreach ( array( WP_CONTENT_DIR . '/mu-plugins', WP_CONTENT_DIR . '/plugins', WP_CONTENT_DIR . '/themes' ) as $bristlecone_zfolio_dir ) {
	if ( ! is_dir( $bristlecone_zfolio_dir ) ) {
		mkdir( $bristlecone_zfolio_dir, 0777, true );
	}
}

// Load the plugin as a must-use plugin, so it runs without activation.
file_put_contents(
	WP_CONTENT_DIR . '/mu-plugins/bristlecone-zfolio-tests.php',
	"<?php\nif ( ! defined( 'WP_INSTALLING' ) ) {\n\trequire " . var_export( $bristlecone_zfolio_root . '/bristlecone-zfolio.php', true ) . ";\n}\n"
);
