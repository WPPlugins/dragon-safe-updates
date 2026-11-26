<?php
/**
 * Pure retention selection rules for snapshot pruning.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Retention class.
 *
 * `select_for_prune()` is the only thing here, and it is entirely pure: no
 * `$wpdb`, no filesystem, no clock. It answers "which snapshot ids should be
 * pruned" from a plain array of rows the caller already fetched (from
 * `Snapshot_Store::all()`) plus two budgets, and never selects a pinned row.
 */
class Retention {

	/**
	 * Work out which snapshots to prune.
	 *
	 * Two passes: first, within each `type`+`slug` package, anything past
	 * the newest `$keep_per_package` (oldest-first) is dropped unless
	 * pinned. Second, if the remaining snapshots' `files_bytes` still sum to
	 * more than `$cap_bytes`, the oldest unpinned ones (across every
	 * package) are dropped one at a time until the total fits or nothing
	 * unpinned is left to drop.
	 *
	 * @param array<int,array{id:int,type:string,slug:string,created_at:string,files_bytes:int,pinned:bool}> $snapshots Rows to consider.
	 * @param int $keep_per_package Newest snapshots to always keep per package, pinned or not.
	 * @param int $cap_bytes        Largest total `files_bytes` the remaining snapshots may sum to.
	 * @return int[] Ids to prune, ascending.
	 */
	public static function select_for_prune( array $snapshots, int $keep_per_package, int $cap_bytes ): array {
		$rows = array_map( array( self::class, 'normalize' ), $snapshots );

		$to_prune = self::prune_beyond_per_package_limit( $rows, $keep_per_package );
		$to_prune = self::prune_over_cap( $rows, $to_prune, $cap_bytes );

		$ids = array_keys( $to_prune );
		sort( $ids );

		return $ids;
	}

	/**
	 * Normalize one input row.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array{id:int,type:string,slug:string,created_at:string,files_bytes:int,pinned:bool}
	 */
	private static function normalize( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'type'        => (string) $row['type'],
			'slug'        => (string) $row['slug'],
			'created_at'  => (string) $row['created_at'],
			'files_bytes' => (int) ( $row['files_bytes'] ?? 0 ),
			'bytes'       => self::total_bytes( $row ),
			'pinned'      => ! empty( $row['pinned'] ),
		);
	}

	/**
	 * Everything a snapshot holds on disk: the zip, the tables dump and the
	 * options snapshot - the same number `Snapshot_Store::storage_bytes()`
	 * reports and the storage cap is shown against. Counting the zip alone
	 * let a site with large tables sit far over its cap with nothing pruned.
	 *
	 * @param array<string,mixed> $row Raw row; `tables` decoded or still JSON.
	 */
	private static function total_bytes( array $row ): int {
		$tables = $row['tables'] ?? array();

		if ( is_string( $tables ) ) {
			$tables = json_decode( $tables, true );
		}

		$tables = is_array( $tables ) ? $tables : array();

		return (int) ( $row['files_bytes'] ?? 0 ) + (int) ( $tables['tables_bytes'] ?? 0 ) + (int) ( $tables['options_bytes'] ?? 0 );
	}

	/**
	 * Pass 1: anything beyond the newest `$keep_per_package` per package.
	 *
	 * @param array<int,array{id:int,type:string,slug:string,created_at:string,files_bytes:int,pinned:bool}> $rows Normalized rows.
	 * @param int $keep_per_package Newest snapshots to keep per package.
	 * @return array<int,bool> Ids to prune, as set keys.
	 */
	private static function prune_beyond_per_package_limit( array $rows, int $keep_per_package ): array {
		$groups = array();

		foreach ( $rows as $row ) {
			$groups[ $row['type'] . '|' . $row['slug'] ][] = $row;
		}

		$to_prune = array();

		foreach ( $groups as $group ) {
			usort( $group, array( self::class, 'compare_newest_first' ) );

			foreach ( $group as $index => $row ) {
				if ( $index >= $keep_per_package && ! $row['pinned'] ) {
					$to_prune[ $row['id'] ] = true;
				}
			}
		}

		return $to_prune;
	}

	/**
	 * Pass 2: oldest-first across every package until the remaining total
	 * fits `$cap_bytes`.
	 *
	 * @param array<int,array{id:int,type:string,slug:string,created_at:string,files_bytes:int,pinned:bool}> $rows      Normalized rows.
	 * @param array<int,bool>                                                                                $to_prune  Ids pass 1 already selected.
	 * @param int                                                                                             $cap_bytes Largest total `files_bytes` allowed to remain.
	 * @return array<int,bool>
	 */
	private static function prune_over_cap( array $rows, array $to_prune, int $cap_bytes ): array {
		$remaining = array();
		$total     = 0;

		foreach ( $rows as $row ) {
			if ( isset( $to_prune[ $row['id'] ] ) ) {
				continue;
			}

			$remaining[] = $row;
			$total      += $row['bytes'];
		}

		if ( $total <= $cap_bytes ) {
			return $to_prune;
		}

		usort( $remaining, array( self::class, 'compare_oldest_first' ) );

		foreach ( $remaining as $row ) {
			if ( $total <= $cap_bytes ) {
				break;
			}

			if ( $row['pinned'] ) {
				continue;
			}

			$to_prune[ $row['id'] ] = true;
			$total                 -= $row['bytes'];
		}

		return $to_prune;
	}

	/**
	 * usort() comparator: newest first, ties broken by the higher id.
	 *
	 * @param array{id:int,created_at:string} $a First row.
	 * @param array{id:int,created_at:string} $b Second row.
	 * @return int
	 */
	private static function compare_newest_first( array $a, array $b ): int {
		$by_date = $b['created_at'] <=> $a['created_at'];

		return 0 !== $by_date ? $by_date : $b['id'] <=> $a['id'];
	}

	/**
	 * usort() comparator: oldest first, ties broken by the lower id.
	 *
	 * @param array{id:int,created_at:string} $a First row.
	 * @param array{id:int,created_at:string} $b Second row.
	 * @return int
	 */
	private static function compare_oldest_first( array $a, array $b ): int {
		$by_date = $a['created_at'] <=> $b['created_at'];

		return 0 !== $by_date ? $by_date : $a['id'] <=> $b['id'];
	}
}
