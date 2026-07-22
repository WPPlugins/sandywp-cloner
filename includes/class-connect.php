<?php
/**
 * "Connect to SandyWP" the OAuth 2.0 authorization-code + PKCE (S256) flow that connects this
 * site to a SandyWP account without pasting a token. Generates the PKCE pair + state, redirects the
 * admin to the Main consent page, and on the callback exchanges the code (server-to-server) for a
 * scoped API token which is stored like a pasted one. Contract: docs/cloner-oauth.md (Main is the
 * source of truth).
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Connect {

	/**
	 * The fixed public client id agreed with Main.
	 */
	const CLIENT_ID = 'sandywp-cloner';

	/**
	 * Admin query arg that marks the OAuth callback landing on our admin page.
	 */
	const CALLBACK_ARG = 'sandywp_connect';

	/**
	 * Transient holding the in-flight PKCE verifier + state, tied to the initiating admin user so a
	 * different user's browser can't complete someone else's connect. Short-lived (10 min).
	 */
	const FLOW_TTL = 600;

	/**
	 * @var Settings
	 */
	private $settings;

	/**
	 * @param Settings $settings Connection settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register the admin-page callback handler. The connect + disconnect actions themselves run as
	 * AJAX (see Ajax_Controller); this only handles the redirect back from Main.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'maybe_handle_callback' ) );
	}

	/**
	 * The URL of our own admin page, used as the OAuth redirect_uri (with the callback arg). Must be
	 * a wp-admin admin.php?page=sandywp-cloner URL so Main's redirect_uri validation accepts it.
	 *
	 * @return string
	 */
	public function redirect_uri() {
		return add_query_arg(
			array(
				'page'             => Admin_Page::SLUG,
				self::CALLBACK_ARG => 'callback',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Per-user transient key for the in-flight flow.
	 *
	 * @return string
	 */
	private function flow_key() {
		return 'sandywp_cloner_oauth_' . get_current_user_id();
	}

	/**
	 * Begin a connect: mint a PKCE verifier/challenge + state, stash them, and return the absolute
	 * Main authorize URL to send the browser to.
	 *
	 * @return string Authorize URL.
	 */
	public function start_url() {
		$verifier  = $this->base64url( random_bytes( 32 ) ); // 43-char verifier (unreserved set).
		$challenge = $this->base64url( hash( 'sha256', $verifier, true ) );
		$state     = $this->base64url( random_bytes( 16 ) );

		set_transient(
			$this->flow_key(),
			array(
				'verifier' => $verifier,
				'state'    => $state,
			),
			self::FLOW_TTL
		);

		return add_query_arg(
			array(
				'client_id'             => self::CLIENT_ID,
				'redirect_uri'          => rawurlencode( $this->redirect_uri() ),
				'state'                 => rawurlencode( $state ),
				'code_challenge'        => rawurlencode( $challenge ),
				'code_challenge_method' => 'S256',
				'site_url'              => rawurlencode( home_url() ),
			),
			$this->settings->base_url() . '/connect/authorize'
		);
	}

	/**
	 * Handle the redirect back from Main on our admin page: validate state, exchange the code for a
	 * scoped token (server-to-server), store it + the account email, and redirect to a clean URL
	 * with a status flag the page can surface.
	 */
	public function maybe_handle_callback() {
		if ( ! is_admin() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state is the CSRF token here, verified below; this is a top-level redirect, not a form POST.
		if ( ! isset( $_GET['page'] ) || Admin_Page::SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		if ( ! isset( $_GET[ self::CALLBACK_ARG ] ) || 'callback' !== sanitize_key( wp_unslash( $_GET[ self::CALLBACK_ARG ] ) ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$flow = get_transient( $this->flow_key() );
		delete_transient( $this->flow_key() ); // single-use regardless of outcome.

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state check below.
		$returned_state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state check below.
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state check below.
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';

		// State must match what we stashed, or this isn't our flow (CSRF / stale link).
		if ( ! is_array( $flow ) || empty( $flow['state'] ) || ! hash_equals( (string) $flow['state'], $returned_state ) ) {
			$this->finish( 'state' );
		}

		if ( '' !== $error ) {
			$this->finish( 'denied' === $error || 'access_denied' === $error ? 'denied' : 'error' );
		}

		if ( '' === $code ) {
			$this->finish( 'error' );
		}

		$result = $this->exchange( $code, (string) $flow['verifier'] );
		if ( is_wp_error( $result ) ) {
			$this->finish( 'error', $result->get_error_message() );
		}

		// Persist the scoped token + account email (base URL unchanged keep the resolved default).
		$this->settings->save( $this->settings->base_url(), $result['access_token'] );
		$this->settings->set_account_email( isset( $result['account_email'] ) ? $result['account_email'] : '' );
		Preflight::forget(); // sizes may be stale from a previous connection.

		$this->finish( 'connected' );
	}

	/**
	 * Exchange an authorization code + PKCE verifier for a scoped token via the Main token endpoint.
	 * JSON body (so it's exempt from Main's form-only CSRF origin check).
	 *
	 * @param string $code     Authorization code.
	 * @param string $verifier PKCE code_verifier.
	 * @return array|\WP_Error { access_token, account_email, ... } or an error.
	 */
	private function exchange( $code, $verifier ) {
		$response = wp_remote_post(
			$this->settings->base_url() . '/api/connect/token',
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'grant_type'    => 'authorization_code',
						'code'          => $code,
						'client_id'     => self::CLIENT_ID,
						'redirect_uri'  => $this->redirect_uri(),
						'code_verifier' => $verifier,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$code_status = (int) wp_remote_retrieve_response_code( $response );
		if ( $code_status < 200 || $code_status >= 300 || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$message = is_array( $body ) && isset( $body['error']['message'] )
				? $body['error']['message']
				: __( 'SandyWP rejected the connection. Please try again.', 'sandywp-cloner' );
			return new \WP_Error( 'sandywp_exchange_failed', $message );
		}
		return $body;
	}

	/**
	 * Redirect to the clean admin page with a status flag (and optional message) for the UI, then
	 * exit. Called at every terminal branch of the callback.
	 *
	 * @param string $status  One of connected|denied|state|error.
	 * @param string $message Optional detail (error text).
	 */
	private function finish( $status, $message = '' ) {
		$args = array(
			'page'                 => Admin_Page::SLUG,
			'sandywp_connect_done' => $status,
		);
		if ( '' !== $message ) {
			$args['sandywp_connect_msg'] = rawurlencode( $message );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * URL-safe base64 without padding (RFC 7636 unreserved set).
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private function base64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE base64url encoding (RFC 7636), not obfuscation; no code is decoded or executed.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
