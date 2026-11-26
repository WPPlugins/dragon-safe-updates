<?php
/**
 * Data for the History tab.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates\Admin;

use DragonSafeUpdates\Admin;
use DragonSafeUpdates\Admin_Actions;
use DragonSafeUpdates\Ajax;
use DragonSafeUpdates\Bridges;
use DragonSafeUpdates\Labels;
use DragonSafeUpdates\Manifest;
use DragonSafeUpdates\Manual_Rollback;
use DragonSafeUpdates\Plugin;
use DragonSafeUpdates\Rollback;
use DragonSafeUpdates\Sealed_File;
use DragonSafeUpdates\Skin_Messages;
use DragonSafeUpdates\Storage;
use DragonSafeUpdates\Vault;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns `dsu_updates` rows into the History table: the filter form, one page
 * of rows, and, for each row, everything its `<details>` panel shows.
 *
 * The file-level diff is deliberately lazy, because it costs real work and
 * most rows are never opened: it is built only for the one row named by
 * `?changes=<id>`, and only that row unpacks its snapshot zip.
 *
 * Option VALUES are never shown, only names and the kind of change. A value
 * can hold a credential anywhere inside a serialized structure, where no
 * name-based mask will ever see it, and the screen has no use for it: what
 * the owner decides here is which NAMES to put back.
 */
class Tab_History {

	/**
	 * Files the "View changes" diff renders before it stops listing and
	 * starts counting.
	 */
	const DIFF_FILE_CAP = 20;

	/**
	 * Largest file the diff reads, per side.
	 */
	const DIFF_BYTE_CAP = 262144;

	/**
	 * Extensions the file diff will read. Anything else is listed as
	 * changed but not rendered - a diff of a minified bundle or an image is
	 * noise, not information.
	 *
	 * @var array<int,string>
	 */
	const TEXT_EXTENSIONS = array( 'php', 'js', 'json', 'css', 'html', 'htm', 'txt', 'md', 'xml', 'yml', 'yaml', 'ini', 'htaccess', 'po', 'pot', 'svg' );

	/**
	 * The History tab's view data.
	 *
	 * @return array<string,mixed>
	 */
	public static function view_data(): array {
		$filters = self::filters();
		$page    = max( 1, self::query_int( 'paged' ) );
		$store   = Plugin::get_instance()->updates();
		$total   = $store->count( self::store_filters( $filters ) );
		$pages   = (int) max( 1, (int) ceil( $total / Admin::PER_PAGE ) );
		$page    = min( $page, $pages );
		$changes = self::query_int( 'changes' );

		$rows = array();

		$page_rows = $store->query( self::store_filters( $filters ), Admin::PER_PAGE, ( $page - 1 ) * Admin::PER_PAGE );

		// One pass over core for the whole page: every name any row might
		// offer is asked about together, and each row then reads the memo.
		$asked = array();

		foreach ( $page_rows as $row ) {
			$options = is_array( $row['options_diff'] ?? null ) ? $row['options_diff'] : array();
			$asked   = array_merge( $asked, (array) ( $options['restore'] ?? array() ), (array) ( $options['not_restored'] ?? array() ) );
		}

		Manual_Rollback::pickable( array_values( array_unique( array_filter( $asked, 'is_string' ) ) ), array( Manual_Rollback::core_scan(), 'find' ) );

		foreach ( $page_rows as $row ) {
			$rows[] = self::row( $row );
		}

		return array(
			'rows'         => $rows,
			'filters'      => $filters,
			'verdicts'     => Admin::verdict_choices(),
			'types'        => Admin::type_choices(),
			'paths'        => Admin::path_choices(),
			'total'        => $total,
			'page'         => $page,
			'pages'        => $pages,
			'per_page'     => Admin::PER_PAGE,
			'base_url'     => Admin::url( array_merge( array( 'tab' => 'history' ), array_filter( $filters, 'strlen' ) ) ),
			'action_url'   => Admin::post_url(),
			'nonce'        => wp_create_nonce( Ajax::NONCE ),
			'disclaimer'   => Labels::risk_disclaimer(),
			'view_changes' => $changes > 0 ? self::changes( $changes ) : null,
			'fs_direct'    => Admin_Actions::filesystem_is_direct(),
		);
	}

	/**
	 * The filter values in the query string, all of them optional.
	 *
	 * @return array{verdict:string,type:string,path:string,from:string,to:string}
	 */
	private static function filters(): array {
		return array(
			'verdict' => self::query_choice( 'verdict', Admin::verdict_choices() ),
			'type'    => self::query_choice( 'type', Admin::type_choices() ),
			'path'    => self::query_choice( 'path', Admin::path_choices() ),
			'from'    => self::query_date( 'from' ),
			'to'      => self::query_date( 'to' ),
		);
	}

	/**
	 * The filters `Updates_Store::query()`/`count()` understand. The date
	 * range maps onto the store's `since`/`until` bounds, so the paging
	 * total counts the same rows the page shows.
	 *
	 * @param array<string,string> $filters The form's filters.
	 * @return array<string,mixed>
	 */
	private static function store_filters( array $filters ): array {
		$store_filters = array();

		foreach ( array( 'verdict', 'type', 'path' ) as $key ) {
			if ( '' !== $filters[ $key ] ) {
				$store_filters[ $key ] = $filters[ $key ];
			}
		}

		// The days the owner picks are the site's own days, the ones the
		// rows' dates are shown in; the store compares in UTC.
		if ( '' !== $filters['from'] ) {
			$since = self::local_timestamp( $filters['from'] . ' 00:00:00' );

			if ( null !== $since ) {
				$store_filters['since'] = $since;
			}
		}

		if ( '' !== $filters['to'] ) {
			$until = self::local_timestamp( $filters['to'] . ' 23:59:59' );

			if ( null !== $until ) {
				$store_filters['until'] = $until;
			}
		}

		return $store_filters;
	}

	/**
	 * A date and time in the site's timezone, as a Unix timestamp.
	 *
	 * @param string $local `Y-m-d H:i:s`, site time.
	 * @return int|null
	 */
	private static function local_timestamp( string $local ): ?int {
		try {
			return ( new \DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
		} catch ( \Throwable $throwable ) {
			return null;
		}
	}

	/**
	 * A query-string value, kept only when it is one of the offered choices.
	 *
	 * @param string               $key     Query arg.
	 * @param array<string,string> $choices Allowed values.
	 * @return string
	 */
	private static function query_choice( string $key, array $choices ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filtering of this admin's own listing.
		$value = isset( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';

		return isset( $choices[ $value ] ) ? $value : '';
	}

	/**
	 * A `Y-m-d` query-string value, or an empty string.
	 *
	 * @param string $key Query arg.
	 * @return string
	 */
	private static function query_date( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filtering of this admin's own listing.
		$value = isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}

	/**
	 * A non-negative integer query-string value.
	 *
	 * @param string $key Query arg.
	 * @return int
	 */
	private static function query_int( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging/expansion of this admin's own listing.
		return isset( $_GET[ $key ] ) ? absint( wp_unslash( $_GET[ $key ] ) ) : 0;
	}

	/**
	 * One `dsu_updates` row, shaped for display.
	 *
	 * @param array<string,mixed> $row       The stored row.
	 * @return array<string,mixed>
	 */
	private static function row( array $row ): array {
		$verdict = (string) ( $row['verdict'] ?? '' );
		$probes  = is_array( $row['probes'] ?? null ) ? $row['probes'] : array();
		$options = is_array( $row['options_diff'] ?? null ) ? $row['options_diff'] : array();
		$restore = array_values( array_filter( (array) ( $options['restore'] ?? array() ), 'is_string' ) );
		$delete  = array_values( array_filter( (array) ( $options['delete'] ?? array() ), 'is_string' ) );
		// Rows an automatic rollback deliberately left alone: WordPress's own,
		// or not provably this package's by name (spec 1.7). Shown as such, and offered
		// alongside the restorable ones so the owner can still put them back
		// by hand if they want to.
		$not_restored = array_values( array_filter( (array) ( $options['not_restored'] ?? array() ), 'is_string' ) );
		// Names the update ADDED. `Manual_Rollback` only ever restores rows
		// the snapshot has, so an added row cannot be "put back" by hand and
		// must not appear in the picker.
		$not_restored_added = array_values( array_filter( (array) ( $options['not_restored_added'] ?? array() ), 'is_string' ) );
		// Why, when ALL of a package's options were left alone: the running
		// core could not be read, so nothing could be cleared as "not
		// WordPress's own" (spec 1.7), or the options snapshot itself was
		// refused (integrity mismatch, or a key this site no longer has).
		$not_restored_reason = in_array( $options['not_restored_reason'] ?? '', array( 'core_scan_incomplete', 'options_restore_failed' ), true ) ? (string) $options['not_restored_reason'] : '';
		$snapshot            = self::snapshot( (int) ( $row['snapshot_id'] ?? 0 ) );

		return array(
			'id'                            => (int) $row['id'],
			'type'                          => (string) ( $row['type'] ?? '' ),
			'type_label'                    => Labels::package_type( (string) ( $row['type'] ?? '' ) ),
			'slug'                          => (string) ( $row['slug'] ?? '' ),
			'name'                          => (string) ( $row['slug'] ?? '' ),
			'from_version'                  => (string) ( $row['from_version'] ?? '' ),
			'to_version'                    => (string) ( $row['to_version'] ?? '' ),
			'path'                          => (string) ( $row['path'] ?? '' ),
			'path_label'                    => Admin::path_choices()[ (string) ( $row['path'] ?? '' ) ] ?? (string) ( $row['path'] ?? '' ),
			'verdict'                       => $verdict,
			'verdict_label'                 => Admin::verdict_label( $verdict ),
			'verdict_variant'               => Admin::verdict_variant( $verdict ),
			'confidence'                    => (string) ( $row['confidence'] ?? '' ),
			'created_at'                    => Admin::local_datetime( (string) ( $row['created_at'] ?? '' ) ),
			'created_ts'                    => Admin::timestamp( (string) ( $row['created_at'] ?? '' ) ),
			'initiated_by'                  => Admin::initiator( (string) ( $row['initiated_by'] ?? '' ) ),
			'skin_message'                  => (string) ( $row['skin_message'] ?? '' ),
			'snapshot_id'                   => (int) ( $row['snapshot_id'] ?? 0 ),
			'snapshot_exists'               => null !== $snapshot,
			'can_rollback'                  => null !== $snapshot && ! empty( $snapshot['files_retained'] ),
			'probe_rows'                    => self::probe_rows( $probes ),
			'hard'                          => self::phrases( (array) ( $probes['hard'] ?? array() ) ),
			'soft'                          => self::flag_phrases( (array) ( $probes['flags'] ?? array() ), (array) ( $probes['results'] ?? array() ) ),
			// What the run and the package had to say about themselves: a
			// cached or missing baseline, an OPcache that could not be
			// flushed, a snapshot that kept no files, a hold that did not land.
			'notes'                         => self::notes( $probes ),
			'tables_not_snapshotted'        => self::tables_not_snapshotted( $snapshot ),
			'speed_doctor_url'              => self::has_slower_flag( (array) ( $probes['flags'] ?? array() ) )
				? Bridges::speed_doctor_url( (string) ( $row['slug'] ?? '' ) )
				: null,
			'risk'                          => self::risk( $row['risk'] ?? null ),
			'options_restore'               => $restore,
			'options_delete'                => $delete,
			'options_not_restored'          => $not_restored,
			'options_not_restored_reason'   => $not_restored_reason,
			// Of the not-restored rows, the ones the manual form can actually
			// put back. The view's copy branches on THIS, not on
			// `options_pickable`: a run can have restorable rows of its own
			// while every not-restored row was one the update ADDED, and
			// telling the owner those "can be ticked below" would be a lie.
			'options_not_restored_pickable' => Manual_Rollback::pickable( array_values( array_diff( $not_restored, $not_restored_added ) ), array( Manual_Rollback::core_scan(), 'find' ) ),
			// What the manual restore form offers, which is exactly what the
			// server accepts (`Manual_Rollback::pickable()`): every NON-CORE
			// row this update changed or removed, whether or not the
			// automatic rollback chose to restore it. WordPress's own options
			// are listed above as information and are never pickable. Rows
			// the update added are excluded: restoring them would mean
			// deleting them, which the manual path does not do.
			'options_pickable'              => Manual_Rollback::pickable(
				array_values(
					array_unique(
						array_diff( array_merge( $restore, $not_restored ), $not_restored_added )
					)
				),
				array( Manual_Rollback::core_scan(), 'find' )
			),
			'tables_diff'                   => array_values( array_filter( (array) ( $row['tables_diff'] ?? array() ), 'is_string' ) ),
			'restore_steps'                 => self::steps( (array) ( $row['restore_steps'] ?? array() ) ),
			'restorable_tables'             => null === $snapshot ? array() : Plugin::get_instance()->snapshot()->dumped_tables( $snapshot ),
			'changes_url'                   => wp_nonce_url(
				Admin::url(
					array(
						'tab'     => 'history',
						'changes' => (int) $row['id'],
					)
				),
				'dragonsafeupdates_changes_' . (int) $row['id']
			),
		);
	}

	/**
	 * A row's change-risk report, with each signal's code worded for display.
	 *
	 * @param mixed $risk The row's `risk` JSON.
	 * @return array<string,mixed>|null
	 */
	private static function risk( $risk ): ?array {
		if ( ! is_array( $risk ) ) {
			return null;
		}

		$signals = array();

		foreach ( (array) ( $risk['signals'] ?? array() ) as $signal ) {
			if ( ! is_array( $signal ) ) {
				continue;
			}

			$signal['label'] = Labels::risk_code( (string) ( $signal['code'] ?? '' ) );
			$signals[]       = $signal;
		}

		$risk['signals'] = $signals;

		return $risk;
	}

	/**
	 * A snapshot row, or null.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array<string,mixed>|null
	 */
	private static function snapshot( int $snapshot_id ): ?array {
		return $snapshot_id > 0 ? Plugin::get_instance()->snapshots()->get( $snapshot_id ) : null;
	}

	/**
	 * The probe results table: one row per target.
	 *
	 * @param array<string,mixed> $probes The row's `probes` JSON.
	 * @return array<int,array<string,mixed>>
	 */
	private static function probe_rows( array $probes ): array {
		$results = is_array( $probes['results'] ?? null ) ? $probes['results'] : array();
		$flags   = is_array( $probes['flags'] ?? null ) ? $probes['flags'] : array();
		$rows    = array();

		foreach ( $results as $key => $result ) {
			if ( ! is_array( $result ) ) {
				continue;
			}

			$rows[] = array(
				'key'    => (string) $key,
				'label'  => Labels::target_label( (string) $key ),
				'status' => isset( $result['status'] ) ? (int) $result['status'] : 0,
				'scrape' => Labels::scrape( (string) ( $result['scrape'] ?? '' ) ),
				'ms'     => isset( $result['ms'] ) ? (int) $result['ms'] : 0,
				'error'  => Labels::probe_error( (string) ( $result['error'] ?? '' ) ),
				'flags'  => array_map(
					static fn( $flag ): string => Labels::soft_flag( (string) $flag ),
					(array) ( $flags[ $key ] ?? array() )
				),
			);
		}

		return $rows;
	}

	/**
	 * `key: reason` phrases from a decision's `hard` map.
	 *
	 * @param array<string,mixed> $map The map.
	 * @return array<int,string>
	 */
	private static function phrases( array $map ): array {
		$out = array();

		foreach ( $map as $key => $reason ) {
			$out[] = Labels::target_phrase( (string) $key, Labels::hard_reason( (string) $reason ) );
		}

		return $out;
	}

	/**
	 * `key: flag` phrases from a decision's `flags` map, worded by
	 * `Skin_Messages` so the History screen and the upgrader line say the
	 * same thing about the same flag.
	 *
	 * @param array<string,mixed> $map     The map.
	 * @param array<string,mixed> $results The row's probe results, when stored.
	 * @return array<int,string>
	 */
	private static function flag_phrases( array $map, array $results = array() ): array {
		$out = array();

		foreach ( $map as $key => $flags ) {
			foreach ( (array) $flags as $flag ) {
				$out[] = Skin_Messages::flag_phrase( ltrim( (string) $key, '_' ), (string) $flag, $results );
			}
		}

		return $out;
	}

	/**
	 * The row's run and package notes, in words, each said once.
	 *
	 * @param array<string,mixed> $probes The row's `probes` JSON.
	 * @return array<int,string>
	 */
	private static function notes( array $probes ): array {
		$codes = array();

		foreach ( array( 'run_flags', 'package_flags' ) as $key ) {
			foreach ( (array) ( $probes[ $key ] ?? array() ) as $code ) {
				if ( is_string( $code ) && '' !== $code && ! in_array( $code, $codes, true ) ) {
					$codes[] = $code;
				}
			}
		}

		return array_values( array_unique( Skin_Messages::run_flag_phrases( $codes ) ) );
	}

	/**
	 * The tables a snapshot considered the package's own and did not back
	 * up, with the reason for each.
	 *
	 * @param array<string,mixed>|null $snapshot The snapshot row, or null.
	 * @return array<int,array{table:string,reason:string}>
	 */
	private static function tables_not_snapshotted( ?array $snapshot ): array {
		$out = array();

		foreach ( (array) ( $snapshot['tables']['candidates'] ?? array() ) as $candidate ) {
			if ( ! is_array( $candidate ) || ! isset( $candidate['name'], $candidate['skipped_reason'] ) ) {
				continue;
			}

			$out[] = array(
				'table'  => (string) $candidate['name'],
				'reason' => Labels::table_skip_reason( (string) $candidate['skipped_reason'] ),
			);
		}

		return $out;
	}

	/**
	 * Whether any target's soft flags include `slower` (`Verdict::soft_flags()`) -
	 * the row's own `speed_doctor_url` is only worth offering when this update
	 * actually looked slower.
	 *
	 * @param array<string,mixed> $map The `probes.flags` map.
	 * @return bool
	 */
	private static function has_slower_flag( array $map ): bool {
		foreach ( $map as $flags ) {
			if ( in_array( 'slower', (array) $flags, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The restore steps a rollback recorded, shaped for display.
	 *
	 * @param array<int,mixed> $steps The row's `restore_steps` JSON.
	 * @return array<int,array{package:string,step:string,ok:bool,detail:string}>
	 */
	private static function steps( array $steps ): array {
		$out = array();

		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}

			$out[] = array(
				'package' => (string) ( $step['package'] ?? '' ),
				'step'    => Labels::step( (string) ( $step['step'] ?? '' ) ),
				'ok'      => ! empty( $step['ok'] ),
				'detail'  => Labels::step_detail( (string) ( $step['detail'] ?? '' ) ),
			);
		}

		return $out;
	}

	/**
	 * The unified diff between a row's snapshot and the package's current
	 * files: every changed text file up to the caps, rendered server-side by
	 * `wp_text_diff()`.
	 *
	 * @param int $row_id `dsu_updates` row id.
	 * @return array<string,mixed>|null
	 */
	private static function changes( int $row_id ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified on the next line; this read is what the check is about.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'dragonsafeupdates_changes_' . $row_id ) ) {
			return null;
		}

		$row = Plugin::get_instance()->updates()->get( $row_id );

		if ( null === $row ) {
			return self::changes_error( $row_id, __( 'That update record no longer exists.', 'dragon-safe-updates' ) );
		}

		$snapshot = self::snapshot( (int) ( $row['snapshot_id'] ?? 0 ) );

		if ( null === $snapshot || empty( $snapshot['files_path'] ) || ! is_file( (string) $snapshot['files_path'] ) ) {
			return self::changes_error( $row_id, __( 'This update has no retained snapshot to compare against.', 'dragon-safe-updates' ) );
		}

		$result = self::diff_files( $row_id, $row, (string) $snapshot['files_path'], $snapshot );

		if ( null === $result ) {
			return self::changes_error( $row_id, __( 'The snapshot could not be read for comparison.', 'dragon-safe-updates' ) );
		}

		return $result;
	}

	/**
	 * Build the per-file diff list. The snapshot's ZIP is decrypted into a
	 * private working folder outside the WordPress directories, read in
	 * memory there (nothing is unpacked), and removed.
	 *
	 * @param int                 $row_id   `dsu_updates` row id.
	 * @param array<string,mixed> $row      The update row.
	 * @param string              $zip_path The snapshot's ZIP.
	 * @param array<string,mixed> $snapshot The snapshot row.
	 * @return array<string,mixed>|null Null when the ZIP cannot be read.
	 */
	private static function diff_files( int $row_id, array $row, string $zip_path, array $snapshot ): ?array {
		$key      = Vault::key();
		$expected = (string) ( $snapshot['files_sha256'] ?? '' );

		if ( ! class_exists( '\ZipArchive' ) || ! Sealed_File::available() || null === $key ) {
			return null;
		}

		// The file must be the one this snapshot recorded, as a restore
		// requires: another sealed ZIP from this site would decrypt too.
		if ( '' === $expected || ! hash_equals( $expected, (string) hash_file( 'sha256', $zip_path ) ) ) {
			return null;
		}

		$work = Storage::workspace();

		if ( null === $work ) {
			return null;
		}

		try {
			$plain = $work . 'snapshot.zip';

			try {
				Sealed_File::open_to_file( $key, $zip_path, $plain );
			} catch ( \RuntimeException $e ) {
				return null;
			}

			$zip = new \ZipArchive();

			if ( true !== $zip->open( $plain, \ZipArchive::RDONLY ) ) {
				return null;
			}

			try {
				$old_files = Manifest::zip_files( $zip );

				return null === $old_files ? null : self::diff_against( $row_id, $row, $zip, $old_files, $snapshot );
			} finally {
				$zip->close();
			}
		} finally {
			Storage::remove_tree( $work );
		}
	}

	/**
	 * The per-file diff list for an open snapshot ZIP.
	 *
	 * @param int                                                 $row_id    `dsu_updates` row id.
	 * @param array<string,mixed>                                 $row       The update row.
	 * @param \ZipArchive                                         $zip       The snapshot's ZIP, open.
	 * @param array<string,array{index:int,name:string,size:int}> $old_files `Manifest::zip_files()` of it.
	 * @param array<string,mixed>                                 $snapshot  The snapshot row.
	 * @return array<string,mixed>
	 */
	private static function diff_against( int $row_id, array $row, \ZipArchive $zip, array $old_files, array $snapshot ): array {
		$new_dir = Rollback::package_dir( (string) $row['type'], (string) $row['slug'] );
		$old     = Manifest::for_zip( $zip, $old_files );
		$new     = Manifest::for_dir( $new_dir );
		$diff    = Manifest::diff( $old, $new );
		$changed = array_values( (array) ( $diff['changed'] ?? array() ) );

		$files   = array();
		$skipped = array();

		foreach ( $changed as $path ) {
			$path = (string) $path;

			if ( count( $files ) >= self::DIFF_FILE_CAP ) {
				$skipped[] = $path;
				continue;
			}

			$left  = self::read_capped_zip( $zip, $path, $old_files[ $path ] );
			$right = self::read_capped( rtrim( $new_dir, '/' ) . '/' . $path );

			if ( null === $left || null === $right ) {
				$skipped[] = $path;
				continue;
			}

			$rendered = (string) wp_text_diff(
				$left,
				$right,
				array(
					'title_left'  => __( 'Snapshot', 'dragon-safe-updates' ),
					'title_right' => __( 'Now', 'dragon-safe-updates' ),
				)
			);

			if ( '' === $rendered ) {
				continue;
			}

			$files[] = array(
				'path' => $path,
				'diff' => $rendered,
			);
		}

		return array(
			'row_id'  => $row_id,
			'slug'    => (string) $row['slug'],
			'version' => (string) ( $snapshot['version'] ?? '' ),
			'added'   => array_map( 'strval', (array) ( $diff['added'] ?? array() ) ),
			'removed' => array_map( 'strval', (array) ( $diff['removed'] ?? array() ) ),
			'files'   => $files,
			'skipped' => $skipped,
			'message' => '',
			'close'   => Admin::url( array( 'tab' => 'history' ) ),
		);
	}

	/**
	 * A "View changes" panel that only carries a message.
	 *
	 * @param int    $row_id  `dsu_updates` row id.
	 * @param string $message Why there is nothing to show.
	 * @return array<string,mixed>
	 */
	private static function changes_error( int $row_id, string $message ): array {
		return array(
			'row_id'  => $row_id,
			'slug'    => '',
			'version' => '',
			'added'   => array(),
			'removed' => array(),
			'files'   => array(),
			'skipped' => array(),
			'message' => $message,
			'close'   => Admin::url( array( 'tab' => 'history' ) ),
		);
	}

	/**
	 * A file's contents when it is a text file within the size cap, or null.
	 *
	 * @param string $path Absolute file path.
	 * @return string|null
	 */
	private static function read_capped( string $path ): ?string {
		if ( ! is_file( $path ) || is_link( $path ) ) {
			return null;
		}

		$size = (int) filesize( $path );

		if ( $size > self::DIFF_BYTE_CAP ) {
			return null;
		}

		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		if ( ! in_array( $extension, self::TEXT_EXTENSIONS, true ) ) {
			return null;
		}

		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local package file for a diff; WP_Filesystem is not initialised on a read-only screen.

		// A NUL byte means the extension lied: diffing it would render
		// binary noise into the page.
		if ( false === $contents || str_contains( $contents, "\0" ) ) {
			return null;
		}

		return $contents;
	}

	/**
	 * A snapshot ZIP entry's contents under the same rules as
	 * `read_capped()`: a text extension, within the size cap, no NUL byte.
	 *
	 * @param \ZipArchive                         $zip  The snapshot's ZIP, open.
	 * @param string                              $path Relative path.
	 * @param array{index:int,name:string,size:int} $meta `Manifest::zip_files()` entry.
	 * @return string|null
	 */
	private static function read_capped_zip( \ZipArchive $zip, string $path, array $meta ): ?string {
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		if ( ! in_array( $extension, self::TEXT_EXTENSIONS, true ) ) {
			return null;
		}

		$contents = Manifest::read_zip_file( $zip, (int) $meta['index'], self::DIFF_BYTE_CAP );

		// A NUL byte means the extension lied: diffing it would render
		// binary noise into the page.
		if ( null === $contents || str_contains( $contents, "\0" ) ) {
			return null;
		}

		return $contents;
	}
}
