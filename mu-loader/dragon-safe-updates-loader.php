<?php
/**
 * Dragon Safe Updates loader.
 *
 * Installed into mu-plugins by Dragon Safe Updates, and removed when the
 * plugin is deactivated or deleted. It does two independent jobs on every
 * request:
 *
 * 1. Fatal-error watcher (always): records an early PHP fatal into
 *    `{prefix}dsu_fatals` via `register_shutdown_function()`, so a crash
 *    during a post-update watch window is captured even if it happens before
 *    the plugin itself has finished loading.
 * 2. Probe force-activation (only for a request carrying a valid,
 *    short-lived, HMAC-signed `X-DSU-Token`): temporarily unions a set of
 *    plugins into the active list so a probe can exercise a plugin that
 *    isn't (yet) activated, without persisting that to the database.
 *
 * @package DragonSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// DRAGONSAFEUPDATES_DIR_PLACEHOLDER.

/**
 * The plugins directory and the WordPress root, read in this one place.
 *
 * The plugin's own `DragonSafeUpdates\Paths` is not loaded yet when this
 * must-use file runs, so this mirrors it for the two directories the fatal
 * watcher needs: where packages live, and where core's own files start.
 *
 * @return array{plugins:string,core:string}
 */
function dragonsafeupdates_loader_dirs(): array {
	return array(
		'plugins' => defined( 'WP_PLUGIN_DIR' ) ? rtrim( (string) WP_PLUGIN_DIR, '/\\' ) : '',
		'core'    => rtrim( (string) ABSPATH, '/\\' ),
	);
}

/**
 * Find the plugin or theme root a fatal's file sits under.
 *
 * Pure string work against the directories WordPress reports (the plugins
 * directory, the registered theme directories and `get_theme_root()`); it
 * loads no plugin or theme code. Kept rule-for-rule in step with
 * `DragonSafeUpdates\Attribution::locate()`, which a parity test checks,
 * because this file runs without the plugin loaded.
 *
 * @param string                                   $file    File path, absolute or relative to the WordPress root.
 * @param array<int,array{0:string,1:string}>|null $roots   `[type, directory]` pairs; defaults to WordPress's own.
 * @param string|null                              $abspath WordPress root; defaults to WordPress's own.
 * @return array{type:string,rest:string,root:string}|null The root's type, the path below it, and the root as matched.
 */
function dragonsafeupdates_loader_locate( string $file, ?array $roots = null, ?string $abspath = null ): ?array {
	$normalise = static function ( string $path ): string {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( trim( $path ) );
		}

		$path = (string) preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', trim( $path ) ) );

		return ':' === substr( $path, 1, 1 ) ? ucfirst( $path ) : $path;
	};

	$path = $normalise( $file );

	if ( '' === $path ) {
		return null;
	}

	$dirs = dragonsafeupdates_loader_dirs();

	if ( null === $roots ) {
		$roots      = '' !== $dirs['plugins'] ? array( array( 'plugin', $dirs['plugins'] ) ) : array();
		$theme_dirs = isset( $GLOBALS['wp_theme_directories'] ) ? (array) $GLOBALS['wp_theme_directories'] : array();

		// get_theme_root() runs the `theme_root` filter, which can belong to
		// the very update being watched. If it throws, only the default theme
		// root is lost; the fatal is still recorded.
		try {
			if ( function_exists( 'get_theme_root' ) ) {
				$theme_dirs[] = get_theme_root();
			}
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
		}

		foreach ( array_unique( array_map( 'strval', $theme_dirs ) ) as $dir ) {
			$roots[] = array( 'theme', $dir );
		}
	}

	$base       = rtrim( $normalise( null !== $abspath ? $abspath : $dirs['core'] ), '/' ) . '/';
	$candidates = array();

	foreach ( $roots as $root ) {
		$dir = rtrim( $normalise( (string) $root[1] ), '/' );

		if ( '' === $dir ) {
			continue;
		}

		$dir         .= '/';
		$candidates[] = array( (string) $root[0], $dir );

		if ( '/' !== $base && str_starts_with( $dir, $base ) && strlen( $dir ) > strlen( $base ) ) {
			$candidates[] = array( (string) $root[0], substr( $dir, strlen( $base ) ) );
		}

		// PHP reports a fatal under the REAL path. When the plugins or
		// themes directory is a symlink, that is not the path WordPress
		// names it by.
		$real = realpath( rtrim( $dir, '/' ) );

		if ( is_string( $real ) && '' !== $real ) {
			$real = rtrim( $normalise( $real ), '/' ) . '/';

			if ( $real !== $dir ) {
				$candidates[] = array( (string) $root[0], $real );
			}
		}
	}

	// Longest prefix first, so a theme root nested inside another root wins.
	usort(
		$candidates,
		static function ( array $a, array $b ): int {
			return strlen( $b[1] ) <=> strlen( $a[1] );
		}
	);

	foreach ( $candidates as $candidate ) {
		if ( str_starts_with( $path, $candidate[1] ) ) {
			return array(
				'type' => $candidate[0],
				'rest' => substr( $path, strlen( $candidate[1] ) ),
				'root' => $candidate[1],
			);
		}
	}

	return null;
}

/**
 * Determine which plugin or theme a fatal's file belongs to, from its path.
 * Kept in step with `DragonSafeUpdates\Attribution::package_from_path()`.
 *
 * @param string                                   $file    File path, absolute or relative to the WordPress root.
 * @param array<int,array{0:string,1:string}>|null $roots   `[type, directory]` pairs; defaults to WordPress's own.
 * @param string|null                              $abspath WordPress root; defaults to WordPress's own.
 * @return array{type:string,slug:string}|null
 */
function dragonsafeupdates_loader_attribute( string $file, ?array $roots = null, ?string $abspath = null ): ?array {
	return dragonsafeupdates_loader_package( dragonsafeupdates_loader_locate( $file, $roots, $abspath ) );
}

/**
 * The package a located path belongs to: the first directory below its
 * root. A file directly in the root (a single-file plugin) has none.
 *
 * @param array{type:string,rest:string,root:string}|null $located `dragonsafeupdates_loader_locate()`'s answer.
 * @return array{type:string,slug:string}|null
 */
function dragonsafeupdates_loader_package( ?array $located ): ?array {
	if ( null === $located ) {
		return null;
	}

	$slash = strpos( $located['rest'], '/' );

	if ( false === $slash || 0 === $slash ) {
		return null;
	}

	return array(
		'type' => $located['type'],
		'slug' => substr( $located['rest'], 0, $slash ),
	);
}

/**
 * A string cut to at most `$bytes` bytes, on a character boundary. Kept in
 * step with `DragonSafeUpdates\Watch::cut()`.
 *
 * @param string $text  Text.
 * @param int    $bytes Most bytes to keep.
 * @return string
 */
function dragonsafeupdates_loader_cut( string $text, int $bytes ): string {
	if ( strlen( $text ) <= $bytes ) {
		return $text;
	}

	if ( function_exists( 'mb_strcut' ) ) {
		return (string) mb_strcut( $text, 0, $bytes, 'UTF-8' );
	}

	$cut = substr( $text, 0, $bytes );

	while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
		$cut = substr( $cut, 0, -1 );
	}

	return $cut;
}

/**
 * Stable identity for a fatal, so a repeat is counted rather than logged
 * again. `$file` and `$message` are expected to already be in their stored
 * form (relative to the package root where one owns the file), and the
 * message is cut to its first 200 characters here.
 *
 * @param int    $type    `error_get_last()['type']`.
 * @param string $file    File path.
 * @param int    $line    Line number.
 * @param string $message Error message, first 200 characters.
 * @return string
 */
function dragonsafeupdates_loader_message_hash( int $type, string $file, int $line, string $message ): string {
	return hash( 'sha256', $type . '|' . $file . '|' . $line . '|' . substr( $message, 0, 200 ) );
}

/**
 * Classify the current request for `dsu_fatals.request_kind`. Pure: takes
 * the already-evaluated booleans rather than reading globals/constants
 * itself, so the precedence order is testable without a WordPress bootstrap.
 *
 * Precedence: `cli` > `cron` > `ajax` > `rest` > `admin` > `front`.
 *
 * @param bool $cli   `defined( 'WP_CLI' ) && WP_CLI`.
 * @param bool $cron  `wp_doing_cron()`.
 * @param bool $ajax  `wp_doing_ajax()`.
 * @param bool $rest  `defined( 'REST_REQUEST' ) && REST_REQUEST`.
 * @param bool $admin `is_admin()`.
 * @return string
 */
function dragonsafeupdates_loader_request_kind( bool $cli, bool $cron, bool $ajax, bool $rest, bool $admin ): string {
	if ( $cli ) {
		return 'cli';
	}

	if ( $cron ) {
		return 'cron';
	}

	if ( $ajax ) {
		return 'ajax';
	}

	if ( $rest ) {
		return 'rest';
	}

	if ( $admin ) {
		return 'admin';
	}

	return 'front';
}

/**
 * Build and run the de-duplicated fatal insert/count-bump.
 *
 * Isolated from the shutdown handler so it can be exercised under a fake
 * `$wpdb` without a real fatal or a WordPress bootstrap. `attributed_type`/
 * `attributed_slug` are bound as literal SQL `NULL`, not an empty-string
 * `%s`, when the file can't be attributed - `wpdb::prepare()` turns a null
 * `%s` argument into `''`, which is a different (and wrong) stored value.
 *
 * A no-op, returning `true` without querying, when
 * `$GLOBALS['dragonsafeupdates_fatals_recorded'][ $message_hash ]` is
 * already set: the plugin's own `DragonSafeUpdates\Watch::record()`
 * (`includes/class-watch.php`) shares this same `$GLOBALS` key and hash
 * recipe, so on a request where both capture paths see the same fatal,
 * whichever ran first wins and this doesn't bump `count` a second time. This
 * file is loaded standalone (often before the main plugin), so the key is a
 * literal string here rather than `Watch::RECORDED_GLOBAL` - the two must be
 * kept in sync by hand.
 *
 * @param \wpdb                $wpdb         Database access.
 * @param string               $table        Fully prefixed table name (`{$wpdb->prefix}dsu_fatals`).
 * @param array<string,mixed>  $error        `error_get_last()` shape (`type`, `file`, `line`, `message`).
 * @param string               $request_kind One of `dragonsafeupdates_loader_request_kind()`'s return values.
 * @param int                  $now          Unix timestamp for `first_seen`/`last_seen`.
 * @return bool `true` when already recorded this request (a no-op) or the write succeeded; `false` when `$wpdb->query()` failed.
 */
function dragonsafeupdates_loader_record_fatal( \wpdb $wpdb, string $table, array $error, string $request_kind, int $now ): bool {
	$type    = (int) ( $error['type'] ?? 0 );
	$full    = (string) ( $error['file'] ?? '' );
	$line    = (int) ( $error['line'] ?? 0 );
	$message = (string) ( $error['message'] ?? '' );
	$located = dragonsafeupdates_loader_locate( $full );

	// Shown relative to the plugins or themes directory, as a reader names
	// the file; a file no package owns keeps its full path.
	$file = null !== $located && '' !== $located['rest'] ? $located['rest'] : $full;

	if ( null !== $located ) {
		$message = str_replace( $located['root'], '', $message );
	}

	$message = dragonsafeupdates_loader_cut( $message, 1024 );
	$hash    = dragonsafeupdates_loader_message_hash( $type, $file, $line, $message );

	if ( isset( $GLOBALS['dragonsafeupdates_fatals_recorded'][ $hash ] ) ) {
		return true;
	}

	$attributed = dragonsafeupdates_loader_package( $located );
	$now_mysql  = gmdate( 'Y-m-d H:i:s', $now );

	// Hashed and attributed over the whole path; stored to fit the column.
	$stored_file = $file;

	if ( strlen( $stored_file ) > 255 ) {
		$stored_file = substr( $stored_file, -255 );

		while ( '' !== $stored_file && 1 !== preg_match( '//u', $stored_file ) ) {
			$stored_file = substr( $stored_file, 1 );
		}
	}

	$args = array( $table, $hash, (string) $type, $stored_file, $line, $message );

	$attributed_type_sql = 'NULL';
	$attributed_slug_sql = 'NULL';

	if ( null !== $attributed ) {
		$attributed_type_sql = '%s';
		$attributed_slug_sql = '%s';
		$args[]              = $attributed['type'];
		$args[]              = dragonsafeupdates_loader_cut( (string) $attributed['slug'], 191 );
	}

	$args[] = $request_kind;
	$args[] = $now_mysql;
	$args[] = $now_mysql;

	// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- All replacement values are passed as a single array ($args), whose length varies with whether the fatal was attributed; $attributed_type_sql/$attributed_slug_sql interpolate only the fixed literal 'NULL' or '%s' token, never a value - an unattributed fatal must store real SQL NULL, not prepare()'s %s-for-null result of ''.
	$sql = $wpdb->prepare(
		"INSERT INTO %i ( message_hash, type, file, line, message, attributed_type, attributed_slug, request_kind, count, first_seen, last_seen )
		VALUES ( %s, %s, %s, %d, %s, {$attributed_type_sql}, {$attributed_slug_sql}, %s, 1, %s, %s )
		ON DUPLICATE KEY UPDATE count = count + 1, last_seen = VALUES(last_seen)",
		$args
	);
	// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Insert/count of a de-duplicated fatal; $sql was built by prepare() above, not concatenated.
	$result = false !== $wpdb->query( $sql );

	if ( $result ) {
		$GLOBALS['dragonsafeupdates_fatals_recorded'][ $hash ] = true;
	}

	return $result;
}

/**
 * Shutdown handler: record a PHP fatal, if any, into `dsu_fatals`.
 *
 * Registered unconditionally below, so it runs on every request regardless
 * of whether this request also carries a probe token. Must never throw, and
 * must cost nothing beyond a single `error_get_last()` call when there is no
 * fatal. A thin wrapper around `dragonsafeupdates_loader_record_fatal()` -
 * everything it does beyond gathering inputs (the fatal-type filter, the
 * cached table-existence check, reading the request-kind globals) is here so
 * that function can be tested with a fake `$wpdb` and no real fatal.
 */
function dragonsafeupdates_loader_watch_fatal(): void {
	global $wpdb;

	$error = error_get_last();

	if ( null === $error ) {
		return;
	}

	if ( ! in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
		return;
	}

	if ( ! isset( $wpdb ) || ! ( $wpdb instanceof \wpdb ) ) {
		return;
	}

	try {
		$table = $wpdb->prefix . 'dsu_fatals';

		static $table_exists = null;

		if ( null === $table_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One cheap existence check per request; the table name is %s-placeholder'd through prepare(), not concatenated.
			$table_exists = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}

		if ( ! $table_exists ) {
			return;
		}

		$request_kind = dragonsafeupdates_loader_request_kind(
			defined( 'WP_CLI' ) && WP_CLI, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WP_CLI is WP-CLI's own constant.
			function_exists( 'wp_doing_cron' ) && wp_doing_cron(),
			function_exists( 'wp_doing_ajax' ) && wp_doing_ajax(),
			defined( 'REST_REQUEST' ) && REST_REQUEST, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- REST_REQUEST is WordPress core's own constant.
			function_exists( 'is_admin' ) && is_admin()
		);

		dragonsafeupdates_loader_record_fatal( $wpdb, $table, $error, $request_kind, time() );
	} catch ( \Throwable $throwable ) {
		return;
	}
}

register_shutdown_function( 'dragonsafeupdates_loader_watch_fatal' );

if ( ! isset( $_SERVER['HTTP_X_DSU_TOKEN'] ) || ! defined( 'DRAGONSAFEUPDATES_LOADER_PLUGIN_DIR' ) ) {
	return;
}

if ( ! file_exists( DRAGONSAFEUPDATES_LOADER_PLUGIN_DIR . 'includes/class-token.php' ) ) {
	return;
}

require_once DRAGONSAFEUPDATES_LOADER_PLUGIN_DIR . 'includes/class-token.php';

/**
 * Resolve the token once. Returns the verified payload or null.
 */
function dragonsafeupdates_loader_payload(): ?array {
	static $resolved = false;
	static $payload  = null;

	if ( $resolved ) {
		return $payload;
	}
	$resolved = true;

	// The token is base64 and hex, which sanitize_text_field() leaves as
	// it is. esc_url_raw() only percent-encodes what the binding decodes
	// again, so the request URI still matches the signer's target.
	$token   = isset( $_SERVER['HTTP_X_DSU_TOKEN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_DSU_TOKEN'] ) ) : '';
	$uri     = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	$payload = dragonsafeupdates_loader_verify( $token, (string) get_option( 'dragonsafeupdates_secret', '' ), $uri, $method, time() );

	return $payload;
}

/**
 * Verify a presented token against the request it came with.
 *
 * Bound to the path AND the query, through the same helper the signer uses:
 * the path alone would let a captured token be replayed against any other
 * action on the same path for the rest of its 60 seconds.
 *
 * @param string $token  Presented token.
 * @param string $secret Shared secret.
 * @param string $uri    Request URI, through `esc_url_raw()`.
 * @param string $method Request method.
 * @param int    $now    Current Unix timestamp.
 * @return array<string,mixed>|null The verified payload, or null.
 */
function dragonsafeupdates_loader_verify( string $token, string $secret, string $uri, string $method, int $now ): ?array {
	return \DragonSafeUpdates\Token::verify( $token, $secret, $now, \DragonSafeUpdates\Token::bound_target( $uri ), $method );
}

add_filter(
	'option_active_plugins',
	static function ( $active ) {
		$payload = dragonsafeupdates_loader_payload();

		if ( null === $payload || ! is_array( $active ) ) {
			return $active;
		}

		$force_active = (array) ( $payload['force_active'] ?? array() );

		return array_values( array_unique( array_merge( $active, $force_active ) ) );
	},
	PHP_INT_MIN
);

// The read filter above hands out a unioned active-plugins list for this
// probe request only. If anything then writes that list back to the
// database, the force-activated plugin(s) would be persisted as permanently
// active. Block active-plugins writes for the duration of a probe request by
// forcing the update to a no-op.
add_filter(
	'pre_update_option_active_plugins',
	static function ( $value, $old_value ) {
		if ( null === dragonsafeupdates_loader_payload() ) {
			return $value;
		}

		return $old_value;
	},
	PHP_INT_MAX,
	2
);
