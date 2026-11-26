<?php
/**
 * Data for the Updates tab.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates\Admin;

use DragonSafeUpdates\Admin;
use DragonSafeUpdates\Ajax;
use DragonSafeUpdates\Package_Context;
use DragonSafeUpdates\Plugin;
use DragonSafeUpdates\Labels;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the site's own update transients and turns them into the rows the
 * Updates tab shows: what is pending, where each package comes from, and
 * whether this plugin is holding a version back.
 *
 * WordPress still lists a held update, so a held row is badged here rather
 * than removed: this screen is where an admin comes to decide about it. A
 * held row carries NO checkbox, because the queue refuses to install it
 * (`Queue_Handler::build_packages()` drops a held package, and
 * `Versions::filter_pre_download()` refuses it again at the download). The
 * hold has to be cleared first, so the row links to the Settings tab, where
 * that is done. `no_update` is still read for a version parked there by
 * something else, so nothing held goes missing from this list.
 *
 * Nothing here downloads anything. The change-risk report is fetched on
 * demand by the "Preview changes" button (`dragonsafeupdates_preview_risk`),
 * so opening this tab never makes an outbound request.
 */
class Tab_Updates {

	/**
	 * The Updates tab's view data.
	 *
	 * @return array<string,mixed>
	 */
	public static function view_data(): array {
		return array_merge(
			Admin::protection(),
			array(
				'rows'       => self::rows(),
				'nonce'      => wp_create_nonce( Ajax::NONCE ),
				'action_url' => Admin::post_url(),
				'disclaimer' => Labels::risk_disclaimer(),
				'risk'       => null,
			)
		);
	}

	/**
	 * Every pending plugin and theme update, plugins first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows(): array {
		return array_merge( self::plugin_rows(), self::theme_rows() );
	}

	/**
	 * Pending plugin updates, including held ones.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function plugin_rows(): array {
		$entries = self::entries( 'plugin' );

		if ( array() === $entries ) {
			return array();
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$installed = (array) get_plugins();
		$rows      = array();

		foreach ( $entries as $file => $entry ) {
			$meta = Package_Context::package_meta( 'plugin', (string) $file );

			$rows[] = self::row(
				'plugin',
				(string) $file,
				(string) $meta['slug'],
				(string) ( $installed[ $file ]['Name'] ?? $meta['slug'] ),
				(string) ( $installed[ $file ]['Version'] ?? '' ),
				$entry['new_version'],
				$entry['package'],
				$entry['held']
			);
		}

		return $rows;
	}

	/**
	 * Pending theme updates, including held ones.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function theme_rows(): array {
		$rows = array();

		foreach ( self::entries( 'theme' ) as $stylesheet => $entry ) {
			$stylesheet = (string) $stylesheet;
			$theme      = wp_get_theme( $stylesheet );
			$name       = is_object( $theme ) && method_exists( $theme, 'get' ) ? (string) $theme->get( 'Name' ) : '';
			$from       = is_object( $theme ) && method_exists( $theme, 'get' ) ? (string) $theme->get( 'Version' ) : '';

			$rows[] = self::row(
				'theme',
				$stylesheet,
				$stylesheet,
				'' === $name ? $stylesheet : $name,
				$from,
				$entry['new_version'],
				$entry['package'],
				$entry['held']
			);
		}

		return $rows;
	}

	/**
	 * Every offered-or-held update for one type, keyed by plugin file or
	 * theme stylesheet.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @return array<string,array{new_version:string,package:string,held:bool}>
	 */
	private static function entries( string $type ): array {
		$transient = get_site_transient( 'theme' === $type ? 'update_themes' : 'update_plugins' );

		if ( ! is_object( $transient ) ) {
			return array();
		}

		$out  = array();
		$held = self::held_set();

		// A set membership test, not `Versions::is_held()`: that costs a
		// query (and a filter call) per package, and this screen asks about
		// every offered one.
		foreach ( self::normalise( $transient->response ?? null ) as $key => $entry ) {
			$slug = 'theme' === $type ? (string) $key : (string) Package_Context::package_meta( 'plugin', (string) $key )['slug'];

			$entry['held'] = isset( $held[ $type . ':' . $slug . ':' . $entry['new_version'] ] );
			$out[ $key ]   = $entry;
		}

		foreach ( self::normalise( $transient->no_update ?? null ) as $key => $entry ) {
			if ( isset( $out[ $key ] ) || '' === $entry['new_version'] ) {
				continue;
			}

			$slug = 'theme' === $type ? (string) $key : (string) Package_Context::package_meta( 'plugin', (string) $key )['slug'];

			if ( ! isset( $held[ $type . ':' . $slug . ':' . $entry['new_version'] ] ) ) {
				continue;
			}

			$entry['held'] = true;
			$out[ $key ]   = $entry;
		}

		return $out;
	}

	/**
	 * Every held version as a `type:slug:version` set, from one query.
	 *
	 * @return array<string,true>
	 */
	private static function held_set(): array {
		static $held = null;

		if ( null !== $held ) {
			return $held;
		}

		$held = array();

		foreach ( Plugin::get_instance()->versions()->held_list() as $row ) {
			$key = (string) ( $row['type'] ?? '' ) . ':' . (string) ( $row['slug'] ?? '' ) . ':' . (string) ( $row['version'] ?? '' );

			$held[ $key ] = true;
		}

		return $held;
	}

	/**
	 * Flatten a transient's `response`/`no_update` array - objects for
	 * plugins, arrays for themes - into one shape.
	 *
	 * @param mixed $entries The transient property.
	 * @return array<string,array{new_version:string,package:string}>
	 */
	private static function normalise( $entries ): array {
		if ( ! is_array( $entries ) ) {
			return array();
		}

		$out = array();

		foreach ( $entries as $key => $entry ) {
			if ( is_object( $entry ) ) {
				$out[ (string) $key ] = array(
					'new_version' => (string) ( $entry->new_version ?? '' ),
					'package'     => (string) ( $entry->package ?? '' ),
				);
				continue;
			}

			if ( is_array( $entry ) ) {
				$out[ (string) $key ] = array(
					'new_version' => (string) ( $entry['new_version'] ?? '' ),
					'package'     => (string) ( $entry['package'] ?? '' ),
				);
			}
		}

		return $out;
	}

	/**
	 * One row, with its source resolved.
	 *
	 * @param string $type        'plugin' or 'theme'.
	 * @param string $file        Plugin file or theme stylesheet.
	 * @param string $slug        Package slug.
	 * @param string $name        Display name.
	 * @param string $from        Installed version.
	 * @param string $to          Offered version.
	 * @param string $package_url The transient's `package` URL.
	 * @param bool   $held        Whether this plugin is holding the version back.
	 * @return array<string,mixed> Row fields; a held row also carries `hold_url`.
	 */
	private static function row( string $type, string $file, string $slug, string $name, string $from, string $to, string $package_url, bool $held ): array {
		$source = Admin::source( $package_url );

		return array(
			'type'        => $type,
			'file'        => $file,
			'slug'        => $slug,
			'name'        => $name,
			'from'        => $from,
			'to'          => $to,
			'source'      => $source['label'],
			'is_wporg'    => $source['is_wporg'],
			'held'        => $held,
			'hold_reason' => $held
				? __( 'Safe Updates rolled this version back before. WordPress still lists it, but Safe Updates refuses to install it - automatically or by hand - until you clear the hold under Settings.', 'dragon-safe-updates' )
				: '',
			'hold_url'    => $held ? Admin::url( array( 'tab' => 'settings' ) ) : '',
		);
	}
}
