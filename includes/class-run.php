<?php
/**
 * One update run's context: the packages, the baseline, and where it came from.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Run class.
 *
 * A plain mutable value object, one per `WP_Upgrader` instance, that the three
 * upgrader hooks fill in as they fire: `upgrader_pre_install` adds a package
 * (and, once, the baseline probe results), `upgrader_source_selection` attaches
 * that package's change-risk report, and `upgrader_process_complete` reads the
 * lot to decide a verdict. The registry that maps an upgrader to its run lives
 * in `Upgrader_Hooks` (spec 1.2) - nothing static lives here, so two runs in
 * one request can never bleed into each other.
 *
 * Package entries are keyed by the package's own file identifier: a plugin's
 * basename (`foo/foo.php`) or a theme's stylesheet directory (`zed`). Insertion
 * order is the update order, which is what `Rollback::plan()`'s "newest first"
 * rule reverses.
 */
class Run {

	/**
	 * Run id: 32 hex characters, matching the `run_id char(32)` column on
	 * `dsu_updates` and `dsu_snapshots`.
	 *
	 * @var string
	 */
	public string $id;

	/**
	 * Where the update came from: one of `native-ajax`, `native-bulk`,
	 * `legacy`, `cron`, `cli`, `queue`, `rollback` (spec 1.2).
	 *
	 * @var string
	 */
	public string $path;

	/**
	 * Packages this run is updating, keyed by file identifier, in update order.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $packages = array();

	/**
	 * Pre-update probe results, keyed by target key; null until the first
	 * `upgrader_pre_install` of the run has taken them.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	public ?array $baseline = null;

	/**
	 * Whether the baseline step has already run, so it runs exactly once per
	 * run even when it produced no results.
	 *
	 * @var bool
	 */
	public bool $baseline_done = false;

	/**
	 * The probe targets the baseline used, reused verbatim after the update
	 * so the two sets are comparable.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $targets = array();

	/**
	 * `microtime( true )` when the run was first seen.
	 *
	 * @var float
	 */
	public float $started;

	/**
	 * The run's start as a MySQL UTC datetime, for `dsu_updates.started_at`.
	 *
	 * @var string
	 */
	public string $started_at;

	/**
	 * The user who initiated the update; 0 on cron and WP-CLI.
	 *
	 * @var int
	 */
	public int $user_id;

	/**
	 * `microtime( true )` when this run last wrote package files: the moment
	 * the install finished, and again the moment a rollback's restore
	 * finished. The OPcache guard (spec 1.5) waits `revalidate_freq + 1`
	 * seconds from THAT point, not from when it happens to be asked, so a
	 * wait the run has already served by doing other work costs nothing.
	 *
	 * @var float
	 */
	public float $files_written_at = 0.0;

	/**
	 * Packages this run could not force back on for the probe: active before
	 * the update, deactivated by WordPress while it ran, and no mu-loader to
	 * put them back. Slugs, in run order (spec 1.6).
	 *
	 * @var array<int,string>
	 */
	public array $not_active_during_test = array();

	/**
	 * `full` or `reduced`, from the OPcache guard (spec 1.5).
	 *
	 * @var string
	 */
	public string $confidence = 'full';

	/**
	 * Run-level notes that are not per-target probe flags, e.g.
	 * `maintenance_mode` when probing could not run at all.
	 *
	 * @var array<int,string>
	 */
	public array $flags = array();

	/**
	 * Whether the completion handler has already written this run's rows, so
	 * the fail-open recovery path cannot write a second set on top of them.
	 *
	 * @var bool
	 */
	public bool $recorded = false;

	/**
	 * Where `baseline` came from (spec 1.7): `in_run` (probed in this run's
	 * `upgrader_pre_install`), `cache` (the last probe set this site
	 * recorded, whose fingerprint still matches), `cache_mismatch` (a cached
	 * set taken in a different site state - soft flags only) or `none`.
	 *
	 * @var string
	 */
	public string $baseline_source = 'none';

	/**
	 * Whether `baseline` may be used to decide that THIS update broke a
	 * target. False for a cached set whose fingerprint no longer matches, and
	 * when there is no baseline at all; `baseline()` sets both this and
	 * `$baseline_source` for every run that takes one, so the defaults here
	 * only ever describe a run that never got that far (an adopted package,
	 * a fail-open recovery); a status-versus-baseline reason is
	 * then demoted to a soft flag (`Verdict::decide()`'s `baseline_trusted`).
	 *
	 * @var bool
	 */
	public bool $baseline_trusted = true;

	/**
	 * Unix timestamp the cached baseline was taken, when one is in use.
	 *
	 * @var int
	 */
	public int $baseline_at = 0;

	/**
	 * Constructor.
	 *
	 * @param string $path       Detected path (see `detect_path()`).
	 * @param float  $started    `microtime( true )` at the start of the run.
	 * @param int    $user_id    Initiating user id.
	 * @param string $started_at MySQL UTC datetime for the start; defaults to now.
	 */
	public function __construct( string $path, float $started, int $user_id, string $started_at = '' ) {
		$this->id         = bin2hex( random_bytes( 16 ) );
		$this->path       = $path;
		$this->started    = $started;
		$this->user_id    = $user_id;
		$this->started_at = '' !== $started_at ? $started_at : (string) current_time( 'mysql', true );
	}

	/**
	 * Which path an update came in on.
	 *
	 * Pure, so the whole matrix is testable: the environment (`wp_doing_cron()`,
	 * `defined( 'WP_CLI' )`) and the skin are passed in rather than read here.
	 * Precedence, highest first: our own queue flag, our own rollback flag,
	 * cron, WP-CLI, the skin's class, then `legacy`. The flags outrank the
	 * environment because a queued or rollback install still runs inside
	 * whatever request kicked it off, and the environment outranks the skin
	 * because `WP_Ajax_Upgrader_Skin` extends `Automatic_Upgrader_Skin`, which
	 * cron also uses.
	 *
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @param object|null         $skin       `$upgrader->skin`, when an upgrader is in hand.
	 * @param bool                $doing_cron Whether `wp_doing_cron()` is true.
	 * @param bool                $is_cli     Whether `WP_CLI` is defined.
	 * @return string
	 */
	public static function detect_path( array $hook_extra, ?object $skin, bool $doing_cron, bool $is_cli ): string {
		if ( ! empty( $hook_extra['dragonsafeupdates_queue'] ) ) {
			return 'queue';
		}

		if ( ! empty( $hook_extra['dragonsafeupdates_rollback'] ) ) {
			return 'rollback';
		}

		if ( $doing_cron ) {
			return 'cron';
		}

		if ( $is_cli ) {
			return 'cli';
		}

		if ( $skin instanceof \WP_Ajax_Upgrader_Skin ) {
			return 'native-ajax';
		}

		if ( $skin instanceof \Bulk_Plugin_Upgrader_Skin || $skin instanceof \Bulk_Theme_Upgrader_Skin ) {
			return 'native-bulk';
		}

		// Core only ever uses this skin for an unattended update, so an
		// update carrying it that reached us outside a cron request is still
		// a background update - a WP-Cron alternative firing wp-cron.php over
		// HTTP, or `WP_Automatic_Updater` driven directly. `WP_Ajax_Upgrader_Skin`
		// extends this class, so it has to be checked after that one.
		if ( $skin instanceof \Automatic_Upgrader_Skin ) {
			return 'cron';
		}

		return 'legacy';
	}

	/**
	 * `detect_path()` against the live environment.
	 *
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @param object|null         $skin       `$upgrader->skin`, when an upgrader is in hand.
	 * @return string
	 */
	public static function path_for( array $hook_extra, ?object $skin ): string {
		return self::detect_path( $hook_extra, $skin, wp_doing_cron(), defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Record a package this run is updating.
	 *
	 * @param string              $file Package file identifier.
	 * @param array<string,mixed> $data Package fields.
	 */
	public function add_package( string $file, array $data ): void {
		$this->packages[ $file ] = array_merge( array( 'file' => $file ), $data );
	}

	/**
	 * Merge fields into a package already on the run. A file the run has
	 * never seen is ignored rather than half-created - the caller that knows
	 * the package's type and slug is `add_package()`.
	 *
	 * @param string              $file   Package file identifier.
	 * @param array<string,mixed> $fields Fields to merge.
	 */
	public function update_package( string $file, array $fields ): void {
		if ( ! isset( $this->packages[ $file ] ) ) {
			return;
		}

		$this->packages[ $file ] = array_merge( $this->packages[ $file ], $fields );
	}

	/**
	 * Whether the run already knows a package.
	 *
	 * @param string $file Package file identifier.
	 */
	public function has_package( string $file ): bool {
		return isset( $this->packages[ $file ] );
	}

	/**
	 * One package, or null.
	 *
	 * @param string $file Package file identifier.
	 * @return array<string,mixed>|null
	 */
	public function package( string $file ): ?array {
		return $this->packages[ $file ] ?? null;
	}

	/**
	 * Every package, in update order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function package_list(): array {
		return array_values( $this->packages );
	}

	/**
	 * The packages this run actually got onto disk, in update order -
	 * everything `package_list()` has except those a policy hold stopped
	 * before they were installed and those whose install failed. Neither
	 * changed a byte of the site, so neither can be the cause of a failure,
	 * be probed for, be diffed, or be rolled back.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function updated_list(): array {
		return array_values(
			array_filter(
				$this->packages,
				static function ( array $package ): bool {
					return empty( $package['held'] ) && empty( $package['install_failed'] );
				}
			)
		);
	}

	/**
	 * The packages that get a `dsu_updates` row at completion: everything
	 * except the held ones, which already got their own `held` row when the
	 * hold fired. A failed install IS recorded (as `untested`), because
	 * "we know this update did not land" is worth writing down.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function recorded_list(): array {
		return array_values(
			array_filter(
				$this->packages,
				static function ( array $package ): bool {
					return empty( $package['held'] );
				}
			)
		);
	}

	/**
	 * Every updated package as `Attribution::attribute()` wants them: type and
	 * slug only, oldest first.
	 *
	 * @return array<int,array{type:string,slug:string}>
	 */
	public function slug_list(): array {
		$out = array();

		foreach ( $this->updated_list() as $package ) {
			$out[] = array(
				'type' => (string) ( $package['type'] ?? '' ),
				'slug' => (string) ( $package['slug'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * The target definition behind a probe result key, for the
	 * `dragonsafeupdates_probe_result` filter. A key with no matching target
	 * (a result the prober synthesised) still gets its key back, so the
	 * filter's second argument always has one.
	 *
	 * @param string $key Target key.
	 * @return array<string,mixed>
	 */
	public function target_for( string $key ): array {
		foreach ( $this->targets as $target ) {
			if ( (string) ( $target['key'] ?? '' ) === $key ) {
				return $target;
			}
		}

		return array( 'key' => $key );
	}
}
