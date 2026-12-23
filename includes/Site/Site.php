<?php
/**
 * Site mode: one mirrored connection served at the root of the site.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Site;

use Bristlecone\Zfolio\Cache;
use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use WP;
use WP_Post;
use WP_Query;

/**
 * Site mode keeps the mirror's hierarchical post type and its own addresses,
 * and adds no rewrite rules. After WordPress has matched a request, the path
 * is looked up in an index of the mirrored pages' root addresses (one array
 * read), and on a hit the query is replaced by that page. A miss leaves
 * WordPress alone, so previews, feeds, query strings, and everything else
 * keep working, and a zFolio page wins a clash with a WordPress address.
 *
 * For visitors, the WordPress blog (posts, their archives and feeds,
 * attachment pages) steps aside, and search finds zFolio pages only. People
 * who can edit posts still see all of WordPress.
 */
final class Site {

	/**
	 * Option: which connection the index is for, whether site mode is on, and
	 * each mirrored post's root address. Kept after site mode is turned off,
	 * so the root addresses forward to the mirror's.
	 */
	public const OPTION = 'bristlecone_zfolio_site';

	/**
	 * First address segments site mode never takes, so WordPress itself
	 * stays reachable. (Files such as wp-login.php, robots.txt, or
	 * wp-sitemap.xml can't clash: feed slugs never hold a dot.)
	 */
	public const RESERVED = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json' );

	/**
	 * The post this request was routed to, or 0.
	 *
	 * @var int
	 */
	private static int $routed = 0;

	/**
	 * Root addresses by post id, this request.
	 *
	 * @var array<int,string>|null
	 */
	private static ?array $paths = null;

	/**
	 * Hook up.
	 */
	public static function register(): void {
		// After rest_api_loaded (10), which ends REST requests.
		add_action( 'parse_request', array( self::class, 'route' ), 20 );
		add_filter( 'post_type_link', array( self::class, 'link' ), 10, 2 );
		add_filter( 'redirect_canonical', array( self::class, 'canonical' ) );
		add_action( 'template_redirect', array( self::class, 'to_root' ), 5 );
		add_action( 'template_redirect', array( self::class, 'step_aside' ), 6 );
		add_action( 'pre_get_posts', array( self::class, 'search' ) );
		add_filter( 'wp_sitemaps_add_provider', array( self::class, 'sitemap_provider' ), 10, 2 );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'sitemap_types' ) );
		add_filter( 'document_title_parts', array( self::class, 'title' ) );
		add_action( 'update_option_permalink_structure', array( self::class, 'permalinks_changed' ) );
		add_action( 'bristlecone_zfolio_mirror_structure_changed', array( self::class, 'structure_changed' ) );
	}

	/**
	 * A mirrored connection's pages changed shape, so every list and menu of
	 * them is out of date: every page of the site in site mode, otherwise
	 * every mirrored page of the connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function structure_changed( $id ): void {
		$id = (string) $id;

		if ( self::id() === $id ) {
			Cache::purge_site();
			return;
		}

		Cache::purge_posts( array_keys( Mirror::published( $id ) ) );
	}

	/**
	 * The connection in site mode, or ''. Site mode needs pretty permalinks.
	 */
	public static function id(): string {
		if ( ! self::pretty_permalinks() ) {
			return '';
		}

		foreach ( Connections::all() as $id => $connection ) {
			if ( ! empty( $connection['site'] ) && ! empty( $connection['mirror'] ) ) {
				return (string) $id;
			}
		}

		return '';
	}

	/**
	 * Whether the site uses pretty permalinks.
	 */
	public static function pretty_permalinks(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * Whether this request was routed to a zFolio page by site mode.
	 */
	public static function routed(): int {
		return self::$routed;
	}

	/**
	 * The stored index.
	 *
	 * @return array{connection:string,active:bool,paths:array<string,int>}
	 */
	private static function stored(): array {
		$value = get_option( self::OPTION, array() );
		$value = is_array( $value ) ? $value : array();

		return array(
			'connection' => (string) ( $value['connection'] ?? '' ),
			'active'     => ! empty( $value['active'] ),
			'paths'      => is_array( $value['paths'] ?? null ) ? $value['paths'] : array(),
		);
	}

	/**
	 * Root addresses by post id while site mode is on, else nothing.
	 *
	 * @return array<int,string>
	 */
	public static function paths(): array {
		if ( null !== self::$paths ) {
			return self::$paths;
		}

		$stored = self::stored();
		$id     = self::id();

		self::$paths = array();

		if ( '' !== $id && $stored['active'] && $stored['connection'] === $id ) {
			foreach ( $stored['paths'] as $path => $post_id ) {
				self::$paths[ (int) $post_id ] = (string) $path;
			}
		}

		return self::$paths;
	}

	/**
	 * Bring the index in line with a connection's published mirrored posts:
	 * filled while it is in site mode, kept but marked off otherwise, and
	 * deleted with its connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function rebuild( string $id ): void {
		$stored = self::stored();

		self::$paths = null;

		if ( null === Connections::get( $id ) ) {
			if ( $stored['connection'] === $id ) {
				delete_option( self::OPTION );
			}
			return;
		}

		if ( self::id() !== $id ) {
			if ( $stored['connection'] === $id && $stored['active'] ) {
				// Off: the root addresses now forward to the mirror's. Read
				// only on a 404, so not loaded on every request.
				update_option( self::OPTION, array( 'active' => false ) + $stored, false );
			}
			return;
		}

		$paths = array();

		foreach ( Mirror::addresses( $id ) as $post_id => $path ) {
			$first = strtok( $path, '/' );

			if ( false !== $first && in_array( $first, self::reserved(), true ) ) {
				continue; // Renamed on the next reconcile.
			}

			$paths[ $path ] = (int) $post_id;
		}

		$value = array(
			'connection' => $id,
			'active'     => true,
			'paths'      => $paths,
		);

		if ( $value !== $stored ) {
			// Read on every front-end request while site mode is on.
			delete_option( self::OPTION );
			add_option( self::OPTION, $value, '', true );
		}
	}

	/**
	 * Reserved first segments, with this site's REST prefix.
	 *
	 * @return list<string>
	 */
	public static function reserved(): array {
		return array_values( array_unique( array_merge( self::RESERVED, array( rest_get_url_prefix() ) ) ) );
	}

	/**
	 * The post that had a root address before site mode was turned off, or 0.
	 *
	 * @param string $path Decoded path below the site's home.
	 */
	public static function former( string $path ): int {
		$stored = self::stored();

		if ( $stored['active'] && self::id() === $stored['connection'] ) {
			return 0; // Still in site mode: those addresses are live.
		}

		return (int) ( $stored['paths'][ $path ] ?? 0 );
	}

	/**
	 * Route a request to a zFolio page.
	 *
	 * @param WP $wp The request.
	 */
	public static function route( WP $wp ): void {
		self::$routed = 0;

		$paths = self::paths();

		if ( ! $paths || isset( $wp->query_vars['rest_route'] ) ) {
			return;
		}

		// A query string WordPress reads (a search, a post id, a preview)
		// asks for something else; tracking parameters don't count.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only the names are read.
		foreach ( array_keys( $_GET ) as $name ) {
			if ( in_array( (string) $name, $wp->public_query_vars, true ) ) {
				return;
			}
		}

		$path  = rawurldecode( trim( (string) $wp->request, '/' ) );
		$first = strtok( $path, '/' );

		if ( false !== $first && in_array( $first, self::reserved(), true ) ) {
			return;
		}

		$post_id = (int) ( array_flip( $paths )[ $path ] ?? 0 );

		if ( 0 === $post_id ) {
			return;
		}

		self::$routed      = $post_id;
		$wp->query_vars    = array(
			'post_type' => Mirror::TYPE,
			'p'         => $post_id,
		);
		$wp->matched_rule  = '';
		$wp->matched_query = 'post_type=' . Mirror::TYPE . '&p=' . $post_id;
	}

	/**
	 * Mirrored posts of the site-mode connection have root addresses.
	 *
	 * @param string  $url  Address so far.
	 * @param WP_Post $post Post.
	 */
	public static function link( $url, $post ) {
		if ( ! $post instanceof WP_Post || Mirror::TYPE !== $post->post_type ) {
			return $url;
		}

		$path = self::paths()[ $post->ID ] ?? null;

		if ( null === $path ) {
			return $url;
		}

		if ( '' === $path ) {
			return home_url( '/' );
		}

		return home_url( user_trailingslashit( implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) ) );
	}

	/**
	 * WordPress doesn't send a routed request somewhere else.
	 *
	 * @param string|false $redirect Address WordPress would redirect to.
	 * @return string|false
	 */
	public static function canonical( $redirect ) {
		return self::$routed > 0 ? false : $redirect;
	}

	/**
	 * A site-mode page reached at its mirror address moves to its root one.
	 */
	public static function to_root(): void {
		if ( self::$routed > 0 || ! is_singular( Mirror::TYPE ) ) {
			return;
		}

		$post = get_queried_object();

		if ( ! $post instanceof WP_Post || ! isset( self::paths()[ $post->ID ] ) ) {
			return;
		}

		wp_safe_redirect( (string) get_permalink( $post ), 301 );
		exit;
	}

	/**
	 * Whether WordPress's own blog steps aside for this visitor.
	 */
	private static function hides_blog(): bool {
		return ! current_user_can( 'edit_posts' ) && self::shows_only_zfolio();
	}

	/**
	 * Whether site mode is serving pages with Show Only zFolio Pages on.
	 */
	private static function shows_only_zfolio(): bool {
		$id = self::id();

		if ( '' === $id || ! self::paths() ) {
			return false;
		}

		$connection = Connections::get( $id );

		/**
		 * Whether site mode hides WordPress's own blog from visitors: posts,
		 * their archives and feeds, attachment pages, and posts in search and
		 * the sitemap.
		 *
		 * @param bool   $hide Default: the connection's Show Only zFolio Pages setting.
		 * @param string $id   Connection id.
		 */
		return (bool) apply_filters( 'bristlecone_zfolio_site_hides_blog', ! empty( $connection['site_only'] ), $id );
	}

	/**
	 * In site mode, visitors get a 404 for the blog: the posts page, posts,
	 * attachment pages, category, tag, author, and date archives, and feeds.
	 * Pages and other plugins' content stay.
	 */
	public static function step_aside(): void {
		if ( self::$routed > 0 || ! self::hides_blog() ) {
			return;
		}

		$blog = is_home() || is_singular( 'post' ) || is_attachment() || is_category() || is_tag() || is_tax( 'post_format' ) || is_author() || is_date() || is_feed();

		if ( ! $blog ) {
			return;
		}

		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * In site mode, search finds zFolio pages only.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function search( $query ): void {
		if ( ! $query instanceof WP_Query || is_admin() || ! $query->is_main_query() || ! $query->is_search() || ! self::hides_blog() ) {
			return;
		}

		$query->set( 'post_type', Mirror::TYPE );
	}

	/**
	 * In site mode, the sitemap leaves out users and categories and tags.
	 *
	 * @param mixed  $provider Provider.
	 * @param string $name     Provider name.
	 * @return mixed
	 */
	public static function sitemap_provider( $provider, $name ) {
		if ( in_array( $name, array( 'users', 'taxonomies' ), true ) && self::shows_only_zfolio() ) {
			return false;
		}

		return $provider;
	}

	/**
	 * In site mode, the sitemap leaves out posts.
	 *
	 * @param array<string,mixed> $types Post types.
	 * @return array<string,mixed>
	 */
	public static function sitemap_types( $types ) {
		if ( is_array( $types ) && self::shows_only_zfolio() ) {
			unset( $types['post'] );
		}

		return $types;
	}

	/**
	 * The site's front page is titled like one: the site's name and tagline.
	 * Search engine plugins set their own titles.
	 *
	 * @param array<string,string> $parts Title parts.
	 * @return array<string,string>
	 */
	public static function title( $parts ) {
		if ( ! is_array( $parts ) || self::$routed <= 0 || '' !== ( self::paths()[ self::$routed ] ?? null ) || Seo::plugin_active() ) {
			return $parts;
		}

		unset( $parts['title'], $parts['page'], $parts['site'] );

		$parts['title'] = get_bloginfo( 'name', 'display' );
		$tagline        = get_bloginfo( 'description', 'display' );

		if ( '' !== $tagline ) {
			$parts['tagline'] = $tagline;
		}

		return $parts;
	}

	/**
	 * Plain permalinks turn site mode off and pretty ones back on, so the
	 * index follows.
	 */
	public static function permalinks_changed(): void {
		self::$paths = null;

		foreach ( Connections::all() as $id => $connection ) {
			if ( ! empty( $connection['site'] ) ) {
				self::rebuild( (string) $id );
			}
		}
	}

	/**
	 * Which top-level addresses of a site-mode connection WordPress or
	 * another part of the site also uses. The zFolio page wins each.
	 *
	 * @param string $id Connection id.
	 * @return array<string,string> What uses it, by address such as "feed".
	 */
	public static function clashes( string $id ): array {
		$out = array();

		foreach ( Mirror::addresses( $id ) as $path ) {
			if ( '' === $path || str_contains( $path, '/' ) || in_array( $path, self::reserved(), true ) ) {
				continue; // Not at the top level, or renamed in site mode.
			}

			$what = Mirror::conflict( $path );

			if ( '' !== $what ) {
				$out[ $path ] = $what;
			}
		}

		return $out;
	}
}
