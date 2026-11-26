<?php
/**
 * Admin UI: Dashboard -> Safe Updates.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

use DragonSafeUpdates\Admin\Tab_History;
use DragonSafeUpdates\Admin\Tab_Probes;
use DragonSafeUpdates\Admin\Tab_Settings;
use DragonSafeUpdates\Admin\Tab_Snapshots;
use DragonSafeUpdates\Admin\Tab_Updates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the menu entry, the asset enqueue, the tab shell and the shared
 * presentation helpers. Every state change lives in `Admin_Actions`; every
 * per-tab data shape lives in its own `Admin\Tab_*` class, so this file stays
 * the screen's frame rather than its contents.
 *
 * Views receive exactly one variable, `$dragonsafeupdates_view`, and are
 * responsible for escaping every value in it: package slugs, probe messages,
 * option names, file paths and skin lines all originate outside this plugin.
 */
class Admin {

	/**
	 * Admin page slug.
	 */
	const PAGE_SLUG = 'dragon-safe-updates';

	/**
	 * History rows per page.
	 */
	const PER_PAGE = 25;

	/**
	 * Screen ids, beyond our own, that get this plugin's assets and notices.
	 *
	 * @var array<int,string>
	 */
	const EXTRA_SCREENS = array( 'plugins', 'themes', 'update-core', 'dashboard' );

	/**
	 * The hook suffix `add_dashboard_page()` returned, used to scope the
	 * asset enqueue and the notices to this screen.
	 *
	 * @var string
	 */
	private static string $hook_suffix = '';

	/**
	 * Memoised `Preflight::quick()` result. `quick()` re-reads the mu-loader
	 * file and writes its status option on every call, and four different
	 * consumers (banner, settings panel, widget, notice) want it in one
	 * request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $preflight = null;

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 2 );

		Admin_Actions::register();
		Admin_Notices::register();
		Dashboard_Widget::register();
	}

	/**
	 * Register the Dashboard submenu page.
	 */
	public static function register_menu(): void {
		self::$hook_suffix = (string) add_dashboard_page(
			__( 'Dragon Safe Updates', 'dragon-safe-updates' ),
			__( 'Safe Updates', 'dragon-safe-updates' ),
			'update_plugins',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Whether the given hook suffix is this plugin's own screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return bool
	 */
	public static function is_our_screen( string $hook ): bool {
		return '' !== self::$hook_suffix && $hook === self::$hook_suffix;
	}

	/**
	 * Enqueue the kit and this plugin's assets - on our own screen, the
	 * Plugins and Themes screens, the Updates screen and the Dashboard, and
	 * nowhere else.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		$ours   = self::is_our_screen( $hook );
		$rows   = in_array( $hook, array( 'plugins.php', 'themes.php' ), true );
		$others = $ours || $rows || in_array( $hook, array( 'update-core.php', 'index.php' ), true );

		if ( ! $others ) {
			return;
		}

		wp_enqueue_style(
			'dragon-safe-updates-ui',
			DRAGONSAFEUPDATES_PLUGIN_URL . 'admin/css/dragon-ui.css',
			array(),
			DRAGONSAFEUPDATES_VERSION
		);

		wp_enqueue_style(
			'dragon-safe-updates-admin',
			DRAGONSAFEUPDATES_PLUGIN_URL . 'admin/css/admin.css',
			array( 'dragon-safe-updates-ui' ),
			DRAGONSAFEUPDATES_VERSION
		);

		if ( $rows ) {
			wp_enqueue_script(
				'dragon-safe-updates-plugins-screen',
				DRAGONSAFEUPDATES_PLUGIN_URL . 'admin/js/plugins-screen.js',
				array( 'jquery', 'updates' ),
				DRAGONSAFEUPDATES_VERSION,
				true
			);

			wp_localize_script( 'dragon-safe-updates-plugins-screen', 'dragonSafeUpdatesRows', self::script_data() );
		}

		if ( ! $ours ) {
			return;
		}

		wp_enqueue_script(
			'dragon-safe-updates-admin',
			DRAGONSAFEUPDATES_PLUGIN_URL . 'admin/js/admin.js',
			array(),
			DRAGONSAFEUPDATES_VERSION,
			true
		);

		wp_localize_script( 'dragon-safe-updates-admin', 'dragonSafeUpdates', self::script_data() );
	}

	/**
	 * The data both scripts read: endpoint, nonce and every string they
	 * render.
	 *
	 * @return array<string,mixed>
	 */
	private static function script_data(): array {
		return array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( Ajax::NONCE ),
			'historyUrl'   => self::url( array( 'tab' => 'history' ) ),
			'tickInterval' => 500,
			'strings'      => array(
				'stageSnapshot'   => __( 'Snapshot', 'dragon-safe-updates' ),
				'stageInstall'    => __( 'Install', 'dragon-safe-updates' ),
				'stageProbes'     => __( 'Probes', 'dragon-safe-updates' ),
				'stageVerdict'    => __( 'Verdict', 'dragon-safe-updates' ),
				'waiting'         => __( 'Waiting', 'dragon-safe-updates' ),
				'running'         => __( 'Running', 'dragon-safe-updates' ),
				'done'            => __( 'Done', 'dragon-safe-updates' ),
				'starting'        => __( 'Starting the queue', 'dragon-safe-updates' ),
				'cancelling'      => __( 'Stopping after the current package', 'dragon-safe-updates' ),
				'cancelled'       => __( 'Queue stopped.', 'dragon-safe-updates' ),
				'finished'        => __( 'Queue finished.', 'dragon-safe-updates' ),
				'selectSomething' => __( 'Choose at least one update first.', 'dragon-safe-updates' ),
				'requestFailed'   => __( 'The request could not be completed. Reload the page and try again.', 'dragon-safe-updates' ),
				'credentials'     => __( 'This site needs filesystem credentials to install updates. They are used for this queue only and are never stored.', 'dragon-safe-updates' ),
				'previewing'      => __( 'Reading the new package', 'dragon-safe-updates' ),
				'noSignals'       => __( 'No risk signals.', 'dragon-safe-updates' ),
				'disclaimer'      => Labels::risk_disclaimer(),
				'probing'         => __( 'Probing', 'dragon-safe-updates' ),
				'retesting'       => __( 'Re-testing', 'dragon-safe-updates' ),
				'viewHistory'     => __( 'View in History', 'dragon-safe-updates' ),
				'tested'          => __( 'Tested by Safe Updates', 'dragon-safe-updates' ),
				/* translators: 1: queue stage name, e.g. "Snapshot", 2: its state, e.g. "Running". */
				'stageState'      => __( '%1$s %2$s', 'dragon-safe-updates' ),
				/* translators: 1: scrape marker state, 2: duration in milliseconds. */
				'probeLine'       => __( '%1$s, %2$s ms', 'dragon-safe-updates' ),
				'noResponse'      => Labels::hard_reason( 'no_response' ),
			),
			'targets'      => Labels::target_labels(),
			'riskCodes'    => Labels::risk_codes(),
			'scrapes'      => Labels::scrapes(),
			'probeErrors'  => Labels::probe_errors(),
			// The JS renders a verdict pill without a round trip, so it needs
			// the same labels the PHP side prints rather than the raw column
			// value.
			'verdicts'     => self::verdict_choices(),
		);
	}

	/**
	 * The tab list.
	 *
	 * @return array<string,string> Tab slug => label.
	 */
	public static function tabs(): array {
		$tabs = array(
			'updates'   => __( 'Updates', 'dragon-safe-updates' ),
			'history'   => __( 'History', 'dragon-safe-updates' ),
			'snapshots' => __( 'Snapshots', 'dragon-safe-updates' ),
			'probes'    => __( 'Probes', 'dragon-safe-updates' ),
			'settings'  => __( 'Settings', 'dragon-safe-updates' ),
		);

		/**
		 * Filters the Safe Updates tab list.
		 *
		 * Frozen Pro seam: an add-on appends its slug and label here and
		 * renders it through `dragonsafeupdates_admin_tab_<slug>`.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,string> $tabs Tab slug => label.
		 */
		return (array) apply_filters( 'dragonsafeupdates_settings_tabs', $tabs );
	}

	/**
	 * Render the page shell and the active tab.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'dragon-safe-updates' ) );
		}

		$tabs = self::tabs();

		// This screen lists what WordPress is offering, so it is also a good
		// moment to record first-seen for it. `observe_current()` logs and
		// swallows its own failures.
		Plugin::get_instance()->versions()->observe_current();

		// The first view with no full preflight on record (or one older than
		// a day) runs one, so the level this screen shows was measured
		// rather than assumed. One loopback request, at most once a day, and
		// `run_first_view()` records the attempt before it makes it.
		if ( Preflight::needs_full( time() ) ) {
			try {
				Preflight::run_first_view( time() );
				self::forget_preflight();
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'updates';

		// Validated before the slug is ever interpolated into a hook name,
		// so a crafted `?tab=` cannot pick which action fires.
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'updates';
		}

		$dragonsafeupdates_view = array(
			'tabs'   => $tabs,
			'active' => $active,
			'notice' => self::current_notice(),
		);

		require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/page.php';
	}

	/**
	 * Render one tab's body.
	 *
	 * @param string $tab Active tab slug, already validated against `tabs()`.
	 */
	public static function render_tab( string $tab ): void {
		switch ( $tab ) {
			case 'history':
				$dragonsafeupdates_view = Tab_History::view_data();
				require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/history.php';
				break;

			case 'snapshots':
				$dragonsafeupdates_view = Tab_Snapshots::view_data();
				require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/snapshots.php';
				break;

			case 'probes':
				$dragonsafeupdates_view = Tab_Probes::view_data();
				require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/probes.php';
				break;

			case 'settings':
				$dragonsafeupdates_view = Tab_Settings::view_data();
				require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/settings.php';
				break;

			case 'updates':
				$dragonsafeupdates_view = Tab_Updates::view_data();
				require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/updates.php';
				break;

			default:
				/**
				 * Renders a tab added through `dragonsafeupdates_settings_tabs`.
				 *
				 * Frozen Pro seam.
				 *
				 * @since 1.0.0
				 */
				do_action( 'dragonsafeupdates_admin_tab_' . $tab );
				break;
		}
	}

	/**
	 * This screen's URL, optionally with extra query args.
	 *
	 * @param array<string,string|int> $args Extra query args.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'index.php' ) );
	}

	/**
	 * The URL every `admin_post_*` form on this screen submits to.
	 *
	 * @return string
	 */
	public static function post_url(): string {
		return admin_url( 'admin-post.php' );
	}

	/**
	 * The memoised protection reading for this request.
	 *
	 * @return array<string,mixed>
	 */
	public static function preflight(): array {
		if ( null === self::$preflight ) {
			self::$preflight = Preflight::quick();
		}

		return self::$preflight;
	}

	/**
	 * Forget the memoised protection reading - used after an action that
	 * changes it (mu-loader install/remove, a forced re-check).
	 */
	public static function forget_preflight(): void {
		self::$preflight = null;
	}

	/**
	 * The protection level, its label and its reasons, in one array every
	 * surface that reports on it can hand straight to a view.
	 *
	 * @return array{level:string,level_label:string,reasons:array<int,string>,checked_at:int}
	 */
	public static function protection(): array {
		$result = self::preflight();
		$level  = Preflight::level( $result );

		return array(
			'level'       => $level,
			'level_label' => self::level_label( $level ),
			'reasons'     => Preflight::reasons( $result ),
			'checked_at'  => (int) ( $result['checked_at'] ?? 0 ),
		);
	}

	/**
	 * Echo a kit pill.
	 *
	 * @param string      $variant Pill variant (`ok`, `warning`, `broken`, `info`, `muted`, `code`).
	 * @param string      $label   Human label.
	 * @param string|null $title   Optional hover text.
	 */
	public static function pill( string $variant, string $label, ?string $title = null ): void {
		$title = null === $title ? '' : trim( $title );

		printf(
			'<span class="dragon-pill dragon-pill--%1$s"%3$s>%2$s</span>',
			esc_attr( $variant ),
			esc_html( $label ),
			'' === $title ? '' : ' title="' . esc_attr( $title ) . '"'
		);
	}

	/**
	 * The human label for an update verdict.
	 *
	 * @param string $verdict A `dsu_updates.verdict` value.
	 * @return string
	 */
	public static function verdict_label( string $verdict ): string {
		$labels = array(
			'passed'                => __( 'Passed', 'dragon-safe-updates' ),
			'passed_with_flags'     => __( 'Passed with flags', 'dragon-safe-updates' ),
			'rolled_back'           => __( 'Rolled back', 'dragon-safe-updates' ),
			'rolled_back_candidate' => __( 'Would have rolled back', 'dragon-safe-updates' ),
			'rollback_failed'       => __( 'Rollback failed', 'dragon-safe-updates' ),
			'failed'                => __( 'Failed, not rolled back', 'dragon-safe-updates' ),
			'unprotected'           => __( 'Not protected', 'dragon-safe-updates' ),
			'untested'              => __( 'Untested', 'dragon-safe-updates' ),
			'held'                  => __( 'Held', 'dragon-safe-updates' ),
		);

		return $labels[ $verdict ] ?? $verdict;
	}

	/**
	 * The pill variant for an update verdict.
	 *
	 * @param string $verdict A `dsu_updates.verdict` value.
	 * @return string
	 */
	public static function verdict_variant( string $verdict ): string {
		$variants = array(
			'passed'                => 'ok',
			'passed_with_flags'     => 'warning',
			'rolled_back'           => 'warning',
			'rolled_back_candidate' => 'warning',
			'rollback_failed'       => 'broken',
			'failed'                => 'broken',
			'unprotected'           => 'muted',
			'untested'              => 'muted',
		);

		return $variants[ $verdict ] ?? 'info';
	}

	/**
	 * Every verdict, keyed by value, for a filter dropdown.
	 *
	 * @return array<string,string>
	 */
	public static function verdict_choices(): array {
		$choices = array();

		foreach ( Verdict::RECORDED as $verdict ) {
			$choices[ $verdict ] = self::verdict_label( $verdict );
		}

		return $choices;
	}

	/**
	 * Every update path, keyed by value, for a filter dropdown.
	 *
	 * @return array<string,string>
	 */
	public static function path_choices(): array {
		return array(
			'queue'       => __( 'Safe update queue', 'dragon-safe-updates' ),
			'native-ajax' => __( 'Plugins screen', 'dragon-safe-updates' ),
			'native-bulk' => __( 'Bulk update', 'dragon-safe-updates' ),
			'cron'        => __( 'Automatic update', 'dragon-safe-updates' ),
			'cli'         => __( 'WP-CLI', 'dragon-safe-updates' ),
			'rollback'    => __( 'Rollback', 'dragon-safe-updates' ),
			'legacy'      => __( 'Other', 'dragon-safe-updates' ),
		);
	}

	/**
	 * Package types, keyed by value, for a filter dropdown.
	 *
	 * @return array<string,string>
	 */
	public static function type_choices(): array {
		return array(
			'plugin' => __( 'Plugin', 'dragon-safe-updates' ),
			'theme'  => __( 'Theme', 'dragon-safe-updates' ),
		);
	}

	/**
	 * The human label for a protection level.
	 *
	 * @param string $level `full`, `files_only` or `monitoring_only`.
	 * @return string
	 */
	public static function level_label( string $level ): string {
		$labels = array(
			'full'            => __( 'Full protection', 'dragon-safe-updates' ),
			'files_only'      => __( 'Files only', 'dragon-safe-updates' ),
			'monitoring_only' => __( 'Monitoring only', 'dragon-safe-updates' ),
			'unchecked'       => __( 'Not checked yet', 'dragon-safe-updates' ),
		);

		return $labels[ $level ] ?? $level;
	}

	/**
	 * The pill variant for a protection level.
	 *
	 * @param string $level `full`, `files_only` or `monitoring_only`.
	 * @return string
	 */
	public static function level_variant( string $level ): string {
		$variants = array(
			'full'            => 'ok',
			'files_only'      => 'warning',
			'monitoring_only' => 'broken',
			'unchecked'       => 'muted',
		);

		return $variants[ $level ] ?? 'info';
	}

	/**
	 * The pill variant for a risk severity.
	 *
	 * @param string $severity `high`, `medium`, `low`, `info` or `none`.
	 * @return string
	 */
	public static function severity_variant( string $severity ): string {
		$variants = array(
			'high'   => 'broken',
			'medium' => 'warning',
			'low'    => 'info',
			'info'   => 'muted',
			'none'   => 'ok',
		);

		return $variants[ $severity ] ?? 'info';
	}

	/**
	 * Where a package's update comes from: "WordPress.org" for anything
	 * served by the directory, otherwise the package URL's host.
	 *
	 * The query string is deliberately dropped before the host is read -
	 * a commercial plugin's package URL routinely carries the site's licence
	 * key, and this string is rendered on screen.
	 *
	 * @param string $package_url The transient entry's `package`.
	 * @return array{label:string,is_wporg:bool}
	 */
	public static function source( string $package_url ): array {
		$host = '';

		if ( '' !== $package_url ) {
			$parsed = wp_parse_url( $package_url );
			$host   = is_array( $parsed ) ? strtolower( (string) ( $parsed['host'] ?? '' ) ) : '';
		}

		if ( 'downloads.wordpress.org' === $host || 'wordpress.org' === $host ) {
			return array(
				'label'    => __( 'WordPress.org', 'dragon-safe-updates' ),
				'is_wporg' => true,
			);
		}

		return array(
			'label'    => '' === $host ? __( 'Unknown', 'dragon-safe-updates' ) : $host,
			'is_wporg' => false,
		);
	}

	/**
	 * A UTC datetime string as a local, readable date and time.
	 *
	 * @param string $mysql_utc A `Y-m-d H:i:s` UTC datetime.
	 * @return string
	 */
	public static function local_datetime( string $mysql_utc ): string {
		$ts = self::timestamp( $mysql_utc );

		if ( 0 === $ts ) {
			return '';
		}

		return (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $ts );
	}

	/**
	 * A UTC datetime string as a Unix timestamp, or 0 when unparseable.
	 *
	 * @param string $mysql_utc A `Y-m-d H:i:s` UTC datetime.
	 * @return int
	 */
	public static function timestamp( string $mysql_utc ): int {
		if ( '' === trim( $mysql_utc ) ) {
			return 0;
		}

		$ts = strtotime( $mysql_utc . ' UTC' );

		return false === $ts ? 0 : (int) $ts;
	}

	/**
	 * The display name of whoever started an update: `dsu_updates.initiated_by`
	 * holds a user id for a human-initiated run and a word (`cron`, `cli`)
	 * otherwise.
	 *
	 * @param string $initiated_by The stored value.
	 * @return string
	 */
	public static function initiator( string $initiated_by ): string {
		$initiated_by = trim( $initiated_by );

		if ( '' === $initiated_by || '0' === $initiated_by ) {
			return __( 'WordPress', 'dragon-safe-updates' );
		}

		if ( 1 !== preg_match( '/^\d+$/', $initiated_by ) ) {
			return $initiated_by;
		}

		$user = get_userdata( (int) $initiated_by );

		if ( ! $user || '' === (string) $user->display_name ) {
			/* translators: %d: WordPress user id. */
			return sprintf( __( 'User %d', 'dragon-safe-updates' ), (int) $initiated_by );
		}

		return (string) $user->display_name;
	}

	/**
	 * Add a "Held by Safe Updates" badge to a plugin's row when this plugin
	 * is holding a version of it back.
	 *
	 * @param array<int,string> $meta Row meta links.
	 * @param string            $file Plugin file.
	 * @return array<int,string>
	 */
	public static function plugin_row_meta( $meta, $file ): array {
		$meta = (array) $meta;

		try {
			$held = self::held_slugs();
			$slug = Package_Context::package_meta( 'plugin', (string) $file )['slug'] ?? '';

			if ( '' === $slug || ! isset( $held[ 'plugin:' . $slug ] ) ) {
				return $meta;
			}

			$meta[] = sprintf(
				'<span class="dragon-pill dragon-pill--warning" title="%1$s">%2$s</span>',
				esc_attr( (string) $held[ 'plugin:' . $slug ] ),
				esc_html__( 'Held by Safe Updates', 'dragon-safe-updates' )
			);
		} catch ( \Throwable $throwable ) {
			return $meta;
		}

		return $meta;
	}

	/**
	 * Every held package, keyed `type:slug`, valued with the held version and
	 * reason. Read once per request.
	 *
	 * @return array<string,string>
	 */
	private static function held_slugs(): array {
		static $held = null;

		if ( null !== $held ) {
			return $held;
		}

		$held = array();

		foreach ( Plugin::get_instance()->versions()->held_list() as $row ) {
			$key = (string) ( $row['type'] ?? '' ) . ':' . (string) ( $row['slug'] ?? '' );

			$held[ $key ] = sprintf(
				/* translators: 1: held version, 2: reason the version was held. */
				__( 'Version %1$s is held back (%2$s).', 'dragon-safe-updates' ),
				(string) ( $row['version'] ?? '' ),
				Labels::hold_reason( (string) ( $row['hold_reason'] ?? '' ) )
			);
		}

		return $held;
	}

	/**
	 * The notice an `admin_post_*` handler redirected back with, resolved
	 * from its code. The message itself never travels in the query string.
	 *
	 * @return array{type:string,message:string}|null
	 */
	private static function current_notice(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A display-only code, looked up in the table below; nothing from the URL is ever echoed.
		$code = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';

		$notice = self::notice_for( $code );

		return null === $notice
			? null
			: array(
				'type'    => $notice[0],
				'message' => $notice[1],
			);
	}

	/**
	 * A redirect notice's type and message, by code.
	 *
	 * @param string $code Notice code.
	 * @return array{0:string,1:string}|null
	 */
	public static function notice_for( string $code ): ?array {
		if ( '' === $code ) {
			return null;
		}

		$notices = array(
			'settings_saved'           => array( 'success', __( 'Settings saved.', 'dragon-safe-updates' ) ),
			'probes_saved'             => array( 'success', __( 'Probe settings saved.', 'dragon-safe-updates' ) ),
			'probe_url_invalid'        => array( 'error', __( 'One of the custom probe URLs was rejected and not saved. Custom URLs must use this site\'s own host.', 'dragon-safe-updates' ) ),
			'preflight_done'           => array( 'success', __( 'Protection level re-checked.', 'dragon-safe-updates' ) ),
			'rolled_back'              => array( 'success', __( 'Rolled back. The site was probed again afterwards - see the new History row for the result.', 'dragon-safe-updates' ) ),
			'rolled_back_incomplete'   => array( 'warning', __( 'Rolled back, and the files are back - but part of the restore did not complete. See the newest History row for which steps failed.', 'dragon-safe-updates' ) ),
			'rolled_back_site_failing' => array( 'warning', __( 'The files were restored, but the site still failed its check afterwards. See the newest History row for what is still wrong.', 'dragon-safe-updates' ) ),
			'rollback_failed'          => array( 'error', __( 'The rollback did not finish: the package\'s files could not be put back. See the newest History row for what was restored and what was not.', 'dragon-safe-updates' ) ),
			'rollback_invalid'         => array( 'error', __( 'That rollback request was not valid.', 'dragon-safe-updates' ) ),
			'snapshot_missing'         => array( 'error', __( 'That snapshot no longer exists.', 'dragon-safe-updates' ) ),
			'wporg_started'            => array( 'success', __( 'The chosen version was installed and tested like any other update. See History for the verdict.', 'dragon-safe-updates' ) ),
			'wporg_failed'             => array( 'error', __( 'That version could not be installed.', 'dragon-safe-updates' ) ),
			'wporg_unknown'            => array( 'error', __( 'WordPress.org does not list that version for this package.', 'dragon-safe-updates' ) ),
			'pinned'                   => array( 'success', __( 'Snapshot pinned. It is kept until you unpin it.', 'dragon-safe-updates' ) ),
			'unpinned'                 => array( 'success', __( 'Snapshot unpinned.', 'dragon-safe-updates' ) ),
			'deleted'                  => array( 'success', __( 'Snapshot deleted.', 'dragon-safe-updates' ) ),
			'hold_cleared'             => array( 'success', __( 'That version is no longer held: Safe Updates will install it like any other update.', 'dragon-safe-updates' ) ),
			'nothing_held'             => array( 'warning', __( 'Nothing was held back for that package, so nothing changed.', 'dragon-safe-updates' ) ),
			'mu_installed'             => array( 'success', __( 'The update-safety loader is installed.', 'dragon-safe-updates' ) ),
			'mu_removed'               => array( 'success', __( 'The update-safety loader is removed.', 'dragon-safe-updates' ) ),
			'mu_failed'                => array( 'error', __( 'The update-safety loader could not be written. Check that the must-use plugins folder is writable.', 'dragon-safe-updates' ) ),
			'secret_rotated'           => array( 'success', __( 'The probe secret was rotated.', 'dragon-safe-updates' ) ),
			'dismissed'                => array( 'success', __( 'Notice dismissed.', 'dragon-safe-updates' ) ),
			'fs_not_direct'            => array( 'error', __( 'This site writes files over FTP or SSH, so restoring a snapshot by hand is not available here. Automatic rollback during an update still works.', 'dragon-safe-updates' ) ),
			'busy'                     => array( 'warning', __( 'An update queue or another rollback is already running. Wait for it to finish and try again.', 'dragon-safe-updates' ) ),
			'version_held'             => array( 'error', __( 'That version is held back because this site was rolled back from it. Clear the hold under Settings first if you want to install it again.', 'dragon-safe-updates' ) ),
			'single_file_plugin'       => array( 'error', __( 'That plugin is a single file with no folder of its own, so there is nothing to snapshot or restore.', 'dragon-safe-updates' ) ),
			'write_failed'             => array( 'error', __( 'That change could not be saved, so nothing was changed. Check that the database is writable and try again.', 'dragon-safe-updates' ) ),
			'save_failed'              => array( 'error', __( 'Those settings could not be saved. Check that the database is writable and try again.', 'dragon-safe-updates' ) ),
			'not_allowed'              => array( 'error', __( 'You do not have permission to do that.', 'dragon-safe-updates' ) ),
		);

		return $notices[ $code ] ?? null;
	}
}
