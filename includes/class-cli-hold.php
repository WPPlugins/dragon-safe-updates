<?php
/**
 * `wp dragon-safe-updates hold` commands.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registered as the `dragon-safe-updates hold` container command (see
 * `CLI::register()`), so each public method here is
 * `wp dragon-safe-updates hold <method>`.
 */
class CLI_Hold {

	/**
	 * Field set `list` renders.
	 */
	const FIELDS = array( 'type', 'slug', 'version', 'hold_reason', 'held_at' );

	/**
	 * List versions Dragon Safe Updates refuses to install after a rollback.
	 *
	 * WordPress still lists these updates and still shows them as available.
	 * Safe Updates refuses to install them, automatically or by hand, until
	 * the hold is cleared with `hold clear`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates hold list
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags (unused).
	 */
	public function list( $args, $assoc_args ): void {
		unset( $args, $assoc_args );

		$items = CLI_Format::held_rows( Plugin::get_instance()->versions()->held_list() );

		if ( array() === $items ) {
			\WP_CLI::success( 'No held versions.' );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $items, self::FIELDS );
	}

	/**
	 * Clear the hold on a package, so its updates install again.
	 *
	 * The version was never hidden - WordPress went on listing it
	 * throughout. What changes is that Safe Updates stops refusing it.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Plugin directory slug or theme stylesheet.
	 *
	 * [--type=<type>]
	 * : `plugin` or `theme`. Default: plugin.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates hold clear akismet
	 *
	 * @param array<int,string>    $args       Positional args: the slug.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function clear( $args, $assoc_args ): void {
		$slug = isset( $args[0] ) ? sanitize_text_field( $args[0] ) : '';

		if ( '' === $slug ) {
			\WP_CLI::error( 'Provide a slug to clear.' );
		}

		$type = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'type', 'plugin' );

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			\WP_CLI::error( 'Invalid --type. Use plugin or theme.' );
		}

		CLI_Support::ensure_admin_user();
		CLI_Support::require_cap( 'theme' === $type ? 'update_themes' : 'update_plugins' );

		$versions = Plugin::get_instance()->versions();

		if ( ! $versions->clear( $type, $slug ) ) {
			if ( $versions->is_holding( $type, $slug ) ) {
				\WP_CLI::error( sprintf( 'The hold for %1$s %2$s could not be cleared: the database write failed.', $type, $slug ) );
			}

			\WP_CLI::success( sprintf( 'Nothing was held back for %1$s %2$s.', $type, $slug ) );

			return;
		}

		\WP_CLI::success( sprintf( 'Cleared the hold for %1$s %2$s: its updates will be installed like any other.', $type, $slug ) );
	}
}
