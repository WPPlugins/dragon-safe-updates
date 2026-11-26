<?php
/**
 * Uninstall Dragon Safe Updates.
 *
 * Always removes the mu-plugins loader and the cron hook. Removes the
 * plugin's data - snapshot store, tables, options, transients, user meta -
 * only when "Delete all data on uninstall" is ticked.
 *
 * @package DragonSafeUpdates
 */

// Exit if not called by WordPress uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-uninstaller.php';

\DragonSafeUpdates\Uninstaller::run( __DIR__ );
