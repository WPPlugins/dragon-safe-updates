<?php
/**
 * The WordPress directories this plugin has to know.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Paths class.
 *
 * The only place the plugin reads a WordPress directory constant. A rollback
 * restores another plugin's folder, so it needs the plugins directory itself;
 * core has no function that returns it, and core's own upgrader and
 * `delete_plugins()` use `WP_PLUGIN_DIR` for the same job. Themes go through
 * `get_theme_root()`, uploads through `wp_upload_dir()`, and this plugin's own
 * files through `DRAGONSAFEUPDATES_PLUGIN_DIR` (`plugin_dir_path( __FILE__ )`).
 */
final class Paths {

	/**
	 * The plugins directory, with no trailing slash.
	 *
	 * Deliberately not derived from this plugin's own `__FILE__`: PHP resolves
	 * symlinks in `__FILE__`, so a symlinked install would point a restore at
	 * the wrong directory.
	 */
	public static function plugins_root(): string {
		return rtrim( (string) WP_PLUGIN_DIR, '/\\' );
	}

	/**
	 * The must-use plugins directory, with no trailing slash, where the
	 * fatal-error loader is installed.
	 */
	public static function mu_plugins_root(): string {
		return rtrim( (string) WPMU_PLUGIN_DIR, '/\\' );
	}

	/**
	 * The content directory, with no trailing slash. Read only to find core's
	 * own `upgrade-temp-backup/` folder for the package being updated.
	 */
	public static function content_root(): string {
		return rtrim( (string) WP_CONTENT_DIR, '/\\' );
	}

	/**
	 * The WordPress root, with no trailing slash. Read only to tell core's own
	 * files from a package's in a fatal error's file path; nothing is written
	 * under it.
	 */
	public static function core_root(): string {
		return rtrim( (string) ABSPATH, '/\\' );
	}

	/**
	 * Core's `wp-includes` directory, with no trailing slash. Read only to
	 * tell core's own files from a package's.
	 */
	public static function includes_root(): string {
		return self::core_root() . '/' . WPINC;
	}
}
