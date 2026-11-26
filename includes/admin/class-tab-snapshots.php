<?php
/**
 * Data for the Snapshots tab.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates\Admin;

use DragonSafeUpdates\Admin;
use DragonSafeUpdates\Admin_Actions;
use DragonSafeUpdates\Plugin;
use DragonSafeUpdates\Settings;
use DragonSafeUpdates\Snapshot;
use DragonSafeUpdates\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Groups `dsu_snapshots` rows by package and reports storage use against the
 * cap.
 *
 * The WordPress.org version list is NOT fetched while the page renders.
 * `plugins_api()`/`themes_api()` are outbound HTTP calls, and doing one per
 * package on every page load would make this the slowest screen in wp-admin.
 * Instead each .org package carries a nonce-protected "Load versions" link
 * (`?versions=plugin:slug`), and only that one package's list is fetched and
 * cached for 12 hours.
 */
class Tab_Snapshots {

	/**
	 * How long a fetched version list is cached.
	 */
	const VERSIONS_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Newest versions offered in the rollback select.
	 */
	const VERSIONS_SHOWN = 25;

	/**
	 * The Snapshots tab's view data.
	 *
	 * @return array<string,mixed>
	 */
	public static function view_data(): array {
		$snapshots = Plugin::get_instance()->snapshots();
		$used      = $snapshots->storage_bytes();
		$cap       = max( 1, (int) Settings::get( 'storage_cap_mb' ) ) * 1024 * 1024;
		$requested = self::requested_package();

		return array(
			'groups'     => self::groups( $snapshots->all(), $requested ),
			'used'       => $used,
			'cap'        => $cap,
			'percent'    => (int) min( 100, round( ( $used / $cap ) * 100 ) ),
			'free'       => ( new Storage() )->free_bytes(),
			'action_url' => Admin::post_url(),
			'nonce'      => wp_create_nonce( 'dragonsafeupdates_snapshots' ),
			'fs_direct'  => Admin_Actions::filesystem_is_direct(),
		);
	}

	/**
	 * Snapshot rows grouped by package, newest snapshot first within each.
	 *
	 * @param array<int,array<string,mixed>> $rows      Every snapshot row.
	 * @param string                         $requested `type:slug` whose .org versions to load, or ''.
	 * @return array<int,array<string,mixed>>
	 */
	private static function groups( array $rows, string $requested ): array {
		$groups = array();

		foreach ( $rows as $row ) {
			$type = (string) ( $row['type'] ?? '' );
			$slug = (string) ( $row['slug'] ?? '' );
			$key  = $type . ':' . $slug;

			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'type'      => $type,
					'slug'      => $slug,
					'name'      => $slug,
					'is_wporg'  => self::is_wporg( $type, $slug ),
					'versions'  => array(),
					'load_url'  => wp_nonce_url(
						Admin::url(
							array(
								'tab'      => 'snapshots',
								'versions' => $key,
							)
						),
						'dragonsafeupdates_versions_' . $key
					),
					'snapshots' => array(),
				);
			}

			$tables = (array) ( $row['tables'] ?? array() );

			$groups[ $key ]['snapshots'][] = array(
				'id'         => (int) ( $row['id'] ?? 0 ),
				'version'    => (string) ( $row['version'] ?? '' ),
				'created_at' => Admin::local_datetime( (string) ( $row['created_at'] ?? '' ) ),
				'bytes'      => (int) ( $row['files_bytes'] ?? 0 ) + (int) ( $tables['tables_bytes'] ?? 0 ) + (int) ( $tables['options_bytes'] ?? 0 ),
				'pinned'     => ! empty( $row['pinned'] ),
				'files'      => ! empty( $row['files_retained'] ),
				'tables'     => array() !== (array) ( $tables['candidates'] ?? array() ),
				'options'    => ! empty( $row['options_retained'] ),
				'key_lost'   => Snapshot::key_lost( $row ),
			);
		}

		if ( '' !== $requested && isset( $groups[ $requested ] ) && $groups[ $requested ]['is_wporg'] ) {
			$groups[ $requested ]['versions'] = self::wporg_versions(
				$groups[ $requested ]['type'],
				$groups[ $requested ]['slug']
			);
		}

		return array_values( $groups );
	}

	/**
	 * The `type:slug` the admin asked to load .org versions for, once its
	 * nonce checks out.
	 *
	 * The nonce is not ceremony here: following the link makes this site
	 * perform an outbound request to WordPress.org, so it is a state-changing
	 * GET in the sense that matters.
	 *
	 * @return string
	 */
	private static function requested_package(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below, against an action derived from this same value.
		$key = isset( $_GET['versions'] ) ? sanitize_text_field( wp_unslash( $_GET['versions'] ) ) : '';

		if ( 1 !== preg_match( '#^(plugin|theme):[A-Za-z0-9_.\-]+$#', $key ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This IS the verification.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		return wp_verify_nonce( $nonce, 'dragonsafeupdates_versions_' . $key ) ? $key : '';
	}

	/**
	 * Whether a package is served by the WordPress.org directory, judged
	 * from the update transient's own package URL rather than guessed.
	 *
	 * Public because the `rollback_wporg` handler re-checks it server-side:
	 * the form that offered the button is not the control.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Package slug.
	 * @return bool
	 */
	public static function is_wporg( string $type, string $slug ): bool {
		$transient = get_site_transient( 'theme' === $type ? 'update_themes' : 'update_plugins' );

		if ( ! is_object( $transient ) ) {
			return false;
		}

		foreach ( array( 'response', 'no_update' ) as $property ) {
			$entries = $transient->{$property} ?? null;

			if ( ! is_array( $entries ) ) {
				continue;
			}

			foreach ( $entries as $key => $entry ) {
				$entry_slug = 'theme' === $type ? (string) $key : (string) ( is_object( $entry ) ? ( $entry->slug ?? '' ) : ( $entry['slug'] ?? '' ) );

				if ( $entry_slug !== $slug ) {
					continue;
				}

				$package = (string) ( is_object( $entry ) ? ( $entry->package ?? '' ) : ( $entry['package'] ?? '' ) );

				if ( Admin::source( $package )['is_wporg'] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Every version WordPress.org lists for a package, newest first, cached
	 * for 12 hours. `trunk` is dropped: it is not a release.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Package slug.
	 * @return array<int,string>
	 */
	public static function wporg_versions( string $type, string $slug ): array {
		$cache_key = 'dragonsafeupdates_versions_' . $type . '_' . md5( $slug );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$versions = self::fetch_versions( $type, $slug );

		// Only a real list is worth keeping: an empty one is a failed
		// request, and caching it would refuse every version for 12 hours.
		if ( array() !== $versions ) {
			set_transient( $cache_key, $versions, self::VERSIONS_TTL );
		}

		return $versions;
	}

	/**
	 * One `plugins_api`/`themes_api` call for a package's version list.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Package slug.
	 * @return array<int,string>
	 */
	private static function fetch_versions( string $type, string $slug ): array {
		$args = array(
			'slug'   => $slug,
			'fields' => array( 'versions' => true ),
		);

		if ( 'theme' === $type ) {
			if ( ! function_exists( 'themes_api' ) ) {
				require_once ABSPATH . 'wp-admin/includes/theme.php';
			}

			$info = themes_api( 'theme_information', $args );
		} else {
			if ( ! function_exists( 'plugins_api' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			}

			$info = plugins_api( 'plugin_information', $args );
		}

		if ( is_wp_error( $info ) || ! is_object( $info ) || ! is_array( $info->versions ?? null ) ) {
			return array();
		}

		$versions = array();

		foreach ( array_keys( $info->versions ) as $version ) {
			$version = (string) $version;

			if ( '' === $version || 'trunk' === strtolower( $version ) ) {
				continue;
			}

			$versions[] = $version;
		}

		usort(
			$versions,
			static function ( string $a, string $b ): int {
				return version_compare( $b, $a );
			}
		);

		return array_slice( $versions, 0, self::VERSIONS_SHOWN );
	}
}
