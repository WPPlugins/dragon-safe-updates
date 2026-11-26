<?php
/**
 * Signed probe-force-activation tokens.
 *
 * Kept to core helpers that run no filters: this file is required by the
 * mu-loader before the plugins load, when only those are available.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HMAC-signed, short-lived tokens carrying a probe's `force_active` list.
 */
class Token {

	/**
	 * The value a token is bound to: the request target, which is the path
	 * and the query string together. PURE.
	 *
	 * One helper, used by the signer (`Prober`) and by the mu-loader that
	 * verifies, so the two cannot drift apart over a `?`. The path alone is
	 * not the request: a captured token was otherwise replayable against any
	 * query string on the same path and method, which on WordPress is a
	 * different action entirely.
	 *
	 * @param string $path  Request path; '' is the site root.
	 * @param string $query Raw query string, without the leading `?`.
	 */
	public static function request_target( string $path, string $query ): string {
		$path = '' === $path ? '/' : $path;

		return '' === $query ? $path : $path . '?' . $query;
	}

	/**
	 * The request target a token is bound to, from a URL or a request URI:
	 * its path and query, percent-decoded. PURE.
	 *
	 * The signer (`Prober`) passes the URL it is about to request; the
	 * mu-loader passes `$_SERVER['REQUEST_URI']`. An HTTP client may send
	 * `[]`, `{}` or a multibyte path percent-encoded, in either case, where
	 * the signer built it raw, so both sides compare the decoded form.
	 * `rawurldecode()`, not `urldecode()`: a `+` stays a `+`. No filter
	 * runs here, so a plugin that is loaded when the token is signed but
	 * not yet when it is verified cannot move the binding.
	 *
	 * @param string $uri Absolute URL or request URI.
	 */
	public static function bound_target( string $uri ): string {
		return rawurldecode( self::target_of( $uri ) );
	}

	/**
	 * A URL's or request URI's path and query, through `request_target()`.
	 *
	 * @param string $uri Absolute URL or request URI.
	 */
	private static function target_of( string $uri ): string {
		$path  = wp_parse_url( $uri, PHP_URL_PATH );
		$query = wp_parse_url( $uri, PHP_URL_QUERY );

		return self::request_target( is_string( $path ) ? $path : '', is_string( $query ) ? $query : '' );
	}

	/**
	 * Sign a payload, bound to a single request target and method.
	 *
	 * @param array<string,mixed> $payload    Payload to sign; `force_active` (string[]) is the
	 *                                          only key currently used, by `Prober::run()`'s `mu_token` callable.
	 * @param int                  $expires_at Unix timestamp after which the token is dead.
	 * @param string               $secret     Shared secret.
	 * @param string               $path       Request target (`request_target()`) the token is valid for.
	 * @param string               $method     Request method the token is valid for.
	 * @return string
	 */
	public static function sign( array $payload, int $expires_at, string $secret, string $path = '', string $method = '' ): string {
		$data = array_merge(
			$payload,
			array(
				'exp'    => $expires_at,
				'path'   => $path,
				'method' => strtoupper( $method ),
			)
		);

		$encoded = base64_encode( (string) wp_json_encode( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport encoding for an HMAC-signed payload, not obfuscation.

		return $encoded . '.' . hash_hmac( 'sha256', $encoded, $secret );
	}

	/**
	 * Verify a token. Returns the payload (minus the `exp`/`path`/`method`
	 * signing metadata), or null on any failure.
	 *
	 * When the token was signed with a target/method, the presented
	 * request's target/method must match, so a token signed for one probe
	 * request cannot be replayed against another - including the same path
	 * with a different query string.
	 *
	 * @param string $token  Presented token.
	 * @param string $secret Shared secret.
	 * @param int    $now    Current unix timestamp.
	 * @param string $path   Request target (`request_target()`) of the request presenting the token.
	 * @param string $method Method of the request presenting the token.
	 * @return array<string,mixed>|null
	 */
	public static function verify( string $token, string $secret, int $now, string $path = '', string $method = '' ): ?array {
		if ( '' === $secret || substr_count( $token, '.' ) !== 1 ) {
			return null;
		}

		list( $encoded, $sig ) = explode( '.', $token, 2 );

		if ( ! hash_equals( hash_hmac( 'sha256', $encoded, $secret ), $sig ) ) {
			return null;
		}

		$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Transport decoding of the signed payload.
		if ( false === $decoded ) {
			return null;
		}

		$data = json_decode( $decoded, true );
		if ( ! is_array( $data ) || ! isset( $data['exp'] ) ) {
			return null;
		}

		if ( (int) $data['exp'] < $now ) {
			return null;
		}

		// Target/method binding: if the token carries them, they must match.
		if ( ! hash_equals( (string) ( $data['path'] ?? '' ), $path ) ) {
			return null;
		}
		if ( ! hash_equals( (string) ( $data['method'] ?? '' ), strtoupper( $method ) ) ) {
			return null;
		}

		unset( $data['exp'], $data['path'], $data['method'] );

		if ( isset( $data['force_active'] ) ) {
			$data['force_active'] = is_array( $data['force_active'] )
				? array_values( array_map( 'strval', array_filter( $data['force_active'], 'is_scalar' ) ) )
				: array();
		}

		return $data;
	}
}
