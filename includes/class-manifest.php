<?php
/**
 * File manifests: what a snapshot contains, and what changed between two.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Manifest class.
 *
 * A manifest records, per relative file path, its size and a sha256 hash.
 * Files larger than `HASH_MAX_BYTES` are recorded with a null hash rather
 * than skipped entirely: they still count toward the snapshot's total size,
 * but comparing two of them falls back to comparing size (see `diff()`),
 * since there is no hash to compare.
 */
class Manifest {

	/**
	 * Files above this size are not hashed.
	 */
	private const HASH_MAX_BYTES = 32 * 1024 * 1024;

	/**
	 * Build a manifest from a flat list of file entries.
	 *
	 * `links` records the symbolic links the walk found but never followed:
	 * each one's relative path and the raw target it was written with, so a
	 * restore can recreate it verbatim. It is only ever present when there
	 * were links, and a manifest without the key reads as "no links" - which
	 * is how every snapshot taken before this restores exactly as it always
	 * did.
	 *
	 * @param array<int,array{path:string,size:int,sha256:?string}> $entries Entries.
	 * @param array<int,array{path:string,target:string}>           $links   Symlinks found in the tree.
	 * @return array{files:array<string,array{size:int,sha256:?string}>,bytes:int,count:int,links?:array<int,array{path:string,target:string}>}
	 */
	public static function build_from_entries( array $entries, array $links = array() ): array {
		$files = array();
		$bytes = 0;

		foreach ( $entries as $entry ) {
			$path = (string) ( $entry['path'] ?? '' );

			if ( '' === $path ) {
				continue;
			}

			$size   = (int) ( $entry['size'] ?? 0 );
			$sha256 = $entry['sha256'] ?? null;

			$files[ $path ] = array(
				'size'   => $size,
				'sha256' => is_string( $sha256 ) ? $sha256 : null,
			);

			$bytes += $size;
		}

		$manifest = array(
			'files' => $files,
			'bytes' => $bytes,
			'count' => count( $files ),
		);

		$links = self::clean_links( $links );

		if ( array() !== $links ) {
			$manifest['links'] = $links;
		}

		return $manifest;
	}

	/**
	 * The link entries worth recording: a non-empty relative path and a
	 * non-empty target, de-duplicated by path. PURE.
	 *
	 * @param array<int,mixed> $links Raw link entries from the walk.
	 * @return array<int,array{path:string,target:string}>
	 */
	public static function clean_links( array $links ): array {
		$out = array();

		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}

			$path   = (string) ( $link['path'] ?? '' );
			$target = (string) ( $link['target'] ?? '' );

			if ( '' === $path || '' === $target || isset( $out[ $path ] ) ) {
				continue;
			}

			$out[ $path ] = array(
				'path'   => $path,
				'target' => $target,
			);
		}

		ksort( $out );

		return array_values( $out );
	}

	/**
	 * Build a manifest by walking a directory on disk.
	 *
	 * @param string $dir Directory to walk.
	 * @return array{files:array<string,array{size:int,sha256:?string}>,bytes:int,count:int}
	 */
	public static function for_dir( string $dir ): array {
		$walker  = new File_Walker( $dir );
		$state   = $walker->start();
		$entries = array();

		while ( ! $walker->is_finished( $state ) ) {
			$result = $walker->step( $state, 40 );
			$state  = $result['state'];

			foreach ( $result['files'] as $file ) {
				$size = (int) $file['size'];

				$entries[] = array(
					'path'   => $file['path'],
					'size'   => $size,
					'sha256' => $size <= self::HASH_MAX_BYTES ? (string) hash_file( 'sha256', $walker->absolute( $file['path'] ) ) : null,
				);
			}
		}

		return self::build_from_entries( $entries );
	}

	/**
	 * List a directory's files and sizes WITHOUT hashing them.
	 *
	 * For every caller that only wants a byte count or a file list (the free
	 * disk check, the OPcache invalidation list): `for_dir()` reads every
	 * byte of the package to hash it, and an update was doing that up to six
	 * times. The shape matches `for_dir()` minus the `sha256` key, so it can
	 * never be mistaken for a manifest that `diff()` could compare.
	 *
	 * @param string $dir Directory to walk.
	 * @return array{files:array<string,array{size:int}>,bytes:int,count:int}
	 */
	public static function list_dir( string $dir ): array {
		$walker = new File_Walker( $dir );
		$state  = $walker->start();
		$files  = array();
		$bytes  = 0;

		while ( ! $walker->is_finished( $state ) ) {
			$result = $walker->step( $state, 200 );
			$state  = $result['state'];

			foreach ( $result['files'] as $file ) {
				$files[ (string) $file['path'] ] = array( 'size' => (int) $file['size'] );
				$bytes                          += (int) $file['size'];
			}
		}

		ksort( $files );

		return array(
			'files' => $files,
			'bytes' => $bytes,
			'count' => count( $files ),
		);
	}

	/**
	 * The files in an open ZIP, keyed by the relative path an unpacked copy
	 * would give each one, without writing anything anywhere.
	 *
	 * Skipped, as core's `unzip_file()` skips them: directory entries, the
	 * `__MACOSX/` folder, and every name `is_safe_zip_path()` refuses (an
	 * absolute path, a drive letter, a `..` segment). `./` and empty
	 * segments are dropped from a name, and a later entry with the same
	 * path replaces an earlier one, as it does on disk.
	 *
	 * With `$single_root`, a ZIP whose entries all sit in one top-level
	 * folder (how every plugin and theme package ships) is listed relative
	 * to that folder.
	 *
	 * @param \ZipArchive $zip         Open archive.
	 * @param bool        $single_root Whether to list relative to a lone top-level folder.
	 * @return array<string,array{index:int,name:string,size:int}>|null Null when an entry cannot be read.
	 */
	public static function zip_files( \ZipArchive $zip, bool $single_root = false ): ?array {
		$files = array();
		$tops  = array();

		for ( $i = 0, $count = $zip->count(); $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );

			if ( false === $stat ) {
				return null;
			}

			$name = (string) $stat['name'];

			if ( str_starts_with( $name, '__MACOSX/' ) || ! self::is_safe_zip_path( $name ) ) {
				continue;
			}

			$path = implode( '/', array_filter( explode( '/', $name ), static fn( string $segment ): bool => '' !== $segment && '.' !== $segment ) );

			if ( '' === $path ) {
				continue;
			}

			$is_dir = str_ends_with( $name, '/' );
			$first  = explode( '/', $path )[0];

			// A top-level name is a folder when anything sits inside it.
			$tops[ $first ] = ( $tops[ $first ] ?? false ) || $is_dir || str_contains( $path, '/' );

			if ( $is_dir ) {
				continue;
			}

			$files[ $path ] = array(
				'index' => $i,
				'name'  => $name,
				'size'  => (int) $stat['size'],
			);
		}

		if ( $single_root && 1 === count( $tops ) && true === reset( $tops ) ) {
			$prefix = (string) key( $tops ) . '/';
			$inside = array();

			foreach ( $files as $path => $meta ) {
				$inside[ substr( (string) $path, strlen( $prefix ) ) ] = $meta;
			}

			$files = $inside;
		}

		ksort( $files, SORT_STRING );

		return $files;
	}

	/**
	 * Whether a ZIP entry name stays inside the folder it is unpacked into.
	 * PURE.
	 *
	 * Refuses an empty name, a NUL byte, an absolute path, a drive letter and
	 * any `..` segment, whichever separator it uses.
	 *
	 * @param string $name Entry name as stored in the archive.
	 */
	public static function is_safe_zip_path( string $name ): bool {
		if ( '' === $name || str_contains( $name, "\0" ) ) {
			return false;
		}

		if ( str_starts_with( $name, '/' ) || str_starts_with( $name, '\\' ) || 1 === preg_match( '/^[A-Za-z]:/', $name ) ) {
			return false;
		}

		return ! in_array( '..', preg_split( '#[/\\\\]#', $name ), true );
	}

	/**
	 * A manifest of files in an open ZIP, the same shape `for_dir()` builds
	 * from the unpacked tree. Each entry is hashed from a stream, so memory
	 * stays flat whatever the file size; entries over `HASH_MAX_BYTES` are
	 * not hashed, as on disk.
	 *
	 * @param \ZipArchive                                         $zip   Open archive.
	 * @param array<string,array{index:int,name:string,size:int}> $files `zip_files()` output.
	 * @return array{files:array<string,array{size:int,sha256:?string}>,bytes:int,count:int}
	 */
	public static function for_zip( \ZipArchive $zip, array $files ): array {
		$entries = array();

		foreach ( $files as $path => $meta ) {
			$size = (int) $meta['size'];

			$entries[] = array(
				'path'   => (string) $path,
				'size'   => $size,
				'sha256' => $size <= self::HASH_MAX_BYTES ? self::zip_sha256( $zip, $meta ) : null,
			);
		}

		return self::build_from_entries( $entries );
	}

	/**
	 * One ZIP entry's contents, or null when it is larger than `$max_bytes`
	 * (by its recorded size or by what actually comes out) or cannot be read.
	 *
	 * @param \ZipArchive $zip       Open archive.
	 * @param int         $index     Entry index.
	 * @param int         $max_bytes Largest entry returned.
	 */
	public static function read_zip_file( \ZipArchive $zip, int $index, int $max_bytes ): ?string {
		$stat = $zip->statIndex( $index );

		if ( false === $stat || (int) $stat['size'] > $max_bytes ) {
			return null;
		}

		// Never a length of 0, which reads the entry whole, however large
		// it really is.
		$contents = $zip->getFromIndex( $index, $max_bytes + 1 );

		if ( ! is_string( $contents ) || strlen( $contents ) > $max_bytes ) {
			return null;
		}

		return $contents;
	}

	/**
	 * The sha256 of one ZIP entry, streamed, or null when it cannot be read
	 * or does not match its recorded size.
	 *
	 * @param \ZipArchive                         $zip  Open archive.
	 * @param array{index:int,name:string,size:int} $meta `zip_files()` entry.
	 */
	private static function zip_sha256( \ZipArchive $zip, array $meta ): ?string {
		$stream = method_exists( $zip, 'getStreamIndex' ) ? $zip->getStreamIndex( (int) $meta['index'] ) : $zip->getStream( (string) $meta['name'] );

		if ( ! is_resource( $stream ) ) {
			return null;
		}

		$context = hash_init( 'sha256' );
		$read    = hash_update_stream( $context, $stream, (int) $meta['size'] + 1 );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing a read stream on an entry inside an archive in memory; nothing is written.
		fclose( $stream );

		return (int) $meta['size'] === $read ? hash_final( $context ) : null;
	}

	/**
	 * Compare two manifests, as returned by `build_from_entries()`/`for_dir()`.
	 *
	 * @param array $old          Older manifest.
	 * @param array $new_manifest Newer manifest.
	 * @return array{added:array<string>,removed:array<string>,changed:array<string>}
	 */
	public static function diff( array $old, array $new_manifest ): array {
		$old_files = (array) ( $old['files'] ?? array() );
		$new_files = (array) ( $new_manifest['files'] ?? array() );

		$added   = array_values( array_diff( array_keys( $new_files ), array_keys( $old_files ) ) );
		$removed = array_values( array_diff( array_keys( $old_files ), array_keys( $new_files ) ) );
		$changed = array();

		foreach ( $new_files as $path => $new_meta ) {
			if ( ! array_key_exists( $path, $old_files ) ) {
				continue;
			}

			if ( self::files_differ( (array) $old_files[ $path ], (array) $new_meta ) ) {
				$changed[] = $path;
			}
		}

		sort( $added );
		sort( $removed );
		sort( $changed );

		return array(
			'added'   => $added,
			'removed' => $removed,
			'changed' => $changed,
		);
	}

	/**
	 * Whether two file entries for the same path differ.
	 *
	 * Prefers comparing hashes; when either side has no hash (a file over
	 * `HASH_MAX_BYTES`), falls back to size so two different large files are
	 * never reported as unchanged just because neither was hashed.
	 *
	 * @param array{size:int,sha256:?string} $old_meta Older entry.
	 * @param array{size:int,sha256:?string} $new_meta Newer entry.
	 * @return bool
	 */
	private static function files_differ( array $old_meta, array $new_meta ): bool {
		$old_sha256 = $old_meta['sha256'] ?? null;
		$new_sha256 = $new_meta['sha256'] ?? null;

		if ( is_string( $old_sha256 ) && is_string( $new_sha256 ) ) {
			return $old_sha256 !== $new_sha256;
		}

		return (int) ( $old_meta['size'] ?? 0 ) !== (int) ( $new_meta['size'] ?? 0 );
	}
}
