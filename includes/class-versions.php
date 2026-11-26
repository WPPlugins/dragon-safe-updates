<?php
/**
 * First-seen tracking and held versions for the `dsu_versions` table.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Versions class.
 *
 * Two jobs share this table (schema: `Installer::versions_sql()`):
 *
 * 1. `observe()` records a `first_seen` timestamp the first time WordPress
 *    offers a version, via `INSERT IGNORE`, so a later Pro "delay N days"
 *    policy has a clock to measure from. It never overwrites an existing
 *    `first_seen`.
 * 2. `hold()` (called by the engine, Task 11, after a rollback) marks a
 *    version so Safe Updates refuses to install it: `filter_auto_update()`
 *    refuses auto-updating it, and `filter_pre_download()` answers a manual
 *    or bulk update with a `WP_Error` before anything is downloaded.
 *
 * `is_held()` also runs `dragonsafeupdates_version_is_held` - the frozen Pro
 * seam a "delay N days" policy hooks into, without needing its own row.
 *
 * The update transients are READ here and never filtered. WordPress.org's
 * Plugin Check raises an error for any shipped file that names the
 * update-transient filter hook, so a held version stays listed by WordPress
 * and is refused at the point of installation instead (spec 1.8, amended
 * 2026-09-21). `observe_current()` is called from the hooks that run just
 * after core refreshes those transients; `observe()` skips its
 * `INSERT IGNORE` entirely when the offered set hasn't changed since the
 * last write (a hash kept in a short transient plus an in-request memo), so
 * several calls in one request cost at most one write per type.
 */
class Versions {

	/**
	 * How long `observe()`'s last-written-set hash is remembered, so a
	 * changed offering is picked up well within a day even if the write
	 * that would otherwise refresh it never happens.
	 */
	private const OBSERVED_HASH_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Fully-prefixed table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * The last offered-set hash `observe()` wrote (or found already
	 * current) for a type, memoised for the life of the request so the same
	 * transient observed twice in one request writes at most once.
	 *
	 * @var array<string,string>
	 */
	private array $observed_hashes = array();

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database object.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'dsu_versions';
	}

	/**
	 * Record `first_seen` for every version WordPress is currently offering
	 * in an update transient. Tolerates a `false`/non-object transient or
	 * one with no `response`, returning it unchanged.
	 *
	 * Skips the write entirely when the offered set is unchanged since the
	 * last write: a sha256 of the sorted `type|slug|version` lines is
	 * compared against an in-request memo first, then a short transient
	 * (`dragonsafeupdates_observed_{type}`), so a page load that reads this
	 * transient several times issues at most one `INSERT IGNORE` per type.
	 *
	 * @param mixed  $transient The `update_plugins`/`update_themes` transient.
	 * @param string $type      'plugin' or 'theme'.
	 * @return mixed The transient, unchanged.
	 */
	public function observe( $transient, string $type ) {
		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			return $transient;
		}

		$rows = array();

		foreach ( $transient->response as $key => $item ) {
			$slug    = self::slug_for( (string) $key, $type );
			$version = self::version_for( $item );

			if ( '' === $slug || null === $version || '' === $version ) {
				continue;
			}

			$rows[ $type . '|' . $slug . '|' . $version ] = array( $type, $slug, $version );
		}

		if ( array() === $rows ) {
			return $transient;
		}

		$lines = array_keys( $rows );
		sort( $lines );
		$hash = hash( 'sha256', implode( "\n", $lines ) );

		if ( isset( $this->observed_hashes[ $type ] ) && $hash === $this->observed_hashes[ $type ] ) {
			return $transient;
		}

		$observed_option = 'dragonsafeupdates_observed_' . $type;

		if ( get_transient( $observed_option ) === $hash ) {
			$this->observed_hashes[ $type ] = $hash;

			return $transient;
		}

		$now          = current_time( 'mysql', true );
		$placeholders = array();
		$values       = array( $this->table );

		foreach ( $rows as $row ) {
			$placeholders[] = '(%s, %s, %s, %s)';
			array_push( $values, $row[0], $row[1], $row[2], $now );
		}

		$sql = 'INSERT IGNORE INTO %i (type, slug, version, first_seen) VALUES ' . implode( ', ', $placeholders );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Recording that a version was offered right now; every placeholder above is filled by prepare(), the table name via %i.
		$written = $this->wpdb->query( $this->wpdb->prepare( $sql, $values ) );

		if ( false === $written ) {
			// Not remembered as done: the next observation tries again.
			return $transient;
		}

		set_transient( $observed_option, $hash, self::OBSERVED_HASH_TTL );
		$this->observed_hashes[ $type ] = $hash;

		return $transient;
	}

	/**
	 * Read the site's own update transients and record what they offer.
	 *
	 * The transients are never filtered (spec 1.8, amended 2026-09-21), so
	 * first-seen tracking reads them instead, from the hooks that run just
	 * after core refreshes them. Fails open and silent-but-logged: nothing
	 * here may interrupt a cron run, an admin page load or an update.
	 */
	public function observe_current(): void {
		try {
			$this->observe( get_site_transient( 'update_plugins' ), 'plugin' );
			$this->observe( get_site_transient( 'update_themes' ), 'theme' );
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Observation runs on cron and on admin page loads, neither of which has anywhere else to report to.
			error_log( 'Dragon Safe Updates: version observation failed: ' . $throwable->getMessage() );
		}
	}

	/**
	 * `upgrader_pre_download`: refuse to fetch a package whose offered
	 * version is held, so a manual or bulk update stops before anything is
	 * downloaded, unpacked or moved.
	 *
	 * This is the deliberate refusal of spec 1.8, not an exception: it is
	 * the only thing standing between a version this site has already been
	 * broken by and a second installation of it. Anything unexpected - a
	 * package this plugin cannot identify, an unknown offered version, a
	 * throw - returns `$reply` untouched.
	 *
	 * @param mixed       $reply      Whatever an earlier filter decided, `false` by default.
	 * @param string      $package    The package URL core is about to fetch.
	 * @param object|null $upgrader   The upgrader running the install.
	 * @param array       $hook_extra Upgrader `hook_extra`.
	 * @return mixed `$reply`, or a `WP_Error` naming the held version.
	 */
	public function filter_pre_download( $reply = false, $package = '', $upgrader = null, $hook_extra = array() ) {
		unset( $package, $upgrader );

		try {
			// Somebody else's refusal stands. Anything else - including a
			// package another filter has already fetched - is still subject
			// to the hold: this runs last, and a held version is refused
			// however it was downloaded.
			if ( is_wp_error( $reply ) ) {
				return $reply;
			}

			$target = self::download_target( (array) $hook_extra );

			if ( null === $target ) {
				return $reply;
			}

			$version = self::offered_version( $target['type'], $target['key'] );

			$error = self::held_download_error(
				$target,
				$version,
				function ( string $type, string $slug, string $version ): bool {
					return $this->is_held( $type, $slug, $version );
				}
			);

			if ( null === $error ) {
				return $reply;
			}

			$this->refused[ $target['type'] . ':' . $target['key'] ] = array(
				'version' => (string) $version,
				'message' => (string) $error->get_error_message(),
			);

			return $error;
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- An update must never be blocked by a fault in this plugin; the reason belongs in the log.
			error_log( 'Dragon Safe Updates: hold check failed: ' . $throwable->getMessage() );

			return $reply;
		}
	}

	/**
	 * Refusal a version, and the sentence the user was shown, keyed
	 * `type:key` - one entry per package this request refused to download.
	 *
	 * In-request only, deliberately. `Plugin_Upgrader::bulk_upgrade()` fires
	 * `upgrader_process_complete` for the whole batch even when a package
	 * never got past the download, and the engine is otherwise left to
	 * conclude from an unchanged version on disk that the update simply was
	 * not tested. This is how it learns the difference. Nothing is persisted:
	 * a refusal that did not reach a completion hook in the same request
	 * never happened as far as the History is concerned.
	 *
	 * @var array<string,array{version:string,message:string}>
	 */
	private array $refused = array();

	/**
	 * What this request refused to download for one package, or null.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $key  Plugin file or theme stylesheet.
	 * @return array{version:string,message:string}|null
	 */
	public function refusal( string $type, string $key ): ?array {
		return $this->refused[ $type . ':' . $key ] ?? null;
	}

	/**
	 * Forget a refusal once it has been recorded, so a second completion
	 * hook in the same request cannot write a second row for it.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $key  Plugin file or theme stylesheet.
	 */
	public function forget_refusal( string $type, string $key ): void {
		unset( $this->refused[ $type . ':' . $key ] );
	}

	/**
	 * The package an `upgrader_pre_download` run is about to install, or
	 * null when it is not one this plugin holds versions for. PURE.
	 *
	 * Both the single and the bulk update paths put the plugin file in
	 * `$hook_extra['plugin']` and the theme stylesheet in
	 * `$hook_extra['theme']`. A Safe Updates rollback carries
	 * `dragonsafeupdates_rollback` and is never refused - it is how a held
	 * version gets replaced in the first place.
	 *
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @return array{type:string,key:string,slug:string}|null
	 */
	public static function download_target( array $hook_extra ): ?array {
		if ( ! empty( $hook_extra['dragonsafeupdates_rollback'] ) ) {
			return null;
		}

		if ( '' !== (string) ( $hook_extra['plugin'] ?? '' ) ) {
			$type = 'plugin';
			$key  = (string) $hook_extra['plugin'];
		} elseif ( '' !== (string) ( $hook_extra['theme'] ?? '' ) ) {
			$type = 'theme';
			$key  = (string) $hook_extra['theme'];
		} else {
			return null;
		}

		// By the package's DIRECTORY, the identity a hold is recorded under.
		$slug = self::slug_for( $key, $type );

		if ( '' === $slug ) {
			return null;
		}

		return array(
			'type' => $type,
			'key'  => $key,
			'slug' => $slug,
		);
	}

	/**
	 * The refusal for a held version, or null when the download may go
	 * ahead. PURE: every value comes in as an argument, including the hold
	 * lookup, so the decision is testable without WordPress.
	 *
	 * @param array{type:string,slug:string} $target  A `download_target()` result.
	 * @param string|null                    $version The version about to be installed, or null when unknown.
	 * @param callable                       $is_held `( string $type, string $slug, string $version ): bool`.
	 * @return \WP_Error|null
	 */
	public static function held_download_error( array $target, ?string $version, callable $is_held ): ?\WP_Error {
		if ( null === $version || '' === $version ) {
			return null;
		}

		if ( ! $is_held( $target['type'], $target['slug'], $version ) ) {
			return null;
		}

		return new \WP_Error(
			'dragonsafeupdates_version_held',
			sprintf(
				/* translators: 1: package slug, 2: held version. */
				__( 'Safe Updates did not install %1$s %2$s: this site was rolled back from that version. Clear the hold on the Safe Updates screen to install it anyway.', 'dragon-safe-updates' ),
				$target['slug'],
				$version
			)
		);
	}

	/**
	 * The version WordPress is currently offering for one package, read out
	 * of the site's own update transient, or null when it offers none.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $key  Plugin file or theme stylesheet.
	 * @return string|null
	 */
	private static function offered_version( string $type, string $key ): ?string {
		$transient = get_site_transient( 'theme' === $type ? 'update_themes' : 'update_plugins' );

		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			return null;
		}

		return array_key_exists( $key, $transient->response )
			? self::version_for( $transient->response[ $key ] )
			: null;
	}

	/**
	 * Tell the user on the Plugins screen, before they click, that the
	 * version WordPress is listing will not be installed.
	 *
	 * `in_plugin_update_message-{$file}` is per plugin file, so the hook can
	 * only be added for files that are actually held: one pass over the
	 * held list and one over the installed plugins. Called twice, for the
	 * two ways that screen draws its rows - the screen load itself, and its
	 * search box's AJAX re-render. Themes have no equivalent row hook, and
	 * neither does the Updates screen; the Updates tab on this plugin's own
	 * screen carries the same sentence for both.
	 */
	public function register_row_messages(): void {
		try {
			$held = array();

			foreach ( $this->held_list() as $row ) {
				if ( 'plugin' !== (string) ( $row['type'] ?? '' ) ) {
					continue;
				}

				$slug    = (string) ( $row['slug'] ?? '' );
				$version = (string) ( $row['version'] ?? '' );

				if ( '' !== $slug && '' !== $version ) {
					$held[ $slug ] = $version;
				}
			}

			if ( array() === $held ) {
				return;
			}

			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			foreach ( array_keys( (array) get_plugins() ) as $file ) {
				$slug = self::slug_for( (string) $file, 'plugin' );

				if ( '' === $slug || ! isset( $held[ $slug ] ) ) {
					continue;
				}

				$version = $held[ $slug ];

				add_action(
					'in_plugin_update_message-' . $file,
					static function ( $plugin_data, $response ) use ( $version ): void {
						unset( $plugin_data );

						self::print_row_message( $version, $response );
					},
					10,
					2
				);
			}
		} catch ( \Throwable $throwable ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A badge is never worth breaking the Plugins screen over.
			error_log( 'Dragon Safe Updates: hold messages could not be registered: ' . $throwable->getMessage() );
		}
	}

	/**
	 * Echo the held-version sentence into a plugin's update row, but only
	 * when the version being offered is the held one: a hold is on one
	 * version, and a later release of the same plugin installs normally.
	 *
	 * @param string $held_version The version this site holds.
	 * @param mixed  $response     The transient entry core passes the hook.
	 */
	public static function print_row_message( string $held_version, $response ): void {
		if ( self::version_for( $response ) !== $held_version ) {
			return;
		}

		printf(
			' <strong>%s</strong>',
			esc_html(
				sprintf(
					/* translators: %s: the held version. */
					__( 'Safe Updates is holding version %s back, because this site was rolled back from it. Clear the hold on the Safe Updates screen to install it anyway.', 'dragon-safe-updates' ),
					$held_version
				)
			)
		);
	}


	/**
	 * `auto_update_plugin`/`auto_update_theme` filter: refuse auto-updating
	 * a held version, otherwise leave WordPress's decision alone.
	 *
	 * @param bool|null $update Whether to auto-update, or null for "no opinion yet".
	 * @param object    $item   The plugin/theme update item core passes.
	 * @param string    $type   'plugin' or 'theme'.
	 * @return bool|null
	 */
	public function filter_auto_update( $update, object $item, string $type ) {
		// By the package's DIRECTORY, as the hold was recorded - not by the
		// update API's own `slug`, which is a different string for any
		// directory the API would have spelled differently (`acme.forms`).
		if ( 'theme' === $type ) {
			$slug = (string) ( $item->theme ?? '' );
		} elseif ( isset( $item->plugin ) && '' !== (string) $item->plugin ) {
			$slug = self::slug_for( (string) $item->plugin, 'plugin' );
		} else {
			$slug = (string) ( $item->slug ?? '' );
		}

		$version = $item->new_version ?? '';

		if ( '' !== $slug && '' !== $version && $this->is_held( $type, (string) $slug, (string) $version ) ) {
			return false;
		}

		return $update;
	}

	/**
	 * Whether a version is held: its own row (`held = 1`) short-circuits to
	 * true; otherwise the frozen Pro seam gets the final say, passed the
	 * row's `first_seen` (as a Unix timestamp, null when the version has
	 * never been observed).
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Plugin or theme slug.
	 * @param string $version Version string.
	 * @return bool
	 */
	public function is_held( string $type, string $slug, string $version ): bool {
		$sql = 'SELECT held, first_seen FROM %i WHERE type = %s AND slug = %s AND version = %s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Whether to offer/auto-update this exact version must reflect the live hold state, not a cached copy; every placeholder is filled by prepare(), the table name via %i.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $sql, $this->table, $type, $slug, $version ), ARRAY_A );

		if ( is_array( $row ) && 1 === (int) ( $row['held'] ?? 0 ) ) {
			return true;
		}

		$first_seen = null;

		if ( is_array( $row ) && ! empty( $row['first_seen'] ) ) {
			$timestamp  = strtotime( (string) $row['first_seen'] );
			$first_seen = ( false !== $timestamp ) ? $timestamp : null;
		}

		return self::apply_held_filter( $type, $slug, $version, $first_seen );
	}

	/**
	 * Runs `dragonsafeupdates_version_is_held` - the seam a "delay N days"
	 * policy hooks into, beyond this plugin's own `held` row.
	 *
	 * @param string   $type       'plugin' or 'theme'.
	 * @param string   $slug       Plugin or theme slug.
	 * @param string   $version    Version string.
	 * @param int|null $first_seen Unix timestamp the version was first observed, or null if unknown.
	 * @return bool
	 */
	private static function apply_held_filter( string $type, string $slug, string $version, ?int $first_seen ): bool {
		/**
		 * Whether a version should be treated as held, beyond this plugin's
		 * own `held` row - the seam a "delay N days" policy hooks into.
		 *
		 * @param bool     $held       Whether the version is held so far (always false here).
		 * @param string   $type       'plugin' or 'theme'.
		 * @param string   $slug       Plugin or theme slug.
		 * @param string   $version    Version string.
		 * @param int|null $first_seen Unix timestamp the version was first observed, or null if unknown.
		 */
		return (bool) apply_filters( 'dragonsafeupdates_version_is_held', false, $type, $slug, $version, $first_seen );
	}

	/**
	 * Hold a version: upsert its row, setting `held = 1` and the reason.
	 * `first_seen` is only set on insert - an existing row keeps its own.
	 *
	 * Verified by reading the row back, not by the driver's answer. An
	 * upsert that changes nothing (the version was already held) reports
	 * zero affected rows, which is a success; a refused write reports the
	 * same thing, which is not. The caller acts on the difference: the
	 * version that just broke this site is otherwise still eligible for the
	 * next automatic update, and nothing else would ever notice.
	 *
	 * The re-read deliberately does NOT go through `is_held()`: that applies
	 * the `dragonsafeupdates_version_is_held` seam, so a Pro "delay N days"
	 * policy answering true would report a failed write as a successful
	 * hold.
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Plugin or theme slug.
	 * @param string $version Version string.
	 * @param string $reason  Why it was held (e.g. "rolled back").
	 * @return bool Whether the row is now held.
	 */
	public function hold( string $type, string $slug, string $version, string $reason ): bool {
		$now = current_time( 'mysql', true );

		$sql = 'INSERT INTO %i (type, slug, version, first_seen, held, hold_reason, held_at)'
			. ' VALUES (%s, %s, %s, %s, 1, %s, %s)'
			. ' ON DUPLICATE KEY UPDATE held = 1, hold_reason = VALUES(hold_reason), held_at = VALUES(held_at)';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Holding a version right after a rollback must land immediately; every placeholder is filled by prepare(), the table name via %i.
		$this->wpdb->query( $this->wpdb->prepare( $sql, $this->table, $type, $slug, $version, $now, $reason, $now ) );

		return $this->is_row_held( $type, $slug, $version );
	}

	/**
	 * Whether this plugin's own `held` column is set for one exact version -
	 * the raw row, with no seam filter over it.
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Plugin or theme slug.
	 * @param string $version Version string.
	 */
	private function is_row_held( string $type, string $slug, string $version ): bool {
		$sql = 'SELECT COUNT(*) FROM %i WHERE type = %s AND slug = %s AND version = %s AND held = 1';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Asked immediately after the write it is confirming, so a cached count would answer the wrong question; every placeholder is filled by prepare(), the table name via %i.
		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $this->table, $type, $slug, $version ) ) > 0;
	}

	/**
	 * Clear every held version of a package.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Plugin or theme slug.
	 * @return bool Whether a hold was actually lifted. False covers both a
	 *              failed write and a package that was not held; callers
	 *              that need to tell them apart ask `is_holding()`.
	 */
	public function clear( string $type, string $slug ): bool {
		$sql = 'UPDATE %i SET held = 0, hold_reason = NULL, held_at = NULL WHERE type = %s AND slug = %s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The user asked WordPress to offer this package's updates again; every placeholder is filled by prepare(), the table name via %i.
		$affected = $this->wpdb->query( $this->wpdb->prepare( $sql, $this->table, $type, $slug ) );

		// A refused UPDATE and one that matched no row both come back
		// falsy-ish, and neither is the success this used to report.
		return is_int( $affected ) && $affected > 0;
	}

	/**
	 * Whether a package has any held version right now - what tells a failed
	 * `clear()` write apart from one that had nothing to clear.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Plugin or theme slug.
	 */
	public function is_holding( string $type, string $slug ): bool {
		$sql = 'SELECT COUNT(*) FROM %i WHERE type = %s AND slug = %s AND held = 1';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Asked immediately after a write that reported no change, so a cached count would answer the wrong question; every placeholder is filled by prepare(), the table name via %i.
		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $this->table, $type, $slug ) ) > 0;
	}

	/**
	 * Every currently held version, newest hold first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function held_list(): array {
		$sql = 'SELECT * FROM %i WHERE held = 1 ORDER BY held_at DESC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A "held versions" admin listing must reflect holds set moments ago; the table name is %i-placeholder'd through prepare(), not concatenated.
		return (array) $this->wpdb->get_results( $this->wpdb->prepare( $sql, $this->table ), ARRAY_A );
	}

	/**
	 * The package slug for a transient `response` entry. ONE identity, the
	 * engine's: `Package_Context::package_meta()`. A hold is recorded against
	 * the slug the engine rolled back, so anything that looks a hold up must
	 * derive the slug the same way. '' for a single-file plugin, which is
	 * never snapshotted, rolled back or held, and so never observed either.
	 *
	 * @param string $key  The `response` array key.
	 * @param string $type 'plugin' or 'theme'.
	 * @return string
	 */
	private static function slug_for( string $key, string $type ): string {
		return (string) Package_Context::package_meta( $type, $key )['slug'];
	}

	/**
	 * The offered version out of a `response` entry, which is an object for
	 * plugins but a plain array for themes.
	 *
	 * @param mixed $item A `response` array value.
	 * @return string|null
	 */
	private static function version_for( $item ): ?string {
		if ( is_array( $item ) ) {
			return isset( $item['new_version'] ) ? (string) $item['new_version'] : null;
		}

		if ( is_object( $item ) ) {
			return isset( $item->new_version ) ? (string) $item->new_version : null;
		}

		return null;
	}
}
