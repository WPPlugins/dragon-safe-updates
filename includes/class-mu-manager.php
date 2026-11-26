<?php
/**
 * Installs and removes the mu-plugins loader.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the fatal-watcher / probe-force-activation loader file in mu-plugins.
 */
class Mu_Manager {

	private const BASENAME = 'dragon-safe-updates-loader.php';

	/**
	 * Option mirroring the last `status()` result, so admin screens can show
	 * it without re-reading the loader file on every page load.
	 */
	private const STATUS_OPTION = 'dragonsafeupdates_mu_status';

	/**
	 * The plugin version whose loader was last checked against the one in
	 * mu-plugins. A plugin update does not run the activation hook, so this
	 * is what tells a new version that the installed loader may be older.
	 */
	private const VERSION_OPTION = 'dragonsafeupdates_loader_version';

	/**
	 * Absolute path of the installed loader.
	 */
	public static function path(): string {
		return trailingslashit( Paths::mu_plugins_root() ) . self::BASENAME;
	}

	/**
	 * The loader contents with this installation's plugin path baked in.
	 */
	public static function template(): string {
		$template = (string) file_get_contents( DRAGONSAFEUPDATES_PLUGIN_DIR . 'mu-loader/' . self::BASENAME ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local template file.
		$literal  = "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), DRAGONSAFEUPDATES_PLUGIN_DIR ) . "'";

		return str_replace(
			'// DRAGONSAFEUPDATES_DIR_PLACEHOLDER.',
			"define( 'DRAGONSAFEUPDATES_LOADER_PLUGIN_DIR', " . $literal . ' );',
			$template
		);
	}

	/**
	 * Install (or refresh) the loader.
	 *
	 * @return true|\WP_Error
	 */
	public static function install() {
		global $wp_filesystem;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! WP_Filesystem() ) {
			self::status();

			return new \WP_Error( 'dragonsafeupdates_fs', __( 'Could not access the filesystem to install the update-safety loader.', 'dragon-safe-updates' ) );
		}

		$target = self::path();
		$dir    = dirname( $target );

		if ( ! $wp_filesystem->is_dir( $dir ) && ! $wp_filesystem->mkdir( $dir ) ) {
			self::status();

			return new \WP_Error( 'dragonsafeupdates_fs', __( 'Could not create the mu-plugins directory.', 'dragon-safe-updates' ) );
		}

		if ( ! $wp_filesystem->put_contents( $target, self::template(), FS_CHMOD_FILE ) ) {
			self::status();

			return new \WP_Error( 'dragonsafeupdates_fs', __( 'Could not write the update-safety loader.', 'dragon-safe-updates' ) );
		}

		self::status();

		return true;
	}

	/**
	 * Rewrite the installed loader when it is this installation's and is not
	 * the loader this version ships. A loader that was removed stays removed,
	 * and another installation's copy is left alone.
	 *
	 * @return bool True when the loader was rewritten.
	 */
	public static function refresh_own(): bool {
		if ( ! self::is_outdated() ) {
			return false;
		}

		return true === self::install();
	}

	/**
	 * Run `refresh_own()` once per plugin version.
	 *
	 * @param string $version The running plugin version.
	 */
	public static function refresh_on_upgrade( string $version ): void {
		if ( get_option( self::VERSION_OPTION ) === $version ) {
			return;
		}

		self::refresh_own();

		// A write that failed leaves the older loader in place: not recorded,
		// so the next request tries again.
		if ( ! self::is_outdated() ) {
			update_option( self::VERSION_OPTION, $version );
		}
	}

	/**
	 * Whether the installed loader is ours and differs from the template.
	 */
	private static function is_outdated(): bool {
		$target = self::path();

		if ( ! is_file( $target ) ) {
			return false;
		}

		$current = (string) file_get_contents( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file comparison.
		$stamped = self::stamped_dir( $current );

		if ( null === $stamped || rtrim( DRAGONSAFEUPDATES_PLUGIN_DIR, '/' ) !== $stamped ) {
			return false;
		}

		return self::template() !== $current;
	}

	/**
	 * Remove the loader.
	 */
	public static function remove(): bool {
		$target = self::path();

		if ( file_exists( $target ) ) {
			wp_delete_file( $target );
		}

		$removed = ! file_exists( $target );

		self::status();

		return $removed;
	}

	/**
	 * Remove the loader only when it is stamped with THIS plugin's directory.
	 *
	 * Deactivation uses this rather than `remove()`: a shared mu-plugins
	 * directory can hold another install's copy under the same basename, and
	 * deactivating here must not take that site's protection away.
	 *
	 * @return bool True when no loader of ours remains.
	 */
	public static function remove_own(): bool {
		$target = self::path();

		if ( ! is_file( $target ) ) {
			self::status();

			return true;
		}

		$stamped = self::stamped_dir( (string) file_get_contents( $target ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file identity check.

		if ( null === $stamped || rtrim( DRAGONSAFEUPDATES_PLUGIN_DIR, '/' ) !== $stamped ) {
			return true;
		}

		return self::remove();
	}

	/**
	 * `installed` | `missing` | `stale` | `unwritable`. Mirrors the result
	 * into `STATUS_OPTION` on every call.
	 *
	 * `stale` means the loader file exists but was stamped for a different
	 * plugin directory than this installation's (e.g. the plugin was moved
	 * or reinstalled at a different path without reinstalling the loader).
	 * `unwritable` means the loader is missing and the mu-plugins directory
	 * cannot be created/written, so a plain `install()` retry will not help.
	 */
	public static function status(): string {
		$target = self::path();

		if ( ! file_exists( $target ) ) {
			$status = self::mu_plugins_dir_writable() ? 'missing' : 'unwritable';
			update_option( self::STATUS_OPTION, $status );

			return $status;
		}

		$current = (string) file_get_contents( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file comparison.
		$stamped = self::stamped_dir( $current );
		$status  = ( null !== $stamped && rtrim( DRAGONSAFEUPDATES_PLUGIN_DIR, '/' ) === $stamped ) ? 'installed' : 'stale';

		update_option( self::STATUS_OPTION, $status );

		return $status;
	}

	/**
	 * Whether the mu-plugins directory (or, when it doesn't exist yet, its
	 * parent) is writable, i.e. whether `install()` has a chance of success.
	 */
	private static function mu_plugins_dir_writable(): bool {
		$dir = dirname( self::path() );

		if ( is_dir( $dir ) ) {
			return is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- No WordPress filesystem abstraction is loaded at this point; a plain writability probe.
		}

		$parent = dirname( $dir );

		return is_dir( $parent ) && is_writable( $parent ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Same rationale as above.
	}

	/**
	 * Extract the plugin directory baked into an installed loader's stamp, or
	 * null when the file has no recognisable stamp at all.
	 *
	 * @param string $contents Loader file contents.
	 */
	private static function stamped_dir( string $contents ): ?string {
		if ( ! preg_match( "/define\\(\\s*'DRAGONSAFEUPDATES_LOADER_PLUGIN_DIR',\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*\\);/", $contents, $matches ) ) {
			return null;
		}

		return rtrim( stripslashes( $matches[1] ), '/' );
	}
}
