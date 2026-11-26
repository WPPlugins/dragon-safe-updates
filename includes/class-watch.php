<?php
/**
 * Watch window: runtime fatal capture, correlation and paused packages.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Watch class.
 *
 * Some fatals only show up later than the update itself: the plugin's own
 * admin page, a cron job, a REST call. For `Settings::get( 'watch_hours' )`
 * after a passed update, this class is the plugin-side half of catching
 * those:
 *
 * - `watch_php_error()` is hooked on `wp_should_handle_php_error` (priority
 *   10, 2 args) and calls `record()` for every fatal-class error, deduping
 *   into `dsu_fatals` (schema: `Installer::fatals_sql()`) the same way
 *   Task 7's mu-loader shutdown watcher does
 *   (`dragonsafeupdates_loader_record_fatal()`): same `message_hash` recipe
 *   (`sha256( type|file|line|first 200 chars )`, the file relative to its
 *   package root), same
 *   `INSERT ... ON DUPLICATE KEY UPDATE count = count + 1`, real SQL `NULL`
 *   for an unattributed fatal - so a fatal caught by either path bumps the
 *   same row. Kept independent of the mu-loader file (which may not be
 *   installed) and of core's fatal-error handler entirely under WP-CLI: CLI
 *   fatals exit before later shutdown functions run, so this hook - which
 *   runs inside core's handler, before it decides whether to display or
 *   suppress the error - is the only capture path there. When the mu-loader
 *   IS installed, both it and this hook can see the same fatal in the same
 *   request (an early-load fatal that also survives to
 *   `wp_should_handle_php_error`); both check-then-set
 *   `$GLOBALS['dragonsafeupdates_fatals_recorded'][ $message_hash ]` before
 *   writing, so only the one that runs first actually issues the query -
 *   without that, the same fatal would double-count in one request.
 * - `correlate()` (pure) matches recorded fatals against recently-finished,
 *   passed updates of the same package within the watch window.
 * - `correlate_and_notify()` runs `correlate()` over live data and fires the
 *   frozen `dragonsafeupdates_watch_fatal` Pro seam once per update id,
 *   memoised in a transient for an hour so an admin page load doesn't
 *   re-fire the same alert every time.
 * - `paused()` reads `wp_paused_plugins()->get_all()` / `wp_paused_themes()->
 *   get_all()` (empty when either function is unavailable) and joins the
 *   newest snapshot for each paused package, if any.
 *
 * Nothing here renders a notice (Task 15) or sends an alert (Task 16); this
 * is only the data API both build on.
 */
class Watch {

	/**
	 * `error_get_last()['type']` values treated as fatal.
	 *
	 * @var array<int,int>
	 */
	private const FATAL_TYPES = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/**
	 * Verdicts a correlated update must have to be considered "passed".
	 *
	 * @var array<int,string>
	 */
	private const PASSED_VERDICTS = array( 'passed', 'passed_with_flags' );

	/**
	 * Transient holding update ids already notified via the Pro seam, so a
	 * repeat admin load doesn't re-fire the same alert. 1-hour TTL: shorter
	 * than the watch window, so a fatal that keeps recurring is still
	 * re-announced periodically rather than silenced for the whole window.
	 */
	private const NOTIFIED_TRANSIENT = 'dragonsafeupdates_watch_notified';

	/**
	 * How long the notified-transient remembers an update id.
	 */
	private const NOTIFIED_TTL = HOUR_IN_SECONDS;

	/**
	 * `$GLOBALS` key for the in-process "already recorded this request" set,
	 * shared with the mu-loader's `dragonsafeupdates_loader_record_fatal()`
	 * so the two capture paths don't double-count a fatal both of them see
	 * in the same request. Keyed by `message_hash`; value is unused (`true`).
	 */
	private const RECORDED_GLOBAL = 'dragonsafeupdates_fatals_recorded';

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Fully-prefixed `dsu_fatals` table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Update row store.
	 *
	 * @var Updates_Store
	 */
	private Updates_Store $updates;

	/**
	 * Snapshot row store.
	 *
	 * @var Snapshot_Store
	 */
	private Snapshot_Store $snapshots;

	/**
	 * Constructor.
	 *
	 * @param \wpdb          $wpdb      Database object.
	 * @param Updates_Store  $updates   Update row store.
	 * @param Snapshot_Store $snapshots Snapshot row store.
	 */
	public function __construct( \wpdb $wpdb, Updates_Store $updates, Snapshot_Store $snapshots ) {
		$this->wpdb      = $wpdb;
		$this->table     = $wpdb->prefix . 'dsu_fatals';
		$this->updates   = $updates;
		$this->snapshots = $snapshots;
	}

	/**
	 * `wp_should_handle_php_error` filter callback: records a fatal, if any,
	 * then returns `$should` exactly as received. Never throws - a broken
	 * `$wpdb` or an attribution edge case must not affect whether core
	 * handles the error.
	 *
	 * @param mixed $should The value core will use; passed through unchanged.
	 * @param mixed $error  `error_get_last()` shape, or whatever core passed.
	 * @return mixed `$should`, unchanged.
	 */
	public function watch_php_error( $should, $error ) {
		try {
			if ( is_array( $error ) ) {
				$this->record( $error, self::request_kind() );
			}
		} catch ( \Throwable $throwable ) {
			self::log_failure( $throwable, 'watch_php_error' );
		}

		return $should;
	}

	/**
	 * Classify the current request for `dsu_fatals.request_kind`, mirroring
	 * the mu-loader's precedence (`cli` > `cron` > `ajax` > `rest` > `admin`
	 * > `front`) so both capture paths agree on what a request "was".
	 *
	 * @return string
	 */
	public static function request_kind(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP_CLI is WP-CLI's own constant.
			return 'cli';
		}

		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return 'ajax';
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- REST_REQUEST is WordPress core's own constant.
			return 'rest';
		}

		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return 'admin';
		}

		return 'front';
	}

	/**
	 * Record one fatal into `dsu_fatals`, de-duplicated by `message_hash`.
	 * Only fatal-class error types are recorded; everything else is a cheap
	 * no-op. Never throws.
	 *
	 * SQL and hash recipe are kept byte-compatible with the mu-loader's
	 * `dragonsafeupdates_loader_record_fatal()` so a fatal caught by either
	 * path bumps the same row, but attribution here goes through
	 * `Attribution::package_from_path()` rather than the loader's own copy,
	 * since this class must work without the mu-loader installed.
	 *
	 * When the mu-loader is also installed, both it and this method can see
	 * the same fatal in one request; a no-op once `self::RECORDED_GLOBAL`
	 * already holds the hash (set by whichever of the two writes first)
	 * stops the row's `count` from being bumped twice for a single fatal.
	 *
	 * @param array<string,mixed> $error        `error_get_last()` shape (`type`, `file`, `line`, `message`).
	 * @param string              $request_kind One of `request_kind()`'s return values.
	 */
	public function record( array $error, string $request_kind ): void {
		try {
			$type = (int) ( $error['type'] ?? 0 );

			if ( ! in_array( $type, self::FATAL_TYPES, true ) ) {
				return;
			}

			$full    = (string) ( $error['file'] ?? '' );
			$line    = (int) ( $error['line'] ?? 0 );
			$message = (string) ( $error['message'] ?? '' );
			$located = Attribution::locate( $full );

			// Shown relative to the plugins or themes directory, as a reader
			// names the file; a file no package owns keeps its full path.
			$file = null !== $located && '' !== $located['rest'] ? $located['rest'] : $full;

			if ( null !== $located ) {
				$message = str_replace( $located['root'], '', $message );
			}

			$message = self::cut( $message, 1024 );
			$hash    = hash( 'sha256', $type . '|' . $file . '|' . $line . '|' . substr( $message, 0, 200 ) );

			if ( isset( $GLOBALS[ self::RECORDED_GLOBAL ][ $hash ] ) ) {
				return;
			}

			$attributed = Attribution::package_from_path( $full );
			$now_mysql  = gmdate( 'Y-m-d H:i:s' );

			// The hash and the attribution are taken over the whole path; what
			// is STORED has to fit the column, and the end of a path is the
			// part that names the file.
			$args = array( $this->table, $hash, (string) $type, self::tail( $file, 255 ), $line, $message );

			$attributed_type_sql = 'NULL';
			$attributed_slug_sql = 'NULL';

			if ( null !== $attributed ) {
				$attributed_type_sql = '%s';
				$attributed_slug_sql = '%s';
				$args[]              = $attributed['type'];
				$args[]              = self::cut( (string) $attributed['slug'], 191 );
			}

			$args[] = $request_kind;
			$args[] = $now_mysql;
			$args[] = $now_mysql;

			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- All replacement values are passed as a single array ($args), whose length varies with whether the fatal was attributed; $attributed_type_sql/$attributed_slug_sql interpolate only the fixed literal 'NULL' or '%s' token, never a value - an unattributed fatal must store real SQL NULL, not prepare()'s %s-for-null result of ''.
			$sql = $this->wpdb->prepare(
				"INSERT INTO %i ( message_hash, type, file, line, message, attributed_type, attributed_slug, request_kind, count, first_seen, last_seen )
				VALUES ( %s, %s, %s, %d, %s, {$attributed_type_sql}, {$attributed_slug_sql}, %s, 1, %s, %s )
				ON DUPLICATE KEY UPDATE count = count + 1, last_seen = VALUES(last_seen)",
				$args
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Insert/count of a de-duplicated fatal; $sql was built by prepare() above, not concatenated.
			if ( false !== $this->wpdb->query( $sql ) ) {
				$GLOBALS[ self::RECORDED_GLOBAL ][ $hash ] = true;
			}
		} catch ( \Throwable $throwable ) {
			self::log_failure( $throwable, 'record' );
		}
	}

	/**
	 * Match recorded fatals against recently-finished, passed updates of the
	 * same package, within the watch window. Pure: no `$wpdb`, no option
	 * reads, no globals but the given `$now`.
	 *
	 * One item per fatal that has at least one qualifying update: a fatal
	 * whose `attributed_type`/`attributed_slug` matches the update's
	 * `type`/`slug`, whose verdict is `passed` or `passed_with_flags`, whose
	 * `finished_at` is at or before the fatal's `last_seen`, and whose
	 * `finished_at` is within `$window_seconds` of `$now`. When several
	 * updates of the same package qualify for the same fatal, the newest
	 * (latest `finished_at`) is used. Results are sorted by `count` desc.
	 *
	 * @param array<int,array<string,mixed>> $fatals         `dsu_fatals` rows.
	 * @param array<int,array<string,mixed>> $recent_updates `dsu_updates` rows (`id`, `type`, `slug`, `to_version`, `finished_at`, `verdict`, `snapshot_id`).
	 * @param int                            $now            Current Unix timestamp.
	 * @param int                            $window_seconds Watch window, in seconds.
	 * @return array<int,array{update_id:int,type:string,slug:string,to_version:string,count:int,file:string,line:int,message:string,snapshot_id:?int,last_seen:mixed}>
	 */
	public static function correlate( array $fatals, array $recent_updates, int $now, int $window_seconds ): array {
		$items = array();

		foreach ( $fatals as $fatal ) {
			$type = $fatal['attributed_type'] ?? null;
			$slug = $fatal['attributed_slug'] ?? null;

			if ( null === $type || null === $slug || '' === $type || '' === $slug ) {
				continue;
			}

			$fatal_last_seen = self::to_ts( $fatal['last_seen'] ?? null );

			if ( null === $fatal_last_seen ) {
				continue;
			}

			$fatal_first_seen = self::to_ts( $fatal['first_seen'] ?? null );

			$best          = null;
			$best_finished = null;

			foreach ( $recent_updates as $update ) {
				if ( ( $update['type'] ?? null ) !== $type || ( $update['slug'] ?? null ) !== $slug ) {
					continue;
				}

				if ( ! in_array( $update['verdict'] ?? null, self::PASSED_VERDICTS, true ) ) {
					continue;
				}

				$finished = self::to_ts( $update['finished_at'] ?? null );

				if ( null === $finished ) {
					continue;
				}

				if ( $finished > $fatal_last_seen ) {
					continue;
				}

				// Already broken before the update: a fatal that was firing
				// before this update even started was not caused by it,
				// however often it has fired since.
				$started = self::to_ts( $update['started_at'] ?? null ) ?? $finished;

				if ( null !== $fatal_first_seen && $fatal_first_seen < $started ) {
					continue;
				}

				if ( ( $now - $finished ) > $window_seconds ) {
					continue;
				}

				if ( null === $best_finished || $finished > $best_finished ) {
					$best          = $update;
					$best_finished = $finished;
				}
			}

			if ( null === $best ) {
				continue;
			}

			$items[] = array(
				'update_id'   => (int) $best['id'],
				'type'        => (string) $type,
				'slug'        => (string) $slug,
				'to_version'  => (string) ( $best['to_version'] ?? '' ),
				'count'       => (int) ( $fatal['count'] ?? 0 ),
				'file'        => (string) ( $fatal['file'] ?? '' ),
				'line'        => (int) ( $fatal['line'] ?? 0 ),
				'message'     => (string) ( $fatal['message'] ?? '' ),
				'snapshot_id' => isset( $best['snapshot_id'] ) ? (int) $best['snapshot_id'] : null,
				'last_seen'   => $fatal['last_seen'] ?? null,
				'finished_at' => $best['finished_at'] ?? null,
			);
		}

		usort(
			$items,
			static function ( array $a, array $b ): int {
				return $b['count'] <=> $a['count'];
			}
		);

		return $items;
	}

	/**
	 * Run `correlate()` over live data and fire the frozen
	 * `dragonsafeupdates_watch_fatal` Pro seam once per correlated update,
	 * memoised for an hour so an admin page load doesn't re-fire the same
	 * alert every time. Never throws.
	 */
	public function correlate_and_notify(): void {
		try {
			$window_seconds = max( 1, (int) Settings::get( 'watch_hours' ) ) * HOUR_IN_SECONDS;
			$now            = time();

			$items = self::correlate( $this->recent_fatals( 500 ), $this->updates->recent( 200 ), $now, $window_seconds );

			if ( array() === $items ) {
				return;
			}

			$notified = get_transient( self::NOTIFIED_TRANSIENT );
			$notified = is_array( $notified ) ? $notified : array();
			$changed  = false;

			foreach ( $items as $item ) {
				$update_id = (int) $item['update_id'];

				if ( isset( $notified[ $update_id ] ) ) {
					continue;
				}

				$update_row = $this->updates->get( $update_id );

				if ( null === $update_row ) {
					continue;
				}

				/**
				 * Fires once a correlated fatal is found for a passed update
				 * still inside its watch window.
				 *
				 * Frozen Pro seam.
				 *
				 * @param array<string,mixed> $correlation_item One `correlate()` result item.
				 * @param array<string,mixed> $update_row       The full `dsu_updates` row it was matched to.
				 */
				// Memoised whether or not a listener throws: one that does
				// must not make every earlier item fire again on the next
				// rebuild, and must not stop the items after it.
				$notified[ $update_id ] = $now;
				$changed                = true;

				try {
					do_action( 'dragonsafeupdates_watch_fatal', $item, $update_row );
				} catch ( \Throwable $throwable ) {
					self::log_failure( $throwable, 'correlate_and_notify' );
				}
			}

			if ( $changed ) {
				set_transient( self::NOTIFIED_TRANSIENT, $notified, self::NOTIFIED_TTL );
			}
		} catch ( \Throwable $throwable ) {
			self::log_failure( $throwable, 'correlate_and_notify' );
		}
	}

	/**
	 * Packages WordPress itself paused (a fatal on a normal front-end
	 * request extension-loading pass), joined with the newest retained
	 * snapshot for that package, if any.
	 *
	 * @return array<int,array{type:string,slug:string,error:array<string,mixed>,snapshot_id?:int}>
	 */
	public function paused(): array {
		$items = array();

		foreach ( self::extension_errors( 'wp_paused_plugins' ) as $slug => $error ) {
			$items[] = $this->paused_item( 'plugin', (string) $slug, (array) $error );
		}

		foreach ( self::extension_errors( 'wp_paused_themes' ) as $slug => $error ) {
			$items[] = $this->paused_item( 'theme', (string) $slug, (array) $error );
		}

		return $items;
	}

	/**
	 * `wp_paused_plugins()`/`wp_paused_themes()` each return a
	 * `WP_Paused_Extensions_Storage` object (`wp-includes/error-protection.php`);
	 * the actual `[ extension_slug => error ]` array - keyed by the plugin's
	 * directory name, or the theme's stylesheet - comes from its `get_all()`.
	 * `get_all()` itself returns `array()` unless recovery mode is active or
	 * a paused-extensions option for the current storage type exists; that's
	 * core's behaviour and is not worked around here.
	 *
	 * @param string $accessor `wp_paused_plugins` or `wp_paused_themes`.
	 * @return array<string,array<string,mixed>>
	 */
	private static function extension_errors( string $accessor ): array {
		if ( ! function_exists( $accessor ) ) {
			return array();
		}

		$storage = $accessor();

		if ( ! is_object( $storage ) || ! method_exists( $storage, 'get_all' ) ) {
			return array();
		}

		return (array) $storage->get_all();
	}

	/**
	 * Build one `paused()` item, joining the newest snapshot for the package.
	 *
	 * @param string               $type  'plugin' or 'theme'.
	 * @param string               $slug  Package slug.
	 * @param array<string,mixed>  $error The paused error detail.
	 * @return array{type:string,slug:string,error:array<string,mixed>,snapshot_id?:int}
	 */
	private function paused_item( string $type, string $slug, array $error ): array {
		$item = array(
			'type'  => $type,
			'slug'  => $slug,
			'error' => $error,
		);

		$snapshots = $this->snapshots->for_package( $type, $slug );

		if ( array() !== $snapshots ) {
			$item['snapshot_id'] = (int) ( $snapshots[0]['id'] ?? 0 );
		}

		return $item;
	}

	/**
	 * The most recent fatals, newest first.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_fatals( int $limit ): array {
		$sql = $this->wpdb->prepare( 'SELECT * FROM %i ORDER BY last_seen DESC LIMIT %d', $this->table, $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A watch-window notice must reflect fatals recorded moments ago; $sql was built by prepare() above, not concatenated.
		return (array) $this->wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Delete the oldest fatal rows beyond a cap, keeping the newest `$keep`
	 * by `last_seen`. Called from the daily maintenance cron. Never throws.
	 *
	 * @param int $keep Rows to keep.
	 */
	public function purge( int $keep = 500 ): void {
		$keep = max( 0, $keep );

		try {
			$sql = $this->wpdb->prepare(
				'DELETE FROM %i WHERE id NOT IN ( SELECT id FROM ( SELECT id FROM %i ORDER BY last_seen DESC LIMIT %d ) t )',
				$this->table,
				$this->table,
				$keep
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Daily ring-cap sweep of dsu_fatals; $sql was built by prepare() above, not concatenated.
			$this->wpdb->query( $sql );
		} catch ( \Throwable $throwable ) {
			self::log_failure( $throwable, 'purge' );
		}
	}

	/**
	 * A string cut to at most `$bytes` bytes, on a character boundary.
	 * `substr()` alone can split a multibyte character, and a strict
	 * utf8mb4 column refuses the row that carries half of one.
	 *
	 * @param string $text  Text.
	 * @param int    $bytes Most bytes to keep.
	 */
	public static function cut( string $text, int $bytes ): string {
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}

		if ( function_exists( 'mb_strcut' ) ) {
			return (string) mb_strcut( $text, 0, $bytes, 'UTF-8' );
		}

		$cut = substr( $text, 0, $bytes );

		// Drop a trailing partial sequence: PCRE refuses invalid UTF-8.
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}

		return $cut;
	}

	/**
	 * The last `$bytes` bytes of a path, on a character boundary.
	 *
	 * @param string $path  Path.
	 * @param int    $bytes Most bytes to keep.
	 */
	public static function tail( string $path, int $bytes ): string {
		if ( strlen( $path ) <= $bytes ) {
			return $path;
		}

		$tail = substr( $path, -$bytes );

		while ( '' !== $tail && 1 !== preg_match( '//u', $tail ) ) {
			$tail = substr( $tail, 1 );
		}

		return $tail;
	}

	/**
	 * Record an exception that escaped one of this class's fail-open guards,
	 * without ever letting it reach the caller (spec 1.9).
	 *
	 * @param \Throwable $throwable The exception.
	 * @param string     $method    The method it escaped from.
	 */
	private static function log_failure( \Throwable $throwable, string $method ): void {
		$message = sprintf( 'Dragon Safe Updates: watch %s failed: %s in %s:%d', $method, $throwable->getMessage(), $throwable->getFile(), $throwable->getLine() );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fail-open (spec 1.9) needs a trace somewhere even when the database write itself is the thing that failed.
		error_log( $message );
	}

	/**
	 * Normalise a MySQL datetime string or Unix timestamp to a Unix
	 * timestamp. `$value` is always treated as UTC, matching how every
	 * datetime this plugin writes is stored.
	 *
	 * @param mixed $value Timestamp, numeric string, or MySQL datetime string.
	 * @return int|null Null when `$value` can't be parsed.
	 */
	private static function to_ts( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_numeric( $value ) ) {
			return (int) $value;
		}

		if ( is_string( $value ) && '' !== $value ) {
			$ts = strtotime( $value . ' UTC' );

			return false !== $ts ? $ts : null;
		}

		return null;
	}
}
