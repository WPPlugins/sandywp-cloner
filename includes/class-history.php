<?php
/**
 * Recent-clones history: the last few completed clones (date, sandbox URL, size), stored in a WP
 * option so their URLs survive dismissing the success screen and page reloads. The one-time magic
 * login link is deliberately NOT stored (it's single-use); "Open" just links to the sandbox URL.
 *
 * @package SandyWP\Cloner
 */

namespace SandyWP\Cloner;

defined( 'ABSPATH' ) || exit;

class History {

	const OPTION = 'sandywp_cloner_history';
	const MAX    = 10;

	/**
	 * Record a completed clone. De-dupes on sandbox URL (a re-poll of the same clone won't add a
	 * second row) and keeps only the most recent MAX entries.
	 *
	 * @param string $site_url Sandbox public URL.
	 * @param int    $bytes    Clone size in bytes (0 if unknown).
	 */
	public static function record( $site_url, $bytes = 0 ) {
		$site_url = esc_url_raw( (string) $site_url );
		if ( '' === $site_url ) {
			return;
		}
		$entries = self::all();

		// Drop any existing entry for this URL so a re-record moves it to the top instead of duping.
		$entries = array_values(
			array_filter(
				$entries,
				static function ( $entry ) use ( $site_url ) {
					return isset( $entry['url'] ) && $entry['url'] !== $site_url;
				}
			)
		);

		array_unshift(
			$entries,
			array(
				'url'   => $site_url,
				'bytes' => max( 0, (int) $bytes ),
				'date'  => time(),
			)
		);

		if ( count( $entries ) > self::MAX ) {
			$entries = array_slice( $entries, 0, self::MAX );
		}
		update_option( self::OPTION, $entries, false );
	}

	/**
	 * @return array<int,array{url:string,bytes:int,date:int}> Newest first.
	 */
	public static function all() {
		$entries = get_option( self::OPTION, array() );
		return is_array( $entries ) ? $entries : array();
	}
}
