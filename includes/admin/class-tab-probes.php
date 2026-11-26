<?php
/**
 * Data for the Probes tab.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates\Admin;

use DragonSafeUpdates\Admin;
use DragonSafeUpdates\Ajax;
use DragonSafeUpdates\Labels;
use DragonSafeUpdates\Probe_Targets;
use DragonSafeUpdates\Settings;
use DragonSafeUpdates\Upgrader_Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the probe targets this site resolves to, each with its enable toggle
 * and its result from the last saved probe run, plus the custom-URL editor
 * and the two budget fields.
 */
class Tab_Probes {

	/**
	 * Labels for the fixed target keys. A key resolved from WooCommerce or
	 * from a custom URL falls back to the key itself.
	 *
	 * @return array<string,string>
	 */
	public static function known_targets(): array {
		return Labels::target_labels();
	}

	/**
	 * The Probes tab's view data.
	 *
	 * @return array<string,mixed>
	 */
	public static function view_data(): array {
		$settings = new Settings();
		$enabled  = (array) $settings->get( 'targets_enabled' );
		$last     = get_option( Upgrader_Hooks::LAST_PROBE_OPTION );
		$last     = is_array( $last ) ? $last : array();
		$results  = is_array( $last['results'] ?? null ) ? $last['results'] : array();
		$known    = self::known_targets();

		$targets  = array();
		$resolved = array();

		foreach ( Probe_Targets::resolve( $settings ) as $target ) {
			$key              = (string) ( $target['key'] ?? '' );
			$resolved[ $key ] = (string) ( $target['url'] ?? '' );

			$targets[] = self::target( $key, (string) ( $target['url'] ?? '' ), true, $known, $results );
		}

		// A known target the admin switched off never reaches `resolve()`,
		// so it would vanish from the screen that is meant to switch it back
		// on. List it after the live ones, unticked.
		foreach ( $known as $key => $label ) {
			if ( isset( $resolved[ $key ] ) || in_array( $key, $enabled, true ) ) {
				continue;
			}

			$targets[] = self::target( $key, '', false, $known, $results );
		}

		return array(
			'targets'       => $targets,
			'custom_urls'   => array_values( array_filter( (array) $settings->get( 'custom_urls' ), 'is_string' ) ),
			'known'         => $known,
			'probe_timeout' => (int) $settings->get( 'probe_timeout' ),
			'run_budget'    => (int) $settings->get( 'run_budget' ),
			'last_run_at'   => (int) ( $last['at'] ?? 0 ),
			'error'         => self::rejected_url_message(),
			'action_url'    => Admin::post_url(),
			'nonce'         => wp_create_nonce( 'dragonsafeupdates_probes' ),
			'ajax_nonce'    => wp_create_nonce( Ajax::NONCE ),
		);
	}

	/**
	 * One target row.
	 *
	 * @param string                           $key     Target key.
	 * @param string                           $url     Resolved URL, or '' when the target is off.
	 * @param bool                             $enabled Whether the target is enabled.
	 * @param array<string,string>             $known   Known target labels.
	 * @param array<string,array<string,mixed>> $results Last saved probe results.
	 * @return array<string,mixed>
	 */
	private static function target( string $key, string $url, bool $enabled, array $known, array $results ): array {
		$result = is_array( $results[ $key ] ?? null ) ? $results[ $key ] : null;

		return array(
			'key'     => $key,
			'url'     => $url,
			'label'   => $known[ $key ] ?? $key,
			'known'   => isset( $known[ $key ] ),
			'enabled' => $enabled,
			'last'    => null === $result ? null : array(
				'status' => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'scrape' => (string) ( $result['scrape'] ?? '' ),
				'ms'     => isset( $result['ms'] ) ? (int) $result['ms'] : 0,
				'error'  => null === ( $result['error'] ?? null ) ? null : (string) $result['error'],
			),
		);
	}

	/**
	 * The message shown when the last save dropped a custom URL.
	 *
	 * `Settings::sanitize()` silently drops a URL that fails
	 * `Probe_Targets::validate_custom_url()`, so without this the admin
	 * would type a URL, save, and find it simply gone.
	 *
	 * @return string
	 */
	private static function rejected_url_message(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A display-only code; the message below is this plugin's own string, not the URL's content.
		$code = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';

		if ( 'probe_url_invalid' !== $code ) {
			return '';
		}

		return __( 'A custom probe URL was rejected and not saved. Custom URLs must use this site\'s own scheme, host and port, and must not contain a username or password.', 'dragon-safe-updates' );
	}
}
