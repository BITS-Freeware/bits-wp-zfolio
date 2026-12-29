<?php
/**
 * A feed's navigation: its bar of links, its page tree, and the menus
 * site mode keeps for the theme.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Site;

use Bristlecone\Zfolio\Cache;
use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Mirror\Tree;
use Bristlecone\Zfolio\Render;
use Bristlecone\Zfolio\Store;
use WP_Post;

/**
 * The feed's bar of links comes from its `_nav` document; a feed without one
 * gets its top-level pages and folders instead, each folder with the pages
 * in it. For the site-mode connection, the plugin keeps one Navigation menu
 * (block themes) and one classic menu (other themes) in step with it. Both
 * are the plugin's: changes made to them in WordPress are replaced on the
 * next update. The classic menu is updated item by item, so its items and
 * the theme location it is assigned to stay.
 */
final class Navigation {

	/**
	 * Option: the menus kept for the site-mode connection, and what they last held.
	 */
	public const OPTION = 'bristlecone_zfolio_navigation';

	/**
	 * Post meta marking the plugin's Navigation menu, with its connection.
	 */
	public const META_OWNER = '_bristlecone_zfolio_navigation';

	/**
	 * Menu item meta: the item's place in the feed's links.
	 */
	public const META_KEY = '_bristlecone_zfolio_nav_key';

	/**
	 * Most links at each level, as the feed allows.
	 */
	private const MAX = 12;

	/**
	 * Hook up.
	 */
	public static function register(): void {
		add_action( 'after_switch_theme', array( self::class, 'switched_theme' ) );
	}

	/**
	 * Keep the menus of the site-mode connection, if any.
	 */
	public static function sync_site(): void {
		$id = Site::id();

		if ( '' !== $id ) {
			self::sync( $id );
		}
	}

	/**
	 * After a theme switch: keep the menu the new theme needs, and show the
	 * classic menu in the new theme's main location if that is empty.
	 */
	public static function switched_theme(): void {
		self::sync_site();

		if ( '' !== Site::id() && ! wp_is_block_theme() ) {
			self::fill_empty_location();
		}
	}

	/**
	 * A connection's links, with addresses on this site.
	 *
	 * @param string $id Connection id.
	 * @return list<array{title:string,url:string,post:int,children:list<array{title:string,url:string,post:int,children:array{}}>}>
	 */
	public static function items( string $id ): array {
		$state      = Connections::state( $id );
		$connection = Connections::get( $id );
		$slugs      = array();

		if ( null === $connection || 'draft' === Mirror::status( $connection, (string) $state['status'] ) ) {
			return array(); // Taken down.
		}

		foreach ( Store::index( $id ) as $row ) {
			$slugs[ (string) $row['page_id'] ] = (string) $row['slug'];
		}

		$out = array();

		foreach ( (array) $state['nav'] as $link ) {
			$item = self::item( $id, (array) $link, $slugs );

			if ( null === $item ) {
				continue;
			}

			foreach ( (array) ( $link['children'] ?? array() ) as $child ) {
				$child = self::item( $id, (array) $child, $slugs );

				if ( null !== $child && '' !== $child['url'] ) {
					$item['children'][] = $child;
				}
			}

			// A page that isn't on this site keeps its place only as a
			// heading for links that are.
			if ( '' !== $item['url'] || $item['children'] ) {
				$out[] = $item;
			}
		}

		return $out ? $out : self::fallback( $id );
	}

	/**
	 * One link with its address on this site, or null when it has none.
	 *
	 * @param string               $id    Connection id.
	 * @param array<string,mixed>  $link  Stored link.
	 * @param array<string,string> $slugs Slugs by page id.
	 * @return array{title:string,url:string,post:int,children:array{}}|null
	 */
	private static function item( string $id, array $link, array $slugs ): ?array {
		$page  = (string) ( $link['page'] ?? '' );
		$title = (string) ( $link['title'] ?? '' );

		if ( '' === $page ) {
			$url = (string) ( $link['url'] ?? '' );

			return '' !== $url ? array(
				'title'    => $title,
				'url'      => $url,
				'post'     => 0,
				'children' => array(),
			) : null;
		}

		$post_id = Mirror::target( $id, $page );
		$url     = $post_id > 0 ? (string) get_permalink( $post_id ) : (string) Render::url_for( $id, $slugs[ $page ] ?? '' );

		return array(
			'title'    => $title,
			'url'      => $url,
			'post'     => $post_id,
			'children' => array(),
		);
	}

	/**
	 * Links for a mirrored feed without a `_nav`: its top-level folders and
	 * pages, each folder with what is directly in it.
	 *
	 * @param string $id Connection id.
	 * @return list<array{title:string,url:string,post:int,children:list<array{title:string,url:string,post:int,children:array{}}>}>
	 */
	private static function fallback( string $id ): array {
		$root = Mirror::find( $id, Tree::ROOT );

		if ( null === $root || 'publish' !== $root->post_status ) {
			return array();
		}

		$children = self::children( $id );
		$out      = array();

		foreach ( array_slice( $children[ $root->ID ] ?? array(), 0, self::MAX ) as $post ) {
			$item = self::post_item( $post );

			foreach ( array_slice( $children[ $post->ID ] ?? array(), 0, self::MAX ) as $child ) {
				$item['children'][] = self::post_item( $child );
			}

			$out[] = $item;
		}

		return $out;
	}

	/**
	 * A link to a mirrored post.
	 *
	 * @param WP_Post $post Post.
	 * @return array{title:string,url:string,post:int,children:array}
	 */
	private static function post_item( WP_Post $post ): array {
		return array(
			'title'    => get_the_title( $post ),
			'url'      => (string) get_permalink( $post ),
			'post'     => $post->ID,
			'children' => array(),
		);
	}

	/**
	 * A connection's published mirrored posts by parent, in feed order.
	 *
	 * @param string $id Connection id.
	 * @return array<int,list<WP_Post>>
	 */
	public static function children( string $id ): array {
		$out = array();

		foreach ( Mirror::published( $id ) as $post ) {
			$out[ (int) $post->post_parent ][] = $post;
		}

		foreach ( $out as &$list ) {
			usort( $list, static fn ( WP_Post $a, WP_Post $b ): int => array( $a->menu_order, $a->post_title ) <=> array( $b->menu_order, $b->post_title ) );
		}

		return $out;
	}

	/**
	 * A connection's published mirrored posts in reading order: the root,
	 * then each folder followed by what is in it.
	 *
	 * @param string $id Connection id.
	 * @return list<WP_Post>
	 */
	public static function reading_order( string $id ): array {
		$root = Mirror::find( $id, Tree::ROOT );

		if ( null === $root || 'publish' !== $root->post_status ) {
			return array();
		}

		$children = self::children( $id );
		$out      = array();
		$stack    = array( $root );

		while ( $stack ) {
			$post  = array_shift( $stack );
			$out[] = $post;
			$stack = array_merge( $children[ $post->ID ] ?? array(), $stack );
		}

		return $out;
	}

	/**
	 * Keep the site-mode connection's menus in step with its links, and
	 * remove them once the connection leaves site mode.
	 *
	 * @param string $id Connection id.
	 */
	public static function sync( string $id ): void {
		$stored = self::stored();

		if ( Site::id() !== $id ) {
			if ( $stored['connection'] === $id ) {
				self::remove();
			}
			return;
		}

		$items = self::items( $id );
		$title = (string) Connections::state( $id )['title'];
		$title = '' !== $title ? $title : __( 'zFolio', 'bristlecone-zfolio' );
		$hash  = md5( (string) wp_json_encode( array( $title, $items ) ) );

		$navigation = self::sync_navigation( $id, $title, $items );
		$menu       = self::sync_menu( $id, $title, $items, $stored['connection'] === $id ? $stored['menu'] : 0 );

		update_option(
			self::OPTION,
			array(
				'connection' => $id,
				'navigation' => $navigation,
				'menu'       => $menu,
				'hash'       => $hash,
			),
			false
		);

		if ( $stored['hash'] !== $hash && '' !== $stored['hash'] ) {
			// Every page shows the menu.
			Cache::purge_site();
		}
	}

	/**
	 * What the plugin keeps.
	 *
	 * @return array{connection:string,navigation:int,menu:int,hash:string}
	 */
	private static function stored(): array {
		$value = get_option( self::OPTION, array() );
		$value = is_array( $value ) ? $value : array();

		return array(
			'connection' => (string) ( $value['connection'] ?? '' ),
			'navigation' => (int) ( $value['navigation'] ?? 0 ),
			'menu'       => (int) ( $value['menu'] ?? 0 ),
			'hash'       => (string) ( $value['hash'] ?? '' ),
		);
	}

	/**
	 * Delete the plugin's menus.
	 */
	public static function remove(): void {
		$stored = self::stored();

		foreach ( self::navigation_posts() as $post ) {
			wp_delete_post( $post->ID, true );
		}

		if ( $stored['menu'] > 0 && wp_get_nav_menu_object( $stored['menu'] ) ) {
			wp_delete_nav_menu( $stored['menu'] );
		}

		delete_option( self::OPTION );
	}

	/**
	 * The plugin's Navigation menus (there should be one).
	 *
	 * @return list<WP_Post>
	 */
	private static function navigation_posts(): array {
		if ( ! post_type_exists( 'wp_navigation' ) ) {
			return array();
		}

		return get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'meta_key'       => self::META_OWNER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
	}

	/**
	 * The plugin's Navigation menu, or 0.
	 */
	public static function navigation_id(): int {
		$posts = self::navigation_posts();

		return $posts ? $posts[0]->ID : 0;
	}

	/**
	 * The plugin's classic menu, or 0.
	 */
	public static function menu_id(): int {
		$menu = self::stored()['menu'];

		return $menu > 0 && wp_get_nav_menu_object( $menu ) ? $menu : 0;
	}

	/**
	 * Block markup for the links, as a Navigation menu holds them.
	 *
	 * @param list<array<string,mixed>> $items Links.
	 */
	public static function markup( array $items ): string {
		$blocks = array();

		foreach ( $items as $item ) {
			$children = array_map( array( self::class, 'link_block' ), (array) $item['children'] );

			if ( ! $children ) {
				$blocks[] = self::link_block( $item );
				continue;
			}

			$block                = self::link_block( $item );
			$block['blockName']   = 'core/navigation-submenu';
			$block['innerBlocks'] = $children;
			// One null for each inner block, where serialize_block puts it.
			$block['innerContent'] = array_fill( 0, count( $children ), null );

			$blocks[] = $block;
		}

		return serialize_blocks( $blocks );
	}

	/**
	 * One Navigation Link block.
	 *
	 * @param array<string,mixed> $item Link.
	 * @return array<string,mixed>
	 */
	private static function link_block( array $item ): array {
		$attrs = array(
			'label' => esc_html( (string) $item['title'] ),
			'url'   => (string) $item['url'],
		);

		if ( (int) $item['post'] > 0 ) {
			$attrs += array(
				'type' => Mirror::TYPE,
				'id'   => (int) $item['post'],
				'kind' => 'post-type',
			);
		} else {
			$attrs['kind'] = 'custom';
		}

		return array(
			'blockName'    => 'core/navigation-link',
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * Keep the plugin's Navigation menu: made under a block theme, and kept
	 * up to date once it exists.
	 *
	 * @param string                    $id    Connection id.
	 * @param string                    $title Menu title.
	 * @param list<array<string,mixed>> $items Links.
	 * @return int Its post id, or 0.
	 */
	private static function sync_navigation( string $id, string $title, array $items ): int {
		if ( ! post_type_exists( 'wp_navigation' ) ) {
			return 0;
		}

		$posts   = self::navigation_posts();
		$content = self::markup( $items );

		foreach ( array_slice( $posts, 1 ) as $extra ) {
			wp_delete_post( $extra->ID, true );
		}

		$post = $posts[0] ?? null;

		if ( null === $post ) {
			if ( ! wp_is_block_theme() ) {
				return 0;
			}

			$result = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'wp_navigation',
						'post_status'  => 'publish',
						'post_title'   => $title,
						'post_content' => $content,
						'meta_input'   => array( self::META_OWNER => $id ),
					)
				),
				true
			);

			return is_wp_error( $result ) ? 0 : (int) $result;
		}

		if ( $post->post_content !== $content || $post->post_title !== $title || 'publish' !== $post->post_status || get_post_meta( $post->ID, self::META_OWNER, true ) !== $id ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $post->ID,
						'post_title'   => $title,
						'post_content' => $content,
						'post_status'  => 'publish',
					)
				)
			);
			update_post_meta( $post->ID, self::META_OWNER, $id );
		}

		return $post->ID;
	}

	/**
	 * Keep the plugin's classic menu: made under a classic theme, kept up to
	 * date once it exists, and changed item by item.
	 *
	 * @param string                    $id      Connection id.
	 * @param string                    $title   Feed title.
	 * @param list<array<string,mixed>> $items   Links.
	 * @param int                       $menu_id The menu kept so far, or 0.
	 * @return int Its term id, or 0.
	 */
	private static function sync_menu( string $id, string $title, array $items, int $menu_id ): int {
		$created = false;

		if ( $menu_id <= 0 || ! wp_get_nav_menu_object( $menu_id ) ) {
			if ( wp_is_block_theme() ) {
				return 0;
			}

			$menu_id = self::create_menu( $title );

			if ( $menu_id <= 0 ) {
				return 0;
			}

			$created = true;
		}

		$existing = array();

		foreach ( (array) wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any' ) ) as $item ) {
			$key = (string) get_post_meta( (int) $item->ID, self::META_KEY, true );

			if ( '' === $key || isset( $existing[ $key ] ) ) {
				wp_delete_post( (int) $item->ID, true ); // Not one of the feed's links.
				continue;
			}

			$existing[ $key ] = $item;
		}

		$position = 0;
		$seen     = array();

		foreach ( $items as $item ) {
			$key    = self::key( $item, '', $seen );
			$parent = self::menu_item( $menu_id, $item, 0, ++$position, $key, $existing );

			foreach ( (array) $item['children'] as $child ) {
				self::menu_item( $menu_id, $child, $parent, ++$position, self::key( $child, $key . '>', $seen ), $existing );
			}
		}

		foreach ( $existing as $key => $item ) {
			if ( ! isset( $seen[ $key ] ) ) {
				wp_delete_post( (int) $item->ID, true );
			}
		}

		if ( $created ) {
			self::fill_empty_location( $menu_id );
		}

		return $menu_id;
	}

	/**
	 * A new classic menu with a name not taken yet.
	 *
	 * @param string $title Feed title.
	 */
	private static function create_menu( string $title ): int {
		/* translators: %s: feed title. */
		$name = sprintf( __( 'zFolio: %s', 'bristlecone-zfolio' ), $title );

		for ( $n = 1; $n < 50; $n++ ) {
			$try = 1 === $n ? $name : $name . ' ' . $n;

			if ( wp_get_nav_menu_object( $try ) ) {
				continue;
			}

			$result = wp_create_nav_menu( $try );

			return is_wp_error( $result ) ? 0 : (int) $result;
		}

		return 0;
	}

	/**
	 * A link's key in the menu: what it points at, under its parent's key,
	 * made unique when the same link appears twice.
	 *
	 * @param array<string,mixed> $item   Link.
	 * @param string              $prefix Parent's key and ">", or ''.
	 * @param array<string,true>  $seen   Keys used so far.
	 */
	private static function key( array $item, string $prefix, array &$seen ): string {
		$base = $prefix . ( (int) $item['post'] > 0 ? 'post:' . (int) $item['post'] : 'url:' . md5( (string) $item['url'] . '|' . (string) $item['title'] ) );
		$key  = $base;

		for ( $n = 2; isset( $seen[ $key ] ); $n++ ) {
			$key = $base . '#' . $n;
		}

		$seen[ $key ] = true;

		return $key;
	}

	/**
	 * Add or update one menu item.
	 *
	 * @param int                    $menu_id  Menu.
	 * @param array<string,mixed>    $item     Link.
	 * @param int                    $parent   Parent menu item, or 0.
	 * @param int                    $position Position in the menu.
	 * @param string                 $key      Item key.
	 * @param array<string,\WP_Post> $existing Items by key.
	 * @return int The menu item's id, or 0.
	 */
	private static function menu_item( int $menu_id, array $item, int $parent, int $position, string $key, array $existing ): int {
		$post_id = (int) $item['post'];
		$args    = array(
			'menu-item-title'     => (string) $item['title'],
			'menu-item-parent-id' => $parent,
			'menu-item-position'  => $position,
			'menu-item-status'    => 'publish',
		);

		$args += $post_id > 0
			? array(
				'menu-item-type'      => 'post_type',
				'menu-item-object'    => Mirror::TYPE,
				'menu-item-object-id' => $post_id,
			)
			: array(
				'menu-item-type' => 'custom',
				'menu-item-url'  => '' !== (string) $item['url'] ? (string) $item['url'] : '#',
			);

		$current = $existing[ $key ] ?? null;

		if ( null !== $current ) {
			$same = (string) $current->title === $args['menu-item-title']
				&& (int) $current->menu_item_parent === $parent
				&& (int) $current->menu_order === $position
				&& 'publish' === $current->post_status
				&& ( $post_id > 0
					? 'post_type' === $current->type && (int) $current->object_id === $post_id
					: 'custom' === $current->type && (string) $current->url === $args['menu-item-url'] );

			if ( $same ) {
				return (int) $current->ID;
			}
		}

		$result = wp_update_nav_menu_item( $menu_id, null !== $current ? (int) $current->ID : 0, wp_slash( $args ) );

		if ( is_wp_error( $result ) ) {
			return 0;
		}

		update_post_meta( (int) $result, self::META_KEY, $key );

		return (int) $result;
	}

	/**
	 * Show the plugin's menu in the theme's header. Under a block theme, the
	 * header's first Navigation block shows the Navigation menu from now on;
	 * a header the theme ships is saved as the site's own copy, as editing it
	 * in the Site Editor would. Under a classic theme, the classic menu is
	 * assigned to the theme's main menu location.
	 *
	 * @return string '' when done, or what went wrong, for people.
	 */
	public static function use_in_header(): string {
		if ( ! wp_is_block_theme() ) {
			return self::use_location();
		}

		$navigation = self::navigation_id();

		if ( 0 === $navigation ) {
			return __( 'The zFolio Navigation menu doesn’t exist yet. It is made after the next update of the site-mode connection.', 'bristlecone-zfolio' );
		}

		$template = get_block_template( get_stylesheet() . '//header', 'wp_template_part' );

		if ( ! $template instanceof \WP_Block_Template ) {
			return __( 'The theme has no header template part. Add a zFolio Navigation block where the theme shows its menu.', 'bristlecone-zfolio' );
		}

		$found  = false;
		$blocks = self::point_navigation( parse_blocks( $template->content ), $navigation, $found );

		if ( ! $found ) {
			$blocks = self::point_navigation( self::expand_patterns( parse_blocks( $template->content ) ), $navigation, $found );
		}

		if ( ! $found ) {
			return __( 'The theme’s header has no Navigation block. Add a zFolio Navigation block to the header in the Site Editor.', 'bristlecone-zfolio' );
		}

		$content = serialize_blocks( $blocks );

		if ( $template->wp_id ) {
			$result = wp_update_post(
				wp_slash(
					array(
						'ID'           => (int) $template->wp_id,
						'post_content' => $content,
					)
				),
				true
			);
		} else {
			$result = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'wp_template_part',
						'post_status'  => 'publish',
						'post_name'    => 'header',
						'post_title'   => (string) $template->title,
						'post_content' => $content,
					)
				),
				true
			);

			if ( ! is_wp_error( $result ) ) {
				wp_set_post_terms( (int) $result, array( get_stylesheet() ), 'wp_theme' );
				wp_set_post_terms( (int) $result, array( '' !== (string) $template->area ? (string) $template->area : 'header' ), 'wp_template_part_area' );
			}
		}

		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}

		Cache::purge_site();

		return '';
	}

	/**
	 * Assign the classic menu to the classic theme's main menu location.
	 *
	 * @return string '' when done, or what went wrong, for people.
	 */
	private static function use_location(): string {
		$menu = self::menu_id();

		if ( 0 === $menu ) {
			return __( 'The zFolio menu doesn’t exist yet. It is made after the next update of the site-mode connection.', 'bristlecone-zfolio' );
		}

		$pick = self::main_location();

		if ( '' === $pick ) {
			return __( 'The active theme has no menu locations. Add the zFolio menu with a Navigation Menu widget, or a zFolio Navigation block, instead.', 'bristlecone-zfolio' );
		}

		self::assign( $pick, $menu );

		return '';
	}

	/**
	 * Show the classic menu in the theme's main location when that location
	 * shows no menu yet; a menu the site owner chose stays.
	 *
	 * @param int $menu The classic menu, or 0 for the one kept.
	 */
	private static function fill_empty_location( int $menu = 0 ): void {
		$menu = $menu > 0 ? $menu : self::menu_id();
		$pick = self::main_location();

		if ( 0 === $menu || '' === $pick ) {
			return;
		}

		$assigned = (int) ( ( (array) get_theme_mod( 'nav_menu_locations', array() ) )[ $pick ] ?? 0 );

		if ( $assigned > 0 && wp_get_nav_menu_object( $assigned ) ) {
			return;
		}

		self::assign( $pick, $menu );
	}

	/**
	 * The classic theme's main menu location: one named like a main or
	 * header menu, or else the first the theme has, or ''.
	 */
	private static function main_location(): string {
		$locations = get_registered_nav_menus();

		if ( ! $locations ) {
			return '';
		}

		foreach ( array( 'primary', 'main', 'header', 'menu-1', 'top' ) as $name ) {
			if ( isset( $locations[ $name ] ) ) {
				return $name;
			}
		}

		return (string) array_key_first( $locations );
	}

	/**
	 * Show a menu in a location.
	 *
	 * @param string $location Location.
	 * @param int    $menu     Menu term id.
	 */
	private static function assign( string $location, int $menu ): void {
		$assigned              = (array) get_theme_mod( 'nav_menu_locations', array() );
		$assigned[ $location ] = $menu;
		set_theme_mod( 'nav_menu_locations', $assigned );

		Cache::purge_site();
	}

	/**
	 * Replace pattern blocks with the blocks they hold, as the Site Editor
	 * does when a template part that uses one is saved. Themes such as
	 * Twenty Twenty-Five keep their header's Navigation block in a pattern.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param int                            $depth  Patterns opened so far, on this branch.
	 * @return list<array<string,mixed>>
	 */
	private static function expand_patterns( array $blocks, int $depth = 0 ): array {
		$out = array();

		foreach ( $blocks as $block ) {
			if ( 'core/pattern' === ( $block['blockName'] ?? '' ) && $depth < 5 ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $block['attrs']['slug'] ?? '' ) );

				if ( is_array( $pattern ) ) {
					array_push( $out, ...self::expand_patterns( parse_blocks( (string) $pattern['content'] ), $depth + 1 ) );
					continue;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$inner   = array();
				$content = array();
				$at      = 0;

				// Each inner block has a null in innerContent; a pattern
				// that opens into several blocks gets one null for each.
				foreach ( (array) $block['innerContent'] as $chunk ) {
					if ( null !== $chunk ) {
						$content[] = $chunk;
						continue;
					}

					foreach ( self::expand_patterns( array( $block['innerBlocks'][ $at++ ] ?? array() ), $depth ) as $each ) {
						$inner[]   = $each;
						$content[] = null;
					}
				}

				$block['innerBlocks']  = $inner;
				$block['innerContent'] = $content;
			}

			$out[] = $block;
		}

		return $out;
	}

	/**
	 * Point the first Navigation block at a menu.
	 *
	 * @param array<int,array<string,mixed>> $blocks     Parsed blocks.
	 * @param int                            $navigation Navigation menu.
	 * @param bool                           $found      Set once one is pointed.
	 * @return array<int,array<string,mixed>>
	 */
	private static function point_navigation( array $blocks, int $navigation, bool &$found ): array {
		foreach ( $blocks as &$block ) {
			if ( $found ) {
				break;
			}

			if ( 'core/navigation' === ( $block['blockName'] ?? '' ) ) {
				$block['attrs']        = array( 'ref' => $navigation ) + (array) $block['attrs'];
				$block['attrs']['ref'] = $navigation;
				// A menu shown from its own post has no links of its own.
				$block['innerBlocks']  = array();
				$block['innerHTML']    = '';
				$block['innerContent'] = array();
				$found                 = true;
				break;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::point_navigation( $block['innerBlocks'], $navigation, $found );
			}
		}

		return $blocks;
	}
}
