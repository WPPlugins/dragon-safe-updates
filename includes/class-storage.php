<?php
/**
 * Snapshot file storage.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Storage class.
 *
 * Snapshots hold a plugin/theme's files, its tables and the options, taken
 * right before an update runs. Every file in the store is ENCRYPTED
 * (`Sealed_File`, key in `Vault`): that is the control, because a web
 * server that ignores `.htaccess` (nginx) serves anything under uploads to
 * whoever has the URL. The store lives in `uploads/dragon-safe-updates/`,
 * resolved through `wp_upload_dir()`, or under the directory the site owner
 * names in the `DRAGONSAFEUPDATES_STORAGE_DIR` constant (outside the web
 * root), inside a randomly named subdirectory. Every level also carries an
 * empty `index.php` and a deny-all `.htaccess`, and the random name stops a
 * guessed URL; both are defence in depth. Never PHP.
 *
 * Plaintext exists only in a private working folder (`workspace()`): a
 * fresh 0700 directory in the system temp directory, never inside the
 * WordPress tree, made for one operation and removed after it.
 *
 * Package source is never extracted under uploads or `wp-content/upgrade/`.
 * The change-risk preview and the History diff read ZIPs in memory. A
 * restore unpacks a snapshot into a hidden staging folder beside the
 * package (`staging_dir()`) and renames it into place, with the live folder
 * waiting beside it (`aside_dir()`) until the restore has succeeded.
 */
class Storage {

	/**
	 * The snapshot store's directory under the uploads base.
	 */
	public const UPLOADS_DIR = 'dragon-safe-updates';

	/**
	 * The wp-config constant that moves the store out of uploads.
	 */
	public const ROOT_CONSTANT = 'DRAGONSAFEUPDATES_STORAGE_DIR';

	/**
	 * Prefix of a private working folder in the system temp directory.
	 */
	public const WORKSPACE_PREFIX = 'dragonsafeupdates-work-';

	/**
	 * Prefix of the directory a live package is moved aside to while a
	 * restore swaps it, beside the package itself. A dot directory:
	 * `get_plugins()` and the theme scan both skip one.
	 */
	public const ASIDE_PREFIX = '.dragonsafeupdates-failed-';

	/**
	 * Prefix of the directory a restore unpacks a snapshot into, beside the
	 * package, before renaming it into place. A dot directory, like
	 * `ASIDE_PREFIX`.
	 */
	public const STAGING_PREFIX = '.dragonsafeupdates-restore-';

	/**
	 * What the store's directory name must look like to be used.
	 */
	private const NAME_PATTERN = '/^dragon-safe-updates-[A-Za-z0-9]{8,64}$/';

	/**
	 * File extensions the plugin writes to the storage directory.
	 *
	 * @var array<string>
	 */
	private const ALLOWED_EXTENSIONS = array( '.zip', '.sql.gz', '.json.gz', '.json' );

	/**
	 * Pattern a relative subdirectory path passed to `subdir()` must match:
	 * one or more segments, each starting with an alphanumeric, no `..`, no
	 * leading slash, no backslash, no null byte.
	 */
	private const SUBDIR_PATTERN = '/^[a-z0-9][a-z0-9_-]*(\/[a-z0-9][a-z0-9_-]*)*$/i';

	/**
	 * Check a filename is a plain name the plugin could have written.
	 *
	 * @param string $filename Candidate name.
	 * @return bool
	 */
	public static function is_safe_filename( string $filename ): bool {
		if ( '' === $filename ) {
			return false;
		}

		// A null byte can truncate the name inside lower level file calls, making a
		// rejected extension look accepted.
		if ( str_contains( $filename, "\0" ) ) {
			return false;
		}

		if ( str_contains( $filename, '/' ) || str_contains( $filename, '\\' ) ) {
			return false;
		}

		if ( str_contains( $filename, '..' ) ) {
			return false;
		}

		if ( basename( $filename ) !== $filename ) {
			return false;
		}

		$lower = strtolower( $filename );

		foreach ( self::ALLOWED_EXTENSIONS as $extension ) {
			if ( str_ends_with( $lower, $extension ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the absolute path to the storage directory, creating it if needed.
	 *
	 * @return string Directory path with a trailing slash.
	 */
	public function directory(): string {
		$root = self::root();

		if ( ! is_dir( $root ) ) {
			wp_mkdir_p( $root );
		}

		$this->write_guards( $root );

		$name = get_option( Installer::STORAGE_DIR_OPTION, '' );

		// Used as a path segment, so it is held to the shape this class
		// writes. Anything else (`..`, an absolute path, a name with no
		// random part) is replaced, never followed: the guards below are
		// written into whatever directory this resolves to.
		if ( ! is_string( $name ) || 1 !== preg_match( self::NAME_PATTERN, $name ) ) {
			// The random segment is defence in depth; the control is that
			// every file under it is encrypted.
			$name = 'dragon-safe-updates-' . wp_generate_password( 16, false, false );
			update_option( Installer::STORAGE_DIR_OPTION, $name );
		}

		$path = $root . $name . '/';

		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}

		$this->write_guards( $path );

		return $path;
	}

	/**
	 * `uploads/dragon-safe-updates/`, resolved through `wp_upload_dir()`.
	 *
	 * @return string Directory path with a trailing slash.
	 */
	public static function uploads_root(): string {
		$uploads = wp_upload_dir();

		return trailingslashit( (string) $uploads['basedir'] ) . self::UPLOADS_DIR . '/';
	}

	/**
	 * Where the store lives: under the directory named by
	 * `DRAGONSAFEUPDATES_STORAGE_DIR` when it is usable, otherwise under
	 * uploads.
	 *
	 * @return string Directory path with a trailing slash.
	 */
	public static function root(): string {
		$custom = self::custom_root();

		return null === $custom ? self::uploads_root() : $custom;
	}

	/**
	 * The store under `DRAGONSAFEUPDATES_STORAGE_DIR`, or null when the
	 * constant is not set or not usable (`custom_root_problem()`).
	 *
	 * @return string|null Directory path with a trailing slash.
	 */
	public static function custom_root(): ?string {
		return null === self::custom_root_problem() && defined( self::ROOT_CONSTANT )
			? rtrim( (string) constant( self::ROOT_CONSTANT ), '/\\' ) . '/' . self::UPLOADS_DIR . '/'
			: null;
	}

	/**
	 * Why `DRAGONSAFEUPDATES_STORAGE_DIR` is not used: `unset`,
	 * `not_absolute`, `missing` (no such directory) or `not_writable`. Null
	 * when it is set and usable.
	 */
	public static function custom_root_problem(): ?string {
		if ( ! defined( self::ROOT_CONSTANT ) ) {
			return 'unset';
		}

		$dir = constant( self::ROOT_CONSTANT );

		if ( ! is_string( $dir ) || ! self::is_absolute( $dir ) ) {
			return 'not_absolute';
		}

		if ( ! is_dir( $dir ) ) {
			return 'missing';
		}

		return wp_is_writable( $dir ) ? null : 'not_writable';
	}

	/**
	 * A fresh private working folder for plaintext copies, or null when there
	 * is nowhere safe to make one.
	 *
	 * Tried in order: `get_temp_dir()`, then PHP's system temp directory,
	 * the same places core downloads update packages to. Never the store
	 * itself, wherever `DRAGONSAFEUPDATES_STORAGE_DIR` puts it. Any candidate
	 * inside the WordPress tree (core, wp-content, uploads) is skipped,
	 * because a web server may serve it. The folder is created with
	 * mode 0700. The caller removes it with `remove_tree()` when done.
	 *
	 * @return string|null Directory path with a trailing slash.
	 */
	public static function workspace(): ?string {
		foreach ( self::workspace_bases() as $base ) {
			$path = $base . self::workspace_prefix() . bin2hex( random_bytes( 8 ) );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.PHP.NoSilencedErrors.Discouraged -- A private 0700 folder; wp_mkdir_p() would apply the site's looser directory mode.
			if ( @mkdir( $path, 0700 ) ) {
				return $path . '/';
			}
		}

		return null;
	}

	/**
	 * This site's workspace name prefix: the shared prefix plus a tag from
	 * the site address, so two sites sharing one temp directory never sweep
	 * or uninstall each other's working folders.
	 */
	public static function workspace_prefix(): string {
		return self::WORKSPACE_PREFIX . substr( hash( 'sha256', (string) home_url( '/' ) ), 0, 10 ) . '-';
	}

	/**
	 * Whether a path is a real directory, not a link, owned by the user PHP
	 * runs as. A shared temp directory is sticky, so nobody else can rename
	 * or replace an entry this user owns, and a 0700 folder admits nobody
	 * else: only such a folder is safe to delete recursively there.
	 *
	 * @param string $path Path.
	 */
	public static function is_own_private_dir( string $path ): bool {
		$stat = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished entry is a handled case.

		if ( ! is_array( $stat ) || 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
			return false;
		}

		$uid = self::process_uid();

		return null === $uid || (int) $stat['uid'] === $uid;
	}

	/**
	 * The user id PHP runs as, or null when it cannot be told (Windows).
	 */
	private static function process_uid(): ?int {
		static $uid = false;

		if ( false !== $uid ) {
			return $uid;
		}

		$uid = null;

		if ( function_exists( 'posix_geteuid' ) ) {
			$uid = (int) posix_geteuid();
		} else {
			$probe = @tempnam( sys_get_temp_dir(), 'dsu' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure means the owner cannot be told.

			if ( is_string( $probe ) && '' !== $probe ) {
				$owner = @fileowner( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- As above.
				wp_delete_file( $probe );
				$uid = ( false === $owner || ( 0 === $owner && '\\' === DIRECTORY_SEPARATOR ) ) ? null : (int) $owner;
			}
		}

		return $uid;
	}

	/**
	 * Directories a workspace may be made in: existing, writable and
	 * outside the WordPress tree.
	 *
	 * @param array<int,string>|null $candidates Directories to consider; the
	 *                                           ones above when null.
	 * @return array<int,string> Paths with a trailing slash.
	 */
	public static function workspace_bases( ?array $candidates = null ): array {
		if ( null === $candidates ) {
			$candidates = array( (string) get_temp_dir(), (string) sys_get_temp_dir() );
		}

		$bases  = array();
		$stores = array();

		// Never inside a snapshot store, wherever WP_TEMP_DIR points.
		foreach ( array( self::uploads_root(), (string) self::custom_root() ) as $store ) {
			$store_real = '' === $store ? false : realpath( $store );

			if ( false !== $store_real ) {
				$stores[] = rtrim( $store_real, '/\\' );
			}
		}

		foreach ( $candidates as $candidate ) {
			$real = '' === $candidate ? false : realpath( $candidate );

			if ( false === $real || ! is_dir( $real ) || ! wp_is_writable( $real ) || self::is_inside_wordpress( $real ) ) {
				continue;
			}

			foreach ( $stores as $store_real ) {
				if ( $real === $store_real || str_starts_with( $real, $store_real . '/' ) || str_starts_with( $real, $store_real . '\\' ) ) {
					continue 2;
				}
			}

			$bases[] = rtrim( $real, '/\\' ) . '/';
		}

		return array_values( array_unique( $bases ) );
	}

	/**
	 * Whether a directory is inside the WordPress tree: under core's root,
	 * wp-content, the plugins directory or uploads.
	 *
	 * @param string $dir Directory (resolved or not).
	 */
	public static function is_inside_wordpress( string $dir ): bool {
		$real = realpath( $dir );

		if ( false === $real ) {
			return true;
		}

		$uploads = wp_upload_dir( null, false );

		foreach ( array( Paths::core_root(), Paths::content_root(), Paths::plugins_root(), (string) ( $uploads['basedir'] ?? '' ) ) as $root ) {
			$root_real = '' === $root ? false : realpath( $root );

			if ( false === $root_real ) {
				continue;
			}

			$root_real = rtrim( $root_real, '/\\' );

			if ( $real === $root_real || str_starts_with( $real, $root_real . '/' ) || str_starts_with( $real, $root_real . '\\' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a path is absolute (POSIX, or a Windows drive or UNC path). PURE.
	 *
	 * @param string $path Path.
	 */
	public static function is_absolute( string $path ): bool {
		return str_starts_with( $path, '/' ) || 1 === preg_match( '#^([A-Za-z]:[\\\\/]|\\\\\\\\)#', $path );
	}

	/**
	 * Where a live package directory waits while a restore swaps it: a
	 * fresh, not-yet-existing path BESIDE the package, in the same plugins
	 * or themes directory.
	 *
	 * Not under `wp-content/upgrade/`. WordPress empties that directory
	 * before it unpacks any package, so an update starting anywhere on the
	 * site (a background one included) would delete the only copy of the
	 * live files in the middle of a swap, and whatever a failed swap left
	 * behind for the owner to move back. A move within one directory is
	 * also a rename on one filesystem, so it cannot half-copy.
	 *
	 * @param string $target_dir The live package directory.
	 * @param string $slug       Package slug.
	 * @return string Absolute path, with no trailing slash.
	 */
	public static function aside_dir( string $target_dir, string $slug ): string {
		return dirname( rtrim( $target_dir, '/\\' ) ) . '/' . self::ASIDE_PREFIX . self::slug_dir( $slug ) . '-' . time() . '-' . wp_generate_password( 12, false, false );
	}

	/**
	 * Where a restore unpacks a snapshot before renaming it into place: a
	 * fresh, not-yet-existing path BESIDE the package, so the rename stays
	 * within one directory on one filesystem and the live directory is
	 * untouched until the unpack has fully succeeded.
	 *
	 * @param string $target_dir The live package directory.
	 * @param string $slug       Package slug.
	 * @return string Absolute path, with no trailing slash.
	 */
	public static function staging_dir( string $target_dir, string $slug ): string {
		return dirname( rtrim( $target_dir, '/\\' ) ) . '/' . self::STAGING_PREFIX . self::slug_dir( $slug ) . '-' . time() . '-' . wp_generate_password( 12, false, false );
	}

	/**
	 * Whether a slug can be a package's directory name at all.
	 *
	 * '' and '.' are what a single-file plugin (`hello.php`, no directory)
	 * yields, and resolving either against the plugins root gives the WHOLE
	 * plugins directory - which would then be zipped, or swapped out on a
	 * restore. A separator or `..` has no business in a directory name.
	 *
	 * @param string $slug Candidate slug.
	 */
	public static function is_package_slug( string $slug ): bool {
		return '' !== $slug && '.' !== $slug && '..' !== $slug && false === strpbrk( $slug, "/\\\0" );
	}

	/**
	 * The storage directory name for a package slug. PURE.
	 *
	 * WordPress accepts plugin directories `subdir()` does not - `Acme.Forms`,
	 * `acme forms`, `_acme` - and refusing them left those packages with no
	 * snapshot at all. The name is the slug lower-cased and reduced to
	 * `[a-z0-9_-]`, plus the first 8 hex of the RAW slug's sha1 so two slugs
	 * that reduce to the same text never share a directory. The raw slug
	 * stays in the database row; this is only ever a path segment.
	 *
	 * @param string $slug Raw package slug.
	 */
	public static function slug_dir( string $slug ): string {
		$clean = trim( (string) preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( $slug ) ), '-_' );

		if ( '' === $clean ) {
			$clean = 'package';
		}

		return substr( $clean, 0, 80 ) . '-' . substr( sha1( $slug ), 0, 8 );
	}

	/**
	 * Check a relative subdirectory path is a plain, traversal-free path
	 * `subdir()` could safely create - one or more `/`-separated segments,
	 * each starting with an alphanumeric and containing only alphanumerics,
	 * `_` and `-`. This rejects `..`, a leading slash or backslash, and a
	 * null byte, none of which can appear in a segment matching the pattern.
	 *
	 * @param string $rel Candidate relative path.
	 * @return bool
	 */
	public static function is_safe_subdir( string $rel ): bool {
		return 1 === preg_match( self::SUBDIR_PATTERN, $rel );
	}

	/**
	 * Get (creating if needed) a named subdirectory inside the storage
	 * directory, guarded the same way the top level is.
	 *
	 * @param string $rel Relative subdirectory path, e.g. `run-123` or
	 *                    `run-123/files`.
	 * @return string Absolute path with a trailing slash.
	 * @throws \InvalidArgumentException When `$rel` is not a plain relative path.
	 */
	public function subdir( string $rel ): string {
		if ( ! self::is_safe_subdir( $rel ) ) {
			throw new \InvalidArgumentException( 'Storage::subdir() expects a plain relative path.' );
		}

		$path = $this->directory() . $rel . '/';

		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}

		// Every level, not just the top: the directory's random name is the
		// real protection, and a listing of `snapshots/plugin/` would hand
		// out the names of everything beneath it.
		$level = $this->directory();

		foreach ( explode( '/', $rel ) as $segment ) {
			$level .= $segment . '/';

			if ( is_dir( $level ) ) {
				$this->write_guards( $level );
			}
		}

		return $path;
	}

	/**
	 * Entries in the store's `tmp/` older than this are swept (`sweep_tmp()`).
	 */
	public const TMP_MAX_AGE = HOUR_IN_SECONDS;

	/**
	 * The previous files of a failed restore swap are evidence, and the only
	 * copy of what was live; they get a week before they are swept.
	 */
	public const FAILED_MAX_AGE = 7 * DAY_IN_SECONDS;

	/**
	 * Sweep the store's own `tmp/`, where older versions unpacked, and the
	 * staging and moved-aside folders a restore left beside a package:
	 * leftovers of a request that was interrupted. A staging folder goes
	 * after `TMP_MAX_AGE`; a moved-aside one holds the only copy of what was
	 * live and goes after `FAILED_MAX_AGE`. Nothing else ever removes them, and
	 * they hold full copies of plugin source. Beside a package only entries
	 * this plugin named are touched, guard files stay, and a symlink is
	 * unlinked, never followed.
	 *
	 * @param int $now Unix time.
	 * @return array{removed:array<int,string>,failed:array<int,string>} Basenames removed; `failed` are `*-failed-*` directories.
	 */
	public function sweep_tmp( int $now ): array {
		$swept = array(
			'removed' => array(),
			'failed'  => array(),
		);

		$swept = $this->sweep_dir( $this->directory() . 'tmp/', '', $now, $swept );

		// This site's private working folders an interrupted request left
		// in temp: only real folders this user owns (a shared temp
		// directory holds other users' entries under any name).
		foreach ( self::workspace_bases() as $base ) {
			$swept = $this->sweep_dir( $base, self::workspace_prefix(), $now, $swept, true );
		}

		// What a restore left beside a package: a staging copy after an
		// hour, the previous files of a failed swap after a week.
		foreach ( self::package_roots() as $root ) {
			foreach ( array( self::STAGING_PREFIX, self::ASIDE_PREFIX ) as $prefix ) {
				$swept = $this->sweep_dir( trailingslashit( $root ), $prefix, $now, $swept );
			}
		}

		return $swept;
	}

	/**
	 * The plugins directory and every theme root.
	 *
	 * @return array<int,string>
	 */
	public static function package_roots(): array {
		$roots = array( Paths::plugins_root() );

		foreach ( isset( $GLOBALS['wp_theme_directories'] ) ? (array) $GLOBALS['wp_theme_directories'] : array() as $dir ) {
			$roots[] = (string) $dir;
		}

		try {
			$roots[] = (string) get_theme_root();
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
		}

		return array_values( array_unique( array_filter( array_map( static fn( string $root ): string => rtrim( $root, '/\\' ), $roots ), 'strlen' ) ) );
	}

	/**
	 * How old a file in the store must be before it is treated as
	 * abandoned when no snapshot row points at it.
	 */
	public const ORPHAN_MAX_AGE = DAY_IN_SECONDS;

	/**
	 * Remove snapshot files no row points at: left by a snapshot whose row
	 * did not insert, or by a delete whose file would not unlink. Nothing
	 * else ever finds them, and they count against the disk but not
	 * against the storage cap.
	 *
	 * @param array<int,string> $referenced Absolute paths the snapshot rows name.
	 * @param int               $now        Unix time.
	 * @return array<int,string> Absolute paths removed.
	 */
	public function sweep_orphans( array $referenced, int $now ): array {
		$root = $this->directory() . 'snapshots/';

		if ( ! is_dir( $root ) ) {
			return array();
		}

		$keep    = array_fill_keys( array_map( 'strval', $referenced ), true );
		$removed = array();

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $items as $item ) {
			$path = (string) $item->getPathname();
			$name = (string) $item->getFilename();

			if ( $item->isLink() || ! $item->isFile() || in_array( $name, array( 'index.php', '.htaccess' ), true ) || isset( $keep[ $path ] ) ) {
				continue;
			}

			// A manifest belongs to its zip.
			if ( str_ends_with( $name, '.manifest.json' ) && isset( $keep[ substr( $path, 0, -strlen( '.manifest.json' ) ) . '.zip' ] ) ) {
				continue;
			}

			$mtime = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished entry is a handled case.

			if ( $mtime <= 0 || $now - $mtime <= self::ORPHAN_MAX_AGE ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- This plugin's own file in its own store; one that still will not unlink is tried again tomorrow.
			if ( @unlink( $path ) ) {
				$removed[] = $path;
			}
		}

		return $removed;
	}

	/**
	 * One directory's part of `sweep_tmp()`.
	 *
	 * @param string                                                  $dir    Directory, with a trailing slash.
	 * @param string                                                  $prefix Only entries starting with this are swept; '' for all.
	 * @param int                                                     $now    Unix time.
	 * @param array{removed:array<int,string>,failed:array<int,string>} $swept  Results so far.
	 * @param bool                                                    $own_only Only real folders this user owns (`is_own_private_dir()`).
	 * @return array{removed:array<int,string>,failed:array<int,string>}
	 */
	private function sweep_dir( string $dir, string $prefix, int $now, array $swept, bool $own_only = false ): array {
		if ( ! is_dir( $dir ) ) {
			return $swept;
		}

		foreach ( (array) scandir( $dir ) as $name ) {
			$name = (string) $name;

			if ( in_array( $name, array( '.', '..', 'index.php', '.htaccess' ), true ) || ( '' !== $prefix && ! str_starts_with( $name, $prefix ) ) ) {
				continue;
			}

			$path = $dir . $name;

			if ( $own_only && ! self::is_own_private_dir( $path ) ) {
				continue;
			}

			$failed = is_dir( $path ) && ! is_link( $path ) && str_contains( $name, '-failed-' );
			$mtime  = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished entry is a handled case.

			if ( $mtime <= 0 || $now - $mtime <= ( $failed ? self::FAILED_MAX_AGE : self::TMP_MAX_AGE ) ) {
				continue;
			}

			self::remove_tree( $path );

			if ( ! file_exists( $path ) && ! is_link( $path ) ) {
				$swept[ $failed ? 'failed' : 'removed' ][] = $name;
			}
		}

		return $swept;
	}

	/**
	 * Delete a file, a symlink (without following it) or a directory tree.
	 * The one recursive delete for this plugin's own files and folders: the
	 * store's contents, a moved-aside package folder, and the partial
	 * package folder a failed restore leaves behind.
	 *
	 * @param string $path Absolute path.
	 */
	public static function remove_tree( string $path ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Paths this plugin created or moved aside itself (see above); WP_Filesystem's recursive delete follows symlinks.
		if ( is_link( $path ) || is_file( $path ) ) {
			@unlink( $path );

			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
		}

		@rmdir( $path );
		// phpcs:enable
	}

	/**
	 * Free space on the volume holding the storage directory.
	 *
	 * @return int|null Bytes free, or null when it cannot be determined
	 *                   (e.g. `disk_free_space()` disabled on the host).
	 */
	public function free_bytes(): ?int {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}

		$bytes = @disk_free_space( $this->directory() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts disable this function; failure is reported as null, not a warning.

		return false === $bytes ? null : (int) $bytes;
	}

	/**
	 * Whether the directory carries both guard files.
	 *
	 * @param string $path Directory path.
	 * @return bool
	 */
	public function is_guarded( string $path ): bool {
		return file_exists( $path . 'index.php' ) && file_exists( $path . '.htaccess' );
	}

	/**
	 * Whether a guard file is already in place with the right content: an
	 * `index.php` must be empty (older versions wrote a PHP comment into
	 * it), and an `.htaccess` must carry the 2.4 denial.
	 *
	 * @param string $file     Guard file path.
	 * @param string $contents What it should hold.
	 */
	private static function guard_is_current( string $file, string $contents ): bool {
		if ( ! is_file( $file ) ) {
			return false;
		}

		if ( '' === $contents ) {
			return 0 === (int) filesize( $file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the plugin's own five-line local guard file, not a remote resource.
		return str_contains( (string) file_get_contents( $file ), 'Require all denied' );
	}

	/**
	 * Drop the guard files that block casual directory access.
	 *
	 * Written with the stream functions rather than WP_Filesystem, which returns
	 * false on hosts without direct write access and would leave snapshot files
	 * sitting in an unguarded, web-reachable directory with nothing said.
	 *
	 * @param string $path Directory path.
	 */
	private function write_guards( string $path ): void {
		// Both denial syntaxes: Apache 2.4 without mod_access_compat ignores the
		// 2.2 Order/Deny lines, which alone would leave the directory servable.
		$htaccess = "Order Deny,Allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n";

		// An EMPTY index.php: it stops a directory listing without putting
		// any PHP code under uploads.
		$guards = array(
			'index.php' => '',
			'.htaccess' => $htaccess,
		);

		foreach ( $guards as $file => $contents ) {
			if ( self::guard_is_current( $path . $file, $contents ) ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- See note above; WP_Filesystem failing silently here is a security problem.
			$handle = fopen( $path . $file, 'wb' );

			if ( false === $handle ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See note above.
			fwrite( $handle, $contents );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See note above.
			fclose( $handle );
		}
	}
}
