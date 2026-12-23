<?php
/**
 * Plugin bootstrap.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio;

use Bristlecone\Zfolio\Admin\SettingsPage;

/**
 * Wires the plugin's parts to WordPress.
 */
final class Plugin {

	/**
	 * Option holding the plugin version whose upgrade steps have run.
	 */
	public const VERSION_OPTION = 'bristlecone_zfolio_version';

	/**
	 * Singleton.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * The instance.
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Hook everything up.
	 */
	public function boot(): void {
		// Runs on every site of a network, so network activation works lazily.
		add_action( 'plugins_loaded', array( Store::class, 'maybe_install' ) );
		add_action( 'plugins_loaded', array( self::class, 'maybe_upgrade' ), 11 );

		Cron::register();
		Refs::register();
		Shortcode::register();
		Block::register();
		Rest::register();
		Webhook\Receiver::register();
		Mirror\Mirror::register();
		Site\Site::register();
		Site\Seo::register();
		Site\Navigation::register();
		Site\Blocks::register();

		if ( is_admin() ) {
			SettingsPage::register();
		}
	}

	/**
	 * Activation: create the table on this site.
	 */
	public static function activate(): void {
		Store::maybe_install();
		Mirror\Mirror::request_flush();
	}

	/**
	 * Bring a site's saved data up to this version, once per site.
	 */
	public static function maybe_upgrade(): void {
		$from = (string) get_option( self::VERSION_OPTION, '' );

		if ( BRISTLECONE_ZFOLIO_VERSION === $from ) {
			return;
		}

		self::upgrade( $from );
		update_option( self::VERSION_OPTION, BRISTLECONE_ZFOLIO_VERSION, true );
	}

	/**
	 * Upgrade steps.
	 *
	 * @param string $from Version upgraded from; '' before 1.1.1, which first recorded it.
	 */
	public static function upgrade( string $from ): void {
		if ( '' === $from || version_compare( $from, '1.1.1', '<' ) ) {
			foreach ( Connections::all() as $id => $connection ) {
				// Read every manifest again in full, so the new noindex column
				// is filled in.
				Connections::update_state( $id, array( 'etag' => '' ) );

				// An empty mirror address used to mean "zfolio" (or "zfolio-2"
				// and so on, where WordPress renamed a second one); it now
				// means the feed title. Keep existing mirrors where they are.
				if ( ! empty( $connection['mirror'] ) && '' === $connection['mirror_slug'] ) {
					$root = Mirror\Mirror::find( $id, Mirror\Tree::ROOT );
					Connections::save( $id, array( 'mirror_slug' => null !== $root && '' !== $root->post_name ? $root->post_name : 'zfolio' ) + $connection );
				}
			}

			// The mirror's rewrite rules now exist only while a connection
			// mirrors its pages.
			Mirror\Mirror::request_flush();
		}

		if ( '' === $from || version_compare( $from, '1.2.0', '<' ) ) {
			foreach ( array_keys( Connections::all() ) as $id ) {
				// Read every manifest again in full, so the front page, the
				// folders' landing pages, and the feed's links are stored.
				Connections::update_state( (string) $id, array( 'etag' => '' ) );
				Cron::schedule( (string) $id, 5 );
			}

			// Remembered old addresses are now kept decoded and below the
			// site's home, as visitors' requests are compared.
			$moved = get_option( Mirror\Mirror::MOVED, null );

			if ( is_array( $moved ) ) {
				$clean = array();

				foreach ( $moved as $path => $post_id ) {
					$clean[ Mirror\Mirror::relative_path( '/' . (string) $path ) ] = (int) $post_id;
				}

				update_option( Mirror\Mirror::MOVED, $clean, false );
			}
		}
	}

	/**
	 * Deactivation: stop polling and remove the mirror's addresses, on every
	 * site when deactivated for the whole network. Content and settings stay.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate_site( false );
				restore_current_blog();
			}
		}

		self::deactivate_site( true );
	}

	/**
	 * Deactivate on the current site.
	 *
	 * @param bool $flush Whether rules can be rebuilt here; on a switched-to
	 *                    site they are deleted instead, and rebuilt on its
	 *                    next request.
	 */
	private static function deactivate_site( bool $flush ): void {
		wp_unschedule_hook( Cron::HOOK );
		wp_unschedule_hook( Mirror\Mirror::HOOK );

		if ( ! $flush ) {
			delete_option( 'rewrite_rules' );
			return;
		}

		// Rules are rebuilt from what is registered, so the post type goes first.
		if ( post_type_exists( Mirror\Mirror::TYPE ) ) {
			unregister_post_type( Mirror\Mirror::TYPE );
		}

		flush_rewrite_rules( false );
	}
}
