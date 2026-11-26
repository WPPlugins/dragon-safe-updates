<?php
/**
 * Decides how to make OPcache see a just-restored (rolled-back) file.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A rollback rewrites files on disk; OPcache may keep serving the compiled
 * bytecode of the version that was just replaced until it notices. This
 * class decides what the caller (Task 11's engine) should do about that:
 * call `opcache_invalidate()` when the API is reachable, or otherwise wait
 * out whatever `opcache.revalidate_freq` promises before trusting a re-probe.
 */
class Opcache {

	/**
	 * Above this many seconds (spec 1.5), `opcache.revalidate_freq` is too
	 * slow a guarantee to wait out at all: the caller probes IMMEDIATELY and
	 * records `confidence = reduced` with the reason. Waiting a minute - or,
	 * at `revalidate_freq = 3600`, an hour - twice per update is not a
	 * guard, it is an outage.
	 */
	private const SLOW_REVALIDATE_FREQ = 15;

	/**
	 * Hard ceiling on any wait this class will ask for, in seconds.
	 *
	 * `SLOW_REVALIDATE_FREQ + 1` is the largest wait the rules above can
	 * legitimately produce, so this only ever bites if a future rule change
	 * or a bogus `elapsed` tried to ask for more. An update must never hang
	 * on this.
	 */
	private const MAX_WAIT_SECONDS = 16;

	/**
	 * Decide the invalidation action for the current OPcache environment.
	 *
	 * Pure: takes the environment `env()` would build (or a test's own),
	 * decides nothing by reading the runtime itself.
	 *
	 * `elapsed` is how many seconds have already passed since the files were
	 * written - the install finishing, or a rollback's restore finishing
	 * before the re-probe - so a wait that has effectively already been
	 * served costs nothing.
	 *
	 * @param array{api?:bool,enabled?:bool,validate_timestamps?:bool,revalidate_freq?:int,elapsed?:int,cli?:bool} $env Environment snapshot.
	 * @return array{action:string,wait_seconds:int,confidence:string,reason:?string}
	 */
	public static function decide( array $env ): array {
		$api                 = (bool) ( $env['api'] ?? false );
		$enabled             = (bool) ( $env['enabled'] ?? false );
		$validate_timestamps = (bool) ( $env['validate_timestamps'] ?? true );
		$revalidate_freq     = (int) ( $env['revalidate_freq'] ?? 0 );
		$elapsed             = max( 0, (int) ( $env['elapsed'] ?? 0 ) );
		$cli                 = (bool) ( $env['cli'] ?? false );

		if ( ! $enabled ) {
			return self::result( 'none', 0, 'full', 'opcache_disabled' );
		}

		/*
		 * `$cli`: OPcache is per-SAPI shared memory. A WP-CLI or WP-Cron-CLI
		 * process calling `opcache_invalidate()` empties ITS OWN cache (when
		 * it has one at all - `opcache.enable_cli` is off by default, and the
		 * call then simply returns false), never the web server's. The probes
		 * are HTTP requests to that web server, so on this path invalidation
		 * proves nothing and the only thing that actually makes the updated
		 * files visible is the timestamp revalidation below. Taking the
		 * `invalidate` branch here reported `confidence = full` on the
		 * strength of a flush that never happened, and re-probed the restored
		 * files while the web server was still serving the bytecode of the
		 * version that had just been rolled back.
		 */
		if ( $api && ! $cli ) {
			return self::result( 'invalidate', 0, 'full', null );
		}

		/*
		 * Spec 1.5's two "probe immediately, reduced confidence" cases. With
		 * timestamp checks off, OPcache will never notice the file changed on
		 * its own, so no amount of waiting makes the probe truthful; above
		 * the threshold the wait that WOULD make it truthful is too long to
		 * impose on an update. Either way the honest thing is to probe now
		 * and say the reading is less certain.
		 */
		if ( ! $validate_timestamps ) {
			return self::result( 'none', 0, 'reduced', 'validate_timestamps_off' );
		}

		if ( $revalidate_freq > self::SLOW_REVALIDATE_FREQ ) {
			return self::result( 'none', 0, 'reduced', 'revalidate_freq_high' );
		}

		/*
		 * `+ 1` (spec 1.5) is not padding. `revalidate_freq` is the interval
		 * between OPcache's timestamp CHECKS for a cached file, and that
		 * clock started when the file was last checked - during the probe
		 * that ran before these files were written - not when they were
		 * written. Waiting exactly `revalidate_freq` therefore lands on the
		 * boundary: wp-env showed a rolled-back package re-probed at 2.0 s
		 * with `revalidate_freq = 2` still being served the old bytecode, and
		 * the restore recorded as `rollback_failed` on a site that was fine.
		 */
		$wait_seconds = min( self::MAX_WAIT_SECONDS, max( 0, ( $revalidate_freq + 1 ) - $elapsed ) );

		return self::result( 'wait', $wait_seconds, 'full', null );
	}

	/**
	 * The current OPcache environment: whether the invalidate API is usable
	 * from this file, and the relevant ini settings.
	 *
	 * @return array{api:bool,enabled:bool,validate_timestamps:bool,revalidate_freq:int,cli:bool}
	 */
	public static function env(): array {
		$fn_exists    = function_exists( 'opcache_get_status' ) && function_exists( 'opcache_invalidate' );
		$restrict_api = (string) ini_get( 'opcache.restrict_api' );

		return array(
			'api'                 => $fn_exists && ( '' === $restrict_api || str_starts_with( __FILE__, $restrict_api ) ),
			'enabled'             => filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ),
			'validate_timestamps' => filter_var( ini_get( 'opcache.validate_timestamps' ), FILTER_VALIDATE_BOOLEAN ),
			'revalidate_freq'     => (int) ini_get( 'opcache.revalidate_freq' ),
			// Whether this process shares its OPcache with the one serving
			// the probes. It does not when the update is running under the
			// CLI SAPI - see `decide()`.
			'cli'                 => 'cli' === PHP_SAPI,
		);
	}

	/**
	 * Force OPcache to drop its compiled copy of each existing file.
	 *
	 * @param string[] $files Absolute file paths.
	 * @return int How many were actually invalidated.
	 */
	public static function invalidate( array $files ): int {
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return 0;
		}

		$count = 0;

		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) && opcache_invalidate( $file, true ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The wait a `decide()` result asks for.
	 *
	 * @param array{action:string,wait_seconds:int,confidence:string,reason:?string} $decision A `decide()` result.
	 */
	public static function wait_seconds( array $decision ): int {
		return max( 0, (int) ( $decision['wait_seconds'] ?? 0 ) );
	}

	/**
	 * Build a `decide()` result.
	 *
	 * @param string      $action       'invalidate'|'wait'|'none'.
	 * @param int         $wait_seconds Seconds to wait.
	 * @param string      $confidence   'full'|'reduced'.
	 * @param string|null $reason       Why, when not the confident default.
	 * @return array{action:string,wait_seconds:int,confidence:string,reason:?string}
	 */
	private static function result( string $action, int $wait_seconds, string $confidence, ?string $reason ): array {
		return array(
			'action'       => $action,
			'wait_seconds' => $wait_seconds,
			'confidence'   => $confidence,
			'reason'       => $reason,
		);
	}
}
