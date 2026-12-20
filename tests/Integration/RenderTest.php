<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Render;
use Bristlecone\Zfolio\Shortcode;
use Bristlecone\Zfolio\Sync;

// phpcs:disable

/**
 * Who sees stored pages, through the block and the shortcode.
 */
final class RenderTest extends TestCase {

	private string $id = '';

	protected function setUp(): void {
		parent::setUp();

		$this->id = $this->connection();
		$a        = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->serve_page( $a, '<p>Stored text.</p>' );
		( new Sync() )->run( $this->id );
		$this->reset_caches();
	}

	private function shortcode(): string {
		return Shortcode::render( array( 'connection' => $this->id, 'page' => self::pid( 'a' ) ) );
	}

	private function block(): string {
		return do_blocks( '<!-- wp:bristlecone-zfolio/page {"connection":"' . $this->id . '","page":"' . self::pid( 'a' ) . '"} /-->' );
	}

	private function in_post( string $status ): void {
		$post_id         = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => $status,
				'post_title'   => 'Host',
				'post_content' => '',
			)
		);
		$GLOBALS['post'] = get_post( $post_id );
	}

	private function narrow(): void {
		add_filter( 'bristlecone_zfolio_editor_capability', static fn () => 'publish_posts' );
	}

	public function test_visitors_see_published_content_through_block_and_shortcode_alike(): void {
		$this->in_post( 'publish' );

		$this->assertStringContainsString( 'Stored text.', $this->shortcode() );
		$this->assertStringContainsString( 'Stored text.', $this->block() );
	}

	public function test_a_rest_read_of_a_published_post_renders_the_block(): void {
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Host',
				'post_content' => '<!-- wp:bristlecone-zfolio/page {"connection":"' . $this->id . '","page":"' . self::pid( 'a' ) . '"} /-->',
			)
		);

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) );

		$this->assertStringContainsString( 'Stored text.', $response->get_data()['content']['rendered'] );
	}

	public function test_the_narrowed_capability_hides_previews_and_drafts(): void {
		$this->narrow();
		$this->as_role( 'contributor' );
		$this->in_post( 'draft' );

		$this->assertSame( '', $this->shortcode() );
		$this->assertSame( '', $this->block() );

		Render::$block_preview = true;
		$GLOBALS['post']       = null;
		$this->assertSame( '', $this->block() );
		Render::$block_preview = false;
	}

	public function test_the_block_preview_route_marks_the_preview(): void {
		$this->narrow();
		$this->as_role( 'contributor' );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/block-renderer/bristlecone-zfolio/page' );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'attributes', array( 'connection' => $this->id, 'page' => self::pid( 'a' ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( 'Stored text.', (string) $response->get_data()['rendered'] );
		$this->assertFalse( Render::$block_preview, 'The flag ends with the request.' );

		$this->as_role( 'author' );
		$response = rest_do_request( $request );
		$this->assertStringContainsString( 'Stored text.', (string) $response->get_data()['rendered'] );
	}

	public function test_editor_notes_follow_the_capability(): void {
		$this->narrow();
		$this->in_post( 'publish' );

		$this->as_role( 'contributor' );
		$this->assertSame( '', Render::page( $this->id, 'missing-page' ) );

		$this->as_role( 'author' );
		$this->assertStringContainsString( 'zfolio-note', Render::page( $this->id, 'missing-page' ) );
	}

	public function test_hidden_feeds_show_nothing_to_visitors(): void {
		Connections::update_state( $this->id, array( 'status' => 'paused' ) );
		$this->in_post( 'publish' );

		$this->assertSame( '', $this->shortcode() );
	}
}
