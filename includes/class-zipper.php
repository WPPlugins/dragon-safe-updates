<?php
/**
 * Zips a directory into a snapshot archive, and unzips one back out.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Zipper class.
 *
 * `zip_dir()` never leaves a partial archive at the final path: it always
 * writes to a temp name in the same directory first and renames into place
 * only once every file that could be read has been added and the archive
 * closed cleanly. A rename within the same directory is on the same
 * filesystem, so it is atomic - a caller can never observe a half-written
 * zip at `$dest_zip`.
 *
 * Size is capped before any bytes are written: the directory is walked and
 * summed first, and a walk that exceeds `$max_bytes` refuses before
 * `ZipArchive` is even opened. Time is capped between files, since a
 * single very large file could otherwise blow the budget on its own; the
 * check happens before each file is added, so a budget of zero seconds
 * reports a timeout without adding anything.
 */
class Zipper {

	/**
	 * Files above this size are not hashed for the manifest, but are still
	 * added to the archive.
	 */
	private const HASH_MAX_BYTES = 32 * 1024 * 1024;

	/**
	 * Zip a directory tree.
	 *
	 * @param string $dir         Directory to zip.
	 * @param string $dest_zip    Final path the zip should end up at.
	 * @param int    $max_bytes   Refuse (reason `too_large`) once the total
	 *                            size of files found exceeds this.
	 * @param int    $max_seconds Refuse (reason `timeout`) once this many
	 *                            seconds have elapsed since work began.
	 * @return array{ok:bool,bytes:int,sha256:string,manifest:array,reason:?string}
	 */
	public static function zip_dir( string $dir, string $dest_zip, int $max_bytes, int $max_seconds ): array {
		$dir = rtrim( $dir, '/\\' );

		if ( ! is_dir( $dir ) ) {
			return self::failure( 'io' );
		}

		$walker = new File_Walker( $dir );
		$state  = $walker->start();
		$files  = array();
		$links  = array();
		$total  = 0;

		while ( ! $walker->is_finished( $state ) ) {
			$result = $walker->step( $state, 40 );
			$state  = $result['state'];

			// A directory that would not open FAILS the snapshot, exactly as
			// an unreadable file does. Everything under it is missing from
			// the walk, so the archive would look whole while it is not -
			// and restoring it replaces the entire package directory, which
			// deletes precisely the files that were never captured.
			if ( array() !== (array) ( $result['unreadable'] ?? array() ) ) {
				return self::failure( 'unreadable_dir', $total );
			}

			foreach ( (array) ( $result['links'] ?? array() ) as $link ) {
				$links[] = $link;
			}

			foreach ( $result['files'] as $file ) {
				$total += (int) $file['size'];

				if ( $total > $max_bytes ) {
					return self::failure( 'too_large', $total );
				}

				$files[] = array(
					'path'     => $file['path'],
					'size'     => (int) $file['size'],
					'absolute' => $walker->absolute( $file['path'] ),
				);
			}
		}

		if ( class_exists( '\ZipArchive' ) ) {
			return self::zip_with_ziparchive( $files, $dest_zip, $max_seconds, $links );
		}

		// No PclZip fallback: it writes temporary copies of the archive in
		// its own temp directory (the working directory by default), outside
		// the private workspace, so a snapshot needs ZipArchive.
		return self::failure( 'no_zip_backend', $total );
	}

	/**
	 * Extract a zip, delegating to core.
	 *
	 * The one caller is a restore, which unpacks a snapshot into a hidden
	 * staging folder beside the package and renames it into place.
	 *
	 * @param string $zip      Zip file to extract.
	 * @param string $dest_dir Directory to extract into.
	 * @return true|\WP_Error
	 */
	public static function unzip_to( string $zip, string $dest_dir ) {
		$ready = self::ensure_filesystem();

		if ( true !== $ready ) {
			return $ready;
		}

		return unzip_file( $zip, $dest_dir );
	}

	/**
	 * Make sure the global `$wp_filesystem` that core's `unzip_file()` writes
	 * through is set up. A restore calls this before it touches anything,
	 * so a site that cannot write its own files is told so with nothing
	 * moved.
	 *
	 * @return true|\WP_Error
	 */
	public static function ensure_filesystem() {
		/*
		 * `unzip_file()` works through `$wp_filesystem` and refuses with
		 * "Could not access filesystem." when that global has not been set
		 * up. Inside an upgrader run the upgrader has already done it, but a
		 * manual rollback - the Snapshots screen's button, `wp
		 * dragon-safe-updates rollback`, the `dragonsafeupdates/rollback`
		 * ability - reaches here on its own, and every one of those restored
		 * the tables and the options while silently failing to put the FILES
		 * back. Initialised here, at the one place that needs it, so no
		 * future caller can forget again.
		 */
		if ( isset( $GLOBALS['wp_filesystem'] ) && is_object( $GLOBALS['wp_filesystem'] ) ) {
			return true;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		/*
		 * Called with no credentials, so this succeeds on a `direct`
		 * filesystem and fails on anything that needs FTP/SSH details -
		 * which the callers already refuse before they get here. Its
		 * return value is checked because a restore that cannot write is
		 * a restore that must say so: left unchecked, the failure surfaces
		 * as the vaguer "Could not access filesystem." from `unzip_file()`,
		 * or - if a half-initialised global slipped through - as a silent
		 * no-op, which is exactly the class of bug this guard was added for.
		 */
		if ( ! WP_Filesystem() ) {
			return new \WP_Error(
				'dragonsafeupdates_filesystem_unavailable',
				__( 'This site could not get write access to its own files, so nothing was restored.', 'dragon-safe-updates' )
			);
		}

		return true;
	}

	/**
	 * Zip the given files with the `ZipArchive` extension.
	 *
	 * @param array<int,array{path:string,size:int,absolute:string}> $files       Files to add.
	 * @param string                                                 $dest_zip    Final path.
	 * @param int                                                    $max_seconds Time budget.
	 * @param array<int,array{path:string,target:string}>            $links       Symlinks found in the tree.
	 * @return array{ok:bool,bytes:int,sha256:string,manifest:array,reason:?string}
	 */
	private static function zip_with_ziparchive( array $files, string $dest_zip, int $max_seconds, array $links = array() ): array {
		$tmp = self::temp_path( $dest_zip );

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return self::failure( 'io' );
		}

		$start   = microtime( true );
		$entries = array();
		$bytes   = 0;

		foreach ( $files as $file ) {
			if ( ( microtime( true ) - $start ) >= $max_seconds ) {
				$zip->close();
				wp_delete_file( $tmp );

				return self::failure( 'timeout', $bytes );
			}

			// A file that cannot be read or added FAILS the zip. Skipping it
			// made a snapshot that looked whole, and restoring a snapshot
			// swaps the entire directory - so the skipped file would have
			// been deleted from the site by the rollback meant to save it.
			if ( ! is_readable( $file['absolute'] ) || ! $zip->addFile( $file['absolute'], $file['path'] ) ) {
				$zip->close();
				wp_delete_file( $tmp );

				return self::failure( 'unreadable_file', $bytes );
			}

			$entries[] = self::manifest_entry( $file );
			$bytes    += $file['size'];
		}

		if ( ! $zip->close() ) {
			// Fatal regardless of whether any entry was added: a failed close on
			// an empty archive is still a failed close, and a partially-flushed
			// temp file left behind by it must never be mistaken for a good one.
			wp_delete_file( $tmp );

			return self::failure( 'io', $bytes );
		}

		if ( ! is_file( $tmp ) ) {
			// A zero-entry archive: ZipArchive reports close() as successful but
			// writes nothing to disk, so there is nothing to rename into place.
			return self::failure( 'io', $bytes );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- A same-directory rename is what makes the write atomic; WP_Filesystem::move() is not guaranteed to be (some backends copy then delete).
		if ( ! rename( $tmp, $dest_zip ) ) {
			wp_delete_file( $tmp );

			return self::failure( 'io', $bytes );
		}

		return self::success( $dest_zip, $bytes, $entries, $links );
	}

	/**
	 * Build a manifest entry for a file that was successfully added.
	 *
	 * @param array{path:string,size:int,absolute:string} $file File.
	 * @return array{path:string,size:int,sha256:?string}
	 */
	private static function manifest_entry( array $file ): array {
		return array(
			'path'   => $file['path'],
			'size'   => $file['size'],
			'sha256' => $file['size'] <= self::HASH_MAX_BYTES ? (string) hash_file( 'sha256', $file['absolute'] ) : null,
		);
	}

	/**
	 * A temp path in the same directory as the destination, so the final
	 * rename is on the same filesystem and therefore atomic.
	 *
	 * @param string $dest_zip Final path.
	 * @return string
	 */
	private static function temp_path( string $dest_zip ): string {
		return dirname( $dest_zip ) . '/.' . basename( $dest_zip ) . '-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
	}

	/**
	 * Build a successful result.
	 *
	 * @param string                                                $dest_zip Final path, now written.
	 * @param int                                                    $bytes    Bytes of source files added.
	 * @param array<int,array{path:string,size:int,sha256:?string}> $entries  Files added.
	 * @param array<int,array{path:string,target:string}>            $links    Symlinks found in the tree.
	 * @return array{ok:bool,bytes:int,sha256:string,manifest:array,reason:?string}
	 */
	private static function success( string $dest_zip, int $bytes, array $entries, array $links = array() ): array {
		return array(
			'ok'       => true,
			'bytes'    => $bytes,
			'sha256'   => (string) hash_file( 'sha256', $dest_zip ),
			'manifest' => Manifest::build_from_entries( $entries, $links ),
			'reason'   => null,
		);
	}

	/**
	 * Build a failure result.
	 *
	 * @param string $reason One of `too_large`, `timeout`, `no_zip_backend`, `unreadable_file`, `unreadable_dir`, `io`.
	 * @param int    $bytes  Bytes accounted for before the failure, if any.
	 * @return array{ok:bool,bytes:int,sha256:string,manifest:array,reason:?string}
	 */
	private static function failure( string $reason, int $bytes = 0 ): array {
		return array(
			'ok'       => false,
			'bytes'    => $bytes,
			'sha256'   => '',
			'manifest' => array(),
			'reason'   => $reason,
		);
	}
}
