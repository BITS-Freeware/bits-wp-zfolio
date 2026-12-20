<?php
declare(strict_types=1);

namespace Bristlecone\Zfolio\Tests\Integration;

use Bristlecone\Zfolio\Connections;
use Bristlecone\Zfolio\Cron;

// phpcs:disable

/**
 * The webhook endpoint.
 */
final class ReceiverTest extends TestCase {

	private function deliver( string $id, array $event, string $secret = self::SECRET ): \WP_REST_Response {
		$body = (string) wp_json_encode(
			$event + array(
				'apiVersion' => 1,
				'id'         => 'evt_' . substr( str_repeat( md5( (string) wp_rand() ), 2 ), 0, 22 ),
				'feedId'     => self::FEED_ID,
				'createdAt'  => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
			)
		);
		$t    = time();

		$request = new \WP_REST_Request( 'POST', '/bristlecone-zfolio/v1/hooks/' . $id );
		$request->set_body( $body );
		$request->set_header( 'zFolio-Signature', 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret ) );

		return rest_do_request( $request );
	}

	public function test_a_signed_update_records_the_revision_to_wait_for(): void {
		$id = $this->connection( array( 'webhook_secret' => self::SECRET ) );
		Connections::update_state(
			$id,
			array(
				'feed_id'  => self::FEED_ID,
				'revision' => 3,
				'status'   => 'active',
			)
		);

		$response = $this->deliver(
			$id,
			array(
				'type' => 'feed.updated',
				'data' => array(
					'revision' => 5,
					'changed'  => array(),
					'removed'  => array(),
				),
			)
		);

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 5, Connections::state( $id )['wanted_revision'] );
		$this->assertNotFalse( wp_next_scheduled( Cron::HOOK, array( $id ) ) );
		$this->assertGreaterThan( 0, Connections::state( $id )['last_webhook'] );
	}

	public function test_a_stale_update_changes_nothing(): void {
		$id = $this->connection( array( 'webhook_secret' => self::SECRET ) );
		Connections::update_state(
			$id,
			array(
				'feed_id'  => self::FEED_ID,
				'revision' => 7,
				'status'   => 'active',
			)
		);

		$this->deliver(
			$id,
			array(
				'type' => 'feed.updated',
				'data' => array( 'revision' => 6 ),
			)
		);

		$this->assertSame( 0, Connections::state( $id )['wanted_revision'] );
	}

	public function test_a_bad_signature_is_refused(): void {
		$id = $this->connection( array( 'webhook_secret' => self::SECRET ) );

		$response = $this->deliver(
			$id,
			array(
				'type' => 'feed.test',
				'data' => array(),
			),
			'zfwh_' . str_repeat( 'x', 43 )
		);

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 0, Connections::state( $id )['last_webhook'] );
	}
}
