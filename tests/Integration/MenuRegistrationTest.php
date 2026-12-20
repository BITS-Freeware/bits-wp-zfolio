<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Admin\SettingsPage;

// phpcs:disable

/**
 * The shared Bristlecone menu. Every Bristlecone plugin keeps the same guard:
 * whichever loads first creates the parent; the others attach to it.
 */
final class MenuRegistrationTest extends TestCase {

	/**
	 * SHA-256 of the bold B icon's SVG, the same in every Bristlecone plugin.
	 */
	private const ICON_SHA256 = '29be449f36db2b960e836b24c0c12a450e4d381b8812386be6d9ee1599c17635';

	/**
	 * This plugin's admin_menu priority. Admin Styles uses 9, Markdown 10.
	 */
	private const PRIORITY = 11;

	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$GLOBALS['menu']             = array();
		$GLOBALS['submenu']          = array();
		$GLOBALS['admin_page_hooks'] = array();
		$GLOBALS['_registered_pages'] = array();
		$GLOBALS['_parent_pages']     = array();

		$this->as_admin();
	}

	public function test_hooks_admin_menu_at_its_priority(): void {
		SettingsPage::register();

		$this->assertSame( self::PRIORITY, has_action( 'admin_menu', array( SettingsPage::class, 'register_menu' ) ) );
	}

	public function test_creates_the_parent_once_and_removes_the_duplicate_item(): void {
		SettingsPage::register_menu();

		$parents = array_values( array_filter( $GLOBALS['menu'], static fn ( $item ) => 'bristlecone' === $item[2] ) );

		$this->assertCount( 1, $parents );
		$this->assertSame( 'Bristlecone', $parents[0][0], 'The brand name is not translated.' );
		$this->assertSame( 'manage_options', $parents[0][1] );
		$this->assertArrayHasKey( 58, $GLOBALS['menu'] );
		$this->assertSame( self::ICON_SHA256, hash( 'sha256', base64_decode( substr( $parents[0][6], strlen( 'data:image/svg+xml;base64,' ) ) ) ) );

		$slugs = array_column( $GLOBALS['submenu']['bristlecone'], 2 );
		$this->assertSame( array( 'bristlecone-zfolio' ), $slugs );
		$this->assertSame( 'manage_options', $GLOBALS['submenu']['bristlecone'][ array_key_first( $GLOBALS['submenu']['bristlecone'] ) ][1] );
	}

	public function test_attaches_to_a_parent_another_plugin_created(): void {
		add_menu_page( 'Bristlecone', 'Bristlecone', 'manage_options', 'bristlecone', '__return_null', 'dashicons-admin-generic', 58 );
		add_submenu_page( 'bristlecone', 'Other', 'Other', 'manage_options', 'bristlecone-other', '__return_null' );

		SettingsPage::register_menu();

		$this->assertCount( 1, array_filter( $GLOBALS['menu'], static fn ( $item ) => 'bristlecone' === $item[2] ) );
		$this->assertSame( array( 'bristlecone', 'bristlecone-other', 'bristlecone-zfolio' ), array_column( $GLOBALS['submenu']['bristlecone'], 2 ), 'The other plugin removes its own duplicate; this one leaves it alone.' );
	}

	public function test_the_screen_id_doesnt_depend_on_a_translation(): void {
		add_filter( 'gettext', static fn ( $translation, $text ) => 'Bristlecone' === $text ? 'Grannenkiefer' : $translation, 10, 2 );

		SettingsPage::register_menu();

		$this->assertSame( 'bristlecone_page_bristlecone-zfolio', get_plugin_page_hookname( 'bristlecone-zfolio', 'bristlecone' ) );
	}
}
