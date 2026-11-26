<?php
/**
 * The key every snapshot file is encrypted with.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Vault class.
 *
 * One random 32-byte key per site, created the first time a snapshot is
 * taken and kept in a non-autoloaded option. It is not derived from the
 * wp-config salts: security plugins rotate those, and a rotation would make
 * every snapshot unreadable at the moment a rollback is needed. Keeping it in
 * the database costs nothing against the threat it answers, someone fetching
 * a file from the store over HTTP: a reader who already holds the database
 * holds the live tables the dumps were copied from.
 *
 * The key is read and created with direct queries. `add_option()` is an
 * upsert, so a read that failed for a moment followed by `add_option()` would
 * replace the key and orphan every snapshot. Here a failed read returns null
 * and creates nothing; a missing row is created with `INSERT IGNORE`, which
 * never overwrites, and the row is read back.
 */
class Vault {

	/**
	 * Option holding the key. Its name carries "secret" and "_key", so audit
	 * logs that hide secret-shaped option values hide this one.
	 */
	public const KEY_OPTION = 'dragonsafeupdates_snapshot_secret_key';

	/**
	 * Prefix of the stored value: a version tag, then the base64 key.
	 */
	private const PREFIX = 'k1:';

	/**
	 * Key length in bytes, as XChaCha20-Poly1305 secretstream needs. A
	 * literal, so this file loads on a host without the sodium extension.
	 */
	public const KEY_BYTES = 32;

	/**
	 * The key, once read in this request.
	 *
	 * @var string|null
	 */
	private static ?string $key = null;

	/**
	 * The site's snapshot key (32 raw bytes), created when there is none yet.
	 * Null when the options table could not be read or holds a value of the
	 * wrong shape; nothing is created or replaced then.
	 *
	 * @param \wpdb|null $wpdb Database object; the global one when null.
	 */
	public static function key( ?\wpdb $wpdb = null ): ?string {
		if ( null !== self::$key ) {
			return self::$key;
		}

		$wpdb = $wpdb ?? ( $GLOBALS['wpdb'] ?? null );

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		$stored = self::read( $wpdb );

		if ( false === $stored ) {
			return null;
		}

		if ( null === $stored ) {
			$value = self::PREFIX . base64_encode( random_bytes( self::KEY_BYTES ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Storing random key bytes as text.

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE never replaces an existing key; add_option() is an upsert and could.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::KEY_OPTION, $value, 'off' ) );

			wp_cache_delete( self::KEY_OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );

			$stored = self::read( $wpdb );
		}

		if ( ! is_string( $stored ) ) {
			return null;
		}

		$key = self::decode( $stored );

		if ( null !== $key ) {
			self::$key = $key;
		}

		return $key;
	}

	/**
	 * A short, non-secret name for a key, stored with each snapshot so a
	 * snapshot taken with a different key is recognised before a restore is
	 * attempted. PURE.
	 *
	 * @param string $key Raw key.
	 */
	public static function key_id( string $key ): string {
		return substr( hash_hmac( 'sha256', 'dragonsafeupdates-key-id', $key ), 0, 16 );
	}

	/**
	 * The current key's id, or null when there is no usable key.
	 *
	 * @param \wpdb|null $wpdb Database object; the global one when null.
	 */
	public static function current_key_id( ?\wpdb $wpdb = null ): ?string {
		$key = self::key( $wpdb );

		return null === $key ? null : self::key_id( $key );
	}

	/**
	 * Forget the key read in this request. For tests, and after uninstall.
	 */
	public static function reset(): void {
		self::$key = null;
	}

	/**
	 * Decode a stored value. PURE.
	 *
	 * @param string $stored Stored option value.
	 */
	public static function decode( string $stored ): ?string {
		if ( ! str_starts_with( $stored, self::PREFIX ) ) {
			return null;
		}

		$key = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reading the key this class stored.

		return ( is_string( $key ) && self::KEY_BYTES === strlen( $key ) ) ? $key : null;
	}

	/**
	 * The stored value: a string, null when there is no row, false when the
	 * read failed.
	 *
	 * @param \wpdb $wpdb Database object.
	 * @return string|null|false
	 */
	private static function read( \wpdb $wpdb ) {
		$wpdb->last_error = '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read straight from the table: a cached or filtered value must not decide which key encrypts a snapshot.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::KEY_OPTION ) );

		if ( '' !== (string) $wpdb->last_error ) {
			return false;
		}

		return null === $value ? null : (string) $value;
	}
}
