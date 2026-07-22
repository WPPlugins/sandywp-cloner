<?php
/**
 * Stored connection settings (SandyWP URL + personal API token).
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION_BASE_URL = 'sandywp_cloner_base_url';
	const OPTION_TOKEN    = 'sandywp_cloner_api_token';

	/**
	 * The SandyWP account email the stored token belongs to, shown in the connected strip. Set when
	 * the token is verified (via OAuth connect or inline paste-validation); '' when unknown.
	 */
	const OPTION_ACCOUNT_EMAIL = 'sandywp_cloner_account_email';

	/**
	 * Default SandyWP base URL (production). Overridable via the SANDYWP_CLONER_BASE_URL constant in
	 * wp-config.php (dev/staging) the constant wins over the stored option so a dev environment
	 * can point at a local Main without changing the DB.
	 */
	const DEFAULT_BASE_URL = 'https://app.sandywp.com';

	/**
	 * @return string Configured SandyWP base URL. A defined SANDYWP_CLONER_BASE_URL constant takes
	 *                precedence (dev/staging override); otherwise the stored option, then the default.
	 */
	public function base_url() {
		if ( defined( 'SANDYWP_CLONER_BASE_URL' ) && '' !== (string) SANDYWP_CLONER_BASE_URL ) {
			return untrailingslashit( (string) SANDYWP_CLONER_BASE_URL );
		}
		return untrailingslashit( (string) get_option( self::OPTION_BASE_URL, self::DEFAULT_BASE_URL ) );
	}

	/**
	 * @return bool True when the base URL is pinned by the SANDYWP_CLONER_BASE_URL constant.
	 */
	public function base_url_is_locked() {
		return defined( 'SANDYWP_CLONER_BASE_URL' ) && '' !== (string) SANDYWP_CLONER_BASE_URL;
	}

	/**
	 * @return string Personal API token.
	 */
	public function token() {
		return (string) get_option( self::OPTION_TOKEN, '' );
	}

	/**
	 * @return bool True when a token is stored (the plugin considers itself connected).
	 */
	public function is_connected() {
		return '' !== $this->token();
	}

	/**
	 * @return string The connected SandyWP account email, or '' if unknown.
	 */
	public function account_email() {
		return (string) get_option( self::OPTION_ACCOUNT_EMAIL, '' );
	}

	/**
	 * Record the connected account email (from a verified token).
	 *
	 * @param string $email Account email, or '' to clear.
	 */
	public function set_account_email( $email ) {
		update_option( self::OPTION_ACCOUNT_EMAIL, sanitize_text_field( (string) $email ) );
	}

	/**
	 * Persist the connection settings.
	 *
	 * @param string $base_url SandyWP base URL.
	 * @param string $token    Personal API token.
	 */
	public function save( $base_url, $token ) {
		update_option( self::OPTION_BASE_URL, untrailingslashit( $base_url ) );
		update_option( self::OPTION_TOKEN, $token );
	}

	/**
	 * Forget the stored token + account email (Disconnect).
	 */
	public function disconnect() {
		delete_option( self::OPTION_TOKEN );
		delete_option( self::OPTION_ACCOUNT_EMAIL );
	}
}
