<?php
/**
 * Base class for tests that run against a real WordPress and database.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;

// phpcs:disable

/**
 * Each test runs in a database transaction that is rolled back afterward,
 * with WordPress hooks, the object cache, and the plugin's per-request
 * caches restored. Feed requests are answered from $this->feed; nothing
 * leaves the machine.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase {

	public const ADDRESS = 'https://zfolio.zuuid.cc/feed/v1/zff_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
	public const FEED_ID = 'zfd_Q2hhbmdlTWVJbkZpeHR1MA';
	public const SECRET  = 'zfwh_abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';

	/**
	 * Answers by URL: [status, headers, body], or a callable returning that.
	 *
	 * @var array<string,array{0:int,1:array<string,string>,2:string}|callable>
	 */
	protected array $feed = array();

	/**
	 * URLs requested, in order.
	 *
	 * @var list<string>
	 */
	protected array $requests = array();

	/**
	 * Saved hooks.
	 *
	 * @var array<string,\WP_Hook>
	 */
	private array $hooks = array();

	/**
	 * Static properties of plugin classes that cache per request, and their
	 * starting values.
	 */
	private const STATICS = array(
		array( \Bristlecone\Zfolio\Render::class, 'urls', array() ),
		array( \Bristlecone\Zfolio\Render::class, 'slugs', array() ),
		array( \Bristlecone\Zfolio\Refs::class, 'targets', array() ),
		array( \Bristlecone\Zfolio\Mirror\Mirror::class, 'done', array() ),
		array( \Bristlecone\Zfolio\Mirror\Mirror::class, 'targets', array() ),
		array( \Bristlecone\Zfolio\Mirror\Mirror::class, 'runs', array() ),
		array( \Bristlecone\Zfolio\Sync::class, 'tokens', array() ),
		array( \Bristlecone\Zfolio\Site\Site::class, 'paths', null ),
		array( \Bristlecone\Zfolio\Site\Site::class, 'routed', 0 ),
	);

	protected function setUp(): void {
		global $wpdb, $wp_filter;

		parent::setUp();

		foreach ( $wp_filter as $name => $hook ) {
			$this->hooks[ $name ] = clone $hook;
		}

		$wpdb->query( 'SET autocommit = 0' );
		$wpdb->query( 'START TRANSACTION' );

		$this->reset_caches();

		// Loading WordPress may have spawned cron, which blocks another spawn for a minute.
		delete_transient( 'doing_cron' );

		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		add_filter( 'pre_http_request', array( $this, 'answer_http' ), 10, 3 );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ), PHP_INT_MAX, 2 );
	}

	protected function tearDown(): void {
		global $wpdb, $wp_filter;

		$wpdb->query( 'ROLLBACK' );

		$wp_filter = array();
		foreach ( $this->hooks as $name => $hook ) {
			$wp_filter[ $name ] = $hook;
		}
		$this->hooks = array();

		wp_set_current_user( 0 );
		unset( $GLOBALS['post'] );
		$_GET                   = array();
		$_SERVER['REQUEST_URI'] = '/';
		$this->reset_caches();

		parent::tearDown();
	}

	/**
	 * Clear the object cache and the plugin's per-request caches.
	 */
	protected function reset_caches(): void {
		wp_cache_flush();

		foreach ( self::STATICS as [ $class, $property, $value ] ) {
			$reflection = new \ReflectionProperty( $class, $property );
			$reflection->setValue( null, $value );
		}
	}

	/**
	 * Answer an HTTP request from $this->feed.
	 *
	 * @param false|array $pre  Short-circuit value.
	 * @param array       $args Request arguments.
	 * @param string      $url  URL.
	 */
	public function answer_http( $pre, $args, $url ) {
		$this->requests[] = $url;

		$answer = $this->feed[ $url ] ?? null;

		if ( null === $answer ) {
			if ( str_starts_with( $url, 'https://zfolio.zuuid.cc/' ) ) {
				$this->fail( "Unexpected feed request: {$url}" );
			}

			$answer = array( 200, array(), '' );
		}

		if ( is_callable( $answer ) ) {
			$answer = $answer( $url, $args );
		}

		if ( $answer instanceof \WP_Error ) {
			return $answer;
		}

		[ $status, $headers, $body ] = $answer;

		if ( ! empty( $args['limit_response_size'] ) && strlen( $body ) > $args['limit_response_size'] ) {
			$body = substr( $body, 0, $args['limit_response_size'] );
		}

		return array(
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Stop a redirect where exit() would end the test run.
	 *
	 * @param string $location Location.
	 * @param int    $status   Status.
	 */
	public function catch_redirect( $location, $status ) {
		throw new Redirected( (string) $location, (int) $status );
	}

	/**
	 * Add a connection and return its id.
	 *
	 * @param array<string,mixed> $settings Settings over the defaults.
	 */
	protected function connection( array $settings = array() ): string {
		$id = Connections::new_id();

		Connections::save( $id, $settings + array( 'address' => self::ADDRESS ) );

		return $id;
	}

	/**
	 * A manifest page entry.
	 *
	 * @param string              $id    Page id.
	 * @param array<string,mixed> $extra Fields over the defaults.
	 * @return array<string,mixed>
	 */
	protected static function page_entry( string $id, array $extra = array() ): array {
		return $extra + array(
			'id'          => $id,
			'slug'        => substr( $id, 3, 8 ),
			'title'       => 'Page ' . substr( $id, 3, 4 ),
			'description' => 'About ' . substr( $id, 3, 4 ),
			'parents'     => array(),
			'order'       => 0,
			'updatedAt'   => '2026-11-07T10:00:00.000Z',
			'hash'        => hash( 'sha256', $id . '1' ),
			'noindex'     => false,
		);
	}

	/**
	 * A page id from a short name.
	 *
	 * @param string $name Letters a to z only.
	 */
	protected static function pid( string $name ): string {
		return 'pg_' . substr( str_pad( $name, 26, 'a' ), 0, 26 );
	}

	/**
	 * Serve a manifest.
	 *
	 * @param int                             $revision Revision.
	 * @param list<array<string,mixed>>       $pages    Page entries.
	 * @param array<string,mixed>             $extra    Fields over the defaults.
	 */
	protected function serve_manifest( int $revision, array $pages, array $extra = array() ): void {
		$this->feed[ self::ADDRESS ] = array(
			200,
			array( 'etag' => '"' . $revision . '"' ),
			(string) wp_json_encode(
				$extra + array(
					'apiVersion'       => 1,
					'feedId'           => self::FEED_ID,
					'kind'             => 'folder',
					'title'            => 'Field Guide',
					'revision'         => $revision,
					'updatedAt'        => '2026-11-07T11:00:00.000Z',
					'allowlistVersion' => 1,
					'homePageId'       => null,
					'folders'          => array(),
					'pages'            => $pages,
					'nav'              => array(),
				)
			),
		);
	}

	/**
	 * Serve a page.
	 *
	 * @param array<string,mixed> $entry Its manifest entry.
	 * @param string              $html  HTML.
	 */
	protected function serve_page( array $entry, string $html = '' ): void {
		$this->feed[ self::ADDRESS . '/pages/' . $entry['id'] ] = array(
			200,
			array( 'etag' => '"' . $entry['hash'] . '"' ),
			(string) wp_json_encode(
				array(
					'apiVersion'  => 1,
					'feedId'      => self::FEED_ID,
					'id'          => $entry['id'],
					'slug'        => $entry['slug'],
					'title'       => $entry['title'],
					'description' => $entry['description'],
					'parents'     => $entry['parents'],
					'noindex'     => $entry['noindex'] ?? false,
					'html'        => '' !== $html ? $html : '<p>' . esc_html( $entry['title'] ) . ' text.</p>',
					'headings'    => array(),
					'publishedAt' => '2026-11-01T09:00:00.000Z',
					'updatedAt'   => $entry['updatedAt'],
					'hash'        => $entry['hash'],
				)
			),
		);
	}

	/**
	 * Make a page fail.
	 *
	 * @param string $page_id Page id.
	 * @param int    $status  Status; 0 for a network error.
	 */
	protected function fail_page( string $page_id, int $status ): void {
		$this->feed[ self::ADDRESS . '/pages/' . $page_id ] = 0 === $status
			? static fn () => new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
			: array( $status, array(), 404 === $status ? '{"apiVersion":1,"code":"not_found","message":"Not found."}' : 'Server error' );
	}

	/**
	 * How many times a URL was requested.
	 *
	 * @param string $url URL.
	 */
	protected function requested( string $url ): int {
		return count( array_keys( $this->requests, $url, true ) );
	}

	/**
	 * When the connection's next sync is scheduled.
	 *
	 * @param string $id Connection id.
	 * @return int|false
	 */
	protected function next_sync( string $id ) {
		return wp_next_scheduled( \Bristlecone\Zfolio\Cron::HOOK, array( $id ) );
	}

	/**
	 * Register the mirror post type again, as the next request would.
	 */
	protected function reregister_mirror(): void {
		unregister_post_type( Mirror::TYPE );
		Mirror::register_type();
	}

	/**
	 * Load a URL's query, as a front-end request would.
	 *
	 * @param string $url URL, with any query string.
	 */
	protected function go_to( string $url ): void {
		global $wp, $wp_query, $wp_the_query;

		flush_rewrite_rules( false );

		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		$_GET = array();
		parse_str( $query, $_GET );
		$_REQUEST = $_GET;

		$_SERVER['REQUEST_URI'] = $path . ( '' !== $query ? '?' . $query : '' );
		$wp_query               = new \WP_Query();
		$wp_the_query           = $wp_query;
		$wp->query_vars         = array();
		$wp->matched_rule       = null;
		$wp->main();
	}

	/**
	 * Log in as an administrator.
	 */
	protected function as_admin(): int {
		$user = get_user_by( 'login', 'admin' );
		wp_set_current_user( $user->ID );

		return $user->ID;
	}

	/**
	 * Log in as a new user with a role.
	 *
	 * @param string $role Role.
	 */
	protected function as_role( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => $role . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		wp_set_current_user( $id );

		return $id;
	}
}
