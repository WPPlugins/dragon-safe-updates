<?php
/**
 * Shared "restore a snapshot/version by hand" service.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manual_Rollback class.
 *
 * Extracted from `Admin_Actions::perform_rollback()`/`run_wporg_upgrade()`
 * (Task 15) so the admin "Roll back" screen and the WP-CLI `rollback`
 * command (Task 16) restore a package exactly the same way, from one place,
 * rather than two copies of the restore/reprobe/record sequence drifting
 * apart over time.
 *
 * `perform()` restores a snapshot's files (and optionally its tables/options)
 * directly, without going through core's upgrader - the same manual path the
 * admin screen has always used. `install_wporg_version()` instead reinstalls
 * a specific WordPress.org release through the normal upgrader, so the
 * engine (Task 11) snapshots and probes it exactly like any other update;
 * both are "roll back by hand" in the sense that matters to `Bridges`, which
 * maps every `dsu_updates` row with `path = rollback` to its own
 * `manual_rollback` event regardless of which of the two produced it.
 */
class Manual_Rollback {

	/**
	 * The live-core scanner shared by this request. See `core_scan()`.
	 *
	 * @var Core_Literals|null
	 */
	private static ?Core_Literals $core_scan = null;

	/**
	 * Restore one snapshot by hand: files, optionally the package's own
	 * tables and named options, then reprobe the site and record the result
	 * as a `dsu_updates` row with `path = rollback`.
	 *
	 * Runs under the SAME run lock the queue takes before it installs. A
	 * rollback replaces a package's whole directory, so two of them - or one
	 * of them and a queue installing the same package - interleaving their
	 * file swaps is how a site ends up with half of each. The lock is taken
	 * before anything is touched and released in `finally`, so a throw
	 * anywhere in the restore still frees it.
	 *
	 * @param array<string,mixed> $snapshot The snapshot row (`Snapshot_Store::get()`/`for_package()`).
	 * @param bool                $tables   Whether to restore the package's own tables.
	 * @param array<int,string>   $options  Option names to restore; narrowed to what this
	 *                                      snapshot can actually replay (`restorable_option_names()`).
	 * @param Lock|null           $lock     The run lock; the plugin's own when null.
	 * @return array{notice:string,verdict:string,row_id:int,steps:array<int,array<string,mixed>>}|\WP_Error
	 *         `notice` is `rolled_back`/`rolled_back_incomplete`/`rollback_failed` (a redirect
	 *         notice code for the admin screen, see `outcome()`); `verdict` is the
	 *         finer-grained `dsu_updates.verdict` value. A
	 *         `WP_Error`: `dragonsafeupdates_fs_not_direct` when this site's filesystem
	 *         method is not `direct` - restoring files here is done with plain PHP calls,
	 *         not `$wp_filesystem`, so this guard belongs in the service itself and not only
	 *         in whichever caller happens to check first - `dragonsafeupdates_busy` when
	 *         an update queue or another rollback holds the run lock, or
	 *         `dragonsafeupdates_restore_key_mismatch` when the snapshot was encrypted
	 *         with a key this site no longer has.
	 */
	public static function perform( array $snapshot, bool $tables, array $options, ?Lock $lock = null ) {
		if ( ! Admin_Actions::filesystem_is_direct() ) {
			return self::fs_not_direct_error();
		}

		// Refused before anything is touched or recorded: nothing in this
		// snapshot can be decrypted.
		if ( Snapshot::key_lost( $snapshot ) ) {
			return new \WP_Error( 'dragonsafeupdates_restore_key_mismatch', __( 'This snapshot was encrypted with a key this site no longer has, so it cannot be restored. Nothing was changed.', 'dragon-safe-updates' ) );
		}

		$lock       = $lock ?? Plugin::get_instance()->lock();
		$lock_token = $lock->acquire( Queue_Handler::LOCK_NAME, Queue_Handler::LOCK_LEASE );

		if ( null === $lock_token ) {
			return self::busy_error( $lock );
		}

		try {
			return self::restore( $snapshot, $tables, $options );
		} finally {
			$lock->release( Queue_Handler::LOCK_NAME, $lock_token );
		}
	}

	/**
	 * The body of `perform()`, run while the run lock is held.
	 *
	 * @param array<string,mixed> $snapshot The snapshot row.
	 * @param bool                $tables   Whether to restore the package's own tables.
	 * @param array<int,string>   $options  Option names to restore.
	 * @return array{notice:string,verdict:string,row_id:int,steps:array<int,array<string,mixed>>}
	 */
	private static function restore( array $snapshot, bool $tables, array $options ): array { // phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh -- One linear restore-then-record sequence; splitting it would hide the order the steps must run in.
		$plugin          = Plugin::get_instance();
		$type            = (string) $snapshot['type'];
		$slug            = (string) $snapshot['slug'];
		$id              = (int) $snapshot['id'];
		$snapshot_facade = $plugin->snapshot();

		// The version being LEFT, read before anything is restored: that is
		// the one to hold, not the version being restored to.
		$from  = Package_Context::installed_version(
			array(
				'type' => $type,
				'slug' => $slug,
				'file' => self::package_file( $type, $slug ),
			)
		);
		$to    = (string) ( $snapshot['version'] ?? '' );
		$steps = array();

		$file_notes = array();
		$files      = $snapshot_facade->restore_files( $id, $file_notes );
		$files_ok   = true === $files;
		$steps[]    = self::step( $slug, 'files', $files, (array) $file_notes );

		if ( $tables ) {
			$restorable = $snapshot_facade->dumped_tables( $snapshot );
			$steps[]    = self::step( $slug, 'tables', $snapshot_facade->restore_tables( $id, $restorable ) );
		}

		$options = self::allowed_option_names( $snapshot, $options );

		if ( array() !== $options ) {
			$steps[] = self::options_step( $slug, $snapshot_facade->restore_options( $id, $options, array() ), count( $options ) );
		}

		Opcache::invalidate( self::restored_php_files( $type, $slug ) );

		$targets  = Probe_Targets::resolve( new Settings() );
		$results  = Prober::run( $targets );
		$decision = Verdict::decide( array(), $results );

		// Judged on breakage alone, exactly as the engine's own rollback
		// re-probe is (`Rollback::hard_failures()`): a restore that leaves
		// the site redirecting or 404ing has still put the files back, and
		// there is no baseline here to compare statuses against anyway.
		$still_broken = Rollback::hard_failures( $results );
		$reprobe_ok   = array() === $still_broken;
		$stale_cache  = false;

		/*
		 * Same carve-out as the automatic path. On a host where the OPcache
		 * guard admits it cannot make the probe see the new files (spec 1.5:
		 * `revalidate_freq` too long to wait out, or timestamp checks off), a
		 * still-failing re-probe may be the OLD bytecode answering. Ask disk:
		 * if every file matches the snapshot byte for byte, the restore
		 * landed, and telling the owner it failed would send them hunting a
		 * fault that is not there.
		 */
		if ( ! $reprobe_ok && true === $files ) {
			$opcache = Opcache::decide( Opcache::env() );

			if ( 'reduced' === ( $opcache['confidence'] ?? '' )
				&& in_array( $opcache['reason'] ?? '', array( 'revalidate_freq_high', 'validate_timestamps_off' ), true )
				&& true === ( new Rollback( $snapshot_facade, $plugin->snapshots(), $GLOBALS['wpdb'] ) )
					->files_match_snapshot( $id, Rollback::package_dir( $type, $slug ) )
			) {
				$stale_cache = true;
				$reprobe_ok  = true;
			}
		}

		$steps[] = array(
			'package' => $slug,
			'step'    => 'reprobe',
			'ok'      => $reprobe_ok,
			'detail'  => $reprobe_ok
				? (
					$stale_cache
						? __( 'The restored files were verified on disk; this server may keep running the old code until OPcache revalidates or PHP restarts.', 'dragon-safe-updates' )
						: __( 'The site was probed again and answered normally.', 'dragon-safe-updates' )
				)
				: Skin_Messages::hard_summary( array( 'hard' => $still_broken ) ),
		);

		// The package's own data, when a step of it failed while the files
		// came back. Read from the step log with the SAME rule the automatic
		// path uses, so the two cannot disagree about what counts.
		$incomplete = $files_ok ? Rollback::incomplete_steps( $steps, $slug ) : array();
		$outcome    = self::outcome( $files_ok, $reprobe_ok, $incomplete );
		$verdict    = $outcome['verdict'];
		$now        = (string) current_time( 'mysql', true );

		// Held BEFORE the row is written, so a hold that would not land is
		// recorded on the very row that reports the rollback rather than
		// discovered after it. The version being left is the one to hold.
		$notes = array();

		// Held whenever the FILES came back, not only when every step did. A
		// failed table or option step leaves the site running the old code,
		// which is exactly the situation the hold exists for: gating it on
		// the whole restore meant one refused option row put the version
		// that broke the site straight back on offer.
		if ( self::should_hold( $files_ok, $from, $to ) && ! self::hold_version( $plugin, $type, $slug, $from ) ) {
			$notes[] = 'hold_failed';
		}

		if ( array() !== $incomplete ) {
			$notes[] = 'restore_incomplete';
		}

		foreach ( Rollback::step_flags( $steps, $slug ) as $step_flag ) {
			$notes[] = $step_flag;
		}

		$note_phrases = Skin_Messages::run_flag_phrases(
			$notes,
			array( 'incomplete_steps' => Labels::steps( $incomplete ) )
		);

		$row = array(
			'run_id'        => md5( uniqid( 'dragonsafeupdates', true ) ),
			'type'          => $type,
			'slug'          => $slug,
			'from_version'  => $from,
			'to_version'    => $to,
			'path'          => 'rollback',
			'initiated_by'  => (string) get_current_user_id(),
			'started_at'    => $now,
			'finished_at'   => $now,
			'verdict'       => $verdict,
			'confidence'    => $stale_cache ? 'reduced' : (string) ( $decision['confidence'] ?? 'full' ),
			'probes'        => array(
				'results'       => $results,
				'hard'          => (array) ( $decision['hard'] ?? array() ),
				'flags'         => (array) ( $decision['flags'] ?? array() ),
				'package_flags' => $notes,
			),
			'restore_steps' => $steps,
			'snapshot_id'   => $id,
			'skin_message'  => Skin_Messages::with_notes(
				sprintf(
					/* translators: 1: package slug, 2: version restored. */
					__( 'Rolled back %1$s to %2$s by hand.', 'dragon-safe-updates' ),
					$slug,
					$to
				),
				$note_phrases
			),
			'created_at'    => $now,
		);

		$row_id    = $plugin->updates()->insert( $row );
		$row['id'] = $row_id;

		// This reading is the site as it stands now, so it becomes the
		// baseline the next update is compared against - but only when the
		// site actually came back. Caching a broken reading here would hand
		// the next run a baseline taken while the site was down, and the
		// engine's own `remember_probe()` skips a rolled-back set for the
		// same reason.
		self::remember_if_healthy( $results, $targets );

		self::fire_recorded( $row_id, $row, $slug );

		return array(
			'notice'  => $outcome['notice'],
			'verdict' => $verdict,
			'row_id'  => $row_id,
			'steps'   => $steps,
		);
	}

	/**
	 * Fire the recorded seam for a manual rollback, the way the engine's own
	 * `Upgrader_Hooks::fire_recorded()` does.
	 *
	 * A row that did not insert is announced to nobody: id 0 names no
	 * History row, and a listener handed it would look up whatever row 0
	 * resolves to. A listener that throws (this is a Pro seam) is logged and
	 * swallowed - the rollback already happened, and its result must still
	 * reach the caller.
	 *
	 * @param int                 $row_id The new row's id, or 0 when nothing was written.
	 * @param array<string,mixed> $row    The row as written.
	 * @param string              $slug   Package slug, for the log line.
	 */
	public static function fire_recorded( int $row_id, array $row, string $slug ): void {
		if ( $row_id <= 0 ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A rollback that happened but was not recorded is worth a line.
			error_log( 'Dragon Safe Updates: the manual rollback row for ' . $slug . ' could not be written.' );

			return;
		}

		try {
			/**
			 * Fires after a row is recorded - the same seam the automated engine
			 * fires after every update (`Upgrader_Hooks::fire_recorded()`). A
			 * manual rollback's `path` is always `rollback`, which `Bridges`
			 * maps to its own `manual_rollback` event regardless of `verdict`.
			 *
			 * @param int                  $row_id The new row's id.
			 * @param array<string,mixed>  $row    The row as written.
			 * @param Run|null             $run    Always null here - there is no engine `Run` for a manual rollback.
			 */
			do_action( 'dragonsafeupdates_update_recorded', $row_id, $row, null );
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The rollback itself succeeded; a listener's fault belongs in the log, not in the caller's result.
			error_log( 'Dragon Safe Updates: a dragonsafeupdates_update_recorded listener threw: ' . $throwable->getMessage() );
		}
	}

	/**
	 * The verdict and the redirect/CLI notice a manual rollback's outcome
	 * earns. PURE.
	 *
	 * `rollback_failed` is reserved for the one thing that really is a
	 * failed rollback: the package's files did not come back. Everything
	 * else happened on top of a site that IS restored and running the old
	 * code, so it is a flag on a success, not a failure - the same rule the
	 * automatic path follows, where a rollback whose table or option step
	 * failed keeps its `rolled_back` verdict and carries
	 * `restore_incomplete` (M2).
	 *
	 * Before this, one option row another plugin's filter refused made the
	 * whole rollback `rollback_failed`, which sent the owner hunting a fault
	 * that was not there - and disagreed with the hold, which is owed as
	 * soon as the files are back (`should_hold()`).
	 *
	 * A flag always demotes `passed` to `passed_with_flags`, exactly as
	 * `Verdict::decide()` does on the automatic path, so the two never
	 * report the same facts under different verdicts.
	 *
	 * The notice is finer-grained than the verdict, because it is what the
	 * screen and the CLI exit code are built from. Three things can be true
	 * of a rollback whose files went back, in order of how much they matter:
	 * the site is still failing its check (`rolled_back_site_failing`, and
	 * the CLI exits non-zero for it - the site is broken), part of the
	 * restore did not complete (`rolled_back_incomplete`), or it all worked
	 * (`rolled_back`). Whichever is named, the row carries every flag.
	 *
	 * @param bool              $files_restored   Whether the package's files came back.
	 * @param bool              $reprobe_ok       Whether the re-probe came back clean.
	 * @param array<int,string> $incomplete_steps Restore steps that failed while the files came back.
	 * @return array{verdict:string,notice:string}
	 */
	public static function outcome( bool $files_restored, bool $reprobe_ok, array $incomplete_steps ): array {
		if ( ! $files_restored ) {
			return array(
				'verdict' => 'rollback_failed',
				'notice'  => 'rollback_failed',
			);
		}

		$incomplete = array() !== $incomplete_steps;

		if ( ! $reprobe_ok ) {
			// The files ARE back, so this is not a failed rollback - but the
			// site is still failing its check, and that outranks anything
			// else the run has to say. Reporting it as a plain green
			// "Rolled back" is the one thing it must never be: this is the
			// case where the owner has to look now.
			return array(
				'verdict' => 'passed_with_flags',
				'notice'  => 'rolled_back_site_failing',
			);
		}

		return array(
			'verdict' => $incomplete ? 'passed_with_flags' : 'passed',
			'notice'  => $incomplete ? 'rolled_back_incomplete' : 'rolled_back',
		);
	}

	/**
	 * Whether the version being left behind should be held. PURE.
	 *
	 * The FILES coming back is the whole condition, not the whole restore
	 * succeeding. A failed table or option step leaves the site running the
	 * old code, which is precisely the situation a hold exists for; gating
	 * this on every step meant one refused option row put the version that
	 * had just broken the site straight back on offer.
	 *
	 * Nothing is held when there is no version to hold, or when the restore
	 * did not actually move the site off one.
	 *
	 * @param bool   $files_restored Whether the package's files came back.
	 * @param string $from           The version that was installed before the restore.
	 * @param string $to             The version the snapshot put back.
	 */
	public static function should_hold( bool $files_restored, string $from, string $to ): bool {
		return $files_restored && '' !== $from && $from !== $to;
	}

	/**
	 * Hold one version, reporting whether the row is really held.
	 *
	 * Wrapped because a database fault here must not lose the caller a
	 * rollback that has already happened: the restore is done, the row still
	 * has to be written, and a version left on offer is a note on that row,
	 * not an exception out of an admin-post handler or a CLI command.
	 *
	 * @param Plugin $plugin  The plugin instance.
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Package slug.
	 * @param string $version The version being left behind.
	 */
	private static function hold_version( Plugin $plugin, string $type, string $slug, string $version ): bool {
		try {
			if ( $plugin->versions()->hold( $type, $slug, $version, 'rolled_back' ) ) {
				return true;
			}
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The rollback happened; a version left on offer belongs in the log as well as on the row.
			error_log( 'Dragon Safe Updates: the version hold after a manual rollback threw: ' . $throwable->getMessage() );

			return false;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A version left on offer after it broke the site is worth a line wherever this ran.
		error_log( sprintf( 'Dragon Safe Updates: the version hold for %s "%s" could not be written, so nothing will refuse that version next time it is installed.', $type, $slug ) );

		return false;
	}

	/**
	 * Cache a re-probe as the next run's baseline, but only when the site
	 * actually came back.
	 *
	 * Gated exactly like the engine's own `remember_probe()`: a reading taken
	 * while the site is still broken must not become the thing the next
	 * update is judged against. Breakage is read with the same rule the
	 * rollback outcome uses, so the two can never disagree.
	 *
	 * @param array<string,array<string,mixed>> $results Re-probe results.
	 * @param array<int,mixed>                  $targets The targets they were taken over.
	 * @return bool Whether the set was cached.
	 */
	public static function remember_if_healthy( array $results, array $targets ): bool {
		if ( array() !== Rollback::hard_failures( $results ) ) {
			return false;
		}

		return Baseline::remember( $results, $targets );
	}

	/**
	 * Install a specific WordPress.org version through the normal upgrader,
	 * so the engine (Task 11) snapshots and probes it exactly like any other
	 * update - the route the admin "Reinstall from WordPress.org" button and
	 * the WP-CLI `rollback --to=<version>` flag both use.
	 *
	 * The caller is responsible for validating `$slug`/`$version` against
	 * WordPress.org first (`Admin\Tab_Snapshots::is_wporg()`/`wporg_versions()`) -
	 * this only builds the download URL and drives the upgrader.
	 *
	 * Core's `Plugin_Upgrader::upgrade()`/`Theme_Upgrader::upgrade()` cannot be
	 * used here. Both read the update transient first and bail with
	 * `up_to_date` when the package has no pending update (class-plugin-upgrader.php,
	 * `upgrade()`), which is ALWAYS the case for a downgrade to an older
	 * version: nothing was installed, no upgrader hook fired, and the engine
	 * recorded an empty `untested` row while the CLI reported success. So this
	 * drives `WP_Upgrader::run()` - public, and the very method core's own
	 * `upgrade()` ends in - with the package URL set explicitly, plus the same
	 * per-type filters and `temp_backup` args core passes, so core keeps its
	 * temp backup and the engine's in-request rollback can still use it.
	 * `run()` with `is_multi` false fires `upgrader_pre_install`,
	 * `upgrader_source_selection` and `upgrader_process_complete`
	 * (class-wp-upgrader.php), which is what makes the engine snapshot, probe
	 * and record the downgrade.
	 *
	 * Runs under the SAME run lock as `perform()` and the queue, for the same
	 * reason: this replaces the very package directory a queue tick or
	 * another rollback could be replacing at that moment. The two entry
	 * points are never nested - `perform()` restores a snapshot directly and
	 * never reaches here, and the engine's own in-run rollback is skipped on
	 * a `rollback`-path run - so nothing can deadlock on its own lock.
	 *
	 * @param string        $type             'plugin' or 'theme'.
	 * @param string        $slug             Package slug, already validated.
	 * @param string        $version          Version, already matched against the .org list.
	 * @param callable|null $upgrader_factory `fn( string $type ): object`, for tests; core's own
	 *                                        upgrader with an AJAX skin when null.
	 * @param Lock|null     $lock             The run lock; the plugin's own when null.
	 * @return bool|\WP_Error True when the requested version is the one now on disk. A
	 *         `WP_Error`: `dragonsafeupdates_fs_not_direct` when this site's filesystem method
	 *         is not `direct` (core's `WP_Ajax_Upgrader_Skin` suppresses the credentials form
	 *         and just fails on any other method, in an admin-post.php request or a WP-CLI
	 *         process alike), `dragonsafeupdates_single_file_plugin` for a plugin with no
	 *         directory of its own, `dragonsafeupdates_rollback_not_installed` when the install
	 *         did not leave the requested version on disk - so no caller can report a rollback
	 *         that did not happen - or `dragonsafeupdates_busy` when an update queue or another
	 *         rollback holds the run lock.
	 */
	public static function install_wporg_version( string $type, string $slug, string $version, ?callable $upgrader_factory = null, ?Lock $lock = null ) {
		if ( ! Admin_Actions::filesystem_is_direct() ) {
			return self::fs_not_direct_error();
		}

		$lock       = $lock ?? Plugin::get_instance()->lock();
		$lock_token = $lock->acquire( Queue_Handler::LOCK_NAME, Queue_Handler::LOCK_LEASE );

		if ( null === $lock_token ) {
			return self::busy_error( $lock );
		}

		try {
			return self::install_wporg( $type, $slug, $version, $upgrader_factory );
		} finally {
			$lock->release( Queue_Handler::LOCK_NAME, $lock_token );
		}
	}

	/**
	 * The body of `install_wporg_version()`, run while the run lock is held.
	 *
	 * @param string        $type             'plugin' or 'theme'.
	 * @param string        $slug             Package slug.
	 * @param string        $version          Version to install.
	 * @param callable|null $upgrader_factory Upgrader factory, or null for core's own.
	 * @return bool|\WP_Error
	 */
	private static function install_wporg( string $type, string $slug, string $version, ?callable $upgrader_factory ) {
		$target = self::package_file( $type, $slug );

		if ( '' === $target ) {
			return false;
		}

		// A single-file plugin has no directory of its own: core would be
		// told to back up and restore `.`, the plugins root.
		if ( 'plugin' === $type && ! Storage::is_package_slug( dirname( $target ) ) ) {
			return new \WP_Error(
				'dragonsafeupdates_single_file_plugin',
				__( 'A single-file plugin cannot be rolled back, because it has no directory of its own to restore.', 'dragon-safe-updates' )
			);
		}

		// A hold covers this route too: its own installs carry the flag that
		// exempts them from the download refusal, so it is asked here.
		if ( Plugin::get_instance()->versions()->is_held( $type, $slug, $version ) ) {
			return new \WP_Error(
				'dragonsafeupdates_version_held',
				sprintf(
					/* translators: 1: package slug, 2: held version. */
					__( 'Safe Updates did not install %1$s %2$s: this site was rolled back from that version. Clear the hold on the Safe Updates screen to install it anyway.', 'dragon-safe-updates' ),
					$slug,
					$version
				)
			);
		}

		$factory  = $upgrader_factory ?? array( __CLASS__, 'default_upgrader' );
		$upgrader = $factory( $type );

		if ( ! is_object( $upgrader ) ) {
			return false;
		}

		$filters = self::upgrader_filters( $type, $upgrader );

		foreach ( $filters as $filter ) {
			add_filter( $filter[0], $filter[1], $filter[2], $filter[3] );
		}

		try {
			$upgrader->init();
			$upgrader->upgrade_strings();
			$upgrader->run( self::wporg_run_options( $type, $slug, $version, $target ) );
		} catch ( \Throwable $throwable ) {
			return new \WP_Error( 'dragonsafeupdates_rollback_not_installed', $throwable->getMessage() );
		} finally {
			foreach ( $filters as $filter ) {
				remove_filter( $filter[0], $filter[1], $filter[2] );
			}
		}

		if ( 'theme' === $type ) {
			wp_clean_themes_cache();
		} else {
			wp_clean_plugins_cache();
		}

		return self::confirm_installed( $type, $slug, $target, $version );
	}

	/**
	 * The `WP_Upgrader::run()` options for a WordPress.org version install,
	 * mirroring core's own `upgrade()` call except for the package URL, which
	 * is built from the slug and version rather than read from the update
	 * transient.
	 *
	 * `dragonsafeupdates_rollback` in `hook_extra` is what makes `Run::detect_path()`
	 * record the run as a rollback, which in turn stops the engine from
	 * reading "the version did not go up" as a failed install and from
	 * rolling the rollback back again.
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Package slug.
	 * @param string $version Version to install.
	 * @param string $target  Plugin file (`foo/foo.php`) or theme stylesheet.
	 * @return array<string,mixed>
	 */
	public static function wporg_run_options( string $type, string $slug, string $version, string $target ): array {
		$is_theme = 'theme' === $type;

		$backup_slug = $is_theme ? $target : dirname( $target );

		$hook_extra = array(
			$is_theme ? 'theme' : 'plugin' => $target,
			'type'                         => $is_theme ? 'theme' : 'plugin',
			'action'                       => 'update',
			'temp_backup'                  => array(
				'slug' => $backup_slug,
				'src'  => $is_theme ? get_theme_root( $target ) : Paths::plugins_root(),
				'dir'  => $is_theme ? 'themes' : 'plugins',
			),
			'dragonsafeupdates_rollback'   => true,
		);

		if ( ! Storage::is_package_slug( $backup_slug ) ) {
			unset( $hook_extra['temp_backup'] );
		}

		return array(
			'package'                     => sprintf(
				'https://downloads.wordpress.org/%1$s/%2$s.%3$s.zip',
				$is_theme ? 'theme' : 'plugin',
				$slug,
				$version
			),
			'destination'                 => $is_theme ? get_theme_root( $target ) : Paths::plugins_root(),
			'clear_destination'           => true,
			'clear_working'               => true,
			'abort_if_destination_exists' => false,
			'is_multi'                    => false,
			'hook_extra'                  => $hook_extra,
		);
	}

	/**
	 * Whether the version now on disk is the one that was asked for.
	 *
	 * Core's `run()` reports the install's own result, which says nothing
	 * about whether the package that landed carries the requested version, so
	 * this is read back off disk. Anything else is a `WP_Error`, because a
	 * "success" the site did not actually get is the one outcome a rollback
	 * must never report.
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Package slug.
	 * @param string $target  Plugin file or theme stylesheet.
	 * @param string $version Version that was asked for.
	 * @return true|\WP_Error
	 */
	public static function confirm_installed( string $type, string $slug, string $target, string $version ) {
		$installed = Package_Context::installed_version(
			array(
				'type' => $type,
				'slug' => $slug,
				'file' => $target,
			)
		);

		if ( $installed === $version ) {
			return true;
		}

		return new \WP_Error(
			'dragonsafeupdates_rollback_not_installed',
			sprintf(
				/* translators: 1: package slug, 2: version asked for, 3: version found on disk. */
				__( '%1$s was not rolled back: version %2$s was requested, but %3$s is still installed.', 'dragon-safe-updates' ),
				$slug,
				$version,
				'' === $installed ? __( 'nothing', 'dragon-safe-updates' ) : $installed
			)
		);
	}

	/**
	 * The filters core adds around a BULK install, as
	 * `[ hook, callback, priority, args ]` rows: `delete_old_plugin` /
	 * `delete_old_theme` are what actually remove the old directory, and the
	 * theme pair remembers and restores the current theme.
	 *
	 * Core's single `Plugin_Upgrader::upgrade()` also adds
	 * `deactivate_plugin_before_upgrade`, which silently deactivates the
	 * plugin and never turns it back on. That is deliberately NOT mirrored
	 * here: a rollback must leave the package exactly as active as it found
	 * it, and core's own `bulk_upgrade()` - the path every screen and the
	 * queue actually use - does not deactivate either. `active_before` /
	 * `active_after` are cron-only maintenance-mode toggles, which this path
	 * never needs.
	 *
	 * @param string $type     'plugin' or 'theme'.
	 * @param object $upgrader The upgrader instance.
	 * @return array<int,array{0:string,1:callable,2:int,3:int}>
	 */
	private static function upgrader_filters( string $type, object $upgrader ): array {
		$wanted = 'theme' === $type
			? array(
				array( 'upgrader_pre_install', 'current_before', 2 ),
				array( 'upgrader_post_install', 'current_after', 2 ),
				array( 'upgrader_clear_destination', 'delete_old_theme', 4 ),
			)
			: array(
				array( 'upgrader_clear_destination', 'delete_old_plugin', 4 ),
			);

		$filters = array();

		foreach ( $wanted as $row ) {
			if ( method_exists( $upgrader, $row[1] ) ) {
				$filters[] = array( $row[0], array( $upgrader, $row[1] ), 10, $row[2] );
			}
		}

		return $filters;
	}

	/**
	 * Core's own upgrader for a type, with the AJAX skin the queue uses.
	 *
	 * WP-CLI reaches this outside wp-admin, so the two files are loaded
	 * exactly as core's own `wp_maybe_auto_update()` loads them before it
	 * constructs its upgrader: the admin API (the filesystem, plugin and
	 * theme functions the upgraders call) and the upgrader classes.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @return object
	 */
	private static function default_upgrader( string $type ): object {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		return 'theme' === $type
			? new \Theme_Upgrader( new \WP_Ajax_Upgrader_Skin() )
			: new \Plugin_Upgrader( new \WP_Ajax_Upgrader_Skin() );
	}

	/**
	 * Every option name a snapshot could actually restore right now:
	 * present in the snapshot, genuinely different from the live value, and
	 * not on the rollback denylist (`active_plugins`, `cron`, core's update
	 * locks, this plugin's own options), and not WordPress core's - see
	 * `pickable()`. Used by the CLI's bare `--options`
	 * flag, which restores everything a snapshot can safely replay rather
	 * than naming fields one at a time.
	 *
	 * @param array<string,mixed> $snapshot The snapshot row.
	 * @return array<int,string>
	 */
	public static function restorable_option_names( array $snapshot ): array {
		global $wpdb;

		$path = (string) ( $snapshot['options_path'] ?? '' );

		if ( '' === $path || ! is_file( $path ) || ! Snapshot::part_is_intact( $snapshot, 'options_sha256', $path ) ) {
			return array();
		}

		try {
			$before = Options_Snapshot::load( $path );
		} catch ( \RuntimeException $e ) {
			unset( $e );

			return array();
		}

		$diff = Options_Diff::diff( $before, Options_Snapshot::current( $wpdb ) );

		$allowed = Options_Diff::restorable(
			$diff,
			(string) $snapshot['type'],
			Rollback::denylist( (string) $snapshot['type'], (string) $snapshot['slug'] )
		);

		return self::pickable( array_values( (array) ( $allowed['restore'] ?? array() ) ), array( self::core_scan(), 'find' ) );
	}

	/**
	 * The ONE set of option names a manual rollback may touch: what the
	 * History picker offers and what the server accepts are both this, so a
	 * crafted POST can restore nothing the form would not have shown.
	 *
	 * WordPress core's options are never in it (spec 1.7, amended
	 * 2026-09-21). A snapshot holds `siteurl`, `active_plugins`, the salts
	 * and the user roles; replaying one of those from a days-old snapshot is
	 * how a rollback of one plugin takes a whole site down. Core rows are
	 * listed in History as information and restored by hand, elsewhere.
	 *
	 * Core means the shipped list and patterns, then the running core's own
	 * source (`Core_Literals`). That scan fails safe by reporting every name
	 * as core, so when it cannot finish NOTHING is offered. PURE.
	 *
	 * @param array<int,string> $names    Candidate names.
	 * @param callable|null     $core_has `fn( string[] ): string[]`, the live-core guard.
	 * @return array<int,string>
	 */
	public static function pickable( array $names, ?callable $core_has ): array {
		$names = array_values(
			array_filter(
				array_map( 'strval', $names ),
				static function ( string $name ): bool {
					return '' !== $name && ! Options_Diff::is_core_option( $name );
				}
			)
		);

		if ( null === $core_has || array() === $names ) {
			return $names;
		}

		$core = $core_has( $names );

		if ( ! is_array( $core ) ) {
			return array();
		}

		$core = array_map( 'strtolower', array_map( 'strval', $core ) );

		return array_values(
			array_filter(
				$names,
				static function ( string $name ) use ( $core ): bool {
					return ! in_array( strtolower( $name ), $core, true );
				}
			)
		);
	}

	/**
	 * The live-core scanner for this request. One instance, so the History
	 * screen and the rollback it posts to read core once between them.
	 */
	public static function core_scan(): Core_Literals {
		if ( null === self::$core_scan ) {
			self::$core_scan = Core_Literals::for_site();
		}

		return self::$core_scan;
	}

	/**
	 * Replace the request's scanner, or pass null to build a fresh one next
	 * time. For tests, which have no WordPress core on disk to read.
	 *
	 * @param Core_Literals|null $scan Scanner.
	 */
	public static function use_core_scan( ?Core_Literals $scan ): void {
		self::$core_scan = $scan;
	}

	/**
	 * Narrow requested option names to what this snapshot may actually
	 * replay. The form/flag that offered these names is not the control - a
	 * name outside `restorable_option_names()` is dropped, not restored.
	 *
	 * @param array<string,mixed> $snapshot  The snapshot row.
	 * @param array<int,string>   $requested Names asked for.
	 * @return array<int,string>
	 */
	private static function allowed_option_names( array $snapshot, array $requested ): array {
		if ( array() === $requested ) {
			return array();
		}

		return array_values( array_intersect( $requested, self::restorable_option_names( $snapshot ) ) );
	}

	/**
	 * The options restore step. It succeeded only when every requested row
	 * is now STORED as the snapshot had it: a refused snapshot (integrity
	 * mismatch, a key this site no longer has) or a write another plugin's filter blocked is
	 * a failed step, and the rollback is reported as incomplete.
	 *
	 * @param string                                       $slug      Package slug.
	 * @param array{restored:int,deleted:int}|\WP_Error|mixed $result    `Snapshot::restore_options()` result.
	 * @param int                                          $requested How many rows were asked for.
	 * @return array{package:string,step:string,ok:bool,detail:string}
	 */
	public static function options_step( string $slug, $result, int $requested ): array {
		if ( is_wp_error( $result ) || ! is_array( $result ) ) {
			return array(
				'package' => $slug,
				'step'    => 'options',
				'ok'      => false,
				'detail'  => is_wp_error( $result ) ? Redactor::redact_urls( Redactor::storage_paths( (string) $result->get_error_message() ) ) : '',
			);
		}

		$done = (int) ( $result['restored'] ?? 0 ) + (int) ( $result['deleted'] ?? 0 );

		return array(
			'package' => $slug,
			'step'    => 'options',
			'ok'      => $done === $requested,
			'detail'  => $done === $requested
				? sprintf(
					/* translators: %s: number of option rows restored. */
					_n( '%s option restored', '%s options restored', $done, 'dragon-safe-updates' ),
					number_format_i18n( $done )
				)
				: sprintf(
					/* translators: 1: number of option rows restored, 2: number requested. */
					__( '%1$s of %2$s options restored; the rest are unchanged', 'dragon-safe-updates' ),
					number_format_i18n( $done ),
					number_format_i18n( $requested )
				),
		);
	}

	/**
	 * One restore step, from a `true|WP_Error` result.
	 *
	 * @param string $slug   Package slug.
	 * @param string $step   Step name.
	 * @param mixed  $result The result.
	 * @param array  $flags  Notes about the step that are not failures.
	 * @return array{package:string,step:string,ok:bool,detail:string,flags?:array<int,string>}
	 */
	private static function step( string $slug, string $step, $result, array $flags = array() ): array {
		return Rollback::step(
			$slug,
			$step,
			true === $result,
			is_wp_error( $result ) ? (string) $result->get_error_message() : '',
			$flags
		);
	}

	/**
	 * Every PHP file in a package's directory, absolute, so OPcache can be
	 * told to forget the versions it cached before the restore.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Package slug.
	 * @return array<int,string>
	 */
	private static function restored_php_files( string $type, string $slug ): array {
		$dir = Rollback::package_dir( $type, $slug );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}

		$files = array();

		foreach ( array_keys( (array) ( Manifest::list_dir( $dir )['files'] ?? array() ) ) as $relative ) {
			if ( str_ends_with( strtolower( (string) $relative ), '.php' ) ) {
				$files[] = $dir . '/' . $relative;
			}
		}

		return $files;
	}

	/**
	 * A package's plugin file (`dir/main.php`) for a slug, or the slug
	 * itself for a theme.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Package slug.
	 * @return string
	 */
	public static function package_file( string $type, string $slug ): string {
		if ( 'theme' === $type ) {
			return $slug;
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( array_keys( (array) get_plugins() ) as $file ) {
			if ( (string) $file === $slug || str_starts_with( (string) $file, $slug . '/' ) ) {
				return (string) $file;
			}
		}

		return '';
	}

	/**
	 * The `WP_Error` both entry points refuse with when something else holds
	 * the run lock - one message, so the two never drift apart.
	 *
	 * @return \WP_Error
	 */
	private static function busy_error( ?Lock $lock = null ): \WP_Error {
		$expires = null !== $lock ? $lock->expires_at( Queue_Handler::LOCK_NAME ) : null;

		if ( null === $expires ) {
			return new \WP_Error(
				'dragonsafeupdates_busy',
				__( 'An update or another rollback is running on this site, so nothing was restored. Try again once it has finished.', 'dragon-safe-updates' )
			);
		}

		// The lease is long and a queue that could not record its result
		// keeps the lock on purpose, so "try again later" on its own leaves
		// people guessing at how much later.
		return new \WP_Error(
			'dragonsafeupdates_busy',
			sprintf(
				/* translators: %s: local time the current run's lock expires, e.g. "14:32". */
				__( 'An update or another rollback is running on this site, so nothing was restored. Try again once it has finished, or after %s at the latest.', 'dragon-safe-updates' ),
				// `wp_date()`, as every other time this plugin renders for a
				// person (`Admin::local_datetime()`), so they all read the
				// same way in the site's own timezone.
				(string) wp_date( (string) get_option( 'time_format', 'H:i' ), $expires )
			)
		);
	}

	/**
	 * The `WP_Error` both entry points refuse with when the filesystem
	 * method is not `direct` - one message, so the two never drift apart.
	 *
	 * @return \WP_Error
	 */
	private static function fs_not_direct_error(): \WP_Error {
		return new \WP_Error(
			'dragonsafeupdates_fs_not_direct',
			__( "This site's filesystem method does not support a manual rollback.", 'dragon-safe-updates' )
		);
	}
}
