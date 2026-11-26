<?php
/**
 * Snapshot orchestration: create, restore and delete.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot class.
 *
 * The facade the update engine (Task 11) and the admin rollback action
 * (Task 15) call - it composes `Storage`, `Zipper`, `Table_Detector`,
 * `Table_Dump` and `Options_Snapshot` into one pre-update snapshot and one
 * rollback, and owns the `dsu_snapshots` row's lifecycle via
 * `Snapshot_Store`.
 *
 * `tables`, the row's one JSON column, is shaped:
 * `{"candidates":[{"name":..,"rows":..,"bytes":..,"update_time":..,
 * "path"|"skipped_reason":..}, ...], "tables_bytes":int, "options_bytes":int}`
 * - one entry per table `Table_Detector::candidates()` considered owned by
 * the package, `path` (the shared tables dump file) when it was actually
 * dumped or `skipped_reason` when it wasn't. `dumped_tables()` reads this to
 * tell `restore_tables()` which names it's safe to ask `Table_Dump::restore()`
 * for - passing a name absent from the dump is a silent no-op there, not an
 * error, so filtering first is what makes "restore what was actually saved"
 * happen instead of "silently restore nothing".
 */
class Snapshot {

	/**
	 * Bytes in a megabyte, for turning the `*_cap_mb` settings into the byte
	 * caps `Zipper`/`Table_Dump`/`Options_Snapshot` take.
	 */
	private const BYTES_PER_MB = 1024 * 1024;

	/**
	 * Storage accessor.
	 *
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * Settings accessor.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Snapshot row store.
	 *
	 * @var Snapshot_Store
	 */
	private Snapshot_Store $store;

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * `Zipper::zip_dir()` by default; overridable so tests can stub the
	 * heavy part.
	 *
	 * @var callable
	 */
	private $zip;

	/**
	 * `Table_Dump::dump()` by default; overridable so tests can stub the
	 * heavy part.
	 *
	 * @var callable
	 */
	private $dump;

	/**
	 * `default_move_dir()` by default; overridable so tests can exercise
	 * `unpack_into_place()`'s failure/recovery branches without depending on
	 * real filesystem failure modes (permissions, EXDEV, ...).
	 *
	 * @var callable
	 */
	private $move;

	/**
	 * `Zipper::unzip_to()` by default; overridable so tests can make an
	 * unpack fail part-way through.
	 *
	 * @var callable
	 */
	private $unzip;

	/**
	 * Whether files can be encrypted here (`Sealed_File::available()`).
	 *
	 * @var callable
	 */
	private $sealable;

	/**
	 * Makes a private working folder (`Storage::workspace()`).
	 *
	 * @var callable
	 */
	private $workspace;

	/**
	 * Constructor.
	 *
	 * @param Storage        $storage  Storage accessor.
	 * @param Settings       $settings Settings accessor.
	 * @param Snapshot_Store $store    Snapshot row store.
	 * @param \wpdb          $wpdb     Database object.
	 * @param callable|null  $zip      Overrides `Zipper::zip_dir()`.
	 * @param callable|null  $dump     Overrides `Table_Dump::dump()`.
	 * @param callable|null  $move     Overrides `default_move_dir()`.
	 * @param callable|null  $unzip    Overrides `Zipper::unzip_to()`.
	 * @param callable|null  $sealable Overrides `Sealed_File::available()`.
	 * @param callable|null  $workspace Overrides `Storage::workspace()`.
	 */
	public function __construct( Storage $storage, Settings $settings, Snapshot_Store $store, \wpdb $wpdb, ?callable $zip = null, ?callable $dump = null, ?callable $move = null, ?callable $unzip = null, ?callable $sealable = null, ?callable $workspace = null ) {
		$this->storage   = $storage;
		$this->settings  = $settings;
		$this->store     = $store;
		$this->wpdb      = $wpdb;
		$this->zip       = $zip ?? array( Zipper::class, 'zip_dir' );
		$this->dump      = $dump ?? array( Table_Dump::class, 'dump' );
		$this->move      = $move ?? array( $this, 'default_move_dir' );
		$this->unzip     = $unzip ?? array( Zipper::class, 'unzip_to' );
		$this->sealable  = $sealable ?? array( Sealed_File::class, 'available' );
		$this->workspace = $workspace ?? array( Storage::class, 'workspace' );
	}

	/**
	 * Take a pre-update snapshot of a plugin/theme: its files (zipped),
	 * the database tables it owns (plugins only), and the whole options
	 * table.
	 *
	 * Order: resolve the package directory (missing -> record and return
	 * immediately, `files_retained` false, flag `missing_dir`); check free
	 * disk space against the directory's size (too little -> skip the zip,
	 * flag `low_disk`, but still capture tables/options); zip; write the
	 * zip's own manifest beside it; dump owned tables (plugins only); dump
	 * options; insert the row; fire `dragonsafeupdates_snapshot_created`.
	 * Every file this snapshot writes shares one basename,
	 * `{version}-{Ymd-His}-{6 hex}` (version stripped to `[A-Za-z0-9._-]`,
	 * falling back to `unknown`): `{basename}.zip`, `{basename}.manifest.json`,
	 * `{basename}-tables.sql.gz`, `{basename}-options.json.gz`. A
	 * `\RuntimeException` from the tables or options step (a gz I/O failure)
	 * never aborts the whole snapshot or orphans a partial file - it's
	 * caught, the partial file is deleted, and that part is recorded as a
	 * `tables_failed`/`options_failed` flag instead.
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Plugin or theme slug (directory name).
	 * @param string $version Version being snapshotted, for the row.
	 * @param string $reason  Why this snapshot was taken (e.g. `update`, `manual`).
	 * @param string $run_id  The update run this snapshot belongs to.
	 * @return array{id:int,files_retained:bool,tables:array,options_retained:bool,flags:string[],row:array<string,mixed>}
	 */
	public function create( string $type, string $slug, string $version, string $reason, string $run_id ): array {
		// A single-file plugin has no directory of its own. Nothing is
		// recorded: there is nothing to restore, and a row would offer a
		// rollback that cannot happen.
		if ( ! Storage::is_package_slug( $slug ) ) {
			return array(
				'id'               => 0,
				'files_retained'   => false,
				'tables'           => array(),
				'options_retained' => false,
				'flags'            => array( 'unprotectable_slug' ),
				'row'              => array(),
			);
		}

		$dir = $this->resolve_dir( $type, $slug );

		if ( ! is_dir( $dir ) ) {
			return $this->save(
				$type,
				$slug,
				$version,
				$reason,
				$run_id,
				array(
					'files_path'     => null,
					'files_bytes'    => 0,
					'files_sha256'   => null,
					'files_retained' => 0,
				),
				array(),
				0,
				null,
				false,
				0,
				array( 'missing_dir' )
			);
		}

		// Nothing is written unless it can be written encrypted, with every
		// readable working copy kept outside the WordPress tree. The update
		// still runs; it is recorded as having no snapshot, and why.
		$sealable = (bool) ( $this->sealable )();
		$key      = $sealable ? Vault::key( $this->wpdb ) : null;
		$work     = null === $key ? null : ( $this->workspace )();

		if ( null === $key || ! is_string( $work ) ) {
			return $this->save(
				$type,
				$slug,
				$version,
				$reason,
				$run_id,
				array(
					'files_path'     => null,
					'files_bytes'    => 0,
					'files_sha256'   => null,
					'files_retained' => 0,
				),
				array(),
				0,
				null,
				false,
				0,
				array( ! $sealable ? 'encryption_unavailable' : ( null === $key ? 'key_unavailable' : 'no_private_temp' ) )
			);
		}

		$flags = array();
		$stamp = $this->filename_stamp( $version );

		try {
			$dest_dir = rtrim( $this->storage->subdir( 'snapshots/' . ( 'theme' === $type ? 'theme' : 'plugin' ) . '/' . Storage::slug_dir( $slug ) ), '/' ) . '/';

			$files = $this->capture_files( $dir, $dest_dir, $stamp, $flags, $work, $key );

			list( $candidates, $tables_bytes, $tables_flag ) = 'plugin' === $type
				? $this->capture_tables( $slug, $dest_dir, $stamp, $work, $key )
				: array( array(), 0, null );
		} finally {
			Storage::remove_tree( $work );
		}

		if ( null !== $tables_flag ) {
			$flags[] = $tables_flag;
		}

		list( $options_path, $options_retained, $options_bytes, $options_flag ) = $this->capture_options( $dest_dir, $stamp );

		if ( null !== $options_flag ) {
			$flags[] = $options_flag;
		}

		return $this->save( $type, $slug, $version, $reason, $run_id, $files, $candidates, $tables_bytes, $options_path, $options_retained, $options_bytes, $flags, Vault::key_id( $key ) );
	}

	/**
	 * Table names a snapshot actually dumped - the only names it is safe to
	 * pass to `restore_tables()`/`Table_Dump::restore()`.
	 *
	 * @param array<string,mixed> $row A row from `Snapshot_Store`.
	 * @return string[]
	 */
	public function dumped_tables( array $row ): array {
		$candidates = (array) ( $row['tables']['candidates'] ?? array() );
		$names      = array();

		foreach ( $candidates as $entry ) {
			if ( is_array( $entry ) && isset( $entry['path'], $entry['name'] ) ) {
				$names[] = (string) $entry['name'];
			}
		}

		return $names;
	}

	/**
	 * Restore a snapshot's files: verify the zip's sha256, unpack it into a
	 * hidden staging directory beside the package (`Storage::staging_dir()`),
	 * then swap it into place.
	 *
	 * The live directory is not touched until the unpack has fully
	 * succeeded, so a failed unpack changes nothing. The swap is two renames
	 * within the package's own parent directory: the live directory to
	 * `Storage::aside_dir()`, then the staged copy into place. If the second
	 * rename fails the live directory is put back. The moved-aside copy is
	 * removed once the swap succeeds, and the staging copy on every failure.
	 *
	 * @param int        $snapshot_id Snapshot id.
	 * @param array|null $flags       Out: notes about the restore that are not failures,
	 *                                currently only `symlinks_not_restored`.
	 * @return true|\WP_Error
	 */
	public function restore_files( int $snapshot_id, ?array &$flags = null ) {
		$flags = array();
		$row   = $this->store->get( $snapshot_id );

		if ( null === $row ) {
			return new \WP_Error( 'dragonsafeupdates_restore_not_found', __( 'Snapshot not found.', 'dragon-safe-updates' ) );
		}

		$zip = (string) ( $row['files_path'] ?? '' );

		if ( '' === $zip || ! is_file( $zip ) ) {
			return new \WP_Error( 'dragonsafeupdates_restore_no_files', __( 'This snapshot has no file backup to restore.', 'dragon-safe-updates' ) );
		}

		$expected = (string) ( $row['files_sha256'] ?? '' );
		$actual   = (string) hash_file( 'sha256', $zip );

		if ( '' === $expected || ! hash_equals( $expected, $actual ) ) {
			return new \WP_Error(
				'dragonsafeupdates_restore_sha_mismatch',
				__( 'The snapshot file failed its integrity check and was not restored.', 'dragon-safe-updates' ),
				array(
					'expected' => $expected,
					'actual'   => $actual,
				)
			);
		}

		$target_dir = $this->resolve_dir( (string) $row['type'], (string) $row['slug'] );

		if ( '' === $target_dir ) {
			return new \WP_Error( 'dragonsafeupdates_restore_bad_slug', __( 'This snapshot does not name a package directory, so its files were not restored.', 'dragon-safe-updates' ) );
		}

		// Before anything moves: a site that cannot write its own files is
		// told so with the live directory untouched.
		$ready = Zipper::ensure_filesystem();

		if ( true !== $ready ) {
			return $ready;
		}

		$work = ( $this->workspace )();

		if ( ! is_string( $work ) ) {
			return self::no_workspace_error();
		}

		try {
			$plain = $this->open_part( $zip, $work . 'files.zip' );

			if ( is_wp_error( $plain ) ) {
				return $plain;
			}

			$restored = $this->unpack_and_swap( $target_dir, $plain, (string) $row['slug'] );
		} finally {
			Storage::remove_tree( $work );
		}

		if ( true !== $restored ) {
			return $restored;
		}

		// The walk never follows a symlink, so the zip holds none: they are
		// recorded in the manifest and put back here, verbatim. A link that
		// cannot be recreated is a flag on the step, never a failed restore -
		// every real file is already back, and reporting the whole rollback
		// as failed over a link would send the owner hunting a site that
		// works.
		if ( ! $this->restore_links( $row, $zip, $target_dir ) ) {
			$flags[] = 'symlinks_not_restored';
		}

		return true;
	}

	/**
	 * Recreate the symbolic links the snapshot recorded, under the restored
	 * package directory.
	 *
	 * Reads the `links` key of the manifest written beside the zip. A
	 * snapshot taken before links were recorded has no such key and restores
	 * exactly as it always did.
	 *
	 * A link whose relative path would leave the package directory is
	 * refused: the manifest is this plugin's own, but a path that escapes
	 * the tree has no business being recreated from one either way. The
	 * TARGET is written verbatim, as `readlink()` gave it - a link is
	 * restored as it was, not as this code would rather it were, and nothing
	 * here follows it.
	 *
	 * The manifest is checked against the hash recorded when the snapshot
	 * was taken, as the zip is: a manifest that no longer matches is not
	 * acted on, and no link is created from it.
	 *
	 * @param array<string,mixed> $row        The snapshot row.
	 * @param string              $zip        The snapshot's zip path, which the manifest sits beside.
	 * @param string              $target_dir The restored package directory.
	 * @return bool Whether every recorded link is now in place.
	 */
	private function restore_links( array $row, string $zip, string $target_dir ): bool {
		$manifest = self::manifest_path( $zip );

		if ( null === $manifest ) {
			return true;
		}

		if ( ! self::part_is_intact( $row, 'manifest_sha256', $manifest ) ) {
			return false;
		}

		$data = self::manifest( $row );

		if ( null === $data ) {
			return false;
		}

		$links = Manifest::clean_links( (array) ( $data['links'] ?? array() ) );

		if ( array() === $links ) {
			return true;
		}

		$root = rtrim( $target_dir, '/' );
		$ok   = true;

		foreach ( $links as $link ) {
			$path = (string) $link['path'];

			if ( ! self::is_safe_link_path( $path ) ) {
				$ok = false;

				continue;
			}

			$full   = $root . '/' . $path;
			$parent = dirname( $full );

			// The text of the path is safe; the tree it lands in has to be
			// too. A link created a moment ago (`a -> /elsewhere`) makes
			// `a/b` a path OUT of the package, so nothing is created below
			// an ancestor that is itself a link.
			if ( self::has_link_ancestor( $root, $path ) ) {
				$ok = false;

				continue;
			}

			if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
				$ok = false;

				continue;
			}

			if ( is_link( $full ) || file_exists( $full ) ) {
				// The extraction already put something at this path, or a
				// previous pass recreated the link. Either way it is not
				// this code's to replace.
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- WP_Filesystem has no symlink(); a platform or policy that refuses one is reported as a flag on the step, not as an error.
			if ( ! @symlink( (string) $link['target'], $full ) ) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * Whether a manifest's link path is a plain relative path that stays
	 * inside the package directory. PURE.
	 *
	 * The manifest is this plugin's own, written from its own walk, so this
	 * should never fire - which is exactly why it is checked. A path that
	 * escapes the tree would have `symlink()` plant a link anywhere on the
	 * server the web user can write.
	 *
	 * @param string $path Relative path from the manifest.
	 */
	private static function is_safe_link_path( string $path ): bool {
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) ) {
			return false;
		}

		if ( str_starts_with( $path, '/' ) || 1 === preg_match( '#^[A-Za-z]:#', $path ) ) {
			return false;
		}

		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether any directory between the package root and a relative path is
	 * a symbolic link.
	 *
	 * @param string $root Package directory, with no trailing slash.
	 * @param string $path Relative path, already checked by `is_safe_link_path()`.
	 */
	private static function has_link_ancestor( string $root, string $path ): bool {
		$segments = explode( '/', $path );

		array_pop( $segments );

		$current = $root;

		foreach ( $segments as $segment ) {
			$current .= '/' . $segment;

			if ( is_link( $current ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The manifest written beside a snapshot's zip, or null when there is none.
	 *
	 * @param string $zip The snapshot's zip path.
	 */
	private static function manifest_path( string $zip ): ?string {
		$path = preg_replace( '/\.zip$/', '.manifest.json', $zip );

		return ( is_string( $path ) && $path !== $zip && is_file( $path ) ) ? $path : null;
	}

	/**
	 * Largest manifest read back, decrypted.
	 */
	private const MANIFEST_MAX_BYTES = 64 * 1024 * 1024;

	/**
	 * The manifest written beside a snapshot's zip, decrypted and decoded:
	 * null when there is none, it no longer matches the hash recorded with
	 * the snapshot, or it cannot be opened with this site's key.
	 *
	 * @param array<string,mixed> $row Snapshot row.
	 * @return array<string,mixed>|null
	 */
	public static function manifest( array $row ): ?array {
		$zip  = (string) ( $row['files_path'] ?? '' );
		$path = '' === $zip ? null : self::manifest_path( $zip );
		$key  = Vault::key();

		if ( null === $path || null === $key || ! self::part_is_intact( $row, 'manifest_sha256', $path ) ) {
			return null;
		}

		try {
			$decoded = json_decode( Sealed_File::open_string( $key, $path, self::MANIFEST_MAX_BYTES ), true );
		} catch ( \RuntimeException $e ) {
			return null;
		}

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Decrypt a sealed snapshot part into the private workspace.
	 *
	 * @param string $sealed Sealed file in the store.
	 * @param string $dest   Plaintext path inside a workspace.
	 * @return string|\WP_Error The plaintext path.
	 */
	private function open_part( string $sealed, string $dest ) {
		$key = Vault::key( $this->wpdb );

		if ( null === $key || ! Sealed_File::available() ) {
			return new \WP_Error( 'dragonsafeupdates_restore_no_key', __( 'This server cannot decrypt the snapshot, so it was not restored.', 'dragon-safe-updates' ) );
		}

		try {
			Sealed_File::open_to_file( $key, $sealed, $dest );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error(
				Sealed_File::ERROR_WRONG_KEY === $e->getCode() ? 'dragonsafeupdates_restore_key_mismatch' : 'dragonsafeupdates_restore_unreadable',
				$e->getMessage(),
				array( 'file' => $sealed )
			);
		}

		return $dest;
	}

	/**
	 * The error for a restore with nowhere safe to decrypt to.
	 */
	private static function no_workspace_error(): \WP_Error {
		return new \WP_Error( 'dragonsafeupdates_restore_no_workspace', __( 'There is no private temporary folder outside the WordPress directories to decrypt the snapshot into, so it was not restored. Set WP_TEMP_DIR to a writable folder outside the web root.', 'dragon-safe-updates' ) );
	}

	/**
	 * Why this server cannot encrypt snapshots, or null when it can.
	 */
	public static function encryption_problem(): ?string {
		if ( ! Sealed_File::available() ) {
			return __( 'Snapshots are only ever written encrypted, and this server\'s PHP has no sodium extension to encrypt them with. Updates still run, without a snapshot to roll back to. Ask your host to enable the PHP sodium extension.', 'dragon-safe-updates' );
		}

		if ( null === Vault::key() ) {
			return __( 'Snapshots are only ever written encrypted, and the encryption key could not be read from the database. Updates still run, without a snapshot to roll back to.', 'dragon-safe-updates' );
		}

		if ( array() === Storage::workspace_bases() ) {
			return __( 'Snapshots are built in a private temporary folder outside the WordPress directories, and this server has none Safe Updates can write to. Updates still run, without a snapshot to roll back to. Set WP_TEMP_DIR in wp-config.php to a writable folder outside the web root.', 'dragon-safe-updates' );
		}

		return null;
	}

	/**
	 * Every file a snapshot row names, existing or not: the files ZIP, its
	 * manifest, the table dump and the options backup. PURE.
	 *
	 * @param array<string,mixed> $row Snapshot row.
	 * @return array<int,string>
	 */
	public static function part_paths( array $row ): array {
		$paths = array();
		$zip   = (string) ( $row['files_path'] ?? '' );

		if ( '' !== $zip ) {
			$paths[]  = $zip;
			$manifest = preg_replace( '/\.zip$/', '.manifest.json', $zip );

			if ( is_string( $manifest ) && $manifest !== $zip ) {
				$paths[] = $manifest;
			}
		}

		foreach ( (array) ( self::row_tables( $row )['candidates'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['path'] ) ) {
				$paths[] = (string) $entry['path'];
				break;
			}
		}

		if ( ! empty( $row['options_path'] ) ) {
			$paths[] = (string) $row['options_path'];
		}

		return $paths;
	}

	/**
	 * Delete every snapshot that holds a file not in the encrypted
	 * container: what the unreleased builds before 1.0.3 wrote. They cannot
	 * be read by this version, and a plaintext file must not stay in the
	 * store.
	 *
	 * @param array<int,array<string,mixed>> $rows Snapshot rows.
	 * @return int How many were deleted.
	 */
	public function purge_unsealed( array $rows ): int {
		$deleted = 0;

		foreach ( $rows as $row ) {
			foreach ( self::part_paths( $row ) as $path ) {
				// A file that cannot be opened is left alone: unreadable is not
				// proof that it was never encrypted.
				if ( is_file( $path ) && is_readable( $path ) && null === Sealed_File::key_id_of( $path ) ) {
					$this->delete_files( $row );

					// The row goes only once every file it names is gone, so a
					// file that would not delete stays on record and is tried
					// again next time.
					foreach ( self::part_paths( $row ) as $part ) {
						if ( file_exists( $part ) ) {
							continue 3;
						}
					}

					if ( $this->store->delete( (int) ( $row['id'] ?? 0 ) ) ) {
						++$deleted;
					}

					continue 2;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Whether a snapshot was encrypted with a key this site no longer has.
	 * A row without a recorded key id is judged by its files. PURE but for
	 * reading the key and the file headers.
	 *
	 * @param array<string,mixed> $row Snapshot row.
	 */
	public static function key_lost( array $row ): bool {
		$current = Vault::current_key_id();
		$tables  = self::row_tables( $row );
		$stored  = isset( $tables['key_id'] ) ? (string) $tables['key_id'] : null;

		if ( null === $stored ) {
			foreach ( array( (string) ( $row['files_path'] ?? '' ), (string) ( $row['options_path'] ?? '' ) ) as $path ) {
				if ( '' !== $path && is_file( $path ) ) {
					$stored = Sealed_File::key_id_of( $path );
					break;
				}
			}
		}

		return null !== $stored && ( null === $current || ! hash_equals( $current, $stored ) );
	}

	/**
	 * Restore a subset of a snapshot's owned tables.
	 *
	 * `$only` is intersected with `dumped_tables()` first, so a name that
	 * was skipped (over a cap, no primary key, ...) or never a candidate at
	 * all can never reach `Table_Dump::restore()`.
	 *
	 * @param int      $id   Snapshot id.
	 * @param string[] $only Table names to restore.
	 * @return true|\WP_Error
	 */
	public function restore_tables( int $id, array $only ) {
		$row = $this->store->get( $id );

		if ( null === $row ) {
			return new \WP_Error( 'dragonsafeupdates_restore_not_found', __( 'Snapshot not found.', 'dragon-safe-updates' ) );
		}

		$names = array_values( array_intersect( $only, $this->dumped_tables( $row ) ) );

		// Core's tables and this plugin's own are never replayed, whatever
		// the row says: a snapshot written before ownership was tightened
		// (spec 1.3, amended 2026-09-21) can still name `wp_posts`. The
		// refusal is reported, never passed off as a restore.
		$refused = array_values( array_diff( $names, Table_Detector::eligible( $names, (string) $this->wpdb->prefix ) ) );
		$names   = array_values( array_diff( $names, $refused ) );
		$result  = true;

		if ( array() !== $names ) {
			$path = $this->tables_dump_path( $row );

			if ( null === $path || ! is_file( $path ) ) {
				return new \WP_Error( 'dragonsafeupdates_restore_no_tables', __( 'This snapshot has no table backup to restore.', 'dragon-safe-updates' ) );
			}

			$intact = $this->verify_part( $row, 'tables_sha256', $path );

			if ( true !== $intact ) {
				return $intact;
			}

			$work = ( $this->workspace )();

			if ( ! is_string( $work ) ) {
				return self::no_workspace_error();
			}

			try {
				$plain  = $this->open_part( $path, $work . 'tables.sql.gz' );
				$result = is_wp_error( $plain ) ? $plain : Table_Dump::restore( $this->wpdb, $plain, $names );
			} finally {
				Storage::remove_tree( $work );
			}
		}

		if ( array() !== $refused && true === $result ) {
			return new \WP_Error(
				'dragonsafeupdates_restore_protected_table',
				sprintf(
					/* translators: %s: list of table names. */
					__( 'Not restored, because these tables belong to WordPress or to Dragon Safe Updates: %s', 'dragon-safe-updates' ),
					implode( wp_get_list_item_separator(), $refused )
				),
				array( 'refused' => $refused )
			);
		}

		return $result;
	}

	/**
	 * Restore a subset of a snapshot's option rows, and delete named
	 * options added since.
	 *
	 * Nothing is written unless the snapshot file is the one that was taken
	 * (its recorded sha256) and can be authenticated and decrypted. A
	 * snapshot encrypted with a key this site no longer has is reported as
	 * such, and the caller's file and table restores are unaffected.
	 *
	 * @param int      $id      Snapshot id.
	 * @param string[] $restore Option names to restore from the snapshot.
	 * @param string[] $delete  Option names to delete.
	 * @return array{restored:int,deleted:int}|\WP_Error
	 */
	public function restore_options( int $id, array $restore, array $delete ) {
		$row = $this->store->get( $id );

		if ( null === $row || empty( $row['options_path'] ) || ! is_file( (string) $row['options_path'] ) ) {
			return array(
				'restored' => 0,
				'deleted'  => 0,
			);
		}

		$path   = (string) $row['options_path'];
		$intact = $this->verify_part( $row, 'options_sha256', $path );

		if ( true !== $intact ) {
			return $intact;
		}

		try {
			$all = Options_Snapshot::load( $path );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error(
				'dragonsafeupdates_restore_options_unreadable',
				$e->getMessage(),
				array( 'file' => $path )
			);
		}

		$rows = array_intersect_key( $all, array_flip( $restore ) );

		return Options_Snapshot::restore( $rows, $delete );
	}

	/**
	 * Check a tables dump or options snapshot against the hash recorded when
	 * it was captured, exactly as `restore_files()` does for the zip.
	 *
	 * A row written before the hashes existed has no key at all and is let
	 * through; a row that HAS one must match it.
	 *
	 * @param array<string,mixed> $row  Snapshot row.
	 * @param string              $key  `tables_sha256` or `options_sha256`.
	 * @param string              $path File to check.
	 * @return true|\WP_Error
	 */
	private function verify_part( array $row, string $key, string $path ) {
		if ( self::part_is_intact( $row, $key, $path ) ) {
			return true;
		}

		$tables   = self::row_tables( $row );
		$expected = (string) ( $tables[ $key ] ?? '' );
		$actual   = (string) hash_file( 'sha256', $path );

		return new \WP_Error(
			'dragonsafeupdates_restore_sha_mismatch',
			'tables_sha256' === $key
				? __( 'The snapshot\'s table backup failed its integrity check and was not restored.', 'dragon-safe-updates' )
				: __( 'The snapshot\'s options backup failed its integrity check and was not restored.', 'dragon-safe-updates' ),
			array(
				'expected' => $expected,
				'actual'   => $actual,
				'file'     => $path,
			)
		);
	}

	/**
	 * Whether a part of a snapshot is still the file that was captured.
	 * PURE but for reading the file.
	 *
	 * The hashes ride in the row's `tables` JSON. A row with no such key was
	 * written before the hash existed and is let through; a row that HAS one
	 * must match it. Every reader of a snapshot part asks this, not only the
	 * ones that write: a swapped options backup must not decide what History
	 * lists or what a restore offers either.
	 *
	 * @param array<string,mixed> $row  Snapshot row, `tables` decoded or still JSON.
	 * @param string              $key  `tables_sha256`, `options_sha256` or `manifest_sha256`.
	 * @param string              $path File to check.
	 */
	public static function part_is_intact( array $row, string $key, string $path ): bool {
		$tables = self::row_tables( $row );

		// Fail closed: a part with no recorded hash is not known to be the
		// one this snapshot took. Every row 1.0.3 writes records one; rows
		// from before it are purged.
		$expected = (string) ( $tables[ $key ] ?? '' );

		if ( '' === $expected || ! is_file( $path ) ) {
			return false;
		}

		return hash_equals( $expected, (string) hash_file( 'sha256', $path ) );
	}

	/**
	 * A row's `tables` column as an array, whichever form it arrived in.
	 *
	 * @param array<string,mixed> $row Snapshot row.
	 * @return array<string,mixed>
	 */
	private static function row_tables( array $row ): array {
		$tables = $row['tables'] ?? array();

		if ( is_string( $tables ) ) {
			$tables = json_decode( $tables, true );
		}

		return is_array( $tables ) ? $tables : array();
	}

	/**
	 * Sha256 of a file this snapshot wrote, or null when there is none.
	 *
	 * @param string|null $path File path.
	 */
	private static function sha256_of( ?string $path ): ?string {
		if ( null === $path || ! is_file( $path ) ) {
			return null;
		}

		$hash = hash_file( 'sha256', $path );

		return is_string( $hash ) ? $hash : null;
	}

	/**
	 * Delete a snapshot: every file it references, then the row.
	 *
	 * The row is what the site can see. A file that will not unlink leaves
	 * bytes behind for the tmp sweep and retention to find; a row that will
	 * not delete leaves the snapshot listed, offered for a restore, and
	 * counted against the storage cap, which is a failure worth reporting.
	 *
	 * @param int $id Snapshot id.
	 * @return bool Whether the snapshot is gone.
	 */
	public function delete( int $id ): bool {
		$row = $this->store->get( $id );

		if ( null === $row ) {
			return false;
		}

		$this->delete_files( $row );

		return $this->store->delete( $id );
	}

	/**
	 * Remove every file a snapshot row names.
	 *
	 * @param array<string,mixed> $row A snapshot row.
	 */
	private function delete_files( array $row ): void {
		if ( ! empty( $row['files_path'] ) ) {
			$this->delete_file( (string) $row['files_path'] );

			$manifest = preg_replace( '/\.zip$/', '.manifest.json', (string) $row['files_path'] );

			if ( is_string( $manifest ) && $manifest !== $row['files_path'] ) {
				$this->delete_file( $manifest );
			}
		}

		$tables_path = $this->tables_dump_path( $row );

		if ( null !== $tables_path ) {
			$this->delete_file( $tables_path );
		}

		if ( ! empty( $row['options_path'] ) ) {
			$this->delete_file( (string) $row['options_path'] );
		}
	}

	/**
	 * The manifest's hash, as a `tables` entry. Absent when no manifest was
	 * written, so a snapshot without one is not held to a hash it never had.
	 *
	 * @param array<string,mixed> $files `capture_files()` output.
	 * @return array<string,string>
	 */
	private static function manifest_hash( array $files ): array {
		$manifest = empty( $files['files_path'] ) ? null : self::manifest_path( (string) $files['files_path'] );
		$hash     = self::sha256_of( $manifest );

		return null === $hash ? array() : array( 'manifest_sha256' => $hash );
	}

	/**
	 * Zip the package directory, honouring the low-disk skip and recording
	 * the manifest beside it.
	 *
	 * The zip is built in the private workspace and only its encrypted form
	 * reaches the store, as does the manifest.
	 *
	 * @param string   $dir      Package directory.
	 * @param string   $dest_dir Snapshot subdirectory (trailing slash).
	 * @param string   $stamp    Shared filename stamp for this snapshot.
	 * @param string[] $flags    Flags accumulator, appended to by reference.
	 * @param string   $work     Private workspace (trailing slash).
	 * @param string   $key      Snapshot key.
	 * @return array{files_path:?string,files_bytes:int,files_sha256:?string,files_retained:int}
	 */
	private function capture_files( string $dir, string $dest_dir, string $stamp, array &$flags, string $work, string $key ): array {
		$dir_bytes = (int) ( Manifest::list_dir( $dir )['bytes'] ?? 0 );
		$free      = $this->storage->free_bytes();

		if ( null !== $free && $free < 2 * $dir_bytes ) {
			$flags[] = 'low_disk';

			return array(
				'files_path'     => null,
				'files_bytes'    => 0,
				'files_sha256'   => null,
				'files_retained' => 0,
			);
		}

		$zip_dest    = $dest_dir . $stamp . '.zip';
		$plain_zip   = $work . 'files.zip';
		$package_cap = $this->mb( (int) $this->settings->get( 'package_cap_mb' ) );

		$zip_result = ( $this->zip )( $dir, $plain_zip, $package_cap, 60 );
		$none       = array(
			'files_path'     => null,
			'files_bytes'    => 0,
			'files_sha256'   => null,
			'files_retained' => 0,
		);

		if ( ! $zip_result['ok'] ) {
			$flags[] = (string) ( $zip_result['reason'] ?? 'io' );

			return $none;
		}

		$manifest_dest = $dest_dir . $stamp . '.manifest.json';
		$manifest      = wp_json_encode( (array) $zip_result['manifest'] );

		try {
			Sealed_File::seal_file( $key, $plain_zip, $zip_dest );

			if ( is_string( $manifest ) ) {
				Sealed_File::seal_string( $key, $manifest, $manifest_dest );
			}
		} catch ( \RuntimeException $e ) {
			$this->delete_file( $zip_dest );
			$this->delete_file( $manifest_dest );
			$flags[] = 'io';

			return $none;
		} finally {
			$this->delete_file( $plain_zip );
		}

		$sha = self::sha256_of( $zip_dest );

		if ( null === $sha ) {
			$flags[] = 'io';

			return $none;
		}

		return array(
			'files_path'     => $zip_dest,
			'files_bytes'    => (int) filesize( $zip_dest ),
			'files_sha256'   => $sha,
			'files_retained' => 1,
		);
	}

	/**
	 * Dump the tables `Table_Detector` considers owned by a plugin.
	 *
	 * The dump is written in the private workspace and only its encrypted
	 * form reaches the store.
	 *
	 * @param string $slug     Plugin slug.
	 * @param string $dest_dir Snapshot subdirectory (trailing slash).
	 * @param string $stamp    Shared filename stamp for this snapshot.
	 * @param string $work     Private workspace (trailing slash).
	 * @param string $key      Snapshot key.
	 * @return array{0:array<int,array<string,mixed>>,1:int,2:?string} Candidate entries, the dump file's size in bytes, and a flag (or null).
	 */
	private function capture_tables( string $slug, string $dest_dir, string $stamp, string $work, string $key ): array {
		$status     = Table_Detector::status( $this->wpdb );
		$all_tables = array_keys( $status );

		$pins_config = (array) ( $this->settings->get( 'table_pins' ) ?? array() );
		$slug_pins   = (array) ( $pins_config[ $slug ] ?? array() );
		$pins        = array_values( array_map( 'strval', (array) ( $slug_pins['pins'] ?? array() ) ) );
		$unpins      = array_values( array_map( 'strval', (array) ( $slug_pins['unpins'] ?? array() ) ) );

		$candidates = Table_Detector::candidates( 'plugin', $slug, $all_tables, $this->wpdb->prefix, $pins, $unpins, Package_Context::installed_slugs() );

		if ( array() === $candidates ) {
			return array( array(), 0, null );
		}

		$tables_dest = $dest_dir . $stamp . '-tables.sql.gz';
		$plain_dump  = $work . 'tables.sql.gz';

		$per_table_cap = $this->mb( (int) $this->settings->get( 'table_cap_mb' ) );
		$total_cap     = $this->mb( (int) $this->settings->get( 'tables_cap_mb' ) );

		try {
			$dump_result = ( $this->dump )( $this->wpdb, $candidates, $plain_dump, $per_table_cap, $total_cap, 20, $status );

			if ( is_file( $plain_dump ) ) {
				Sealed_File::seal_file( $key, $plain_dump, $tables_dest );
			}
		} catch ( \RuntimeException $e ) {
			// The dump may have written a partial file before failing (a gz
			// write/close failure doesn't clean up after itself) - never leave
			// that orphaned. The snapshot itself is not aborted: files/options
			// already captured (or still to come) stay valid.
			$this->delete_file( $tables_dest );

			return array( array(), 0, 'tables_failed:' . $e->getMessage() );
		} finally {
			$this->delete_file( $plain_dump );
		}

		$entries = array();

		// Taken here, with the rest of the pre-update stats, because this is
		// the only moment the table is provably still as the snapshot has
		// it. Rows, bytes and Update_time can all miss an update that
		// rewrote existing values in place; a content checksum cannot.
		$checksums = Table_Detector::checksums( $this->wpdb, $candidates, $status );

		foreach ( $candidates as $table ) {
			$meta  = $status[ $table ] ?? array(
				'rows'        => 0,
				'bytes'       => 0,
				'update_time' => null,
			);
			$entry = array(
				'name'        => $table,
				'rows'        => (int) ( $meta['rows'] ?? 0 ),
				'bytes'       => (int) ( $meta['bytes'] ?? 0 ),
				'update_time' => $meta['update_time'] ?? null,
				'checksum'    => $checksums[ $table ] ?? null,
			);

			if ( in_array( $table, $dump_result['dumped'], true ) ) {
				$entry['path'] = $tables_dest;
			} else {
				$entry['skipped_reason'] = $dump_result['skipped'][ $table ] ?? 'unknown';
			}

			$entries[] = $entry;
		}

		return array( $entries, is_file( $tables_dest ) ? (int) filesize( $tables_dest ) : 0, null );
	}

	/**
	 * Capture the whole options table.
	 *
	 * @param string $dest_dir Snapshot subdirectory (trailing slash).
	 * @param string $stamp    Shared filename stamp for this snapshot.
	 * @return array{0:?string,1:bool,2:int,3:?string} Path (or null), retained, bytes, flag (or null).
	 */
	private function capture_options( string $dest_dir, string $stamp ): array {
		$options_dest = $dest_dir . $stamp . '-options.json.gz';
		$cap          = $this->mb( (int) $this->settings->get( 'options_cap_mb' ) );

		try {
			$result = Options_Snapshot::capture( $this->wpdb, $options_dest, $cap );
		} catch ( \RuntimeException $e ) {
			// Same rationale as capture_tables(): a partial file may exist,
			// never orphan it, and never abort the rest of the snapshot for it.
			$this->delete_file( $options_dest );

			return array( null, false, 0, 'options_failed:' . $e->getMessage() );
		}

		if ( ! $result['ok'] ) {
			return array( null, false, 0, 'options_' . (string) ( $result['reason'] ?? 'failed' ) );
		}

		return array( $options_dest, true, is_file( $options_dest ) ? (int) filesize( $options_dest ) : 0, null );
	}

	/**
	 * Insert the row, fire the seam action, and build the return value.
	 *
	 * @param string               $type             'plugin' or 'theme'.
	 * @param string               $slug             Plugin or theme slug.
	 * @param string               $version          Version snapshotted.
	 * @param string               $reason           Why this snapshot was taken.
	 * @param string               $run_id           The update run this belongs to.
	 * @param array<string,mixed> $files            `files_path`/`files_bytes`/`files_sha256`/`files_retained`.
	 * @param array<int,array<string,mixed>> $candidates       Table candidate entries.
	 * @param int                  $tables_bytes     Tables dump file size.
	 * @param string|null          $options_path     Options dump path.
	 * @param bool                 $options_retained Whether the options capture succeeded.
	 * @param int                  $options_bytes    Options dump file size.
	 * @param string[]             $flags            Flags accumulated so far.
	 * @param string|null          $key_id           Id of the key the parts were encrypted with.
	 * @return array{id:int,files_retained:bool,tables:array,options_retained:bool,flags:string[],row:array<string,mixed>}
	 */
	private function save( string $type, string $slug, string $version, string $reason, string $run_id, array $files, array $candidates, int $tables_bytes, ?string $options_path, bool $options_retained, int $options_bytes, array $flags, ?string $key_id = null ): array {
		$row = array_merge(
			array(
				'type'             => $type,
				'slug'             => $slug,
				'version'          => $version,
				'created_at'       => current_time( 'mysql', true ),
				// No schema change: the integrity hashes ride in this JSON
				// column. A row without them predates the check.
				'tables'           => array_merge(
					array(
						'candidates'     => $candidates,
						'tables_bytes'   => $tables_bytes,
						'options_bytes'  => $options_bytes,
						'tables_sha256'  => self::sha256_of( $this->tables_dump_path( array( 'tables' => array( 'candidates' => $candidates ) ) ) ),
						'options_sha256' => self::sha256_of( $options_path ),
					),
					self::manifest_hash( $files ),
					null === $key_id ? array() : array( 'key_id' => $key_id )
				),
				'options_path'     => $options_path,
				'options_retained' => $options_retained ? 1 : 0,
				'pinned'           => 0,
				'reason'           => $reason,
				'run_id'           => $run_id,
			),
			$files
		);

		$id = $this->store->insert( $row );

		// Built from what was just written, not re-read via $this->store->get()
		// - a decoded round trip through $wpdb would tell us nothing insert()
		// didn't already know, and costs a query for it.
		$row['id'] = $id;

		if ( $id > 0 ) {
			/**
			 * Fires after a snapshot has been recorded, whether or not any part
			 * of it (files/tables/options) was actually retained.
			 *
			 * Part of the frozen Pro seam.
			 *
			 * @param int                  $id  The new snapshot's id.
			 * @param array<string,mixed> $row The stored row (as written, not re-read).
			 */
			do_action( 'dragonsafeupdates_snapshot_created', $id, $row );
		} else {
			// The files and tables are on disk, but nothing points at them:
			// no restore, no prune and no listener can find this snapshot,
			// so it is not announced as one, and what it wrote is removed.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A snapshot the site cannot find again is worth a line wherever this ran.
			error_log( 'Dragon Safe Updates: the snapshot row for ' . $slug . ' ' . $version . ' could not be written.' );

			$this->delete_files( $row );

			$files['files_retained'] = 0;
			$options_retained        = false;
		}

		return array(
			'id'               => $id,
			'files_retained'   => (bool) ( $files['files_retained'] ?? 0 ),
			'tables'           => $candidates,
			'options_retained' => $options_retained,
			'flags'            => array_values( $flags ),
			'row'              => (array) $row,
		);
	}

	/**
	 * The shared tables dump path recorded on a row's candidate entries, if
	 * any table was actually dumped.
	 *
	 * @param array<string,mixed> $row A row from `Snapshot_Store`.
	 * @return string|null
	 */
	private function tables_dump_path( array $row ): ?string {
		foreach ( (array) ( $row['tables']['candidates'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry['path'] ) ) {
				return (string) $entry['path'];
			}
		}

		return null;
	}

	/**
	 * The absolute directory a package's files live in.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Plugin or theme slug.
	 * @return string '' when the slug cannot be a directory name.
	 */
	private function resolve_dir( string $type, string $slug ): string {
		if ( ! Storage::is_package_slug( $slug ) ) {
			return '';
		}

		$root = 'theme' === $type ? rtrim( (string) get_theme_root(), '/' ) : Paths::plugins_root();

		return $root . '/' . $slug;
	}

	/**
	 * Unpack a snapshot beside the package and swap it into place, never
	 * leaving the live files lost on failure.
	 *
	 * @param string $target_dir Live package directory to replace.
	 * @param string $zip        The snapshot's zip, already verified.
	 * @param string $slug       Package slug, for the staging and moved-aside directories' names.
	 * @return true|\WP_Error
	 */
	private function unpack_and_swap( string $target_dir, string $zip, string $slug ) {
		$staging_dir = Storage::staging_dir( $target_dir, $slug );
		$unzipped    = ( $this->unzip )( $zip, $staging_dir );

		if ( true !== $unzipped || ! is_dir( $staging_dir ) ) {
			Storage::remove_tree( $staging_dir );

			return is_wp_error( $unzipped ) ? $unzipped : new \WP_Error( 'dragonsafeupdates_restore_unzip_failed', __( 'The snapshot file could not be extracted.', 'dragon-safe-updates' ) );
		}

		$swapped = $this->swap_into_place( $target_dir, $staging_dir, $slug );

		// Only a failed swap leaves the staged copy where it was.
		Storage::remove_tree( $staging_dir );

		return $swapped;
	}

	/**
	 * Swap a freshly unpacked directory into place, never leaving the
	 * target missing on failure.
	 *
	 * Something at the target that is not a directory (a file, or a link
	 * that points nowhere) is left exactly as it is: it is not the package,
	 * and nothing here deletes what it did not put there.
	 *
	 * @param string $target_dir  Live package directory to replace.
	 * @param string $staging_dir Freshly unpacked directory beside it.
	 * @param string $slug        Package slug, for the moved-aside directory's name.
	 * @return true|\WP_Error
	 */
	private function swap_into_place( string $target_dir, string $staging_dir, string $slug ) {
		// A random suffix, not just the second: two restores of the same
		// package landing in the same second would otherwise pick the same
		// moved-aside name, and the second one's move into an existing
		// directory is how one restore eats the other's original files.
		$failed_dir   = Storage::aside_dir( $target_dir, $slug );
		$had_original = is_dir( $target_dir );

		if ( ! $had_original && ( file_exists( $target_dir ) || is_link( $target_dir ) ) ) {
			return new \WP_Error( 'dragonsafeupdates_restore_swap_failed', __( 'The restored files could not be moved into place.', 'dragon-safe-updates' ) );
		}

		if ( $had_original && ! ( $this->move )( $target_dir, $failed_dir ) ) {
			return new \WP_Error( 'dragonsafeupdates_restore_swap_failed', __( 'The live directory could not be moved aside; nothing was changed.', 'dragon-safe-updates' ) );
		}

		if ( ( $this->move )( $staging_dir, $target_dir ) ) {
			if ( $had_original ) {
				Storage::remove_tree( $failed_dir );
			}

			return true;
		}

		if ( ! $had_original ) {
			// Nothing existed to put back; the target is simply still absent.
			return new \WP_Error( 'dragonsafeupdates_restore_swap_failed', __( 'The restored files could not be moved into place.', 'dragon-safe-updates' ) );
		}

		if ( ( $this->move )( $failed_dir, $target_dir ) ) {
			return new \WP_Error( 'dragonsafeupdates_restore_swap_failed', __( 'The restored files could not be moved into place; the previous files were put back.', 'dragon-safe-updates' ) );
		}

		// The recovery move failed too: the target is now MISSING, and the
		// previous (pre-restore) files are stranded at $failed_dir rather than
		// lost - name that path so an operator can move them back by hand.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Deliberate: this is the only signal an operator gets that a live directory went missing and where its contents actually ended up.
		error_log( sprintf( 'Dragon Safe Updates: restore swap failed for "%s" and recovery also failed; the live directory is MISSING, previous files are at: %s', $slug, $failed_dir ) );

		return new \WP_Error(
			'dragonsafeupdates_restore_swap_failed',
			sprintf(
				/* translators: %s: name of the hidden directory, beside the package's own, where the previous files were left. */
				__( 'The restored files could not be moved into place and the previous files could not be put back. The live directory is now MISSING. The previous files were left beside it, in a hidden directory named %s - rename it back by hand, or restore the snapshot again. It is kept for seven days. The full path is in the PHP error log.', 'dragon-safe-updates' ),
				basename( $failed_dir )
			),
			array(
				'missing'    => true,
				'failed_dir' => $failed_dir,
			)
		);
	}

	/**
	 * Move a directory within a package's parent directory: the live package
	 * aside, the staged copy into place, or the live package back. The
	 * default `$move` callable (see the constructor); public so it can be
	 * named as `[ $this, 'default_move_dir' ]`.
	 *
	 * Refuses a destination that already exists, whatever it is, rather
	 * than replace it, and removes a partial copy it made itself.
	 *
	 * Prefers `$wp_filesystem` when a `direct`-method instance is already
	 * initialised (true whenever core's own upgrader ran first, which is
	 * every real rollback): hosts that force FTP/SSH2 credentials for writes
	 * hide that behind the abstraction. Falls back to `rename()`, then, as
	 * core's own `move_dir()` does, to `copy_dir()` plus a recursive delete
	 * of the source when `rename()` itself fails (some mounts refuse to
	 * rename a directory) - the only path unit tests exercise, since nothing
	 * there initialises `$wp_filesystem`.
	 *
	 * @param string $from Source directory.
	 * @param string $to   Destination path; must not already exist.
	 * @return bool
	 */
	public function default_move_dir( string $from, string $to ): bool {
		global $wp_filesystem;

		if ( file_exists( $to ) || is_link( $to ) ) {
			return false;
		}

		if ( isset( $wp_filesystem ) && $wp_filesystem instanceof \WP_Filesystem_Base && 'direct' === $wp_filesystem->method ) {
			return (bool) $wp_filesystem->move( $from, $to, false );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- No WP_Filesystem is active (see above); this is the plain-filesystem fallback the docblock describes, and a failed rename (e.g. EXDEV) is expected to fall through to copy_dir() below.
		if ( @rename( $from, $to ) ) {
			return true;
		}

		if ( ! function_exists( 'copy_dir' ) && is_file( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( function_exists( 'copy_dir' ) && ! is_wp_error( copy_dir( $from, $to ) ) ) {
			Storage::remove_tree( $from );

			return true;
		}

		// Checked above: nothing was at `$to`, so whatever is there now is
		// this call's own partial copy.
		Storage::remove_tree( $to );

		return false;
	}

	/**
	 * Delete one file this plugin wrote, if it still exists.
	 *
	 * @param string $path Absolute path.
	 */
	private function delete_file( string $path ): void {
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Turn a `*_cap_mb` setting into bytes.
	 *
	 * @param int $megabytes Megabytes.
	 * @return int
	 */
	private function mb( int $megabytes ): int {
		return $megabytes * self::BYTES_PER_MB;
	}

	/**
	 * The shared basename every file this snapshot writes is built from:
	 * `{version}-{Ymd-His}-{6 hex}`. `$version` is stripped to a plain,
	 * traversal-free character set - it can come from an untrusted update
	 * feed - and falls back to `unknown` if nothing safe is left of it.
	 *
	 * @param string $version Version being snapshotted.
	 * @return string
	 */
	private function filename_stamp( string $version ): string {
		$safe_version = (string) preg_replace( '/[^A-Za-z0-9._-]/', '', $version );

		if ( '' === $safe_version ) {
			$safe_version = 'unknown';
		}

		return $safe_version . '-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) );
	}
}
