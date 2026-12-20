<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Cron;
use Bristlecone\Zfolio\Feed\Client;
use Bristlecone\Zfolio\Feed\Response;
use Bristlecone\Zfolio\Store;
use Bristlecone\Zfolio\Sync;
use Bristlecone\Zfolio\Webhook\Receiver;

// phpcs:disable

/**
 * Syncing a connection against a fake feed.
 */
final class SyncTest extends TestCase {

	private function sync( string $id, bool $force = false ): array {
		$this->reset_caches();

		return ( new Sync() )->run( $id, $force );
	}

	/**
	 * Let every failing page's backoff pass, as time would.
	 */
	private function let_time_pass( string $id ): void {
		$failures = (array) Connections::state( $id )['failures'];

		foreach ( $failures as &$failure ) {
			$failure['next'] = 0;
		}

		Connections::update_state( $id, array( 'failures' => $failures ) );
	}

	private function page_url( string $page_id ): string {
		return self::ADDRESS . '/pages/' . $page_id;
	}

	public function test_a_first_sync_stores_every_page_and_saves_the_etag(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$b  = self::page_entry( self::pid( 'b' ) );
		$this->serve_manifest( 3, array( $a, $b ) );
		$this->serve_page( $a );
		$this->serve_page( $b );

		$result = $this->sync( $id );
		$state  = Connections::state( $id );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 2, Store::count( $id ) );
		$this->assertSame( 3, $state['revision'] );
		$this->assertSame( '"3"', $state['etag'] );
		$this->assertFalse( $state['pending'] );
		$this->assertSame( 0, $state['continue_at'] );
	}

	public function test_a_page_that_times_out_keeps_being_retried_past_three_runs(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$b  = self::page_entry( self::pid( 'b' ) );
		$this->serve_manifest( 3, array( $a, $b ) );
		$this->serve_page( $a );
		$this->fail_page( $b['id'], 0 );

		for ( $run = 1; $run <= 4; $run++ ) {
			$result = $this->sync( $id );
			$state  = Connections::state( $id );

			$this->assertSame( $run, $this->requested( $this->page_url( $b['id'] ) ), "Run {$run} tries the page." );
			$this->assertTrue( $state['pending'], 'The sync stays unfinished while the page is retried.' );
			$this->assertSame( '', $state['etag'], 'The ETag waits for every page.' );
			$this->assertStringContainsString( 'will be tried again', $result['message'] );
			$this->assertGreaterThanOrEqual( time() + Sync::backoff( $run ) - 1, $state['continue_at'], 'The next run waits out the backoff.' );

			$this->let_time_pass( $id );
		}

		// zFolio recovers.
		$this->serve_page( $b );
		$result = $this->sync( $id );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 2, Store::count( $id ) );
		$this->assertFalse( Connections::state( $id )['pending'] );
		$this->assertSame( array(), Connections::state( $id )['failures'] );
	}

	public function test_a_failing_page_waits_for_its_backoff(): void {
		$id = $this->connection();
		$b  = self::page_entry( self::pid( 'b' ) );
		$this->serve_manifest( 3, array( $b ) );
		$this->fail_page( $b['id'], 503 );

		$this->sync( $id );
		$this->sync( $id );

		$this->assertSame( 1, $this->requested( $this->page_url( $b['id'] ) ), 'The second run is inside the backoff.' );
	}

	public function test_backoff_doubles_up_to_six_hours(): void {
		$this->assertSame( 300, Sync::backoff( 1 ) );
		$this->assertSame( 600, Sync::backoff( 2 ) );
		$this->assertSame( 4800, Sync::backoff( 5 ) );
		$this->assertSame( Sync::MAX_BACKOFF, Sync::backoff( 8 ) );
		$this->assertSame( Sync::MAX_BACKOFF, Sync::backoff( 100 ) );
	}

	public function test_temporary_failures_give_up_for_the_revision_after_the_long_series(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->fail_page( $a['id'], 500 );

		for ( $run = 1; $run <= Sync::TEMPORARY_ATTEMPTS; $run++ ) {
			$this->sync( $id );
			$this->let_time_pass( $id );
		}

		$result = $this->sync( $id );
		$state  = Connections::state( $id );

		$this->assertSame( Sync::TEMPORARY_ATTEMPTS, $this->requested( $this->page_url( $a['id'] ) ) );
		$this->assertFalse( $state['pending'], 'The rest of the feed settles.' );
		$this->assertStringContainsString( 'when the feed next changes, or when you choose Refresh Now', $result['message'] );
	}

	public function test_a_missing_page_gives_up_after_three_tries_then_comes_back_with_the_next_revision(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$b  = self::page_entry( self::pid( 'b' ) );
		$this->serve_manifest( 3, array( $a, $b ) );
		$this->serve_page( $a );
		$this->fail_page( $b['id'], 404 );

		for ( $run = 1; $run <= Sync::ATTEMPTS; $run++ ) {
			$result = $this->sync( $id );
			$this->let_time_pass( $id );
		}

		$state = Connections::state( $id );
		$this->assertFalse( $state['pending'] );
		$this->assertSame( 3, $state['revision'] );
		$this->assertStringContainsString( '1 page could not be fetched. It will be tried again when the feed next changes, or when you choose Refresh Now.', $result['message'] );

		// Same revision: given up.
		$this->sync( $id );
		$this->assertSame( Sync::ATTEMPTS, $this->requested( $this->page_url( $b['id'] ) ) );

		// A new revision that leaves the page's hash alone still retries it.
		$c = self::page_entry( self::pid( 'c' ) );
		$this->serve_manifest( 4, array( $a, $b, $c ) );
		$this->serve_page( $c );
		$this->serve_page( $b );
		$result = $this->sync( $id );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 3, Store::count( $id ) );
	}

	public function test_refresh_now_retries_pages_that_were_given_up(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->fail_page( $a['id'], 404 );

		for ( $run = 1; $run <= Sync::ATTEMPTS + 1; $run++ ) {
			$this->sync( $id );
			$this->let_time_pass( $id );
		}

		$this->assertSame( Sync::ATTEMPTS, $this->requested( $this->page_url( $a['id'] ) ) );

		$this->serve_page( $a );
		$result = $this->sync( $id, true );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 1, Store::count( $id ) );
	}

	public function test_failures_recorded_before_the_revision_was_kept_get_fresh_tries(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->serve_page( $a );

		// As 1.1.0 stored a page it had given up on.
		Connections::update_state(
			$id,
			array(
				'failures' => array(
					$a['id'] => array(
						'hash'  => $a['hash'],
						'count' => 3,
					),
				),
			)
		);

		$result = $this->sync( $id );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( 1, Store::count( $id ) );
	}

	public function test_a_page_that_isnt_readable_is_a_permanent_failure(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->feed[ $this->page_url( $a['id'] ) ] = array( 200, array(), '{"apiVersion":1,"feedId":"zfd_Q2hhbmdlTWVJbkZpeHR1MA","id":"' . $a['id'] . '"}' );

		$this->sync( $id );
		$failure = Connections::state( $id )['failures'][ $a['id'] ];

		$this->assertFalse( $failure['temporary'] );
		$this->assertSame( 3, $failure['revision'] );
	}

	public function test_answers_are_classified_as_temporary_or_permanent(): void {
		$this->assertTrue( Response::from_parts( 0, array(), '', 'timeout' )->temporary() );
		$this->assertTrue( Response::from_parts( 503, array(), '' )->temporary() );
		$this->assertTrue( Response::from_parts( 200, array(), '<html>' )->temporary() );
		$this->assertFalse( Response::from_parts( 404, array(), '' )->temporary() );
		$this->assertFalse( Response::from_parts( 403, array(), '' )->temporary() );
		$this->assertFalse( Response::too_large( 200 )->temporary() );
	}

	public function test_a_manifest_over_the_contract_cap_is_refused(): void {
		$this->feed[ self::ADDRESS ] = array( 200, array(), str_repeat( ' ', Client::MAX_MANIFEST + 1 ) );

		$response = ( new Client() )->manifest( self::ADDRESS );

		$this->assertSame( Response::FAILED, $response->outcome );
		$this->assertSame( 'response too large', $response->message );
	}

	public function test_overlong_times_and_language_are_dropped_not_fatal(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ), array( 'updatedAt' => str_repeat( '9', 40 ) ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->feed[ $this->page_url( $a['id'] ) ] = array(
			200,
			array(),
			(string) wp_json_encode(
				array(
					'apiVersion'  => 1,
					'feedId'      => self::FEED_ID,
					'id'          => $a['id'],
					'html'        => '<p>Emoji 🎉 fit.</p>',
					'hash'        => $a['hash'],
					'lang'        => 'en-' . implode( '-', array_fill( 0, 8, 'abcdefgh' ) ),
					'publishedAt' => str_repeat( '1', 33 ),
					'updatedAt'   => str_repeat( '2', 33 ),
				)
			),
		);

		$result = $this->sync( $id );
		$row    = Store::get( $id, $a['id'] );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertSame( '', $row['lang'] );
		$this->assertSame( '', $row['updated_at'] );
		$this->assertStringContainsString( '🎉', $row['html'] );
	}

	public function test_a_metadata_change_alone_purges_and_counts_as_a_change(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->serve_page( $a );
		$this->sync( $id );

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Shows a page',
				'post_content' => '[zfolio connection="' . $id . '" page="' . $a['id'] . '"]',
			)
		);
		Connections::update_state( $id, array( 'last_changed' => 1 ) );

		$purged = array();
		add_action(
			'bristlecone_zfolio_purged',
			static function ( $urls, $post_ids ) use ( &$purged ) {
				$purged = array_merge( $purged, $post_ids );
			},
			10,
			2
		);

		// Only the title and noindex change; the hash stays.
		$this->serve_manifest(
			4,
			array(
				array(
					'title'   => 'Renamed',
					'noindex' => true,
				) + $a,
			)
		);
		$this->sync( $id );

		$this->assertContains( $post_id, $purged );
		$this->assertGreaterThan( 1, Connections::state( $id )['last_changed'] );
		$this->assertSame( 'Renamed', Store::get( $id, $a['id'] )['title'] );
		$this->assertSame( '1', (string) Store::index( $id )[0]['noindex'] );
	}

	public function test_a_webhook_revision_the_manifest_hasnt_reached_is_retried(): void {
		$id = $this->connection(
			array(
				'interval'       => Connections::WEEKLY,
				'webhook_secret' => self::SECRET,
			)
		);
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->serve_page( $a );
		$this->sync( $id );

		Receiver::apply(
			$id,
			array(
				'type'     => 'feed.updated',
				'feedId'   => self::FEED_ID,
				'revision' => 4,
				'pages'    => array(),
				'what'     => '',
				'until'    => 0,
			),
			Connections::state( $id )
		);
		$this->assertSame( 4, Connections::state( $id )['wanted_revision'] );

		// zFolio's edge cache still answers 304 for revision 3.
		$this->feed[ self::ADDRESS ] = array( 304, array( 'etag' => '"3"' ), '' );
		$this->reset_caches();
		Cron::poll( $id );

		$this->assertEqualsWithDelta( time() + Cron::retry_delay( 1 ), $this->next_sync( $id ), 2, 'A weekly connection retries in minutes.' );

		// Revision 4 arrives.
		$a2 = array( 'hash' => hash( 'sha256', 'changed' ) ) + $a;
		$this->serve_manifest( 4, array( $a2 ) );
		$this->serve_page( $a2 );
		$result = $this->sync( $id );

		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertArrayNotHasKey( 'retry', $result );
		$this->assertSame( 0, Connections::state( $id )['wanted_revision'] );
		$this->assertSame( 4, Connections::state( $id )['revision'] );
	}

	public function test_a_newer_webhook_revision_isnt_lost_to_a_sync_that_finishes_meanwhile(): void {
		$id = $this->connection();
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 4, array( $a ) );
		$this->serve_page( $a );
		Connections::update_state( $id, array( 'wanted_revision' => 4 ) );

		// While this sync reads revision 4, a webhook announces revision 5.
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $id ) {
				if ( self::ADDRESS === $url ) {
					Connections::update_state( $id, array( 'wanted_revision' => 5 ) );
				}

				return $pre;
			},
			5,
			3
		);

		$this->sync( $id );

		$this->assertSame( 5, Connections::state( $id )['wanted_revision'] );
	}

	public function test_admin_scheduling_keeps_a_pending_continuation(): void {
		$id = $this->connection( array( 'interval' => Connections::WEEKLY ) );
		$a  = self::page_entry( self::pid( 'a' ) );
		$this->serve_manifest( 3, array( $a ) );
		$this->fail_page( $a['id'], 0 );
		$this->sync( $id );

		$continue_at = Connections::state( $id )['continue_at'];

		// What Refresh Now and Save do after the sync.
		Cron::schedule( $id );

		$this->assertSame( $continue_at, $this->next_sync( $id ) );
		$this->assertLessThan( time() + DAY_IN_SECONDS, $this->next_sync( $id ) );
	}

	public function test_only_one_process_takes_the_lock(): void {
		$id   = $this->connection();
		$lock = new \ReflectionMethod( Sync::class, 'lock' );

		$this->assertTrue( $lock->invoke( null, $id ) );
		$this->assertFalse( $lock->invoke( null, $id ), 'The row is there, so the insert adds nothing.' );

		// A stale lock is taken over once.
		global $wpdb;
		$wpdb->update( $wpdb->options, array( 'option_value' => ( time() - 600 ) . ':old' ), array( 'option_name' => 'bristlecone_zfolio_lock_' . $id ) );
		$this->assertTrue( $lock->invoke( null, $id ) );
		$this->assertFalse( $lock->invoke( null, $id ) );
	}

	public function test_a_state_write_keeps_what_another_process_stored(): void {
		global $wpdb;

		$id = $this->connection();
		Connections::update_state( $id, array( 'last_webhook' => 100 ) );
		Connections::state( $id ); // Cached in this request.

		// Another process stores a newer webhook time.
		$stored                 = get_option( 'bristlecone_zfolio_state_' . $id );
		$stored['last_webhook'] = 200;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $stored ) ), array( 'option_name' => 'bristlecone_zfolio_state_' . $id ) );

		Connections::update_state( $id, array( 'last_error' => 'x' ) );
		$this->reset_caches();

		$this->assertSame( 200, Connections::state( $id )['last_webhook'] );
		$this->assertSame( 'x', Connections::state( $id )['last_error'] );
	}
}
