<?php
/**
 * Resolves the ordered list of URLs `Prober` probes after an update.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds `Prober::run()`'s `$targets` argument from settings and the current
 * site: which of the known target keys are enabled, WooCommerce's own pages
 * when it's active, the site's latest published post/page, and every
 * validated custom URL.
 */
class Probe_Targets {

	/**
	 * Resolve the ordered list of probe targets.
	 *
	 * `admin` is the only target that carries `auth => true` in the free
	 * plugin - the rest are anonymous requests.
	 *
	 * @param Settings $s Settings accessor.
	 * @return array<int,array{key:string,url:string,auth:bool}>
	 */
	public static function resolve( Settings $s ): array {
		$enabled = (array) $s->get( 'targets_enabled' );
		$targets = array();

		if ( in_array( 'home', $enabled, true ) ) {
			$targets[] = self::target( 'home', home_url( '/' ) );
		}

		if ( in_array( 'admin', $enabled, true ) ) {
			$targets[] = self::target( 'admin', admin_url(), true );
		}

		if ( in_array( 'login', $enabled, true ) ) {
			$targets[] = self::target( 'login', wp_login_url() );
		}

		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( self::woocommerce_targets( $enabled ) as $target ) {
				$targets[] = $target;
			}
		}

		$home = home_url( '/' );
		$i    = 0;

		foreach ( (array) $s->get( 'custom_urls' ) as $raw_url ) {
			if ( ! is_string( $raw_url ) || '' === $raw_url ) {
				continue;
			}

			$validated = self::validate_custom_url( $raw_url, $home );

			if ( is_wp_error( $validated ) ) {
				continue;
			}

			$targets[] = self::target( 'custom-' . $i, $validated );
			++$i;
		}

		if ( in_array( 'post', $enabled, true ) ) {
			$url = self::latest_permalink( 'post' );

			if ( null !== $url ) {
				$targets[] = self::target( 'post', $url );
			}
		}

		if ( in_array( 'page', $enabled, true ) ) {
			$url = self::latest_permalink( 'page' );

			if ( null !== $url ) {
				$targets[] = self::target( 'page', $url );
			}
		}

		if ( in_array( 'rest', $enabled, true ) ) {
			$targets[] = self::target( 'rest', rest_url() );
		}

		/**
		 * Filters the resolved probe target list.
		 *
		 * Part of the frozen Pro seam.
		 *
		 * @param array<int,array{key:string,url:string,auth:bool}> $targets Resolved targets.
		 * @param Settings                                          $s       Settings accessor.
		 */
		return (array) apply_filters( 'dragonsafeupdates_probe_targets', $targets, $s );
	}

	/**
	 * Validate a custom probe URL: it must resolve to this site's own host,
	 * scheme and port, and carry no userinfo. Used both when `Settings::sanitize()`
	 * accepts a raw `custom_urls` entry and again by `Prober::validate_base()`
	 * just before every probe.
	 *
	 * @param string $url  Candidate URL.
	 * @param string $home This site's `home_url( '/' )`.
	 * @return string|\WP_Error The normalised URL, or a `WP_Error` explaining the rejection.
	 */
	public static function validate_custom_url( string $url, string $home ) {
		$target = wp_parse_url( trim( $url ) );

		if ( ! is_array( $target ) || empty( $target['host'] ) || empty( $target['scheme'] ) ) {
			return new \WP_Error( 'dragonsafeupdates_probe_url_unparsable', esc_html__( 'That URL could not be parsed.', 'dragon-safe-updates' ) );
		}

		$scheme = strtolower( $target['scheme'] );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return new \WP_Error( 'dragonsafeupdates_probe_url_scheme', esc_html__( 'Only http and https URLs are allowed.', 'dragon-safe-updates' ) );
		}

		if ( isset( $target['user'] ) || isset( $target['pass'] ) ) {
			return new \WP_Error( 'dragonsafeupdates_probe_url_userinfo', esc_html__( 'The URL must not contain a username or password.', 'dragon-safe-updates' ) );
		}

		$home_parts = wp_parse_url( $home );

		if ( ! is_array( $home_parts ) || empty( $home_parts['host'] ) ) {
			return new \WP_Error( 'dragonsafeupdates_probe_url_home', esc_html__( "This site's home URL could not be parsed.", 'dragon-safe-updates' ) );
		}

		if ( strtolower( $target['host'] ) !== strtolower( $home_parts['host'] ) ) {
			return new \WP_Error( 'dragonsafeupdates_probe_url_host', esc_html__( "Custom probe URLs must use this site's own host.", 'dragon-safe-updates' ) );
		}

		$home_scheme = strtolower( (string) ( $home_parts['scheme'] ?? 'http' ) );
		$target_port = (int) ( $target['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		$home_port   = (int) ( $home_parts['port'] ?? ( 'https' === $home_scheme ? 443 : 80 ) );

		if ( $target_port !== $home_port ) {
			return new \WP_Error( 'dragonsafeupdates_probe_url_port', esc_html__( "Custom probe URLs must use this site's own port.", 'dragon-safe-updates' ) );
		}

		$normalised = $scheme . '://' . strtolower( $target['host'] );

		if ( isset( $target['port'] ) && ( 'https' === $scheme ? 443 : 80 ) !== $target_port ) {
			$normalised .= ':' . $target_port;
		}

		$normalised .= $target['path'] ?? '/';

		if ( isset( $target['query'] ) && '' !== $target['query'] ) {
			$normalised .= '?' . $target['query'];
		}

		return $normalised;
	}

	/**
	 * WooCommerce's own checkout/cart/shop pages, when it is active and each
	 * key is enabled.
	 *
	 * @param array<int,string> $enabled Enabled target keys.
	 * @return array<int,array{key:string,url:string,auth:bool}>
	 */
	private static function woocommerce_targets( array $enabled ): array {
		$targets = array();

		foreach ( array( 'checkout', 'cart', 'shop' ) as $key ) {
			if ( ! in_array( $key, $enabled, true ) ) {
				continue;
			}

			$page_id = (int) wc_get_page_id( $key );

			if ( $page_id <= 0 ) {
				continue;
			}

			$permalink = get_permalink( $page_id );

			if ( is_string( $permalink ) && '' !== $permalink ) {
				$targets[] = self::target( $key, $permalink );
			}
		}

		return $targets;
	}

	/**
	 * The latest published post/page's permalink, or null when there isn't one.
	 *
	 * @param string $post_type 'post' or 'page'.
	 */
	private static function latest_permalink( string $post_type ): ?string {
		$ids = get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);

		if ( empty( $ids ) ) {
			return null;
		}

		$permalink = get_permalink( (int) $ids[0] );

		return ( is_string( $permalink ) && '' !== $permalink ) ? $permalink : null;
	}

	/**
	 * Build one target entry.
	 *
	 * @param string $key  Target key.
	 * @param string $url  Target URL.
	 * @param bool   $auth Whether this target needs an authenticated cookie jar.
	 * @return array{key:string,url:string,auth:bool}
	 */
	private static function target( string $key, string $url, bool $auth = false ): array {
		return array(
			'key'  => $key,
			'url'  => $url,
			'auth' => $auth,
		);
	}
}
