<?php
/**
 * Measures how much protection this site's environment can actually give.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How much protection an update gets depends on the environment: whether the
 * site can reach itself over a loopback request and get its own scrape
 * markers back, the filesystem method, whether the mu-loader is installed,
 * whether snapshot storage is writable and has room, whether `ZipArchive` is
 * available, OPcache's invalidation confidence, and `DISALLOW_FILE_MODS`.
 *
 * `run()` measures all of that (the only method here that touches the
 * environment) and caches the result for an hour; `quick()` is the cheap
 * read path every other admin page load uses - it returns the cache, or,
 * when there isn't one yet, every cheap environment fact with the loopback
 * probe left unknown (`null`) rather than making an HTTP request. `level()`
 * and `reasons()` are pure reductions of either result.
 */
class Preflight {

	/**
	 * Transient the measured result is cached under.
	 */
	const TRANSIENT = 'dragonsafeupdates_preflight';

	/**
	 * Option holding the last full preflight's loopback result (autoload off).
	 */
	const OPTION = 'dragonsafeupdates_preflight_last';

	/**
	 * Free space below this is called out as low in `reasons()`.
	 */
	const LOW_FREE_BYTES = 256 * 1024 * 1024;

	/**
	 * Seconds the first-view probe waits. Short on purpose: this one runs
	 * inside the render of the plugin's own screen, with somebody watching
	 * an empty page, and the answer it is after ("can this site reach
	 * itself at all") does not need a generous timeout.
	 */
	const FIRST_VIEW_TIMEOUT = 5;

	/**
	 * Measure the environment and cache the result for an hour.
	 *
	 * @param bool                $force      Re-measure even when a cached result exists.
	 * @param array<string,mixed> $probe_opts Extra `Prober::run()` options for the loopback probe.
	 * @return array{loopback:bool,scrape:bool,fs_method:string,mu:string,storage_writable:bool,free_bytes:?int,zip:bool,opcache:array,file_mods_disallowed:bool,checked_at:int}
	 */
	public static function run( bool $force = false, array $probe_opts = array() ): array {
		if ( ! $force ) {
			$cached = get_transient( self::TRANSIENT );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$loopback_probe = self::probe_home( $probe_opts );

		$result = array_merge(
			array(
				'loopback' => $loopback_probe['loopback'],
				'scrape'   => $loopback_probe['scrape'],
			),
			self::environment()
		);

		set_transient( self::TRANSIENT, $result, HOUR_IN_SECONDS );

		self::remember( $result, time() );

		return $result;
	}

	/**
	 * The preflight the plugin's own screen runs on its first view.
	 *
	 * The attempt is recorded BEFORE the probe goes out. A loopback that
	 * never answers ends the request with a time-limit fatal, which is not
	 * a `Throwable` and so leaves nothing on record: every later view would
	 * find no preflight, probe again, and die again, and the screen would be
	 * unreachable for good. A stamp written first is read as "checked, and
	 * the loopback did not work", which is exactly what happened.
	 *
	 * The probe itself is bounded: a short timeout, and no retry of a
	 * request that did not answer at all.
	 *
	 * @param int $now Unix time.
	 * @return array<string,mixed> A `run()` result.
	 */
	public static function run_first_view( int $now ): array {
		self::remember_attempt( $now );

		return self::run(
			true,
			array(
				'timeout'         => self::FIRST_VIEW_TIMEOUT,
				'transport_retry' => false,
			)
		);
	}

	/**
	 * Record that a full preflight was attempted right now, before it is.
	 *
	 * @param int $now Unix time.
	 */
	public static function remember_attempt( int $now ): void {
		self::remember( array(), $now );
	}

	/**
	 * Persist the loopback half of a full preflight.
	 *
	 * The hourly transient is a cache and can vanish at any time; without a
	 * durable record the screens had no way to tell "tested an hour and a
	 * minute ago, fine" from "never tested", and reported both as Full.
	 * Autoload off: it is read on this plugin's own screens and in Site
	 * Health, not on every request.
	 *
	 * @param array<string,mixed> $result A `run()` result.
	 * @param int                 $now    Unix time of the check.
	 */
	public static function remember( array $result, int $now ): void {
		update_option(
			self::OPTION,
			array(
				'at'       => $now,
				'loopback' => (bool) ( $result['loopback'] ?? false ),
				'scrape'   => (bool) ( $result['scrape'] ?? false ),
			),
			false
		);
	}

	/**
	 * The last persisted full preflight, or null when none was ever run.
	 *
	 * @return array{at:int,loopback:bool,scrape:bool}|null
	 */
	public static function last(): ?array {
		$stored = get_option( self::OPTION, null );

		if ( ! is_array( $stored ) || empty( $stored['at'] ) ) {
			return null;
		}

		return array(
			'at'       => (int) $stored['at'],
			'loopback' => ! empty( $stored['loopback'] ),
			'scrape'   => ! empty( $stored['scrape'] ),
		);
	}

	/**
	 * Whether a full preflight is due: none on record, or older than a day.
	 * The plugin's own screen runs one on its first view when this is true,
	 * and the daily cron runs one regardless.
	 *
	 * @param int $now Unix time.
	 */
	public static function needs_full( int $now ): bool {
		$last = self::last();

		return null === $last || $now - $last['at'] > DAY_IN_SECONDS;
	}

	/**
	 * The cached result, or, when there isn't one, every cheap environment
	 * fact with `loopback`/`scrape` left `null` (unknown) - this never
	 * probes the site over HTTP, so it is safe to call on a normal admin
	 * page load.
	 *
	 * @return array{loopback:?bool,scrape:?bool,fs_method:string,mu:string,storage_writable:bool,free_bytes:?int,zip:bool,opcache:array,file_mods_disallowed:bool,checked_at:int}
	 */
	public static function quick(): array {
		$cached = get_transient( self::TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		// No cached reading: the loopback half comes from the last full
		// preflight on record - null when there has never been one, which
		// `level()` reports as `unchecked`, never as `full`.
		$last = self::last();

		return array_merge(
			self::environment(),
			array(
				'loopback'   => null === $last ? null : $last['loopback'],
				'scrape'     => null === $last ? null : $last['scrape'],
				'checked_at' => null === $last ? 0 : $last['at'],
			)
		);
	}

	/**
	 * The protection level a measured/cheap result implies.
	 *
	 * PURE: no WordPress calls beyond translation. `null` loopback/scrape
	 * (not checked yet) is treated as passing rather than failing - only an
	 * explicit `false` downgrades the level - so a fresh, uncached site
	 * reads as `full` until a real probe says otherwise.
	 *
	 * @param array<string,mixed> $r A `run()`/`quick()` result.
	 * @return 'full'|'files_only'|'monitoring_only'|'unchecked'
	 */
	public static function level( array $r ): string {
		$file_mods_disallowed = (bool) ( $r['file_mods_disallowed'] ?? false );
		$storage_writable     = (bool) ( $r['storage_writable'] ?? true );

		// No snapshot is taken when it cannot be encrypted.
		if ( $file_mods_disallowed || ! $storage_writable || is_string( $r['encryption'] ?? null ) ) {
			return 'monitoring_only';
		}

		if ( false === ( $r['loopback'] ?? null ) || false === ( $r['scrape'] ?? null ) ) {
			return 'files_only';
		}

		// Never tested is not the same as tested and fine.
		if ( null === ( $r['loopback'] ?? null ) || null === ( $r['scrape'] ?? null ) ) {
			return 'unchecked';
		}

		return 'full';
	}

	/**
	 * Human-readable lines, one per degraded item found in a result.
	 *
	 * PURE: no WordPress calls beyond `__()`.
	 *
	 * @param array<string,mixed> $r A `run()`/`quick()` result.
	 * @return string[]
	 */
	public static function reasons( array $r ): array {
		$reasons = array();

		if ( false === ( $r['loopback'] ?? null ) ) {
			$reasons[] = __( 'The site could not reach itself over a loopback request.', 'dragon-safe-updates' );
		}

		if ( false === ( $r['scrape'] ?? null ) ) {
			$reasons[] = __( 'Scrape markers did not come back from the loopback request - a page cache or CDN may be sitting in front of it.', 'dragon-safe-updates' );
		}

		$fs_method = (string) ( $r['fs_method'] ?? '' );

		if ( '' !== $fs_method && 'direct' !== $fs_method ) {
			$reasons[] = __( 'The filesystem method is not "direct" - the update queue and manual rollback will ask for credentials.', 'dragon-safe-updates' );
		}

		$mu = (string) ( $r['mu'] ?? '' );

		if ( in_array( $mu, array( 'missing', 'stale', 'unwritable' ), true ) ) {
			$reasons[] = sprintf(
				/* translators: %s: mu-loader status, e.g. "not installed" or "out of date". */
				__( 'The mu-loader is %s.', 'dragon-safe-updates' ),
				Labels::mu_status( $mu )
			);
		}

		if ( false === ( $r['storage_writable'] ?? null ) ) {
			$reasons[] = __( 'Snapshot storage is not writable.', 'dragon-safe-updates' );
		}

		if ( is_string( $r['encryption'] ?? null ) ) {
			$reasons[] = (string) $r['encryption'];
		}

		$free_bytes = $r['free_bytes'] ?? null;

		if ( null !== $free_bytes && (int) $free_bytes < self::LOW_FREE_BYTES ) {
			$reasons[] = sprintf(
				/* translators: %s: disk space threshold, e.g. "256 MB". */
				__( 'Free disk space is under %s.', 'dragon-safe-updates' ),
				size_format( self::LOW_FREE_BYTES )
			);
		}

		if ( false === ( $r['zip'] ?? null ) ) {
			$reasons[] = __( 'The PHP zip extension (ZipArchive) is not available, so no file snapshot can be taken.', 'dragon-safe-updates' );
		}

		$opcache = (array) ( $r['opcache'] ?? array() );

		if ( 'reduced' === ( $opcache['confidence'] ?? '' ) ) {
			$reasons[] = sprintf(
				/* translators: %s: why OPcache invalidation confidence is reduced. */
				__( 'OPcache invalidation confidence is reduced: %s.', 'dragon-safe-updates' ),
				Labels::opcache_reason( (string) ( $opcache['reason'] ?? '' ) )
			);
		}

		if ( true === ( $r['file_mods_disallowed'] ?? false ) ) {
			$reasons[] = __( 'File modifications are disallowed on this site (DISALLOW_FILE_MODS).', 'dragon-safe-updates' );
		}

		return $reasons;
	}

	/**
	 * Probe only the `home` target `Probe_Targets::resolve()` builds, so a
	 * disabled/missing `home` target reads as an unreachable loopback rather
	 * than skipping the check.
	 *
	 * @param array<string,mixed> $probe_opts Extra `Prober::run()` options.
	 * @return array{loopback:bool,scrape:bool}
	 */
	private static function probe_home( array $probe_opts = array() ): array {
		$targets = array_values(
			array_filter(
				Probe_Targets::resolve( new Settings() ),
				static fn( array $target ): bool => 'home' === ( $target['key'] ?? '' )
			)
		);

		$results = Prober::run( $targets, array_merge( array( 'stop_on' => 'none' ), $probe_opts ) );
		$home    = $results['home'] ?? null;

		return array(
			'loopback' => is_array( $home ) && null === $home['error'],
			'scrape'   => is_array( $home ) && 'ok' === ( $home['scrape'] ?? null ),
		);
	}

	/**
	 * Every cheap environment fact - no HTTP request.
	 *
	 * @return array{fs_method:string,mu:string,storage_writable:bool,free_bytes:?int,zip:bool,encryption:?string,opcache:array,file_mods_disallowed:bool,checked_at:int}
	 */
	private static function environment(): array {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$fs_method = (string) get_filesystem_method();
		$storage   = new Storage();

		try {
			$storage_writable = (bool) wp_is_writable( $storage->directory() );
		} catch ( \Throwable $e ) {
			$storage_writable = false;
		}

		return array(
			'fs_method'            => $fs_method,
			'mu'                   => Mu_Manager::status(),
			'storage_writable'     => $storage_writable,
			'free_bytes'           => $storage->free_bytes(),
			'zip'                  => class_exists( 'ZipArchive' ),
			'encryption'           => Snapshot::encryption_problem(),
			'opcache'              => Opcache::decide( Opcache::env() + array( 'elapsed' => 0 ) ),
			'file_mods_disallowed' => ! wp_is_file_mod_allowed( 'dragonsafeupdates_preflight' ),
			'checked_at'           => time(),
		);
	}
}
