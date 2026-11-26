<?php
/**
 * Plugin settings: defaults, sanitization, and storage.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `defaults()` and `sanitize()` are kept pure (no option reads/writes) so
 * they can be unit tested without a database. `get()` is the WordPress-glue
 * read path.
 */
class Settings {

	/**
	 * Option holding the settings array.
	 */
	const OPTION = 'dragonsafeupdates_settings';

	/**
	 * Probe targets `sanitize()` accepts; anything else is dropped.
	 *
	 * @var array<int,string>
	 */
	private const KNOWN_TARGETS = array( 'home', 'admin', 'login', 'checkout', 'cart', 'shop', 'post', 'page', 'rest' );

	/**
	 * Inclusive clamp ranges for the integer settings, keyed by setting name.
	 *
	 * @var array<string,array{0:int,1:int}>
	 */
	private const INT_RANGES = array(
		'retention_per_package' => array( 1, 20 ),
		'storage_cap_mb'        => array( 16, 8192 ),
		'package_cap_mb'        => array( 16, 8192 ),
		'table_cap_mb'          => array( 16, 8192 ),
		'tables_cap_mb'         => array( 16, 8192 ),
		'options_cap_mb'        => array( 16, 8192 ),
		'probe_timeout'         => array( 5, 60 ),
		'run_budget'            => array( 20, 300 ),
		'watch_hours'           => array( 1, 720 ),
	);

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'auto_rollback'         => true,
			'retention_per_package' => 3,
			'storage_cap_mb'        => 1024,
			'package_cap_mb'        => 512,
			'table_cap_mb'          => 64,
			'tables_cap_mb'         => 256,
			'options_cap_mb'        => 32,
			'probe_timeout'         => 15,
			'run_budget'            => 60,
			'watch_hours'           => 72,
			'email_on_rollback'     => true,
			'targets_enabled'       => self::KNOWN_TARGETS,
			'custom_urls'           => array(),
			'table_pins'            => array(),
		);
	}

	/**
	 * The stored settings, merged over defaults so a missing/partial option
	 * (fresh install, or a key added by a later version) still resolves.
	 *
	 * @return array<string,mixed>
	 */
	private static function all(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return array_merge( self::defaults(), $stored );
	}

	/**
	 * A single setting value.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();

		return $all[ $key ] ?? null;
	}

	/**
	 * Sanitize a raw (e.g. `$_POST`) settings array into a clean array with
	 * only known keys, coerced types, and clamped ranges.
	 *
	 * Pure: takes the raw array, returns the clean one. No option reads or
	 * writes here.
	 *
	 * @param array<string,mixed>    $raw             Raw input.
	 * @param string                 $table_prefix    The site's table prefix. A pin must sit under it;
	 *                                                '' skips that check (`Table_Detector::candidates()`
	 *                                                enforces it again either way).
	 * @param array<int,string>|null $installed_slugs Installed plugin directory names. When given, a
	 *                                                pin entry for anything else is dropped.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $raw, string $table_prefix = '', ?array $installed_slugs = null ): array {
		$defaults = self::defaults();
		$clean    = array( 'auto_rollback' => ! empty( $raw['auto_rollback'] ) );

		foreach ( self::INT_RANGES as $key => $range ) {
			list( $min, $max ) = $range;
			$value             = $raw[ $key ] ?? $defaults[ $key ];
			$clean[ $key ]     = max( $min, min( $max, (int) $value ) );
		}

		$clean['email_on_rollback'] = ! empty( $raw['email_on_rollback'] );
		$clean['targets_enabled']   = self::sanitize_targets( $raw['targets_enabled'] ?? $defaults['targets_enabled'] );
		$clean['custom_urls']       = self::sanitize_custom_urls( $raw['custom_urls'] ?? $defaults['custom_urls'] );
		$clean['table_pins']        = self::sanitize_table_pins( $raw['table_pins'] ?? $defaults['table_pins'], $table_prefix, $installed_slugs );

		return $clean;
	}

	/**
	 * Keep only recognised probe targets.
	 *
	 * @param mixed $raw_targets Raw `targets_enabled` input.
	 * @return array<int,string>
	 */
	private static function sanitize_targets( $raw_targets ): array {
		if ( ! is_array( $raw_targets ) ) {
			return array();
		}

		$clean = array();

		foreach ( $raw_targets as $target ) {
			if ( is_string( $target ) && in_array( $target, self::KNOWN_TARGETS, true ) ) {
				$clean[] = $target;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Keep only custom probe URLs that pass `Probe_Targets::validate_custom_url()`:
	 * this site's own host/scheme/port, no userinfo.
	 *
	 * @param mixed $raw_urls Raw `custom_urls` input.
	 * @return array<int,string>
	 */
	private static function sanitize_custom_urls( $raw_urls ): array {
		if ( ! is_array( $raw_urls ) ) {
			return array();
		}

		$home  = home_url( '/' );
		$clean = array();

		foreach ( $raw_urls as $raw_url ) {
			if ( ! is_string( $raw_url ) || '' === trim( $raw_url ) ) {
				continue;
			}

			$validated = Probe_Targets::validate_custom_url( trim( $raw_url ), $home );

			if ( is_wp_error( $validated ) ) {
				continue;
			}

			$clean[] = $validated;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Clean the per-package table pin/unpin overrides `Table_Detector::candidates()`
	 * takes (via `Snapshot`): manual escape hatches for a table the slug/alias
	 * rule misses (`pins`) or wrongly claims (`unpins`).
	 *
	 * Shape: `[ slug => [ 'pins' => [table names], 'unpins' => [table names] ] ]`.
	 * The key is the package's RAW directory name - `Snapshot` looks pins up by
	 * it, so `sanitize_key()` would orphan the pins of `Acme.Forms` - and must
	 * name an installed package when the list is given. A pin must sit under
	 * the site prefix and may never be a core table or one of this plugin's
	 * own (spec 1.3, amended 2026-09-21): a pinned table is dumped and, on a
	 * rollback, dropped and recreated. An entry whose lists are both empty
	 * after cleaning is dropped rather than kept as a no-op.
	 *
	 * @param mixed                  $raw_pins        Raw `table_pins` input.
	 * @param string                 $table_prefix    Site table prefix, '' to skip the prefix check.
	 * @param array<int,string>|null $installed_slugs Installed plugin directory names, or null.
	 * @return array<string,array{pins:array<int,string>,unpins:array<int,string>}>
	 */
	private static function sanitize_table_pins( $raw_pins, string $table_prefix = '', ?array $installed_slugs = null ): array {
		if ( ! is_array( $raw_pins ) ) {
			return array();
		}

		$clean = array();

		foreach ( $raw_pins as $slug => $entry ) {
			if ( ! is_string( $slug ) || ! is_array( $entry ) || ! self::is_pin_slug( $slug, $installed_slugs ) ) {
				continue;
			}

			$pins   = self::sanitize_table_name_list( $entry['pins'] ?? array() );
			$unpins = self::sanitize_table_name_list( $entry['unpins'] ?? array() );

			if ( '' !== $table_prefix ) {
				$pins = Table_Detector::eligible( $pins, $table_prefix );
			}

			if ( array() === $pins && array() === $unpins ) {
				continue;
			}

			$clean[ $slug ] = array(
				'pins'   => $pins,
				'unpins' => $unpins,
			);
		}

		return $clean;
	}

	/**
	 * Whether a pin entry's key can be a plugin directory name.
	 *
	 * @param string                 $slug            Raw key.
	 * @param array<int,string>|null $installed_slugs Installed directory names, or null when unknown.
	 */
	private static function is_pin_slug( string $slug, ?array $installed_slugs ): bool {
		if ( '' === $slug || '.' === $slug || strlen( $slug ) > 200 || str_contains( $slug, '..' ) || 1 === preg_match( '#[/\\\\\x00-\x1f]#', $slug ) ) {
			return false;
		}

		return null === $installed_slugs || in_array( $slug, $installed_slugs, true );
	}

	/**
	 * Keep only plain table basenames: letters, digits and underscore, the
	 * character set every table name `Table_Detector`/`Table_Dump` ever
	 * produce or accept.
	 *
	 * @param mixed $raw_names Raw list of table names.
	 * @return array<int,string>
	 */
	private static function sanitize_table_name_list( $raw_names ): array {
		if ( ! is_array( $raw_names ) ) {
			return array();
		}

		$clean = array();

		foreach ( $raw_names as $name ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) {
				$clean[] = $name;
			}
		}

		return array_values( array_unique( $clean ) );
	}
}
