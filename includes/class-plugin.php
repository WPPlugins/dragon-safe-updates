<?php
/**
 * Main plugin class.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton that owns the plugin's components and wires up its hooks.
 *
 * Task 1 only had `Settings`. Task 5 adds `storage()` and `snapshots()`.
 * Task 10 adds `versions()`. Task 11 adds `updates()`, `hooks()`,
 * `snapshot()` and `prober()`, and registers the upgrader hooks. Task 12
 * adds `watch()`, hooks its `wp_should_handle_php_error` fatal capture, and
 * runs its daily purge. Task 14 adds `jobs()` and `queue()`, wires the AJAX
 * handlers, and adds the job store's own housekeeping to daily maintenance.
 * Task 15 registers the admin screen, its actions, its notices and the
 * dashboard widget, in admin requests only.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Settings accessor.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Storage accessor.
	 *
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * Snapshot row store.
	 *
	 * @var Snapshot_Store
	 */
	private Snapshot_Store $snapshots;

	/**
	 * Version first-seen/held tracking.
	 *
	 * @var Versions
	 */
	private Versions $versions;

	/**
	 * Update row store.
	 *
	 * @var Updates_Store
	 */
	private Updates_Store $updates;

	/**
	 * Snapshot facade.
	 *
	 * @var Snapshot
	 */
	private Snapshot $snapshot;

	/**
	 * The engine that hooks into the core upgrader.
	 *
	 * @var Upgrader_Hooks
	 */
	private Upgrader_Hooks $hooks;

	/**
	 * Watch window: runtime fatal capture, correlation and paused packages.
	 *
	 * @var Watch
	 */
	private Watch $watch;

	/**
	 * Site Health tests.
	 *
	 * @var Site_Health
	 */
	private Site_Health $site_health;

	/**
	 * Job queue store (`dsu_jobs`/`dsu_job_log`).
	 *
	 * @var Job_Store
	 */
	private Job_Store $jobs;

	/**
	 * The "Update safely" queue.
	 *
	 * @var Queue_Handler
	 */
	private Queue_Handler $queue;

	/**
	 * The run lock, shared by the queue and by a manual rollback: one
	 * instance, one option, so the two can never both be swapping a
	 * package's files at the same time.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * AJAX handlers.
	 *
	 * @var Ajax
	 */
	private Ajax $ajax;

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Get the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		global $wpdb;

		$this->wpdb      = $wpdb;
		$this->settings  = new Settings();
		$this->storage   = new Storage();
		$this->snapshots = new Snapshot_Store( $wpdb );
		$this->versions  = new Versions( $wpdb );
		$this->updates   = new Updates_Store( $wpdb );
		$this->snapshot  = new Snapshot( $this->storage, $this->settings, $this->snapshots, $wpdb );
		$this->watch     = new Watch( $wpdb, $this->updates, $this->snapshots );

		$this->site_health = new Site_Health( $this->settings, $this->updates, $this->snapshots, $this->watch );

		$this->jobs  = new Job_Store( $wpdb );
		$this->lock  = new Lock( $wpdb );
		$this->queue = new Queue_Handler( $this->jobs, $this->lock, $this->updates, null, null, $this->versions );
		$this->ajax  = new Ajax( $this->queue, $this->jobs, $this->updates, $this->settings, $this->storage );

		$this->hooks = new Upgrader_Hooks(
			array(
				'wpdb'      => $wpdb,
				'settings'  => $this->settings,
				'snapshots' => $this->snapshots,
				'snapshot'  => $this->snapshot,
				'updates'   => $this->updates,
				'versions'  => $this->versions,
				'rollback'  => new Rollback( $this->snapshot, $this->snapshots, $wpdb ),
				'emails'    => new Emails( $this->settings, $this->updates ),
			)
		);

		// Belt and braces behind `Installer::boot()`: on multisite nothing is
		// wired, whoever constructed this.
		if ( ! Installer::is_supported() ) {
			return;
		}

		$this->init_hooks();
	}

	/**
	 * Wire up plugin components.
	 *
	 * The probe component is added here by a later task as its class lands.
	 */
	private function init_hooks(): void {
		add_action( Installer::DAILY_HOOK, array( $this, 'run_daily_maintenance' ) );

		// A plugin update never runs the activation hook, so the loader in
		// mu-plugins is brought up to this version here.
		add_action( 'admin_init', array( $this, 'refresh_loader' ) );

		$this->hooks->register();
		$this->ajax->init_hooks();

		CLI::register();
		Abilities::register();
		Bridges::register();

		if ( DRAGONSAFEUPDATES_WPORG_LISTED ) {
			( new Review_Prompt() )->init_hooks();
		}

		add_filter( 'wp_should_handle_php_error', array( $this->watch, 'watch_php_error' ), 10, 2 );

		add_filter( 'site_status_tests', array( $this->site_health, 'register' ) );

		// The notice cache has to be invalidated on every request, not just
		// admin ones: an automatic update runs in a cron request.
		Admin_Notices::register_invalidation();

		if ( is_admin() ) {
			Admin::register();
		}

		// First-seen tracking READS the update transients; it never filters
		// them (spec 1.8, amended 2026-09-21). Priority 20 on every one of
		// these: core hooks its own `wp_update_plugins`/`wp_update_themes`
		// refresh onto the same admin-load hooks at 10, so anything earlier
		// would read the set core is about to replace.
		$dragonsafeupdates_observe = function (): void {
			$this->versions->observe_current();
		};

		foreach ( array( 'wp_update_plugins', 'wp_update_themes', 'load-update-core.php', 'load-plugins.php', 'load-themes.php' ) as $dragonsafeupdates_hook ) {
			add_action( $dragonsafeupdates_hook, $dragonsafeupdates_observe, 20 );
		}

		// Only the Plugins screen draws a plugin's update row, and it draws
		// it from two places: `load-plugins.php` for the screen itself, and
		// `wp_ajax_search_plugins()` for the search box on it, which calls
		// `wp_plugin_update_rows()` of its own accord because
		// `load-plugins.php` never fires on that request. Those are the only
		// two places `in_plugin_update_message-{$file}` is ever fired - the
		// Updates screen builds its own list and never fires it at all.
		//
		// Priority 0 on the AJAX hook, because core adds its own handler at
		// 1 (wp-admin/admin-ajax.php), and ours has to have registered the
		// per-file message before that handler renders the rows.
		$dragonsafeupdates_row_messages = function (): void {
			$this->versions->register_row_messages();
		};

		add_action( 'load-plugins.php', $dragonsafeupdates_row_messages, 20 );
		add_action( 'wp_ajax_search-plugins', $dragonsafeupdates_row_messages, 0 );

		add_filter(
			'upgrader_pre_download',
			function ( $reply, $package, $upgrader, $hook_extra ) {
				return $this->versions->filter_pre_download( $reply, $package, $upgrader, $hook_extra );
			},
			// Last, so a filter that fetches the package itself cannot
			// answer before the hold has been asked.
			PHP_INT_MAX,
			4
		);
		add_filter(
			'auto_update_plugin',
			function ( $update, $item ) {
				return $this->versions->filter_auto_update( $update, $item, 'plugin' );
			},
			10,
			2
		);
		add_filter(
			'auto_update_theme',
			function ( $update, $item ) {
				return $this->versions->filter_auto_update( $update, $item, 'theme' );
			},
			10,
			2
		);
	}

	/**
	 * Replace this installation's mu-loader when it was written by another
	 * version of the plugin.
	 */
	public function refresh_loader(): void {
		Mu_Manager::refresh_on_upgrade( DRAGONSAFEUPDATES_VERSION );
		$this->purge_unsealed_snapshots();
	}

	/**
	 * Option recording that unencrypted snapshots from before 1.0.3 have
	 * been removed.
	 */
	public const UNSEALED_PURGED_OPTION = 'dragonsafeupdates_unsealed_purged';

	/**
	 * Once per site: remove snapshots written before every snapshot file
	 * was encrypted. The marker is set only when every one went.
	 */
	public function purge_unsealed_snapshots(): void {
		if ( '1' === (string) get_option( self::UNSEALED_PURGED_OPTION, '' ) ) {
			return;
		}

		global $wpdb;

		$wpdb->last_error = '';
		$rows             = $this->snapshots->all();

		// A failed read is not an empty store.
		if ( '' !== (string) $wpdb->last_error ) {
			return;
		}

		$this->snapshot->purge_unsealed( $rows );

		$remaining = $this->snapshots->all();

		if ( '' !== (string) $wpdb->last_error ) {
			return;
		}

		// Done only when every remaining part is readable and sealed: an
		// unreadable or undeletable file keeps the purge pending.
		foreach ( $remaining as $row ) {
			foreach ( Snapshot::part_paths( $row ) as $path ) {
				if ( is_file( $path ) && ( ! is_readable( $path ) || null === Sealed_File::key_id_of( $path ) ) ) {
					return;
				}
			}
		}

		update_option( self::UNSEALED_PURGED_OPTION, '1', false );
	}

	/**
	 * Daily maintenance: prune snapshots past retention, cap `dsu_fatals` at
	 * its retention ring size, fail queue jobs that stopped responding, and
	 * prune finished queue jobs past retention.
	 */
	public function run_daily_maintenance(): void {
		$this->refresh_loader();
		$this->prune_snapshots();

		$this->watch->purge();

		$this->jobs->fail_stale_jobs();
		$this->jobs->prune_finished();
		$this->jobs->prune_orphan_log();

		/**
		 * Filters how much update history is kept.
		 *
		 * @param array{max_rows:int,max_age_days:int} $limits Newest rows kept, and the age in days
		 *                                                     past which a row is dropped. A value
		 *                                                     below 1 switches that limit off.
		 */
		$limits = (array) apply_filters(
			'dragonsafeupdates_history_retention',
			array(
				'max_rows'     => 1000,
				'max_age_days' => 365,
			)
		);

		$this->updates->prune_history( (int) ( $limits['max_rows'] ?? 1000 ), (int) ( $limits['max_age_days'] ?? 365 ), time() );

		try {
			$swept = $this->storage->sweep_tmp( time() );
		} catch ( \Throwable $e ) {
			$swept = array( 'failed' => array() );
		}

		if ( array() !== $swept['failed'] ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The last copy of what was live before a failed restore is gone now; that is worth a line.
			error_log( 'Dragon Safe Updates: removed failed-restore directories older than 7 days: ' . implode( ', ', $swept['failed'] ) );
		}

		try {
			$this->storage->sweep_orphans( $this->snapshot_paths(), time() );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron has no screen to report to.
			error_log( 'Dragon Safe Updates: the orphaned snapshot file sweep failed: ' . $e->getMessage() );
		}

		// Keep the protection level a measured fact: a full preflight a day.
		try {
			Preflight::run( true );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron has no screen to report to.
			error_log( 'Dragon Safe Updates: daily preflight failed: ' . $e->getMessage() );
		}

		try {
			$this->refresh_baseline();
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron has no screen to report to.
			error_log( 'Dragon Safe Updates: the daily baseline could not be taken: ' . $e->getMessage() );
		}
	}

	/**
	 * Prune snapshots past retention (per-package count and total storage
	 * cap), firing `dragonsafeupdates_snapshot_pruned` for each one so
	 * `Bridges` can report it - shared by the daily maintenance cron and the
	 * WP-CLI `snapshots prune` command, so both prune the same way and both
	 * fire the same event.
	 *
	 * @return int[] Ids pruned.
	 */
	public function prune_snapshots(): array {
		$keep_per_package = (int) $this->settings->get( 'retention_per_package' );
		$cap_bytes        = (int) $this->settings->get( 'storage_cap_mb' ) * 1024 * 1024;

		$rows = $this->snapshots->all();

		$rows_by_id = array();

		foreach ( $rows as $row ) {
			$rows_by_id[ (int) ( $row['id'] ?? 0 ) ] = $row;
		}

		$prune_ids = Retention::select_for_prune( $rows, $keep_per_package, $cap_bytes );
		$pruned    = array();

		foreach ( $prune_ids as $id ) {
			$row = $rows_by_id[ $id ] ?? null;

			// Only what was really removed is announced, and returned: a row
			// that would not delete (or that another run already took) has
			// not been pruned by this one.
			if ( ! $this->snapshot->delete( $id ) ) {
				continue;
			}

			$pruned[] = $id;

			/**
			 * Fires after a snapshot is pruned by retention.
			 *
			 * @param int                       $id  The pruned snapshot's id.
			 * @param array<string,mixed>|null $row The snapshot row as it was before deletion, if known.
			 */
			do_action( 'dragonsafeupdates_snapshot_pruned', $id, $row );
		}

		return $pruned;
	}

	/**
	 * Every file the snapshot rows name, for the orphan sweep.
	 *
	 * @return array<int,string>
	 */
	private function snapshot_paths(): array {
		$paths = array();

		foreach ( $this->snapshots->all() as $row ) {
			foreach ( array( 'files_path', 'options_path' ) as $column ) {
				if ( ! empty( $row[ $column ] ) ) {
					$paths[] = (string) $row[ $column ];
				}
			}

			foreach ( (array) ( $row['tables']['candidates'] ?? array() ) as $candidate ) {
				if ( is_array( $candidate ) && ! empty( $candidate['path'] ) ) {
					$paths[] = (string) $candidate['path'];
				}
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Probe the site and keep the reading as the baseline the next update
	 * is compared with.
	 *
	 * The Plugins screen, the Updates screen and WP-CLI all install with
	 * WordPress already in maintenance mode, so an update on those paths can
	 * never measure the site itself first: what it compares with is the
	 * last reading on record. Without one, a home page that 404s or a
	 * server that stops answering after an update cannot be called a
	 * failure. Taking a reading once a day means there is one.
	 *
	 * Skipped while an update queue or a rollback holds the run lock, and
	 * while WordPress is in maintenance mode (as core's own
	 * `wp_is_maintenance_mode()` judges it): neither is the site's normal
	 * state.
	 */
	public function refresh_baseline(): bool {
		if ( wp_is_maintenance_mode() || $this->lock->held( Queue_Handler::LOCK_NAME ) ) {
			return false;
		}

		$targets = Probe_Targets::resolve( $this->settings );

		return Baseline::remember( Prober::run( $targets ), $targets );
	}

	/**
	 * Settings accessor.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Storage accessor.
	 *
	 * @return Storage
	 */
	public function storage(): Storage {
		return $this->storage;
	}

	/**
	 * Snapshot row store accessor.
	 *
	 * @return Snapshot_Store
	 */
	public function snapshots(): Snapshot_Store {
		return $this->snapshots;
	}

	/**
	 * Version first-seen/held tracking accessor.
	 *
	 * @return Versions
	 */
	public function versions(): Versions {
		return $this->versions;
	}

	/**
	 * Update row store accessor.
	 *
	 * @return Updates_Store
	 */
	public function updates(): Updates_Store {
		return $this->updates;
	}

	/**
	 * Upgrader engine accessor.
	 *
	 * @return Upgrader_Hooks
	 */
	public function hooks(): Upgrader_Hooks {
		return $this->hooks;
	}

	/**
	 * Snapshot facade accessor.
	 *
	 * @return Snapshot
	 */
	public function snapshot(): Snapshot {
		return $this->snapshot;
	}

	/**
	 * Watch window accessor.
	 *
	 * @return Watch
	 */
	public function watch(): Watch {
		return $this->watch;
	}

	/**
	 * Site Health tests accessor.
	 *
	 * @return Site_Health
	 */
	public function site_health(): Site_Health {
		return $this->site_health;
	}

	/**
	 * Job queue store accessor.
	 *
	 * @return Job_Store
	 */
	public function jobs(): Job_Store {
		return $this->jobs;
	}

	/**
	 * The "Update safely" queue accessor.
	 *
	 * @return Queue_Handler
	 */
	public function queue(): Queue_Handler {
		return $this->queue;
	}

	/**
	 * The run lock accessor - the SAME instance and the same single option
	 * the queue uses, so a manual rollback and a queue cannot both be
	 * swapping the same package's files at once.
	 *
	 * @return Lock
	 */
	public function lock(): Lock {
		return $this->lock;
	}

	/**
	 * Prober accessor.
	 *
	 * `Prober`'s own entry point is static (`Prober::run()`); this returns an
	 * instance purely so callers that were handed the object can still reach
	 * it, and so the accessor list in spec 1.2 is satisfied.
	 *
	 * @return Prober
	 */
	public function prober(): Prober {
		return new Prober();
	}

	/**
	 * Plugin activation.
	 */
	public function activate(): void {
		Installer::activate();
	}

	/**
	 * Plugin deactivation.
	 */
	public function deactivate(): void {
		Installer::deactivate();
	}
}
