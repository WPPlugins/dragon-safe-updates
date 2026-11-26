<?php
/**
 * The exact lines Safe Updates writes through the upgrader skin.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Skin_Messages class.
 *
 * Entirely pure - every method takes what it needs and returns a string, so
 * the wording fixed by spec section 1.7 is asserted character for character in
 * `SkinMessagesTest` rather than only ever being seen on a real update screen.
 *
 * It also owns the small decision-to-words helpers the engine used to carry
 * (`verdict_for()`, `flag_phrases()`, `hard_summary()`, `remaining_summary()`):
 * they are pure, they exist only to produce these lines and the row's verdict,
 * and keeping them beside the wording they feed is what stops the two drifting.
 *
 * Plain text only, and deliberately not escaped here: `WP_Upgrader_Skin::error()`
 * and the AJAX skin both funnel a string through `feedback()`, which echoes it,
 * so the caller escapes at the point of output. Nothing in these strings is
 * `sprintf()`-formatted with caller arguments either, which is why a stray `%`
 * in a fatal's message is harmless (core only `vsprintf()`s when extra args are
 * passed, and the engine passes none).
 */
class Skin_Messages {

	/**
	 * The success line (spec 1.7):
	 * `Safe Updates: tested home, login, admin, checkout - OK (2.1 s). Snapshot kept (1.0.4, 3.2 MB).`
	 *
	 * The snapshot sentence is dropped when no files were kept, so the line
	 * never promises a restore point that does not exist.
	 *
	 * @param array<string,mixed>                $pkg      The run's package entry.
	 * @param array<string,array<string,mixed>>  $results  Post-update probe results, keyed by target.
	 * @param float                              $seconds  How long the probe set took.
	 * @param array<string,mixed>|null           $snapshot The snapshot row, or null when there is none.
	 * @return string
	 */
	public static function success( array $pkg, array $results, float $seconds, ?array $snapshot ): string {
		$elapsed = self::seconds( $seconds );

		if ( array() === $results ) {
			return sprintf(
				/* translators: %s: elapsed seconds, to one decimal place. */
				__( 'Safe Updates: no probe targets were available (%s s).', 'dragon-safe-updates' ),
				$elapsed
			);
		}

		$line = sprintf(
			/* translators: 1: list of probe target names, e.g. "home, login", 2: elapsed seconds, to one decimal place. */
			__( 'Safe Updates: tested %1$s - OK (%2$s s).', 'dragon-safe-updates' ),
			Labels::target_names( array_map( 'strval', array_keys( $results ) ) ),
			$elapsed
		);

		$kept = self::snapshot_sentence( $pkg, $snapshot );

		return '' === $kept ? $line : $line . ' ' . $kept;
	}

	/**
	 * The rollback line (spec 1.7):
	 * `Safe Updates rolled back foo 1.0.5 -> 1.0.4: fatal in foo/includes/x.php:12 - Call to undefined function bar(). Site tested again: OK.`
	 *
	 * @param array<string,mixed> $pkg             The run's package entry.
	 * @param array<string,mixed> $fatal_or_reason The probe's `fatal` detail (`file`/`line`/`message`), or `[ 'reason' => ... ]`.
	 * @param bool                $retest_ok       Whether the re-probe came back clean.
	 * @return string
	 */
	public static function rolled_back( array $pkg, array $fatal_or_reason, bool $retest_ok ): string {
		return sprintf(
			/* translators: 1: package slug, 2: version rolled back from, 3: version rolled back to, 4: what went wrong, 5: the re-test result. */
			__( 'Safe Updates rolled back %1$s %2$s -> %3$s: %4$s. Site tested again: %5$s.', 'dragon-safe-updates' ),
			(string) ( $pkg['slug'] ?? '' ),
			(string) ( $pkg['to'] ?? '' ),
			(string) ( $pkg['from'] ?? '' ),
			self::cause( $fatal_or_reason ),
			$retest_ok ? __( 'OK', 'dragon-safe-updates' ) : __( 'still failing', 'dragon-safe-updates' )
		);
	}

	/**
	 * The `rollback_failed` line: what is still wrong, and where every restore
	 * step is written down. Ends with the History link, so a copy-pasted line
	 * still leads somewhere.
	 *
	 * @param array<string,mixed> $pkg         The run's package entry.
	 * @param string              $remaining   What the re-probe still reports.
	 * @param string              $history_url Link to the History screen.
	 * @return string
	 */
	public static function failed( array $pkg, string $remaining, string $history_url ): string {
		return sprintf(
			/* translators: 1: package slug, 2: version rolled back from, 3: version rolled back to, 4: what is still wrong, 5: link to the History screen. */
			__( 'Safe Updates could not restore %1$s %2$s -> %3$s: %4$s. Every restore step is listed under Safe Updates > History: %5$s', 'dragon-safe-updates' ),
			(string) ( $pkg['slug'] ?? '' ),
			(string) ( $pkg['to'] ?? '' ),
			(string) ( $pkg['from'] ?? '' ),
			rtrim( trim( $remaining ), '.' ),
			$history_url
		);
	}

	/**
	 * The `failed` line: the update broke the site and is still installed.
	 *
	 * @param array<string,mixed> $pkg          The run's package entry.
	 * @param string              $broken       What the probes report.
	 * @param string              $history_url  Link to the History screen.
	 * @param bool                $has_snapshot Whether a manual rollback is on offer.
	 * @return string
	 */
	public static function update_failed( array $pkg, string $broken, string $history_url, bool $has_snapshot ): string {
		$lead = sprintf(
			/* translators: 1: package slug, 2: old version, 3: new version, 4: what is wrong. */
			__( 'Safe Updates: %1$s %2$s -> %3$s broke this site (%4$s) and was NOT rolled back.', 'dragon-safe-updates' ),
			'' !== (string) ( $pkg['slug'] ?? '' ) ? (string) $pkg['slug'] : (string) ( $pkg['file'] ?? '' ),
			(string) ( $pkg['from'] ?? '' ),
			(string) ( $pkg['to'] ?? '' ),
			rtrim( trim( $broken ), '.' )
		);

		$next = $has_snapshot
			/* translators: %s: link to the History screen. */
			? __( 'Roll it back in one click under Safe Updates > History: %s', 'dragon-safe-updates' )
			/* translators: %s: link to the History screen. */
			: __( 'There is no snapshot to roll back from. Details are under Safe Updates > History: %s', 'dragon-safe-updates' );

		return $lead . ' ' . sprintf( $next, $history_url );
	}

	/**
	 * The `passed_with_flags` line: the update stayed, but something is worth
	 * a look.
	 *
	 * @param array<string,mixed> $pkg   The run's package entry.
	 * @param array<int,string>   $flags Human-readable flag phrases.
	 * @return string
	 */
	public static function flags( array $pkg, array $flags ): string {
		$flags = array_values( array_filter( array_map( 'strval', $flags ), static fn( string $f ): bool => '' !== $f ) );

		if ( array() === $flags ) {
			return sprintf(
				/* translators: 1: package slug, 2: version updated from, 3: version updated to. */
				__( 'Safe Updates flagged %1$s %2$s -> %3$s for review. Nothing was rolled back - see Safe Updates > History.', 'dragon-safe-updates' ),
				(string) ( $pkg['slug'] ?? '' ),
				(string) ( $pkg['from'] ?? '' ),
				(string) ( $pkg['to'] ?? '' )
			);
		}

		return sprintf(
			/* translators: 1: package slug, 2: version updated from, 3: version updated to, 4: list of what was flagged. */
			__( 'Safe Updates flagged %1$s %2$s -> %3$s for review: %4$s. Nothing was rolled back - see Safe Updates > History.', 'dragon-safe-updates' ),
			(string) ( $pkg['slug'] ?? '' ),
			(string) ( $pkg['from'] ?? '' ),
			(string) ( $pkg['to'] ?? '' ),
			implode( wp_get_list_item_separator(), $flags )
		);
	}

	/**
	 * The line for a package that cannot be protected.
	 *
	 * @param string $reason Why; only `single_file_plugin` exists.
	 */
	public static function unprotected( string $reason ): string {
		unset( $reason );

		return __( 'Safe Updates: not protected: single-file plugin. A plugin that is one file with no folder of its own cannot be snapshotted or rolled back. The update itself was not affected.', 'dragon-safe-updates' );
	}

	/**
	 * The verdict one package gets.
	 *
	 * The run-level decision is one verdict for the whole probe set, but the
	 * rows are per package: a package the rollback actually restored is
	 * `rolled_back` (or `rollback_failed` when the site never came back),
	 * while one left in place during a rollback of a sibling is recorded as
	 * flagged rather than passed, since its own state was never re-verified
	 * on its own.
	 *
	 * A package the run only met at `upgrader_process_complete` - our filters
	 * were added after its update started, so it has no snapshot and was not
	 * part of the baseline - is always `untested`, whatever the probe set says
	 * about the site as a whole. The one exception is a package a rollback
	 * did restore: that outcome is real and is never hidden behind `untested`.
	 *
	 * @param array<string,mixed>      $decision    The decision.
	 * @param array<string,mixed>|null $rollback    The rollback result, if any.
	 * @param bool                     $was_rolled  Whether this package was restored.
	 * @param bool                     $adopted     Whether the run first met this package at completion.
	 * @param bool                     $unprotected Whether the package cannot be protected at all (a single-file plugin).
	 * @return string
	 */
	public static function verdict_for( array $decision, ?array $rollback, bool $was_rolled, bool $adopted, bool $unprotected = false ): string {
		// Nothing was snapshotted and nothing can be restored, whatever the
		// probes say; what they say is still on the row.
		if ( $unprotected ) {
			$broken = 'rolled_back_candidate' === ( $decision['verdict'] ?? '' ) && ( null === $rollback || 'restored' !== ( $rollback['outcome'] ?? '' ) );

			return $broken ? 'failed' : 'unprotected';
		}

		// Adoption means "we never tested this one" - unless a rollback
		// actually restored it, in which case what happened to it is the
		// rollback's outcome, not a shrug.
		if ( $adopted && ! $was_rolled ) {
			return 'untested';
		}

		$verdict = (string) ( $decision['verdict'] ?? 'untested' );

		// A rollback that had NOTHING to restore from - no temp backup and no
		// snapshot, for any package - is not a rollback. The documented
		// verdict for a broken update left in place is `failed`, whatever a
		// re-probe said afterwards. One that tried and could not put the
		// files back is still `rollback_failed` below.
		if ( null !== $rollback && array_key_exists( 'attempted', $rollback ) && array() === (array) $rollback['attempted'] ) {
			return 'rolled_back_candidate' === $verdict ? 'failed' : $verdict;
		}

		if ( null === $rollback ) {
			// A hard failure nothing was done about - automatic rollback is
			// off, or there was nothing to roll back from - is `failed`. It
			// used to be filed under `passed_with_flags`, which told the
			// owner of a broken site that the update had passed.
			return 'rolled_back_candidate' === $verdict ? 'failed' : $verdict;
		}

		if ( 'restored' !== ( $rollback['outcome'] ?? '' ) ) {
			return 'rollback_failed';
		}

		return $was_rolled ? 'rolled_back' : 'passed_with_flags';
	}

	/**
	 * Every flag a decision carries, as readable phrases.
	 *
	 * @param array<string,mixed>               $decision The decision.
	 * @param array<string,array<string,mixed>> $results  Post-update probe results, so a flag that
	 *                                                    reads better with its number (`redirected`)
	 *                                                    can name it. Optional.
	 * @return array<int,string>
	 */
	public static function flag_phrases( array $decision, array $results = array() ): array {
		$phrases = array();

		foreach ( (array) ( $decision['hard'] ?? array() ) as $key => $reason ) {
			$phrases[] = Labels::target_phrase( (string) $key, Labels::hard_reason( (string) $reason ) );
		}

		foreach ( (array) ( $decision['flags'] ?? array() ) as $key => $flags ) {
			foreach ( (array) $flags as $flag ) {
				$phrases[] = self::flag_phrase( ltrim( (string) $key, '_' ), (string) $flag, $results );
			}
		}

		return $phrases;
	}

	/**
	 * One target's flag, in words.
	 *
	 * Most flags read fine as their `Labels::soft_flag()` label after the
	 * target name; the ones that do not get a sentence of their own.
	 *
	 * @param string                            $key     Target key, already stripped of its leading underscore.
	 * @param string                            $flag    Flag code from `Verdict::soft_flags()`.
	 * @param array<string,array<string,mixed>> $results Post-update probe results, when the caller has them.
	 * @return string
	 */
	public static function flag_phrase( string $key, string $flag, array $results = array() ): string {
		if ( 'redirected' === $flag ) {
			$status = (int) ( $results[ $key ]['status'] ?? 0 );

			if ( $status > 0 ) {
				return sprintf(
					/* translators: 1: probe target name, e.g. "home", 2: HTTP status code, e.g. 301. */
					__( '%1$s now redirects (%2$d)', 'dragon-safe-updates' ),
					Labels::target_name( $key ),
					$status
				);
			}

			/* translators: %s: probe target name, e.g. "home". */
			return sprintf( __( '%s now redirects', 'dragon-safe-updates' ), Labels::target_name( $key ) );
		}

		if ( 'not_active_during_test' === $flag ) {
			return sprintf(
				/* translators: %s: plugin or theme slug. */
				__( 'tested while %s was deactivated by WordPress; install the Safe Updates loader to test deactivated packages', 'dragon-safe-updates' ),
				$key
			);
		}

		return Labels::target_phrase( $key, Labels::soft_flag( $flag ) );
	}

	/**
	 * The notes that are worth saying out loud, in words: the run-level ones
	 * (`Run::$flags`) and the verdict-adjacent ones a single package's row
	 * carries. Unlike the per-target flags these are facts about the run or
	 * the restore itself, so they carry no target name.
	 *
	 * The ONE place these codes are turned into words. A code with no
	 * sentence of its own falls through to its `Labels::run_flag()` label,
	 * or to the raw code when it has none.
	 *
	 * @param array<int,string>   $flags   Run or package flags.
	 * @param array<string,mixed> $context Optional `baseline_date` (already formatted) for
	 *                                     `cached_baseline`, and `incomplete_steps` (a
	 *                                     readable list) for `restore_incomplete`.
	 * @return array<int,string>
	 */
	public static function run_flag_phrases( array $flags, array $context = array() ): array {
		$phrases = array();
		$date    = trim( (string) ( $context['baseline_date'] ?? '' ) );
		$steps   = trim( (string) ( $context['incomplete_steps'] ?? '' ) );

		foreach ( $flags as $flag ) {
			$flag = (string) $flag;

			if ( 'hold_failed' === $flag ) {
				$phrases[] = __(
					'this version could not be held, so nothing will refuse it next time - hold it by hand from the Safe Updates settings',
					'dragon-safe-updates'
				);

				continue;
			}

			if ( 'restore_incomplete' === $flag ) {
				$phrases[] = '' === $steps
					? __( 'part of the restore did not complete', 'dragon-safe-updates' )
					: sprintf(
						/* translators: %s: list of restore step names, e.g. "tables, options". */
						__( 'part of the restore did not complete (%s)', 'dragon-safe-updates' ),
						$steps
					);

				continue;
			}

			if ( 'symlinks_not_restored' === $flag ) {
				$phrases[] = __(
					'one or more symbolic links in this package could not be recreated; the files themselves were restored',
					'dragon-safe-updates'
				);

				continue;
			}

			if ( 'cached_baseline' === $flag ) {
				$phrases[] = '' === $date
					? __( 'compared with an earlier baseline; confidence reduced', 'dragon-safe-updates' )
					: sprintf(
						/* translators: %s: the date the cached baseline was captured. */
						__( 'compared with a baseline captured on %s; confidence reduced', 'dragon-safe-updates' ),
						$date
					);

				continue;
			}

			// `stale_baseline` is already said by `cached_baseline`'s date.
			if ( 'stale_baseline' === $flag ) {
				continue;
			}

			if ( 'reprobe_stale_opcache' === $flag ) {
				$phrases[] = __(
					'the restored files were verified on disk, but this server may keep running the old code until OPcache revalidates or PHP restarts',
					'dragon-safe-updates'
				);

				continue;
			}

			$phrases[] = Labels::run_flag( $flag );
		}

		return $phrases;
	}

	/**
	 * Append note phrases to a line that is otherwise finished.
	 *
	 * Used for the notes a rollback row carries that its own sentence has no
	 * room for - a hold that would not write, a restore step that failed
	 * while the site still came back. They go on the end as their own
	 * sentence so the line's shape, which several tests and the email both
	 * read, does not change when there are none.
	 *
	 * @param string            $message The finished line.
	 * @param array<int,string> $phrases Note phrases, from `run_flag_phrases()`.
	 * @return string
	 */
	public static function with_notes( string $message, array $phrases ): string {
		$phrases = array_values( array_filter( array_map( 'strval', $phrases ), static fn( string $p ): bool => '' !== trim( $p ) ) );

		if ( array() === $phrases ) {
			return $message;
		}

		return rtrim( $message ) . ' ' . sprintf(
			/* translators: %s: note phrases separated by semicolons, e.g. "part of the restore did not complete (tables)". */
			__( 'Also: %s.', 'dragon-safe-updates' ),
			/* translators: separator between two note phrases in a list. */
			implode( _x( '; ', 'note separator', 'dragon-safe-updates' ), $phrases )
		);
	}

	/**
	 * The hard failures, as one phrase.
	 *
	 * @param array<string,mixed> $decision The decision.
	 * @return string
	 */
	public static function hard_summary( array $decision ): string {
		$parts = array();

		foreach ( (array) ( $decision['hard'] ?? array() ) as $key => $reason ) {
			$parts[] = Labels::target_phrase( (string) $key, Labels::hard_reason( (string) $reason ) );
		}

		return array() === $parts ? __( 'the site failed its post-update check', 'dragon-safe-updates' ) : implode( wp_get_list_item_separator(), $parts );
	}

	/**
	 * What is still wrong after a failed rollback.
	 *
	 * @param array<string,mixed>|null $rollback The rollback result.
	 * @param array<string,mixed>      $decision The decision.
	 * @return string
	 */
	public static function remaining_summary( ?array $rollback, array $decision ): string {
		foreach ( (array) ( $rollback['steps'] ?? array() ) as $step ) {
			if ( is_array( $step ) && 'reprobe' === ( $step['step'] ?? '' ) && empty( $step['ok'] ) ) {
				return (string) $step['detail'];
			}
		}

		return self::hard_summary( $decision );
	}

	/**
	 * A package file path as a reader recognises it: relative to the plugins
	 * or themes directory, with Windows separators normalised. Anything that
	 * is not under either directory is returned as-is.
	 *
	 * @param string $file Absolute or relative file path.
	 * @return string
	 */
	public static function relative_file( string $file ): string {
		$located = Attribution::locate( $file );

		if ( null !== $located && '' !== $located['rest'] ) {
			return $located['rest'];
		}

		return Attribution::normalise( $file );
	}

	/**
	 * `Snapshot kept (1.0.4, 3.2 MB).`, or nothing when no files were kept.
	 *
	 * @param array<string,mixed>      $pkg      The run's package entry.
	 * @param array<string,mixed>|null $snapshot The snapshot row.
	 * @return string
	 */
	private static function snapshot_sentence( array $pkg, ?array $snapshot ): string {
		if ( null === $snapshot || empty( $snapshot['files_retained'] ) ) {
			return '';
		}

		$bytes = (int) ( $snapshot['files_bytes'] ?? 0 );

		if ( $bytes <= 0 ) {
			return '';
		}

		$version = (string) ( $snapshot['version'] ?? ( $pkg['from'] ?? '' ) );

		return sprintf(
			/* translators: 1: version the snapshot holds, 2: size on disk, e.g. "3.2 MB". */
			__( 'Snapshot kept (%1$s, %2$s).', 'dragon-safe-updates' ),
			$version,
			size_format( $bytes, 1 )
		);
	}

	/**
	 * What a rollback line says went wrong: the fatal with its file and line
	 * when the probe caught one, the caller's own reason when it did not, and
	 * a plain fallback when neither is known.
	 *
	 * @param array<string,mixed> $fatal_or_reason Fatal detail or `[ 'reason' => ... ]`.
	 * @return string
	 */
	private static function cause( array $fatal_or_reason ): string {
		// Text only. Core's skins print what they are handed (the Plugins
		// screen renders an update error with `.html()`), and this message
		// came out of whatever code was running on the probed page.
		$message = trim( wp_strip_all_tags( (string) ( $fatal_or_reason['message'] ?? '' ) ) );

		if ( '' !== $message ) {
			$file = trim( wp_strip_all_tags( (string) ( $fatal_or_reason['file'] ?? '' ) ) );
			$line = (int) ( $fatal_or_reason['line'] ?? 0 );

			if ( '' === $file ) {
				/* translators: %s: the fatal error's message. */
				return sprintf( __( 'fatal - %s', 'dragon-safe-updates' ), $message );
			}

			return sprintf(
				/* translators: 1: file the fatal happened in, relative to the plugins or themes directory, 2: line number, 3: the fatal error's message. */
				__( 'fatal in %1$s:%2$d - %3$s', 'dragon-safe-updates' ),
				self::relative_file( $file ),
				$line,
				$message
			);
		}

		$reason = trim( (string) ( $fatal_or_reason['reason'] ?? '' ) );

		return '' !== $reason ? $reason : __( 'the site failed its post-update check', 'dragon-safe-updates' );
	}

	/**
	 * Seconds to one decimal place, as the spec's wording shows them.
	 *
	 * @param float $seconds Elapsed seconds.
	 * @return string
	 */
	private static function seconds( float $seconds ): string {
		return number_format_i18n( max( 0.0, $seconds ), 1 );
	}
}
