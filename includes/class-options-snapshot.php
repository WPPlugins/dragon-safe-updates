<?php
/**
 * Whole options-table snapshot: capture, load, current state and restore.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages here are plain text for History, emails and logs; every place that prints one escapes it there.

/**
 * Options_Snapshot class.
 *
 * Captures every non-transient row of the options table before an update
 * runs, so `Options_Diff` can compare it against the live table afterwards
 * and the rollback engine can restore changed/added/removed rows. Both the
 * capture and the live read page through the table by an `option_id` keyset
 * rather than loading it in one query.
 *
 * AT REST the file is the gzipped JSON, ENCRYPTED in the same container as
 * every other snapshot file (`Sealed_File`, key in `Vault`): the options
 * table holds API keys, SMTP passwords and licence keys. The container is
 * authenticated; a file that fails is refused, never "best effort" decoded,
 * and nothing that is not in the container is read at all.
 *
 * BYTE-FAITHFUL: JSON cannot carry a string that is not valid UTF-8, and
 * `wp_json_encode()` "repairs" one by rewriting its bytes. A value (or name)
 * that is not UTF-8 is therefore stored base64-encoded with a per-row flag
 * and decoded by `load()`, so `serialize( [ 'k' => "caf\xe9" ] )` comes back
 * with its length prefixes still true.
 *
 * SECRETS ARE NEVER CAPTURED: the authentication keys and salts WordPress
 * keeps as options when wp-config.php does not define them, the recovery
 * mode keys, session tokens and this plugin's own probe secret are left out
 * of `capture()` and `current()` alike (so a diff never reads them as added
 * or removed), dropped by `load()` from any file written before they were
 * excluded, and skipped by `restore()`. See `is_secret()`.
 *
 * `restore()` is the only method here that touches WordPress's option API.
 */
class Options_Snapshot {

	/**
	 * Rows fetched per keyset page, shared by `capture()` and `current()`.
	 */
	private const PAGE_SIZE = 2000;

	/**
	 * Sentinel passed as `get_option()`'s default so a stored value of
	 * `false` can be told apart from "this option does not exist".
	 */
	private const MISSING = "\x00dragonsafeupdates_missing\x00";

	/**
	 * Exception code: the file failed authentication, or could not be decrypted.
	 */
	public const ERROR_UNAUTHENTIC = Sealed_File::ERROR_UNAUTHENTIC;

	/**
	 * Largest decrypted (still compressed) options file read back.
	 */
	private const LOAD_MAX_BYTES = 512 * 1024 * 1024;

	/**
	 * Option names never captured or restored. The eight key/salt names are
	 * the ones `wp_salt()` reads and writes with `get_site_option()` /
	 * `update_site_option()` for each scheme (`auth`, `secure_auth`,
	 * `logged_in`, `nonce`) whose constant is missing or a placeholder;
	 * `secret_key` is its fallback for any other scheme.
	 *
	 * @var array<int,string>
	 */
	public const SECRET_OPTIONS = array(
		'auth_key',
		'auth_salt',
		'secure_auth_key',
		'secure_auth_salt',
		'logged_in_key',
		'logged_in_salt',
		'nonce_key',
		'nonce_salt',
		'secret_key',
		'recovery_keys',
		'session_tokens',
		Installer::SECRET_OPTION,
		Vault::KEY_OPTION,
	);

	/**
	 * Option-name patterns holding session tokens.
	 *
	 * @var array<int,string>
	 */
	private const SECRET_PATTERNS = array(
		'/(^|_)session_tokens$/',
		'/^_?wp_session_/',
	);

	/**
	 * Whether an option holds a secret this snapshot never captures or
	 * restores. PURE.
	 *
	 * @param string $name Option name.
	 */
	public static function is_secret( string $name ): bool {
		$lower = strtolower( $name );

		if ( in_array( $lower, self::SECRET_OPTIONS, true ) ) {
			return true;
		}

		foreach ( self::SECRET_PATTERNS as $pattern ) {
			if ( 1 === preg_match( $pattern, $lower ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Capture every non-transient option row to an encrypted file.
	 *
	 * Document: `{"v":2,"rows":{"<name>":{"v":<value>,"a":<autoload>}}}`. A
	 * row whose value is not UTF-8 carries `"e":"b64"` and a base64 `v`; a
	 * row whose NAME is not UTF-8 is keyed `b64:<base64>` and carries
	 * `"n":"b64"`. The document is deflated as it is built and never exists
	 * uncompressed in one piece; only the compressed stream is held in
	 * memory, then encrypted and written once - no plaintext ever touches
	 * the disk. `$cap_bytes` bounds the running JSON length (uncompressed);
	 * exceeding it aborts the capture with nothing written.
	 *
	 * @param \wpdb  $wpdb      Database object.
	 * @param string $dest_gz   Destination file path.
	 * @param int    $cap_bytes Largest running (uncompressed) JSON size to capture.
	 * @return array{ok:bool,count:int,bytes:int,reason:?string}
	 * @throws \RuntimeException When a row cannot be encoded or compressed, or the file cannot be encrypted or written in full.
	 */
	public static function capture( \wpdb $wpdb, string $dest_gz, int $cap_bytes ): array {
		$key = Sealed_File::available() ? Vault::key( $wpdb ) : null;

		if ( null === $key || ! function_exists( 'deflate_init' ) ) {
			throw new \RuntimeException( __( 'The options snapshot needs the PHP sodium and zlib extensions.', 'dragon-safe-updates' ) );
		}

		$deflate = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => 9 ) );

		if ( false === $deflate ) {
			throw new \RuntimeException( __( 'The options snapshot could not be compressed.', 'dragon-safe-updates' ) );
		}

		$text    = '{"v":2,"rows":{';
		$bytes   = strlen( $text );
		$gz      = self::deflate( $deflate, $text, ZLIB_NO_FLUSH );
		$count   = 0;
		$first   = true;
		$last_id = 0;
		$fetched = 0;

		do {
			$rows = self::fetch_page( $wpdb, $last_id );

			foreach ( $rows as $row ) {
				if ( self::is_secret( (string) $row['option_name'] ) ) {
					continue;
				}

				$text   = ( $first ? '' : ',' ) . self::encode_row( (string) $row['option_name'], (string) $row['option_value'], (string) $row['autoload'] );
				$bytes += strlen( $text );
				$gz    .= self::deflate( $deflate, $text, ZLIB_NO_FLUSH );
				$first  = false;
				++$count;

				if ( $bytes > $cap_bytes ) {
					return array(
						'ok'     => false,
						'count'  => 0,
						'bytes'  => $bytes,
						'reason' => 'over_cap',
					);
				}
			}

			$fetched = count( $rows );

			if ( $fetched > 0 ) {
				$last_id = (int) $rows[ $fetched - 1 ]['option_id'];
			}
		} while ( self::PAGE_SIZE === $fetched );

		$gz    .= self::deflate( $deflate, '}}', ZLIB_FINISH );
		$bytes += 2;

		Sealed_File::seal_string( $key, $gz, $dest_gz );

		return array(
			'ok'     => true,
			'count'  => $count,
			'bytes'  => $bytes,
			'reason' => null,
		);
	}

	/**
	 * Whether a snapshot file is in the encrypted container.
	 *
	 * @param string $path Snapshot file.
	 */
	public static function is_encrypted( string $path ): bool {
		return null !== Sealed_File::key_id_of( $path );
	}

	/**
	 * Read a snapshot file written by `capture()`.
	 *
	 * @param string $gz Snapshot file path.
	 * @return array<string,array{v:string,a:string}>
	 * @throws \RuntimeException When the file cannot be read, fails
	 *                           authentication (code `ERROR_UNAUTHENTIC`), was
	 *                           encrypted with another key
	 *                           (`Sealed_File::ERROR_WRONG_KEY`) or is not a snapshot.
	 */
	public static function load( string $gz ): array {
		if ( ! is_file( $gz ) ) {
			throw new \RuntimeException( __( 'The options snapshot file could not be opened.', 'dragon-safe-updates' ) );
		}

		$key = Vault::key();

		if ( null === $key ) {
			throw new \RuntimeException( __( 'The options snapshot cannot be decrypted on this site.', 'dragon-safe-updates' ), self::ERROR_UNAUTHENTIC );
		}

		$stream = Sealed_File::open_string( $key, $gz, self::LOAD_MAX_BYTES );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A corrupt stream is the handled case on the next line.
		$contents = @gzdecode( $stream );

		if ( ! is_string( $contents ) ) {
			throw new \RuntimeException( __( 'The options snapshot file could not be read.', 'dragon-safe-updates' ) );
		}

		$decoded = json_decode( $contents, true );

		if ( ! is_array( $decoded ) || ! isset( $decoded['rows'] ) || ! is_array( $decoded['rows'] ) ) {
			throw new \RuntimeException( __( 'The options snapshot file is not valid.', 'dragon-safe-updates' ) );
		}

		$rows = array();

		foreach ( $decoded['rows'] as $name => $row ) {
			$name  = (string) $name;
			$value = (string) ( $row['v'] ?? '' );

			if ( 'b64' === ( $row['e'] ?? '' ) ) {
				$value = (string) base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reversing capture()'s own byte-faithful encoding of a non-UTF-8 value.
			}

			if ( 'b64' === ( $row['n'] ?? '' ) && str_starts_with( $name, 'b64:' ) ) {
				$name = (string) base64_decode( substr( $name, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- As above, for the option's name.
			}

			// A file written before secrets were excluded still holds them.
			if ( self::is_secret( $name ) ) {
				continue;
			}

			$rows[ $name ] = array(
				'v' => $value,
				'a' => (string) ( $row['a'] ?? 'yes' ),
			);
		}

		return $rows;
	}

	/**
	 * The live, non-transient options table in the same shape `load()`
	 * returns, for diffing against a snapshot. Pages through the same
	 * keyset as `capture()`, uncapped, building the result in memory - safe
	 * because it's only ever compared against a capped snapshot.
	 *
	 * @param \wpdb $wpdb Database object.
	 * @return array<string,array{v:string,a:string}>
	 */
	public static function current( \wpdb $wpdb ): array {
		$rows_out = array();
		$last_id  = 0;
		$fetched  = 0;

		do {
			$rows = self::fetch_page( $wpdb, $last_id );

			foreach ( $rows as $row ) {
				if ( self::is_secret( (string) $row['option_name'] ) ) {
					continue;
				}

				$rows_out[ (string) $row['option_name'] ] = array(
					'v' => (string) $row['option_value'],
					'a' => (string) $row['autoload'],
				);
			}

			$fetched = count( $rows );

			if ( $fetched > 0 ) {
				$last_id = (int) $rows[ $fetched - 1 ]['option_id'];
			}
		} while ( self::PAGE_SIZE === $fetched );

		return $rows_out;
	}

	/**
	 * Restore snapshot rows and delete rows added since the snapshot.
	 *
	 * A row counts as restored only when what is STORED afterwards is the
	 * snapshot's value: `maybe_serialize()` of the live value equals the
	 * snapshot's raw string (which is how an object compares equal to
	 * itself), read straight from the table whenever a filter sits on the
	 * option - `option_{$name}` can make `get_option()` say anything. A name
	 * to delete counts once it is gone, including one that was already gone.
	 * Callers derive success from `restored + deleted` equalling what they
	 * asked for. A secret (`is_secret()`) is never written or deleted and
	 * counts as neither.
	 *
	 * @param array<string,array{v:string,a:string}> $rows_to_restore Rows from `load()`, keyed by option name.
	 * @param string[]                               $names_to_delete Option names to delete.
	 * @return array{restored:int,deleted:int}
	 */
	public static function restore( array $rows_to_restore, array $names_to_delete ): array {
		$restored = 0;
		$deleted  = 0;

		foreach ( $rows_to_restore as $name => $row ) {
			$name = (string) $name;

			if ( self::is_secret( $name ) ) {
				continue;
			}

			$raw      = (string) ( $row['v'] ?? '' );
			$value    = maybe_unserialize( $raw );
			$autoload = (string) ( $row['a'] ?? 'yes' );

			self::write( $name, $value, $autoload );

			$stored = self::stored( $name );

			// Both halves of the row, not just the value: an option restored
			// with the wrong autoload is a different row from the one in the
			// snapshot, and on a big site the difference is every page load.
			if ( null !== $stored
				&& in_array( $stored, array( $raw, (string) maybe_serialize( $value ) ), true )
				&& self::autoload_matches( $autoload, self::stored_autoload( $name ) ) ) {
				++$restored;
			}
		}

		foreach ( $names_to_delete as $name ) {
			if ( self::is_secret( (string) $name ) ) {
				continue;
			}

			delete_option( (string) $name );

			if ( null === self::stored( (string) $name ) ) {
				++$deleted;
			}
		}

		wp_cache_flush();

		return array(
			'restored' => $restored,
			'deleted'  => $deleted,
		);
	}

	/**
	 * Autoload values WordPress 6.6+ only ever writes through its
	 * `wp_default_autoload_value` filter, never from the argument itself:
	 * `update_option( ..., 'auto-on' )` falls past core's switch and lands
	 * as a plain `auto`. Restoring one of these faithfully means answering
	 * that filter for the length of the write.
	 *
	 * @var array<string,bool|null>
	 */
	private const FILTERED_AUTOLOAD = array(
		'auto'     => null,
		'auto-on'  => true,
		'auto-off' => false,
	);

	/**
	 * Autoload column values that mean the same thing. WordPress 6.6 renamed
	 * `yes`/`no` to `on`/`off` and left the old spellings in older rows, so a
	 * snapshot taken before an upgrade must not read as a failed restore
	 * after one.
	 *
	 * @var array<string,string>
	 */
	private const AUTOLOAD_ALIASES = array(
		'yes' => 'on',
		'no'  => 'off',
	);

	/**
	 * Write one option back with the autoload the snapshot recorded.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $value    Unserialized value.
	 * @param string $autoload The snapshot's `autoload` column.
	 */
	private static function write( string $name, $value, string $autoload ): void {
		$filtered = array_key_exists( $autoload, self::FILTERED_AUTOLOAD );
		$existed  = null !== self::stored( $name );

		if ( $filtered ) {
			$wanted = self::FILTERED_AUTOLOAD[ $autoload ];
			$answer = static function () use ( $wanted ) {
				return $wanted;
			};

			add_filter( 'wp_default_autoload_value', $answer, PHP_INT_MAX );
		}

		try {
			if ( ! $existed ) {
				add_option( $name, $value, '', $autoload );
			} else {
				update_option( $name, $value, $autoload );
			}
		} finally {
			if ( $filtered ) {
				remove_filter( 'wp_default_autoload_value', $answer, PHP_INT_MAX );
			}
		}

		if ( $existed ) {
			self::force_autoload( $name, $autoload );
		}
	}

	/**
	 * Put the `autoload` column back when the write above could not.
	 *
	 * `update_option()` returns false on an unchanged VALUE before it ever
	 * looks at its `$autoload` argument (wp-includes/option.php), so a row
	 * the update only flipped the autoload of can never be restored through
	 * it: the column stays wrong, the read-back counts the row as not
	 * restored, and a rollback that worked is reported as
	 * `rollback_failed`.
	 *
	 * Checked AFTER the write rather than predicting core's early return:
	 * predicting it would mean re-implementing `sanitize_option()` and the
	 * `pre_update_option` filters, either of which can change the value and
	 * make core write after all. A column that already matches costs one
	 * read and nothing else.
	 *
	 * @param string $name     Option name.
	 * @param string $autoload The snapshot's `autoload` column.
	 */
	private static function force_autoload( string $name, string $autoload ): void {
		if ( self::autoload_matches( $autoload, self::stored_autoload( $name ) ) ) {
			return;
		}

		// `wp_set_option_autoload()` writes `on`/`off` and nothing else, so
		// it can restore those two spellings (and their pre-6.6 aliases) but
		// not the automatic ones.
		if ( ! array_key_exists( $autoload, self::FILTERED_AUTOLOAD ) ) {
			if ( function_exists( 'wp_set_option_autoload' ) ) {
				wp_set_option_autoload( $name, $autoload );
			}

			return;
		}

		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return;
		}

		// The exact spelling the snapshot recorded: `auto`, `auto-on` and
		// `auto-off` are three different rows, and core has no function that
		// writes any of them on their own.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core exposes no accessor that can write these values; the caches this write invalidates are busted immediately below.
		$wpdb->update( $wpdb->options, array( 'autoload' => $autoload ), array( 'option_name' => $name ) );

		if ( function_exists( 'wp_cache_delete' ) ) {
			// Both layers `get_option()` could serve this row from, exactly
			// as core's own option writers do.
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Whether the autoload column now holds what the snapshot recorded,
	 * allowing for 6.6's rename of `yes`/`no` to `on`/`off`. PURE.
	 *
	 * @param string      $wanted The snapshot's `autoload` column.
	 * @param string|null $stored What the table holds now, or null when it could not be read.
	 */
	public static function autoload_matches( string $wanted, ?string $stored ): bool {
		if ( null === $stored ) {
			// Nothing to compare against; the value check stands on its own.
			return true;
		}

		$normalise = static function ( string $value ): string {
			$value = strtolower( $value );

			return self::AUTOLOAD_ALIASES[ $value ] ?? $value;
		};

		return $normalise( $wanted ) === $normalise( $stored );
	}

	/**
	 * The `autoload` column for an option right now, or null when there is
	 * no such row and when it cannot be read.
	 *
	 * Read straight from the table: core exposes no accessor for this
	 * column, and `wp_set_option_autoload()` can only ever write `on`/`off`.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function stored_autoload( string $name ): ?string {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirming a restore must read the row itself; there is no core accessor for this column and the object cache does not hold it.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, $name ) );

		return is_string( $raw ) ? $raw : null;
	}

	/**
	 * The serialized string stored for an option right now, or null when
	 * there is no such row.
	 *
	 * Through `get_option()` when nothing filters the option; straight from
	 * the table when something does, because then `get_option()` reports the
	 * filter's answer rather than the row's.
	 *
	 * @param string $name Option name.
	 */
	private static function stored( string $name ): ?string {
		global $wpdb;

		$filtered = has_filter( "option_{$name}" ) || has_filter( "pre_option_{$name}" ) || has_filter( 'pre_option' ) || has_filter( "default_option_{$name}" );

		if ( $filtered && is_object( $wpdb ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirming a restore must read the row itself: get_option() is filtered for this option, and a cache would report the value we just asked for.
			$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );

			return is_string( $raw ) ? $raw : null;
		}

		$value = get_option( $name, self::MISSING );

		return self::MISSING === $value ? null : (string) maybe_serialize( $value );
	}

	/**
	 * One keyset page of non-transient option rows, shared by `capture()`
	 * and `current()`.
	 *
	 * @param \wpdb $wpdb    Database object.
	 * @param int   $last_id `option_id` of the last row already read; 0 for the first page.
	 * @return array<int,array<string,mixed>>
	 */
	private static function fetch_page( \wpdb $wpdb, int $last_id ): array {
		$like_transient      = $wpdb->esc_like( '_transient_' ) . '%';
		$like_site_transient = $wpdb->esc_like( '_site_transient_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live options are exactly what a snapshot (or a diff against the live table) needs; a cached read could miss a value the update is about to overwrite.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_id, option_name, option_value, autoload FROM %i WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_id > %d ORDER BY option_id LIMIT %d',
				$wpdb->prefix . 'options',
				$like_transient,
				$like_site_transient,
				$last_id,
				self::PAGE_SIZE
			),
			ARRAY_A
		);
	}

	/**
	 * One row of the document, `"<name>":{...}`.
	 *
	 * @param string $name     Option name.
	 * @param string $value    Raw `option_value`.
	 * @param string $autoload Raw `autoload`.
	 * @throws \RuntimeException When the row cannot be encoded. Never skipped:
	 *                           a snapshot missing a row would later report
	 *                           that option as "added" and delete it.
	 */
	private static function encode_row( string $name, string $value, string $autoload ): string {
		$row = array(
			'v' => $value,
			'a' => self::is_utf8( $autoload ) ? $autoload : 'yes',
		);
		$key = $name;

		if ( ! self::is_utf8( $value ) ) {
			$row['v'] = base64_encode( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JSON cannot carry non-UTF-8 bytes; this keeps the value byte-identical.
			$row['e'] = 'b64';
		}

		if ( ! self::is_utf8( $name ) ) {
			$key      = 'b64:' . base64_encode( $name ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- As above, for the option's name.
			$row['n'] = 'b64';
		}

		$encoded_key = static::encode_json( $key );
		$encoded_row = static::encode_json( $row );

		if ( ! is_string( $encoded_key ) || ! is_string( $encoded_row ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s: option name. */
					__( 'The option "%s" could not be encoded, so no options snapshot was taken.', 'dragon-safe-updates' ),
					self::is_utf8( $name ) ? $name : $key
				)
			);
		}

		return $encoded_key . ':' . $encoded_row;
	}

	/**
	 * Compress one fragment, refusing to carry on when it cannot be.
	 *
	 * `deflate_add()` returns `string|false`, and casting that to a string
	 * turns a failure into an empty one: the rows it held would vanish
	 * while `capture()` reported ok and wrote a valid sha256 over a
	 * truncated file, which a restore would then replay as the whole
	 * options table.
	 *
	 * @param \DeflateContext $context Deflate context.
	 * @param string          $data    Fragment to compress.
	 * @param int             $flush   `ZLIB_NO_FLUSH` or `ZLIB_FINISH`.
	 * @return string
	 * @throws \RuntimeException When the fragment cannot be compressed.
	 */
	protected static function deflate( $context, string $data, int $flush ): string {
		$compressed = static::deflate_fragment( $context, $data, $flush );

		if ( false === $compressed ) {
			throw new \RuntimeException( __( 'The options snapshot could not be compressed in full, so it was not written.', 'dragon-safe-updates' ) );
		}

		return $compressed;
	}

	/**
	 * The raw `deflate_add()` call. Its own method so a test can make it fail.
	 *
	 * @param \DeflateContext $context Deflate context.
	 * @param string          $data    Fragment to compress.
	 * @param int             $flush   `ZLIB_NO_FLUSH` or `ZLIB_FINISH`.
	 * @return string|false
	 */
	protected static function deflate_fragment( $context, string $data, int $flush ) {
		return deflate_add( $context, $data, $flush );
	}

	/**
	 * JSON-encode one fragment. Its own method so a test can make it fail.
	 *
	 * @param mixed $data Data.
	 * @return string|false
	 */
	protected static function encode_json( $data ) {
		return wp_json_encode( $data );
	}

	/**
	 * Whether a string is valid UTF-8.
	 *
	 * @param string $text Text.
	 */
	private static function is_utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}
}
