<?php
/**
 * Search engine details for mirrored pages.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Site;

use Bristlecone\Zfolio\Mirror\Mirror;
use WP_Post;

/**
 * Core already prints the robots tag (Mirror::robots) and the canonical
 * link, which follows the page's permalink. This adds a description from the
 * feed, keeps noindex pages out of sitemaps, and, when Yoast SEO, Rank Math,
 * or All in One SEO is active, hands them the same facts through their own
 * filters instead of printing a second set of tags.
 */
final class Seo {

	/**
	 * Hook up.
	 */
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'description' ), 1 );

		// Yoast SEO.
		add_filter( 'wpseo_metadesc', array( self::class, 'plugin_description' ) );
		add_filter( 'wpseo_robots', array( self::class, 'yoast_robots' ) );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( self::class, 'exclude_ids' ) );

		// Rank Math.
		add_filter( 'rank_math/frontend/description', array( self::class, 'plugin_description' ) );
		add_filter( 'rank_math/frontend/robots', array( self::class, 'robots_array' ) );
		add_filter( 'rank_math/sitemap/entry', array( self::class, 'rank_math_entry' ), 10, 3 );

		// All in One SEO.
		add_filter( 'aioseo_description', array( self::class, 'plugin_description' ) );
		add_filter( 'aioseo_robots_meta', array( self::class, 'robots_array' ) );
		add_filter( 'aioseo_sitemap_exclude_posts', array( self::class, 'exclude_ids' ) );
	}

	/**
	 * Whether a search engine plugin prints the title, description, and
	 * canonical tags.
	 */
	public static function plugin_active(): bool {
		$active = defined( 'WPSEO_VERSION' ) || class_exists( 'RankMath' ) || defined( 'AIOSEO_VERSION' );

		/**
		 * Whether a search engine plugin prints the page's description and
		 * title, so zFolio Connector doesn't.
		 *
		 * @param bool $active Whether Yoast SEO, Rank Math, or All in One SEO is active.
		 */
		return (bool) apply_filters( 'bristlecone_zfolio_seo_plugin_active', $active );
	}

	/**
	 * The mirrored post being viewed, or null.
	 */
	private static function current(): ?WP_Post {
		if ( ! is_singular( Mirror::TYPE ) ) {
			return null;
		}

		$post = get_queried_object();

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * The description of the mirrored post being viewed: the page's, from
	 * the feed.
	 */
	private static function text(): string {
		$post = self::current();

		return null !== $post ? trim( (string) $post->post_excerpt ) : '';
	}

	/**
	 * Print the description, unless a search engine plugin does.
	 */
	public static function description(): void {
		$text = self::text();

		if ( '' === $text || self::plugin_active() ) {
			return;
		}

		echo '<meta name="description" content="' . esc_attr( $text ) . '">' . "\n";
	}

	/**
	 * A search engine plugin's description: the feed's, when the plugin has
	 * none of its own for the page.
	 *
	 * @param mixed $description Description so far.
	 * @return mixed
	 */
	public static function plugin_description( $description ) {
		if ( is_string( $description ) && '' !== trim( $description ) ) {
			return $description;
		}

		$text = self::text();

		return '' !== $text ? $text : $description;
	}

	/**
	 * Yoast SEO's robots value for a noindex page.
	 *
	 * @param mixed $robots Robots value, such as "index, follow".
	 * @return mixed
	 */
	public static function yoast_robots( $robots ) {
		$post = self::current();

		if ( null === $post || ! Mirror::noindexed( $post ) || ! is_string( $robots ) ) {
			return $robots;
		}

		$parts = array_filter( array_map( 'trim', explode( ',', $robots ) ), static fn ( string $part ): bool => '' !== $part && ! in_array( $part, array( 'index', 'noindex' ), true ) );

		return implode( ', ', array_merge( array( 'noindex' ), $parts ) );
	}

	/**
	 * Rank Math's and All in One SEO's robots values for a noindex page.
	 *
	 * @param mixed $robots Robots directives by name.
	 * @return mixed
	 */
	public static function robots_array( $robots ) {
		$post = self::current();

		if ( null === $post || ! Mirror::noindexed( $post ) || ! is_array( $robots ) ) {
			return $robots;
		}

		unset( $robots['index'] );
		$robots['noindex'] = 'noindex';

		return $robots;
	}

	/**
	 * Noindex pages added to a search engine plugin's sitemap exclusions.
	 *
	 * @param mixed $ids Excluded post ids.
	 * @return mixed
	 */
	public static function exclude_ids( $ids ) {
		if ( ! is_array( $ids ) ) {
			return $ids;
		}

		return array_values( array_unique( array_merge( array_map( 'intval', $ids ), Mirror::noindexed_ids() ) ) );
	}

	/**
	 * Rank Math's sitemap leaves out noindex pages.
	 *
	 * @param mixed  $url    Entry.
	 * @param string $type   Entry type.
	 * @param mixed  $object The post or term.
	 * @return mixed
	 */
	public static function rank_math_entry( $url, $type, $object ) {
		return $object instanceof WP_Post && Mirror::noindexed( $object ) ? false : $url;
	}
}
