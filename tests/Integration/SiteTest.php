<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Mirror\Tree;
use Bristlecone\Zfolio\Plugin;
use Bristlecone\Zfolio\Site\Navigation;
use Bristlecone\Zfolio\Site\Site;
use Bristlecone\Zfolio\Sync;

// phpcs:disable

/**
 * Site mode against a real WordPress: a mirrored feed served at the root.
 */
final class SiteTest extends TestCase {

	private const GUIDES   = 'fl_gggggggggggggggggggggggggg';
	private const ADVANCED = 'fl_vvvvvvvvvvvvvvvvvvvvvvvvvv';

	/**
	 * The feed's pages.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function pages(): array {
		return array(
			'home'    => self::page_entry( self::pid( 'h' ), array( 'slug' => 'index', 'title' => 'Index', 'description' => 'Welcome to the guide.', 'order' => 0 ) ),
			'about'   => self::page_entry( self::pid( 'b' ), array( 'slug' => 'about', 'title' => 'About', 'order' => 1 ) ),
			'feed'    => self::page_entry( self::pid( 'f' ), array( 'slug' => 'feed', 'title' => 'Feed', 'order' => 2 ) ),
			'admin'   => self::page_entry( self::pid( 'w' ), array( 'slug' => 'wp-admin', 'title' => 'Admin Notes', 'order' => 3 ) ),
			'landing' => self::page_entry( self::pid( 'i' ), array( 'slug' => 'index-2', 'title' => 'Index', 'description' => 'All about guides.', 'parents' => array( self::GUIDES ), 'order' => 4 ) ),
			'start'   => self::page_entry( self::pid( 's' ), array( 'slug' => 'getting-started', 'title' => 'Getting Started', 'parents' => array( self::GUIDES ), 'order' => 5 ) ),
			'deep'    => self::page_entry( self::pid( 'd' ), array( 'slug' => 'deep-dive', 'title' => 'Deep Dive', 'parents' => array( self::GUIDES, self::ADVANCED ), 'order' => 6, 'noindex' => true ) ),
		);
	}

	/**
	 * Serve the feed.
	 *
	 * @param int                 $revision Revision.
	 * @param array<string,mixed> $extra    Manifest fields over the defaults.
	 * @param array<string,array> $pages    Pages, when not the usual ones.
	 */
	private function serve( int $revision = 3, array $extra = array(), ?array $pages = null ): void {
		$pages = $pages ?? $this->pages();

		$this->serve_manifest(
			$revision,
			array_values( $pages ),
			$extra + array(
				'homePageId' => self::pid( 'h' ),
				'folders'    => array(
					array( 'id' => self::GUIDES, 'title' => 'Guides', 'parents' => array(), 'order' => 0, 'indexPageId' => self::pid( 'i' ) ),
					array( 'id' => self::ADVANCED, 'title' => 'Advanced', 'parents' => array( self::GUIDES ), 'order' => 1, 'indexPageId' => null ),
				),
				'nav'        => array(
					array( 'title' => 'About', 'pageId' => self::pid( 'b' ) ),
					array(
						'title'    => 'Guides',
						'pageId'   => self::pid( 'i' ),
						'children' => array(
							array( 'title' => 'Getting Started', 'pageId' => self::pid( 's' ) ),
							array( 'title' => 'Plugin docs', 'url' => 'https://example.com/docs' ),
						),
					),
					array( 'title' => 'Blog', 'url' => 'https://example.com/blog' ),
				),
			)
		);

		foreach ( $pages as $page ) {
			$this->serve_page( $page );
		}
	}

	/**
	 * A connection in site mode, synced.
	 *
	 * @param array<string,mixed> $settings Settings over the defaults.
	 */
	private function site( array $settings = array() ): string {
		$id = $this->connection(
			$settings + array(
				'mirror'   => true,
				'site'     => true,
				'takedown' => 'keep',
			)
		);
		$this->serve();
		$this->sync( $id );

		return $id;
	}

	private function sync( string $id ): void {
		( new Sync() )->run( $id, true );
		$this->reset_caches();
		$this->reregister_mirror();
	}

	private function post_for( string $id, string $key ): \WP_Post {
		$post = Mirror::find( $id, $key );
		$this->assertNotNull( $post, $key );

		return $post;
	}

	public function test_pages_have_root_addresses(): void {
		$id = $this->site();

		$this->assertSame( home_url( '/' ), get_permalink( $this->post_for( $id, Tree::ROOT ) ) );
		$this->assertSame( home_url( '/about/' ), get_permalink( $this->post_for( $id, self::pid( 'b' ) ) ) );
		$this->assertSame( home_url( '/guides/' ), get_permalink( $this->post_for( $id, self::GUIDES ) ) );
		$this->assertSame( home_url( '/guides/getting-started/' ), get_permalink( $this->post_for( $id, self::pid( 's' ) ) ) );
		$this->assertSame( home_url( '/guides/advanced/deep-dive/' ), get_permalink( $this->post_for( $id, self::pid( 'd' ) ) ) );

		// WordPress keeps "feed" for itself and names the post feed-2; the
		// address keeps the feed's slug.
		$feed = $this->post_for( $id, self::pid( 'f' ) );
		$this->assertNotSame( 'feed', $feed->post_name );
		$this->assertSame( home_url( '/feed/' ), get_permalink( $feed ) );
	}

	public function test_requests_are_routed_to_the_pages(): void {
		$id = $this->site();

		$this->go_to( home_url( '/' ) );
		$this->assertSame( $this->post_for( $id, Tree::ROOT )->ID, get_queried_object_id() );
		$this->assertTrue( is_singular( Mirror::TYPE ) );

		$this->go_to( home_url( '/guides/getting-started/' ) );
		$this->assertSame( $this->post_for( $id, self::pid( 's' ) )->ID, get_queried_object_id() );

		// A clash with a WordPress address: the zFolio page wins.
		$this->go_to( home_url( '/feed/' ) );
		$this->assertFalse( is_feed() );
		$this->assertSame( $this->post_for( $id, self::pid( 'f' ) )->ID, get_queried_object_id() );

		// No trailing slash, and upper-case percent escapes, still match.
		$this->go_to( home_url( '/guides' ) );
		$this->assertSame( $this->post_for( $id, self::GUIDES )->ID, get_queried_object_id() );

		$this->assertFalse( Site::canonical( 'https://example.org/elsewhere/' ), 'WordPress doesn’t redirect a routed request.' );
	}

	public function test_query_strings_and_misses_are_left_to_wordpress(): void {
		$this->site();

		$this->go_to( home_url( '/?s=guide' ) );
		$this->assertSame( 0, Site::routed() );
		$this->assertTrue( is_search() );

		$this->go_to( home_url( '/nothing-here/' ) );
		$this->assertSame( 0, Site::routed() );
		$this->assertTrue( is_404() );

		// Tracking parameters aren't query variables.
		$this->go_to( home_url( '/about/?utm_source=mail' ) );
		$this->assertGreaterThan( 0, Site::routed() );
	}

	public function test_the_front_page_and_landing_pages_show_their_pages(): void {
		$id   = $this->site();
		$root = $this->post_for( $id, Tree::ROOT );

		$this->assertSame( self::pid( 'h' ), get_post_meta( $root->ID, '_bristlecone_zfolio_page', true ) );
		$this->assertSame( 'Welcome to the guide.', $root->post_excerpt );
		$this->assertSame( self::pid( 'i' ), get_post_meta( $this->post_for( $id, self::GUIDES )->ID, '_bristlecone_zfolio_page', true ) );
		$this->assertNull( Mirror::find( $id, self::pid( 'h' ) ), 'The front page has one address.' );
		$this->assertNull( Mirror::find( $id, self::pid( 'i' ) ) );

		// Links to a landing page go to its folder.
		$this->assertSame( $this->post_for( $id, self::GUIDES )->ID, Mirror::target( $id, self::pid( 'i' ) ) );
		$this->assertSame( home_url( '/guides/' ), apply_filters( 'bristlecone_zfolio_page_url', null, $id, 'index-2' ) );

		$this->go_to( home_url( '/guides/' ) );
		$GLOBALS['post'] = get_queried_object();
		$html            = apply_filters( 'the_content', get_queried_object()->post_content );
		$this->assertStringContainsString( 'Index text.', $html );
		$this->assertStringNotContainsString( 'zfolio-mirror-index', $html );

		$this->go_to( home_url( '/guides/advanced/' ) );
		$GLOBALS['post'] = get_queried_object();
		$this->assertStringContainsString( 'Deep Dive', apply_filters( 'the_content', get_queried_object()->post_content ), 'No landing page: the list of its pages.' );
	}

	public function test_a_page_that_becomes_a_landing_page_keeps_its_old_address(): void {
		$id = $this->connection( array( 'mirror' => true, 'site' => true, 'takedown' => 'keep' ) );
		$this->serve( 3, array( 'folders' => array( array( 'id' => self::GUIDES, 'title' => 'Guides', 'parents' => array(), 'order' => 0, 'indexPageId' => null ), array( 'id' => self::ADVANCED, 'title' => 'Advanced', 'parents' => array( self::GUIDES ), 'order' => 1 ) ) ) );
		$this->sync( $id );
		$this->assertSame( home_url( '/guides/index-2/' ), get_permalink( $this->post_for( $id, self::pid( 'i' ) ) ) );

		$this->serve( 4 );
		$this->sync( $id );

		$this->assertNull( Mirror::find( $id, self::pid( 'i' ) ) );

		$this->go_to( home_url( '/guides/index-2/' ) );
		try {
			Mirror::redirect_moved();
			$this->fail( 'The old address should forward.' );
		} catch ( Redirected $redirect ) {
			$this->assertSame( home_url( '/guides/' ), $redirect->location );
			$this->assertSame( 301, $redirect->status );
		}
	}

	public function test_reserved_addresses_are_never_taken(): void {
		$id = $this->site();

		$admin = $this->post_for( $id, self::pid( 'w' ) );
		$this->assertSame( home_url( '/wp-admin-2/' ), get_permalink( $admin ) );
		$this->assertNotContains( 'wp-admin', Mirror::addresses( $id ) );
	}

	public function test_mirror_addresses_forward_to_root_ones_and_back(): void {
		$id    = $this->site();
		$about = $this->post_for( $id, self::pid( 'b' ) );

		$this->go_to( home_url( '/docs/field-guide/about/' ) );
		$this->assertSame( $about->ID, get_queried_object_id() );
		try {
			Site::to_root();
			$this->fail( 'The mirror address should forward.' );
		} catch ( Redirected $redirect ) {
			$this->assertSame( home_url( '/about/' ), $redirect->location );
			$this->assertSame( 301, $redirect->status );
		}

		// Site mode off: the root address forwards to the mirror's.
		Connections::save( $id, array( 'site' => false ) + Connections::get( $id ) );
		Site::rebuild( $id );
		$this->reset_caches();

		$this->assertSame( home_url( '/docs/field-guide/about/' ), get_permalink( $about ) );
		$this->go_to( home_url( '/about/' ) );
		$this->assertTrue( is_404() );
		try {
			Mirror::redirect_moved();
			$this->fail( 'The root address should forward.' );
		} catch ( Redirected $redirect ) {
			$this->assertSame( home_url( '/docs/field-guide/about/' ), $redirect->location );
		}
	}

	public function test_plain_permalinks_turn_site_mode_off(): void {
		$id = $this->site();

		update_option( 'permalink_structure', '' );
		$this->reset_caches();

		$this->assertSame( '', Site::id() );
		$this->assertSame( array(), Site::paths() );
		$this->assertStringNotContainsString( home_url( '/about/' ), (string) get_permalink( $this->post_for( $id, self::pid( 'b' ) ) ) );

		update_option( 'permalink_structure', '/%postname%/' );
		$this->reset_caches();
		$this->assertSame( $id, Site::id() );
		$this->assertNotSame( array(), Site::paths() );
	}

	public function test_the_blog_steps_aside_for_visitors_only(): void {
		$this->site();
		$post = wp_insert_post( array( 'post_title' => 'Hello', 'post_status' => 'publish', 'post_name' => 'hello' ) );
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Privacy', 'post_status' => 'publish', 'post_name' => 'privacy' ) );

		$this->go_to( get_permalink( $post ) );
		$this->assertTrue( is_singular( 'post' ) );
		Site::step_aside();
		$this->assertTrue( is_404(), 'A visitor gets no posts.' );

		$this->go_to( home_url( '/privacy/' ) );
		Site::step_aside();
		$this->assertSame( $page, get_queried_object_id(), 'Pages stay.' );

		$this->as_role( 'editor' );
		$this->go_to( get_permalink( $post ) );
		Site::step_aside();
		$this->assertFalse( is_404(), 'Editors see the blog.' );
	}

	public function test_search_finds_zfolio_pages_only(): void {
		$id = $this->site();
		wp_insert_post( array( 'post_title' => 'Getting Started post', 'post_content' => 'Getting', 'post_status' => 'publish' ) );

		$this->go_to( home_url( '/?s=Getting' ) );

		$this->assertTrue( is_search() );
		$this->assertSame( array( Mirror::TYPE ), array_values( array_unique( wp_list_pluck( $GLOBALS['wp_query']->posts, 'post_type' ) ) ) );
		$this->assertContains( $this->post_for( $id, self::pid( 's' ) )->ID, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_the_sitemap_leaves_out_the_blog(): void {
		$this->site();

		$this->assertFalse( apply_filters( 'wp_sitemaps_add_provider', new \stdClass(), 'users' ) );
		$this->assertFalse( apply_filters( 'wp_sitemaps_add_provider', new \stdClass(), 'taxonomies' ) );
		$this->assertInstanceOf( \stdClass::class, apply_filters( 'wp_sitemaps_add_provider', new \stdClass(), 'posts' ) );

		$types = apply_filters( 'wp_sitemaps_post_types', array( 'post' => 1, 'page' => 1, Mirror::TYPE => 1 ) );
		$this->assertSame( array( 'page', Mirror::TYPE ), array_keys( $types ) );
	}

	public function test_the_front_page_is_titled_like_one_and_pages_have_descriptions(): void {
		$this->site();
		update_option( 'blogname', 'Acme Docs' );
		update_option( 'blogdescription', 'Everything about Acme' );

		$this->go_to( home_url( '/' ) );
		$this->assertSame( array( 'title' => 'Acme Docs', 'tagline' => 'Everything about Acme' ), apply_filters( 'document_title_parts', array( 'title' => 'Field Guide', 'site' => 'Acme Docs' ) ) );

		ob_start();
		\Bristlecone\Zfolio\Site\Seo::description();
		$this->assertSame( '<meta name="description" content="Welcome to the guide.">' . "\n", ob_get_clean() );

		// A search engine plugin prints its own, and gets the feed's text.
		add_filter( 'bristlecone_zfolio_seo_plugin_active', '__return_true' );
		ob_start();
		\Bristlecone\Zfolio\Site\Seo::description();
		$this->assertSame( '', ob_get_clean() );
		$this->assertSame( 'Welcome to the guide.', apply_filters( 'wpseo_metadesc', '' ) );
		$this->assertSame( 'Their own', apply_filters( 'wpseo_metadesc', 'Their own' ) );
	}

	public function test_noindex_reaches_search_engine_plugins(): void {
		$id   = $this->site();
		$deep = $this->post_for( $id, self::pid( 'd' ) );

		$this->go_to( get_permalink( $deep ) );

		$this->assertArrayHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
		$this->assertSame( 'noindex, follow', apply_filters( 'wpseo_robots', 'index, follow' ) );
		$this->assertSame( array( 'follow' => 'follow', 'noindex' => 'noindex' ), apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index', 'follow' => 'follow' ) ) );
		$this->assertContains( $deep->ID, apply_filters( 'wpseo_exclude_from_sitemap_by_post_ids', array() ) );
		$this->assertContains( $deep->ID, apply_filters( 'aioseo_sitemap_exclude_posts', array( 5 ) ) );
		$this->assertFalse( apply_filters( 'rank_math/sitemap/entry', array( 'loc' => 'x' ), 'post', $deep ) );

		$this->go_to( home_url( '/about/' ) );
		$this->assertSame( 'index, follow', apply_filters( 'wpseo_robots', 'index, follow' ) );
	}

	public function test_a_paused_feed_keeps_showing_but_a_turned_off_one_is_taken_down(): void {
		$id = $this->site();

		Connections::update_state( $id, array( 'status' => 'paused' ) );
		$this->reset_caches();
		$this->assertSame( 'publish', $this->post_for( $id, Tree::ROOT )->post_status );
		$this->assertNotSame( array(), Site::paths() );

		Connections::update_state( $id, array( 'status' => 'revoked' ) );
		$this->reset_caches();
		$root = $this->post_for( $id, Tree::ROOT );
		$this->assertSame( 'draft', $this->post_for( $id, self::pid( 'b' ) )->post_status, 'Taken down, although the setting says keep.' );
		$this->assertSame( 'draft', $this->post_for( $id, self::GUIDES )->post_status );
		$this->assertSame( array( $root->ID => '' ), Site::paths(), 'Only the front page answers.' );
		$this->assertSame( array(), Navigation::items( $id ), 'The menu empties.' );

		// The front page says so, and shows nothing of the feed.
		$this->assertSame( 'publish', $root->post_status );
		$this->assertSame( '', get_post_meta( $root->ID, '_bristlecone_zfolio_page', true ) );
		$this->assertSame( '', $root->post_excerpt );
		$this->assertTrue( Mirror::noindexed( $root ) );
		$this->go_to( home_url( '/' ) );
		$this->assertSame( $root->ID, get_queried_object_id() );
		$GLOBALS['post'] = $root;
		$html            = apply_filters( 'the_content', $root->post_content );
		$this->assertStringContainsString( 'This site has no content yet.', $html );
		$this->assertStringNotContainsString( 'Index text.', $html );
		$this->go_to( home_url( '/about/' ) );
		$this->assertSame( 0, Site::routed() );

		// Blocks and shortcodes for the feed hide it too.
		$this->assertStringNotContainsString( 'zfolio-page', \Bristlecone\Zfolio\Render::page( $id, self::pid( 'b' ) ) );

		// Turned on again: everything is back.
		Connections::update_state( $id, array( 'status' => 'active' ) );
		$this->reset_caches();
		$this->assertSame( 'publish', $this->post_for( $id, self::pid( 'b' ) )->post_status );
		$this->assertSame( self::pid( 'h' ), get_post_meta( $this->post_for( $id, Tree::ROOT )->ID, '_bristlecone_zfolio_page', true ) );
		$this->assertNotSame( array(), Navigation::items( $id ) );
		Connections::update_state( $id, array( 'status' => 'revoked' ) );
		$this->reset_caches();

		// In mirror mode, keep means keep.
		Connections::save( $id, array( 'site' => false ) + Connections::get( $id ) );
		Mirror::reconcile( $id );
		$this->reset_caches();
		$this->assertSame( 'publish', $this->post_for( $id, Tree::ROOT )->post_status );
	}

	public function test_the_feeds_links_have_site_addresses(): void {
		$id    = $this->site();
		$items = Navigation::items( $id );

		$this->assertSame( array( 'About', 'Guides', 'Blog' ), array_column( $items, 'title' ) );
		$this->assertSame( home_url( '/about/' ), $items[0]['url'] );
		$this->assertSame( home_url( '/guides/' ), $items[1]['url'] );
		$this->assertSame( array( home_url( '/guides/getting-started/' ), 'https://example.com/docs' ), array_column( $items[1]['children'], 'url' ) );
		$this->assertSame( 'https://example.com/blog', $items[2]['url'] );
	}

	public function test_without_a_nav_the_top_level_is_the_menu(): void {
		$id = $this->connection( array( 'mirror' => true, 'site' => true, 'takedown' => 'keep' ) );
		$this->serve( 3, array( 'nav' => array() ) );
		$this->sync( $id );

		$items = Navigation::items( $id );

		$this->assertSame( array( 'About', 'Feed', 'Admin Notes', 'Guides' ), array_column( $items, 'title' ) );
		$this->assertSame( array( 'Getting Started', 'Advanced' ), array_column( $items[3]['children'], 'title' ) );
	}

	public function test_the_classic_menu_follows_the_feed_item_by_item(): void {
		$id   = $this->site();
		$menu = Navigation::menu_id();
		$this->assertGreaterThan( 0, $menu, 'A classic theme gets a menu.' );

		set_theme_mod( 'nav_menu_locations', array( 'primary' => $menu ) );

		$before = wp_list_pluck( wp_get_nav_menu_items( $menu ), 'ID', 'title' );
		$this->assertSame( array( 'About', 'Guides', 'Getting Started', 'Plugin docs', 'Blog' ), array_keys( $before ) );
		$guides = wp_get_nav_menu_items( $menu )[1];
		$this->assertSame( (string) $guides->ID, (string) wp_get_nav_menu_items( $menu )[2]->menu_item_parent );

		// Drop Blog, rename About.
		$this->serve(
			4,
			array(
				'nav' => array(
					array( 'title' => 'About Us', 'pageId' => self::pid( 'b' ) ),
					array( 'title' => 'Guides', 'pageId' => self::pid( 'i' ), 'children' => array( array( 'title' => 'Getting Started', 'pageId' => self::pid( 's' ) ), array( 'title' => 'Plugin docs', 'url' => 'https://example.com/docs' ) ) ),
				),
			)
		);
		$this->sync( $id );

		$after = wp_list_pluck( wp_get_nav_menu_items( $menu ), 'ID', 'title' );
		$this->assertSame( $menu, Navigation::menu_id() );
		$this->assertSame( array( 'About Us', 'Guides', 'Getting Started', 'Plugin docs' ), array_keys( $after ) );
		$this->assertSame( $before['About'], $after['About Us'], 'Items keep their ids.' );
		$this->assertSame( $before['Guides'], $after['Guides'] );
		$this->assertSame( $before['Plugin docs'], $after['Plugin docs'] );
		$this->assertSame( array( 'primary' => $menu ), get_theme_mod( 'nav_menu_locations' ) );

		// Site mode off: the menu goes.
		Connections::save( $id, array( 'site' => false ) + Connections::get( $id ) );
		Navigation::sync( $id );
		$this->assertFalse( wp_get_nav_menu_object( $menu ) );
	}

	public function test_block_themes_get_a_navigation_menu_for_the_header(): void {
		$this->block_theme();
		$id = $this->site();

		$navigation = Navigation::navigation_id();
		$this->assertGreaterThan( 0, $navigation );
		$this->assertSame( 0, Navigation::menu_id(), 'No classic menu under a block theme.' );

		$blocks = parse_blocks( get_post( $navigation )->post_content );
		$this->assertSame( array( 'core/navigation-link', 'core/navigation-submenu', 'core/navigation-link' ), array_column( $blocks, 'blockName' ) );
		$this->assertSame( $this->post_for( $id, self::pid( 'b' ) )->ID, $blocks[0]['attrs']['id'] );
		$this->assertSame( 'https://example.com/blog', $blocks[2]['attrs']['url'] );
		$this->assertCount( 2, $blocks[1]['innerBlocks'] );

		$this->as_admin();
		$this->assertSame( '', Navigation::use_in_header() );

		$header = get_block_template( get_stylesheet() . '//header', 'wp_template_part' );
		$this->assertNotEmpty( $header->wp_id, 'Saved as the site’s own copy.' );
		$this->assertStringContainsString( '"ref":' . $navigation, $header->content );
		$this->assertStringContainsString( 'wp:site-title', $header->content, 'The rest of the header stays.' );

		// Edits made in WordPress are replaced on the next update.
		wp_update_post( array( 'ID' => $navigation, 'post_content' => '<!-- wp:navigation-link {"label":"Mine","url":"https://example.com/"} /-->' ) );
		$this->serve( 4 );
		$this->sync( $id );
		$this->assertStringContainsString( 'About', get_post( $navigation )->post_content );
		$this->assertStringNotContainsString( 'Mine', get_post( $navigation )->post_content );
	}

	public function test_use_in_header_opens_a_pattern_that_holds_the_navigation(): void {
		register_block_pattern( 'zftest/header', array( 'title' => 'Header', 'content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--><!-- wp:navigation {"layout":{"type":"flex"}} /--></div><!-- /wp:group -->' ) );
		$this->block_theme( '<!-- wp:pattern {"slug":"zftest/header"} /-->' );
		$this->site();
		$this->as_admin();

		$this->assertSame( '', Navigation::use_in_header() );

		$content = get_block_template( get_stylesheet() . '//header', 'wp_template_part' )->content;
		$this->assertStringNotContainsString( 'wp:pattern', $content );
		$this->assertStringContainsString( '<!-- wp:navigation {"ref":' . Navigation::navigation_id() . ',"layout":{"type":"flex"}} /-->', $content );
		$this->assertStringContainsString( '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /-->', $content );
		unregister_block_pattern( 'zftest/header' );
	}

	public function test_use_in_header_assigns_the_classic_menu_to_the_main_location(): void {
		register_nav_menus( array( 'footer' => 'Footer', 'primary' => 'Primary' ) );
		$this->site();

		$this->assertSame( '', Navigation::use_in_header() );
		$this->assertSame( array( 'primary' => Navigation::menu_id() ), get_theme_mod( 'nav_menu_locations' ) );

		unregister_nav_menu( 'footer' );
		unregister_nav_menu( 'primary' );
	}

	public function test_the_navigation_block_shows_the_links(): void {
		$id = $this->site();

		$this->go_to( home_url( '/guides/getting-started/' ) );
		$html = $this->render( 'navigation', array() );

		$this->assertStringContainsString( '<a href="' . home_url( '/about/' ) . '">About</a>', $html );
		$this->assertStringContainsString( 'class="zfolio-nav-has-children zfolio-nav-current-parent"', $html );
		$this->assertStringContainsString( '<a href="' . home_url( '/guides/getting-started/' ) . '" aria-current="page">Getting Started</a>', $html );
		$this->assertStringContainsString( 'aria-label="Field Guide"', $html );
	}

	public function test_the_sidebar_block_shows_the_tree_and_the_next_page(): void {
		$id = $this->site();

		$this->go_to( home_url( '/guides/getting-started/' ) );
		$html = $this->render( 'sidebar', array( 'showPager' => true ) );

		$this->assertStringContainsString( '<a href="' . home_url( '/guides/getting-started/' ) . '" aria-current="page">Getting Started</a>', $html );
		$this->assertStringContainsString( 'Advanced', $html );
		$this->assertStringNotContainsString( 'Deep Dive</a></li></ul></li></ul>', $html, 'Closed folders are not opened.' );
		$this->assertStringContainsString( 'rel="prev" href="' . home_url( '/guides/' ) . '"', $html );
		$this->assertStringContainsString( 'rel="next" href="' . home_url( '/guides/advanced/' ) . '"', $html );

		$this->go_to( home_url( '/' ) );
		$html = $this->render( 'sidebar', array( 'showPager' => true, 'connection' => $id ) );
		$this->assertStringNotContainsString( 'rel="prev"', $html, 'The front page comes first.' );
		$this->assertStringContainsString( 'rel="next" href="' . home_url( '/about/' ) . '"', $html );
		$this->assertStringNotContainsString( 'zfolio-pager', $this->render( 'sidebar', array( 'showPager' => false ) ) );
	}

	public function test_clashes_are_listed(): void {
		$id = $this->site();
		wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'About', 'post_status' => 'publish', 'post_name' => 'about' ) );

		$clashes = Site::clashes( $id );

		$this->assertArrayHasKey( 'feed', $clashes );
		$this->assertArrayHasKey( 'about', $clashes );
		$this->assertArrayNotHasKey( 'guides', $clashes );
	}

	public function test_the_settings_screen_lists_clashes_and_the_menu(): void {
		$id = $this->site();
		$this->as_admin();
		$_GET['edit'] = $id;

		ob_start();
		\Bristlecone\Zfolio\Admin\SettingsPage::render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( "name=\"site\" value=\"1\" checked='checked'", $html );
		$this->assertStringContainsString( '/feed/, also used by WordPress itself', $html );
		$this->assertStringContainsString( 'nav-menus.php?action=edit&#038;menu=' . Navigation::menu_id(), $html );

		// Another connection can't be turned on too.
		$other        = $this->connection( array( 'mirror' => true, 'mirror_slug' => 'other' ) );
		$_GET['edit'] = $other;
		ob_start();
		\Bristlecone\Zfolio\Admin\SettingsPage::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( "name=\"site\" value=\"1\" disabled='disabled'", $html );
	}

	public function test_upgrade_rereads_manifests_and_cleans_remembered_addresses(): void {
		$id = $this->connection();
		Connections::update_state( $id, array( 'etag' => '"3"' ) );
		update_option( Mirror::MOVED, array( 'docs/caf%c3%a9' => 7 ), false );

		Plugin::upgrade( '1.1.1' );

		$this->assertSame( '', Connections::state( $id )['etag'] );
		$this->assertSame( array( 'docs/café' => 7 ), get_option( Mirror::MOVED ) );
		$this->assertNotFalse( $this->next_sync( $id ) );
	}

	public function test_deleting_the_connection_forgets_its_addresses_and_menus(): void {
		$id = $this->site();
		$this->assertNotFalse( get_option( Site::OPTION ) );

		Mirror::remove( $id );
		Connections::delete( $id );
		Site::rebuild( $id );
		Navigation::sync( $id );

		$this->assertFalse( get_option( Site::OPTION ) );
		$this->assertFalse( get_option( Navigation::OPTION ) );
	}

	public function test_show_only_zfolio_pages_can_be_turned_off(): void {
		$this->site( array( 'site_only' => false ) );
		$post = wp_insert_post( array( 'post_title' => 'Hello', 'post_status' => 'publish', 'post_name' => 'hello' ) );

		$this->go_to( get_permalink( $post ) );
		Site::step_aside();
		$this->assertFalse( is_404(), 'Visitors see the blog.' );

		$this->go_to( home_url( '/?s=Hello' ) );
		$this->assertContains( $post, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->assertInstanceOf( \stdClass::class, apply_filters( 'wp_sitemaps_add_provider', new \stdClass(), 'users' ) );
		$this->assertArrayHasKey( 'post', apply_filters( 'wp_sitemaps_post_types', array( 'post' => 1 ) ) );
	}

	public function test_a_new_classic_menu_fills_an_empty_main_location_only(): void {
		register_nav_menus( array( 'footer' => 'Footer', 'primary' => 'Primary' ) );
		$id = $this->site();

		$this->assertSame( array( 'primary' => Navigation::menu_id() ), get_theme_mod( 'nav_menu_locations' ) );

		// A menu the owner chose stays, even when the plugin's is made again.
		$theirs = wp_create_nav_menu( 'Theirs' );
		set_theme_mod( 'nav_menu_locations', array( 'primary' => $theirs ) );
		wp_delete_nav_menu( Navigation::menu_id() );
		Navigation::sync( $id );
		$this->assertGreaterThan( 0, Navigation::menu_id() );
		$this->assertSame( array( 'primary' => $theirs ), get_theme_mod( 'nav_menu_locations' ) );

		// A new theme with an empty main location gets the menu.
		set_theme_mod( 'nav_menu_locations', array() );
		Navigation::switched_theme();
		$this->assertSame( array( 'primary' => Navigation::menu_id() ), get_theme_mod( 'nav_menu_locations' ) );

		unregister_nav_menu( 'footer' );
		unregister_nav_menu( 'primary' );
	}

	public function test_addresses_wordpress_keeps_are_never_taken(): void {
		// Page slugs can't hold a dot (the contract), and folder names lose
		// theirs, so files such as robots.txt are never taken either.
		$names   = array( 'robots.txt', 'favicon.ico', 'xmlrpc.php', 'wp-login.php', 'wp-cron.php', 'wp-sitemap.xml', '.well-known' );
		$pages   = array( 'home' => self::page_entry( self::pid( 'h' ), array( 'slug' => 'index', 'title' => 'Index', 'order' => 0 ) ) );
		$folders = array();

		foreach ( $names as $n => $name ) {
			$folder    = 'fl_' . str_repeat( chr( ord( 'a' ) + $n ), 26 );
			$folders[] = array( 'id' => $folder, 'title' => $name, 'parents' => array(), 'order' => $n, 'indexPageId' => null );
			$pages[]   = self::page_entry( self::pid( chr( ord( 'k' ) + $n ) ), array( 'slug' => 'page-' . $n, 'title' => 'Page ' . $n, 'parents' => array( $folder ), 'order' => $n + 1 ) );
		}

		foreach ( array( 'wp-json', 'wp-content', 'wp-includes' ) as $n => $slug ) {
			$pages[] = self::page_entry( self::pid( chr( ord( 'x' ) + $n ) ), array( 'slug' => $slug, 'title' => $slug, 'order' => 20 + $n ) );
		}

		$id = $this->connection( array( 'mirror' => true, 'site' => true, 'takedown' => 'keep' ) );
		$this->serve( 3, array( 'nav' => array(), 'folders' => $folders ), $pages );
		$this->sync( $id );
		$slugs = array_merge( $names, array( 'wp-json', 'wp-content', 'wp-includes' ) );

		$addresses = Mirror::addresses( $id );
		$this->assertCount( 1 + 2 * count( $names ) + 3, $addresses );

		foreach ( $slugs as $slug ) {
			$this->assertNotContains( $slug, $addresses, $slug );
		}

		foreach ( array( '/robots.txt', '/favicon.ico', '/wp-sitemap.xml', '/.well-known/security.txt' ) as $path ) {
			$this->go_to( home_url( $path ) );
			$this->assertSame( 0, Site::routed(), $path );
		}

		// WordPress's shortcuts to the dashboard and login are listed as clashes.
		$this->assertStringContainsString( 'WordPress', Mirror::conflict( 'login' ) );
		$this->assertStringContainsString( 'WordPress', Mirror::conflict( 'admin' ) );
		$this->assertStringContainsString( 'WordPress', Mirror::conflict( 'dashboard' ) );
	}

	public function test_the_settings_screen_previews_addresses_before_site_mode_is_on(): void {
		$id = $this->connection( array( 'mirror' => true, 'mirror_slug' => 'docs', 'takedown' => 'keep' ) );
		$this->serve();
		$this->sync( $id );
		$this->as_admin();
		$_GET['edit'] = $id;

		ob_start();
		\Bristlecone\Zfolio\Admin\SettingsPage::render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'With site mode on, its pages and folders would start at these addresses: <code>/</code>, <code>/about/</code>, <code>/feed/</code>', $html );
		$this->assertStringNotContainsString( '<code>/wp-admin/</code>', $html, 'Renamed in site mode.' );
		$this->assertStringContainsString( 'With site mode on, the zFolio page would be shown at each:', $html );
		$this->assertStringContainsString( '/feed/, also used by WordPress itself', $html );
		$this->assertStringContainsString( "name=\"site_only\" value=\"1\" checked='checked'", $html, 'Show only zFolio pages is on by default.' );
		$this->assertStringNotContainsString( 'Use in Header', $html );
	}

	/**
	 * Render one of the plugin's blocks as a page would.
	 *
	 * @param string              $name  Block name without the namespace.
	 * @param array<string,mixed> $attrs Attributes.
	 */
	private function render( string $name, array $attrs ): string {
		return render_block(
			array(
				'blockName'    => 'bristlecone-zfolio/' . $name,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * Switch to a small block theme with a header that has a Navigation block.
	 *
	 * @param string $header The header template part's markup, when not the usual one.
	 */
	private function block_theme( string $header = '' ): void {
		$dir = WP_CONTENT_DIR . '/themes/zftest-block';

		foreach ( array( $dir . '/templates', $dir . '/parts' ) as $each ) {
			if ( ! is_dir( $each ) ) {
				mkdir( $each, 0777, true );
			}
		}

		file_put_contents( $dir . '/style.css', "/*\nTheme Name: zFolio Test Block\n*/\n" );
		file_put_contents( $dir . '/theme.json', '{"version":2,"templateParts":[{"name":"header","title":"Header","area":"header"}]}' );
		file_put_contents( $dir . '/templates/index.html', '<!-- wp:template-part {"slug":"header"} /--><!-- wp:post-content /-->' );
		file_put_contents( $dir . '/parts/header.html', '' !== $header ? $header : '<!-- wp:group --><div class="wp-block-group"><!-- wp:site-title /--><!-- wp:navigation /--></div><!-- /wp:group -->' );

		search_theme_directories( true );
		wp_clean_themes_cache();
		switch_theme( 'zftest-block' );
		$this->reset_caches();
		$this->assertTrue( wp_is_block_theme() );
	}
}
