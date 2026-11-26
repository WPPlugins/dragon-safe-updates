<?php
/**
 * Small WP-CLI-only helpers shared by `CLI`, `CLI_Snapshots` and `CLI_Hold`,
 * split out so none of those three heads toward the ~600-line split point.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CLI_Support class.
 */
class CLI_Support {

	/**
	 * `current_user_can()`, or a fatal WP-CLI error.
	 *
	 * @param string $cap Capability name.
	 */
	public static function require_cap( string $cap ): void {
		if ( ! current_user_can( $cap ) ) {
			\WP_CLI::error( 'You do not have permission to do that.' );
		}
	}

	/**
	 * Sign the process in as an administrator when no `--user` was given.
	 * A bare `wp` invocation has no current user (id 0, no capabilities at
	 * all), which would otherwise fail every `require_cap()` check below and
	 * leave probes unauthenticated and recorded rows with an empty
	 * `initiated_by` - so every command that writes a row or probes the site
	 * calls this FIRST, before any capability check. Passing WP-CLI's own
	 * `--user=<id|login>` still overrides this and is still subject to the
	 * capability checks that follow.
	 */
	public static function ensure_admin_user(): void {
		if ( get_current_user_id() > 0 ) {
			return;
		}

		$ids = get_users(
			array(
				'role__in' => array( 'administrator' ),
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'number'   => 1,
				'fields'   => 'ID',
			)
		);

		if ( array() === $ids ) {
			\WP_CLI::warning( 'No --user was given and no administrator account exists; this may fail permission checks, and probes (if any) will run unauthenticated.' );
			return;
		}

		wp_set_current_user( (int) $ids[0] );
		\WP_CLI::log( sprintf( 'No --user was given; running as administrator #%d.', (int) $ids[0] ) );
	}

	/**
	 * A validated `--format` flag for the three-way table/json/csv commands.
	 *
	 * @param array<string,string> $assoc_args Flags.
	 * @return string
	 */
	public static function require_table_format( array $assoc_args ): string {
		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( ! in_array( $format, array( 'table', 'json', 'csv' ), true ) ) {
			\WP_CLI::error( 'Invalid --format. Use table, json, or csv.' );
		}

		return $format;
	}

	/**
	 * Render rows as CSV, neutralising every cell against spreadsheet
	 * formula injection - every stored field here can originate outside
	 * this site's control (a plugin slug, an initiator name).
	 *
	 * @param array<int,array<string,mixed>> $items  Rows.
	 * @param array<int,string>              $fields Column names, in output order.
	 */
	public static function output_csv( array $items, array $fields ): void {
		$out = fopen( 'php://output', 'w' );

		if ( false === $out ) {
			\WP_CLI::error( 'Could not open output stream.' );
			return;
		}

		// The escape character is passed explicitly: PHP's proprietary
		// backslash escaping is deprecated, and an empty escape is the
		// RFC 4180 behaviour every spreadsheet expects.
		fputcsv( $out, $fields, ',', '"', '' );

		foreach ( $items as $item ) {
			$row = array();

			foreach ( $fields as $field ) {
				$value = $item[ $field ] ?? '';
				$row[] = Csv::neutralise( is_scalar( $value ) ? (string) $value : '' );
			}

			fputcsv( $out, $row, ',', '"', '' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the php://output stream, not a filesystem handle.
		fclose( $out );
	}
}
