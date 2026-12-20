<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Mirror\Tree;
use Bristlecone\Zfolio\Plugin;
use Bristlecone\Zfolio\Sync;

// phpcs:disable

/**
 * Mirror mode against a real WordPress.
 */
final class MirrorTest extends TestCase {

	/**
	 * A mirrored connection, synced with two pages.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @param array<string,mixed> $b_extra  Fields for the second page.
	 */
	private function mirrored( array $settings = array(), array $b_extra = array() ): string {
		$id = $this->connection( $settings + array( 'mirror' => true ) );
		$a  = self::page_entry( self::pid( 'a' ), array( 'slug' => 'install', 'title' => 'Install' ) );
		$b  = self::page_entry( self::pid( 'b' ), $b_extra + array( 'slug' => 'private-notes', 'title' => 'Private Notes' ) );
		$this->serve_manifest( 3, array( $a, $b ) );
		$this->serve_page( $a, '<h2>Install</h2><p>Run [gallery] and the steps.</p>' );
		$this->serve_page( $b );

		( new Sync() )->run( $id ); // Fires the reconcile.
		$this->reset_caches();

		// The next request registers the mirror's addresses.
		$this->reregister_mirror();

		return $id;
	}

	private function rules(): array {
		$this->reregister_mirror();
		flush_rewrite_rules( false );

		return array_keys( (array) get_option( 'rewrite_rules' ) );
	}

	public function test_no_mirror_addresses_while_no_connection_mirrors(): void {
		$this->connection();

		$this->assertSame( array(), preg_grep( '#^docs/#', $this->rules() ) );
	}

	public function test_mirror_addresses_exist_once_a_connection_mirrors(): void {
		$this->connection( array( 'mirror' => true ) );

		$this->assertNotSame( array(), preg_grep( '#^docs/#', $this->rules() ) );
	}

	public function test_a_prefix_a_page_owns_is_a_conflict(): void {
		wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Guide',
				'post_name'   => 'guide',
			)
		);
		register_post_type( 'zf_test_book', array( 'public' => true, 'rewrite' => array( 'slug' => 'books/all' ), 'label' => 'Books' ) );
		register_taxonomy( 'zf_test_shelf', 'post', array( 'public' => true, 'rewrite' => array( 'slug' => 'shelf' ), 'label' => 'Shelves' ) );

		$this->assertStringContainsString( 'Guide', Mirror::conflict( 'guide' ) );
		$this->assertStringContainsString( 'Books', Mirror::conflict( 'books' ) );
		$this->assertStringContainsString( 'Shelves', Mirror::conflict( 'shelf' ) );
		$this->assertNotSame( '', Mirror::conflict( 'wp-json' ) );
		$this->assertSame( '', Mirror::conflict( 'handbook' ) );
	}

	public function test_mirrored_posts_follow_the_feed(): void {
		$id   = $this->mirrored();
		$root = Mirror::find( $id, Tree::ROOT );
		$page = Mirror::find( $id, self::pid( 'a' ) );

		$this->assertSame( 'field-guide', $root->post_name, 'An empty address comes from the feed title, as the form says.' );
		$this->assertSame( 'install', $page->post_name );
		$this->assertSame( $root->ID, $page->post_parent );
		$this->assertSame( 'publish', $page->post_status );
	}

	public function test_pages_never_fetched_are_not_mirrored(): void {
		$id = $this->connection( array( 'mirror' => true ) );
		$a  = self::page_entry( self::pid( 'a' ) );
		$b  = self::page_entry( self::pid( 'b' ) );
		$this->serve_manifest( 3, array( $a, $b ) );
		$this->serve_page( $a );
		$this->fail_page( $b['id'], 404 );

		for ( $run = 0; $run < Sync::ATTEMPTS; $run++ ) {
			$failures = (array) Connections::state( $id )['failures'];
			foreach ( $failures as &$failure ) {
				$failure['next'] = 0;
			}
			unset( $failure );
			Connections::update_state( $id, array( 'failures' => $failures ) );
			$this->reset_caches();
			( new Sync() )->run( $id );
		}

		$this->assertNotNull( Mirror::find( $id, $a['id'] ) );
		$this->assertNull( Mirror::find( $id, $b['id'] ) );
	}

	public function test_the_text_copy_cant_run_shortcodes(): void {
		$id   = $this->mirrored();
		$page = Mirror::find( $id, self::pid( 'a' ) );

		$this->assertStringNotContainsString( '[gallery]', $page->post_content );
		$this->assertMatchesRegularExpression( '/&#0?91;gallery&#0?93;/', $page->post_content );
	}

	public function test_only_the_mirrored_posts_own_content_is_replaced(): void {
		$id   = $this->mirrored();
		$page = Mirror::find( $id, self::pid( 'a' ) );

		add_filter( 'the_content', static fn ( $content ) => $content . '<p>SHARE</p>', 20 );

		$GLOBALS['post'] = $page;
		setup_postdata( $page );

		$own   = apply_filters( 'the_content', $page->post_content );
		$other = apply_filters( 'the_content', 'Another plugin’s text.' );

		$this->assertStringContainsString( 'data-zfolio-page="' . self::pid( 'a' ) . '"', $own );
		$this->assertStringContainsString( 'Run &#91;gallery&#93; and the steps.', $own, 'Feed text is never shortcode syntax.' );
		$this->assertStringContainsString( '<p>SHARE</p>', $own, 'What other plugins add stays.' );
		$this->assertStringNotContainsString( 'ZFOLIOMIRROR', $own );
		$this->assertStringContainsString( 'Another plugin’s text.', $other );
		$this->assertStringNotContainsString( 'data-zfolio-page', $other );
	}

	public function test_noindex_pages_get_robots_meta_and_leave_the_sitemap(): void {
		$id      = $this->mirrored( array(), array( 'noindex' => true ) );
		$hidden  = Mirror::find( $id, self::pid( 'b' ) );
		$visible = Mirror::find( $id, self::pid( 'a' ) );

		$this->assertSame( '1', get_post_meta( $hidden->ID, '_bristlecone_zfolio_noindex', true ) );
		$this->assertSame( '', get_post_meta( $visible->ID, '_bristlecone_zfolio_noindex', true ) );

		$args  = apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_type' => Mirror::TYPE, 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1 ), Mirror::TYPE );
		$query = new \WP_Query( $args );
		$this->assertContains( $visible->ID, $query->posts );
		$this->assertNotContains( $hidden->ID, $query->posts );

		$this->go_to( get_permalink( $hidden ) );
		$this->assertTrue( is_singular( Mirror::TYPE ) );
		$this->assertArrayHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );

		$this->go_to( get_permalink( $visible ) );
		$this->assertTrue( is_singular( Mirror::TYPE ) );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
	}

	public function test_a_slug_wordpress_renamed_isnt_written_again(): void {
		// Something already holds the root's slug, so WordPress adds -2.
		wp_insert_post(
			array(
				'post_type'   => Mirror::TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Taken',
				'post_name'   => 'field-guide',
			)
		);

		$id   = $this->mirrored();
		$root = Mirror::find( $id, Tree::ROOT );
		$this->assertSame( 'field-guide-2', $root->post_name );

		$writes = 0;
		add_action( 'post_updated', static function () use ( &$writes ) { ++$writes; } );

		$this->reset_caches();
		Mirror::reconcile( $id );
		$this->reset_caches();
		Mirror::reconcile( $id );

		$this->assertSame( 0, $writes );
		$this->assertSame( array(), (array) get_option( Mirror::MOVED, array() ) );
	}

	public function test_children_are_tried_again_when_their_parent_couldnt_be_written(): void {
		add_filter( 'wp_insert_post_empty_content', static fn ( $empty, $data ) => 'Field Guide' === $data['post_title'] ? true : $empty, 10, 2 );

		$id = $this->mirrored();

		$this->assertNull( Mirror::find( $id, Tree::ROOT ) );
		$this->assertNull( Mirror::find( $id, self::pid( 'a' ) ) );
		$this->assertNotFalse( wp_next_scheduled( Mirror::HOOK, array( $id ) ) );
		$this->assertSame( 1, Connections::state( $id )['mirror_retries'] );
	}

	public function test_upgrade_keeps_an_existing_mirror_where_it_is(): void {
		$id = $this->connection(
			array(
				'mirror'      => true,
				'mirror_slug' => '',
			)
		);
		Connections::update_state( $id, array( 'etag' => '"3"' ) );

		// A second one, whose root WordPress renamed when both wanted "zfolio".
		$second = $this->connection(
			array(
				'mirror'      => true,
				'mirror_slug' => '',
			)
		);
		wp_insert_post(
			array(
				'post_type'   => Mirror::TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Second',
				'post_name'   => 'zfolio-2',
				'meta_input'  => array(
					'_bristlecone_zfolio_node' => $second . '|' . Tree::ROOT,
					'_bristlecone_zfolio_conn' => $second,
				),
			)
		);

		Plugin::upgrade( '1.1.0' );

		$this->assertSame( 'zfolio', Connections::get( $id )['mirror_slug'] );
		$this->assertSame( 'zfolio-2', Connections::get( $second )['mirror_slug'] );
		$this->assertSame( '', Connections::state( $id )['etag'], 'The next sync reads the whole manifest.' );
		$this->assertNotEmpty( get_option( Mirror::FLUSH ) );
	}

	/**
	 * Load a URL's query, as a front-end request would.
	 *
	 * @param string $url URL.
	 */
	private function go_to( string $url ): void {
		global $wp, $wp_query, $wp_the_query;

		flush_rewrite_rules( false );

		$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $url, PHP_URL_PATH );
		$wp_query               = new \WP_Query();
		$wp_the_query           = $wp_query;
		$wp->query_vars         = array();
		$wp->matched_rule       = null;
		$wp->main();
	}
}
