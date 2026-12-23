<?php
/**
 * Bristlecone → zFolio admin screen.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Admin;

use Bristlecone\Zfolio\Cache;
use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Cron;
use Bristlecone\Zfolio\Feed\Address;
use Bristlecone\Zfolio\Feed\Client;
use Bristlecone\Zfolio\Feed\Response;
use Bristlecone\Zfolio\Feed\Validator;
use Bristlecone\Zfolio\Store;
use Bristlecone\Zfolio\Sync;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Mirror\Tree;
use Bristlecone\Zfolio\Site\Navigation;
use Bristlecone\Zfolio\Site\Site;
use Bristlecone\Zfolio\Webhook\Receiver;
use Bristlecone\Zfolio\Webhook\Signature;

/**
 * Connections list, add/edit form, and actions (Test connection, Refresh now,
 * Clear content, Delete). Every action is an admin-post request with a nonce
 * and a manage_options check.
 */
final class SettingsPage {

	public const PARENT_SLUG = 'bristlecone';
	public const PAGE_SLUG   = 'bristlecone-zfolio';
	private const ACTION     = 'bristlecone_zfolio';
	private const NOTICE     = 'bristlecone_zfolio_notice_';
	private const PREVIEW    = 12;

	/**
	 * Hook up.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 11 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_notices', array( self::class, 'global_notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BRISTLECONE_ZFOLIO_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Register zFolio under the shared Bristlecone menu.
	 *
	 * Parent-guard: create slug `bristlecone` only when missing so this plugin
	 * can stand alone, or attach when another Bristlecone plugin already
	 * created the parent.
	 */
	public static function register_menu(): void {
		$parent_slug    = self::PARENT_SLUG;
		$created_parent = false;

		if ( empty( $GLOBALS['admin_page_hooks'][ $parent_slug ] ) ) {
			// The brand name isn't translated, so the screen ids WordPress
			// derives from it (bristlecone_page_…) are the same in every locale.
			add_menu_page(
				'Bristlecone',
				'Bristlecone',
				'manage_options',
				$parent_slug,
				array( self::class, 'render_page' ),
				self::menu_icon(),
				58
			);
			$created_parent = true;
		}

		add_submenu_page(
			$parent_slug,
			__( 'zFolio Connector', 'bristlecone-zfolio' ),
			__( 'zFolio', 'bristlecone-zfolio' ),
			'manage_options',
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);

		// WP copies the parent slug as the first submenu item. Remove that
		// duplicate “Bristlecone / Bristlecone” row when we created the parent.
		if ( $created_parent ) {
			remove_submenu_page( $parent_slug, $parent_slug );
		}
	}

	/**
	 * Bold letter “B” as a custom SVG menu icon (not a Dashicon).
	 * Same data URI as the other Bristlecone plugins. WordPress recolors
	 * fill="black" via admin menu CSS filters.
	 */
	private static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" aria-hidden="true"><path fill="black" fill-rule="evenodd" d="M3.75 2.25h7.4c2.72 0 4.7 1.52 4.7 3.92 0 1.42-.74 2.52-1.96 3.12 1.5.62 2.46 1.9 2.46 3.62 0 2.68-2.22 4.34-5.42 4.34H3.75V2.25Zm3.2 2.15v3.15h3.7c1.22 0 1.98-.64 1.98-1.6 0-.94-.76-1.55-1.98-1.55H6.95Zm0 5.3v3.9h4.15c1.42 0 2.28-.76 2.28-1.92 0-1.18-.86-1.98-2.28-1.98H6.95Z"/></svg>';

		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SVG data URI.
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array<string> $links Links.
	 * @return array<string>
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'bristlecone-zfolio' ) . '</a>' );

		return $links;
	}

	/**
	 * Screen URL.
	 *
	 * @param array<string,string> $args Query args.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE_SLUG ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Render the screen.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view switches.
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		// phpcs:enable

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'zFolio Connector', 'bristlecone-zfolio' ) . '</h1>';

		self::flash();

		if ( 'new' === $edit || Connections::valid_id( $edit ) ) {
			self::render_form( 'new' === $edit ? null : Connections::get( $edit ) );
		} elseif ( Connections::valid_id( $view ) && null !== Connections::get( $view ) ) {
			self::render_pages( $view );
		} else {
			self::render_list();
		}

		echo '</div>';
	}

	/**
	 * The connections table.
	 */
	private static function render_list(): void {
		$connections = Connections::all();

		echo '<p>' . esc_html__( 'Each connection reads one zFolio feed. In zFolio, choose Connect to WordPress on a document or folder, then paste its feed address here.', 'bristlecone-zfolio' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( array( 'edit' => 'new' ) ) ) . '">' . esc_html__( 'Add Connection', 'bristlecone-zfolio' ) . '</a></p>';

		if ( ! $connections ) {
			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Connection', 'bristlecone-zfolio' ), __( 'Status', 'bristlecone-zfolio' ), __( 'Pages', 'bristlecone-zfolio' ), __( 'Last Checked', 'bristlecone-zfolio' ), __( 'Shortcode', 'bristlecone-zfolio' ), __( 'Actions', 'bristlecone-zfolio' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $connections as $id => $connection ) {
			$state = Connections::state( $id );
			$label = '' !== $connection['label'] ? $connection['label'] : ( '' !== $state['title'] ? $state['title'] : $id );

			echo '<tr>';
			echo '<td><strong><a href="' . esc_url( self::url( array( 'view' => $id ) ) ) . '">' . esc_html( $label ) . '</a></strong><br><code>' . esc_html( Address::mask( (string) $connection['address'] ) ) . '</code></td>';
			echo '<td>' . esc_html( self::status_text( $state ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( Store::count( $id ) ) ) . '</td>';
			echo '<td>' . esc_html( self::when( (int) $state['last_checked'] ) );
			if ( '' !== $connection['webhook_secret'] ) {
				/* translators: %s: how long ago, such as "5 minutes ago", or "Never". */
				echo '<br><small>' . esc_html( sprintf( __( 'Last webhook: %s', 'bristlecone-zfolio' ), self::when( (int) $state['last_webhook'] ) ) ) . '</small>';
			}
			echo '<br><small>' . esc_html( self::interval_text( (int) $connection['interval'] ) ) . '</small></td>';
			echo '<td><code>[zfolio connection="' . esc_html( $id ) . '" page="…"]</code></td>';
			echo '<td>';
			self::action_button( 'refresh', $id, __( 'Refresh Now', 'bristlecone-zfolio' ), 'button-primary' );
			self::action_button( 'test', $id, __( 'Test Connection', 'bristlecone-zfolio' ) );
			echo ' <a class="button" href="' . esc_url( self::url( array( 'edit' => $id ) ) ) . '">' . esc_html__( 'Edit', 'bristlecone-zfolio' ) . '</a>';
			echo '</td></tr>';
		}

		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Mirror Address', 'bristlecone-zfolio' ) . '</h2>';
		echo '<p>' . esc_html__( 'Mirrored pages live under this address on your site. Changing it moves every mirrored page.', 'bristlecone-zfolio' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="mirror_base"><input type="hidden" name="connection" value="">';
		wp_nonce_field( self::ACTION . '_mirror_base_' );
		echo '<code>' . esc_html( home_url( '/' ) ) . '</code><input type="text" class="regular-text code" name="mirror_base" value="' . esc_attr( Mirror::base() ) . '"> ';
		submit_button( __( 'Save Address', 'bristlecone-zfolio' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Clear All Content', 'bristlecone-zfolio' ) . '</h2>';
		echo '<p>' . esc_html__( 'Deletes every stored page and fetches each feed again on its next update. Connections stay.', 'bristlecone-zfolio' ) . '</p>';
		self::action_button( 'clear_all', '', __( 'Clear All', 'bristlecone-zfolio' ), '', __( 'Delete all stored zFolio content and fetch it again?', 'bristlecone-zfolio' ) );
	}

	/**
	 * A connection's pages, with per-page Refresh.
	 *
	 * @param string $id Connection id.
	 */
	private static function render_pages( string $id ): void {
		$connection = (array) Connections::get( $id );
		$state      = Connections::state( $id );

		echo '<p><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All connections', 'bristlecone-zfolio' ) . '</a></p>';
		echo '<h2>' . esc_html( '' !== $connection['label'] ? $connection['label'] : $state['title'] ) . '</h2>';
		echo '<p>' . esc_html( self::status_text( $state ) ) . '</p>';

		$rows = Store::index( $id );

		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No pages yet. Choose Refresh Now on the connections list.', 'bristlecone-zfolio' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Page', 'bristlecone-zfolio' ) . '</th><th>' . esc_html__( 'Shortcode', 'bristlecone-zfolio' ) . '</th><th>' . esc_html__( 'Fetched', 'bristlecone-zfolio' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$fetched = '0000-00-00 00:00:00' === $row['fetched_at'] ? 0 : (int) strtotime( $row['fetched_at'] . ' UTC' );

			$mirror_post = ! empty( $connection['mirror'] ) ? Mirror::find( $id, (string) $row['page_id'] ) : null;
			$view        = null !== $mirror_post && 'publish' === $mirror_post->post_status ? ' <a href="' . esc_url( (string) get_permalink( $mirror_post ) ) . '">' . esc_html__( 'View', 'bristlecone-zfolio' ) . '</a>' : '';

			echo '<tr><td>' . esc_html( str_repeat( '— ', count( $row['parents'] ) ) . $row['title'] ) . $view . '<br><code>' . esc_html( $row['slug'] ) . '</code></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $view is built from esc_url() and esc_html__().
			echo '<td><code>[zfolio connection="' . esc_html( $id ) . '" page="' . esc_html( $row['page_id'] ) . '"]</code></td>';
			echo '<td>' . esc_html( self::when( $fetched ) ) . '</td><td>';
			self::action_button( 'refresh_page', $id, __( 'Refresh', 'bristlecone-zfolio' ), '', '', array( 'page_id' => (string) $row['page_id'] ) );
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Add or edit form.
	 *
	 * @param array<string,mixed>|null $connection Connection, or null for new.
	 */
	private static function render_form( ?array $connection ): void {
		$is_new     = null === $connection;
		$connection = $connection ?? array(
			'id'             => '',
			'label'          => '',
			'address'        => '',
			'interval'       => 15,
			'takedown'       => 'hide',
			'math'           => 'mathml',
			'webhook_secret' => '',
			'mirror'         => false,
			'mirror_slug'    => '',
			'site'           => false,
			'site_only'      => true,
		);

		echo '<p><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All connections', 'bristlecone-zfolio' ) . '</a></p>';
		echo '<h2>' . esc_html( $is_new ? __( 'Add Connection', 'bristlecone-zfolio' ) : __( 'Edit Connection', 'bristlecone-zfolio' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="save">';
		echo '<input type="hidden" name="connection" value="' . esc_attr( (string) $connection['id'] ) . '">';
		wp_nonce_field( self::ACTION . '_save_' . $connection['id'] );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="zfolio-label">' . esc_html__( 'Name', 'bristlecone-zfolio' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="zfolio-label" name="label" value="' . esc_attr( (string) $connection['label'] ) . '">';
		echo '<p class="description">' . esc_html__( 'Shown to editors when they pick a page. Leave empty to use the feed’s title.', 'bristlecone-zfolio' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="zfolio-address">' . esc_html__( 'Feed Address', 'bristlecone-zfolio' ) . '</label></th><td>';
		if ( ! $is_new ) {
			echo '<p><code>' . esc_html( Address::mask( (string) $connection['address'] ) ) . '</code></p>';
		}
		echo '<input type="password" class="large-text code" id="zfolio-address" name="address" value="" autocomplete="off" spellcheck="false"' . ( $is_new ? ' required' : '' ) . '>';
		echo '<p class="description">' . esc_html( $is_new ? __( 'Paste the address from Connect to WordPress in zFolio. It works like a password, so it is hidden once saved.', 'bristlecone-zfolio' ) : __( 'Leave empty to keep the current address. Paste a new one if the owner rotated it.', 'bristlecone-zfolio' ) ) . '</p></td></tr>';

		$webhook_only = ! $is_new && Connections::can_use_webhook_only( $connection, Connections::state( (string) $connection['id'] ) );
		echo '<tr><th scope="row"><label for="zfolio-interval">' . esc_html__( 'Check for Updates', 'bristlecone-zfolio' ) . '</label></th><td><select id="zfolio-interval" name="interval" aria-describedby="zfolio-interval-help">';
		foreach ( Connections::INTERVALS as $minutes ) {
			$disabled = Connections::WEBHOOK_ONLY === $minutes && ! $webhook_only;
			echo '<option value="' . esc_attr( (string) $minutes ) . '"' . selected( (int) $connection['interval'], $minutes, false ) . disabled( $disabled, true, false ) . '>' . esc_html( self::interval_text( $minutes ) ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description" id="zfolio-interval-help">' . esc_html(
			$webhook_only
				? __( 'With “Only when zFolio sends a webhook”, the site checks the feed only when a webhook arrives or you choose Refresh Now. If webhooks stop arriving, the content stays as it is, so the plugin warns after 7 days without one.', 'bristlecone-zfolio' )
				: __( '“Only when zFolio sends a webhook” becomes available once this connection has a webhook secret and has received a webhook signed with it. To send one, choose Test on the endpoint in zFolio.', 'bristlecone-zfolio' )
		) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'When the Feed Is Paused or Turned Off', 'bristlecone-zfolio' ) . '</th><td><fieldset>';
		echo '<label><input type="radio" name="takedown" value="hide"' . checked( $connection['takedown'], 'hide', false ) . '> ' . esc_html__( 'Hide its content', 'bristlecone-zfolio' ) . '</label><br>';
		echo '<label><input type="radio" name="takedown" value="keep"' . checked( $connection['takedown'], 'keep', false ) . '> ' . esc_html__( 'Keep showing the last content, and notify admins', 'bristlecone-zfolio' ) . '</label>';
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Math', 'bristlecone-zfolio' ) . '</th><td><fieldset>';
		echo '<label><input type="radio" name="math" value="mathml"' . checked( $connection['math'], 'mathml', false ) . '> ' . esc_html__( 'Show formulas (MathML)', 'bristlecone-zfolio' ) . '</label><br>';
		echo '<label><input type="radio" name="math" value="tex"' . checked( $connection['math'], 'tex', false ) . '> ' . esc_html__( 'Show the TeX source instead', 'bristlecone-zfolio' ) . '</label>';
		echo '</fieldset></td></tr>';

		$root = $is_new ? '' : Mirror::root_url( (string) $connection['id'] );
		echo '<tr><th scope="row">' . esc_html__( 'Mirror Mode', 'bristlecone-zfolio' ) . '</th><td>';
		echo '<label><input type="checkbox" name="mirror" value="1"' . checked( ! empty( $connection['mirror'] ), true, false ) . '> ' . esc_html__( 'Publish every page of this feed as a WordPress page, in the same folders', 'bristlecone-zfolio' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Pages appear, change, and disappear with the feed, and keep working links when a page moves. They are read-only in WordPress; edit them in zFolio. Turning this off deletes the mirrored pages.', 'bristlecone-zfolio' ) . '</p>';
		echo '<p><label for="zfolio-mirror-slug">' . esc_html__( 'Address', 'bristlecone-zfolio' ) . '</label> <code>' . esc_html( home_url( '/' . Mirror::base() . '/' ) ) . '</code><input type="text" class="regular-text code" id="zfolio-mirror-slug" name="mirror_slug" value="' . esc_attr( (string) $connection['mirror_slug'] ) . '" placeholder="' . esc_attr__( 'from the feed title', 'bristlecone-zfolio' ) . '"></p>';
		if ( '' !== $root ) {
			/* translators: %s: URL. */
			echo '<p>' . wp_kses( sprintf( __( 'Mirrored at %s', 'bristlecone-zfolio' ), '<a href="' . esc_url( $root ) . '">' . esc_html( $root ) . '</a>' ), array( 'a' => array( 'href' => true ) ) ) . '</p>';
		}
		echo '</td></tr>';

		self::render_site_fields( $connection, $is_new );

		echo '</tbody></table>';

		self::render_webhook_fields( $connection, $is_new );

		echo '<p class="submit">';
		submit_button( $is_new ? __( 'Add Connection', 'bristlecone-zfolio' ) : __( 'Save Changes', 'bristlecone-zfolio' ), 'primary', 'submit', false );
		echo ' ';
		submit_button( __( 'Test Address Without Saving', 'bristlecone-zfolio' ), 'secondary', 'test_first', false );
		echo '</p>';
		echo '</form>';

		if ( ! $is_new ) {
			echo '<hr><h2>' . esc_html__( 'Remove', 'bristlecone-zfolio' ) . '</h2>';
			self::action_button( 'clear', (string) $connection['id'], __( 'Clear Content', 'bristlecone-zfolio' ), '', __( 'Delete this connection’s stored pages and fetch them again?', 'bristlecone-zfolio' ) );
			self::action_button( 'delete', (string) $connection['id'], __( 'Delete Connection', 'bristlecone-zfolio' ), 'button-link-delete', __( 'Delete this connection and its stored pages? Blocks and shortcodes that use it will show nothing.', 'bristlecone-zfolio' ) );
		}
	}

	/**
	 * The feed's top-level addresses in site mode, and any that something
	 * else on the site also uses, shown before site mode is turned on too.
	 *
	 * @param string $id Connection id.
	 * @param bool   $on Whether site mode is on.
	 */
	private static function render_site_addresses( string $id, bool $on ): void {
		$top = array();

		foreach ( Mirror::addresses( $id ) as $post_id => $path ) {
			if ( '' === $path || str_contains( $path, '/' ) || in_array( $path, Site::reserved(), true ) ) {
				continue; // The front page, below the top level, or renamed in site mode.
			}

			$top[ '/' . $path . '/' ] = (int) get_post_field( 'menu_order', $post_id );
		}

		asort( $top );
		$top = array_keys( $top );

		if ( ! $top ) {
			return;
		}

		$shown = array_slice( $top, 0, self::PREVIEW );
		$more  = count( $top ) - count( $shown );

		echo '<p>' . esc_html( $on ? __( 'Its pages and folders start at these addresses:', 'bristlecone-zfolio' ) : __( 'With site mode on, its pages and folders would start at these addresses:', 'bristlecone-zfolio' ) ) . ' <code>/</code>';
		foreach ( $shown as $path ) {
			echo ', <code>' . esc_html( $path ) . '</code>';
		}
		if ( $more > 0 ) {
			/* translators: %s: number of further addresses. */
			echo esc_html( sprintf( _n( ', and %s more', ', and %s more', $more, 'bristlecone-zfolio' ), number_format_i18n( $more ) ) );
		}
		echo '</p>';

		$clashes = Site::clashes( $id );

		if ( $clashes ) {
			echo '<p>' . esc_html( $on ? __( 'These addresses are also used elsewhere on the site. The zFolio page is shown at each:', 'bristlecone-zfolio' ) : __( 'These addresses are also used elsewhere on the site. With site mode on, the zFolio page would be shown at each:', 'bristlecone-zfolio' ) ) . '</p><ul class="ul-disc">';
			foreach ( $clashes as $path => $what ) {
				/* translators: 1: address, such as /feed/, 2: what else uses it. */
				echo '<li>' . esc_html( sprintf( __( '%1$s, also used by %2$s', 'bristlecone-zfolio' ), '/' . $path . '/', $what ) ) . '</li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * The Site Mode row of the form.
	 *
	 * @param array<string,mixed> $connection Connection.
	 * @param bool                $is_new     Whether it is unsaved.
	 */
	private static function render_site_fields( array $connection, bool $is_new ): void {
		$id     = (string) $connection['id'];
		$on     = ! empty( $connection['site'] );
		$other  = self::site_connection_other_than( $id );
		$pretty = Site::pretty_permalinks();

		echo '<tr><th scope="row">' . esc_html__( 'Site Mode', 'bristlecone-zfolio' ) . '</th><td>';
		echo '<label><input type="checkbox" name="site" value="1"' . checked( $on, true, false ) . disabled( ! $on && ( '' !== $other || ! $pretty ), true, false ) . '> ' . esc_html__( 'Use as the whole site: its pages at the site’s own addresses, its front page as the site’s front page', 'bristlecone-zfolio' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Needs Mirror Mode. The mirror addresses forward to the new ones, and back again if you turn this off. If the feed is turned off in zFolio, its pages are taken down whatever the setting above says, and the front page says the site has no content yet.', 'bristlecone-zfolio' ) . '</p>';
		echo '<p><label><input type="checkbox" name="site_only" value="1"' . checked( ! empty( $connection['site_only'] ), true, false ) . '> ' . esc_html__( 'Show only zFolio pages', 'bristlecone-zfolio' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'In site mode, visitors don’t see the WordPress blog (posts, their archives and feeds, attachment pages), and search finds zFolio pages only. People who can edit posts still see everything, and WordPress Pages stay.', 'bristlecone-zfolio' ) . '</p>';

		if ( ! $pretty ) {
			/* translators: %s: link to the Permalinks settings. */
			echo '<p>' . wp_kses( sprintf( __( 'Site mode needs pretty permalinks. Choose any structure but Plain under %s.', 'bristlecone-zfolio' ), '<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Settings → Permalinks', 'bristlecone-zfolio' ) . '</a>' ), array( 'a' => array( 'href' => true ) ) ) . '</p>';
		} elseif ( '' !== $other && ! $on ) {
			/* translators: %s: connection name. */
			echo '<p>' . esc_html( sprintf( __( 'Only one connection can be in site mode, and “%s” is.', 'bristlecone-zfolio' ), self::label( $other ) ) ) . '</p>';
		}

		if ( $is_new || empty( $connection['mirror'] ) ) {
			echo '</td></tr>';
			return;
		}

		self::render_site_addresses( $id, $on );

		if ( ! $on ) {
			echo '</td></tr>';
			return;
		}

		echo '<p><strong>' . esc_html__( 'Menus', 'bristlecone-zfolio' ) . '</strong></p>';

		if ( wp_is_block_theme() ) {
			echo '<p>' . esc_html__( 'The feed’s links are kept as the Navigation menu named after the feed. Add a zFolio Navigation block to the header, or point the header’s Navigation block at that menu. Changes made to the menu in WordPress are replaced on the next update.', 'bristlecone-zfolio' ) . '</p>';
			if ( Navigation::navigation_id() > 0 ) {
				self::action_button( 'use_header', $id, __( 'Use in Header', 'bristlecone-zfolio' ), '', __( 'Show the zFolio menu in the theme’s header? The header’s first Navigation block will show it from now on.', 'bristlecone-zfolio' ) );
			}
		} else {
			$menu = Navigation::menu_id();
			echo '<p>' . esc_html__( 'The feed’s links are kept as a menu named after the feed. Choose Use in Header, or assign it to a location under Appearance → Menus. Changes made to its items in WordPress are replaced on the next update.', 'bristlecone-zfolio' ) . '</p>';
			if ( $menu > 0 ) {
				echo '<p><a href="' . esc_url( admin_url( 'nav-menus.php?action=edit&menu=' . $menu ) ) . '">' . esc_html__( 'Open the menu', 'bristlecone-zfolio' ) . '</a></p>';
				if ( get_registered_nav_menus() ) {
					self::action_button( 'use_header', $id, __( 'Use in Header', 'bristlecone-zfolio' ), '', __( 'Show the zFolio menu in the theme’s main menu location?', 'bristlecone-zfolio' ) );
				}
			}
		}

		echo '</td></tr>';
	}

	/**
	 * Another connection that is in site mode, or ''.
	 *
	 * @param string $id This connection's id, '' for new.
	 */
	private static function site_connection_other_than( string $id ): string {
		foreach ( Connections::all() as $other_id => $other ) {
			if ( $other_id !== $id && ! empty( $other['site'] ) ) {
				return (string) $other_id;
			}
		}

		return '';
	}

	/**
	 * A connection's name for people.
	 *
	 * @param string $id Connection id.
	 */
	private static function label( string $id ): string {
		$connection = Connections::get( $id );
		$label      = (string) ( $connection['label'] ?? '' );

		return '' !== $label ? $label : (string) Connections::state( $id )['title'];
	}

	/**
	 * The Webhooks part of the form.
	 *
	 * @param array<string,mixed> $connection Connection.
	 * @param bool                $is_new     Whether it is unsaved.
	 */
	private static function render_webhook_fields( array $connection, bool $is_new ): void {
		echo '<h2>' . esc_html__( 'Webhooks (Optional)', 'bristlecone-zfolio' ) . '</h2>';
		echo '<p>' . esc_html__( 'With a webhook, zFolio tells your site the moment you choose Update, instead of waiting for the next check. Scheduled checks keep running too, unless Check for Updates is set to “Only when zFolio sends a webhook”. Your site must be reachable from the internet over HTTPS.', 'bristlecone-zfolio' ) . '</p>';

		if ( $is_new ) {
			echo '<p class="description">' . esc_html__( 'Add the connection first. Its webhook address appears here once it is saved.', 'bristlecone-zfolio' ) . '</p>';
			return;
		}

		$id     = (string) $connection['id'];
		$url    = Receiver::url( $id );
		$secret = (string) $connection['webhook_secret'];
		$state  = Connections::state( $id );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="zfolio-webhook-url">' . esc_html__( 'Webhook Address', 'bristlecone-zfolio' ) . '</label></th><td>';
		echo '<input type="text" class="large-text code" id="zfolio-webhook-url" value="' . esc_attr( $url ) . '" readonly onfocus="this.select()">';
		echo '<p class="description">' . esc_html__( 'In zFolio, open the feed’s webhooks, add an endpoint, and paste this address.', 'bristlecone-zfolio' ) . '</p>';
		if ( ! str_starts_with( $url, 'https://' ) ) {
			echo '<p class="description"><strong>' . esc_html__( 'This site doesn’t use HTTPS, so zFolio can’t send it webhooks. Scheduled checks still work.', 'bristlecone-zfolio' ) . '</strong></p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="zfolio-webhook-secret">' . esc_html__( 'Webhook Secret', 'bristlecone-zfolio' ) . '</label></th><td>';
		if ( '' !== $secret ) {
			echo '<p><code>' . esc_html( Signature::mask( $secret ) ) . '</code></p>';
		}
		echo '<input type="password" class="large-text code" id="zfolio-webhook-secret" name="webhook_secret" value="" autocomplete="off" spellcheck="false">';
		echo '<p class="description">' . esc_html( '' === $secret ? __( 'Paste the secret zFolio shows when you add the endpoint. It starts with zfwh_ and is shown only once.', 'bristlecone-zfolio' ) : __( 'Leave empty to keep the current secret. Paste the new one if you rolled it in zFolio.', 'bristlecone-zfolio' ) ) . '</p>';
		if ( '' !== $secret ) {
			echo '<p><label><input type="checkbox" name="webhook_remove" value="1"> ' . esc_html__( 'Turn webhooks off for this connection', 'bristlecone-zfolio' ) . '</label></p>';
		}
		echo '</td></tr>';

		if ( '' !== $secret ) {
			echo '<tr><th scope="row">' . esc_html__( 'Last Webhook', 'bristlecone-zfolio' ) . '</th><td>';
			echo esc_html( self::when_exactly( (int) $state['last_webhook'] ) );
			if ( '' !== (string) $state['last_webhook_type'] ) {
				echo ' <code>' . esc_html( (string) $state['last_webhook_type'] ) . '</code>';
			}
			echo '<p class="description">' . esc_html__( 'Choose Test on the endpoint in zFolio to check that webhooks arrive.', 'bristlecone-zfolio' ) . '</p></td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A one-button form for an action.
	 *
	 * @param string               $action  Action.
	 * @param string               $id      Connection id.
	 * @param string               $label   Button text.
	 * @param string               $class   Extra button class.
	 * @param string               $confirm Confirmation question.
	 * @param array<string,string> $extra   Extra hidden fields.
	 */
	private static function action_button( string $action, string $id, string $label, string $class = '', string $confirm = '', array $extra = array() ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 4px 4px 0"';
		if ( '' !== $confirm ) {
			echo ' onsubmit="return window.confirm(' . esc_attr( (string) wp_json_encode( $confirm ) ) . ');"';
		}
		echo '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="connection" value="' . esc_attr( $id ) . '">';
		foreach ( $extra as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( self::ACTION . '_' . $action . '_' . $id );
		echo '<button type="submit" class="button ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Handle a POST.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'bristlecone-zfolio' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified below, per action and connection.
		$action = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$id     = isset( $_POST['connection'] ) ? sanitize_key( wp_unslash( $_POST['connection'] ) ) : '';
		// phpcs:enable

		check_admin_referer( self::ACTION . '_' . $action . '_' . $id );

		if ( '' !== $id && ( ! Connections::valid_id( $id ) || null === Connections::get( $id ) ) ) {
			self::redirect( __( 'That connection no longer exists.', 'bristlecone-zfolio' ), false );
		}

		switch ( $action ) {
			case 'save':
				self::save( $id );
				break;

			case 'test':
				$result = self::test( (string) Connections::get( $id )['address'] );
				self::redirect( $result['message'], $result['ok'] );
				break;

			case 'refresh':
				$result = ( new Sync() )->run( $id, true );
				Cron::schedule( $id );
				self::redirect( $result['message'], $result['ok'] );
				break;

			case 'refresh_page':
				$page_id = isset( $_POST['page_id'] ) ? sanitize_text_field( wp_unslash( $_POST['page_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
				$result  = preg_match( Validator::PAGE_ID, $page_id )
					? ( new Sync() )->refresh_page( $id, $page_id )
					: array(
						'ok'      => false,
						'message' => __( 'Nothing to do.', 'bristlecone-zfolio' ),
					);
				self::redirect( $result['message'], $result['ok'], array( 'view' => $id ) );
				break;

			case 'clear':
				self::clear( $id );
				self::redirect( __( 'Content cleared. It will be fetched again in a moment.', 'bristlecone-zfolio' ), true );
				break;

			case 'clear_all':
				foreach ( array_keys( Connections::all() ) as $each ) {
					self::clear( $each );
				}
				self::redirect( __( 'All content cleared. It will be fetched again in a moment.', 'bristlecone-zfolio' ), true );
				break;

			case 'mirror_base':
				$base     = isset( $_POST['mirror_base'] ) ? sanitize_title( wp_unslash( $_POST['mirror_base'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
				$base     = '' !== $base ? $base : 'docs';
				$conflict = Mirror::base() !== $base ? Mirror::conflict( $base ) : '';

				if ( '' !== $conflict ) {
					/* translators: 1: address, such as /docs/, 2: what uses it, such as the page “Docs”. */
					self::redirect( sprintf( __( 'The mirror address wasn’t changed: %1$s is already used by %2$s. Choose another address.', 'bristlecone-zfolio' ), '/' . $base . '/', $conflict ), false );
				}

				update_option( Mirror::BASE_OPTION, $base, true );
				Mirror::request_flush();
				self::redirect( __( 'Mirror address saved.', 'bristlecone-zfolio' ), true );
				break;

			case 'use_header':
				$problem = '' !== $id && Site::id() === $id ? Navigation::use_in_header() : __( 'Nothing to do.', 'bristlecone-zfolio' );
				self::redirect( '' === $problem ? __( 'The theme’s header now shows the zFolio menu.', 'bristlecone-zfolio' ) : $problem, '' === $problem, array( 'edit' => $id ) );
				break;

			case 'delete':
				if ( ! empty( Connections::get( $id )['mirror'] ) ) {
					// The last mirrored connection takes the mirror's addresses with it.
					Mirror::request_flush();
				}
				Cache::purge_connection( $id );
				Mirror::remove( $id );
				Store::clear( $id );
				Cron::unschedule( $id );
				Connections::delete( $id );
				// Forget its root addresses and remove its menus.
				Site::rebuild( $id );
				Navigation::sync( $id );
				self::redirect( __( 'Connection deleted.', 'bristlecone-zfolio' ), true );
				break;
		}

		self::redirect( __( 'Nothing to do.', 'bristlecone-zfolio' ), false );
	}

	/**
	 * Save the add/edit form.
	 *
	 * @param string $id Connection id, '' for new.
	 */
	private static function save( string $id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle().
		$raw_address = isset( $_POST['address'] ) ? trim( (string) wp_unslash( $_POST['address'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by Address::normalize().
		$label       = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$interval    = isset( $_POST['interval'] ) ? absint( $_POST['interval'] ) : 15;
		$takedown    = isset( $_POST['takedown'] ) ? sanitize_key( wp_unslash( $_POST['takedown'] ) ) : 'hide';
		$math        = isset( $_POST['math'] ) ? sanitize_key( wp_unslash( $_POST['math'] ) ) : 'mathml';
		$raw_secret  = isset( $_POST['webhook_secret'] ) ? trim( (string) wp_unslash( $_POST['webhook_secret'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by Signature::valid_secret().
		$remove_hook = ! empty( $_POST['webhook_remove'] );
		$test_first  = ! empty( $_POST['test_first'] );
		$mirror      = ! empty( $_POST['mirror'] );
		$mirror_slug = isset( $_POST['mirror_slug'] ) ? sanitize_title( wp_unslash( $_POST['mirror_slug'] ) ) : '';
		$site        = ! empty( $_POST['site'] );
		$site_only   = ! empty( $_POST['site_only'] );
		// phpcs:enable

		$existing   = '' !== $id ? Connections::get( $id ) : null;
		$address    = (string) ( $existing['address'] ?? '' );
		$changed    = false;
		$normalized = null;

		if ( '' !== $raw_address ) {
			$normalized = Address::normalize( $raw_address );

			if ( null === $normalized ) {
				self::redirect( __( 'That doesn’t look like a zFolio feed address. It should start with https://zfolio.zuuid.cc/feed/v1/.', 'bristlecone-zfolio' ), false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}

			$changed = $normalized !== $address;
		}

		if ( $test_first ) {
			$target = $normalized ?? $address;

			if ( '' === $target ) {
				self::redirect( __( 'Paste a feed address to test.', 'bristlecone-zfolio' ), false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}

			$result = self::test( $target );
			self::redirect( $result['message'] . ' ' . __( 'Nothing was saved.', 'bristlecone-zfolio' ), $result['ok'], array( 'edit' => '' !== $id ? $id : 'new' ) );
		}

		if ( $changed ) {
			// Check the new address before it replaces a working one: the old
			// token can't be recovered from the masked value on screen.
			$check = self::test( (string) $normalized );
			$known = '' !== $id ? (string) Connections::state( $id )['feed_id'] : '';
			$back  = array( 'edit' => '' !== $id ? $id : 'new' );

			if ( ! $check['ok'] && Response::PAUSED !== $check['outcome'] ) {
				/* translators: %s: what went wrong. */
				self::redirect( sprintf( __( 'The new address didn’t work: %s The current address is kept.', 'bristlecone-zfolio' ), $check['message'] ), false, $back );
			}

			if ( '' !== $known && '' !== $check['feed_id'] && $check['feed_id'] !== $known ) {
				self::redirect( __( 'The new address is for a different feed, so the current address is kept. To switch this connection to another feed, choose Clear Content first, or add a new connection.', 'bristlecone-zfolio' ), false, $back );
			}

			$address = (string) $normalized;
		}

		if ( '' === $address ) {
			self::redirect( __( 'A feed address is required.', 'bristlecone-zfolio' ), false, array( 'edit' => 'new' ) );
		}

		$secret         = (string) ( $existing['webhook_secret'] ?? '' );
		$secret_changed = false;

		if ( $remove_hook ) {
			$secret = '';
		} elseif ( '' !== $raw_secret ) {
			if ( ! Signature::valid_secret( $raw_secret ) ) {
				self::redirect( __( 'That doesn’t look like a zFolio webhook secret. It should start with zfwh_.', 'bristlecone-zfolio' ), false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}

			$secret_changed = $raw_secret !== $secret;
			$secret         = $raw_secret;
		}

		$new   = '' === $id;
		$state = $new ? array() : Connections::state( $id );

		if ( ! in_array( $interval, Connections::INTERVALS, true ) ) {
			$interval = 15;
		}

		$interval_note = '';

		if ( Connections::WEBHOOK_ONLY === $interval ) {
			// A different secret hasn't been proven by a signed event yet.
			$proven = ! $new && ! $secret_changed && Connections::can_use_webhook_only( array( 'webhook_secret' => $secret ), $state );

			if ( ! $proven ) {
				$interval = Connections::WEBHOOK_ONLY === (int) ( $existing['interval'] ?? 15 ) ? 15 : (int) ( $existing['interval'] ?? 15 );
				if ( '' === $secret ) {
					/* translators: %s: the Check for Updates choice used instead, such as "Every 15 minutes". */
					$interval_note = ' ' . sprintf( __( 'Check for Updates is set to “%s”, because webhooks are off for this connection.', 'bristlecone-zfolio' ), self::interval_text( $interval ) );
				} else {
					/* translators: %s: the Check for Updates choice used instead, such as "Every 15 minutes". */
					$interval_note = ' ' . sprintf( __( 'Check for Updates is set to “%s” until a webhook signed with this connection’s secret arrives. Choose Test on the endpoint in zFolio, then choose “Only when zFolio sends a webhook” again.', 'bristlecone-zfolio' ), self::interval_text( $interval ) );
				}
			}
		}

		if ( $mirror && ( empty( $existing['mirror'] ) || (string) $existing['mirror_slug'] !== $mirror_slug ) ) {
			$problem = self::mirror_problem( $id, $mirror_slug, (string) ( $state['title'] ?? '' ), empty( $existing['mirror'] ) );

			if ( '' !== $problem ) {
				self::redirect( $problem, false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}
		}

		$site_note = '';

		if ( $site && empty( $existing['site'] ) ) {
			if ( ! $mirror ) {
				self::redirect( __( 'Site mode wasn’t turned on: it needs Mirror Mode. Turn on both.', 'bristlecone-zfolio' ), false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}

			if ( ! Site::pretty_permalinks() ) {
				self::redirect( __( 'Site mode wasn’t turned on: it needs pretty permalinks. Choose any structure but Plain under Settings → Permalinks.', 'bristlecone-zfolio' ), false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}

			$other = self::site_connection_other_than( $id );

			if ( '' !== $other ) {
				/* translators: %s: connection name. */
				self::redirect( sprintf( __( 'Site mode wasn’t turned on: only one connection can be in site mode, and “%s” is.', 'bristlecone-zfolio' ), self::label( $other ) ), false, array( 'edit' => '' !== $id ? $id : 'new' ) );
			}

			if ( 'hide' === $takedown ) {
				// Hiding a paused feed would blank the whole site.
				$takedown  = 'keep';
				$site_note = ' ' . __( 'While the feed is paused, the site keeps showing its last content (you can change this). If the feed is turned off in zFolio, its pages are taken down.', 'bristlecone-zfolio' );
			}
		}

		$site = $site && $mirror;
		$id   = $new ? Connections::new_id() : $id;

		Connections::save(
			$id,
			array(
				'label'          => $label,
				'address'        => $address,
				'interval'       => $interval,
				'takedown'       => $takedown,
				'math'           => $math,
				'webhook_secret' => $secret,
				'mirror'         => $mirror,
				'mirror_slug'    => $mirror_slug,
				'site'           => $site,
				'site_only'      => $site_only,
			)
		);

		if ( ! empty( $existing['mirror'] ) !== $mirror || (string) ( $existing['mirror_slug'] ?? '' ) !== $mirror_slug ) {
			Mirror::request_flush();
			wp_schedule_single_event( time(), Mirror::HOOK, array( $id ) );
		}

		if ( $site && ! empty( $existing['site'] ) && ! empty( $existing['site_only'] ) !== $site_only ) {
			Cache::purge_site(); // The blog's pages appear or disappear.
		}

		if ( ! empty( $existing['site'] ) !== $site ) {
			// The addresses change at once; the reconcile then renames any
			// page whose address WordPress keeps for itself.
			Site::rebuild( $id );
			Navigation::sync( $id );
			Cache::purge_site();

			if ( ! wp_next_scheduled( Mirror::HOOK, array( $id ) ) ) {
				wp_schedule_single_event( time(), Mirror::HOOK, array( $id ) );
			}
		}

		if ( $changed ) {
			// A rotated address serves the same feed; keep content, recheck at once.
			Connections::update_state(
				$id,
				array(
					'etag'            => '',
					'last_error'      => '',
					'address_rotated' => 0,
				)
			);
		}

		if ( $secret_changed || '' === $secret ) {
			Connections::update_state( $id, array( 'secret_rotated' => 0 ) );
		}

		if ( $secret_changed ) {
			// Webhook-only waits for an event signed with the new secret.
			Connections::update_state(
				$id,
				array(
					'last_webhook'      => 0,
					'last_webhook_type' => '',
				)
			);
		}

		Cache::purge_connection( $id );
		Cron::schedule( $id, $new || $changed ? 5 : null );

		self::redirect( ( $new ? __( 'Connection added. Its pages will be fetched in a moment.', 'bristlecone-zfolio' ) : __( 'Connection saved.', 'bristlecone-zfolio' ) ) . $interval_note . $site_note, true );
	}

	/**
	 * Why mirror mode can't be turned on or use its address, or ''.
	 *
	 * @param string $id          Connection id, '' for new.
	 * @param string $mirror_slug Address set on the form, or ''.
	 * @param string $title       Feed title, when known.
	 * @param bool   $turning_on  Whether mirror mode is being turned on.
	 */
	private static function mirror_problem( string $id, string $mirror_slug, string $title, bool $turning_on ): string {
		$base = Mirror::base();

		if ( $turning_on && ! Mirror::active() ) {
			$conflict = Mirror::conflict( $base );

			if ( '' !== $conflict ) {
				/* translators: 1: address, such as /docs/, 2: what uses it, such as the page “Docs”. */
				return sprintf( __( 'Mirror mode wasn’t turned on: %1$s is already used by %2$s. Change the Mirror Address on the connections list first.', 'bristlecone-zfolio' ), '/' . $base . '/', $conflict );
			}
		}

		$slug = Tree::root_slug( $mirror_slug, $title );

		foreach ( Connections::all() as $other_id => $other ) {
			if ( $other_id === $id || empty( $other['mirror'] ) ) {
				continue;
			}

			if ( Tree::root_slug( (string) $other['mirror_slug'], (string) Connections::state( $other_id )['title'] ) === $slug ) {
				/* translators: %s: address, such as /docs/handbook/. */
				return sprintf( __( 'Another mirrored connection already uses %s. Choose a different Address for this one.', 'bristlecone-zfolio' ), '/' . $base . '/' . $slug . '/' );
			}
		}

		return '';
	}

	/**
	 * Delete a connection's stored pages and fetch them all again, failed
	 * pages included.
	 *
	 * @param string $id Connection id.
	 */
	private static function clear( string $id ): void {
		Store::clear( $id );
		Connections::update_state(
			$id,
			array(
				'etag'            => '',
				'revision'        => -1,
				'feed_id'         => '',
				'pending'         => true,
				'continue_at'     => 0,
				'failures'        => array(),
				'wanted_revision' => 0,
				'last_error'      => '',
			)
		);
		Cache::purge_connection( $id );
		Cron::schedule( $id, 5 );
	}

	/**
	 * Test an address without storing anything.
	 *
	 * @param string $address Address.
	 * @return array{ok:bool,outcome:string,feed_id:string,message:string}
	 */
	private static function test( string $address ): array {
		$response = ( new Client() )->manifest( $address );

		if ( Response::OK === $response->outcome ) {
			$manifest = Validator::manifest( (array) $response->data );

			if ( null === $manifest ) {
				return array(
					'ok'      => false,
					'outcome' => Response::FAILED,
					'feed_id' => '',
					'message' => __( 'zFolio answered, but the plugin can’t read the feed.', 'bristlecone-zfolio' ),
				);
			}

			return array(
				'ok'      => true,
				'outcome' => Response::OK,
				'feed_id' => $manifest['feedId'],
				/* translators: 1: feed title, 2: number of pages. */
				'message' => sprintf( _n( 'Connected to “%1$s”, %2$d page.', 'Connected to “%1$s”, %2$d pages.', count( $manifest['pages'] ), 'bristlecone-zfolio' ), $manifest['title'], count( $manifest['pages'] ) ),
			);
		}

		return array(
			'ok'      => false,
			'outcome' => $response->outcome,
			'feed_id' => '',
			'message' => match ( $response->outcome ) {
				Response::PAUSED       => __( 'The feed is paused by its owner in zFolio.', 'bristlecone-zfolio' ),
				Response::REVOKED      => __( 'The feed was turned off in zFolio.', 'bristlecone-zfolio' ),
				Response::NOT_FOUND    => __( 'zFolio doesn’t recognize this feed address.', 'bristlecone-zfolio' ),
				Response::RATE_LIMITED => __( 'zFolio asked the site to slow down. Try again in a minute.', 'bristlecone-zfolio' ),
				Response::GONE         => __( 'zFolio no longer serves this version of the feed. Update the plugin.', 'bristlecone-zfolio' ),
				/* translators: %s: short technical reason. */
				default                => sprintf( __( 'zFolio couldn’t be reached (%s).', 'bristlecone-zfolio' ), $response->message ),
			},
		);
	}

	/**
	 * Redirect back to the screen with a one-time notice.
	 *
	 * @param string               $message Notice.
	 * @param bool                 $ok      Success or error.
	 * @param array<string,string> $args    Query args.
	 */
	private static function redirect( string $message, bool $ok, array $args = array() ): never {
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'message' => $message,
				'ok'      => $ok,
			),
			60
		);
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Print and clear the one-time notice.
	 */
	private static function flash(): void {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $key );
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( ! empty( $notice['ok'] ) ? 'success' : 'error' ),
			esc_html( (string) $notice['message'] )
		);
	}

	/**
	 * Notices on every admin screen: retired or deprecated versions, and
	 * feeds that are paused or turned off.
	 */
	public static function global_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$lines = array();

		foreach ( Connections::all() as $id => $connection ) {
			$state = Connections::state( $id );
			$name  = '' !== $connection['label'] ? $connection['label'] : ( '' !== $state['title'] ? $state['title'] : $id );

			if ( (int) $state['gone_current'] > 0 || 'version retired' === $state['last_error'] ) {
				/* translators: %s: connection name. */
				$lines[] = sprintf( __( '%s: zFolio retired this version of its feed. Update zFolio Connector to keep the content current.', 'bristlecone-zfolio' ), $name );
			} elseif ( '' !== $state['sunset'] || '' !== $state['deprecation'] ) {
				/* translators: %s: connection name. */
				$lines[] = sprintf( __( '%s: zFolio will retire this version of its feed. Update zFolio Connector before then.', 'bristlecone-zfolio' ), $name );
			}

			if ( (int) $state['address_rotated'] > 0 ) {
				if ( (int) $state['address_rotated'] > time() ) {
					/* translators: 1: connection name, 2: date. */
					$lines[] = sprintf( __( '%1$s: the owner rotated the feed address in zFolio. Paste the new address before %2$s, when the old one stops working.', 'bristlecone-zfolio' ), $name, wp_date( get_option( 'date_format' ), (int) $state['address_rotated'] ) );
				} else {
					/* translators: %s: connection name. */
					$lines[] = sprintf( __( '%s: the owner rotated the feed address in zFolio. Paste the new address.', 'bristlecone-zfolio' ), $name );
				}
			}

			if ( (int) $state['secret_rotated'] > 0 && '' !== $connection['webhook_secret'] ) {
				if ( (int) $state['secret_rotated'] > time() ) {
					/* translators: 1: connection name, 2: date. */
					$lines[] = sprintf( __( '%1$s: the webhook secret was rolled in zFolio. Paste the new secret before %2$s, or webhooks will stop arriving.', 'bristlecone-zfolio' ), $name, wp_date( get_option( 'date_format' ), (int) $state['secret_rotated'] ) );
				} else {
					/* translators: %s: connection name. */
					$lines[] = sprintf( __( '%s: the webhook secret was rolled in zFolio. Paste the new secret.', 'bristlecone-zfolio' ), $name );
				}
			}

			if ( Connections::webhook_quiet( $connection, $state, time() ) ) {
				if ( (int) $state['last_webhook'] > 0 ) {
					/* translators: 1: connection name, 2: number of days. */
					$lines[] = sprintf( __( '%1$s: no webhook has arrived from zFolio in over %2$d days, and this connection checks the feed only when one does. If the feed changed in that time, check the endpoint in zFolio, or choose another Check for Updates setting.', 'bristlecone-zfolio' ), $name, Connections::QUIET_DAYS );
				} else {
					/* translators: %s: connection name. */
					$lines[] = sprintf( __( '%s: this connection checks the feed only when zFolio sends a webhook, but none has arrived yet. Check the endpoint in zFolio, or choose another Check for Updates setting.', 'bristlecone-zfolio' ), $name );
				}
			}

			if ( 'paused' === $state['status'] ) {
				/* translators: %s: connection name. */
				$lines[] = sprintf( __( '%s: the feed is paused by its owner in zFolio.', 'bristlecone-zfolio' ), $name );
			} elseif ( 'revoked' === $state['status'] ) {
				/* translators: %s: connection name. */
				$lines[] = sprintf( __( '%s: the feed was turned off in zFolio.', 'bristlecone-zfolio' ), $name );
			}
		}

		if ( ! $lines ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'zFolio Connector', 'bristlecone-zfolio' ) . '</strong></p><ul style="list-style:disc;padding-left:2em">';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open zFolio settings', 'bristlecone-zfolio' ) . '</a></p></div>';
	}

	/**
	 * Status for people.
	 *
	 * @param array<string,mixed> $state State.
	 */
	private static function status_text( array $state ): string {
		$text = match ( $state['status'] ) {
			'active'  => __( 'Connected', 'bristlecone-zfolio' ),
			'paused'  => __( 'Paused in zFolio', 'bristlecone-zfolio' ),
			'revoked' => __( 'Turned off in zFolio', 'bristlecone-zfolio' ),
			default   => __( 'Waiting for the first update', 'bristlecone-zfolio' ),
		};

		if ( ! empty( $state['pending'] ) ) {
			$text .= ' — ' . __( 'still fetching pages', 'bristlecone-zfolio' );
		}

		if ( '' !== (string) $state['last_error'] ) {
			/* translators: %s: short technical reason. */
			$text .= ' — ' . sprintf( __( 'last problem: %s', 'bristlecone-zfolio' ), (string) $state['last_error'] );
		}

		return $text;
	}

	/**
	 * A Check for Updates choice for people.
	 *
	 * @param int $minutes Interval in minutes; 0 for webhook-only.
	 */
	private static function interval_text( int $minutes ): string {
		return match ( $minutes ) {
			Connections::WEBHOOK_ONLY => __( 'Only when zFolio sends a webhook', 'bristlecone-zfolio' ),
			Connections::DAILY        => __( 'Daily', 'bristlecone-zfolio' ),
			Connections::WEEKLY       => __( 'Weekly', 'bristlecone-zfolio' ),
			/* translators: %d: minutes. */
			default => sprintf( _n( 'Every %d minute', 'Every %d minutes', $minutes, 'bristlecone-zfolio' ), $minutes ),
		};
	}

	/**
	 * "5 minutes ago (November 22, 2026 10:03 am)", or "Never".
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function when_exactly( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'bristlecone-zfolio' );
		}

		/* translators: 1: human time difference, 2: date and time. */
		return sprintf( __( '%1$s ago (%2$s)', 'bristlecone-zfolio' ), human_time_diff( $timestamp ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) );
	}

	/**
	 * "5 minutes ago", or "Never".
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function when( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'bristlecone-zfolio' );
		}

		/* translators: %s: human time difference. */
		return sprintf( __( '%s ago', 'bristlecone-zfolio' ), human_time_diff( $timestamp ) );
	}
}
