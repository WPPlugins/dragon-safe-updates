<?php
/**
 * Pure formatting helpers for `CLI`, kept separate so they are unit-testable
 * without a WP-CLI runtime.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CLI_Format class.
 *
 * Entirely pure: no `$wpdb`, no WordPress function calls beyond none at all
 * here - every input is a plain array the caller already has in hand (a
 * `dsu_updates` row, or a list of them).
 */
class CLI_Format {

	/**
	 * One line for `wp dragon-safe-updates update`'s progress output:
	 * `slug from -> to VERDICT (probes n/n, 2.1s)`.
	 *
	 * @param array<string,mixed> $row A `dsu_updates` row (`Updates_Store::get()`
	 *                                 shape), or the queue tick's own `result`
	 *                                 array when no row could be read back.
	 * @return string
	 */
	public static function update_line( array $row ): string {
		$slug    = (string) ( $row['slug'] ?? '' );
		$from    = (string) ( $row['from_version'] ?? $row['from'] ?? '' );
		$to      = (string) ( $row['to_version'] ?? $row['to'] ?? '' );
		$verdict = (string) ( $row['verdict'] ?? 'unknown' );
		$probes  = (array) ( $row['probes'] ?? array() );
		$results = (array) ( $probes['results'] ?? array() );
		$hard    = (array) ( $probes['hard'] ?? array() );
		$total   = count( $results );
		$passed  = max( 0, $total - count( $hard ) );

		return sprintf(
			'%s %s -> %s %s (probes %d/%d, %ss)',
			$slug,
			$from,
			$to,
			strtoupper( $verdict ),
			$passed,
			$total,
			self::format_seconds( self::elapsed_seconds( $row ) )
		);
	}

	/**
	 * Whether a result or row means the update broke the site, so the
	 * command that ran it must exit non-zero.
	 *
	 * @param array<string,mixed> $row A result or `dsu_updates` row.
	 */
	public static function is_broken( array $row ): bool {
		return in_array( (string) ( $row['verdict'] ?? '' ), Verdict::BROKEN, true );
	}

	/**
	 * `dsu_updates` rows, flattened to the scalar field set `history`/`export`
	 * render (table, JSON, or CSV via `Csv::neutralise()` at output time).
	 *
	 * @param array<int,array<string,mixed>> $rows `Updates_Store::query()`/`recent()` rows.
	 * @return array<int,array<string,string>>
	 */
	public static function history_rows( array $rows ): array {
		$out = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$out[] = array(
				'id'           => (string) ( $row['id'] ?? '' ),
				'type'         => (string) ( $row['type'] ?? '' ),
				'slug'         => (string) ( $row['slug'] ?? '' ),
				'from_version' => (string) ( $row['from_version'] ?? '' ),
				'to_version'   => (string) ( $row['to_version'] ?? '' ),
				'verdict'      => (string) ( $row['verdict'] ?? '' ),
				'path'         => (string) ( $row['path'] ?? '' ),
				'initiated_by' => (string) ( $row['initiated_by'] ?? '' ),
				'created_at'   => (string) ( $row['created_at'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * `dsu_snapshots` rows, flattened for `snapshots list`.
	 *
	 * @param array<int,array<string,mixed>> $rows `Snapshot_Store::all()` rows.
	 * @return array<int,array<string,string>>
	 */
	public static function snapshot_rows( array $rows ): array {
		$out = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$tables = (array) ( $row['tables'] ?? array() );
			$bytes  = (int) ( $row['files_bytes'] ?? 0 ) + (int) ( $tables['tables_bytes'] ?? 0 ) + (int) ( $tables['options_bytes'] ?? 0 );

			$out[] = array(
				'id'         => (string) ( $row['id'] ?? '' ),
				'type'       => (string) ( $row['type'] ?? '' ),
				'slug'       => (string) ( $row['slug'] ?? '' ),
				'version'    => (string) ( $row['version'] ?? '' ),
				'created_at' => (string) ( $row['created_at'] ?? '' ),
				'pinned'     => empty( $row['pinned'] ) ? 'no' : 'yes',
				'bytes'      => (string) $bytes,
			);
		}

		return $out;
	}

	/**
	 * `dsu_versions` held rows, flattened for `hold list`.
	 *
	 * @param array<int,array<string,mixed>> $rows `Versions::held_list()` rows.
	 * @return array<int,array<string,string>>
	 */
	public static function held_rows( array $rows ): array {
		$out = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$out[] = array(
				'type'        => (string) ( $row['type'] ?? '' ),
				'slug'        => (string) ( $row['slug'] ?? '' ),
				'version'     => (string) ( $row['version'] ?? '' ),
				'hold_reason' => (string) ( $row['hold_reason'] ?? '' ),
				'held_at'     => (string) ( $row['held_at'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Seconds between a row's `started_at`/`finished_at`, or `0.0` when
	 * either is missing or unparsable.
	 *
	 * @param array<string,mixed> $row A `dsu_updates` row.
	 * @return float
	 */
	private static function elapsed_seconds( array $row ): float {
		$started  = (string) ( $row['started_at'] ?? '' );
		$finished = (string) ( $row['finished_at'] ?? '' );

		if ( '' === $started || '' === $finished ) {
			return 0.0;
		}

		$start_ts = strtotime( $started );
		$end_ts   = strtotime( $finished );

		if ( false === $start_ts || false === $end_ts ) {
			return 0.0;
		}

		return max( 0.0, (float) ( $end_ts - $start_ts ) );
	}

	/**
	 * One decimal place, locale-agnostic.
	 *
	 * @param float $seconds Seconds.
	 * @return string
	 */
	private static function format_seconds( float $seconds ): string {
		return number_format( $seconds, 1, '.', '' );
	}
}
