<?php
/**
 * Encrypted snapshot files.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.rename_rename -- Streaming this plugin's own files in fixed-size chunks; WP_Filesystem has no streaming API. Every path is one this plugin built.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that prints one escapes it there.

/**
 * Sealed_File class.
 *
 * Every snapshot file in the store is written in this container, never in
 * the clear: the files ZIP, its manifest, the table dump and the options.
 * A copy fetched from the web server is unreadable without the site's key
 * (`Vault`), which lives in the database, never in the store.
 *
 * Format: `MAGIC` (8 bytes), the key id (16 hex characters), the
 * secretstream header (24 bytes), then chunks, each a 4-byte big-endian
 * length followed by that many bytes of XChaCha20-Poly1305 secretstream
 * ciphertext. Every chunk is authenticated with the magic and key id as
 * additional data, and the last carries the FINAL tag: a file that was
 * altered, cut short or extended is refused, never partly read.
 *
 * Only the native sodium extension is used. WordPress bundles a pure-PHP
 * fallback, but it is far too slow for a large plugin's ZIP, so a host
 * without the extension takes no snapshots (`available()`).
 */
class Sealed_File {

	/**
	 * First bytes of every sealed file.
	 */
	public const MAGIC = 'DSUSEAL1';

	/**
	 * Plaintext bytes per chunk.
	 */
	private const CHUNK = 1048576;

	/**
	 * Length of the key id in the header.
	 */
	private const KEY_ID_LENGTH = 16;

	/**
	 * Length of the secretstream header.
	 */
	private const HEADER_BYTES = 24;

	/**
	 * Authentication bytes secretstream adds to each chunk.
	 */
	private const ABYTES = 17;

	/**
	 * Exception code: the file is not sealed with this site's key.
	 */
	public const ERROR_WRONG_KEY = 3;

	/**
	 * Exception code: the file failed authentication, or is cut short.
	 */
	public const ERROR_UNAUTHENTIC = 2;

	/**
	 * Whether this server can seal and open files: the native sodium
	 * extension with secretstream.
	 */
	public static function available(): bool {
		return extension_loaded( 'sodium' ) && function_exists( 'sodium_crypto_secretstream_xchacha20poly1305_init_push' );
	}

	/**
	 * Seal a plaintext file into `$dest`. The destination is written under a
	 * temporary name beside it and renamed into place, so a reader never sees
	 * half a file.
	 *
	 * @param string $key   Raw key.
	 * @param string $plain Plaintext file.
	 * @param string $dest  Sealed file to write.
	 * @throws \RuntimeException When a file cannot be read or written in full.
	 */
	public static function seal_file( string $key, string $plain, string $dest ): void {
		$in = is_file( $plain ) ? @fopen( $plain, 'rb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed open is the handled case below.

		if ( false === $in ) {
			throw new \RuntimeException( __( 'The snapshot file could not be read for encryption.', 'dragon-safe-updates' ) );
		}

		try {
			self::write_sealed(
				$key,
				$dest,
				static function () use ( $in ) {
					if ( feof( $in ) ) {
						return null;
					}

					$chunk = fread( $in, self::CHUNK );

					if ( false === $chunk ) {
						throw new \RuntimeException( __( 'The snapshot file could not be read for encryption.', 'dragon-safe-updates' ) );
					}

					return $chunk;
				}
			);
		} finally {
			fclose( $in );
		}
	}

	/**
	 * Seal a string into `$dest`.
	 *
	 * @param string $key  Raw key.
	 * @param string $data Plaintext.
	 * @param string $dest Sealed file to write.
	 * @throws \RuntimeException When the file cannot be written in full.
	 */
	public static function seal_string( string $key, string $data, string $dest ): void {
		$offset = 0;
		$length = strlen( $data );

		self::write_sealed(
			$key,
			$dest,
			static function () use ( $data, &$offset, $length ) {
				if ( $offset >= $length ) {
					return null;
				}

				$chunk   = substr( $data, $offset, self::CHUNK );
				$offset += self::CHUNK;

				return $chunk;
			}
		);
	}

	/**
	 * Open a sealed file into a plaintext file. On any failure the plaintext
	 * file is removed, so nothing partly decrypted is left behind.
	 *
	 * @param string $key    Raw key.
	 * @param string $sealed Sealed file.
	 * @param string $dest   Plaintext file to write.
	 * @throws \RuntimeException Code `ERROR_WRONG_KEY` or `ERROR_UNAUTHENTIC`
	 *                           when the file cannot be opened with this key.
	 */
	public static function open_to_file( string $key, string $sealed, string $dest ): void {
		$out = @fopen( $dest, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed open is the handled case below.

		if ( false === $out ) {
			throw new \RuntimeException( __( 'A working copy of the snapshot could not be written.', 'dragon-safe-updates' ) );
		}

		$done = false;

		try {
			self::read_sealed(
				$key,
				$sealed,
				static function ( string $plain ) use ( $out ) {
					if ( '' !== $plain && strlen( $plain ) !== fwrite( $out, $plain ) ) {
						throw new \RuntimeException( __( 'A working copy of the snapshot could not be written in full. The disk may be full.', 'dragon-safe-updates' ) );
					}
				}
			);
			$done = true;
		} finally {
			fclose( $out );

			if ( ! $done ) {
				wp_delete_file( $dest );
			}
		}
	}

	/**
	 * Open a sealed file into a string.
	 *
	 * @param string $key       Raw key.
	 * @param string $sealed    Sealed file.
	 * @param int    $max_bytes Largest plaintext accepted.
	 * @throws \RuntimeException As `open_to_file()`, or when the plaintext is over `$max_bytes`.
	 */
	public static function open_string( string $key, string $sealed, int $max_bytes ): string {
		$data = '';

		self::read_sealed(
			$key,
			$sealed,
			static function ( string $plain ) use ( &$data, $max_bytes ) {
				$data .= $plain;

				if ( strlen( $data ) > $max_bytes ) {
					throw new \RuntimeException( __( 'The snapshot file is larger than expected and was not read.', 'dragon-safe-updates' ), self::ERROR_UNAUTHENTIC );
				}
			}
		);

		return $data;
	}

	/**
	 * The key id a sealed file was written with, or null when the file is
	 * not a sealed file.
	 *
	 * @param string $path File.
	 */
	public static function key_id_of( string $path ): ?string {
		$in = is_file( $path ) ? @fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed open is the handled case below.

		if ( false === $in ) {
			return null;
		}

		$head = fread( $in, strlen( self::MAGIC ) + self::KEY_ID_LENGTH );
		fclose( $in );

		if ( ! is_string( $head ) || strlen( $head ) !== strlen( self::MAGIC ) + self::KEY_ID_LENGTH || ! str_starts_with( $head, self::MAGIC ) ) {
			return null;
		}

		$id = substr( $head, strlen( self::MAGIC ) );

		return 1 === preg_match( '/^[0-9a-f]{16}$/D', $id ) ? $id : null;
	}

	/**
	 * Write a sealed file from a source of plaintext chunks.
	 *
	 * @param string   $key    Raw key.
	 * @param string   $dest   Sealed file to write.
	 * @param callable $source Returns the next plaintext chunk, or null at the end.
	 * @throws \RuntimeException When the file cannot be written in full.
	 */
	private static function write_sealed( string $key, string $dest, callable $source ): void {
		if ( ! self::available() || Vault::KEY_BYTES !== strlen( $key ) ) {
			throw new \RuntimeException( __( 'Snapshot files cannot be encrypted on this server.', 'dragon-safe-updates' ) );
		}

		$tmp = dirname( $dest ) . '/.' . basename( $dest ) . '-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$out = @fopen( $tmp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed open is the handled case below.

		if ( false === $out ) {
			throw new \RuntimeException( __( 'The encrypted snapshot file could not be created.', 'dragon-safe-updates' ) );
		}

		$done = false;

		try {
			$key_id = Vault::key_id( $key );
			$ad     = self::MAGIC . $key_id;

			list( $state, $header ) = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );

			self::put( $out, $ad . $header );

			$next = $source();

			while ( true ) {
				$after = null === $next ? null : $source();
				$tag   = null === $after ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
				$frame = sodium_crypto_secretstream_xchacha20poly1305_push( $state, (string) $next, $ad, $tag );

				self::put( $out, pack( 'N', strlen( $frame ) ) . $frame );

				if ( null === $after ) {
					break;
				}

				$next = $after;
			}

			$done = fflush( $out );
		} finally {
			fclose( $out );

			if ( ! $done ) {
				wp_delete_file( $tmp );
			}
		}

		if ( ! $done ) {
			throw new \RuntimeException( __( 'The encrypted snapshot file could not be written in full. The disk may be full.', 'dragon-safe-updates' ) );
		}

		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed rename is the handled case below.
			wp_delete_file( $tmp );

			throw new \RuntimeException( __( 'The encrypted snapshot file could not be moved into place.', 'dragon-safe-updates' ) );
		}
	}

	/**
	 * Read a sealed file, handing each authenticated plaintext chunk to `$sink`.
	 *
	 * @param string   $key    Raw key.
	 * @param string   $sealed Sealed file.
	 * @param callable $sink   Receives each plaintext chunk.
	 * @throws \RuntimeException Code `ERROR_WRONG_KEY` or `ERROR_UNAUTHENTIC`.
	 */
	private static function read_sealed( string $key, string $sealed, callable $sink ): void {
		$refuse = __( 'The snapshot file failed its authenticity check and was not read.', 'dragon-safe-updates' );

		if ( ! self::available() || Vault::KEY_BYTES !== strlen( $key ) ) {
			throw new \RuntimeException( __( 'Snapshot files cannot be decrypted on this server.', 'dragon-safe-updates' ), self::ERROR_UNAUTHENTIC );
		}

		$key_id = self::key_id_of( $sealed );

		if ( null === $key_id ) {
			throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
		}

		if ( ! hash_equals( Vault::key_id( $key ), $key_id ) ) {
			throw new \RuntimeException( __( 'This snapshot was encrypted with a key this site no longer has, so it cannot be read.', 'dragon-safe-updates' ), self::ERROR_WRONG_KEY );
		}

		$in = @fopen( $sealed, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed open is the handled case below.

		if ( false === $in ) {
			throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
		}

		try {
			$ad     = self::take( $in, strlen( self::MAGIC ) + self::KEY_ID_LENGTH );
			$header = self::take( $in, self::HEADER_BYTES );

			if ( null === $ad || null === $header ) {
				throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
			}

			$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $header, $key );
			$final = false;

			while ( ! $final ) {
				$length = self::take( $in, 4 );

				if ( null === $length ) {
					// The file ended before the FINAL chunk: cut short.
					throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
				}

				$size = (int) unpack( 'N', $length )[1];

				if ( $size < self::ABYTES || $size > self::CHUNK + self::ABYTES ) {
					throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
				}

				$frame = self::take( $in, $size );
				$plain = null === $frame ? false : sodium_crypto_secretstream_xchacha20poly1305_pull( $state, $frame, $ad );

				if ( ! is_array( $plain ) ) {
					throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
				}

				$final = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL === $plain[1];

				$sink( (string) $plain[0] );
			}

			// Anything after the FINAL chunk was not written by this class.
			if ( '' !== (string) fread( $in, 1 ) ) {
				throw new \RuntimeException( $refuse, self::ERROR_UNAUTHENTIC );
			}
		} finally {
			fclose( $in );
		}
	}

	/**
	 * Read exactly `$length` bytes, or null at a short read.
	 *
	 * @param resource $in     Open file.
	 * @param int      $length Bytes wanted.
	 */
	private static function take( $in, int $length ): ?string {
		$data = '';
		$have = 0;

		while ( $have < $length && ! feof( $in ) ) {
			$part = fread( $in, $length - $have );

			if ( false === $part ) {
				return null;
			}

			$data .= $part;
			$have += strlen( $part );
		}

		return $have === $length ? $data : null;
	}

	/**
	 * Write all of `$data`, or throw.
	 *
	 * @param resource $out  Open file.
	 * @param string   $data Bytes.
	 * @throws \RuntimeException On a short write.
	 */
	private static function put( $out, string $data ): void {
		$written = fwrite( $out, $data );

		if ( strlen( $data ) !== $written ) {
			throw new \RuntimeException( __( 'The encrypted snapshot file could not be written in full. The disk may be full.', 'dragon-safe-updates' ) );
		}
	}
}
