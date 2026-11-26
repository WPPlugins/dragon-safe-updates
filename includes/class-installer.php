<?php
/**
 * Database schema installer + activation/deactivation glue.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates the plugin's tables and (de)schedules its cron.
 *
 * `tables()` is kept pure (takes the prefix and charset clause, touches no
 * globals) so the schema can be asserted in unit tests without a database.
 * `activate()`/`deactivate()` are the WordPress-glue entry points, exercised
 * only via wp-env.
 */
class Installer {

	/**
	 * Schema version, stored in `DB_VERSION_OPTION`.
	 */
	const DB_VERSION = '1';

	/**
	 * Option holding the installed schema version.
	 */
	const DB_VERSION_OPTION = 'dragonsafeupdates_db_version';

	/**
	 * Option holding the shared secret used to authenticate scrape/probe
	 * requests (Task 4+).
	 */
	const SECRET_OPTION = 'dragonsafeupdates_secret';

	/**
	 * Option holding the absolute path of the snapshot storage directory.
	 * Left empty here; Task 2 resolves and fills in the real path.
	 */
	const STORAGE_DIR_OPTION = 'dragonsafeupdates_storage_dir';

	/**
	 * Daily maintenance cron hook (retention, watch-window sweeps, etc.,
	 * added by later tasks).
	 */
	const DAILY_HOOK = 'dragonsafeupdates_daily';

	/**
	 * Basenames of the six tables this plugin owns, without the site prefix.
	 *
	 * `tables()` is keyed by exactly these; `Table_Detector` reads them so no
	 * package can ever be credited with owning them.
	 *
	 * @var array<int,string>
	 */
	public const TABLE_BASENAMES = array( 'dsu_updates', 'dsu_snapshots', 'dsu_versions', 'dsu_fatals', 'dsu_jobs', 'dsu_job_log' );

	/**
	 * The CREATE TABLE statements for all six tables, keyed by basename.
	 *
	 * Pure: no `$wpdb`, no option reads, so the schema is unit-testable
	 * without a database.
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The `$wpdb->get_charset_collate()` clause.
	 * @return array<string,string>
	 */
	public static function tables( string $prefix, string $charset_collate ): array {
		return array(
			'dsu_updates'   => self::updates_sql( $prefix, $charset_collate ),
			'dsu_snapshots' => self::snapshots_sql( $prefix, $charset_collate ),
			'dsu_versions'  => self::versions_sql( $prefix, $charset_collate ),
			'dsu_fatals'    => self::fatals_sql( $prefix, $charset_collate ),
			'dsu_jobs'      => self::jobs_sql( $prefix, $charset_collate ),
			'dsu_job_log'   => self::job_log_sql( $prefix, $charset_collate ),
		);
	}

	/**
	 * One row per update run: what changed, what the probes/attribution
	 * found, and how to restore it.
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The charset/collate clause.
	 * @return string
	 */
	private static function updates_sql( string $prefix, string $charset_collate ): string {
		$table = $prefix . 'dsu_updates';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id char(32) NOT NULL,
			type varchar(20) NOT NULL,
			slug varchar(191) NOT NULL,
			from_version varchar(64) NULL,
			to_version varchar(64) NULL,
			path varchar(191) NULL,
			initiated_by varchar(64) NULL,
			started_at datetime NULL,
			finished_at datetime NULL,
			verdict varchar(20) NULL,
			confidence varchar(20) NULL,
			attributed_to varchar(191) NULL,
			attribution_strategy varchar(32) NULL,
			probes longtext NULL,
			baseline longtext NULL,
			risk longtext NULL,
			options_diff longtext NULL,
			tables_diff longtext NULL,
			restore_steps longtext NULL,
			snapshot_id bigint(20) unsigned NULL,
			skin_message text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY slug_type (slug,type),
			KEY verdict (verdict),
			KEY created_at (created_at)
		) {$charset_collate};";
	}

	/**
	 * One row per snapshot taken (files + owned tables + options), before an
	 * update runs.
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The charset/collate clause.
	 * @return string
	 */
	private static function snapshots_sql( string $prefix, string $charset_collate ): string {
		$table = $prefix . 'dsu_snapshots';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL,
			slug varchar(191) NOT NULL,
			version varchar(64) NULL,
			created_at datetime NOT NULL,
			files_path varchar(255) NULL,
			files_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			files_sha256 char(64) NULL,
			files_retained tinyint(1) NOT NULL DEFAULT 0,
			tables longtext NULL,
			options_path varchar(255) NULL,
			options_retained tinyint(1) NOT NULL DEFAULT 0,
			pinned tinyint(1) NOT NULL DEFAULT 0,
			reason varchar(20) NOT NULL DEFAULT 'update',
			run_id char(32) NULL,
			PRIMARY KEY  (id),
			KEY slug_type (slug,type),
			KEY created_at (created_at)
		) {$charset_collate};";
	}

	/**
	 * Every version of every plugin/theme ever seen, so a held (known-bad)
	 * version can be flagged before it is offered again.
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The charset/collate clause.
	 * @return string
	 */
	private static function versions_sql( string $prefix, string $charset_collate ): string {
		$table = $prefix . 'dsu_versions';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL,
			slug varchar(191) NOT NULL,
			version varchar(64) NOT NULL,
			first_seen datetime NOT NULL,
			held tinyint(1) NOT NULL DEFAULT 0,
			hold_reason varchar(191) NULL,
			held_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY type_slug_version (type,slug,version)
		) {$charset_collate};";
	}

	/**
	 * De-duplicated fatal errors seen during the watch window, so a repeat
	 * fatal is counted rather than logged again.
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The charset/collate clause.
	 * @return string
	 */
	private static function fatals_sql( string $prefix, string $charset_collate ): string {
		$table = $prefix . 'dsu_fatals';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_hash char(64) NOT NULL,
			type varchar(20) NULL,
			file varchar(255) NULL,
			line int(10) unsigned NULL,
			message text NULL,
			attributed_type varchar(20) NULL,
			attributed_slug varchar(191) NULL,
			request_kind varchar(32) NULL,
			count int(10) unsigned NOT NULL DEFAULT 1,
			first_seen datetime NOT NULL,
			last_seen datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY message_hash (message_hash)
		) {$charset_collate};";
	}

	/**
	 * Job queue (Migrate's `dmg_jobs` schema, renamed).
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The charset/collate clause.
	 * @return string
	 */
	private static function jobs_sql( string $prefix, string $charset_collate ): string {
		$table = $prefix . 'dsu_jobs';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(32) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			config longtext NOT NULL,
			cursor_state longtext NOT NULL,
			rows_done bigint(20) unsigned NOT NULL DEFAULT 0,
			rows_total bigint(20) unsigned NOT NULL DEFAULT 0,
			batch_size int(10) unsigned NOT NULL DEFAULT 500,
			locked_until datetime NULL,
			lock_token varchar(32) NULL,
			message text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset_collate};";
	}

	/**
	 * Job log (Migrate's `dmg_job_log` schema, renamed).
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The charset/collate clause.
	 * @return string
	 */
	private static function job_log_sql( string $prefix, string $charset_collate ): string {
		$table = $prefix . 'dsu_job_log';

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			level varchar(10) NOT NULL DEFAULT 'info',
			message text NOT NULL,
			context longtext NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY job_id (job_id)
		) {$charset_collate};";
	}

	/**
	 * Activation: create/update the tables, seed the storage-dir placeholder
	 * and shared secret, and schedule the daily maintenance cron.
	 */
	public static function activate(): void {
		global $wpdb;

		// Multisite is not supported in 1.0 (spec 1.11, amended 2026-09-21):
		// the store, the loader and the options snapshot are all per-site
		// designs. Refused the way core's own requirements checks refuse,
		// before a single table, option or schedule exists.
		if ( ! self::is_supported() ) {
			if ( ! function_exists( 'deactivate_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			deactivate_plugins( DRAGONSAFEUPDATES_PLUGIN_BASENAME );

			wp_die(
				esc_html( self::multisite_message() ),
				esc_html__( 'Dragon Safe Updates', 'dragon-safe-updates' ),
				array( 'back_link' => true )
			);
		}

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( array_values( self::tables( $wpdb->prefix, $wpdb->get_charset_collate() ) ) );

		// Placeholder only: Task 2 resolves the real storage path and fills this in.
		if ( false === get_option( self::STORAGE_DIR_OPTION, false ) ) {
			update_option( self::STORAGE_DIR_OPTION, '' );
		}

		if ( ! get_option( self::SECRET_OPTION ) ) {
			update_option( self::SECRET_OPTION, bin2hex( random_bytes( 32 ) ) );
		}

		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			$scheduled = wp_schedule_event( time(), 'daily', self::DAILY_HOOK );

			if ( true !== $scheduled ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Activation has no screen of its own; Site Health reports the missing schedule too.
				error_log( 'Dragon Safe Updates: the daily maintenance job could not be scheduled.' );
			}
		}

		// dbDelta() reports nothing useful when a CREATE is refused, so ask
		// the database. The schema version is stamped only over a schema
		// that is really there; without the stamp the next activation tries
		// again, and Site Health names what is missing meanwhile.
		$missing = self::missing_tables( $wpdb );

		if ( array() === $missing ) {
			update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		} else {
			delete_option( self::DB_VERSION_OPTION );

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- See above.
			error_log( 'Dragon Safe Updates: these tables could not be created: ' . implode( ', ', $missing ) );
		}

		// Best effort: a failure here just means Mu_Manager::status() reports
		// 'unwritable', surfaced on the settings screen a later task adds.
		Mu_Manager::install();
	}

	/**
	 * This plugin's tables that do not exist, by full name.
	 *
	 * @param \wpdb $wpdb Database object.
	 * @return array<int,string>
	 */
	public static function missing_tables( \wpdb $wpdb ): array {
		$missing = array();

		foreach ( self::TABLE_BASENAMES as $basename ) {
			$table = $wpdb->prefix . $basename;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table exists right now is the whole question.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			// Compared the way MySQL can report it: with
			// `lower_case_table_names` set, a prefix holding a capital comes
			// back lower-cased, and the table is there all the same.
			if ( ! is_string( $found ) || 0 !== strcasecmp( $found, $table ) ) {
				$missing[] = $table;
			}
		}

		return $missing;
	}

	/**
	 * Whether this install is one the plugin supports. False on multisite,
	 * and only there: `is_multisite()` is false on every single site.
	 */
	public static function is_supported(): bool {
		return ! is_multisite();
	}

	/**
	 * Start the plugin, or on multisite do nothing but explain why not.
	 *
	 * A site can find the plugin active on multisite without ever passing
	 * through `activate()`: network-activated by WP-CLI with `--skip-plugins`
	 * semantics, carried over when a single site is converted, or listed in
	 * `active_sitewide_plugins` by hand. No upgrader hook, cron job or AJAX
	 * handler is wired there.
	 *
	 * @param callable $start Builds and returns the running plugin.
	 * @return mixed `$start`'s return value, or null when unsupported.
	 */
	public static function boot( callable $start ) {
		if ( self::is_supported() ) {
			return $start();
		}

		// Said once, where it can be acted on: under this plugin's own row on
		// the Plugins screen, not as an admin notice on every screen.
		add_action( 'after_plugin_row_' . DRAGONSAFEUPDATES_PLUGIN_BASENAME, array( __CLASS__, 'multisite_notice' ) );

		return null;
	}

	/**
	 * The message shown under the plugin's row on the Plugins screen on
	 * multisite, instead of running.
	 */
	public static function multisite_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<tr class="plugin-update-tr active"><td colspan="4" class="plugin-update colspanchange"><div class="notice inline notice-error notice-alt"><p>%s</p></div></td></tr>',
			esc_html( self::multisite_message() )
		);
	}

	/**
	 * Why the plugin will not run on multisite.
	 */
	private static function multisite_message(): string {
		return __( 'Dragon Safe Updates does not support multisite in this version, so it is not running and is not protecting updates on this network. Please deactivate it.', 'dragon-safe-updates' );
	}

	/**
	 * Deactivation: unschedule the daily cron and remove our mu-plugins
	 * loader, which would otherwise keep running on every request for a
	 * plugin that is switched off. Reactivation installs it again. Tables,
	 * options and snapshots are left intact - removed only via
	 * `uninstall.php`, and only when opted in.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::DAILY_HOOK );

		try {
			Mu_Manager::remove_own();
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A deactivation must never fail over a leftover file; the log is the only place to say so.
			error_log( 'Dragon Safe Updates: could not remove the mu-plugins loader on deactivation: ' . $e->getMessage() );
		}
	}
}
