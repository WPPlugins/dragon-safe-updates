<?php
/**
 * Plugin Name: Dragon Safe Updates
 * Description: Snapshots every plugin and theme update, tests the site afterwards, and rolls the update back automatically when the test shows real breakage.
 * Version: 1.0.3
 * Requires at least: 6.6
 * Requires PHP: 8.0
 * Author: Dragon Core
 * Author URI: https://dragoncore.ltd
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dragon-safe-updates
 * Domain Path: /languages
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants.
define( 'DRAGONSAFEUPDATES_VERSION', '1.0.3' );
define( 'DRAGONSAFEUPDATES_PLUGIN_FILE', __FILE__ );
define( 'DRAGONSAFEUPDATES_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DRAGONSAFEUPDATES_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DRAGONSAFEUPDATES_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// The review prompt links to this plugin's WordPress.org reviews page, which
// does not exist until the listing is approved. Flipped true in the first
// release after approval.
define( 'DRAGONSAFEUPDATES_WPORG_LISTED', false );

// Load classes.
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-paths.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-installer.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-labels.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-settings.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-file-walker.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-vault.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-sealed-file.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-storage.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-manifest.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-zipper.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-sql-splitter.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-sql-writer.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-table-detector.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-table-dump.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-options-snapshot.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-options-diff.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-core-literals.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-redactor.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-risk-rules.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-risk-scanner.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-snapshot-store.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-retention.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-snapshot.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-scrape-key.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-probe-result.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-probe-targets.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-opcache.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-verdict.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-attribution.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-prober.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-baseline.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-versions.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-token.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-mu-manager.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-run.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-package-context.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-updates-store.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-skin-messages.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-rollback.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-emails.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-upgrader-hooks.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-watch.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-preflight.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-site-health.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-job-store.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-lock.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-queue-handler.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-ajax.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-admin.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-admin-actions.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-admin-notices.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-dashboard-widget.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/admin/class-tab-updates.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/admin/class-tab-history.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/admin/class-tab-snapshots.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/admin/class-tab-probes.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/admin/class-tab-settings.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-csv.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-cli-format.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-manual-rollback.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-abilities.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-bridges.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-cli-support.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-cli-snapshots.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-cli-hold.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-cli.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-review-prompt.php';
require_once DRAGONSAFEUPDATES_PLUGIN_DIR . 'includes/class-plugin.php';

/**
 * Plugin activation.
 */
function dragonsafeupdates_activate(): void {
	// Straight to the installer: it refuses multisite before anything is
	// built, and needs nothing from the running plugin.
	Installer::activate();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\dragonsafeupdates_activate' );

/**
 * Plugin deactivation.
 */
function dragonsafeupdates_deactivate(): void {
	Installer::deactivate();
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\dragonsafeupdates_deactivate' );

/**
 * Initialize plugin.
 */
function dragonsafeupdates_init(): void {
	Installer::boot( array( Plugin::class, 'get_instance' ) );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\dragonsafeupdates_init' );

/**
 * Add a "Safe Updates" link to the plugin row, pointing at the plugin's own
 * Dashboard submenu screen.
 *
 * @param array $links Plugin action links.
 * @return array Modified links.
 */
function dragonsafeupdates_plugin_action_links( array $links ): array {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'index.php?page=dragon-safe-updates' ) ),
		esc_html__( 'Safe Updates', 'dragon-safe-updates' )
	);
	array_unshift( $links, $settings_link );

	return $links;
}
add_filter( 'plugin_action_links_' . DRAGONSAFEUPDATES_PLUGIN_BASENAME, __NAMESPACE__ . '\dragonsafeupdates_plugin_action_links' );
