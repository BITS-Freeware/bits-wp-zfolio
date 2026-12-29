<?php
/**
 * Mirror mode: keep a connection's pages as read-only WordPress pages.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Mirror;

use Bristlecone\Zfolio\Cache;
use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Render;
use Bristlecone\Zfolio\Site\Navigation;
use Bristlecone\Zfolio\Site\Site;
use Bristlecone\Zfolio\Store;
use Bristlecone\Zfolio\Sync;
use WP_Post;

/**
 * Mirrored pages are posts of a hierarchical post type, one per folder and
 * page, under a root post per connection. Their content always comes from the
 * stored page at render time; the post holds plain text only so site search
 * finds it. Nobody edits them in WordPress: zFolio is the source.
 */
final class Mirror {

	public const TYPE        = 'bristlecone_zfolio';
	public const BASE_OPTION = 'bristlecone_zfolio_mirror_base';
	public const MOVED       = 'bristlecone_zfolio_mirror_moved';
	public const FLUSH       = 'bristlecone_zfolio_flush_rewrite';
	public const HOOK        = 'bristlecone_zfolio_mirror';

	private const META_NODE    = '_bristlecone_zfolio_node';
	private const META_CONN    = '_bristlecone_zfolio_conn';
	private const META_HASH    = '_bristlecone_zfolio_hash';
	private const META_SLUG    = '_bristlecone_zfolio_slug';
	private const META_NOINDEX = '_bristlecone_zfolio_noindex';
	private const META_GEN     = '_bristlecone_zfolio_gen';

	/**
	 * How mirrored posts are written. A post written by an older version is
	 * written again on the next reconcile. 2: brackets escaped in the text
	 * copy, the wanted slug and noindex kept in meta.
	 */
	public const GENERATION = 2;

	/**
	 * Longest wait before reconciling again after a post couldn't be written.
	 */
	private const MAX_RETRY_WAIT = 6 * HOUR_IN_SECONDS;

	/**
	 * Most post writes in one run; the rest follow in a scheduled run.
	 */
	public const BATCH = 100;

	/**
	 * Most remembered old addresses.
	 */
	private const MOVED_MAX = 1000;

	/**
	 * What each connection was last reconciled at, this request.
	 *
	 * @var array<string,string>
	 */
	private static array $done = array();

	/**
	 * Published mirrored posts by page id, per connection, this request.
	 *
	 * @var array<string,array<string,int>>
	 */
	private static array $targets = array();

	/**
	 * Mirrored posts whose content is being filtered, by placeholder.
	 *
	 * @var array<string,int>
	 */
	private static array $runs = array();

	/**
	 * Hook up.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_action( 'init', array( self::class, 'maybe_flush' ), 99 );
		add_action( 'bristlecone_zfolio_synced', array( self::class, 'reconcile' ) );
		add_action( 'bristlecone_zfolio_status_changed', array( self::class, 'reconcile' ) );
		add_action( self::HOOK, array( self::class, 'reconcile' ) );
		add_filter( 'the_content', array( self::class, 'content_start' ), PHP_INT_MIN );
		add_filter( 'the_content', array( self::class, 'content' ), PHP_INT_MAX );
		add_filter( 'map_meta_cap', array( self::class, 'read_only' ), 10, 4 );
		add_filter( 'bristlecone_zfolio_page_url', array( self::class, 'page_url' ), 5, 3 );
		add_action( 'template_redirect', array( self::class, 'redirect_moved' ) );
		add_filter( 'single_template_hierarchy', array( self::class, 'page_template' ) );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'sitemap_args' ), 10, 2 );
	}

	/**
	 * Whether any connection mirrors its pages.
	 */
	public static function active(): bool {
		foreach ( Connections::all() as $connection ) {
			if ( ! empty( $connection['mirror'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What already uses an address prefix on this site, for people, or ''
	 * when nothing does. Rewrite rules for mirrored pages come before page
	 * rules, so a prefix that a page, post type, or taxonomy already owns
	 * would hide what is there.
	 *
	 * @param string $base Address prefix, such as "docs".
	 */
	public static function conflict( string $base ): string {
		global $wp_rewrite;

		$page = get_page_by_path( $base, OBJECT, 'page' );

		if ( $page instanceof WP_Post && 'trash' !== $page->post_status ) {
			/* translators: %s: page title. */
			return sprintf( __( 'the page “%s”', 'bristlecone-zfolio' ), get_the_title( $page ) );
		}

		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( self::TYPE === $type->name || false === $type->rewrite ) {
				continue;
			}

			$slugs = array( strtok( trim( (string) ( $type->rewrite['slug'] ?? $type->name ), '/' ), '/' ) );

			if ( is_string( $type->has_archive ) ) {
				$slugs[] = strtok( trim( $type->has_archive, '/' ), '/' );
			}

			if ( in_array( $base, $slugs, true ) ) {
				/* translators: %s: post type name. */
				return sprintf( __( 'the post type “%s”', 'bristlecone-zfolio' ), $type->labels->name );
			}
		}

		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( false !== $taxonomy->rewrite && strtok( trim( (string) ( $taxonomy->rewrite['slug'] ?? $taxonomy->name ), '/' ), '/' ) === $base ) {
				/* translators: %s: taxonomy name. */
				return sprintf( __( 'the taxonomy “%s”', 'bristlecone-zfolio' ), $taxonomy->labels->name );
			}
		}

		// WordPress also forwards /admin/, /dashboard/, and /login/ to the
		// dashboard and login screen, when nothing else answers there.
		$reserved = array( rest_get_url_prefix(), 'wp-admin', 'wp-content', 'wp-includes', 'feed', 'embed', 'admin', 'dashboard', 'login' );

		if ( $wp_rewrite instanceof \WP_Rewrite ) {
			array_push( $reserved, $wp_rewrite->search_base, $wp_rewrite->comments_base, $wp_rewrite->pagination_base, $wp_rewrite->author_base );
		}

		if ( in_array( $base, $reserved, true ) ) {
			return __( 'WordPress itself', 'bristlecone-zfolio' );
		}

		return '';
	}

	/**
	 * The address prefix, such as "docs".
	 */
	public static function base(): string {
		$base = sanitize_title( (string) get_option( self::BASE_OPTION, 'docs' ) );

		return '' !== $base ? $base : 'docs';
	}

	/**
	 * Register the post type. Its addresses (and their rewrite rules) exist
	 * only while a connection mirrors its pages, so a site that never uses
	 * mirror mode keeps the prefix free.
	 */
	public static function register_type(): void {
		$active = self::active();

		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'zFolio Pages', 'bristlecone-zfolio' ),
					'singular_name' => __( 'zFolio Page', 'bristlecone-zfolio' ),
				),
				'public'              => true,
				'hierarchical'        => true,
				'show_ui'             => false,
				'show_in_nav_menus'   => true,
				'show_in_rest'        => false,
				'exclude_from_search' => false,
				'has_archive'         => false,
				'supports'            => array( 'title', 'excerpt', 'page-attributes' ),
				'rewrite'             => $active ? array(
					'slug'       => self::base(),
					'with_front' => false,
				) : false,
				'query_var'           => $active,
				'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Flush rewrite rules once after the prefix changes or mirroring starts.
	 */
	public static function maybe_flush(): void {
		if ( get_option( self::FLUSH ) ) {
			delete_option( self::FLUSH );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Ask for a rewrite flush on the next request.
	 */
	public static function request_flush(): void {
		update_option( self::FLUSH, 1, true );
	}

	/**
	 * Nobody edits or deletes mirrored posts in WordPress.
	 *
	 * @param array<int,string> $caps    Primitive caps.
	 * @param string            $cap     Meta cap.
	 * @param int               $user_id User.
	 * @param array<int,mixed>  $args    Arguments.
	 * @return array<int,string>
	 */
	public static function read_only( array $caps, string $cap, int $user_id, array $args ): array {
		if ( in_array( $cap, array( 'edit_post', 'delete_post' ), true ) && isset( $args[0] ) && self::TYPE === get_post_type( (int) $args[0] ) ) {
			return array( 'do_not_allow' );
		}

		return $caps;
	}

	/**
	 * Mark a mirrored post's own content: swap it for a placeholder before
	 * any other filter runs, so nothing (shortcodes, wpautop) works on the
	 * text copy. Other text filtered while a mirrored post is the global post
	 * (a widget, another plugin's call) is left alone.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function content_start( $content ) {
		$post = get_post();

		if ( ! $post instanceof WP_Post || self::TYPE !== $post->post_type || ! is_string( $content ) || $content !== $post->post_content ) {
			return $content;
		}

		static $nonce = '';

		if ( '' === $nonce ) {
			$nonce = bin2hex( random_bytes( 8 ) );
		}

		// Letters and digits only, which no content filter changes.
		$token                = 'ZFOLIOMIRROR' . $post->ID . 'N' . $nonce;
		self::$runs[ $token ] = $post->ID;

		return $token;
	}

	/**
	 * Put the stored page where content_start() left its placeholder, after
	 * every other filter, so what other plugins add around it stays.
	 *
	 * @param mixed $content Content.
	 * @return mixed
	 */
	public static function content( $content ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}

		foreach ( self::$runs as $token => $post_id ) {
			if ( ! str_contains( $content, $token ) ) {
				continue;
			}

			unset( self::$runs[ $token ] );

			$post = get_post( $post_id );
			$html = $post instanceof WP_Post ? self::rendered( $post ) : '';

			// wpautop wraps the placeholder in a paragraph of its own.
			$content = (string) preg_replace_callback( '#<p>\s*' . $token . '\s*</p>\s*|' . $token . '#', static fn (): string => $html, $content, 1 );
		}

		return $content;
	}

	/**
	 * A mirrored post's page, or a folder's list of pages.
	 *
	 * @param WP_Post $post Mirrored post.
	 */
	private static function rendered( WP_Post $post ): string {
		[ $connection_id ] = explode( '|', (string) get_post_meta( $post->ID, self::META_NODE, true ), 2 );
		$page              = (string) get_post_meta( $post->ID, '_bristlecone_zfolio_page', true );

		if ( '' !== $page ) {
			return self::without_title( Render::page( $connection_id, $page, 'zfolio-mirror' ), $post );
		}

		$list = self::children_list( $post );

		if ( '' === $list && 0 === (int) $post->post_parent && Site::id() === $connection_id ) {
			// The site's front page, with nothing published below it.
			return '<p class="zfolio-empty">' . esc_html__( 'This site has no content yet.', 'bristlecone-zfolio' ) . '</p>';
		}

		return $list;
	}

	/**
	 * Ask search engines to leave out a mirrored page the feed marks noindex.
	 *
	 * @param array<string,mixed> $robots Robots directives.
	 * @return array<string,mixed>
	 */
	public static function robots( array $robots ): array {
		$post = get_queried_object();

		if ( is_singular( self::TYPE ) && $post instanceof WP_Post && self::noindexed( $post ) ) {
			return wp_robots_no_robots( $robots );
		}

		return $robots;
	}

	/**
	 * Leave mirrored pages the feed marks noindex out of the site's sitemap.
	 *
	 * @param array<string,mixed> $args      WP_Query arguments.
	 * @param string              $post_type Post type.
	 * @return array<string,mixed>
	 */
	public static function sitemap_args( array $args, string $post_type ): array {
		if ( self::TYPE !== $post_type ) {
			return $args;
		}

		$args['meta_query']   = (array) ( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['meta_query'][] = array(
			'key'     => self::META_NOINDEX,
			'compare' => 'NOT EXISTS',
		);

		return $args;
	}

	/**
	 * Drop a page's opening heading when it only repeats the title the theme
	 * already shows.
	 *
	 * @param string  $html Rendered page.
	 * @param WP_Post $post Mirrored post.
	 */
	private static function without_title( string $html, WP_Post $post ): string {
		/**
		 * Whether mirrored pages drop an opening heading that repeats their title.
		 *
		 * @param bool    $strip Default true.
		 * @param WP_Post $post  Mirrored post.
		 */
		if ( ! apply_filters( 'bristlecone_zfolio_mirror_strip_title', true, $post ) ) {
			return $html;
		}

		if ( ! preg_match( '#^(<div[^>]*>)\s*<h1\b[^>]*>(.*?)</h1>\s*#s', $html, $match ) ) {
			return $html;
		}

		$heading = trim( html_entity_decode( wp_strip_all_tags( $match[2] ), ENT_QUOTES, 'UTF-8' ) );
		$title   = trim( html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ) );

		if ( $heading !== $title ) {
			return $html;
		}

		return $match[1] . substr( $html, strlen( $match[0] ) );
	}

	/**
	 * Mirrored pages use the theme's page template, not its post template.
	 *
	 * @param string[] $templates Candidate templates, most specific first.
	 * @return string[]
	 */
	public static function page_template( array $templates ): array {
		$post = get_queried_object();

		if ( ! $post instanceof WP_Post || self::TYPE !== $post->post_type ) {
			return $templates;
		}

		$at = array_search( 'single.php', $templates, true );

		if ( false === $at ) {
			return $templates;
		}

		array_splice( $templates, (int) $at, 0, array( 'page.php' ) );

		return $templates;
	}

	/**
	 * A folder's (or the root's) contents as a list of links.
	 *
	 * @param WP_Post $post Folder post.
	 */
	private static function children_list( WP_Post $post ): string {
		$children = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_parent'    => $post->ID,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- One folder's children; feeds hold at most 2,000 pages.
				'no_found_rows'  => true,
			)
		);

		if ( ! $children ) {
			return '';
		}

		$items = '';

		foreach ( $children as $child ) {
			$excerpt = '' !== $child->post_excerpt ? '<br><span class="zfolio-mirror-excerpt">' . esc_html( $child->post_excerpt ) . '</span>' : '';
			$items  .= '<li><a href="' . esc_url( (string) get_permalink( $child ) ) . '">' . esc_html( get_the_title( $child ) ) . '</a>' . $excerpt . '</li>';
		}

		return '<ul class="zfolio-mirror-index">' . $items . '</ul>';
	}

	/**
	 * Links between pages of a mirrored connection point at the mirror.
	 *
	 * @param string|null $url           URL so far.
	 * @param string      $connection_id Connection id.
	 * @param string      $slug          Page slug.
	 * @return string|null
	 */
	public static function page_url( $url, string $connection_id, string $slug ) {
		$connection = Connections::get( $connection_id );

		if ( null === $connection || empty( $connection['mirror'] ) ) {
			return $url;
		}

		$page_id = Store::slugs( $connection_id )[ $slug ] ?? '';
		$post_id = self::targets( $connection_id )[ $page_id ] ?? 0;

		return $post_id > 0 ? (string) get_permalink( $post_id ) : $url;
	}

	/**
	 * Published mirrored posts by page id, read once per request.
	 *
	 * @param string $connection_id Connection id.
	 * @return array<string,int>
	 */
	private static function targets( string $connection_id ): array {
		if ( isset( self::$targets[ $connection_id ] ) ) {
			return self::$targets[ $connection_id ];
		}

		$out = array();

		foreach ( self::posts( $connection_id ) as $post ) {
			$page = (string) get_post_meta( $post->ID, '_bristlecone_zfolio_page', true );

			if ( '' !== $page && 'publish' === $post->post_status ) {
				$out[ $page ] = $post->ID;
			}
		}

		self::$targets[ $connection_id ] = $out;

		return $out;
	}

	/**
	 * Bring a connection's mirrored posts in line with its stored pages.
	 *
	 * @param string $id Connection id.
	 */
	public static function reconcile( $id ): void {
		$id         = (string) $id;
		$connection = Connections::get( $id );

		if ( null === $connection || empty( $connection['mirror'] ) ) {
			self::remove( $id );
			return;
		}

		$state = Connections::state( $id );
		$mark  = $state['status'] . '|' . $state['revision'] . '|' . (int) $state['pending'] . '|' . (int) $state['last_changed'] . '|' . md5( (string) wp_json_encode( $connection ) );

		// One pass per state per request: a sync can trigger both hooks.
		if ( ( self::$done[ $id ] ?? '' ) === $mark ) {
			return;
		}

		self::$done[ $id ] = $mark;

		$taken = self::status( $connection, (string) $state['status'] );

		if ( 'new' === $state['status'] || ! empty( $state['pending'] ) ) {
			return; // Wait for a complete first sync.
		}

		// Only pages that were fetched; one never fetched has nothing to show.
		$rows = array_values( array_filter( Store::index( $id ), static fn ( array $row ): bool => ! empty( $row['has_html'] ) ) );
		$tree = Tree::build( (string) $state['kind'], (string) $connection['mirror_slug'], (string) $state['title'], (array) $state['folders'], $rows, (string) $state['home'], ! empty( $connection['site'] ) ? Site::RESERVED : array() );
		$hash = array();

		foreach ( $rows as $row ) {
			$hash[ (string) $row['page_id'] ] = (string) $row['hash'];
		}

		// A site-mode feed that was turned off keeps an empty front page, so
		// the site says it has no content yet rather than show the blog.
		$emptied = 'revoked' === $state['status'] && ! empty( $connection['site'] );

		if ( $emptied && isset( $tree[ Tree::ROOT ] ) ) {
			$tree[ Tree::ROOT ] = array(
				'page'    => '',
				'excerpt' => '',
				'noindex' => true,
			) + $tree[ Tree::ROOT ];
		}

		$existing   = self::posts( $id );
		$writes     = 0;
		$changed    = array();
		$ids        = array();
		$skipped    = false;
		$structural = false;

		foreach ( $tree as $key => $node ) {
			$post      = $existing[ $key ] ?? null;
			$parent_id = '' === $node['parent'] ? 0 : (int) ( $ids[ $node['parent'] ] ?? 0 );
			$status    = $emptied && Tree::ROOT === $key ? 'publish' : $taken;

			if ( '' !== $node['parent'] && 0 === $parent_id ) {
				$skipped = true;
				continue; // Its parent couldn't be written; tried again below.
			}

			$page_hash = '' !== $node['page'] ? ( $hash[ $node['page'] ] ?? '' ) : '';

			// The slug is compared with the one asked for, not the one WordPress
			// gave the post (it renames a slug that collides or is reserved), so
			// a renamed post isn't written again on every reconcile.
			$same = null !== $post
				&& $post->post_title === $node['title']
				&& self::wanted_slug( $post ) === $node['slug']
				&& (int) $post->post_parent === $parent_id
				&& (int) $post->menu_order === $node['order']
				&& $post->post_excerpt === $node['excerpt']
				&& $post->post_status === $status
				&& (string) get_post_meta( $post->ID, '_bristlecone_zfolio_page', true ) === $node['page']
				&& (string) get_post_meta( $post->ID, self::META_HASH, true ) === $page_hash
				&& (string) get_post_meta( $post->ID, self::META_NOINDEX, true ) === ( $node['noindex'] ? '1' : '' )
				&& (int) get_post_meta( $post->ID, self::META_GEN, true ) === self::GENERATION;

			if ( $same ) {
				$ids[ $key ] = $post->ID;
				continue;
			}

			if ( $writes >= self::BATCH ) {
				wp_schedule_single_event( time() + 30, self::HOOK, array( $id ) );
				return;
			}

			$structural = $structural || null === $post
				|| $post->post_title !== $node['title']
				|| self::wanted_slug( $post ) !== $node['slug']
				|| (int) $post->post_parent !== $parent_id
				|| (int) $post->menu_order !== $node['order']
				|| $post->post_status !== $status;

			$post_id = self::write( $id, $node, $parent_id, $status, $page_hash, $post );

			++$writes;

			if ( $post_id > 0 ) {
				$ids[ $key ] = $post_id;
				$changed[]   = $post_id;
			} else {
				$skipped = true;
			}
		}

		// Which post now shows each page, so a page that became a landing
		// page (or stopped being one) keeps its old address working.
		$shown_by = array();

		foreach ( $tree as $key => $node ) {
			if ( '' !== $node['page'] && isset( $ids[ $key ] ) ) {
				$shown_by[ $node['page'] ] = $ids[ $key ];
			}
		}

		foreach ( $existing as $key => $post ) {
			if ( ! isset( $tree[ $key ] ) ) {
				$page = (string) get_post_meta( $post->ID, '_bristlecone_zfolio_page', true );

				if ( '' !== $page && isset( $shown_by[ $page ] ) && 'publish' === $post->post_status ) {
					self::remember_move( $post, $shown_by[ $page ] );
				}

				$structural = true;
				Cache::purge_posts( array( $post->ID ) );
				wp_delete_post( $post->ID, true );
			}
		}

		if ( $changed ) {
			Cache::purge_posts( array_values( array_unique( $changed ) ) );
		}

		self::$targets = array();

		Site::rebuild( $id );
		Navigation::sync( $id );

		if ( $structural ) {
			/**
			 * Fires when a mirrored connection's pages were added, removed,
			 * moved, renamed, or reordered, which changes every list and
			 * menu of its pages.
			 *
			 * @param string $id Connection id.
			 */
			do_action( 'bristlecone_zfolio_mirror_structure_changed', $id );
		}

		self::retry_later( $id, $skipped, (int) $state['mirror_retries'] );
	}

	/**
	 * The status a connection's mirrored posts should have. A paused or
	 * turned-off feed follows the connection's takedown setting, except that
	 * a site-mode feed that was turned off is always taken down: zFolio has
	 * withdrawn it, and in site mode it is the whole site.
	 *
	 * @param array<string,mixed> $connection Settings.
	 * @param string              $status     Feed status.
	 */
	public static function status( array $connection, string $status ): string {
		if ( 'revoked' === $status && ! empty( $connection['site'] ) ) {
			return 'draft';
		}

		return in_array( $status, array( 'paused', 'revoked' ), true ) && 'hide' === $connection['takedown'] ? 'draft' : 'publish';
	}

	/**
	 * After a post couldn't be written (and its children were skipped), try
	 * the reconcile again, waiting longer each time; after a clean pass,
	 * reset the wait.
	 *
	 * @param string $id      Connection id.
	 * @param bool   $skipped Whether anything was left unwritten.
	 * @param int    $retries Retries so far.
	 */
	private static function retry_later( string $id, bool $skipped, int $retries ): void {
		if ( ! $skipped ) {
			if ( 0 !== $retries ) {
				Connections::update_state( $id, array( 'mirror_retries' => 0 ) );
			}
			return;
		}

		Connections::update_state( $id, array( 'mirror_retries' => $retries + 1 ) );

		if ( ! wp_next_scheduled( self::HOOK, array( $id ) ) ) {
			$wait = (int) min( self::MAX_RETRY_WAIT, Sync::CONTINUE_AFTER * ( 2 ** min( 16, $retries ) ) );
			wp_schedule_single_event( time() + $wait, self::HOOK, array( $id ) );
		}
	}

	/**
	 * The slug a post was written with: the one asked for, which WordPress
	 * may have changed. Posts written before 1.1.1 only have their own.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function wanted_slug( WP_Post $post ): string {
		$wanted = (string) get_post_meta( $post->ID, self::META_SLUG, true );

		return '' !== $wanted ? $wanted : $post->post_name;
	}

	/**
	 * Insert or update one mirrored post.
	 *
	 * @param string              $id        Connection id.
	 * @param array<string,mixed> $node      Tree node.
	 * @param int                 $parent_id Parent post.
	 * @param string              $status    Post status.
	 * @param string              $page_hash Stored page hash.
	 * @param WP_Post|null        $post      Existing post.
	 */
	private static function write( string $id, array $node, int $parent_id, string $status, string $page_hash, ?WP_Post $post ): int {
		if ( null !== $post && 'publish' === $post->post_status && ( self::wanted_slug( $post ) !== $node['slug'] || (int) $post->post_parent !== $parent_id ) ) {
			self::remember_move( $post );
		}

		$text = '';

		if ( '' !== $node['page'] ) {
			$row  = Store::get( $id, (string) $node['page'] );
			$text = null !== $row ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $row['html'] ) ) ) : '';
		}

		$data = array(
			'post_type'      => self::TYPE,
			'post_title'     => (string) $node['title'],
			'post_name'      => (string) $node['slug'],
			'post_parent'    => $parent_id,
			'menu_order'     => (int) $node['order'],
			'post_excerpt'   => (string) $node['excerpt'],
			'post_status'    => $status,
			// Plain text for search and feeds; display comes from the store.
			// Brackets are escaped so nothing that reads the text runs it as
			// shortcodes.
			'post_content'   => str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_html( $text ) ),
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'meta_input'     => array(
				self::META_NODE            => $id . '|' . $node['key'],
				self::META_CONN            => $id,
				'_bristlecone_zfolio_page' => (string) $node['page'],
				self::META_HASH            => $page_hash,
				self::META_SLUG            => (string) $node['slug'],
				self::META_GEN             => self::GENERATION,
			),
		);

		if ( null !== $post ) {
			$data['ID'] = $post->ID;
		}

		$result = null !== $post ? wp_update_post( wp_slash( $data ), true ) : wp_insert_post( wp_slash( $data ), true );

		if ( is_wp_error( $result ) || 0 === (int) $result ) {
			return 0;
		}

		if ( $node['noindex'] ) {
			update_post_meta( (int) $result, self::META_NOINDEX, '1' );
		} else {
			delete_post_meta( (int) $result, self::META_NOINDEX );
		}

		return (int) $result;
	}

	/**
	 * Remember a post's current address before it moves.
	 *
	 * @param WP_Post $post   Post.
	 * @param int     $target Post now at the address's content, when not the
	 *                        same post (one about to be deleted).
	 */
	private static function remember_move( WP_Post $post, int $target = 0 ): void {
		$path = self::relative_path( (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH ) );

		if ( '' === $path ) {
			return;
		}

		$moved = (array) get_option( self::MOVED, array() );
		unset( $moved[ $path ] );
		$moved[ $path ] = $target > 0 ? $target : $post->ID;

		if ( count( $moved ) > self::MOVED_MAX ) {
			$moved = array_slice( $moved, -self::MOVED_MAX, null, true );
		}

		update_option( self::MOVED, $moved, false );
	}

	/**
	 * Send a visitor at an old address to where the page is now.
	 */
	public static function redirect_moved(): void {
		if ( ! is_404() ) {
			return;
		}

		$path    = self::relative_path( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared, never output.
		$moved   = (array) get_option( self::MOVED, array() );
		$post_id = (int) ( $moved[ $path ] ?? 0 );

		if ( 0 === $post_id ) {
			$post_id = Site::former( $path );
		}

		if ( 0 === $post_id ) {
			return;
		}

		$post = get_post( $post_id );

		if ( $post instanceof WP_Post && self::TYPE === $post->post_type && 'publish' === $post->post_status ) {
			wp_safe_redirect( (string) get_permalink( $post ), 301 );
			exit;
		}
	}

	/**
	 * An address's path below the site's home, decoded, without slashes at
	 * either end, so addresses compare the same however they were written
	 * and wherever WordPress is installed.
	 *
	 * @param string $path URL path.
	 */
	public static function relative_path( string $path ): string {
		$path = trim( $path, '/' );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

		if ( '' !== $home ) {
			if ( $path === $home ) {
				return '';
			}

			if ( str_starts_with( $path, $home . '/' ) ) {
				$path = substr( $path, strlen( $home ) + 1 );
			}
		}

		return rawurldecode( $path );
	}

	/**
	 * A connection's published mirrored posts, keyed by post id.
	 *
	 * @param string $id Connection id.
	 * @return array<int,WP_Post>
	 */
	public static function published( string $id ): array {
		$out = array();

		foreach ( self::posts( $id ) as $post ) {
			if ( 'publish' === $post->post_status ) {
				$out[ $post->ID ] = $post;
			}
		}

		return $out;
	}

	/**
	 * Each published mirrored post's address below its root, by post id: the
	 * slugs the feed asked for, joined with slashes, '' for the root. WordPress
	 * may have changed a post's own slug (it reserves "feed", for one); the
	 * address keeps the feed's.
	 *
	 * @param string $id Connection id.
	 * @return array<int,string>
	 */
	public static function addresses( string $id ): array {
		$posts = self::published( $id );
		$root  = self::find( $id, Tree::ROOT );
		$out   = array();

		if ( null === $root || ! isset( $posts[ $root->ID ] ) ) {
			return array();
		}

		$out[ $root->ID ] = '';

		// Parents are written before children, so each pass settles a level.
		for ( $level = 0, $left = $posts; $left && $level < 64; $level++ ) {
			foreach ( $left as $post_id => $post ) {
				if ( isset( $out[ $post_id ] ) ) {
					unset( $left[ $post_id ] );
				} elseif ( isset( $out[ (int) $post->post_parent ] ) ) {
					$parent          = $out[ (int) $post->post_parent ];
					$slug            = rawurldecode( self::wanted_slug( $post ) );
					$out[ $post_id ] = '' === $parent ? $slug : $parent . '/' . $slug;
					unset( $left[ $post_id ] );
				}
			}
		}

		return $out;
	}

	/**
	 * The published mirrored post that shows a page, or 0.
	 *
	 * @param string $id      Connection id.
	 * @param string $page_id Page id.
	 */
	public static function target( string $id, string $page_id ): int {
		return self::targets( $id )[ $page_id ] ?? 0;
	}

	/**
	 * Whether the feed asks search engines to leave a mirrored post out.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function noindexed( WP_Post $post ): bool {
		return self::TYPE === $post->post_type && '1' === get_post_meta( $post->ID, self::META_NOINDEX, true );
	}

	/**
	 * Mirrored posts the feed marks noindex, by id.
	 *
	 * @return list<int>
	 */
	public static function noindexed_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => self::TYPE,
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => self::META_NOINDEX, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			)
		);
	}

	/**
	 * The connection a mirrored post belongs to, or ''.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function connection_of( WP_Post $post ): string {
		return self::TYPE === $post->post_type ? (string) get_post_meta( $post->ID, self::META_CONN, true ) : '';
	}

	/**
	 * A connection's mirrored posts, keyed by node key.
	 *
	 * @param string $id Connection id.
	 * @return array<string,WP_Post>
	 */
	private static function posts( string $id ): array {
		$posts = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'meta_key'       => self::META_CONN, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		$out = array();

		foreach ( $posts as $post ) {
			$node = (string) get_post_meta( $post->ID, self::META_NODE, true );
			$key  = substr( $node, strlen( $id ) + 1 );

			if ( isset( $out[ $key ] ) ) {
				wp_delete_post( $post->ID, true ); // A duplicate from an interrupted run.
				continue;
			}

			$out[ $key ] = $post;
		}

		return $out;
	}

	/**
	 * The mirrored post for a node.
	 *
	 * @param string $id  Connection id.
	 * @param string $key Node key or page id.
	 */
	public static function find( string $id, string $key ): ?WP_Post {
		$posts = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				'meta_key'       => self::META_NODE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $id . '|' . $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return $posts ? $posts[0] : null;
	}

	/**
	 * The root post's address, for the settings screen.
	 *
	 * @param string $id Connection id.
	 */
	public static function root_url( string $id ): string {
		$post = self::find( $id, Tree::ROOT );

		return null !== $post && 'publish' === $post->post_status ? (string) get_permalink( $post ) : '';
	}

	/**
	 * Delete a connection's mirrored posts.
	 *
	 * @param string $id Connection id.
	 */
	public static function remove( string $id ): void {
		$posts = self::posts( $id );

		if ( $posts ) {
			Cache::purge_posts( array_map( static fn ( WP_Post $post ): int => $post->ID, array_values( $posts ) ) );

			foreach ( $posts as $post ) {
				wp_delete_post( $post->ID, true );
			}
		}

		self::$targets = array();

		// Without mirrored pages, there is no site mode or menu to keep.
		Site::rebuild( $id );
		Navigation::sync( $id );
	}
}
