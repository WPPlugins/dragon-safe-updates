<?php
/**
 * Reading core's `hook_extra`, and what the package it names looks like.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Package_Context class.
 *
 * Everything the engine needs to answer two questions, and nothing else: "is
 * this `hook_extra` a plugin/theme update we handle, and which packages does it
 * name?" and "what does that package look like on disk right now?".
 *
 * Split out of `Upgrader_Hooks` because all three hook handlers share this
 * guard, and a guard that drifts between handlers is how a snapshot goes
 * missing on one path. It is static and side-effect free apart from the three
 * read-only core lookups (`get_plugin_data()`, `wp_get_theme()`,
 * `get_site_transient()`), so the whole `hook_extra` matrix is unit-testable
 * against the shapes core really passes.
 */
class Package_Context {

	/**
	 * Which package type and action a `hook_extra` describes, or null when it
	 * is not a plugin/theme update we handle.
	 *
	 * Core omits both `type` and `action` from the per-package `hook_extra`
	 * on the bulk and AJAX paths (`Plugin_Upgrader::bulk_upgrade()` passes
	 * only `plugin` and `temp_backup`), so both are inferred from the
	 * `plugin`/`theme`/`plugins`/`themes` keys when absent. Installs are
	 * excluded because they carry `action => 'install'` explicitly and have
	 * no package key at all; translations carry neither key.
	 *
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @return array{type:string,action:string}|null
	 */
	public static function resolve_package_context( array $hook_extra ): ?array {
		$has_plugin = isset( $hook_extra['plugin'] ) || isset( $hook_extra['plugins'] );
		$has_theme  = isset( $hook_extra['theme'] ) || isset( $hook_extra['themes'] );

		$type = isset( $hook_extra['type'] ) ? (string) $hook_extra['type'] : '';

		if ( '' === $type ) {
			if ( $has_plugin ) {
				$type = 'plugin';
			} elseif ( $has_theme ) {
				$type = 'theme';
			}
		}

		if ( 'plugin' !== $type && 'theme' !== $type ) {
			return null;
		}

		$action = isset( $hook_extra['action'] ) ? (string) $hook_extra['action'] : '';

		if ( '' === $action && ( $has_plugin || $has_theme ) ) {
			$action = 'update';
		}

		if ( 'update' !== $action ) {
			return null;
		}

		return array(
			'type'   => $type,
			'action' => $action,
		);
	}

	/**
	 * The package file identifiers a `hook_extra` names.
	 *
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @param string              $type       Package type.
	 * @return array<int,string>
	 */
	public static function packages_from( array $hook_extra, string $type ): array {
		$keys  = 'theme' === $type ? array( 'themes', 'theme' ) : array( 'plugins', 'plugin' );
		$files = array();

		foreach ( $keys as $key ) {
			if ( ! isset( $hook_extra[ $key ] ) ) {
				continue;
			}

			foreach ( (array) $hook_extra[ $key ] as $file ) {
				if ( is_string( $file ) && '' !== $file ) {
					$files[] = $file;
				}
			}

			break;
		}

		return array_values( array_unique( $files ) );
	}

	/**
	 * A package's type, slug and file identifier. A plugin's slug is its
	 * directory; a single-file plugin (`hello.php`, no directory) has none,
	 * so the empty slug it gets means every directory lookup below declines
	 * rather than resolving to the whole plugins directory.
	 *
	 * @param string $type Package type.
	 * @param string $file Package file identifier.
	 * @return array{type:string,slug:string,file:string}
	 */
	public static function package_meta( string $type, string $file ): array {
		$slug = $file;

		if ( 'plugin' === $type ) {
			$dir  = dirname( $file );
			$slug = ( '.' === $dir || '' === $dir || '/' === $dir ) ? '' : $dir;
		}

		return array(
			'type' => $type,
			'slug' => $slug,
			'file' => $file,
		);
	}

	/**
	 * The version of a package as it is on disk right now.
	 *
	 * @param array<string,mixed> $package `package_meta()` output (or a run package).
	 * @return string
	 */
	public static function installed_version( array $package ): string {
		if ( 'theme' === ( $package['type'] ?? '' ) ) {
			$version = wp_get_theme( (string) $package['slug'] )->get( 'Version' );

			return is_string( $version ) ? $version : '';
		}

		$file = Paths::plugins_root() . '/' . (string) $package['file'];

		if ( ! is_file( $file ) ) {
			return '';
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return (string) ( get_plugin_data( $file, false, false )['Version'] ?? '' );
	}

	/**
	 * The version a package is running AFTER an update, which is not always
	 * readable from the file the update started with.
	 *
	 * Seen live: a single-file plugin whose new release ships a folder.
	 * `hello.php` becomes `hello-dolly/hello.php`, so the path the run
	 * started with no longer exists and `installed_version()` answers ''-
	 * leaving the one field that says what the site is now running empty.
	 *
	 * So: the original path first (the ordinary case, and the cheapest),
	 * then wherever WordPress now lists a plugin of that name, then the
	 * version the update transient offered. Never throws and never blocks -
	 * an unreadable plugin list simply means one of these answers is
	 * skipped, and '' is still a possible answer.
	 *
	 * @param array<string,mixed> $package `package_meta()` output (or a run package).
	 * @return string
	 */
	public static function version_after_update( array $package ): string {
		$installed = self::installed_version( $package );

		if ( '' !== $installed || 'theme' === ( $package['type'] ?? '' ) ) {
			return $installed;
		}

		$moved = self::moved_plugin_version( (string) $package['file'] );

		return '' !== $moved ? $moved : self::offered_version( $package );
	}

	/**
	 * The version of a plugin that has moved out of the file it was updated
	 * from, matched by the file's own basename under a new directory.
	 *
	 * `hello.php` -> `hello-dolly/hello.php`. Only a plugin whose basename
	 * is the same file name is considered, so this cannot pick up an
	 * unrelated plugin that happens to have been installed in the meantime.
	 *
	 * @param string $file The plugin file the run started with.
	 * @return string
	 */
	private static function moved_plugin_version( string $file ): string {
		$basename = basename( $file );

		if ( '' === $basename ) {
			return '';
		}

		// The plugin cache still holds the pre-update listing at this point;
		// core clears it after `upgrader_process_complete`, not before.
		if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		wp_clean_plugins_cache( false );

		$dir    = dirname( $file );
		$in_dir = '.' !== $dir && '' !== $dir && '/' !== $dir;

		foreach ( (array) get_plugins() as $candidate => $data ) {
			$candidate = (string) $candidate;

			if ( $candidate === $file ) {
				continue;
			}

			// A plugin with a folder of its own can only have moved INSIDE
			// that folder (its main file was renamed). Matching on the file
			// name alone would borrow the version of any other plugin whose
			// main file happens to share it: `bar/index.php` for
			// `foo/index.php`.
			if ( $in_dir ) {
				if ( dirname( $candidate ) === $dir ) {
					return (string) ( $data['Version'] ?? '' );
				}

				continue;
			}

			if ( basename( $candidate ) === $basename ) {
				return (string) ( $data['Version'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * The version a package directory carries, read from its own header:
	 * the first top-level PHP file with a `Plugin Name`, or a theme's
	 * `style.css`. '' when there is none to read. Used for a directory that
	 * is not installed yet, so nothing WordPress lists can answer.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $dir  Directory, with no trailing slash.
	 */
	public static function version_in_dir( string $type, string $dir ): string {
		if ( ! is_dir( $dir ) ) {
			return '';
		}

		if ( 'theme' === $type ) {
			$style = $dir . '/style.css';

			if ( ! is_file( $style ) ) {
				return '';
			}

			$headers = get_file_data(
				$style,
				array(
					'Name'    => 'Theme Name',
					'Version' => 'Version',
				)
			);

			return trim( (string) ( $headers['Version'] ?? '' ) );
		}

		$files = glob( $dir . '/*.php' );

		foreach ( false === $files ? array() : $files as $file ) {
			$headers = get_file_data(
				$file,
				array(
					'Name'    => 'Plugin Name',
					'Version' => 'Version',
				)
			);

			if ( '' !== trim( (string) ( $headers['Name'] ?? '' ) ) ) {
				return trim( (string) ( $headers['Version'] ?? '' ) );
			}
		}

		return '';
	}

	/**
	 * Whether a package is live right now.
	 *
	 * @param array<string,mixed> $package `package_meta()` output (or a run package).
	 */
	public static function is_active( array $package ): bool {
		if ( 'theme' === ( $package['type'] ?? '' ) ) {
			$slug = (string) $package['slug'];

			return get_stylesheet() === $slug || get_template() === $slug;
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( (string) $package['file'] );
	}

	/**
	 * The version the update transient is offering for a package, for the
	 * hold filter - which runs before anything is installed, so the version
	 * cannot be read off disk yet.
	 *
	 * @param array<string,mixed> $package `package_meta()` output.
	 * @return string
	 */
	public static function offered_version( array $package ): string {
		$transient = get_site_transient( 'theme' === $package['type'] ? 'update_themes' : 'update_plugins' );

		if ( ! is_object( $transient ) || ! isset( $transient->response ) ) {
			return '';
		}

		$entry = ( (array) $transient->response )[ (string) $package['file'] ] ?? null;

		if ( is_array( $entry ) ) {
			return (string) ( $entry['new_version'] ?? '' );
		}

		return is_object( $entry ) ? (string) ( $entry->new_version ?? '' ) : '';
	}

	/**
	 * Directory names of every installed plugin and stylesheets of every
	 * installed theme, active or not.
	 *
	 * Glue for the "longest installed slug wins" rule in
	 * `Table_Detector::candidates()` and `Options_Diff::attributable()`: both
	 * are pure and take this list injected. A single-file plugin has no
	 * directory and so no slug. Never throws - an unreadable plugin list
	 * yields fewer rivals, and the core guards do not depend on it.
	 *
	 * @return array<int,string>
	 */
	public static function installed_slugs(): array {
		$slugs = array();

		try {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			foreach ( array_keys( (array) get_plugins() ) as $file ) {
				$dir = dirname( (string) $file );

				if ( '.' !== $dir && '' !== $dir && '/' !== $dir ) {
					$slugs[] = $dir;
				}
			}

			if ( function_exists( 'wp_get_themes' ) ) {
				foreach ( array_keys( (array) wp_get_themes() ) as $stylesheet ) {
					$slugs[] = (string) $stylesheet;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return array_values( array_unique( $slugs ) );
	}
}
