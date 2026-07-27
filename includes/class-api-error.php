<?php
/**
 * Thrown by Api_Client::send() for a non-retryable HTTP error. Carries the SandyWP API's own
 * machine-readable error code (from `{ "error": { "code", "message" } }`) alongside the exception
 * message, so a catcher that wants to key off the failure kind (not just pattern-match the human
 * text) can do so without re-parsing the response body.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class Api_Error extends \RuntimeException {

	/**
	 * Machine-readable error code from the API response (e.g. "storage_limit_reached"), or ''
	 * when the response had no parseable `error.code`.
	 *
	 * @var string
	 */
	public $code;

	/**
	 * @param string $message Exception message: SandyWP's own `error.message`, or the
	 *                        "<step> returned HTTP <code>" fallback.
	 * @param string $code    SandyWP's `error.code`, if the body carried one.
	 */
	public function __construct( $message, $code = '' ) {
		parent::__construct( $message );
		$this->code = $code;
	}
}
