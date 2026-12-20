<?php
/**
 * The zFolio Page block.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio;

/**
 * A dynamic block: the editor script is plain wp.* JavaScript with no build
 * step, and the page is rendered on the server from stored content, so a
 * zFolio update shows without resaving the post.
 */
final class Block {

	public const NAME   = 'bristlecone-zfolio/page';
	public const SCRIPT = 'bristlecone-zfolio-page-editor';

	/**
	 * Hook up.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_block' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter_preview' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave_preview' ), 10, 3 );
	}

	/**
	 * Note when the editor asks for the block's preview.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function enter_preview( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && str_starts_with( $request->get_route(), '/wp/v2/block-renderer/' ) ) {
			Render::$block_preview = true;
		}

		return $response;
	}

	/**
	 * The preview is done.
	 *
	 * @param mixed            $response Response.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function leave_preview( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the filter's signature.
		Render::$block_preview = false;

		return $response;
	}

	/**
	 * Register the editor script and the block.
	 */
	public static function register_block(): void {
		wp_register_script(
			self::SCRIPT,
			BRISTLECONE_ZFOLIO_URL . 'blocks/page/index.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-api-fetch', 'wp-i18n', 'wp-url' ),
			BRISTLECONE_ZFOLIO_VERSION,
			true
		);

		wp_set_script_translations( self::SCRIPT, 'bristlecone-zfolio' );

		register_block_type(
			BRISTLECONE_ZFOLIO_DIR . 'blocks/page',
			array( 'render_callback' => array( self::class, 'render' ) )
		);
	}

	/**
	 * Server render.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 */
	public static function render( array $attributes ): string {
		$connection = sanitize_key( (string) ( $attributes['connection'] ?? '' ) );
		$page       = sanitize_text_field( (string) ( $attributes['page'] ?? '' ) );

		$inner = Render::page( $connection, $page );

		if ( '' === $inner ) {
			return '';
		}

		return sprintf( '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), $inner );
	}
}
