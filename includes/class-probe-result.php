<?php
/**
 * Parses a raw HTTP API response from a scrape-key probe into a verdict-ready shape.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure response parser: everything one probe attempt tells us.
 *
 * Mirrors `WP_Automatic_Updater::has_fatal_error()`'s own reasoning - a page
 * proved PHP (not a cache) answered, and did or didn't fatal, only via the
 * exact `Scrape_Key` marker pair in its body. `parse()` takes the raw
 * `wp_safe_remote_*()` return value (or a `WP_Error`) and nothing else live;
 * it does not call any WordPress function that touches state.
 */
class Probe_Result {

	/**
	 * `error_get_last()['type']` values core's own scrape finalizer treats as
	 * fatal (`wp-includes/load.php::wp_finalize_scraping_edited_file_errors()`).
	 *
	 * @var array<int,int>
	 */
	private const FATAL_TYPES = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/**
	 * Substring core's maintenance page always contains
	 * (`wp-includes/functions.php::wp_maintenance()`).
	 */
	private const MAINTENANCE_NEEDLE = 'Briefly unavailable for scheduled maintenance';

	/**
	 * Parse one probe attempt's raw response into a verdict-ready result.
	 *
	 * @param array<string,mixed>           $target   Target being probed (`key`, `url`, ...).
	 * @param array<string,mixed>|\WP_Error $response Raw `wp_safe_remote_get()`/`wp_safe_remote_post()` return value.
	 * @param string                        $key      Scrape key this attempt was minted with.
	 * @param array<string,mixed>|null      $baseline The same target's pre-update result, when known. Not
	 *                                                 consumed here - it is threaded through so a caller (Prober's
	 *                                                 interim rule, and Task 8's `Verdict::is_hard()`) can weigh
	 *                                                 this result against it as one unit rather than passing the
	 *                                                 two around separately.
	 * @param array<string,mixed>           $meta     Optional `ms` (float elapsed time) and `attempt`
	 *                                                 ('get'|'post'), and an optional `bytes` override.
	 * @return array{key:string,status:int,ms:float,bytes:int,scrape:string,fatal:?array,expect_ok:bool,maintenance:bool,inconclusive:bool,error:?string}
	 */
	public static function parse( array $target, $response, string $key, ?array $baseline, array $meta = array() ): array {
		unset( $baseline );

		$target_key = (string) ( $target['key'] ?? '' );
		$is_error   = is_wp_error( $response );
		$error      = $is_error ? (string) $response->get_error_message() : null;
		$status     = $is_error ? 0 : (int) ( $response['response']['code'] ?? 0 );
		$body       = $is_error ? '' : (string) ( $response['body'] ?? '' );

		list( $scrape, $fatal, $real_body ) = self::scrape_state( $body, $key );

		$maintenance = 503 === $status && str_contains( $body, self::MAINTENANCE_NEEDLE );

		// A page with no markers is "could not tell" only while the server
		// says the page is there: a cache answered instead of PHP. A 5xx with
		// no markers is the web server reporting that PHP never finished (a
		// crashed worker, a gateway timeout), which is an answer.
		$server_error = $status >= 500 && ! $maintenance;
		$inconclusive = $maintenance || ( 'missing' === $scrape && null === $error && ! $server_error );

		return array(
			'key'          => $target_key,
			'status'       => $status,
			'ms'           => isset( $meta['ms'] ) ? (float) $meta['ms'] : 0.0,
			'bytes'        => isset( $meta['bytes'] ) ? (int) $meta['bytes'] : strlen( $body ),
			'scrape'       => $scrape,
			'fatal'        => $fatal,
			'expect_ok'    => self::expect_ok( $target_key, trim( $real_body ) ),
			'maintenance'  => $maintenance,
			'inconclusive' => $inconclusive,
			'error'        => $error,
		);
	}

	/**
	 * Whether a `200` with no scrape markers deserves one POST retry.
	 *
	 * A page cache in front of the site routinely serves GET from cache but
	 * lets POST through to PHP, which is the one case a re-probe can turn a
	 * "couldn't tell" into a real answer.
	 *
	 * @param array<string,mixed> $r A `parse()` result.
	 */
	public static function needs_post_retry( array $r ): bool {
		return 200 === (int) ( $r['status'] ?? 0 ) && 'missing' === ( $r['scrape'] ?? null ) && null === ( $r['error'] ?? null );
	}

	/**
	 * Whether a `parse()` result is a definite pass/fail rather than an
	 * ambiguous "couldn't tell" (`inconclusive`).
	 *
	 * @param array<string,mixed> $r A `parse()` result.
	 */
	public static function is_conclusive( array $r ): bool {
		return empty( $r['inconclusive'] );
	}

	/**
	 * Locate the scrape markers, decode what core put between them, and hand
	 * back the body with them (and everything after) stripped, for the
	 * `expect_ok` checks below to run against the page's own content.
	 *
	 * @param string $body Full response body.
	 * @param string $key  Scrape key.
	 * @return array{0:string,1:?array,2:string} scrape state, fatal detail (or null), and the body before the markers.
	 */
	private static function scrape_state( string $body, string $key ): array {
		$start     = Scrape_Key::start_marker( $key );
		$start_pos = strpos( $body, $start );

		if ( false === $start_pos ) {
			return array( 'missing', null, $body );
		}

		$real_body = substr( $body, 0, $start_pos );
		$end       = Scrape_Key::end_marker( $key );
		$after     = substr( $body, $start_pos + strlen( $start ) );
		$end_pos   = strpos( $after, $end );

		if ( false === $end_pos ) {
			return array( 'missing', null, $real_body );
		}

		$decoded = json_decode( trim( substr( $after, 0, $end_pos ) ), true );

		if ( true === $decoded ) {
			return array( 'ok', null, $real_body );
		}

		if ( is_array( $decoded ) && isset( $decoded['type'] ) && in_array( (int) $decoded['type'], self::FATAL_TYPES, true ) ) {
			return array(
				'fatal',
				array(
					'type'    => (int) $decoded['type'],
					'message' => trim( (string) ( $decoded['message'] ?? '' ) ),
					'file'    => trim( (string) ( $decoded['file'] ?? '' ) ),
					'line'    => (int) ( $decoded['line'] ?? 0 ),
				),
				$real_body,
			);
		}

		// Markers found but the payload is neither `true` nor a recognised
		// fatal shape (e.g. core's own `scrape_nonce_failure` object, should
		// the transient have expired between mint() and the request landing).
		return array( 'missing', null, $real_body );
	}

	/**
	 * Whether the response body satisfies its target's proof-of-render rule.
	 *
	 * `login` needs the login form, `admin` needs the admin bar or menu,
	 * `rest` needs a JSON-decodable body; every other target has no rule and
	 * trivially passes as long as a body was returned at all.
	 *
	 * @param string $target_key Target key (`login`, `admin`, `rest`, ...).
	 * @param string $body       Response body with the scrape markers (and anything after them) already stripped.
	 */
	private static function expect_ok( string $target_key, string $body ): bool {
		if ( '' === $body ) {
			return false;
		}

		switch ( $target_key ) {
			case 'login':
				return str_contains( $body, 'id="loginform"' );
			case 'admin':
				return str_contains( $body, 'id="wpadminbar"' ) || str_contains( $body, 'id="adminmenu"' );
			case 'rest':
				json_decode( $body );
				return JSON_ERROR_NONE === json_last_error();
			default:
				return true;
		}
	}
}
