<?php
/**
 * The page tree a mirrored connection should have.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Mirror;

use Bristlecone\Zfolio\Feed;

/**
 * Turns a feed's folders and pages into an ordered list of nodes, parents
 * before children, with a slug unique among its siblings.
 *
 * A folder feed becomes a root page (the feed), its folders below it, and
 * each page under its innermost folder. A one-page document feed becomes a
 * single root page that shows the document.
 *
 * The feed's front page (homePageId) is shown by the root, and a folder's
 * landing page (indexPageId) by the folder, in place of the list of its
 * pages; such a page has no node of its own, so it has one address.
 */
final class Tree {

	public const ROOT = 'root';

	/**
	 * Build the nodes.
	 *
	 * @param string                            $kind      'folder' or 'document'.
	 * @param string                            $root_slug Slug of the root page; '' for one from the feed title.
	 * @param string                            $title     Feed title.
	 * @param array<string,array<string,mixed>> $folders   Folders by id: title, parents, order, and index (landing page id, or '').
	 * @param array<int,array<string,mixed>>    $pages     Pages: page_id, slug, title, description, parents, sort_order, noindex.
	 * @param string                            $home      The front page's id, or ''.
	 * @param list<string>                      $reserved  Slugs the root's own pages and folders must not take.
	 * @return array<string,array{key:string,parent:string,slug:string,title:string,order:int,page:string,excerpt:string,noindex:bool}>
	 */
	public static function build( string $kind, string $root_slug, string $title, array $folders, array $pages, string $home = '', array $reserved = array() ): array {
		$root_slug = self::root_slug( $root_slug, $title );

		if ( 'document' === $kind && 1 === count( $pages ) ) {
			$page = reset( $pages );

			return array(
				self::ROOT => self::node( self::ROOT, '', $root_slug, (string) $page['title'], 0, (string) $page['page_id'], (string) $page['description'], ! empty( $page['noindex'] ) ),
			);
		}

		$by_id = array();

		foreach ( $pages as $page ) {
			$by_id[ (string) $page['page_id'] ] = $page;
		}

		// Which node shows each landing page. The root claims its page first;
		// a page claimed twice stays with the first.
		$landing = array();

		if ( '' !== $home && isset( $by_id[ $home ] ) ) {
			$landing[ $home ] = self::ROOT;
		}

		foreach ( $folders as $id => $folder ) {
			$index = (string) ( $folder['index'] ?? '' );

			if ( '' !== $index && isset( $by_id[ $index ] ) && ! isset( $landing[ $index ] ) ) {
				$landing[ $index ] = (string) $id;
			}
		}

		$shows = array_flip( $landing );
		$front = $shows[ self::ROOT ] ?? '';

		$nodes = array(
			self::ROOT => '' !== $front
				? self::node( self::ROOT, '', $root_slug, '' !== $title ? $title : $root_slug, 0, $front, (string) $by_id[ $front ]['description'], ! empty( $by_id[ $front ]['noindex'] ) )
				: self::node( self::ROOT, '', $root_slug, '' !== $title ? $title : $root_slug, 0, '', '' ),
		);

		// A folder sits where its first page does in the feed's order, so
		// folders and pages sort together the way the feed reads.
		$first = array();

		foreach ( $pages as $page ) {
			foreach ( (array) $page['parents'] as $folder_id ) {
				$first[ (string) $folder_id ] = min( $first[ (string) $folder_id ] ?? PHP_INT_MAX, (int) $page['sort_order'] );
			}
		}

		foreach ( $folders as $folder_id => &$each ) {
			$each['order'] = $first[ (string) $folder_id ] ?? ( Feed\Validator::MAX_PAGES + (int) $each['order'] );
		}
		unset( $each );

		// Outermost folders first, so a parent always precedes its children.
		uasort(
			$folders,
			static fn ( array $a, array $b ): int => array( count( $a['parents'] ), $a['order'] ) <=> array( count( $b['parents'] ), $b['order'] )
		);

		$taken = array();

		foreach ( $reserved as $slug ) {
			$taken[ self::ROOT . '|' . $slug ] = true;
		}

		foreach ( $folders as $id => $folder ) {
			$parents = (array) $folder['parents'];
			$parent  = $parents ? (string) end( $parents ) : self::ROOT;

			if ( ! isset( $nodes[ $parent ] ) ) {
				continue; // A folder whose parent is unknown is skipped, with its pages.
			}

			$name         = (string) $folder['title'];
			$index        = $shows[ (string) $id ] ?? '';
			$nodes[ $id ] = '' !== $index
				? self::node( (string) $id, $parent, self::unique( $taken, $parent, sanitize_title( $name ), 'folder' ), $name, (int) $folder['order'], $index, (string) $by_id[ $index ]['description'], ! empty( $by_id[ $index ]['noindex'] ) )
				: self::node( (string) $id, $parent, self::unique( $taken, $parent, sanitize_title( $name ), 'folder' ), $name, (int) $folder['order'], '', '' );
		}

		foreach ( $pages as $page ) {
			$parents = (array) $page['parents'];
			$parent  = $parents ? (string) end( $parents ) : self::ROOT;

			if ( ! isset( $nodes[ $parent ] ) || isset( $landing[ (string) $page['page_id'] ] ) ) {
				continue;
			}

			$id           = (string) $page['page_id'];
			$nodes[ $id ] = self::node( $id, $parent, self::unique( $taken, $parent, (string) $page['slug'], 'page' ), (string) $page['title'], (int) $page['sort_order'], $id, (string) $page['description'], ! empty( $page['noindex'] ) );
		}

		return $nodes;
	}

	/**
	 * The root page's slug: the one set on the connection, or else one made
	 * from the feed title, or else "zfolio".
	 *
	 * @param string $root_slug Slug set on the connection, or ''.
	 * @param string $title     Feed title.
	 */
	public static function root_slug( string $root_slug, string $title ): string {
		foreach ( array( $root_slug, $title ) as $candidate ) {
			$slug = sanitize_title( $candidate );

			if ( '' !== $slug ) {
				return $slug;
			}
		}

		return 'zfolio';
	}

	/**
	 * A slug not yet used under a parent.
	 *
	 * @param array<string,true> $taken  Used "parent|slug" pairs.
	 * @param string             $parent Parent key.
	 * @param string             $slug   Wanted slug.
	 * @param string             $empty  Fallback for an empty slug.
	 */
	private static function unique( array &$taken, string $parent, string $slug, string $empty ): string {
		$slug = '' !== $slug ? $slug : $empty;
		$try  = $slug;

		for ( $n = 2; isset( $taken[ $parent . '|' . $try ] ); $n++ ) {
			$try = $slug . '-' . $n;
		}

		$taken[ $parent . '|' . $try ] = true;

		return $try;
	}

	/**
	 * One node.
	 *
	 * @param string $key     Node key.
	 * @param string $parent  Parent key.
	 * @param string $slug    Slug.
	 * @param string $title   Title.
	 * @param int    $order   Sort order.
	 * @param string $page    Page id shown, or ''.
	 * @param string $excerpt Excerpt.
	 * @param bool   $noindex Whether search engines should leave it out.
	 * @return array{key:string,parent:string,slug:string,title:string,order:int,page:string,excerpt:string,noindex:bool}
	 */
	private static function node( string $key, string $parent, string $slug, string $title, int $order, string $page, string $excerpt, bool $noindex = false ): array {
		return array(
			'key'     => $key,
			'parent'  => $parent,
			'slug'    => $slug,
			'title'   => $title,
			'order'   => $order,
			'page'    => $page,
			'excerpt' => $excerpt,
			'noindex' => $noindex,
		);
	}
}
