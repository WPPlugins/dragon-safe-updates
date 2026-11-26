<?php
/**
 * Uninstall routine.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

// WordPress runs `uninstall.php` without loading the plugin; `Paths` is the
// one class this needs, and it has no dependencies of its own.
if ( ! class_exists( __NAMESPACE__ . '\\Paths', false ) ) {
	require_once __DIR__ . '/class-paths.php';
}

/**
 * Uninstaller class.
 *
 * Everything `uninstall.php` does, as a class so its path logic can be tested
 * against a temporary uploads directory. Self-contained apart from `Paths`,
 * required above: WordPress runs `uninstall.php` without loading the plugin,
 * so nothing else here may depend on another class or constant of this
 * plugin.
 *
 * Two tiers. The mu-plugins loader and the cron hook always go - a loader
 * left behind would keep requiring files from a plugin that no longer exists.
 * Data goes only when the owner opted in ("Delete all data on uninstall"):
 * the snapshot store, the six tables, every option and transient, and the
 * per-user dismissals.
 */
final class Uninstaller {

	/**
	 * Every storage directory this plugin creates starts with this.
	 */
	private const STORAGE_PREFIX = 'dragon-safe-updates-';

	/**
	 * The snapshot store's directory under the uploads base, as
	 * `Storage::UPLOADS_DIR` names it.
	 */
	private const STORE_ROOT = 'dragon-safe-updates';

	/**
	 * Prefix of the directory a failed restore leaves beside a package, as
	 * `Storage::ASIDE_PREFIX` names it.
	 */
	private const ASIDE_PREFIX = '.dragonsafeupdates-failed-';

	/**
	 * Prefix of the directory a restore unpacks into beside a package, as
	 * `Storage::STAGING_PREFIX` names it.
	 */
	private const STAGING_PREFIX = '.dragonsafeupdates-restore-';

	/**
	 * Prefix of a private working folder in the system temp directory, as
	 * `Storage::WORKSPACE_PREFIX` names it.
	 */
	private const WORKSPACE_PREFIX = 'dragonsafeupdates-work-';

	/**
	 * Table basenames, as `Installer::TABLE_BASENAMES` lists them.
	 *
	 * @var array<int,string>
	 */
	private const TABLES = array( 'dsu_updates', 'dsu_snapshots', 'dsu_versions', 'dsu_fatals', 'dsu_jobs', 'dsu_job_log' );

	/**
	 * Run the uninstall.
	 *
	 * @param string $plugin_dir This plugin's directory, as `uninstall.php` sees it.
	 */
	public static function run( string $plugin_dir ): void {
		self::remove_loader( $plugin_dir );
		wp_clear_scheduled_hook( 'dragonsafeupdates_daily' );

		// Respect the site owner's data: nothing else is removed unless they
		// opted in, so a reinstall picks up exactly where it left off.
		if ( ! self::opted_in( get_option( 'dragonsafeupdates_delete_data_on_uninstall' ) ) ) {
			return;
		}

		// Read BEFORE the options are deleted: the directory's random name
		// lives in one of them.
		$uploads = wp_upload_dir( null, false );
		$basedir = (string) ( $uploads['basedir'] ?? '' );
		$root    = self::store_root( $basedir );
		$legacy  = self::storage_path( get_option( 'dragonsafeupdates_storage_dir' ), $basedir );

		// A store the site owner moved out of the web root with the
		// DRAGONSAFEUPDATES_STORAGE_DIR constant. Only the plugin's own
		// folder inside it is removed, never the owner's folder.
		$custom = defined( 'DRAGONSAFEUPDATES_STORAGE_DIR' ) && is_string( constant( 'DRAGONSAFEUPDATES_STORAGE_DIR' ) )
			? self::store_root( (string) constant( 'DRAGONSAFEUPDATES_STORAGE_DIR' ) )
			: null;

		foreach ( array( $root, $legacy, $custom ) as $store ) {
			if ( null !== $store ) {
				self::remove_tree( $store );
			}
		}

		// This site's private working folders an interrupted request left
		// in temp, named as `Storage::workspace_prefix()` names them; another
		// site sharing the temp directory keeps its own.
		$workspace_prefix = self::WORKSPACE_PREFIX . substr( hash( 'sha256', (string) home_url( '/' ) ), 0, 10 ) . '-';

		foreach ( array_unique( array( rtrim( (string) get_temp_dir(), '/\\' ), rtrim( (string) sys_get_temp_dir(), '/\\' ) ) ) as $temp ) {
			self::remove_work_dirs( $temp, $workspace_prefix, true );
		}

		foreach ( array_unique( array( Paths::plugins_root(), rtrim( (string) get_theme_root(), '/\\' ) ) ) as $root ) {
			self::remove_work_dirs( $root, self::ASIDE_PREFIX );
			self::remove_work_dirs( $root, self::STAGING_PREFIX );
		}

		self::remove_database_rows();
	}

	/**
	 * Whether a stored "delete data on uninstall" value is a clear opt-in.
	 * Only true, 1 and the words true, yes and on (any case) count; anything
	 * else keeps the data.
	 *
	 * @param mixed $value Stored option value.
	 */
	private static function opted_in( $value ): bool {
		if ( true === $value || 1 === $value ) {
			return true;
		}

		if ( ! is_string( $value ) ) {
			return false;
		}

		return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * `uploads/dragon-safe-updates`, resolved, or null when it is missing, a
	 * symlink, or does not resolve to a directory directly under the uploads
	 * base.
	 *
	 * @param string $basedir Uploads base directory.
	 */
	public static function store_root( string $basedir ): ?string {
		if ( '' === $basedir ) {
			return null;
		}

		$candidate = rtrim( $basedir, '/\\' ) . '/' . self::STORE_ROOT;
		$base      = realpath( $basedir );
		$path      = realpath( $candidate );

		if ( false === $base || false === $path || is_link( $candidate ) || ! is_dir( $path ) ) {
			return null;
		}

		if ( dirname( $path ) !== $base || basename( $path ) !== self::STORE_ROOT ) {
			return null;
		}

		return $path;
	}

	/**
	 * Remove the staging and moved-aside folders a restore left in a plugins
	 * or themes directory, and nothing else there.
	 *
	 * @param string $root     Directory to look in, with no trailing slash.
	 * @param string $prefix   Only entries starting with this are removed.
	 * @param bool   $own_only Only real folders owned by the user PHP runs as:
	 *                         a shared temp directory holds other users'
	 *                         entries under any name.
	 */
	private static function remove_work_dirs( string $root, string $prefix, bool $own_only = false ): void {
		if ( ! is_dir( $root ) || is_link( $root ) ) {
			return;
		}

		foreach ( (array) scandir( $root ) as $name ) {
			$name = (string) $name;

			if ( ! str_starts_with( $name, $prefix ) ) {
				continue;
			}

			$path = $root . '/' . $name;

			if ( $own_only ) {
				$stat = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished entry is a handled case.

				if ( ! is_array( $stat ) || 0040000 !== ( (int) $stat['mode'] & 0170000 ) || ( function_exists( 'posix_geteuid' ) && (int) posix_geteuid() !== (int) $stat['uid'] ) ) {
					continue;
				}
			}

			if ( is_link( $path ) ) {
				wp_delete_file( $path );

				continue;
			}

			self::remove_tree( $path );
		}
	}

	/**
	 * The absolute path of a store written directly under the uploads base
	 * by an earlier build, or null when the stored name is not one this
	 * plugin could have written.
	 *
	 * The option holds a BASENAME. It is only ever deleted when it starts
	 * with our prefix, holds no separator or `..`, and RESOLVES to a directory
	 * directly under the uploads base - so a tampered option cannot point the
	 * recursive delete at `uploads/` itself, or out of it through a symlink.
	 *
	 * @param mixed  $name    Value of the `dragonsafeupdates_storage_dir` option.
	 * @param string $basedir Uploads base directory.
	 */
	public static function storage_path( $name, string $basedir ): ?string {
		if ( ! is_string( $name ) || '' === $basedir
			|| ! str_starts_with( $name, self::STORAGE_PREFIX )
			|| strlen( $name ) === strlen( self::STORAGE_PREFIX )
			|| false !== strpbrk( $name, "/\\\0" )
			|| str_contains( $name, '..' )
		) {
			return null;
		}

		$base = realpath( $basedir );
		$path = realpath( rtrim( $basedir, '/\\' ) . '/' . $name );

		if ( false === $base || false === $path || ! is_dir( $path ) ) {
			return null;
		}

		if ( dirname( $path ) !== $base || basename( $path ) !== $name ) {
			return null;
		}

		return $path;
	}

	/**
	 * Remove the mu-plugins loader, but only when its baked-in path stamp is
	 * THIS plugin's directory: a shared mu-plugins directory can hold another
	 * install's copy under the same basename.
	 *
	 * @param string $plugin_dir This plugin's directory.
	 */
	private static function remove_loader( string $plugin_dir ): void {
		$loader = Paths::mu_plugins_root() . '/dragon-safe-updates-loader.php';

		if ( ! is_file( $loader ) ) {
			return;
		}

		$contents = (string) file_get_contents( $loader ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file identity check, not a remote fetch.

		if ( 1 !== preg_match( "/define\\(\\s*'DRAGONSAFEUPDATES_LOADER_PLUGIN_DIR',\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*\\);/", $contents, $matches ) ) {
			return;
		}

		if ( rtrim( stripslashes( $matches[1] ), '/\\' ) === rtrim( $plugin_dir, '/\\' ) ) {
			wp_delete_file( $loader );
		}
	}

	/**
	 * Tables, options, transients and user meta.
	 */
	private static function remove_database_rows(): void {
		global $wpdb;

		foreach ( self::TABLES as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables on uninstall.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
		}

		$patterns = array(
			'dragonsafeupdates\_%',
			'\_transient\_dragonsafeupdates\_%',
			'\_transient\_timeout\_dragonsafeupdates\_%',
			'\_site\_transient\_dragonsafeupdates\_%',
			'\_site\_transient\_timeout\_dragonsafeupdates\_%',
		);

		foreach ( $patterns as $pattern ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing the plugin's own options on uninstall; the pattern is a literal from the list above, already LIKE-escaped.
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '{$pattern}'" );
		}

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		delete_metadata( 'user', 0, 'dragonsafeupdates_dismissed', '', true );
		delete_metadata( 'user', 0, 'dragonsafeupdates_notices_seen', '', true );
	}

	/**
	 * Delete a directory tree without ever following a symlink.
	 *
	 * @param string $dir Absolute path, already validated by `storage_path()`.
	 */
	private static function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- The plugin's own snapshot store, validated above; WP_Filesystem's recursive delete follows symlinks.
				@rmdir( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- See note above.
				@unlink( $item->getPathname() );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- See note above.
		@rmdir( $dir );
	}
}
