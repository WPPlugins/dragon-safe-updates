<?php
/**
 * Admin notices and the two read-only badges on core's own screens.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Four notices, in priority order: a failed update or a rollback that did
 * not finish, a fatal correlated to a recent update, a package WordPress
 * itself paused, and a protection level below Full.
 *
 * On this plugin's own screen every one of them shows until it is dismissed
 * or resolved. The first three are urgent - the site is, or was just,
 * broken - so they also appear on Plugins, Themes, the Updates screen and
 * the Dashboard, but only ONCE per user there: each is recorded as seen the
 * first time it renders on one of those screens (`SEEN_META_KEY`) and every
 * one carries a Dismiss button. The protection-level notice is not urgent and
 * appears on this plugin's own screen only. Nothing here is an upsell.
 *
 * The rows behind them are read ONCE per five minutes
 * rather than once per page load: answering "is anything wrong" costs a
 * fatals read, an updates read and the paused-extension options, and a site
 * that is fine should not pay for that on every screen it opens.
 *
 * The cached payload deliberately holds the RAW items, before any dismissal
 * filtering, because dismissals are per user and the cache is not. Each
 * render filters the shared payload against the current user's own dismissed
 * keys.
 *
 * The cache is dropped whenever something could have changed it: the three
 * frozen engine actions, and a manual dismissal.
 *
 * Dismissals live in the `dragonsafeupdates_dismissed` user meta and are
 * keyed so that a NEW failure is never hidden by an old dismissal.
 */
class Admin_Notices {

	/**
	 * User meta holding this user's dismissed notice keys.
	 */
	const META_KEY = 'dragonsafeupdates_dismissed';

	/**
	 * User meta holding the urgent notice keys this user has already been
	 * shown on a core screen.
	 */
	const SEEN_META_KEY = 'dragonsafeupdates_notices_seen';

	/**
	 * Most keys kept in the seen list, newest last.
	 */
	const KEYS_CAP = 200;

	/**
	 * Transient holding the computed notice payload.
	 */
	const TRANSIENT = 'dragonsafeupdates_notices';

	/**
	 * How long the payload is reused for.
	 */
	const TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Fatal rows read when the payload is rebuilt.
	 */
	const FATALS_LIMIT = 100;

	/**
	 * Update rows read when the payload is rebuilt. They are also bounded by
	 * the watch window through a `since` filter, so this is only the ceiling
	 * for a site that updates very heavily inside one window.
	 */
	const UPDATES_LIMIT = 200;

	/**
	 * Engine actions that make the cached payload stale.
	 *
	 * @var array<int,string>
	 */
	const FLUSH_ON = array(
		'dragonsafeupdates_update_recorded',
		'dragonsafeupdates_rollback_performed',
		'dragonsafeupdates_rollback_failed',
		// Deleting a package retires its watch and failed-update notices.
		'deleted_plugin',
		'deleted_theme',
	);

	/**
	 * Register the notice rendering itself. Admin-only.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
	}

	/**
	 * Register the cache invalidation.
	 *
	 * Separate from `register()`, and wired up on EVERY request rather than
	 * admin ones, because the updates that most need the notice to appear
	 * promptly are the ones nobody was watching: an automatic update runs in
	 * a cron request, where `is_admin()` is false and the admin screen is
	 * never registered. Without this the first admin to log in afterwards
	 * could be shown a payload computed before the rollback happened.
	 */
	public static function register_invalidation(): void {
		foreach ( self::FLUSH_ON as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ) );
		}
	}

	/**
	 * Drop the cached payload, so the next admin page load recomputes it.
	 */
	public static function flush(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * The cached payload, rebuilt through `$build` when there isn't one.
	 *
	 * Takes the builder rather than calling it directly so the caching rule
	 * itself is testable without standing up the whole plugin.
	 *
	 * @param callable $build `fn(): array` - the expensive part.
	 * @return array{failures:array<int,array<string,mixed>>,watch:array<int,array<string,mixed>>,paused:array<int,array<string,mixed>>}
	 */
	public static function cached_payload( callable $build ): array {
		$cached = get_transient( self::TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$payload = (array) $build();

		set_transient( self::TRANSIENT, $payload, self::TTL );

		return $payload;
	}

	/**
	 * Render whichever notices apply to this screen.
	 */
	public static function render(): void {
		try {
			if ( ! current_user_can( 'update_plugins' ) || ! self::on_a_watched_screen() ) {
				return;
			}

			$own     = self::on_own_screen();
			$payload = self::payload();
			$shown   = array_merge(
				self::render_list( 'notice-rollback-failed', 'rows', $payload['failures'] ?? array(), $own ),
				self::render_list( 'notice-watch', 'items', $payload['watch'] ?? array(), $own ),
				self::render_list( 'notice-paused', 'items', $payload['paused'] ?? array(), $own )
			);

			if ( $own ) {
				self::render_level();
			} elseif ( array() !== $shown ) {
				self::mark_seen( $shown );
			}
		} catch ( \Throwable $throwable ) {
			// A notice is never worth taking the admin down for.
			self::log( $throwable );
		}
	}

	/**
	 * Whether this screen gets Safe Updates notices at all.
	 *
	 * @return bool
	 */
	private static function on_a_watched_screen(): bool {
		$screen_id = self::screen_id();

		if ( '' === $screen_id ) {
			return false;
		}

		if ( in_array( $screen_id, Admin::EXTRA_SCREENS, true ) ) {
			return true;
		}

		return str_contains( $screen_id, '_page_' . Admin::PAGE_SLUG );
	}

	/**
	 * Whether this is the plugin's own screen.
	 */
	private static function on_own_screen(): bool {
		return str_contains( self::screen_id(), '_page_' . Admin::PAGE_SLUG );
	}

	/**
	 * The current screen's id, or '' when there is none.
	 *
	 * @return string
	 */
	private static function screen_id(): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return '';
		}

		$screen = get_current_screen();

		return is_object( $screen ) ? (string) ( $screen->id ?? '' ) : '';
	}

	/**
	 * Render one notice view with the items this user has not dismissed and,
	 * away from the plugin's own screen, has not already been shown.
	 *
	 * @param string                         $view  View basename.
	 * @param string                         $field The view's list key.
	 * @param array<int,array<string,mixed>> $items Raw items from the payload.
	 * @param bool                           $own   Whether this is the plugin's own screen.
	 * @return array<int,string> Keys of the items rendered.
	 */
	private static function render_list( string $view, string $field, array $items, bool $own = true ): array {
		$seen = $own ? array() : self::seen();
		$keep = array();

		foreach ( $items as $item ) {
			$key = self::dismiss_key( (string) ( $item['key'] ?? '' ) );

			if ( ! self::is_dismissed( $key ) && ! in_array( $key, $seen, true ) ) {
				$keep[] = $item;
			}
		}

		if ( array() === $keep ) {
			return array();
		}

		self::render_view( $view, array( $field => $keep ) );

		return array_map(
			static function ( array $item ): string {
				return self::dismiss_key( (string) ( $item['key'] ?? '' ) );
			},
			$keep
		);
	}

	/**
	 * The urgent notice keys this user has already been shown on a core
	 * screen.
	 *
	 * @return array<int,string>
	 */
	public static function seen(): array {
		$meta = get_user_meta( get_current_user_id(), self::SEEN_META_KEY, true );

		return is_array( $meta ) ? array_values( array_filter( $meta, 'is_string' ) ) : array();
	}

	/**
	 * Record urgent notice keys as shown on a core screen, so each appears
	 * there once.
	 *
	 * @param array<int,string> $keys Keys just rendered.
	 */
	private static function mark_seen( array $keys ): void {
		$all = array_values( array_unique( array_merge( self::seen(), $keys ) ) );

		update_user_meta( get_current_user_id(), self::SEEN_META_KEY, array_slice( $all, -self::KEYS_CAP ) );
	}

	/**
	 * The cached notice payload for this site.
	 *
	 * @return array{failures:array<int,array<string,mixed>>,watch:array<int,array<string,mixed>>,paused:array<int,array<string,mixed>>}
	 */
	private static function payload(): array {
		return self::cached_payload(
			static function (): array {
				$plugin = Plugin::get_instance();

				return array(
					'failures' => self::failure_items( $plugin ),
					'watch'    => self::watch_items( $plugin ),
					'paused'   => self::paused_items( $plugin ),
				);
			}
		);
	}

	/**
	 * Updates that left the site broken, keyed by row id so a later failure
	 * is never hidden by an older dismissal: a rollback that did not finish,
	 * and an update that broke the site and was never rolled back.
	 *
	 * @param Plugin $plugin The plugin instance.
	 * @return array<int,array<string,mixed>>
	 */
	private static function failure_items( Plugin $plugin ): array {
		$rows = array();

		foreach ( $plugin->updates()->unresolved_failures() as $row ) {
			$snapshot_id = (int) ( $row['snapshot_id'] ?? 0 );
			$snapshot    = $snapshot_id > 0 ? $plugin->snapshots()->get( $snapshot_id ) : null;

			$item = self::failure_item( $row, null !== $snapshot && ! empty( $snapshot['files_retained'] ) );

			if ( null !== $item ) {
				$rows[] = $item;
			}
		}

		return $rows;
	}

	/**
	 * One row as a persistent notice, or null when it needs none. PURE but
	 * for the History URL.
	 *
	 * @param array<string,mixed> $row       A `dsu_updates` row.
	 * @param bool                $has_files Whether its snapshot still holds the package's files.
	 *                                       Without them there is nothing to roll back to, and
	 *                                       the notice must not offer it.
	 * @return array<string,mixed>|null
	 */
	public static function failure_item( array $row, bool $has_files = true ): ?array {
		$verdict = (string) ( $row['verdict'] ?? '' );

		if ( 'rollback_failed' !== $verdict && 'failed' !== $verdict ) {
			return null;
		}

		// A failed update whose package the owner has since deleted is
		// resolved; offering to roll it back would reinstall it. A failed
		// ROLLBACK always stays: its package directory may be missing
		// precisely because the restore failed.
		if ( 'failed' === $verdict && ! self::package_installed( (string) ( $row['type'] ?? 'plugin' ), (string) ( $row['slug'] ?? '' ) ) ) {
			return null;
		}

		$id = (int) ( $row['id'] ?? 0 );

		return array(
			'key'         => self::dismiss_key( ( 'failed' === $verdict ? 'update_failed_' : 'rollback_failed_' ) . $id ),
			'id'          => $id,
			'slug'        => (string) ( $row['slug'] ?? '' ),
			'verdict'     => $verdict,
			// What the one-click rollback in the `failed` notice restores.
			'snapshot_id' => $has_files ? (int) ( $row['snapshot_id'] ?? 0 ) : 0,
			'message'     => (string) ( $row['skin_message'] ?? '' ),
			'url'         => Admin::url( array( 'tab' => 'history' ) ) . '#dragonsafeupdates-row-' . $id,
		);
	}

	/**
	 * Fatal errors correlated to a package updated inside its watch window.
	 *
	 * `correlate_and_notify()` (which fires the frozen
	 * `dragonsafeupdates_watch_fatal` seam) is called here, in the rebuild,
	 * rather than on every render: it does the same two reads again before it
	 * consults its own hourly memo, so calling it per page load would double
	 * exactly the cost this cache exists to remove.
	 *
	 * @param Plugin $plugin The plugin instance.
	 * @return array<int,array<string,mixed>>
	 */
	private static function watch_items( Plugin $plugin ): array {
		$watch = $plugin->watch();

		$watch->correlate_and_notify();

		$window = max( 1, (int) Settings::get( 'watch_hours' ) ) * HOUR_IN_SECONDS;
		$now    = time();
		$items  = array();

		// Both inputs are bounded: only fatals recent enough to still be
		// inside a watch window can correlate, and only updates that finished
		// inside it.
		$updates = $plugin->updates()->query( array( 'since' => $now - $window ), self::UPDATES_LIMIT, 0 );

		foreach ( Watch::correlate( $watch->recent_fatals( self::FATALS_LIMIT ), $updates, $now, $window ) as $item ) {
			if ( ! self::package_installed( (string) $item['type'], (string) $item['slug'] ) ) {
				continue;
			}

			$seen = Admin::timestamp( (string) ( $item['last_seen'] ?? '' ) );

			$items[] = array(
				// Keyed on the update alone. Including the fatal count would
				// mint a new key every time the counter ticks, so a dismissal
				// would never stick and the user meta would grow one entry
				// per dismissal.
				'key'         => self::dismiss_key( 'watch_' . (int) $item['update_id'] ),
				'slug'        => (string) $item['slug'],
				'type'        => (string) $item['type'],
				'to_version'  => (string) $item['to_version'],
				'count'       => (int) $item['count'],
				'file'        => (string) $item['file'],
				'line'        => (int) $item['line'],
				'message'     => (string) $item['message'],
				// The timestamp, not the "2 hours" text: this payload is cached
				// for every user, and the words are formatted in the viewer's
				// language when the notice renders.
				'seen'        => $seen,
				// When the UPDATE finished, which is what the notice's
				// sentence is about.
				'updated'     => Admin::timestamp( (string) ( $item['finished_at'] ?? '' ) ),
				'snapshot_id' => null === $item['snapshot_id'] ? 0 : (int) $item['snapshot_id'],
				'url'         => Admin::url(
					array(
						'tab'    => 'history',
						'values' => (int) $item['update_id'],
					)
				),
			);
		}

		return $items;
	}

	/**
	 * Whether a package's directory is still on disk. A slug that cannot be
	 * checked (empty for a single-file plugin, or not a plain directory name)
	 * counts as installed, so its notice is kept rather than lost.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @param string $slug Package directory name.
	 */
	public static function package_installed( string $type, string $slug ): bool {
		if ( '' === $slug || '.' === $slug || '..' === $slug || false !== strpbrk( $slug, '/\\' ) ) {
			return true;
		}

		$root = 'theme' === $type ? get_theme_root( $slug ) : Paths::plugins_root();

		return is_dir( trailingslashit( $root ) . $slug );
	}

	/**
	 * Packages WordPress paused that this plugin holds a snapshot for.
	 *
	 * @param Plugin $plugin The plugin instance.
	 * @return array<int,array<string,mixed>>
	 */
	private static function paused_items( Plugin $plugin ): array {
		$items = array();

		foreach ( $plugin->watch()->paused() as $item ) {
			$snapshot_id = (int) ( $item['snapshot_id'] ?? 0 );

			if ( 0 === $snapshot_id ) {
				continue;
			}

			$slug = (string) $item['slug'];

			$items[] = array(
				'key'         => self::dismiss_key( 'paused_' . (string) $item['type'] . '_' . $slug ),
				'slug'        => $slug,
				'type'        => (string) $item['type'],
				'message'     => (string) ( $item['error']['message'] ?? '' ),
				'snapshot_id' => $snapshot_id,
				'url'         => Admin::url( array( 'tab' => 'snapshots' ) ),
			);
		}

		return $items;
	}

	/**
	 * Normalise a dismiss key.
	 *
	 * `handle_dismiss()` reads the posted key through `sanitize_key()`, so a
	 * key built from a package directory with a capital letter or a dot
	 * (`My.Plugin`) would come back changed and never match what was stored.
	 * Both sides go through the same function, so they always agree.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	public static function dismiss_key( string $key ): string {
		return sanitize_key( $key );
	}

	/**
	 * A protection level below Full, on the plugin's own screen only, until
	 * dismissed.
	 */
	private static function render_level(): void {
		$data = self::level_data();

		$key = self::dismiss_key( 'level_' . $data['level'] );

		if ( 'full' === $data['level'] || self::is_dismissed( $key ) ) {
			return;
		}

		$data['key'] = $key;

		self::render_view( 'notice-level', $data );
	}

	/**
	 * The protection data both level notices render.
	 *
	 * @return array<string,mixed>
	 */
	private static function level_data(): array {
		return array_merge(
			Admin::protection(),
			array(
				'url' => Admin::url(),
				'key' => '',
			)
		);
	}

	/**
	 * Render one notice view.
	 *
	 * @param string              $view View basename.
	 * @param array<string,mixed> $data The view array.
	 */
	private static function render_view( string $view, array $data ): void {
		$dragonsafeupdates_view = array_merge(
			$data,
			array(
				'action_url' => Admin::post_url(),
				'nonce'      => wp_create_nonce( 'dragonsafeupdates_dismiss' ),
			)
		);

		require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/' . $view . '.php';
	}

	/**
	 * This user's dismissed keys.
	 *
	 * @return array<int,string>
	 */
	public static function dismissed(): array {
		$meta = get_user_meta( get_current_user_id(), self::META_KEY, true );

		return is_array( $meta ) ? array_values( array_filter( $meta, 'is_string' ) ) : array();
	}

	/**
	 * Whether this user has dismissed a key.
	 *
	 * @param string $key Dismiss key.
	 * @return bool
	 */
	public static function is_dismissed( string $key ): bool {
		return in_array( self::dismiss_key( $key ), self::dismissed(), true );
	}

	/**
	 * Record a dismissal for the current user.
	 *
	 * @param string $key Dismiss key.
	 */
	public static function dismiss( string $key ): void {
		$keys   = self::dismissed();
		$keys[] = self::dismiss_key( $key );

		update_user_meta( get_current_user_id(), self::META_KEY, array_values( array_unique( $keys ) ) );

		// The payload itself has not changed, but a dismissal is the one
		// moment an admin expects the screen to react immediately.
		self::flush();
	}

	/**
	 * Log a swallowed failure without ever letting it reach the page.
	 *
	 * @param \Throwable $throwable The failure.
	 */
	private static function log( \Throwable $throwable ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Dragon Safe Updates notices: ' . $throwable->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, behind WP_DEBUG, matching the fail-open rule in spec 1.9.
		}
	}
}
