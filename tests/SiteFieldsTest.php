<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests;

use Bristlecone\Zfolio\Feed\Validator;
use Bristlecone\Zfolio\Mirror\Tree;
use PHPUnit\Framework\TestCase;

// phpcs:disable

/**
 * The site structure fields of feed API v1 (zFolio 0.103.0): the front page,
 * folders' landing pages, and the bar of links, and how the page tree uses them.
 */
final class SiteFieldsTest extends TestCase {

	private const HOME    = 'pg_nbswy3dpeb3w64tmmqqgc3lfmq';
	private const INSTALL = 'pg_mzuwk3debnxw4zlonzsxe2lvmf';
	private const TUNING  = 'pg_orsxg5banvqxi2dnn5zgk3tpoj';
	private const SETUP   = 'fl_mfrggzdfmztwq2lknnwg23tpob';
	private const ADV     = 'fl_onxw2zjanbqxe5dfmfzgk3djmv';

	private function fixture(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/docs/zfolio-feed/v1/fixtures/manifest.json' ), true );
	}

	private function rows( array $manifest ): array {
		return array_map(
			static fn ( array $p ): array => array( 'page_id' => $p['id'], 'slug' => $p['slug'], 'title' => $p['title'], 'description' => $p['description'], 'parents' => $p['parents'], 'sort_order' => $p['order'], 'noindex' => $p['noindex'] ),
			array_values( $manifest['pages'] )
		);
	}

	public function test_fixture_fields_are_read(): void {
		$m = Validator::manifest( $this->fixture() );

		$this->assertSame( self::HOME, $m['home'] );
		$this->assertSame( self::INSTALL, $m['folders'][ self::SETUP ]['index'] );
		$this->assertSame( '', $m['folders'][ self::ADV ]['index'] );
		$this->assertSame(
			array(
				array( 'title' => 'Welcome', 'page' => self::HOME, 'url' => '', 'children' => array() ),
				array(
					'title'    => 'Setup',
					'page'     => self::INSTALL,
					'url'      => '',
					'children' => array( array( 'title' => 'Tuning', 'page' => self::TUNING, 'url' => '', 'children' => array() ) ),
				),
				array( 'title' => 'Blog', 'page' => '', 'url' => 'https://example.com/blog', 'children' => array() ),
			),
			$m['nav']
		);
	}

	public function test_a_feed_from_before_the_fields_still_reads(): void {
		$data = $this->fixture();
		unset( $data['homePageId'], $data['nav'], $data['folders'][0]['indexPageId'] );

		$m = Validator::manifest( $data );

		$this->assertNotNull( $m );
		$this->assertSame( '', $m['home'] );
		$this->assertSame( '', $m['folders'][ self::SETUP ]['index'] );
		$this->assertSame( array(), $m['nav'] );
	}

	public function test_pages_the_feed_doesnt_serve_are_no_front_or_landing_page(): void {
		$data                              = $this->fixture();
		$data['homePageId']                = 'pg_zzzzzzzzzzzzzzzzzzzzzzzzzz';
		$data['folders'][0]['indexPageId'] = 'not an id';

		$m = Validator::manifest( $data );

		$this->assertSame( '', $m['home'] );
		$this->assertSame( '', $m['folders'][ self::SETUP ]['index'] );
	}

	public function test_bad_links_are_left_out_with_their_children(): void {
		$data        = $this->fixture();
		$data['nav'] = array(
			array( 'title' => 'Gone', 'pageId' => 'pg_zzzzzzzzzzzzzzzzzzzzzzzzzz', 'children' => array( array( 'title' => 'Child', 'pageId' => self::TUNING ) ) ),
			array( 'title' => 'Plain', 'url' => 'http://example.com/' ),
			array( 'title' => 'Script', 'url' => 'javascript:alert(1)' ),
			array( 'title' => 'Spaces', 'url' => 'https://example.com/a b' ),
			array( 'title' => 'Login', 'url' => 'https://user:pass@example.com/' ),
			'not a link',
			array( 'title' => str_repeat( 'x', 150 ), 'url' => 'https://example.com/long' ),
			array( 'title' => '', 'pageId' => self::TUNING ),
			array(
				'title'    => 'Deep',
				'url'      => 'https://example.com/deep',
				'children' => array( array( 'title' => 'Grandchild holder', 'url' => 'https://example.com/c', 'children' => array( array( 'title' => 'Too deep', 'url' => 'https://example.com/g' ) ) ) ),
			),
		);

		$nav = Validator::manifest( $data )['nav'];

		$this->assertSame( array( str_repeat( 'x', 100 ), 'Tuning', 'Deep' ), array_column( $nav, 'title' ) );
		$this->assertSame( array(), $nav[2]['children'][0]['children'], 'One level only.' );
	}

	public function test_at_most_twelve_links_a_level(): void {
		$data        = $this->fixture();
		$link        = array( 'title' => 'L', 'url' => 'https://example.com/' );
		$data['nav'] = array_fill( 0, 15, $link + array( 'children' => array_fill( 0, 15, $link ) ) );

		$nav = Validator::manifest( $data )['nav'];

		$this->assertCount( 12, $nav );
		$this->assertCount( 12, $nav[0]['children'] );
	}

	public function test_the_root_shows_the_front_page_and_folders_their_landing_pages(): void {
		$m     = Validator::manifest( $this->fixture() );
		$nodes = Tree::build( 'folder', '', $m['title'], $m['folders'], $this->rows( $m ), $m['home'] );

		$this->assertSame( self::HOME, $nodes['root']['page'] );
		$this->assertSame( 'What this guide covers and how to use it.', $nodes['root']['excerpt'] );
		$this->assertSame( self::INSTALL, $nodes[ self::SETUP ]['page'] );
		$this->assertSame( 'Setup', $nodes[ self::SETUP ]['title'], 'A folder keeps its own name.' );
		$this->assertSame( '', $nodes[ self::ADV ]['page'], 'No landing page: the list of its pages.' );

		// A landing page has one address: its folder's.
		$this->assertArrayNotHasKey( self::HOME, $nodes );
		$this->assertArrayNotHasKey( self::INSTALL, $nodes );
		$this->assertArrayHasKey( self::TUNING, $nodes );
	}

	public function test_a_landing_page_carries_its_noindex(): void {
		$data                       = $this->fixture();
		$data['pages'][1]['noindex'] = true;
		$m                          = Validator::manifest( $data );
		$nodes                      = Tree::build( 'folder', '', $m['title'], $m['folders'], $this->rows( $m ), $m['home'] );

		$this->assertTrue( $nodes[ self::SETUP ]['noindex'] );
	}

	public function test_a_page_is_one_landing_page_only_and_the_root_comes_first(): void {
		$data                              = $this->fixture();
		$data['folders'][0]['indexPageId'] = self::HOME;
		$m                                 = Validator::manifest( $data );
		$nodes                             = Tree::build( 'folder', '', $m['title'], $m['folders'], $this->rows( $m ), $m['home'] );

		$this->assertSame( self::HOME, $nodes['root']['page'] );
		$this->assertSame( '', $nodes[ self::SETUP ]['page'] );
		$this->assertArrayHasKey( self::INSTALL, $nodes );
	}

	public function test_reserved_slugs_are_not_taken_at_the_top(): void {
		$pages = array(
			array( 'page_id' => 'pg_aaaaaaaaaaaaaaaaaaaaaaaaaa', 'slug' => 'wp-admin', 'title' => 'Admin', 'description' => '', 'parents' => array(), 'sort_order' => 0 ),
			array( 'page_id' => 'pg_bbbbbbbbbbbbbbbbbbbbbbbbbb', 'slug' => 'wp-admin', 'title' => 'Admin', 'description' => '', 'parents' => array( 'fl_aaaaaaaaaaaaaaaaaaaaaaaaaa' ), 'sort_order' => 1 ),
		);
		$folders = array( 'fl_aaaaaaaaaaaaaaaaaaaaaaaaaa' => array( 'title' => 'WP JSON', 'parents' => array(), 'order' => 0 ) );
		$nodes   = Tree::build( 'folder', '', 'Docs', $folders, $pages, '', array( 'wp-admin', 'wp-json' ) );

		$this->assertSame( 'wp-admin-2', $nodes['pg_aaaaaaaaaaaaaaaaaaaaaaaaaa']['slug'] );
		$this->assertSame( 'wp-json-2', $nodes['fl_aaaaaaaaaaaaaaaaaaaaaaaaaa']['slug'] );
		$this->assertSame( 'wp-admin', $nodes['pg_bbbbbbbbbbbbbbbbbbbbbbbbbb']['slug'], 'Below the top, nothing is reserved.' );
	}
}
