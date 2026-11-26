<?php
/**
 * Defensive bridges to sibling Dragon plugins: no hard dependency on any of
 * them.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bridges class.
 *
 * Every method here runs only behind a `class_exists()` guard and never
 * throws - a sibling plugin being inactive (or absent) must never change
 * this plugin's own behaviour. Pattern copied from
 * `dragon-checkout-guard/includes/class-activity-log.php`; event codes
 * registered through `dragonactivitylog_register_event`, same as
 * `dragon-activity-log-pro/includes/class-wc-events.php`.
 *
 * The three class names this bridges to are kept as overridable static
 * properties rather than literals baked into the method bodies, purely so
 * `BridgesTest` can substitute a fake "sibling plugin" class without ever
 * defining a class under the real `\DragonActivityLog\Plugin`/
 * `\DragonSpeedDoctor\Plugin` names (which, once declared anywhere in a test
 * run, would stay defined for the rest of the process and defeat the
 * "absent" test cases). Production code never touches them.
 */
class Bridges {

	/**
	 * Activity Log's plugin class, or a test double.
	 *
	 * @var string
	 */
	public static string $activity_log_class = '\\DragonActivityLog\\Plugin';

	/**
	 * The action name Compliance's evidence log would listen on, or a test
	 * double's action name.
	 *
	 * @var string
	 */
	public static string $compliance_evidence_hook = 'dragoncompliance_record_evidence';

	/**
	 * Speed Doctor's plugin class, or a test double.
	 *
	 * @var string
	 */
	public static string $speed_doctor_class = '\\DragonSpeedDoctor\\Plugin';

	/**
	 * Severity (Activity Log's 1 info / 2 notice / 3 warning / 4 critical
	 * scale) for each event code this bridge can emit.
	 *
	 * @var array<string,int>
	 */
	private const SEVERITY = array(
		'dragonsafeupdates_update_passed'      => 1,
		'dragonsafeupdates_update_flagged'     => 3,
		'dragonsafeupdates_update_rolled_back' => 3,
		'dragonsafeupdates_update_failed'      => 3,
		'dragonsafeupdates_rollback_failed'    => 4,
		'dragonsafeupdates_manual_rollback'    => 3,
		'dragonsafeupdates_update_held'        => 3,
		'dragonsafeupdates_snapshot_pruned'    => 1,
	);

	/**
	 * Wire every bridge. Safe to call unconditionally - each hook's own
	 * handler is what checks whether the sibling plugin is actually present.
	 */
	public static function register(): void {
		add_filter( 'dragonactivitylog_register_event', array( __CLASS__, 'register_events' ) );

		add_action( 'dragonsafeupdates_update_recorded', array( __CLASS__, 'on_update_recorded' ), 10, 3 );
		add_action( 'dragonsafeupdates_rollback_performed', array( __CLASS__, 'on_rollback_performed' ), 10, 3 );
		add_action( 'dragonsafeupdates_rollback_failed', array( __CLASS__, 'on_rollback_failed' ), 10, 3 );
		add_action( 'dragonsafeupdates_snapshot_pruned', array( __CLASS__, 'on_snapshot_pruned' ), 10, 2 );
	}

	/**
	 * Register this plugin's event codes with Activity Log's registry.
	 *
	 * @param array<string,array{0:string,1:int,2:string}> $events Existing registry.
	 * @return array<string,array{0:string,1:int,2:string}>
	 */
	public static function register_events( array $events ): array {
		$events['dragonsafeupdates_update_passed']      = array( __( 'Safe update passed', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_update_passed'], 'plugin' );
		$events['dragonsafeupdates_update_flagged']     = array( __( 'Safe update passed with flags', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_update_flagged'], 'plugin' );
		$events['dragonsafeupdates_update_rolled_back'] = array( __( 'Update automatically rolled back', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_update_rolled_back'], 'plugin' );
		$events['dragonsafeupdates_update_failed']      = array( __( 'Update broke the site and was not rolled back', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_update_failed'], 'plugin' );
		$events['dragonsafeupdates_rollback_failed']    = array( __( 'Rollback failed to recover the site', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_rollback_failed'], 'plugin' );
		$events['dragonsafeupdates_manual_rollback']    = array( __( 'Manual rollback performed', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_manual_rollback'], 'plugin' );
		$events['dragonsafeupdates_update_held']        = array( __( 'Update held back', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_update_held'], 'plugin' );
		$events['dragonsafeupdates_snapshot_pruned']    = array( __( 'Snapshot pruned by retention', 'dragon-safe-updates' ), self::SEVERITY['dragonsafeupdates_snapshot_pruned'], 'plugin' );

		return $events;
	}

	/**
	 * `dragonsafeupdates_update_recorded`: log the codes that map cleanly
	 * off one row alone (`passed`/`flagged`/`held`, and any row whose
	 * `path` is `rollback` - `manual_rollback`, regardless of verdict).
	 * `rolled_back`/`rollback_failed` on a non-manual path are left to
	 * `on_rollback_performed()`/`on_rollback_failed()` below, which carry
	 * the restore steps this hook does not have.
	 *
	 * @param int                  $id  The new row's id.
	 * @param array<string,mixed>  $row The row as written.
	 * @param mixed                $run The engine's `Run` context, or null for a manual rollback.
	 */
	public static function on_update_recorded( int $id, array $row, $run = null ): void {
		unset( $run );

		$code = self::event_code_for( $row );

		if ( null === $code ) {
			return;
		}

		self::activity_log( $code, array( 'id' => $id ) + $row );
		self::compliance_evidence( $row );
	}

	/**
	 * `dragonsafeupdates_rollback_performed`: an automatic rollback during a
	 * normal update. Skipped when `path` is already `rollback` - that row
	 * was reported as `manual_rollback` by `on_update_recorded()` instead,
	 * so this never double-logs the WordPress.org "reinstall" path (which
	 * runs through the same engine and can itself trigger a rollback).
	 *
	 * @param int                             $id    The row's id.
	 * @param array<string,mixed>             $row   The row as written.
	 * @param array<int,array<string,mixed>>  $steps Every restore step, in order.
	 */
	public static function on_rollback_performed( int $id, array $row, array $steps ): void {
		if ( 'rollback' === (string) ( $row['path'] ?? '' ) ) {
			return;
		}

		self::activity_log(
			'dragonsafeupdates_update_rolled_back',
			array(
				'id'    => $id,
				'steps' => $steps,
			) + $row
		);
		self::compliance_evidence( $row );
	}

	/**
	 * `dragonsafeupdates_rollback_failed`: same guard as above.
	 *
	 * @param int                             $id    The row's id.
	 * @param array<string,mixed>             $row   The row as written.
	 * @param array<int,array<string,mixed>>  $steps Every restore step, in order.
	 */
	public static function on_rollback_failed( int $id, array $row, array $steps ): void {
		if ( 'rollback' === (string) ( $row['path'] ?? '' ) ) {
			return;
		}

		self::activity_log(
			'dragonsafeupdates_rollback_failed',
			array(
				'id'    => $id,
				'steps' => $steps,
			) + $row
		);
		self::compliance_evidence( $row );
	}

	/**
	 * `dragonsafeupdates_snapshot_pruned` (fired by `Plugin::prune_snapshots()`).
	 *
	 * @param int                       $id  The pruned snapshot's id.
	 * @param array<string,mixed>|null $row The snapshot row as it was before deletion, if known.
	 */
	public static function on_snapshot_pruned( int $id, ?array $row ): void {
		self::activity_log( 'dragonsafeupdates_snapshot_pruned', array( 'id' => $id ) + (array) $row );
	}

	/**
	 * The event code a `dsu_updates` row maps to, or null when this bridge
	 * does not report that row on its own (untested, or an automatic
	 * rollback verdict better reported with its restore steps - see the
	 * `on_update_recorded()` docblock).
	 *
	 * PURE: no WordPress calls, so the whole mapping is unit-testable
	 * without a sibling plugin or a database.
	 *
	 * @param array<string,mixed> $row A `dsu_updates` row.
	 * @return string|null
	 */
	public static function event_code_for( array $row ): ?string {
		if ( 'rollback' === (string) ( $row['path'] ?? '' ) ) {
			return 'dragonsafeupdates_manual_rollback';
		}

		switch ( (string) ( $row['verdict'] ?? '' ) ) {
			case 'passed':
				return 'dragonsafeupdates_update_passed';
			case 'passed_with_flags':
				return 'dragonsafeupdates_update_flagged';
			case 'held':
				return 'dragonsafeupdates_update_held';
			case 'failed':
				return 'dragonsafeupdates_update_failed';
			default:
				return null;
		}
	}

	/**
	 * Record an activity event, silently doing nothing if Activity Log is
	 * absent.
	 *
	 * @param string               $code Event code (see `register_events()`).
	 * @param array<string,mixed>  $data Context. Recognised keys: `id`, `type`, `slug`,
	 *                                   `from_version`, `to_version`; anything else is
	 *                                   stored as `context` verbatim.
	 */
	public static function activity_log( string $code, array $data = array() ): void {
		$class = self::$activity_log_class;

		if ( ! class_exists( $class ) || ! method_exists( $class, 'get_instance' ) ) {
			return; // Dragon Safe Updates works fully; there is just no audit row.
		}

		// Guarded as a whole. This runs inside the engine's own recording
		// step, and a sibling of another version (or one that has not
		// booted) must cost an audit row, never the rollback email that
		// comes after it.
		try {
			$instance = $class::get_instance();

			if ( ! is_object( $instance ) || ! method_exists( $instance, 'logger' ) ) {
				return;
			}

			$logger = $instance->logger();

			if ( ! is_object( $logger ) || ! method_exists( $logger, 'record' ) ) {
				return;
			}

			$type = (string) ( $data['type'] ?? 'plugin' );

			$logger->record(
				array(
					'event_code'  => $code,
					'object_type' => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin',
					'object_id'   => (int) ( $data['id'] ?? 0 ),
					'object_name' => (string) ( $data['slug'] ?? '' ),
					'severity'    => self::SEVERITY[ $code ] ?? 1,
					'message'     => self::message( $code, $data ),
					'context'     => $data,
				)
			);
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The update itself is unaffected; the missing audit row belongs in the log.
			error_log( 'Dragon Safe Updates: the Activity Log bridge failed: ' . $throwable->getMessage() );
		}
	}

	/**
	 * A short human message for an event.
	 *
	 * @param string               $code Event code.
	 * @param array<string,mixed>  $data Context: slug, from_version, to_version.
	 * @return string
	 */
	private static function message( string $code, array $data ): string {
		$slug  = (string) ( $data['slug'] ?? '' );
		$from  = (string) ( $data['from_version'] ?? '' );
		$to    = (string) ( $data['to_version'] ?? '' );
		$label = self::label_for( $code );

		if ( '' === $slug ) {
			return $label;
		}

		return '' !== $to
			? sprintf(
				/* translators: 1: event name, e.g. "Update rolled back", 2: plugin or theme slug, 3: old version, 4: new version. */
				__( '%1$s: %2$s %3$s -> %4$s', 'dragon-safe-updates' ),
				$label,
				$slug,
				$from,
				$to
			)
			: sprintf(
				/* translators: 1: event name, e.g. "Update rolled back", 2: plugin or theme slug. */
				_x( '%1$s: %2$s', 'activity log event and package', 'dragon-safe-updates' ),
				$label,
				$slug
			);
	}

	/**
	 * An event code's registered label.
	 *
	 * @param string $code Event code.
	 * @return string
	 */
	private static function label_for( string $code ): string {
		$events = self::register_events( array() );

		return (string) ( $events[ $code ][0] ?? $code );
	}

	/**
	 * Feed one recorded update into Dragon Compliance's evidence log, only
	 * when something is actually listening.
	 *
	 * Dragon Compliance (checked at `includes/class-evidence.php`,
	 * 2026-09-20) has no public "record evidence from another plugin" hook
	 * or method today - `Evidence::record()` is a plain instance method with
	 * no accessor exposed by `Plugin`, and the only action it fires is
	 * `dragoncompliance_evidence_recorded`, which runs AFTER a row is
	 * written, not before one. This keeps the guarded action call the brief
	 * asked for as a forward-compatible seam: it is a no-op today
	 * (`has_action()` is always false against a stock Dragon Compliance
	 * install) and starts working the moment Compliance adds a listener for
	 * it, with no further change needed here.
	 *
	 * @param array<string,mixed> $update_row A `dsu_updates` row.
	 */
	public static function compliance_evidence( array $update_row ): void {
		if ( ! has_action( self::$compliance_evidence_hook ) ) {
			return;
		}

		do_action(
			self::$compliance_evidence_hook,
			'patch_management',
			array(
				'type'         => (string) ( $update_row['type'] ?? '' ),
				'slug'         => (string) ( $update_row['slug'] ?? '' ),
				'from_version' => (string) ( $update_row['from_version'] ?? '' ),
				'to_version'   => (string) ( $update_row['to_version'] ?? '' ),
				'verdict'      => (string) ( $update_row['verdict'] ?? '' ),
				'path'         => (string) ( $update_row['path'] ?? '' ),
				'created_at'   => (string) ( $update_row['created_at'] ?? '' ),
			)
		);
	}

	/**
	 * Dragon Speed Doctor's admin results page, when that plugin is active.
	 *
	 * Speed Doctor's scan is site-wide (leave-one-out loopback profiling),
	 * not per-package, so there is no deep link to a single plugin/theme
	 * today; `$slug` is accepted for interface stability and in case a
	 * future Speed Doctor version adds one.
	 *
	 * @param string $slug Plugin or theme slug (currently unused).
	 * @return string|null
	 */
	public static function speed_doctor_url( string $slug ): ?string {
		unset( $slug );

		if ( ! class_exists( self::$speed_doctor_class ) ) {
			return null;
		}

		// Matches `\DragonSpeedDoctor\Admin::SLUG` ('dragon-speed-doctor'),
		// registered via `add_management_page()` (Tools menu).
		return admin_url( 'tools.php?page=dragon-speed-doctor&tab=results' );
	}
}
