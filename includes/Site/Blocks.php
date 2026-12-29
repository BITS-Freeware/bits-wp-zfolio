<?php
/**
 * The zFolio Navigation and zFolio Sidebar blocks.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Site;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Mirror\Tree;
use Bristlecone\Zfolio\Render;
use Bristlecone\Zfolio\Rest;
use WP_Post;

/**
 * Dynamic blocks with a plain wp.* editor script, rendered on the server
 * from stored content, so they follow the feed without resaving anything.
 * Either goes in a block theme's header or sidebar template part, or in a
 * classic theme's widget area.
 */
final class Blocks {

	public const SCRIPT = 'bristlecone-zfolio-site-blocks-editor';
	public const STYLE  = 'bristlecone-zfolio-site-blocks';

	/**
	 * Hook up.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_blocks' ) );
	}

	/**
	 * Register the scripts, the style, and the blocks.
	 */
	public static function register_blocks(): void {
		wp_register_script(
			self::SCRIPT,
			BRISTLECONE_ZFOLIO_URL . 'blocks/site/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-api-fetch', 'wp-i18n' ),
			BRISTLECONE_ZFOLIO_VERSION,
			true
		);

		wp_set_script_translations( self::SCRIPT, 'bristlecone-zfolio' );

		wp_register_style( self::STYLE, BRISTLECONE_ZFOLIO_URL . 'blocks/site/style.css', array(), BRISTLECONE_ZFOLIO_VERSION );

		register_block_type( BRISTLECONE_ZFOLIO_DIR . 'blocks/navigation', array( 'render_callback' => array( self::class, 'render_navigation' ) ) );
		register_block_type( BRISTLECONE_ZFOLIO_DIR . 'blocks/sidebar', array( 'render_callback' => array( self::class, 'render_sidebar' ) ) );
	}

	/**
	 * The mirrored post being viewed, or null.
	 */
	private static function current(): ?WP_Post {
		$post = is_singular( Mirror::TYPE ) ? get_queried_object() : null;

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * The connection a block shows: the one it names, or else the one of the
	 * page being viewed, or else the one in site mode.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 */
	private static function connection( array $attributes ): string {
		$named = sanitize_key( (string) ( $attributes['connection'] ?? '' ) );

		if ( '' !== $named ) {
			return null !== Connections::get( $named ) ? $named : '';
		}

		$post = self::current();

		if ( null !== $post ) {
			return Mirror::connection_of( $post );
		}

		return Site::id();
	}

	/**
	 * Whether a connection's content is hidden because its feed is down.
	 *
	 * @param string $id Connection id.
	 */
	private static function hidden( string $id ): bool {
		$connection = Connections::get( $id );

		if ( null === $connection ) {
			return true;
		}

		if ( Render::previewing() && ! Rest::can_edit() ) {
			return true;
		}

		return 'draft' === Mirror::status( $connection, (string) Connections::state( $id )['status'] );
	}

	/**
	 * The zFolio Navigation block.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 */
	public static function render_navigation( array $attributes ): string {
		$id = self::connection( $attributes );

		if ( '' === $id || self::hidden( $id ) ) {
			return '';
		}

		$items = Navigation::items( $id );

		if ( ! $items ) {
			return '';
		}

		$current = self::current();
		$here    = null !== $current ? $current->ID : 0;
		$list    = '';

		foreach ( $items as $item ) {
			$sub = '';

			foreach ( $item['children'] as $child ) {
				$sub .= '<li>' . self::link( $child, $here ) . '</li>';
			}

			$open  = $here > 0 && in_array( $here, array_column( $item['children'], 'post' ), true );
			$class = trim( ( '' !== $sub ? 'zfolio-nav-has-children' : '' ) . ( $open ? ' zfolio-nav-current-parent' : '' ) );
			$list .= '<li' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>' . self::link( $item, $here ) . ( '' !== $sub ? '<ul class="zfolio-nav-sub">' . $sub . '</ul>' : '' ) . '</li>';
		}

		$label = (string) Connections::state( $id )['title'];

		return sprintf(
			'<nav %1$s aria-label="%2$s"><ul>%3$s</ul></nav>',
			get_block_wrapper_attributes( array( 'class' => 'zfolio-nav' ) ),
			esc_attr( '' !== $label ? $label : __( 'zFolio', 'bristlecone-zfolio' ) ),
			$list
		);
	}

	/**
	 * One link, marked when it is the page being viewed.
	 *
	 * @param array<string,mixed> $item Link.
	 * @param int                 $here Post being viewed, or 0.
	 */
	private static function link( array $item, int $here ): string {
		$title = esc_html( (string) $item['title'] );

		if ( '' === (string) $item['url'] ) {
			return '<span>' . $title . '</span>';
		}

		$current = $here > 0 && (int) $item['post'] === $here ? ' aria-current="page"' : '';

		return '<a href="' . esc_url( (string) $item['url'] ) . '"' . $current . '>' . $title . '</a>';
	}

	/**
	 * The zFolio Sidebar block: the feed's pages as a tree, opened along the
	 * way to the page being viewed, and links to the previous and next page
	 * in reading order. Only mirrored connections have pages of their own.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 */
	public static function render_sidebar( array $attributes ): string {
		$id = self::connection( $attributes );

		if ( '' === $id || self::hidden( $id ) || empty( Connections::get( $id )['mirror'] ) ) {
			return '';
		}

		$root = Mirror::find( $id, Tree::ROOT );

		if ( null === $root || 'publish' !== $root->post_status ) {
			return '';
		}

		$current  = self::current();
		$here     = null !== $current && Mirror::connection_of( $current ) === $id ? $current->ID : 0;
		$open     = $here > 0 ? array_map( 'intval', get_post_ancestors( $here ) ) : array();
		$children = Navigation::children( $id );

		$tree = '<ul>' . self::level( $root->ID, $children, $here, $open ) . '</ul>';
		$home = '<p class="zfolio-sidebar-home">' . self::post_link( $root, $here ) . '</p>';

		$pager = '';

		if ( $here > 0 && ! empty( $attributes['showPager'] ?? true ) ) {
			$pager = self::pager( $id, $here );
		}

		return sprintf(
			'<nav %1$s aria-label="%2$s">%3$s%4$s%5$s</nav>',
			get_block_wrapper_attributes( array( 'class' => 'zfolio-sidebar' ) ),
			esc_attr__( 'Pages', 'bristlecone-zfolio' ),
			$home,
			$tree,
			$pager
		);
	}

	/**
	 * One level of the tree, with the levels below the open folders.
	 *
	 * @param int                      $parent   Parent post.
	 * @param array<int,list<WP_Post>> $children Posts by parent.
	 * @param int                      $here     Post being viewed, or 0.
	 * @param list<int>                $open     Its ancestors.
	 */
	private static function level( int $parent, array $children, int $here, array $open ): string {
		$out = '';

		foreach ( $children[ $parent ] ?? array() as $post ) {
			$below = '';

			if ( isset( $children[ $post->ID ] ) && ( $post->ID === $here || in_array( $post->ID, $open, true ) ) ) {
				$below = '<ul>' . self::level( $post->ID, $children, $here, $open ) . '</ul>';
			}

			$out .= '<li>' . self::post_link( $post, $here ) . $below . '</li>';
		}

		return $out;
	}

	/**
	 * A link to a mirrored post.
	 *
	 * @param WP_Post $post Post.
	 * @param int     $here Post being viewed, or 0.
	 */
	private static function post_link( WP_Post $post, int $here ): string {
		return '<a href="' . esc_url( (string) get_permalink( $post ) ) . '"' . ( $post->ID === $here ? ' aria-current="page"' : '' ) . '>' . esc_html( get_the_title( $post ) ) . '</a>';
	}

	/**
	 * Links to the previous and next page in reading order.
	 *
	 * @param string $id   Connection id.
	 * @param int    $here Post being viewed.
	 */
	private static function pager( string $id, int $here ): string {
		$order = Navigation::reading_order( $id );
		$at    = array_search( $here, array_map( static fn ( WP_Post $post ): int => $post->ID, $order ), true );

		if ( false === $at ) {
			return '';
		}

		$out = '';

		if ( $at > 0 ) {
			$prev = $order[ $at - 1 ];
			/* translators: %s: page title. */
			$out .= '<a class="zfolio-pager-prev" rel="prev" href="' . esc_url( (string) get_permalink( $prev ) ) . '">' . esc_html( sprintf( __( '← %s', 'bristlecone-zfolio' ), get_the_title( $prev ) ) ) . '</a>';
		}

		if ( $at < count( $order ) - 1 ) {
			$next = $order[ $at + 1 ];
			/* translators: %s: page title. */
			$out .= '<a class="zfolio-pager-next" rel="next" href="' . esc_url( (string) get_permalink( $next ) ) . '">' . esc_html( sprintf( __( '%s →', 'bristlecone-zfolio' ), get_the_title( $next ) ) ) . '</a>';
		}

		return '' !== $out ? '<div class="zfolio-pager">' . $out . '</div>' : '';
	}
}
