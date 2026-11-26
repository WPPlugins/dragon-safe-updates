<?php
/**
 * `wp dragon-safe-updates snapshots` commands.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registered as the `dragon-safe-updates snapshots` container command
 * (see `CLI::register()`), so each public method here is
 * `wp dragon-safe-updates snapshots <method>`.
 */
class CLI_Snapshots {

	/**
	 * Field set `list` renders.
	 */
	const FIELDS = array( 'id', 'type', 'slug', 'version', 'created_at', 'pinned', 'bytes' );

	/**
	 * List every retained snapshot.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, or csv. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates snapshots list
	 *     wp dragon-safe-updates snapshots list --format=csv > snapshots.csv
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function list( $args, $assoc_args ): void {
		unset( $args );

		CLI_Support::ensure_admin_user();
		CLI_Support::require_cap( 'manage_options' );

		$format = CLI_Support::require_table_format( $assoc_args );
		$items  = CLI_Format::snapshot_rows( Plugin::get_instance()->snapshots()->all() );

		if ( array() === $items ) {
			\WP_CLI::success( 'No snapshots.' );
			return;
		}

		if ( 'csv' === $format ) {
			CLI_Support::output_csv( $items, self::FIELDS );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $items, self::FIELDS );
	}

	/**
	 * Prune snapshots past the configured retention (per-package count and
	 * total storage cap) - the same rule the daily maintenance cron applies.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates snapshots prune
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags (unused).
	 */
	public function prune( $args, $assoc_args ): void {
		unset( $args, $assoc_args );

		CLI_Support::ensure_admin_user();
		CLI_Support::require_cap( 'manage_options' );

		$pruned = Plugin::get_instance()->prune_snapshots();

		\WP_CLI::success( sprintf( 'Pruned %d snapshot(s).', count( $pruned ) ) );
	}

	/**
	 * Pin a snapshot against retention pruning.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Snapshot id (from `list`).
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates snapshots pin 42
	 *
	 * @param array<int,string>    $args       Positional args: the id.
	 * @param array<string,string> $assoc_args Flags (unused).
	 */
	public function pin( $args, $assoc_args ): void {
		unset( $assoc_args );

		CLI_Support::ensure_admin_user();
		CLI_Support::require_cap( 'manage_options' );

		$plugin = Plugin::get_instance();
		$id     = self::require_existing_id( $plugin, $args );

		$plugin->snapshots()->pin( $id, true );

		\WP_CLI::success( sprintf( 'Pinned snapshot %d.', $id ) );
	}

	/**
	 * Delete a snapshot and its files.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Snapshot id (from `list`).
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates snapshots delete 42
	 *
	 * @param array<int,string>    $args       Positional args: the id.
	 * @param array<string,string> $assoc_args Flags (unused).
	 */
	public function delete( $args, $assoc_args ): void {
		unset( $assoc_args );

		CLI_Support::ensure_admin_user();
		CLI_Support::require_cap( 'manage_options' );

		$plugin = Plugin::get_instance();
		$id     = self::require_existing_id( $plugin, $args );

		if ( ! $plugin->snapshot()->delete( $id ) ) {
			\WP_CLI::error( sprintf( 'Snapshot %d could not be deleted: the database write failed.', $id ) );
		}

		\WP_CLI::success( sprintf( 'Deleted snapshot %d.', $id ) );
	}

	/**
	 * A snapshot id from `$args[0]`, validated against the store.
	 *
	 * @param Plugin             $plugin Plugin singleton.
	 * @param array<int,string> $args   Positional args.
	 * @return int
	 */
	private static function require_existing_id( Plugin $plugin, array $args ): int {
		$id = isset( $args[0] ) ? absint( $args[0] ) : 0;

		if ( 0 === $id || null === $plugin->snapshots()->get( $id ) ) {
			\WP_CLI::error( 'Provide a valid snapshot id.' );
		}

		return $id;
	}
}
