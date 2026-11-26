<?php
/**
 * The cached probe baseline: what the site looked like, and whether that
 * reading still describes this site.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A baseline is the probe set an update's results are compared against. The
 * best one is taken in the run itself, but on the bulk and AJAX paths core
 * turns maintenance mode on before `upgrader_pre_install` and off again only
 * after the whole loop, so every in-run baseline probe sees the maintenance
 * page rather than the site. Those runs fall back to the last set this site
 * recorded, kept in the `dragonsafeupdates_last_probe` option.
 *
 * A cached reading is only worth comparing STATUSES against while the site is
 * still in the same shape it was measured in. That is what `fingerprint()`
 * records and `matches()` decides: a cache captured while other plugins were
 * deactivated, on a different theme, at a different home URL or over a
 * different target set is a `cache_mismatch` - kept for soft flags, never
 * allowed to call an update a failure (spec 1.7, revised 2026-09-20; this is
 * the exact shape that rolled a good update back in wp-env).
 *
 * `matches()` and `usable()` are pure; `fingerprint()`, `remember()` and
 * `load()` are the only members that touch WordPress.
 */
class Baseline {

	/**
	 * Option holding the last probe set this site recorded. Autoloaded off:
	 * it is only ever read during an update or on the Safe Updates screens.
	 */
	public const OPTION = 'dragonsafeupdates_last_probe';

	/**
	 * What the site looked like when a baseline was taken.
	 *
	 * Every field is one the probe statuses depend on: the home URL and the
	 * loopback base decide what is actually requested, the target key set
	 * decides what was measured, and the active plugins and the stylesheet
	 * decide what answers. A change in any of them makes a stored status a
	 * reading of a different site.
	 *
	 * @param array<int,mixed>|null $targets Targets the baseline was (or will be) taken over,
	 *                                       as `Probe_Targets::resolve()` builds them, or a plain
	 *                                       list of target keys. Resolved from settings when null.
	 * @param array<int,string>     $also_active Plugin files to count as active on top of the
	 *                                           stored list: the ones a probe forced on.
	 * @return array{home:string,loopback_base:string,targets:array<int,string>,plugins:string,stylesheet:string}
	 */
	public static function fingerprint( ?array $targets = null, array $also_active = array() ): array {
		$targets = is_array( $targets ) ? $targets : Probe_Targets::resolve( new Settings() );
		$keys    = array();

		foreach ( $targets as $target ) {
			if ( is_array( $target ) && isset( $target['key'] ) ) {
				$keys[] = self::target_identity( (string) $target['key'], (string) ( $target['url'] ?? '' ) );
			} elseif ( is_string( $target ) ) {
				$keys[] = $target;
			}
		}

		sort( $keys );

		$plugins = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );

		foreach ( $also_active as $file ) {
			if ( is_string( $file ) && '' !== $file ) {
				$plugins[] = $file;
			}
		}

		$plugins = array_values( array_unique( $plugins ) );

		sort( $plugins );

		return array(
			'home'          => (string) home_url( '/' ),
			'loopback_base' => Prober::loopback_base(),
			'targets'       => array_values( $keys ),
			'plugins'       => md5( serialize( array_values( $plugins ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hashing a local string list for comparison; never unserialized, never stored raw.
			'stylesheet'    => (string) get_stylesheet(),
		);
	}

	/**
	 * Whether a stored fingerprint still describes the site `$current` was
	 * taken on. PURE.
	 *
	 * A stored value with no fingerprint at all - every baseline written
	 * before this rule existed - is a mismatch, not an error: it is used for
	 * soft flags and nothing else.
	 *
	 * @param array<string,mixed> $stored  Fingerprint stored beside a cached baseline.
	 * @param array<string,mixed> $current `fingerprint()` for the site right now.
	 */
	public static function matches( array $stored, array $current ): bool {
		if ( array() === $stored || array() === $current ) {
			return false;
		}

		foreach ( array( 'home', 'loopback_base', 'plugins', 'stylesheet' ) as $field ) {
			if ( ! array_key_exists( $field, $stored ) || (string) ( $current[ $field ] ?? '' ) !== (string) $stored[ $field ] ) {
				return false;
			}
		}

		if ( ! array_key_exists( 'targets', $stored ) ) {
			return false;
		}

		return self::target_keys( $stored ) === self::target_keys( $current );
	}

	/**
	 * Only the results that are worth comparing against. PURE.
	 *
	 * An inconclusive or maintenance-mode reading is not a baseline, it is
	 * the absence of one, so it is dropped: the target is then judged on its
	 * own result alone, which is the conservative reading - `home_not_ok`,
	 * `login_form_missing` and `no_response` all need a known-good baseline
	 * before they will call a hard failure. A skipped target was never
	 * requested at all.
	 *
	 * A conclusive reading is always kept, including a FAILING one, so spec
	 * 1.7's "already broken before the update" rule still has the evidence it
	 * needs on the next run.
	 *
	 * @param array<string,mixed> $results Raw probe results, keyed by target key.
	 * @return array<string,array<string,mixed>>
	 */
	public static function usable( array $results ): array {
		$usable = array();

		foreach ( $results as $key => $result ) {
			if ( is_array( $result ) && Probe_Result::is_conclusive( $result ) && ! array_key_exists( 'skipped', $result ) ) {
				$usable[ (string) $key ] = $result;
			}
		}

		return $usable;
	}

	/**
	 * Remember a probe set as the baseline the next run falls back to.
	 *
	 * Verified by reading the option back, not by `update_option()`'s
	 * answer: core returns false both for a refused write and for a value
	 * that was already identical, and the screen that reports "baseline
	 * saved" has to tell those apart. A caller with nothing usable to keep
	 * gets false, because nothing was kept.
	 *
	 * @param array<string,mixed>   $results Probe results to keep.
	 * @param array<int,mixed>|null $targets     The targets they were taken over; see `fingerprint()`.
	 * @param array<int,string>     $also_active Plugin files the probes saw forced active.
	 * @return bool Whether the stored baseline is now this set.
	 */
	public static function remember( array $results, ?array $targets = null, array $also_active = array() ): bool {
		$usable = self::usable( $results );

		if ( array() === $usable ) {
			return false;
		}

		update_option(
			self::OPTION,
			array(
				'at'          => time(),
				'results'     => $usable,
				'fingerprint' => self::fingerprint( $targets, $also_active ),
			),
			false
		);

		$stored = self::load();

		return null !== $stored && $stored['results'] === $usable;
	}

	/**
	 * The stored baseline, or null when there is nothing usable to load.
	 *
	 * `fingerprint` is always present in the returned shape, as an empty
	 * array for a value written before fingerprints existed, so callers never
	 * have to tell "no fingerprint" from "unreadable option".
	 *
	 * @return array{at:int,results:array<string,array<string,mixed>>,fingerprint:array<string,mixed>}|null
	 */
	public static function load(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || ! is_array( $stored['results'] ?? null ) || array() === $stored['results'] ) {
			return null;
		}

		return array(
			'at'          => (int) ( $stored['at'] ?? 0 ),
			'results'     => $stored['results'],
			'fingerprint' => is_array( $stored['fingerprint'] ?? null ) ? $stored['fingerprint'] : array(),
		);
	}

	/**
	 * The cached baseline graded for use by a run probing `$targets`: what to
	 * compare against, where it came from, and whether it may be used to
	 * decide that an update broke something.
	 *
	 * `source` is `cache` when the stored fingerprint still matches this
	 * site, `cache_mismatch` when it does not (kept for soft flags, never
	 * trusted for a hard failure), and `none` when there is nothing usable
	 * stored at all.
	 *
	 * @param array<int,mixed>|null $targets The run's targets; see `fingerprint()`.
	 * @return array{results:array<string,array<string,mixed>>,source:string,trusted:bool,at:int}
	 */
	public static function cached( ?array $targets = null ): array {
		$none = array(
			'results' => array(),
			'source'  => 'none',
			'trusted' => false,
			'at'      => 0,
		);

		$cached = self::load();

		if ( null === $cached ) {
			return $none;
		}

		$results = self::usable( $cached['results'] );

		if ( array() === $results ) {
			return $none;
		}

		$trusted = self::matches( $cached['fingerprint'], self::fingerprint( $targets ) );

		return array(
			'results' => $results,
			'source'  => $trusted ? 'cache' : 'cache_mismatch',
			'trusted' => $trusted,
			'at'      => $cached['at'],
		);
	}

	/**
	 * What identifies a target in a fingerprint. PURE.
	 *
	 * A built-in target is its key: the page behind `post` or `page` moves
	 * whenever something newer is published, and that is still the same
	 * probe. A custom target is the key AND the URL the owner typed, because
	 * `custom-0` is only a position in a list: a reading of `/shop/` is not
	 * a baseline for `/account/`.
	 *
	 * @param string $key Target key.
	 * @param string $url Target URL.
	 */
	private static function target_identity( string $key, string $url ): string {
		if ( '' === $url || ! str_starts_with( $key, 'custom-' ) ) {
			return $key;
		}

		return $key . '|' . $url;
	}

	/**
	 * A fingerprint's target keys, sorted, as plain strings.
	 *
	 * @param array<string,mixed> $fingerprint A fingerprint.
	 * @return array<int,string>
	 */
	private static function target_keys( array $fingerprint ): array {
		$keys = array_map( 'strval', (array) ( $fingerprint['targets'] ?? array() ) );

		sort( $keys );

		return array_values( $keys );
	}
}
