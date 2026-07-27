<?php
/**
 * Thin HTTP client for the SandyWP API and presigned object-storage PUTs.
 *
 * Retries transient failures (5xx / 429 / network) with exponential backoff so a single
 * dropped request doesn't fail a whole clone.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Api_Client {

	const RETRIES = 4;

	/**
	 * @var string
	 */
	private $base_url;

	/**
	 * @var string
	 */
	private $token;

	/**
	 * @param string $base_url SandyWP base URL.
	 * @param string $token    Personal API token.
	 */
	public function __construct( $base_url, $token ) {
		$this->base_url = untrailingslashit( $base_url );
		$this->token    = $token;
	}

	/**
	 * Build a full API URL from a path.
	 *
	 * @param string $path Path beginning with a slash.
	 * @return string
	 */
	public function url( $path ) {
		return $this->base_url . $path;
	}

	/**
	 * Authenticated request to the SandyWP API.
	 *
	 * @param string $url  Full URL.
	 * @param array  $args wp_remote_request args.
	 * @param string $step Label for error messages.
	 * @return array WP HTTP response.
	 * @throws Api_Error|\RuntimeException On non-success after retries.
	 */
	public function request( $url, array $args, $step ) {
		$headers            = isset( $args['headers'] ) ? $args['headers'] : array();
		$headers            = array_merge( array( 'Authorization' => 'Bearer ' . $this->token ), $headers );
		$args['headers']    = $headers;
		return self::send( $url, $args, $step );
	}

	/**
	 * Unauthenticated PUT of raw bytes to a presigned object-storage URL.
	 *
	 * @param string $url  Presigned URL.
	 * @param string $body Raw bytes.
	 * @param string $step Label for error messages.
	 * @throws \RuntimeException On non-success after retries.
	 */
	public function put_presigned( $url, $body, $step ) {
		self::send(
			$url,
			array(
				'method'  => 'PUT',
				'timeout' => 300,
				'headers' => array( 'Content-Type' => 'application/octet-stream' ),
				'body'    => $body,
			),
			$step
		);
	}

	/**
	 * PUT several presigned parts concurrently (wp_remote_request() is synchronous, so it can't
	 * overlap requests). Keeping a slow uplink saturated and hiding per-request latency is the
	 * main lever on upload throughput.
	 *
	 * The PUTs run through WordPress's bundled Requests library —
	 * \WpOrg\Requests\Requests::request_multiple() which overlaps them via cURL's multi handle
	 * without any raw cURL in plugin code. Falls back to sequential put_presigned() when a parallel
	 * transport isn't available, and on any failure retries the whole batch sequentially (which
	 * carries the retry/backoff), so parallelism is a speedup, never a reliability risk.
	 *
	 * @param array  $items Each: [ 'url' => string, 'body' => string ].
	 * @param string $step  Label for error messages.
	 * @throws \RuntimeException On failure after the sequential retry.
	 */
	public function put_presigned_parallel( array $items, $step ) {
		if ( empty( $items ) ) {
			return;
		}
		// One part, or no parallel transport available: the sequential path already carries the
		// retry/backoff, so just use it.
		if ( count( $items ) === 1 || ! self::can_request_multiple() ) {
			foreach ( $items as $item ) {
				$this->put_presigned( $item['url'], $item['body'], $step );
			}
			return;
		}

		$requests = array();
		foreach ( $items as $i => $item ) {
			$requests[ $i ] = array(
				'url'     => $item['url'],
				'type'    => 'PUT',
				'data'    => $item['body'],
				'headers' => array(
					'Content-Type' => 'application/octet-stream',
					// An empty 'Expect' disables cURL's 100-continue handshake an extra
					// round-trip per PUT that would otherwise eat into the parallelism.
					'Expect'       => '',
				),
			);
		}
		$options = array(
			'timeout'          => 600,
			'connect_timeout'  => 30,
			// Presigned storage PUTs never redirect; following one would re-send the body.
			'follow_redirects' => false,
		);

		$ok = true;
		try {
			$responses = self::request_multiple( $requests, $options );
			foreach ( $responses as $response ) {
				// Transport-level failures come back as exception objects; HTTP errors as a
				// response carrying a non-2xx status code.
				if ( $response instanceof \Throwable ) {
					$ok = false;
					continue;
				}
				$code = isset( $response->status_code ) ? (int) $response->status_code : 0;
				if ( $code < 200 || $code >= 300 ) {
					$ok = false;
				}
			}
		} catch ( \Throwable $e ) {
			$ok = false;
		}

		if ( ! $ok ) {
			// A transient parallel failure: re-PUT the whole batch through the robust, retrying
			// sequential path. Re-uploading an already-stored part is idempotent (same partNumber).
			foreach ( $items as $item ) {
				$this->put_presigned( $item['url'], $item['body'], $step );
			}
		}
	}

	/**
	 * Whether WordPress's bundled Requests library can run overlapping (parallel) requests here —
	 * i.e. the cURL multi transport is present. Without it request_multiple() would run the PUTs
	 * one at a time, so we route straight to the retrying sequential path instead.
	 *
	 * @return bool
	 */
	private static function can_request_multiple() {
		return function_exists( 'curl_multi_init' )
			&& ( class_exists( '\WpOrg\Requests\Requests' ) || class_exists( 'Requests' ) );
	}

	/**
	 * Call Requests::request_multiple() against whichever class name this WordPress ships:
	 * \WpOrg\Requests\Requests on 6.2+, the legacy Requests on 5.8–6.1.
	 *
	 * @param array $requests Request specs for request_multiple().
	 * @param array $options  Global request options.
	 * @return array Responses (or exception objects) keyed as $requests.
	 */
	private static function request_multiple( array $requests, array $options ) {
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			return \WpOrg\Requests\Requests::request_multiple( $requests, $options );
		}
		return \Requests::request_multiple( $requests, $options );
	}

	/**
	 * Decode a JSON response body.
	 *
	 * @param array $response WP HTTP response.
	 * @return mixed
	 */
	public static function json( array $response ) {
		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	/**
	 * Send a request with retry/backoff on transient failures.
	 *
	 * @param string $url  Full URL.
	 * @param array  $args wp_remote_request args.
	 * @param string $step Label for error messages.
	 * @return array WP HTTP response.
	 * @throws Api_Error|\RuntimeException On non-success after retries.
	 */
	private static function send( $url, array $args, $step ) {
		$last_error = __( 'unknown error', 'sandywp-cloner' );

		for ( $attempt = 1; $attempt <= self::RETRIES; $attempt++ ) {
			$response = wp_remote_request( $url, $args );

			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( $code >= 200 && $code < 300 ) {
					return $response;
				}
				// A 409 during a clone means the import is no longer accepting this upload it
				// was cancelled/aborted (or already finalized) server-side, typically by the
				// user's own Cancel. Stop quietly rather than surfacing a scary error: an
				// in-flight upload request can race a server-side cancel and get a 409 even
				// though the cancel succeeded. Clone_Runner treats Cancelled as a clean stop.
				if ( 409 === $code ) {
					throw new Cancelled( 'canceled' );
				}
				// Other 4xx (except 429) is not retryable. Prefer SandyWP's own error body over a
				// bare status code. api_error_for() builds the message from SandyWP's own JSON error
				// body, not raw markup output; esc_html()-ing it would HTML-entity-encode punctuation
				// (e.g. turn an apostrophe into "&#039;") before it reaches admin.js, which renders it
				// as plain text via `.textContent`, never as markup. See api_error_for()'s docblock.
				if ( $code < 500 && 429 !== $code ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see comment above; message is plain text, never markup.
					throw self::api_error_for( $response, $step, $code );
				}
				$last_error = 'HTTP ' . $code;
			} else {
				$last_error = $response->get_error_message();
			}

			if ( $attempt < self::RETRIES ) {
				sleep( min( 8, (int) pow( 2, $attempt ) ) );
			}
		}

		throw new \RuntimeException(
			esc_html(
				sprintf(
					/* translators: 1: step name, 2: attempt count, 3: error detail. */
					__( '%1$s failed after %2$d attempts: %3$s', 'sandywp-cloner' ),
					$step,
					self::RETRIES,
					$last_error
				)
			)
		);
	}

	/**
	 * Build the exception for a non-retryable HTTP error. SandyWP's API responds with
	 * `{ "error": { "code": "...", "message": "..." } }` (see errorResponse() in Main); prefer
	 * that real message, and carry its code on the exception, so e.g. a storage-quota rejection
	 * reads as "Your plan allows 5GB storage..." instead of the bare "Finalize import returned
	 * HTTP 402" that told the customer nothing actionable. Falls back to the "<step> returned
	 * HTTP <code>" string when the body is missing, isn't JSON, or has no `error.message`, so a
	 * non-SandyWP failure (proxy error page, etc.) still reports something.
	 *
	 * Deliberately not esc_html()'d, unlike the plain fallback strings elsewhere in this class:
	 * this message is never echoed into markup. It flows through Status_Store's transient and
	 * the AJAX JSON response into admin.js, which renders it with `.textContent`. HTML-entity-
	 * encoding an apostrophe here (Main's messages read "You're currently using…") would show up
	 * to the user as the literal text "You&#039;re currently using…".
	 *
	 * @param array  $response WP HTTP response.
	 * @param string $step     Label for the fallback message.
	 * @param int    $code     HTTP status code.
	 * @return Api_Error
	 */
	private static function api_error_for( array $response, $step, $code ) {
		$body      = self::json( $response );
		$api_error = ( is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ) ? $body['error'] : array();
		$message   = ( isset( $api_error['message'] ) && is_string( $api_error['message'] ) && '' !== $api_error['message'] )
			? $api_error['message']
			: '';
		$api_code  = ( isset( $api_error['code'] ) && is_string( $api_error['code'] ) ) ? $api_error['code'] : '';

		if ( '' === $message ) {
			$message = sprintf(
				/* translators: 1: step name, 2: HTTP status code. */
				__( '%1$s returned HTTP %2$d', 'sandywp-cloner' ),
				$step,
				$code
			);
		}

		return new Api_Error( $message, $api_code );
	}
}
