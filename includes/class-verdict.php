<?php
/**
 * Pure probe-result verdict rules: hard failures, soft flags, overall decision.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the probe results the engine (Task 11) collected - `Prober::run()`,
 * shaped by `Probe_Result::parse()` - into a verdict. Entirely pure: no
 * `$wpdb`, no WordPress function calls, no globals - every input is a plain
 * array the caller already has in hand, so this is unit-testable with
 * hand-built fixtures alone.
 *
 * `is_hard()` and `soft_flags()` each look at one target's result (and its
 * pre-update baseline, when known) in isolation; `decide()` folds every
 * target's verdict into the one answer the engine acts on.
 *
 * Two of those inputs are separate on purpose (spec 1.7, revised 2026-09-20):
 *
 * - `is_broken()` answers "did this response prove the site is broken?" from
 *   the response alone - a fatal, a 5xx, or no usable answer at all. It is
 *   what stops a probe run early and what judges a rollback's re-probe, and
 *   it never consults a baseline, because a rollback has nothing trustworthy
 *   to compare against.
 * - `is_hard()` answers the stricter question "did THIS update break the
 *   site?", and the status-versus-baseline half of that answer (`home_not_ok`,
 *   `login_form_missing`, `no_response`) is only allowed when the baseline is
 *   TRUSTED - taken in this run, or cached with a fingerprint that still
 *   matches the site. An untrusted baseline can still exonerate a target
 *   ("already broken before the update"), because that can only ever make a
 *   rollback less likely, never more.
 *
 * A 3xx is never a hard failure. A response whose scrape marker says `ok`
 * proves PHP booted and finished without a fatal, so a redirect is a routing
 * change: reported as the soft flag `redirected`, never rolled back.
 */
class Verdict {

	/**
	 * Every value the `dsu_updates.verdict` column can hold, in the order the
	 * screens list them. The ONE enumeration: History's filter, the JS pill
	 * labels, the CLI, the abilities schema and the docs all follow it.
	 *
	 * `failed` (spec 1.7, amended 2026-09-21): the update broke the site and
	 * nothing was rolled back - automatic rollback is off, or there was
	 * nothing to roll back from. `unprotected`: a package that can be neither
	 * snapshotted nor rolled back (a single-file plugin).
	 *
	 * @var array<int,string>
	 */
	public const RECORDED = array( 'passed', 'passed_with_flags', 'rolled_back', 'rollback_failed', 'failed', 'unprotected', 'untested', 'held' );

	/**
	 * The verdicts that mean "this update broke the site": a CLI run exits 1
	 * on any of them.
	 *
	 * @var array<int,string>
	 */
	public const BROKEN = array( 'rolled_back', 'rollback_failed', 'failed' );

	/**
	 * Every verdict `decide()` can return, which is not the same list as
	 * `RECORDED`: `rolled_back_candidate` is a decision the engine turns
	 * into `rolled_back`, `rollback_failed` or `failed` once it has acted.
	 * A `dragonsafeupdates_verdict` filter must answer with one of these.
	 *
	 * @var array<int,string>
	 */
	public const DECISIONS = array( 'passed', 'passed_with_flags', 'untested', 'rolled_back_candidate' );

	/**
	 * Risk levels `decide()` treats as high enough on their own to demote a
	 * clean probe run to `passed_with_flags`.
	 *
	 * @var array<int,string>
	 */
	private const FLAGGED_RISK_LEVELS = array( 'medium', 'high' );

	/**
	 * Message shapes a fatal caused by code that is missing entirely, not
	 * merely broken - core's `Cannot redeclare` case included, since it
	 * points at a name collision between two packages just as reliably as an
	 * undefined symbol does. Shared with `Attribution::attribute()`.
	 */
	public const DEPENDENT_FATAL_PATTERN = '/Call to undefined (function|method)|Class ["\']?[\w\\\\]+["\']? not found|Interface ["\']?[\w\\\\]+["\']? not found|Cannot redeclare/i';

	/**
	 * Whether a single probe result is a hard failure, and which reason.
	 *
	 * A result marked `maintenance` or `inconclusive` is never hard - it did
	 * not prove anything either way. Reasons are checked in a fixed
	 * precedence (`fatal` > `server_error` > `no_response` >
	 * `login_form_missing` > `admin_not_ok` > `home_not_ok`); the first that
	 * matches wins.
	 *
	 * When the baseline (this same target's pre-update result) would itself
	 * report the same reason from `is_hard( $baseline, null )`, the failure
	 * pre-dates this update - not caused by it - so this returns `null`
	 * rather than blaming the update. The caller (`decide()`) reports that
	 * case as `already_broken` instead.
	 *
	 * @param array<string,mixed>      $result           A `Probe_Result::parse()` result.
	 * @param array<string,mixed>|null $baseline         The same target's pre-update result, if known.
	 * @param bool                     $baseline_trusted Whether the baseline describes this same site state.
	 * @return string|null Reason code, or null when not a hard failure.
	 */
	public static function is_hard( array $result, ?array $baseline, bool $baseline_trusted = true ): ?string {
		$reason = self::reason_for( $result, $baseline, $baseline_trusted );

		if ( null === $reason ) {
			return null;
		}

		// The baseline is read RAW here, trusted or not: a reading that says
		// this target was already failing can only ever call a rollback off,
		// so it needs no trust to be acted on.
		if ( is_array( $baseline ) && self::is_hard( $baseline, null ) === $reason ) {
			return null;
		}

		return $reason;
	}

	/**
	 * Whether a single probe result proves the site is BROKEN, and how,
	 * judged on the response alone.
	 *
	 * The three reasons here are the ones that need no comparison: PHP
	 * fataled, the server answered 5xx outside maintenance, or nothing usable
	 * came back at all. `Prober::run( [ 'stop_on' => 'broken' ] )` stops on
	 * them, and `Rollback::hard_failures()`/`Manual_Rollback` judge a
	 * restore's re-probe on them - a restored site that redirects, 404s or
	 * merely answers differently from some earlier reading has still been
	 * restored.
	 *
	 * Deliberately asymmetric with `reason_for()`'s `no_response`, which does
	 * require a trusted baseline: stopping a probe run early and refusing to
	 * call a rollback finished are both allowed to be conservative; blaming
	 * an update for a failure is not.
	 *
	 * @param array<string,mixed> $result A `Probe_Result::parse()` result.
	 * @return string|null `fatal`, `server_error`, `no_response`, or null.
	 */
	public static function is_broken( array $result ): ?string {
		// Only a result that actually made a request can say anything: a
		// `skipped` entry, or one a run wrote for a URL it refused to probe
		// at all, has no `scrape` key and proves nothing either way.
		if ( ! array_key_exists( 'scrape', $result ) || ! empty( $result['maintenance'] ) ) {
			return null;
		}

		$transport_error = null !== ( $result['error'] ?? null );
		$missing_no_code = 'missing' === $result['scrape'] && 0 === (int) ( $result['status'] ?? 0 );

		/*
		 * Checked BEFORE `inconclusive`, deliberately. `Probe_Result::parse()`
		 * marks a missing-marker reading inconclusive whenever there is no
		 * `WP_Error`, which includes the case where there was no HTTP response
		 * at all (status 0) - and no response is not "couldn't tell", it is
		 * the site not answering. A 200 with missing markers is the one that
		 * genuinely proves nothing (a page cache answered instead of PHP) and
		 * stays inconclusive below.
		 */
		if ( $transport_error || $missing_no_code ) {
			return 'no_response';
		}

		if ( ! empty( $result['inconclusive'] ) ) {
			return null;
		}

		if ( 'fatal' === $result['scrape'] ) {
			return 'fatal';
		}

		return (int) ( $result['status'] ?? 0 ) >= 500 ? 'server_error' : null;
	}

	/**
	 * Soft flags a result deserves attention for, without being a hard
	 * failure. `status_changed` and `expect_failed` are suppressed on a
	 * target `is_hard()` already reasons about, so a hard failure is not
	 * also double-reported as a soft flag for the same underlying fact.
	 *
	 * A 3xx gets `redirected` instead of `status_changed`, and never
	 * `expect_failed` or `size_delta`: a redirect's body is legitimately a
	 * stub, so no expectation can match it and its size carries no signal -
	 * reporting either would be the same one fact, twice.
	 *
	 * @param array<string,mixed>      $result           A `Probe_Result::parse()` result.
	 * @param array<string,mixed>|null $baseline         The same target's pre-update result, if known.
	 * @param bool                     $baseline_trusted Whether the baseline describes this same site state.
	 * @return string[]
	 */
	public static function soft_flags( array $result, ?array $baseline, bool $baseline_trusted = true ): array {
		// A target that was never requested (skipped for budget, or refused
		// as not a URL on this site) has no status, size or time to compare.
		if ( ! array_key_exists( 'scrape', $result ) ) {
			return array_key_exists( 'skipped', $result ) ? array( 'skipped' ) : array();
		}

		$baseline = is_array( $baseline ) ? $baseline : null;
		$is_hard  = null !== self::is_hard( $result, $baseline, $baseline_trusted );
		$flags    = array();

		$status      = (int) ( $result['status'] ?? 0 );
		$is_redirect = $status >= 300 && $status < 400;

		if ( $is_redirect ) {
			if ( null === $baseline || (int) ( $baseline['status'] ?? 0 ) !== $status ) {
				$flags[] = 'redirected';
			}
		} elseif ( ! $is_hard && null !== $baseline && (int) ( $baseline['status'] ?? 0 ) !== $status ) {
			$flags[] = 'status_changed';
		}

		$baseline_bytes = null !== $baseline ? (int) ( $baseline['bytes'] ?? 0 ) : 0;

		// A 3xx body is a stub, so its size says nothing about the site: left
		// in, `size_delta` would fire on every single redirect and report the
		// same one fact twice (`redirected, size delta`).
		if ( ! $is_redirect && $baseline_bytes > 0 ) {
			$bytes = (int) ( $result['bytes'] ?? 0 );
			$delta = abs( $bytes - $baseline_bytes ) / $baseline_bytes;

			if ( $delta > 0.4 ) {
				$flags[] = 'size_delta';
			}
		}

		if ( null !== $baseline ) {
			$ms          = (float) ( $result['ms'] ?? 0.0 );
			$baseline_ms = (float) ( $baseline['ms'] ?? 0.0 );

			if ( $ms > ( 3 * $baseline_ms ) && ( $ms - $baseline_ms ) > 1000 ) {
				$flags[] = 'slower';
			}
		}

		if ( ! empty( $result['inconclusive'] ) ) {
			$flags[] = 'inconclusive';
		}

		if ( ! $is_hard && ! $is_redirect && false === ( $result['expect_ok'] ?? true ) ) {
			$flags[] = 'expect_failed';
		}

		if ( array_key_exists( 'skipped', $result ) ) {
			$flags[] = 'skipped';
		}

		return $flags;
	}

	/**
	 * Fold every target's per-result verdict into the one decision the
	 * engine acts on.
	 *
	 * `$extra`:
	 * - `options_changed` (int): count of restorable option diffs, from `Options_Diff`.
	 * - `tables_changed` (int): count of tables a package's update touched.
	 * - `risk_max` (string): highest package risk level probed this run - `none`, `low`, `medium` or `high`.
	 * - `confidence` (string): `full` or `reduced`; echoed straight through. Defaults to `full`.
	 * - `probe_capability` (bool): whether probing was even possible this run. Defaults to `true`.
	 * - `baseline_trusted` (bool): whether `$baseline_results` describes this same site state
	 *   (spec 1.7). Defaults to `true`. When false, every status-versus-baseline reason is
	 *   demoted to a soft flag and cannot produce `rolled_back_candidate`; `fatal`,
	 *   `server_error` and `admin_not_ok` still can.
	 * - `baseline_source` (string): `in_run`, `cache`, `cache_mismatch` or `none`; echoed
	 *   straight through so the row and the Pro seam can say what was compared against.
	 * - `not_active` (string[]): slugs that were active before the update, were deactivated by
	 *   WordPress while it ran, and could not be forced back on for the probe (spec 1.6). Each
	 *   gets the soft flag `not_active_during_test` under the pseudo-key `_{slug}`, and their
	 *   presence alone is enough to demote a clean run to `passed_with_flags`: the probe set
	 *   measured a site that package was not part of.
	 *
	 * @param array<string,array<string,mixed>> $baseline_results Pre-update results, keyed by target key.
	 * @param array<string,array<string,mixed>>  $results          Post-update results, keyed by target key.
	 * @param array<string,mixed>                $extra            See above.
	 * @return array{verdict:string,hard:array<string,string>,flags:array<string,string[]>,already_broken:array<string,string>,confidence:string,baseline_source:string,baseline_trusted:bool}
	 */
	public static function decide( array $baseline_results, array $results, array $extra = array() ): array {
		$probe_capability = ! array_key_exists( 'probe_capability', $extra ) || (bool) $extra['probe_capability'];
		$confidence       = (string) ( $extra['confidence'] ?? 'full' );
		$trusted          = ! array_key_exists( 'baseline_trusted', $extra ) || (bool) $extra['baseline_trusted'];
		$source           = (string) ( $extra['baseline_source'] ?? ( array() === $baseline_results ? 'none' : 'in_run' ) );

		$hard           = array();
		$already_broken = array();
		$unverified     = array();
		$flags          = array();
		$all_untested   = true;

		foreach ( $results as $key => $result ) {
			if ( ! is_array( $result ) ) {
				continue;
			}

			$key      = (string) $key;
			$baseline = is_array( $baseline_results[ $key ] ?? null ) ? $baseline_results[ $key ] : null;

			if ( empty( $result['inconclusive'] ) && empty( $result['skipped'] ) ) {
				$all_untested = false;
			}

			$hard_reason = self::is_hard( $result, $baseline, $trusted );

			if ( null !== $hard_reason ) {
				$hard[ $key ] = $hard_reason;
			} else {
				// "Already broken before the update": this target is failing
				// the same way it was failing in the baseline, so the update
				// did not cause it. Read from the shapes rather than from
				// `reason_for()` so it is reported for a target that is
				// failing in a way a baseline could never license - an admin
				// screen that answers 403 both before and after, say.
				$shape = self::shape_reason( $result );

				if ( null !== $shape && is_array( $baseline ) && self::shape_reason( $baseline ) === $shape ) {
					$already_broken[ $key ] = $shape;
				} elseif ( null !== $shape ) {
					// Failing, and nothing trusted says it was fine before:
					// not this update's fault as far as anyone can prove, but
					// never a clean pass either.
					$unverified[ $key ] = true;
				}
			}

			$soft = self::soft_flags( $result, $baseline, $trusted );

			if ( isset( $unverified[ $key ] ) ) {
				$soft[] = 'unverified_failure';
			}

			if ( array() !== $soft ) {
				$flags[ $key ] = $soft;
			}
		}

		if ( ! $probe_capability || $all_untested ) {
			return array(
				'verdict'          => 'untested',
				'hard'             => $hard,
				'flags'            => $flags,
				'already_broken'   => $already_broken,
				'confidence'       => $confidence,
				'baseline_source'  => $source,
				'baseline_trusted' => $trusted,
			);
		}

		if ( array() !== $hard ) {
			return array(
				'verdict'          => 'rolled_back_candidate',
				'hard'             => $hard,
				'flags'            => $flags,
				'already_broken'   => $already_broken,
				'confidence'       => $confidence,
				'baseline_source'  => $source,
				'baseline_trusted' => $trusted,
			);
		}

		$options_changed = (int) ( $extra['options_changed'] ?? 0 );
		$tables_changed  = (int) ( $extra['tables_changed'] ?? 0 );
		$risk_max        = (string) ( $extra['risk_max'] ?? 'none' );
		$not_active      = array_values( array_filter( array_map( 'strval', (array) ( $extra['not_active'] ?? array() ) ) ) );

		$needs_flagging = array() !== $flags
			|| array() !== $not_active
			|| $options_changed > 0
			|| $tables_changed > 0
			|| in_array( $risk_max, self::FLAGGED_RISK_LEVELS, true );

		if ( ! $needs_flagging ) {
			return array(
				'verdict'          => 'passed',
				'hard'             => $hard,
				'flags'            => $flags,
				'already_broken'   => $already_broken,
				'confidence'       => $confidence,
				'baseline_source'  => $source,
				'baseline_trusted' => $trusted,
			);
		}

		foreach ( $not_active as $slug ) {
			$flags[ '_' . $slug ] = array( 'not_active_during_test' );
		}

		if ( $options_changed > 0 ) {
			$flags['_options'] = array( 'options_changed' );
		}

		if ( $tables_changed > 0 ) {
			$flags['_tables'] = array( 'tables_changed' );
		}

		if ( in_array( $risk_max, self::FLAGGED_RISK_LEVELS, true ) ) {
			$flags['_risk'] = array( 'risk_' . $risk_max );
		}

		return array(
			'verdict'          => 'passed_with_flags',
			'hard'             => $hard,
			'flags'            => $flags,
			'already_broken'   => $already_broken,
			'confidence'       => $confidence,
			'baseline_source'  => $source,
			'baseline_trusted' => $trusted,
		);
	}

	/**
	 * The failure a result's own shape points to, with no baseline of any
	 * kind consulted: the three breakage reasons, plus the three that compare
	 * a key against what that key is supposed to answer.
	 *
	 * This is what `decide()` reports as `already_broken` when the baseline
	 * shows the very same shape, and what `reason_for()` narrows down to the
	 * reasons a TRUSTED baseline actually licenses.
	 *
	 * A 3xx is never a failure here: a `scrape = ok` response proves PHP
	 * booted and finished, so a redirect is a routing change.
	 *
	 * @param array<string,mixed> $result A `Probe_Result::parse()` result.
	 */
	private static function shape_reason( array $result ): ?string {
		if ( ! empty( $result['maintenance'] ) ) {
			return null;
		}

		$broken = self::is_broken( $result );

		if ( null !== $broken ) {
			return $broken;
		}

		// Past breakage, a reading that could not tell (a cached 200 with no
		// markers) is the absence of an answer, not a failing one.
		if ( ! empty( $result['inconclusive'] ) ) {
			return null;
		}

		$key    = (string) ( $result['key'] ?? '' );
		$status = (int) ( $result['status'] ?? 0 );

		if ( 'login' === $key && 200 === $status && false === ( $result['expect_ok'] ?? true ) ) {
			return 'login_form_missing';
		}

		if ( 'admin' === $key && $status >= 400 ) {
			return 'admin_not_ok';
		}

		if ( 'home' === $key && $status >= 400 ) {
			return 'home_not_ok';
		}

		return null;
	}

	/**
	 * The hard-failure reason a result points to, given what the baseline is
	 * allowed to prove, and with no baseline-already-broken suppression.
	 * `is_hard()` applies that suppression on top.
	 *
	 * `fatal` and `server_error` stand on their own. Every other reason needs
	 * a TRUSTED baseline showing that this same target was fine before the
	 * update (spec 1.7, revised 2026-09-20) - `admin_not_ok` included, since a
	 * first-ever bulk run has no baseline at all, and a site whose admin probe
	 * always answers 403 (a security plugin, an IP allowlist) must not roll
	 * back its first update over its own normal state. A PHP fatal in
	 * wp-admin still surfaces as `fatal` or a 5xx, neither of which needs a
	 * baseline.
	 *
	 * An untrusted baseline counts as no baseline here, so those reasons
	 * simply do not fire and `soft_flags()` reports the same facts as
	 * `status_changed` / `expect_failed` - the demotion spec 1.7 asks for,
	 * with no second code path.
	 *
	 * @param array<string,mixed>      $result           A `Probe_Result::parse()` result.
	 * @param array<string,mixed>|null $baseline         The same target's pre-update result, if known.
	 * @param bool                     $baseline_trusted Whether the baseline describes this same site state.
	 */
	private static function reason_for( array $result, ?array $baseline, bool $baseline_trusted = true ): ?string {
		$shape = self::shape_reason( $result );

		// A 5xx WordPress itself finished rendering (the markers are there)
		// stands on its own, as a fatal does. One with no markers is the web
		// server answering for a PHP that never did, which is the same
		// evidence as no answer at all and is held to the same rule below.
		$proven = 'server_error' === $shape && 'missing' !== ( $result['scrape'] ?? null );

		if ( null === $shape || 'fatal' === $shape || $proven ) {
			return $shape;
		}

		$trusted = ( $baseline_trusted && is_array( $baseline ) ) ? $baseline : null;

		if ( null === $trusted ) {
			return null;
		}

		if ( 'no_response' === $shape || 'server_error' === $shape ) {
			return 'ok' === ( $trusted['scrape'] ?? null ) ? $shape : null;
		}

		if ( 'login_form_missing' === $shape ) {
			return true === ( $trusted['expect_ok'] ?? false ) ? $shape : null;
		}

		/*
		 * `admin_not_ok` / `home_not_ok`: the baseline has to show the target
		 * answering. `< 400` and not 0 - a baseline that timed out or never
		 * answered is no proof the page was fine before this update.
		 */
		$baseline_status = (int) ( $trusted['status'] ?? 0 );

		return ( $baseline_status >= 200 && $baseline_status < 400 ) ? $shape : null;
	}
}
