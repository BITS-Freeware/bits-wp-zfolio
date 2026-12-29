<?php
/**
 * Shape checks for manifest and page JSON.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Feed;

/**
 * Checks only what the plugin relies on, and ignores unknown fields, as the
 * contract asks. Returns a normalized copy, or null when the data is unusable.
 */
final class Validator {

	public const PAGE_ID   = '/^pg_[a-z2-7]{26}$/D';
	public const FOLDER_ID = '/^fl_[a-z2-7]{26}$/D';
	public const FEED_ID   = '/^zfd_[A-Za-z0-9_-]{22}$/D';
	public const SLUG      = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
	public const HASH      = '/^[0-9a-f]{64}$/D';

	/**
	 * Contract caps.
	 */
	public const MAX_PAGES = 2000;
	public const MAX_TITLE = 1000;

	/**
	 * Longest description kept, in characters. The contract cuts descriptions
	 * near 200 characters; a longer one is shortened, not refused.
	 */
	public const MAX_DESCRIPTION = 1000;

	/**
	 * Longest time stamp kept, in bytes (the column holds 32).
	 */
	public const MAX_TIME = 32;

	/**
	 * Longest language tag kept, in bytes (the column holds 35).
	 */
	public const MAX_LANG = 35;

	/**
	 * Validate a manifest.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return array<string,mixed>|null
	 */
	public static function manifest( array $data ): ?array {
		if ( 1 !== ( $data['apiVersion'] ?? null ) ) {
			return null;
		}

		$feed_id  = self::str( $data['feedId'] ?? null );
		$revision = $data['revision'] ?? null;

		if ( ! preg_match( self::FEED_ID, $feed_id ) || ! is_int( $revision ) || $revision < 1 ) {
			return null;
		}

		$allowlist = $data['allowlistVersion'] ?? null;

		if ( ! is_int( $allowlist ) || $allowlist < 1 || mb_strlen( self::str( $data['title'] ?? null ) ) > self::MAX_TITLE ) {
			return null;
		}

		if ( ! is_array( $data['pages'] ?? null ) || array_values( $data['pages'] ) !== $data['pages'] || count( $data['pages'] ) > self::MAX_PAGES ) {
			return null;
		}

		$pages = array();
		$slugs = array();

		foreach ( $data['pages'] as $index => $page ) {
			if ( ! is_array( $page ) ) {
				return null;
			}

			$id   = self::str( $page['id'] ?? null );
			$slug = self::str( $page['slug'] ?? null );
			$hash = self::str( $page['hash'] ?? null );

			if ( ! preg_match( self::PAGE_ID, $id ) || ! self::valid_slug( $slug ) || ! preg_match( self::HASH, $hash ) ) {
				return null;
			}

			if ( mb_strlen( self::str( $page['title'] ?? null ) ) > self::MAX_TITLE || ( isset( $page['order'] ) && ( ! is_int( $page['order'] ) || $page['order'] < 0 ) ) ) {
				return null;
			}

			if ( isset( $pages[ $id ] ) || isset( $slugs[ $slug ] ) ) {
				return null;
			}

			$slugs[ $slug ] = true;
			$pages[ $id ]   = array(
				'id'          => $id,
				'slug'        => $slug,
				'title'       => self::str( $page['title'] ?? null ),
				'description' => mb_substr( self::str( $page['description'] ?? null ), 0, self::MAX_DESCRIPTION ),
				'parents'     => self::ids( $page['parents'] ?? array(), self::FOLDER_ID ),
				'order'       => is_int( $page['order'] ?? null ) ? $page['order'] : (int) $index,
				'updatedAt'   => self::time( $page['updatedAt'] ?? null ),
				'hash'        => $hash,
				'noindex'     => true === ( $page['noindex'] ?? false ),
			);
		}

		$folders = array();

		foreach ( is_array( $data['folders'] ?? null ) ? $data['folders'] : array() as $folder ) {
			$id = is_array( $folder ) ? self::str( $folder['id'] ?? null ) : '';

			if ( preg_match( self::FOLDER_ID, $id ) ) {
				$index          = self::str( $folder['indexPageId'] ?? null );
				$folders[ $id ] = array(
					'id'      => $id,
					'title'   => self::str( $folder['title'] ?? null ),
					'parents' => self::ids( $folder['parents'] ?? array(), self::FOLDER_ID ),
					'order'   => is_int( $folder['order'] ?? null ) ? max( 0, $folder['order'] ) : 0,
					// A landing page the feed doesn't serve is no landing page.
					'index'   => isset( $pages[ $index ] ) ? $index : '',
				);
			}
		}

		$home = self::str( $data['homePageId'] ?? null );

		return array(
			'feedId'           => $feed_id,
			'kind'             => 'document' === ( $data['kind'] ?? '' ) ? 'document' : 'folder',
			'title'            => self::str( $data['title'] ?? null ),
			'revision'         => $revision,
			'allowlistVersion' => $allowlist,
			'home'             => isset( $pages[ $home ] ) ? $home : '',
			'folders'          => $folders,
			'pages'            => $pages,
			'nav'              => self::nav( $data['nav'] ?? array(), $pages, true ),
		);
	}

	/**
	 * Most links in the feed's bar, and in each link's children.
	 */
	public const MAX_NAV = 12;

	/**
	 * Longest link title kept, in characters.
	 */
	public const MAX_NAV_TITLE = 100;

	/**
	 * The feed's bar of links: each a title with a page id or an https
	 * address, and, one level down only, children of the same shape. A link
	 * that is neither, or names a page the feed doesn't serve, is left out
	 * with its children, as zFolio itself does.
	 *
	 * @param mixed                             $value  The manifest's nav.
	 * @param array<string,array<string,mixed>> $pages  Validated pages by id.
	 * @param bool                              $nested Whether children are read.
	 * @return list<array{title:string,page:string,url:string,children:list<array{title:string,page:string,url:string,children:array{}}>}>
	 */
	private static function nav( mixed $value, array $pages, bool $nested ): array {
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return array();
		}

		$out = array();

		foreach ( $value as $link ) {
			if ( count( $out ) >= self::MAX_NAV ) {
				break;
			}

			if ( ! is_array( $link ) ) {
				continue;
			}

			$title = trim( mb_substr( self::str( $link['title'] ?? null ), 0, self::MAX_NAV_TITLE ) );
			$page  = self::str( $link['pageId'] ?? null );
			$url   = self::str( $link['url'] ?? null );

			if ( '' !== $page ) {
				if ( ! isset( $pages[ $page ] ) ) {
					continue;
				}

				$url = '';
			} elseif ( ! self::https_url( $url ) ) {
				continue;
			}

			if ( '' === $title ) {
				$title = '' !== $page ? (string) $pages[ $page ]['title'] : $url;
			}

			$out[] = array(
				'title'    => $title,
				'page'     => $page,
				'url'      => $url,
				'children' => $nested ? self::nav( $link['children'] ?? array(), $pages, false ) : array(),
			);
		}

		return $out;
	}

	/**
	 * Whether a link address is an absolute https URL with a host.
	 *
	 * @param string $url Address.
	 */
	private static function https_url( string $url ): bool {
		if ( strlen( $url ) > 2048 || 1 === preg_match( '/[\s<>"]/', $url ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );

		return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && '' !== (string) ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
	}

	/**
	 * Validate a page.
	 *
	 * @param array<mixed> $data    Decoded JSON.
	 * @param string       $feed_id Feed id the page must belong to.
	 * @return array<string,mixed>|null
	 */
	public static function page( array $data, string $feed_id ): ?array {
		if ( 1 !== ( $data['apiVersion'] ?? null ) || ( $data['feedId'] ?? null ) !== $feed_id ) {
			return null;
		}

		$id   = self::str( $data['id'] ?? null );
		$hash = self::str( $data['hash'] ?? null );

		if ( ! preg_match( self::PAGE_ID, $id ) || ! preg_match( self::HASH, $hash ) || ! is_string( $data['html'] ?? null ) ) {
			return null;
		}

		$headings = array();

		foreach ( is_array( $data['headings'] ?? null ) ? array_slice( $data['headings'], 0, 1000 ) : array() as $heading ) {
			if ( is_array( $heading ) && is_int( $heading['level'] ?? null ) && is_string( $heading['id'] ?? null ) && 1 === preg_match( '/^user-content-[A-Za-z0-9_-]{1,200}$/D', $heading['id'] ) ) {
				$headings[] = array(
					'level' => max( 1, min( 6, $heading['level'] ) ),
					'text'  => mb_substr( self::str( $heading['text'] ?? null ), 0, 300 ),
					'id'    => $heading['id'],
				);
			}
		}

		$lang = self::str( $data['lang'] ?? null );

		return array(
			'id'          => $id,
			'html'        => $data['html'],
			'headings'    => $headings,
			'hash'        => $hash,
			'lang'        => strlen( $lang ) <= self::MAX_LANG && preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D', $lang ) ? $lang : '',
			'publishedAt' => self::time( $data['publishedAt'] ?? null ),
			'updatedAt'   => self::time( $data['updatedAt'] ?? null ),
		);
	}

	/**
	 * Whether a slug keeps to the contract.
	 *
	 * @param string $slug Slug.
	 */
	public static function valid_slug( string $slug ): bool {
		return strlen( $slug ) <= 200 && 1 === preg_match( self::SLUG, $slug );
	}

	/**
	 * A string field, or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function str( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * A time stamp that fits its column, or ''. Times are informational, so
	 * one that doesn't fit is dropped rather than failing the page.
	 *
	 * @param mixed $value Value.
	 */
	private static function time( mixed $value ): string {
		$value = self::str( $value );

		return strlen( $value ) <= self::MAX_TIME ? $value : '';
	}

	/**
	 * A list of ids matching a pattern; others dropped.
	 *
	 * @param mixed  $value   Value.
	 * @param string $pattern Regex.
	 * @return list<string>
	 */
	private static function ids( mixed $value, string $pattern ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_filter( $value, static fn ( $id ) => is_string( $id ) && preg_match( $pattern, $id ) ) );
	}
}
