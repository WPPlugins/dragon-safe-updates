<?php
/**
 * Mints and reads WordPress core's own "scrape key" fatal-error proof.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A probe request carries a scrape key/nonce pair as `wp_scrape_key`/
 * `wp_scrape_nonce` query args. Core itself (`wp-includes/load.php::
 * wp_start_scraping_edited_file_errors()`) reads them, checks the nonce
 * against the transient this class sets, and - on a match - appends
 * `###### wp_scraping_result_start:KEY ######` + a JSON payload (`true`, or
 * the fatal `error_get_last()` array) + `###### wp_scraping_result_end:KEY
 * ######` to whatever the page already output. That is the only way to tell
 * "PHP answered and nothing fatal happened" apart from "a cache answered" or
 * "PHP fataled".
 *
 * The transient name is core's, not this plugin's: `scrape_key_{key}`, no
 * `dragonsafeupdates_` prefix, because core reads that exact name.
 */
class Scrape_Key {

	/**
	 * Mint a fresh scrape key/nonce pair and register it with core.
	 *
	 * @param int $ttl Transient lifetime in seconds.
	 * @return array{key:string,nonce:string}
	 */
	public static function mint( int $ttl = 60 ): array {
		$key   = bin2hex( random_bytes( 16 ) );
		$nonce = bin2hex( random_bytes( 16 ) );

		set_transient( 'scrape_key_' . $key, $nonce, $ttl );

		return array(
			'key'   => $key,
			'nonce' => $nonce,
		);
	}

	/**
	 * The exact marker core prints before the JSON payload.
	 *
	 * @param string $key Scrape key.
	 * @return string
	 */
	public static function start_marker( string $key ): string {
		return "###### wp_scraping_result_start:$key ######";
	}

	/**
	 * The exact marker core prints after the JSON payload.
	 *
	 * @param string $key Scrape key.
	 * @return string
	 */
	public static function end_marker( string $key ): string {
		return "###### wp_scraping_result_end:$key ######";
	}
}
