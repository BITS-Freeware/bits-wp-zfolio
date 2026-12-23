<?php
/**
 * Brings a connection's stored pages in line with its feed.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio;

use Bristlecone\Zfolio\Content\Sanitizer;
use Bristlecone\Zfolio\Feed\Client;
use Bristlecone\Zfolio\Feed\Response;
use Bristlecone\Zfolio\Feed\Validator;

/**
 * One sync: fetch the manifest (conditionally), fetch pages whose hash
 * changed, delete pages the manifest no longer lists, and purge caches.
 *
 * Large first syncs are spread over several runs: each run fetches a batch
 * and schedules the next, and the manifest ETag is saved only once every page
 * is in, so a 304 can never hide unfinished work.
 */
final class Sync {

	/**
	 * Most pages fetched per run.
	 */
	public const BATCH = 200;

	/**
	 * Seconds of page fetching per run before the rest waits.
	 */
	public const BUDGET = 20;

	/**
	 * Seconds before an unfinished sync continues.
	 */
	public const CONTINUE_AFTER = 300;

	/**
	 * Tries per page, hash, and revision before a page that fails for good
	 * (a 404, or a page the plugin can't read) waits for the feed's next
	 * revision or Refresh Now.
	 */
	public const ATTEMPTS = 3;

	/**
	 * Tries per page, hash, and revision before a page that keeps failing for
	 * a reason that usually passes (a timeout, a 5xx) waits the same way. With
	 * the backoff below, the last try comes about 10 hours after the first.
	 */
	public const TEMPORARY_ATTEMPTS = 8;

	/**
	 * Longest wait between tries of a failing page, in seconds.
	 */
	public const MAX_BACKOFF = 6 * HOUR_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Client $client Feed client.
	 */
	public function __construct( private readonly Client $client = new Client() ) {}

	/**
	 * Sync one connection.
	 *
	 * @param string $id    Connection id.
	 * @param bool   $force Ignore the stored ETag (Refresh now).
	 * @return array{ok:bool,message:string,busy?:bool,retry?:bool} busy: another sync holds the lock; retry: a failure worth retrying soon.
	 */
	public function run( string $id, bool $force = false ): array {
		$connection = Connections::get( $id );

		if ( null === $connection || '' === $connection['address'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'This connection has no feed address.', 'bristlecone-zfolio' ),
			);
		}

		$state = Connections::state( $id );

		if ( (int) $state['retry_until'] > time() ) {
			return array(
				'ok'      => false,
				'message' => __( 'zFolio asked the site to wait before the next request. Try again in a minute.', 'bristlecone-zfolio' ),
			);
		}

		if ( ! self::lock( $id ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'An update is already running for this connection.', 'bristlecone-zfolio' ),
				'busy'    => true,
			);
		}

		try {
			return $this->sync( $id, $connection, $state, $force );
		} finally {
			self::unlock( $id );
		}
	}

	/**
	 * The sync itself, under the lock.
	 *
	 * @param string              $id         Connection id.
	 * @param array<string,mixed> $connection Settings.
	 * @param array<string,mixed> $state      State.
	 * @param bool                $force      Ignore the ETag.
	 * @return array{ok:bool,message:string,retry?:bool}
	 */
	private function sync( string $id, array $connection, array $state, bool $force ): array {
		$etag     = ( $force || $state['pending'] ) ? '' : (string) $state['etag'];
		$response = $this->client->manifest( (string) $connection['address'], $etag );
		$now      = time();
		$common   = array(
			'last_checked' => $now,
			'deprecation'  => $response->deprecation,
			'sunset'       => $response->sunset,
		);

		switch ( $response->outcome ) {
			case Response::NOT_MODIFIED:
				Connections::update_state( $id, $common + array( 'last_error' => '' ) + self::reactivate( $id, $state ) );
				return self::unchanged( $state );

			case Response::RATE_LIMITED:
				Connections::update_state(
					$id,
					$common + array(
						'retry_until' => $now + $response->retry_after,
						'last_error'  => 'rate limited',
					)
				);
				Cron::schedule( $id, $response->retry_after );
				return array(
					'ok'      => false,
					'message' => __( 'zFolio asked the site to slow down. The next update will wait.', 'bristlecone-zfolio' ),
				);

			case Response::PAUSED:
			case Response::REVOKED:
				$status = Response::PAUSED === $response->outcome ? 'paused' : 'revoked';

				if ( $status !== $state['status'] ) {
					Cache::purge_connection( $id );
				}

				Connections::update_state(
					$id,
					$common + array(
						'status'     => $status,
						'last_error' => '',
					)
				);
				return array(
					'ok'      => false,
					'message' => 'paused' === $status
						? __( 'The feed is paused by its owner in zFolio.', 'bristlecone-zfolio' )
						: __( 'The feed was turned off in zFolio.', 'bristlecone-zfolio' ),
				);

			case Response::GONE:
				Connections::update_state(
					$id,
					$common + array(
						'gone_current' => $response->current,
						'last_error'   => 'version retired',
					)
				);
				return array(
					'ok'      => false,
					'message' => __( 'zFolio no longer serves this version of the feed. Update the plugin.', 'bristlecone-zfolio' ),
				);

			case Response::NOT_FOUND:
				// Never take content down on a polling 404 alone.
				Connections::update_state( $id, $common + array( 'last_error' => 'not found' ) );
				return array(
					'ok'      => false,
					'message' => __( 'zFolio doesn’t recognize this feed address. If the owner rotated it, paste the new address.', 'bristlecone-zfolio' ),
				);

			case Response::OK:
				break;

			default:
				Connections::update_state( $id, $common + array( 'last_error' => $response->message ) );
				return array(
					'ok'      => false,
					'message' => __( 'zFolio couldn’t be reached. The site keeps showing what it has.', 'bristlecone-zfolio' ),
					'retry'   => true,
				);
		}

		$manifest = Validator::manifest( (array) $response->data );

		if ( null === $manifest ) {
			Connections::update_state( $id, $common + array( 'last_error' => 'invalid manifest' ) );
			return array(
				'ok'      => false,
				'message' => __( 'zFolio sent a feed the plugin can’t read. The site keeps showing what it has.', 'bristlecone-zfolio' ),
				'retry'   => true,
			);
		}

		if ( '' !== $state['feed_id'] && $manifest['feedId'] !== $state['feed_id'] ) {
			Connections::update_state( $id, $common + array( 'last_error' => 'different feed' ) );
			return array(
				'ok'      => false,
				'message' => __( 'This address now points at a different feed. Clear the connection’s content before using it.', 'bristlecone-zfolio' ),
			);
		}

		if ( Plan::is_stale( $manifest['revision'], (int) $state['revision'] ) ) {
			Connections::update_state( $id, $common + array( 'last_error' => '' ) + self::reactivate( $id, $state ) );
			return self::unchanged( $state );
		}

		$stored   = Store::manifest_rows( $id );
		$plan     = Plan::make( $manifest['pages'], array_map( static fn ( array $row ): string => $row['hash'], $stored ) );
		$failures = $force ? array() : self::current_failures( (array) $state['failures'], $manifest['pages'], $manifest['revision'] );
		$renamed  = array();

		foreach ( $manifest['pages'] as $page_id => $page ) {
			if ( Store::meta_changed( $page, $stored[ $page_id ] ?? null ) ) {
				Store::upsert_meta( $id, $page );

				if ( isset( $stored[ $page_id ] ) ) {
					$renamed[] = (string) $page_id;
				}
			}
		}

		$deleted = $plan->delete ? Store::delete_except( $id, array_keys( $manifest['pages'] ), array_keys( $stored ) ) : array();

		// Pages that failed wait for their next try, and pages that failed too
		// often wait for the next revision, so the rest of the feed can settle.
		// Pages that failed before go last.
		[ $given_up, $waiting ] = self::held_back( $plan->fetch, $failures, $now );
		$queue                  = array_values( array_diff( $plan->fetch, $given_up, $waiting ) );
		usort( $queue, static fn ( string $a, string $b ): int => ( $failures[ $a ]['count'] ?? 0 ) <=> ( $failures[ $b ]['count'] ?? 0 ) );

		$fetched = array();
		$failed  = 0;
		$limited = false;
		$started = microtime( true );

		foreach ( $queue as $page_id ) {
			if ( count( $fetched ) + $failed >= self::BATCH || microtime( true ) - $started > self::BUDGET ) {
				break;
			}

			$page = $this->client->page( (string) $connection['address'], $page_id );

			if ( Response::RATE_LIMITED === $page->outcome ) {
				Connections::update_state( $id, array( 'retry_until' => time() + $page->retry_after ) );
				$limited = true;
				break;
			}

			$stored_as = $this->store_page( $id, $page, $manifest, $page_id );

			if ( self::STORED === $stored_as ) {
				$fetched[] = $page_id;
				unset( $failures[ $page_id ] );
			} else {
				++$failed;
				$failures[ $page_id ] = self::failure( $failures[ $page_id ] ?? null, (string) $manifest['pages'][ $page_id ]['hash'], $manifest['revision'], self::TEMPORARY === $stored_as, $now );
			}
		}

		[ $given_up, $waiting ] = self::held_back( $plan->fetch, $failures, $now );
		$unfinished             = array_values( array_diff( $plan->fetch, $fetched, $given_up ) );
		$ready                  = count( $unfinished ) - count( $waiting );
		$complete               = ! $unfinished;
		$changed                = array_values( array_unique( array_merge( $fetched, $renamed ) ) );
		$problem                = '';

		if ( $given_up ) {
			/* translators: %d: number of pages. */
			$problem = sprintf( _n( '%d page could not be fetched', '%d pages could not be fetched', count( $given_up ), 'bristlecone-zfolio' ), count( $given_up ) );
		} elseif ( $failed > 0 || $waiting || $limited ) {
			$problem = __( 'some pages could not be fetched yet', 'bristlecone-zfolio' );
		}

		// The contract allows one feed request every 5 minutes per connection;
		// pages that failed wait out their backoff.
		$continue_after = $ready > 0 || ! $waiting ? self::CONTINUE_AFTER : max( self::CONTINUE_AFTER, min( array_map( static fn ( string $page_id ): int => (int) $failures[ $page_id ]['next'], $waiting ) ) - $now );
		$was_down       = in_array( $state['status'], array( 'paused', 'revoked' ), true );
		$behind         = (int) $state['wanted_revision'] > $manifest['revision'];

		Connections::update_state(
			$id,
			$common + array(
				'status'       => 'active',
				'feed_id'      => $manifest['feedId'],
				'title'        => $manifest['title'],
				'kind'         => $manifest['kind'],
				'revision'     => $complete ? $manifest['revision'] : (int) $state['revision'],
				'etag'         => $complete ? $response->etag : '',
				'folders'      => $manifest['folders'],
				'home'         => $manifest['home'],
				'nav'          => $manifest['nav'],
				'pending'      => ! $complete,
				'continue_at'  => $complete ? 0 : $now + $continue_after,
				'failures'     => $failures,
				'last_changed' => ( $changed || $deleted ) ? $now : (int) $state['last_changed'],
				'last_error'   => $problem,
			)
		);

		if ( ! $behind && (int) $state['wanted_revision'] > 0 ) {
			// Reached. A webhook may have announced a newer one meanwhile.
			$reached = $manifest['revision'];
			Connections::update_state( $id, static fn ( array $stored ): array => (int) $stored['wanted_revision'] <= $reached ? array( 'wanted_revision' => 0 ) : array() );
		}

		if ( $changed || $deleted || 'active' !== $state['status'] ) {
			Cache::purge_pages( $id, array_merge( $changed, $deleted ), $was_down || 'active' !== $state['status'] );
		}

		if ( ! $complete ) {
			Cron::schedule( $id, $continue_after );
		} else {
			/**
			 * Fires when a connection's stored pages match its feed.
			 *
			 * @param string $id Connection id.
			 */
			do_action( 'bristlecone_zfolio_synced', $id );
		}

		/* translators: 1: pages updated, 2: pages removed. */
		$message = sprintf( __( 'Updated %1$d pages and removed %2$d.', 'bristlecone-zfolio' ), count( $fetched ), count( $deleted ) );

		if ( $ready > 0 ) {
			/* translators: %d: pages still to fetch. */
			$message .= ' ' . sprintf( __( '%d more will follow in a few minutes.', 'bristlecone-zfolio' ), $ready );
		}

		if ( $given_up ) {
			/* translators: %d: number of pages. */
			$message .= ' ' . sprintf( _n( '%d page could not be fetched. It will be tried again when the feed next changes, or when you choose Refresh Now.', '%d pages could not be fetched. They will be tried again when the feed next changes, or when you choose Refresh Now.', count( $given_up ), 'bristlecone-zfolio' ), count( $given_up ) );
		}

		if ( $failed > 0 || $waiting || $limited ) {
			$message .= ' ' . __( 'Some pages could not be fetched this time and will be tried again.', 'bristlecone-zfolio' );
		}

		if ( $behind ) {
			$message .= ' ' . __( 'zFolio hasn’t sent its latest change yet, so the site will check again shortly.', 'bristlecone-zfolio' );
		}

		return array(
			'ok'      => '' === $problem,
			'message' => $message,
		) + ( $behind ? array( 'retry' => true ) : array() );
	}

	/**
	 * The answer when the feed has nothing newer than what's stored. If a
	 * webhook announced a newer revision, zFolio's edge cache hasn't caught
	 * up yet, so the sync asks to be retried.
	 *
	 * @param array<string,mixed> $state State before the sync.
	 * @return array{ok:bool,message:string,retry?:bool}
	 */
	private static function unchanged( array $state ): array {
		if ( (int) $state['wanted_revision'] > (int) $state['revision'] ) {
			return array(
				'ok'      => true,
				'message' => __( 'zFolio hasn’t sent its latest change yet, so the site will check again shortly.', 'bristlecone-zfolio' ),
				'retry'   => true,
			);
		}

		return array(
			'ok'      => true,
			'message' => __( 'No changes since the last update.', 'bristlecone-zfolio' ),
		);
	}

	/**
	 * Fetch one page again now (per-page Refresh), whatever its hash.
	 *
	 * @param string $id      Connection id.
	 * @param string $page_id Page id.
	 * @return array{ok:bool,message:string}
	 */
	public function refresh_page( string $id, string $page_id ): array {
		$connection = Connections::get( $id );
		$state      = Connections::state( $id );

		if ( null === $connection || '' === $state['feed_id'] || null === Store::get( $id, $page_id ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'That page isn’t stored yet. Choose Refresh Now first.', 'bristlecone-zfolio' ),
			);
		}

		if ( (int) $state['retry_until'] > time() || ! self::lock( $id ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'An update is running or zFolio asked the site to wait. Try again in a minute.', 'bristlecone-zfolio' ),
			);
		}

		try {
			$response = $this->client->page( (string) $connection['address'], $page_id );
			$manifest = array(
				'feedId'           => (string) $state['feed_id'],
				'allowlistVersion' => Sanitizer::ALLOWLIST_VERSION,
			);

			if ( self::STORED !== $this->store_page( $id, $response, $manifest, $page_id ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'zFolio didn’t send that page. The site keeps showing what it has.', 'bristlecone-zfolio' ),
				);
			}
		} finally {
			self::unlock( $id );
		}

		$failures = (array) Connections::state( $id )['failures'];

		if ( isset( $failures[ $page_id ] ) ) {
			unset( $failures[ $page_id ] );
			Connections::update_state(
				$id,
				$failures ? array( 'failures' => $failures ) : array(
					'failures'   => array(),
					'last_error' => '',
				)
			);
		}

		Cache::purge_pages( $id, array( $page_id ) );

		return array(
			'ok'      => true,
			'message' => __( 'Page updated.', 'bristlecone-zfolio' ),
		);
	}

	/**
	 * What store_page() did: stored the page, or failed in a way that may
	 * pass (temporary) or won't (permanent).
	 */
	private const STORED    = 'stored';
	private const TEMPORARY = 'temporary';
	private const PERMANENT = 'permanent';

	/**
	 * Validate, clean, and save one page response.
	 *
	 * @param string              $id       Connection id.
	 * @param Response            $response Page response.
	 * @param array<string,mixed> $manifest feedId and allowlistVersion.
	 * @param string              $page_id  Page asked for.
	 * @return string One of STORED, TEMPORARY, or PERMANENT.
	 */
	private function store_page( string $id, Response $response, array $manifest, string $page_id ): string {
		if ( Response::OK !== $response->outcome ) {
			return $response->temporary() ? self::TEMPORARY : self::PERMANENT;
		}

		$valid = Validator::page( (array) $response->data, (string) $manifest['feedId'] );

		if ( null === $valid || $valid['id'] !== $page_id ) {
			return self::PERMANENT;
		}

		$valid['html'] = Sanitizer::clean( $valid['html'] );

		// A database error (a lost connection, a lock wait) is worth retrying.
		return Store::save_content( $id, $valid, min( (int) $manifest['allowlistVersion'], Sanitizer::ALLOWLIST_VERSION ) ) ? self::STORED : self::TEMPORARY;
	}

	/**
	 * Failures that still apply: same page, same hash, same revision. A new
	 * revision gives every failing page a fresh set of tries, as does
	 * Refresh Now (which doesn't call this).
	 *
	 * @param array<string,mixed>               $failures Stored failures.
	 * @param array<string,array<string,mixed>> $pages    Manifest pages.
	 * @param int                               $revision Manifest revision.
	 * @return array<string,array{hash:string,count:int,temporary:bool,next:int,revision:int}>
	 */
	private static function current_failures( array $failures, array $pages, int $revision ): array {
		$out = array();

		foreach ( $failures as $page_id => $failure ) {
			if ( ! is_array( $failure ) || ! isset( $pages[ $page_id ], $failure['revision'] ) ) {
				continue; // Gone from the feed, or recorded before 1.1.1 without a revision.
			}

			if ( ( $failure['hash'] ?? '' ) === $pages[ $page_id ]['hash'] && (int) $failure['revision'] === $revision ) {
				$out[ (string) $page_id ] = array(
					'hash'      => (string) $failure['hash'],
					'count'     => (int) ( $failure['count'] ?? 0 ),
					'temporary' => ! empty( $failure['temporary'] ),
					'next'      => (int) ( $failure['next'] ?? 0 ),
					'revision'  => $revision,
				);
			}
		}

		return $out;
	}

	/**
	 * Record one more failed try of a page.
	 *
	 * @param array<string,mixed>|null $before    The page's failure so far.
	 * @param string                   $hash      Its hash in the manifest.
	 * @param int                      $revision  Manifest revision.
	 * @param bool                     $temporary Whether the failure may pass.
	 * @param int                      $now       Unix time.
	 * @return array{hash:string,count:int,temporary:bool,next:int,revision:int}
	 */
	private static function failure( ?array $before, string $hash, int $revision, bool $temporary, int $now ): array {
		$count = (int) ( $before['count'] ?? 0 ) + 1;

		return array(
			'hash'      => $hash,
			'count'     => $count,
			'temporary' => $temporary,
			'next'      => $now + self::backoff( $count ),
			'revision'  => $revision,
		);
	}

	/**
	 * Seconds before the next try of a page that failed $count times: 5, 10,
	 * 20, 40 minutes and so on, up to MAX_BACKOFF.
	 *
	 * @param int $count Failed tries so far, from 1.
	 */
	public static function backoff( int $count ): int {
		return (int) min( self::MAX_BACKOFF, self::CONTINUE_AFTER * ( 2 ** max( 0, min( 16, $count - 1 ) ) ) );
	}

	/**
	 * Pages to leave out of this run: those that failed too often for this
	 * revision (given up), and those still waiting for their next try.
	 *
	 * @param list<string>                      $fetch    Pages the plan fetches.
	 * @param array<string,array<string,mixed>> $failures Current failures.
	 * @param int                               $now      Unix time.
	 * @return array{0:list<string>,1:list<string>} Given up, then waiting.
	 */
	private static function held_back( array $fetch, array $failures, int $now ): array {
		$given_up = array();
		$waiting  = array();

		foreach ( $fetch as $page_id ) {
			$failure = $failures[ $page_id ] ?? null;

			if ( null === $failure ) {
				continue;
			}

			if ( (int) $failure['count'] >= ( empty( $failure['temporary'] ) ? self::ATTEMPTS : self::TEMPORARY_ATTEMPTS ) ) {
				$given_up[] = $page_id;
			} elseif ( (int) $failure['next'] > $now ) {
				$waiting[] = $page_id;
			}
		}

		return array( $given_up, $waiting );
	}

	/**
	 * State for a feed that serves again (304, or a stale 200): reactivate a
	 * paused or revoked connection and purge what its takedown hid.
	 *
	 * @param string              $id    Connection id.
	 * @param array<string,mixed> $state State.
	 * @return array<string,string>
	 */
	private static function reactivate( string $id, array $state ): array {
		if ( ! in_array( $state['status'], array( 'paused', 'revoked' ), true ) ) {
			return array();
		}

		Cache::purge_connection( $id );

		return array( 'status' => 'active' );
	}

	/**
	 * Lock tokens this request holds, by connection.
	 *
	 * @var array<string,string>
	 */
	private static array $tokens = array();

	/**
	 * Take the per-connection lock. The insert is atomic: of two processes,
	 * only one adds the row (add_option() checks first, then inserts, so both
	 * could). A lock older than five minutes is stale and may be taken over,
	 * but only by one process: the takeover replaces the value it read, and
	 * fails if someone else got there first.
	 *
	 * @param string $id Connection id.
	 */
	private static function lock( string $id ): bool {
		global $wpdb;

		$name  = 'bristlecone_zfolio_lock_' . $id;
		$token = time() . ':' . wp_generate_password( 16, false, false );

		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock, as WP_Upgrader::create_lock() takes.

		if ( 1 === $added ) {
			wp_cache_delete( $name, 'options' );
			self::$tokens[ $id ] = $token;
			return true;
		}

		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( (int) strtok( $current, ':' ) >= time() - 300 ) {
			return false;
		}

		$taken = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- compare-and-swap on the lock row.
			$wpdb->options,
			array( 'option_value' => $token ),
			array(
				'option_name'  => $name,
				'option_value' => $current,
			)
		);
		wp_cache_delete( $name, 'options' );

		if ( 1 !== $taken ) {
			return false;
		}

		self::$tokens[ $id ] = $token;

		return true;
	}

	/**
	 * Release the lock, only if this process still holds it.
	 *
	 * @param string $id Connection id.
	 */
	private static function unlock( string $id ): void {
		global $wpdb;

		if ( ! isset( self::$tokens[ $id ] ) ) {
			return;
		}

		$name = 'bristlecone_zfolio_lock_' . $id;
		$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- release only the holder's lock row.
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => self::$tokens[ $id ],
			)
		);
		wp_cache_delete( $name, 'options' );
		unset( self::$tokens[ $id ] );
	}
}
