<?php
/**
 * Putting a failed update back the way it was.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Rollback class.
 *
 * Two halves. `plan()` and `changed_tables()` are pure: the ordering rule from
 * spec 1.7 (the attributed package first when it is in the run's set, otherwise
 * newest-first through the lot) and the "which snapshotted tables did the
 * update actually touch" comparison, both unit-tested without a filesystem.
 * `apply()` is the side-effecting half: for each planned package in turn it
 * restores files, tables and options, clears the caches, and re-probes - and
 * stops the moment the re-probe comes back without a hard failure. It never
 * loops: the plan is finite and each package is attempted once.
 *
 * Files come back from core's own `upgrade-temp-backup` copy when it is still
 * there (a directory move, far cheaper and more faithful than an unzip), and
 * from our snapshot zip when it is not - including when the temp-backup restore
 * was tried and FAILED, because core deletes the destination before moving the
 * backup back, so a half-completed move leaves the live directory missing
 * altogether. Core deletes that temp backup on `shutdown` at priority 100, so
 * it is always still present at `upgrader_process_complete` on the paths that
 * made one - but never assumed.
 *
 * Every step, the re-probe included, is guarded on its own. Once the first
 * restore has happened, the engine's fail-open rule is the wrong semantics: a
 * throw must not lose the record of what was already put back, or the run is
 * recorded as `untested` while the site has in fact just been rolled back.
 *
 * `apply()` does not fire the `dragonsafeupdates_rollback_performed` /
 * `_failed` actions: their frozen signature carries the `dsu_updates` row id,
 * which does not exist until `Upgrader_Hooks` has written the row, so the
 * engine fires them there instead.
 */
class Rollback {

	/**
	 * Snapshot facade (files, tables, options).
	 *
	 * @var Snapshot
	 */
	private Snapshot $snapshot;

	/**
	 * Snapshot row store.
	 *
	 * @var Snapshot_Store
	 */
	private Snapshot_Store $store;

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Option names this rollback deliberately left alone because they are
	 * not attributable to the package being rolled back (spec 1.7), keyed by
	 * package file. Reported on the update row and offered for a manual
	 * restore from History.
	 *
	 * @var array<string,array<int,string>>
	 */
	private array $not_restored = array();

	/**
	 * The subset of `$not_restored` that the update ADDED, keyed by package
	 * file. Putting one of these back means DELETING it, which the manual
	 * rollback path does not offer - so History must not imply it can.
	 *
	 * @var array<string,array<int,string>>
	 */
	private array $not_restored_added = array();

	/**
	 * Why a package's options were ALL left alone, keyed by package file.
	 * `options_restore_failed` when the options snapshot failed its integrity
	 * check or could not be read (tampering, a lost key), otherwise
	 * `core_scan_incomplete`: the running core could not be read,
	 * so there was no authority to say which names are not WordPress's own.
	 *
	 * @var array<string,string>
	 */
	private array $not_restored_reason = array();

	/**
	 * Package files a restore was actually ATTEMPTED for: there was a temp
	 * backup or a snapshot to restore from. A rollback that attempted
	 * nothing rolled nothing back, which is a different outcome from one
	 * that tried and failed.
	 *
	 * @var array<int,string>
	 */
	private array $attempted = array();

	/**
	 * The live-core scanner. One per rollback, so its memo spans every
	 * package in the run.
	 *
	 * @var Core_Literals|null
	 */
	private ?Core_Literals $core_literals;

	/**
	 * Constructor.
	 *
	 * @param Snapshot           $snapshot      Snapshot facade.
	 * @param Snapshot_Store     $store         Snapshot row store.
	 * @param \wpdb              $wpdb          Database object.
	 * @param Core_Literals|null $core_literals Live-core scanner; defaults to the running site's core.
	 */
	public function __construct( Snapshot $snapshot, Snapshot_Store $store, \wpdb $wpdb, ?Core_Literals $core_literals = null ) {
		$this->snapshot      = $snapshot;
		$this->store         = $store;
		$this->wpdb          = $wpdb;
		$this->core_literals = $core_literals;
	}

	/**
	 * The live-core scanner, created on first use.
	 */
	private function core_literals(): Core_Literals {
		if ( null === $this->core_literals ) {
			$this->core_literals = Core_Literals::for_site();
		}

		return $this->core_literals;
	}

	/**
	 * The order to roll packages back in (spec 1.7). Pure.
	 *
	 * The attributed package goes first when the run actually updated it -
	 * matched on type as well as slug, since a plugin and a theme can share a
	 * slug. Everything else follows newest-first, i.e. the reverse of the
	 * order the run updated them in, because the last thing changed is the
	 * most likely culprit among the unattributed.
	 *
	 * @param array<string,mixed>            $decision    A `Verdict::decide()` result.
	 * @param array<int,array<string,mixed>> $packages    The run's packages, oldest first.
	 * @param array<string,mixed>            $attribution An `Attribution::attribute()` result.
	 * @return array<int,array{file:string,type:string,slug:string,snapshot_id:int,reason:string}>
	 */
	public static function plan( array $decision, array $packages, array $attribution ): array {
		if ( 'rolled_back_candidate' !== ( $decision['verdict'] ?? '' ) || array() === $packages ) {
			return array();
		}

		$attributed_slug = $attribution['attributed_to'] ?? null;
		$attributed_type = $attribution['type'] ?? null;

		$first = array();
		$rest  = array();

		foreach ( $packages as $package ) {
			// A single-file plugin has nothing to restore from: no snapshot
			// of ours, and core takes no temp backup of one either.
			if ( ! empty( $package['unprotected'] ) ) {
				continue;
			}

			$is_attributed = null !== $attributed_slug
				&& (string) ( $package['slug'] ?? '' ) === (string) $attributed_slug
				&& ( null === $attributed_type || (string) ( $package['type'] ?? '' ) === (string) $attributed_type );

			$entry = array(
				'file'        => (string) ( $package['file'] ?? '' ),
				'type'        => (string) ( $package['type'] ?? '' ),
				'slug'        => (string) ( $package['slug'] ?? '' ),
				'snapshot_id' => (int) ( $package['snapshot_id'] ?? 0 ),
				'reason'      => $is_attributed ? 'attributed' : 'newest_first',
			);

			if ( $is_attributed ) {
				$first[] = $entry;
			} else {
				$rest[] = $entry;
			}
		}

		return array_merge( $first, array_reverse( $rest ) );
	}

	/**
	 * Which of a snapshot's dumped tables the update actually changed. Pure.
	 *
	 * A table is changed when its CONTENT CHECKSUM differs from the one taken
	 * with the snapshot, when its row count, byte size or `Update_time`
	 * differs from what `Table_Detector::status()` reported then, or when it
	 * has disappeared entirely. Candidates the snapshot skipped (over a cap,
	 * no primary key) are excluded: there is no dump to restore them from,
	 * so listing them would only ever produce a silent no-op inside
	 * `Snapshot::restore_tables()`.
	 *
	 * The signals are OR-ed, never traded off. Rows, bytes and `Update_time`
	 * all miss an update that rewrote existing values without changing the
	 * allocated size, inside the same second, or on an engine that does not
	 * report `Update_time` at all - which is how a rollback skipped a table
	 * the failed update had rewritten. The checksum catches that, and a
	 * table with NEITHER a checksum NOR an `Update_time` on either side
	 * counts as changed, because nothing left can say otherwise and the safe
	 * answer is to put it back.
	 *
	 * @param array<string,mixed>               $snapshot_row  A `Snapshot_Store` row.
	 * @param array<string,array<string,mixed>> $status_now    `Table_Detector::status()` as it is now.
	 * @param array<string,string|null>         $checksums_now `Table_Detector::checksums()` as they are now.
	 * @return array<int,string>
	 */
	public static function changed_tables( array $snapshot_row, array $status_now, array $checksums_now = array() ): array {
		$changed = array();

		foreach ( (array) ( $snapshot_row['tables']['candidates'] ?? array() ) as $candidate ) {
			if ( ! is_array( $candidate ) || ! isset( $candidate['name'], $candidate['path'] ) ) {
				continue;
			}

			$name = (string) $candidate['name'];
			$now  = $status_now[ $name ] ?? null;

			if ( ! is_array( $now ) ) {
				$changed[] = $name;
				continue;
			}

			$was_sum = $candidate['checksum'] ?? null;
			$now_sum = $checksums_now[ $name ] ?? null;
			$has_sum = is_string( $was_sum ) && '' !== $was_sum && is_string( $now_sum ) && '' !== $now_sum;

			$was_time = $candidate['update_time'] ?? null;
			$now_time = $now['update_time'] ?? null;

			$differs = (int) ( $candidate['rows'] ?? 0 ) !== (int) ( $now['rows'] ?? 0 )
				|| (int) ( $candidate['bytes'] ?? 0 ) !== (int) ( $now['bytes'] ?? 0 )
				|| $was_time !== $now_time
				|| ( $has_sum && $was_sum !== $now_sum )
				|| ( ! $has_sum && null === $was_time && null === $now_time );

			if ( $differs ) {
				$changed[] = $name;
			}
		}

		return $changed;
	}

	/**
	 * Work through the plan until the site probes clean again.
	 *
	 * @param Run                                  $run      Run context (package detail, and the trusted baseline).
	 * @param array<int,array<string,mixed>>       $plan     Output of `plan()`.
	 * @param object|null                          $upgrader The live `WP_Upgrader`, when there is one.
	 * @param callable                             $reprobe  `fn(): array<string,array>` - the same probe set, run again.
	 * @return array{outcome:string,steps:array<int,array{package:string,step:string,ok:bool,detail:string}>,final_probe:array<string,mixed>,restored:array<int,string>,attempted:array<int,string>}
	 */
	public function apply( Run $run, array $plan, $upgrader, callable $reprobe ): array {
		$steps                     = array();
		$restored                  = array();
		$final_probe               = array();
		$outcome                   = 'failed';
		$this->not_restored        = array();
		$this->not_restored_added  = array();
		$this->not_restored_reason = array();
		$this->attempted           = array();

		foreach ( $plan as $entry ) {
			$file    = (string) $entry['file'];
			$package = $run->package( $file ) ?? $entry;

			// Each step is guarded on its own. Past the first restore, the
			// engine's fail-open rule is the wrong semantics: an exception
			// here (a corrupt options dump makes `Options_Snapshot::load()`
			// throw) must not unwind out of a package whose files are already
			// back, or the run would be recorded as `untested` with no restore
			// steps, no version hold and no email - while the site had in fact
			// just been rolled back. A failed step is logged as a failed step,
			// and the loop still reaches the re-probe that decides the outcome.
			$files_ok = false;

			try {
				$files_ok = $this->restore_files( $steps, $entry, $package, $upgrader );
			} catch ( \Throwable $e ) {
				$steps[] = self::step( $file, 'files', false, $e->getMessage() );
			}

			try {
				$this->restore_tables( $steps, $entry );
			} catch ( \Throwable $e ) {
				$steps[] = self::step( $file, 'tables', false, $e->getMessage() );
			}

			try {
				$this->restore_options( $steps, $entry );
			} catch ( \Throwable $e ) {
				$steps[] = self::step( $file, 'options', false, $e->getMessage() );
			}

			try {
				$this->clear_caches( $steps, $entry, $run );
			} catch ( \Throwable $e ) {
				$steps[] = self::step( $file, 'caches', false, $e->getMessage() );
			}

			// Only a package whose files actually came back counts as restored.
			// Without this, a package with neither a temp backup nor a snapshot
			// would be recorded as `rolled_back` - and have its version held -
			// on the strength of a re-probe that passed for some other reason,
			// while it is still sitting there at the new version.
			if ( $files_ok ) {
				$restored[] = $file;
			}

			// Guarded like the restore steps above, and for the same reason:
			// the prober or a Pro `dragonsafeupdates_probe_result` filter can
			// throw, and a throw here would unwind past a package that has
			// already been put back. A re-probe that could not run is not a
			// re-probe that passed, so the package is not counted as restored
			// and the loop moves on to the next one.
			try {
				$final_probe = (array) $reprobe();

				// The baseline is passed ONLY when it is trusted. Here an
				// exoneration silences an alarm about a site that is still
				// broken, which is the opposite direction from `Verdict`'s
				// (where it calls a rollback OFF), so a cached reading of a
				// site in some other shape must not be allowed to do it.
				$still_hard = self::hard_failures(
					$final_probe,
					$run->baseline_trusted ? (array) $run->baseline : array()
				);

				$steps[] = self::step(
					$file,
					'reprobe',
					array() === $still_hard,
					array() === $still_hard
						? __( 'no hard failure', 'dragon-safe-updates' )
						: implode( wp_get_list_item_separator(), array_map( array( Labels::class, 'hard_reason' ), array_values( $still_hard ) ) )
				);

				if ( array() === $still_hard ) {
					$outcome = 'restored';
					break;
				}

				/*
				 * The re-probe still reports breakage - but on a host whose
				 * OPcache the guard could not flush or wait out, that may be
				 * the OLD bytecode talking, not the files. Ask disk instead
				 * of asking PHP: if every file is byte-for-byte the snapshot
				 * again, the restore DID land, and calling it
				 * `rollback_failed` would send the owner hunting a fault that
				 * is not there. Anything less than an exact match - including
				 * "no manifest to compare with" - still fails.
				 */
				if ( $files_ok && self::opcache_may_be_stale( $run ) ) {
					$verified = $this->files_match_snapshot(
						(int) ( $entry['snapshot_id'] ?? 0 ),
						self::package_dir( (string) $entry['type'], (string) $entry['slug'] )
					);

					if ( true === $verified ) {
						$steps[] = self::step( $file, 'verify', true, __( 'files match the snapshot byte for byte', 'dragon-safe-updates' ) );

						if ( ! in_array( 'reprobe_stale_opcache', $run->flags, true ) ) {
							$run->flags[] = 'reprobe_stale_opcache';
						}

						$run->confidence = 'reduced';
						$outcome         = 'restored';
						break;
					}

					$steps[] = self::step(
						$file,
						'verify',
						false,
						null === $verified ? __( 'no snapshot manifest to verify against', 'dragon-safe-updates' ) : __( 'files do not match the snapshot', 'dragon-safe-updates' )
					);
				}
			} catch ( \Throwable $e ) {
				$steps[] = self::step( $file, 'reprobe', false, $e->getMessage() );
			}
		}

		return array(
			'outcome'             => $outcome,
			'steps'               => $steps,
			'final_probe'         => $final_probe,
			'restored'            => $restored,
			'attempted'           => array_values( array_unique( $this->attempted ) ),
			'not_restored'        => $this->not_restored,
			'not_restored_added'  => $this->not_restored_added,
			'not_restored_reason' => $this->not_restored_reason,
		);
	}

	/**
	 * Every note one package's restore steps carry: things that happened and
	 * are worth saying, but are not failures. PURE.
	 *
	 * Currently only `symlinks_not_restored`, from the files step.
	 *
	 * @param array<int,array<string,mixed>> $steps An `apply()` result's `steps`.
	 * @param string                         $file  Package file identifier.
	 * @return array<int,string>
	 */
	public static function step_flags( array $steps, string $file ): array {
		$flags = array();

		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) || (string) ( $step['package'] ?? '' ) !== $file ) {
				continue;
			}

			foreach ( (array) ( $step['flags'] ?? array() ) as $flag ) {
				$flag = (string) $flag;

				if ( '' !== $flag && ! in_array( $flag, $flags, true ) ) {
					$flags[] = $flag;
				}
			}
		}

		return $flags;
	}

	/**
	 * The restore steps that failed for one package, for a package the
	 * restore otherwise put back. PURE.
	 *
	 * `files` is not among them: a package whose files did not come back is
	 * never counted as restored in the first place, so it cannot reach here.
	 * Neither are `reprobe` and `verify`, which ARE the outcome rather than
	 * a part of it - a re-probe that failed is already the difference
	 * between `rolled_back` and `rollback_failed`.
	 *
	 * What is left is the package's own data: its tables, its options, and
	 * the caches that had to be cleared for either to take effect. The site
	 * works, so the verdict stands, but half-restored data is part of what
	 * happened and the owner is the one who has to hear it.
	 *
	 * @param array<int,array<string,mixed>> $steps An `apply()` result's `steps`.
	 * @param string                         $file  Package file identifier.
	 * @return array<int,string> Step names, in the order they ran.
	 */
	public static function incomplete_steps( array $steps, string $file ): array {
		$reportable = array( 'tables', 'options', 'caches' );
		$failed     = array();

		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) || (string) ( $step['package'] ?? '' ) !== $file ) {
				continue;
			}

			$name = (string) ( $step['step'] ?? '' );

			if ( empty( $step['ok'] ) && in_array( $name, $reportable, true ) && ! in_array( $name, $failed, true ) ) {
				$failed[] = $name;
			}
		}

		return $failed;
	}

	/**
	 * The breakage a probe set still reports after a restore, keyed by target.
	 *
	 * Judged on `Verdict::is_broken()` (spec 1.7, revised): a fatal, a 5xx, or
	 * no response at all - never on status-versus-baseline. A restored site
	 * that redirects, 404s or merely answers differently from some earlier
	 * reading HAS been restored, and calling that `rollback_failed` is exactly
	 * the false alarm task 16b removes.
	 *
	 * The baseline is used for one thing only: a target whose baseline shows
	 * the SAME breakage reason was already broken before the update, so it
	 * cannot be the reason a restore is called a failure either. (A site with
	 * one custom probe target that has been fataling for a week would
	 * otherwise make every rollback `rollback_failed`.) Pass a baseline only
	 * when it is trusted - an exoneration here silences an alarm rather than
	 * calling a rollback off.
	 *
	 * @param array<string,array<string,mixed>> $results  Probe results.
	 * @param array<string,array<string,mixed>> $baseline Trusted pre-update results, when there are any.
	 * @return array<string,string>
	 */
	public static function hard_failures( array $results, array $baseline = array() ): array {
		$hard = array();

		foreach ( $results as $key => $result ) {
			if ( ! is_array( $result ) ) {
				continue;
			}

			$reason = Verdict::is_broken( $result );

			if ( null === $reason ) {
				continue;
			}

			$before = is_array( $baseline[ $key ] ?? null ) ? Verdict::is_broken( $baseline[ $key ] ) : null;

			if ( $reason === $before ) {
				continue;
			}

			$hard[ (string) $key ] = $reason;
		}

		return $hard;
	}

	/**
	 * Put the package's files back: core's temp backup when it still exists,
	 * our snapshot zip otherwise.
	 *
	 * @param array<int,array<string,mixed>> $steps    Step log, appended to.
	 * @param array<string,mixed>            $entry    Plan entry.
	 * @param array<string,mixed>            $package  The run's package entry.
	 * @param object|null                    $upgrader Live upgrader, when there is one.
	 * @return bool Whether the package's files are back.
	 */
	private function restore_files( array &$steps, array $entry, array $package, $upgrader ): bool {
		$file        = (string) $entry['file'];
		$temp_backup = is_array( $package['temp_backup'] ?? null ) ? $package['temp_backup'] : null;

		if ( null !== $temp_backup && self::can_restore_temp_backup( $upgrader ) && self::temp_backup_exists( $temp_backup ) ) {
			$this->attempted[] = $file;

			$result = $upgrader->restore_temp_backup( array( $temp_backup ) );
			$ok     = ! is_wp_error( $result ) && false !== $result;

			$steps[] = self::step(
				$file,
				'files',
				$ok,
				is_wp_error( $result ) ? (string) $result->get_error_message() : __( 'restored from the upgrade temp backup', 'dragon-safe-updates' )
			);

			if ( $ok ) {
				return true;
			}

			// Core's `restore_temp_backup()` deletes the destination BEFORE
			// moving the backup back, so a move that fails half way leaves the
			// live directory missing entirely - the worst possible state, and
			// the one case where falling back to our own snapshot matters
			// most. Both attempts are recorded, so History shows what was
			// tried and in which order.
		}

		return $this->restore_files_from_snapshot( $steps, $entry );
	}

	/**
	 * Unzip the package's snapshot back into place.
	 *
	 * @param array<int,array<string,mixed>> $steps Step log, appended to.
	 * @param array<string,mixed>            $entry Plan entry.
	 * @return bool Whether the package's files are back.
	 */
	private function restore_files_from_snapshot( array &$steps, array $entry ): bool {
		$file        = (string) $entry['file'];
		$snapshot_id = (int) ( $entry['snapshot_id'] ?? 0 );

		if ( $snapshot_id <= 0 ) {
			$steps[] = self::step( $file, 'files', false, __( 'no temp backup and no snapshot to restore from', 'dragon-safe-updates' ) );

			return false;
		}

		$this->attempted[] = $file;

		$notes  = array();
		$result = $this->snapshot->restore_files( $snapshot_id, $notes );

		$steps[] = self::step(
			$file,
			'files',
			true === $result,
			is_wp_error( $result ) ? (string) $result->get_error_message() : __( 'restored from the snapshot zip', 'dragon-safe-updates' ),
			(array) $notes
		);

		return true === $result;
	}

	/**
	 * Whether this upgrader's `restore_temp_backup()` is the one we can drive.
	 *
	 * The method has existed since WP 5.9 but only took a `$temp_backups`
	 * argument from 6.6; before that it restored whatever the upgrader had
	 * queued on itself, which is not the same thing and not what we mean.
	 * The plugin requires 6.6, so this should always be true - it is checked
	 * anyway because the alternative is silently restoring the wrong package
	 * on a host whose "WordPress version" is not what it says it is, and the
	 * fallback (our own snapshot) is right there and costs nothing.
	 *
	 * @param object|null $upgrader The upgrader.
	 */
	private static function can_restore_temp_backup( $upgrader ): bool {
		if ( ! is_object( $upgrader ) || ! method_exists( $upgrader, 'restore_temp_backup' ) ) {
			return false;
		}

		try {
			return ( new \ReflectionMethod( $upgrader, 'restore_temp_backup' ) )->getNumberOfParameters() >= 1;
		} catch ( \ReflectionException $e ) {
			unset( $e );

			return false;
		}
	}

	/**
	 * Put back the snapshotted tables the update changed.
	 *
	 * @param array<int,array<string,mixed>> $steps Step log, appended to.
	 * @param array<string,mixed>            $entry Plan entry.
	 */
	private function restore_tables( array &$steps, array $entry ): void {
		$file        = (string) $entry['file'];
		$snapshot_id = (int) ( $entry['snapshot_id'] ?? 0 );

		if ( $snapshot_id <= 0 ) {
			return;
		}

		$row = $this->store->get( $snapshot_id );

		if ( null === $row ) {
			return;
		}

		$status  = Table_Detector::status( $this->wpdb );
		$changed = self::changed_tables( $row, $status, Table_Detector::checksums( $this->wpdb, self::candidate_names( $row ), $status ) );

		if ( array() === $changed ) {
			return;
		}

		$result = $this->snapshot->restore_tables( $snapshot_id, $changed );

		$steps[] = self::step(
			$file,
			'tables',
			true === $result,
			is_wp_error( $result ) ? (string) $result->get_error_message() : implode( wp_get_list_item_separator(), $changed )
		);
	}

	/**
	 * The table names a snapshot row lists as candidates. PURE.
	 *
	 * @param array<string,mixed> $snapshot_row A `Snapshot_Store` row.
	 * @return array<int,string>
	 */
	public static function candidate_names( array $snapshot_row ): array {
		$names = array();

		foreach ( (array) ( $snapshot_row['tables']['candidates'] ?? array() ) as $candidate ) {
			$name = is_array( $candidate ) ? (string) ( $candidate['name'] ?? '' ) : '';

			if ( '' !== $name && ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Put back the option rows the update changed, minus the denylist.
	 *
	 * @param array<int,array<string,mixed>> $steps Step log, appended to.
	 * @param array<string,mixed>            $entry Plan entry.
	 */
	private function restore_options( array &$steps, array $entry ): void {
		$file        = (string) $entry['file'];
		$snapshot_id = (int) ( $entry['snapshot_id'] ?? 0 );

		if ( $snapshot_id <= 0 ) {
			return;
		}

		$row = $this->store->get( $snapshot_id );

		if ( null === $row || empty( $row['options_retained'] ) || empty( $row['options_path'] ) || ! is_file( (string) $row['options_path'] ) ) {
			return;
		}

		try {
			if ( ! Snapshot::part_is_intact( $row, 'options_sha256', (string) $row['options_path'] ) ) {
				throw new \RuntimeException( __( 'The snapshot\'s options backup failed its integrity check and was not restored.', 'dragon-safe-updates' ) );
			}

			$before = Options_Snapshot::load( (string) $row['options_path'] );
		} catch ( \RuntimeException $e ) {
			// Tampered, or encrypted with a key this site no longer has.
			// Nothing can be diffed, so nothing is written and nothing can be
			// listed; the step says so. Files and tables are unaffected.
			$this->not_restored_reason[ $file ] = 'options_restore_failed';

			$steps[] = self::step( $file, 'options', false, $e->getMessage() );

			return;
		}

		$diff = Options_Diff::diff( $before, Options_Snapshot::current( $this->wpdb ) );

		$type       = (string) $entry['type'];
		$slug       = (string) $entry['slug'];
		$restorable = Options_Diff::restorable( $diff, $type, self::denylist( $type, $slug ) );

		/*
		 * Spec 1.7 (amended 2026-09-21). This class only ever runs an
		 * AUTOMATIC rollback - `Manual_Rollback` goes straight to
		 * `Snapshot::restore_options()` with whatever the owner ticked - so
		 * the narrowing belongs here and nowhere else. Unattended, we put
		 * back only what the package's own name proves is its own, and never
		 * a name WordPress core owns; anything else that moved in the same
		 * window is reported instead of overwritten.
		 *
		 * Restores and deletes are decided TOGETHER so the running core is
		 * read once for both.
		 */
		$scan   = $this->core_literals();
		$all    = array_merge( $restorable['restore'], $restorable['delete'] );
		$others = Package_Context::installed_slugs();
		$owned  = Options_Diff::attributable( $all, $type, $slug, array( $scan, 'find' ), $others );

		// Fail SAFE. If core could not be read there is no authority for
		// "this name is not WordPress's own", so NOTHING is written - not
		// even rows `attributable()` happened to let through. The scan is
		// only BLAMED when it cost the package something: with nothing of
		// its own in the diff, a perfect scan would have restored nothing
		// either, and the row should not send the owner after core's files.
		$blocked = false;

		if ( $scan->incomplete() ) {
			$blocked = array() !== Options_Diff::attributable( $all, $type, $slug, null, $others );
			$owned   = array();
		}

		$restore       = array_values( array_intersect( $restorable['restore'], $owned ) );
		$delete        = array_values( array_intersect( $restorable['delete'], $owned ) );
		$skipped       = array_values( array_diff( $restorable['restore'], $restore ) );
		$skipped_added = array_values( array_diff( $restorable['delete'], $delete ) );
		$not_restored  = array_merge( $skipped, $skipped_added );

		if ( array() !== $not_restored ) {
			$this->not_restored[ $file ] = $not_restored;
		}

		if ( array() !== $skipped_added ) {
			$this->not_restored_added[ $file ] = $skipped_added;
		}

		if ( $blocked ) {
			$this->not_restored_reason[ $file ] = 'core_scan_incomplete';

			$steps[] = self::step(
				$file,
				'options',
				true,
				sprintf(
					/* translators: %s: number of options. */
					_n(
						'WordPress core files could not be read, so no option was restored automatically; %s is left for a manual restore',
						'WordPress core files could not be read, so no option was restored automatically; %s are left for a manual restore',
						count( $not_restored ),
						'dragon-safe-updates'
					),
					number_format_i18n( count( $not_restored ) )
				)
			);

			return;
		}

		if ( array() === $restore && array() === $delete ) {
			return;
		}

		$applied = $this->snapshot->restore_options( $snapshot_id, $restore, $delete );
		$wanted  = count( $restore ) + count( $delete );

		if ( is_wp_error( $applied ) ) {
			// Integrity mismatch or an unreadable snapshot: nothing was
			// replayed. Every row goes on the manual-restore list.
			$this->not_restored[ $file ]        = array_values( array_unique( array_merge( $not_restored, $restore, $delete ) ) );
			$this->not_restored_added[ $file ]  = array_values( array_unique( array_merge( $skipped_added, $delete ) ) );
			$this->not_restored_reason[ $file ] = 'options_restore_failed';

			$steps[] = self::step( $file, 'options', false, (string) $applied->get_error_message() );

			return;
		}

		$done = (int) $applied['restored'] + (int) $applied['deleted'];

		// Success is what was STORED, not what was attempted: another
		// plugin's `pre_update_option_*` filter can quietly refuse a write.
		$steps[] = self::step(
			$file,
			'options',
			$done === $wanted,
			$done === $wanted
				? self::restored_deleted( (int) $applied['restored'], (int) $applied['deleted'] )
				: sprintf(
					/* translators: 1: number of option changes applied, 2: number attempted, 3: e.g. "2 restored, 1 deleted". */
					__( '%1$s of %2$s applied (%3$s); the rest are unchanged', 'dragon-safe-updates' ),
					number_format_i18n( $done ),
					number_format_i18n( $wanted ),
					self::restored_deleted( (int) $applied['restored'], (int) $applied['deleted'] )
				)
		);
	}

	/**
	 * `2 restored, 1 deleted`, for an options step's detail.
	 *
	 * @param int $restored Option rows put back.
	 * @param int $deleted  Option rows removed.
	 * @return string
	 */
	private static function restored_deleted( int $restored, int $deleted ): string {
		return sprintf(
			/* translators: 1: e.g. "2 restored", 2: e.g. "1 deleted". */
			__( '%1$s, %2$s', 'dragon-safe-updates' ),
			sprintf(
				/* translators: %s: number of option rows restored. */
				_n( '%s restored', '%s restored', $restored, 'dragon-safe-updates' ),
				number_format_i18n( $restored )
			),
			sprintf(
				/* translators: %s: number of option rows deleted. */
				_n( '%s deleted', '%s deleted', $deleted, 'dragon-safe-updates' ),
				number_format_i18n( $deleted )
			)
		);
	}

	/**
	 * Drop every cached copy of what was just put back: the object cache, the
	 * plugin/theme header caches, and OPcache's compiled copies.
	 *
	 * @param array<int,array<string,mixed>> $steps Step log, appended to.
	 * @param array<string,mixed>            $entry Plan entry.
	 * @param Run                            $run   Run context, whose OPcache clock this restarts.
	 */
	private function clear_caches( array &$steps, array $entry, Run $run ): void {
		wp_cache_flush();

		if ( 'theme' === (string) $entry['type'] ) {
			wp_clean_themes_cache( false );
		} else {
			if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			wp_clean_plugins_cache( false );
		}

		// Stamped BEFORE the cache work, not after: the files are already on
		// disk by this point, so this is when OPcache's revalidation clock
		// (spec 1.5) really starts - and a throw out of wp_cache_flush() or
		// Opcache::invalidate() below would otherwise leave the stamp back at
		// the install, making the re-probe think it had already waited.
		$run->files_written_at = microtime( true );

		$invalidated = Opcache::invalidate( self::php_files( (string) $entry['type'], (string) $entry['slug'] ) );

		$steps[] = self::step(
			(string) $entry['file'],
			'caches',
			true,
			sprintf(
				/* translators: %s: number of OPcache entries. */
				_n( '%s opcode entry invalidated', '%s opcode entries invalidated', $invalidated, 'dragon-safe-updates' ),
				number_format_i18n( $invalidated )
			)
		);
	}

	/**
	 * Whether a package's live directory is byte-for-byte the snapshot again.
	 *
	 * The objective check behind the stale-OPcache carve-out: `Manifest`
	 * records a path, a size and a sha256 for every file in the snapshot, so
	 * comparing it against the directory as it stands now answers "did the
	 * restore actually land?" without asking PHP to execute any of it.
	 *
	 * Returns null - NOT false - when there is nothing to compare against
	 * (no snapshot row, no manifest written, an unreadable or malformed
	 * file). "We cannot tell" must never be read as "the files are back".
	 *
	 * @param int    $snapshot_id Snapshot row id.
	 * @param string $dir         Live package directory.
	 * @return bool|null True when identical, false when not, null when unknown.
	 */
	public function files_match_snapshot( int $snapshot_id, string $dir ): ?bool {
		if ( $snapshot_id <= 0 || '' === $dir || ! is_dir( $dir ) ) {
			return null;
		}

		$row = $this->store->get( $snapshot_id );

		if ( null === $row ) {
			return null;
		}

		$stored = Snapshot::manifest( $row );

		if ( ! is_array( $stored ) || ! is_array( $stored['files'] ?? null ) ) {
			return null;
		}

		$diff = Manifest::diff( $stored, Manifest::for_dir( $dir ) );

		return array() === (array) $diff['added']
			&& array() === (array) $diff['removed']
			&& array() === (array) $diff['changed'];
	}

	/**
	 * Whether this run's OPcache guard admitted it could not guarantee the
	 * probe sees the files on disk.
	 *
	 * Spec 1.5 lets the guard give up and probe immediately when
	 * `revalidate_freq` is too long to wait out or timestamp checks are off.
	 * On those hosts a re-probe can legitimately still be executing the code
	 * that was just replaced, so a re-probe failure is not, on its own,
	 * evidence that the restore failed.
	 *
	 * @param Run $run Run context.
	 */
	private static function opcache_may_be_stale( Run $run ): bool {
		if ( 'reduced' !== $run->confidence ) {
			return false;
		}

		return in_array( 'revalidate_freq_high', $run->flags, true )
			|| in_array( 'validate_timestamps_off', $run->flags, true );
	}

	/**
	 * Absolute paths of every PHP file in a package's live directory.
	 *
	 * @param string $type Package type.
	 * @param string $slug Package slug.
	 * @return array<int,string>
	 */
	private static function php_files( string $type, string $slug ): array {
		$dir = self::package_dir( $type, $slug );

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
	 * A package's live directory.
	 *
	 * @param string $type Package type.
	 * @param string $slug Package slug.
	 * @return string
	 */
	public static function package_dir( string $type, string $slug ): string {
		if ( ! Storage::is_package_slug( $slug ) ) {
			return '';
		}

		$root = 'theme' === $type ? rtrim( (string) get_theme_root(), '/' ) : Paths::plugins_root();

		return $root . '/' . $slug;
	}

	/**
	 * Whether core's temp backup of a package is still on disk.
	 *
	 * @param array<string,string> $temp_backup The `temp_backup` args from `hook_extra`.
	 */
	private static function temp_backup_exists( array $temp_backup ): bool {
		$dir  = (string) ( $temp_backup['dir'] ?? '' );
		$slug = (string) ( $temp_backup['slug'] ?? '' );

		if ( ! Storage::is_package_slug( $dir ) || ! Storage::is_package_slug( $slug ) ) {
			return false;
		}

		return is_dir( Paths::content_root() . '/upgrade-temp-backup/' . $dir . '/' . $slug );
	}

	/**
	 * The option-restore denylist, after the Pro seam has had its say.
	 *
	 * Public because the engine has to count the same restorable diff the
	 * rollback would actually apply: passing the raw `Options_Diff::DENYLIST`
	 * there while the rollback uses the filtered one is identical in the free
	 * plugin and divergent the moment a Pro filter lands.
	 *
	 * @param string $type Package type.
	 * @param string $slug Package slug.
	 * @return array<int,string>
	 */
	public static function denylist( string $type, string $slug ): array {
		/**
		 * Filters the option names a rollback will never restore or delete.
		 *
		 * Frozen Pro seam. Entries are anchored regular expressions, matched
		 * against the option name.
		 *
		 * @param array<int,string> $denylist Anchored regex patterns.
		 * @param string            $type     'plugin' or 'theme'.
		 * @param string            $slug     Package slug being rolled back.
		 */
		$denylist = apply_filters( 'dragonsafeupdates_option_restore_denylist', Options_Diff::DENYLIST, $type, $slug );

		return is_array( $denylist ) ? array_values( array_filter( $denylist, 'is_string' ) ) : Options_Diff::DENYLIST;
	}

	/**
	 * Build one step-log entry.
	 *
	 * @param string $package Package file identifier.
	 * @param string $step    Step name.
	 * @param bool   $ok      Whether it worked.
	 * @param string $detail  What happened, for the History screen.
	 * @param array  $flags   Notes about the step that are not failures, e.g. `symlinks_not_restored`.
	 * @return array{package:string,step:string,ok:bool,detail:string,flags?:array<int,string>}
	 */
	public static function step( string $package, string $step, bool $ok, string $detail, array $flags = array() ): array {
		// A step's detail is shown in History and mailed: no storage path, and
		// no licence key riding on a download URL, ever goes into one.
		$detail = Redactor::redact_urls( Redactor::storage_paths( $detail ) );

		$row = array(
			'package' => $package,
			'step'    => $step,
			'ok'      => $ok,
			'detail'  => $detail,
		);

		// Only ever present when there is something to say, so every step
		// already written down keeps exactly the shape it had.
		$flags = array_values( array_filter( array_map( 'strval', $flags ), static fn( string $f ): bool => '' !== $f ) );

		if ( array() !== $flags ) {
			$row['flags'] = $flags;
		}

		return $row;
	}
}
