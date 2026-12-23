<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Admin\SettingsPage;
use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Mirror\Mirror;
use Bristlecone\Zfolio\Store;
use Bristlecone\Zfolio\Sync;

// phpcs:disable

/**
 * The settings screen's actions.
 */
final class SettingsPageTest extends TestCase {

	/**
	 * Post an action as an administrator.
	 *
	 * @param string              $action Action.
	 * @param string              $id     Connection id, or ''.
	 * @param array<string,mixed> $fields Other fields.
	 * @return array{location:string,ok:bool,message:string}
	 */
	private function post( string $action, string $id, array $fields = array() ): array {
		$user = $this->as_admin();

		$_POST = $fields + array(
			'do'         => $action,
			'connection' => $id,
			'_wpnonce'   => wp_create_nonce( 'bristlecone_zfolio_' . $action . '_' . $id ),
		);
		$_REQUEST = $_POST;

		try {
			SettingsPage::handle();
			$this->fail( 'The action should redirect.' );
		} catch ( Redirected $redirect ) {
			$notice = get_transient( 'bristlecone_zfolio_notice_' . $user );

			return array(
				'location' => $redirect->location,
				'ok'       => (bool) $notice['ok'],
				'message'  => (string) $notice['message'],
			);
		}
	}

	/**
	 * A connection's saved settings as the edit form would post them.
	 *
	 * @param string              $id      Connection id.
	 * @param array<string,mixed> $changes Changed fields.
	 * @return array<string,mixed>
	 */
	private function form( string $id, array $changes ): array {
		$connection = Connections::get( $id );

		return $changes + array(
			'label'       => $connection['label'],
			'interval'    => (string) $connection['interval'],
			'takedown'    => $connection['takedown'],
			'math'        => $connection['math'],
			'mirror_slug' => $connection['mirror_slug'],
		) + ( $connection['mirror'] ? array( 'mirror' => '1' ) : array() ) + ( $connection['site'] ? array( 'site' => '1' ) : array() ) + ( $connection['site_only'] ? array( 'site_only' => '1' ) : array() );
	}

	public function test_show_only_zfolio_pages_is_saved(): void {
		$id = $this->connection( array( 'mirror' => true, 'site' => true, 'takedown' => 'keep' ) );
		$this->assertTrue( Connections::get( $id )['site_only'], 'On by default.' );

		$form = $this->form( $id, array() );
		unset( $form['site_only'] );
		$result = $this->post( 'save', $id, $form );

		$this->assertTrue( $result['ok'] );
		$this->assertFalse( Connections::get( $id )['site_only'] );

		$this->post( 'save', $id, $this->form( $id, array( 'site_only' => '1' ) ) );
		$this->assertTrue( Connections::get( $id )['site_only'] );
	}

	public function test_site_mode_needs_mirror_mode(): void {
		$id     = $this->connection();
		$result = $this->post( 'save', $id, $this->form( $id, array( 'site' => '1' ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'needs Mirror Mode', $result['message'] );
		$this->assertFalse( Connections::get( $id )['site'] );
	}

	public function test_only_one_connection_is_in_site_mode(): void {
		$first  = $this->connection( array( 'mirror' => true, 'site' => true, 'label' => 'Handbook' ) );
		$second = $this->connection( array( 'mirror' => true, 'mirror_slug' => 'other' ) );

		$result = $this->post( 'save', $second, $this->form( $second, array( 'site' => '1' ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( '“Handbook” is', $result['message'] );
		$this->assertFalse( Connections::get( $second )['site'] );
		$this->assertTrue( Connections::get( $first )['site'] );
	}

	public function test_site_mode_keeps_a_paused_feed_showing(): void {
		$id     = $this->connection( array( 'mirror' => true ) );
		$result = $this->post( 'save', $id, $this->form( $id, array( 'site' => '1', 'takedown' => 'hide' ) ) );

		$this->assertTrue( $result['ok'] );
		$this->assertStringContainsString( 'keeps showing its last content', $result['message'] );
		$this->assertTrue( Connections::get( $id )['site'] );
		$this->assertSame( 'keep', Connections::get( $id )['takedown'] );
		$this->assertNotFalse( wp_next_scheduled( Mirror::HOOK, array( $id ) ) );

		// Once on, the choice is the admin's.
		$this->post( 'save', $id, $this->form( $id, array( 'takedown' => 'hide' ) ) );
		$this->assertSame( 'hide', Connections::get( $id )['takedown'] );
	}

	public function test_site_mode_needs_pretty_permalinks(): void {
		update_option( 'permalink_structure', '' );
		$id     = $this->connection( array( 'mirror' => true ) );
		$result = $this->post( 'save', $id, $this->form( $id, array( 'site' => '1' ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'pretty permalinks', $result['message'] );
	}

	public function test_turning_mirror_mode_off_turns_site_mode_off(): void {
		$id   = $this->connection( array( 'mirror' => true, 'site' => true ) );
		$form = $this->form( $id, array() );
		unset( $form['mirror'] );

		$this->post( 'save', $id, $form );

		$this->assertFalse( Connections::get( $id )['site'] );
	}

	public function test_clear_content_gives_failed_pages_fresh_tries(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->fail_page( $a['id'], 404 );
		( new Sync() )->run( $id );
		$this->assertNotSame( array(), Connections::state( $id )['failures'] );

		$result = $this->post( 'clear', $id );
		$state  = Connections::state( $id );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( array(), $state['failures'] );
		$this->assertSame( -1, $state['revision'] );
		$this->assertTrue( $state['pending'] );
	}

	public function test_clear_all_gives_every_connection_fresh_tries(): void {
		$one = $this->connection();
		$two = $this->connection();
		Connections::update_state( $one, array( 'failures' => array( self::pid( 'a' ) => array( 'count' => 3 ) ) ) );
		Connections::update_state( $two, array( 'failures' => array( self::pid( 'b' ) => array( 'count' => 3 ) ) ) );

		$this->post( 'clear_all', '' );

		$this->assertSame( array(), Connections::state( $one )['failures'] );
		$this->assertSame( array(), Connections::state( $two )['failures'] );
	}

	public function test_refresh_now_keeps_a_continuation_for_a_weekly_connection(): void {
		$id = $this->connection( array( 'interval' => Connections::WEEKLY ) );
		$a  = self::page_entry( self::pid( 'a' ) );
		$b  = self::page_entry( self::pid( 'b' ) );
		$this->serve_manifest( 3, array( $a, $b ) );
		$this->serve_page( $a );
		$this->fail_page( $b['id'], 0 );

		$result = $this->post( 'refresh', $id );

		$this->assertStringContainsString( 'will be tried again', $result['message'] );
		$this->assertLessThanOrEqual( time() + Sync::CONTINUE_AFTER + 1, $this->next_sync( $id ) );
	}

	public function test_saving_keeps_a_continuation_for_a_weekly_connection(): void {
		$id = $this->connection( array( 'interval' => Connections::WEEKLY ) );
		Connections::update_state(
			$id,
			array(
				'pending'     => true,
				'continue_at' => time() + 600,
			)
		);

		$this->post( 'save', $id, $this->form( $id, array( 'label' => 'Renamed' ) ) );

		$this->assertEqualsWithDelta( time() + 600, $this->next_sync( $id ), 2 );
	}

	public function test_a_mirror_address_something_else_owns_is_refused(): void {
		wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Handbook',
				'post_name'   => 'handbook',
			)
		);

		$result = $this->post( 'mirror_base', '', array( 'mirror_base' => 'handbook' ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( '/handbook/ is already used by the page “Handbook”', $result['message'] );
		$this->assertSame( 'docs', Mirror::base() );

		$result = $this->post( 'mirror_base', '', array( 'mirror_base' => 'manuals' ) );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'manuals', Mirror::base() );
		$this->assertNotEmpty( get_option( Mirror::FLUSH ) );
	}

	public function test_turning_mirror_mode_on_checks_the_address(): void {
		wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Docs',
				'post_name'   => 'docs',
			)
		);
		$id = $this->connection();

		$result = $this->post( 'save', $id, $this->form( $id, array( 'mirror' => '1' ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'Mirror mode wasn’t turned on: /docs/ is already used by the page “Docs”', $result['message'] );
		$this->assertFalse( Connections::get( $id )['mirror'] );
	}

	public function test_two_mirrored_connections_cant_share_an_address(): void {
		$this->connection(
			array(
				'mirror'      => true,
				'mirror_slug' => 'handbook',
			)
		);
		$id = $this->connection();

		$result = $this->post( 'save', $id, $this->form( $id, array( 'mirror' => '1', 'mirror_slug' => 'handbook' ) ) );

		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'Another mirrored connection already uses /docs/handbook/', $result['message'] );

		$result = $this->post( 'save', $id, $this->form( $id, array( 'mirror' => '1', 'mirror_slug' => 'guide' ) ) );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertTrue( Connections::get( $id )['mirror'] );
	}

	public function test_other_settings_still_save_beside_an_address_clash_from_before(): void {
		$this->connection(
			array(
				'mirror'      => true,
				'mirror_slug' => 'handbook',
			)
		);
		$id = $this->connection(
			array(
				'mirror'      => true,
				'mirror_slug' => 'handbook',
			)
		);

		$result = $this->post( 'save', $id, $this->form( $id, array( 'label' => 'Renamed' ) ) );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 'Renamed', Connections::get( $id )['label'] );
	}

	public function test_deleting_the_last_mirrored_connection_removes_its_addresses(): void {
		$id = $this->connection( array( 'mirror' => true ) );
		delete_option( Mirror::FLUSH );

		$this->post( 'delete', $id );

		$this->assertNull( Connections::get( $id ) );
		$this->assertNotEmpty( get_option( Mirror::FLUSH ) );
		$this->assertSame( 0, Store::count( $id ) );
	}

	public function test_actions_need_the_capability_and_the_nonce(): void {
		$id = $this->connection();
		$this->as_role( 'editor' );

		$_POST    = array(
			'do'         => 'clear',
			'connection' => $id,
		);
		$_REQUEST = $_POST;

		add_filter( 'wp_die_handler', static fn () => static function ( $message ) {
			throw new \RuntimeException( 'died' );
		} );

		$this->expectExceptionMessage( 'died' );
		SettingsPage::handle();
	}
}
