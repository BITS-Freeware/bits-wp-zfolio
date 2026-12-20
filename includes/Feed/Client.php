<?php
/**
 * HTTP client for the zFolio feed.
 *
 * @package BristleconeZfolio
 */

declare(strict_types=1);

namespace Bristlecone\Zfolio\Feed;

/**
 * Reads the feed from the WordPress server with wp_safe_remote_get().
 */
class Client {

	/**
	 * The contract's cap on a manifest, in bytes.
	 */
	public const MAX_MANIFEST = 4 * MB_IN_BYTES;

	/**
	 * The contract's cap on a page, in bytes: a feed's pages share 50 MB, so
	 * one page can be that large.
	 */
	public const MAX_PAGE = 50 * MB_IN_BYTES;

	/**
	 * Fetch the manifest.
	 *
	 * @param string $address Normalized feed address.
	 * @param string $etag    ETag from the last complete sync, or ''.
	 */
	public function manifest( string $address, string $etag = '' ): Response {
		return $this->get( $address, $etag, self::MAX_MANIFEST );
	}

	/**
	 * Fetch one page by id.
	 *
	 * @param string $address Normalized feed address.
	 * @param string $page_id Page id.
	 */
	public function page( string $address, string $page_id ): Response {
		return $this->get( Address::page( $address, $page_id ), '', self::MAX_PAGE );
	}

	/**
	 * The User-Agent the contract asks for.
	 */
	public static function user_agent(): string {
		return 'bristlecone-zfolio/' . BRISTLECONE_ZFOLIO_VERSION . ' WordPress/' . get_bloginfo( 'version' );
	}

	/**
	 * One GET.
	 *
	 * @param string $url       Address.
	 * @param string $etag      ETag to send in If-None-Match.
	 * @param int    $max_bytes Largest body the contract allows.
	 */
	protected function get( string $url, string $etag, int $max_bytes ): Response {
		$headers = array( 'Accept' => 'application/json' );

		if ( '' !== $etag ) {
			$headers['If-None-Match'] = $etag;
		}

		$result = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 0,
				'user-agent'          => self::user_agent(),
				'headers'             => $headers,
				// One byte over the cap tells a body that is too large from one that fits.
				'limit_response_size' => $max_bytes + 1,
			)
		);

		if ( is_wp_error( $result ) ) {
			// The error text can echo the URL, and the URL is a credential.
			return Response::from_parts( 0, array(), '', 'network error (' . $result->get_error_code() . ')' );
		}

		$raw_headers = wp_remote_retrieve_headers( $result );
		$headers_out = array();

		foreach ( array( 'etag', 'retry-after', 'deprecation', 'sunset' ) as $name ) {
			$value = $raw_headers[ $name ] ?? '';

			if ( is_array( $value ) ) {
				$value = (string) reset( $value );
			}

			$headers_out[ $name ] = (string) $value;
		}

		$status = (int) wp_remote_retrieve_response_code( $result );
		$body   = (string) wp_remote_retrieve_body( $result );

		if ( strlen( $body ) > $max_bytes ) {
			return Response::too_large( $status );
		}

		return Response::from_parts(
			$status,
			$headers_out,
			$body
		);
	}
}
