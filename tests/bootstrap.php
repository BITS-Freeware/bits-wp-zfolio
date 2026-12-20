<?php
/**
 * Test bootstrap: loads the small part of WordPress the plugin's pure classes
 * use (hooks, formatting, kses, the HTML API) without a database.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';

$wp = dirname( __DIR__ ) . '/vendor/roots/wordpress-no-content/';

define( 'ABSPATH', $wp );
define( 'WPINC', 'wp-includes' );
define( 'MB_IN_BYTES', 1024 * 1024 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'BRISTLECONE_ZFOLIO_VERSION', '0.0.0-test' );

require dirname( __DIR__ ) . '/tests/Support/stubs.php';

// Polyfills for newer PHP functions, and the UTF-8 helpers that newer
// WordPress releases keep in files of their own.
foreach ( array( 'compat', 'compat-utf8', 'utf8' ) as $file ) {
	if ( is_file( $wp . 'wp-includes/' . $file . '.php' ) ) {
		require $wp . 'wp-includes/' . $file . '.php';
	}
}

require $wp . 'wp-includes/plugin.php';
require $wp . 'wp-includes/formatting.php';
require $wp . 'wp-includes/kses.php';
require $wp . 'wp-includes/http.php';
add_filter( 'sanitize_title', 'sanitize_title_with_dashes', 10, 3 );

// The HTML API and what it needs, in the order this WordPress release loads them.
preg_match_all( "#WPINC \\. '/((?:html-api/[a-z0-9-]+|class-wp-token-map)\\.php)'#", (string) file_get_contents( $wp . 'wp-settings.php' ), $html_api );
foreach ( $html_api[1] as $file ) {
	require_once $wp . 'wp-includes/' . $file;
}

require dirname( __DIR__ ) . '/includes/autoload.php';
