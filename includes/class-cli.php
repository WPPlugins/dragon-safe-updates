<?php
/**
 * WP-CLI commands.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

use DragonSafeUpdates\Admin\Tab_Snapshots;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `wp dragon-safe-updates` commands: the same "update safely" queue, manual
 * rollback, and probe/history/preflight diagnostics the admin screens
 * offer, for scripted/CI use and for sites where the "Update safely" button
 * is impractical (many packages, headless admin). `snapshots`/`hold` are
 * registered as their own container commands (`CLI_Snapshots`/`CLI_Hold`)
 * so this class stays focused on the update/rollback/diagnostic surface.
 *
 * WP-CLI runs as whoever invokes it - a bare `wp` call has no current user
 * at all (id 0, no capabilities). `update`/`rollback`/`probe`/`snapshots`/
 * `hold clear` need an authenticated user - probes carry an admin's auth
 * cookies, a recorded row's `initiated_by` should name someone, and every
 * capability check below would otherwise always fail - so each calls
 * `CLI_Support::ensure_admin_user()` FIRST: when no `--user` was given
 * (`get_current_user_id()` is still 0), it signs the process in as the
 * lowest-ID administrator with `wp_set_current_user()` and says so. Pass
 * WP-CLI's own `--user=<id|login>` to attribute a run to someone specific -
 * and to have the capability checks that follow mean something again.
 */
class CLI {

	/**
	 * `history`'s field set.
	 */
	const HISTORY_FIELDS = array( 'id', 'type', 'slug', 'from_version', 'to_version', 'verdict', 'path', 'initiated_by', 'created_at' );

	/**
	 * Register the command and its `snapshots`/`hold` sub-namespaces.
	 * No-op outside WP-CLI.
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		\WP_CLI::add_command( 'dragon-safe-updates', self::class );
		\WP_CLI::add_command( 'dragon-safe-updates snapshots', CLI_Snapshots::class );
		\WP_CLI::add_command( 'dragon-safe-updates hold', CLI_Hold::class );
	}

	/**
	 * Update one or more plugins/themes through the safe-update queue:
	 * snapshot, install, probe, and roll back automatically on a hard
	 * failure - the same engine the "Update safely" button drives.
	 *
	 * ## OPTIONS
	 *
	 * [<slug>...]
	 * : One or more plugin directory slugs (or theme stylesheets) to update.
	 * Ignored when --all is given.
	 *
	 * [--all]
	 * : Update every plugin/theme WordPress currently offers an update for.
	 *
	 * [--type=<type>]
	 * : Limit to `plugin` or `theme`. Default: both.
	 *
	 * [--format=<format>]
	 * : table (one line per package) or json. Default: table. `--json` is
	 * WP-CLI's own shorthand for `--format=json` - its runner rewrites the
	 * flag before a command's synopsis is validated, so a command that
	 * declares `--json` itself is refused with "unknown --format parameter".
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates update akismet
	 *     wp dragon-safe-updates update --all --type=plugin
	 *     wp dragon-safe-updates update akismet --json
	 *
	 * @param array<int,string>    $args       Positional args: slugs.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function update( $args, $assoc_args ): void {
		$all         = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$type_filter = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'type', '' );

		if ( '' !== $type_filter && ! in_array( $type_filter, array( 'plugin', 'theme' ), true ) ) {
			\WP_CLI::error( 'Invalid --type. Use plugin or theme.' );
		}

		if ( ! $all && array() === $args ) {
			\WP_CLI::error( 'Provide one or more slugs, or --all.' );
		}

		$json = self::wants_json( $assoc_args );

		CLI_Support::ensure_admin_user();

		if ( 'theme' !== $type_filter ) {
			CLI_Support::require_cap( 'update_plugins' );
		}

		$requested = self::resolve_update_packages( $args, $all, $type_filter );

		foreach ( $requested as $package ) {
			if ( 'theme' === $package['type'] ) {
				CLI_Support::require_cap( 'update_themes' );

				break;
			}
		}

		if ( array() === $requested ) {
			\WP_CLI::error( 'None of the given packages have a pending update.' );
		}

		$plugin = Plugin::get_instance();
		$job_id = $plugin->queue()->start( $requested, get_current_user_id() );

		if ( is_wp_error( $job_id ) ) {
			\WP_CLI::error( $job_id->get_error_message() );
		}

		$results = array();

		do {
			$outcome = $plugin->queue()->tick( (int) $job_id, null );

			if ( is_wp_error( $outcome ) ) {
				\WP_CLI::error( $outcome->get_error_message() );
			}

			if ( null !== $outcome['result'] ) {
				$results[] = $outcome['result'];

				if ( ! $json ) {
					$row = $plugin->updates()->get( (int) $outcome['result']['row_id'] );
					\WP_CLI::log( CLI_Format::update_line( $row ?? $outcome['result'] ) );
				}
			}
		} while ( ! $outcome['done'] );

		if ( $json ) {
			\WP_CLI::log( (string) wp_json_encode( $results ) );
		}

		$broken = array_filter(
			$results,
			static fn( array $result ): bool => CLI_Format::is_broken( $result )
		);

		if ( array() !== $broken ) {
			\WP_CLI::warning( 'One or more updates broke the site (rolled back, or left in place and failing). See history for details.' );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( 'Update queue finished.' );
	}

	/**
	 * Roll back a plugin or theme by hand: restore a retained snapshot, or
	 * reinstall a specific WordPress.org release.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Plugin directory slug or theme stylesheet.
	 *
	 * [--type=<type>]
	 * : `plugin` or `theme`. Default: plugin.
	 *
	 * [--to=<version>]
	 * : Reinstall this exact version from WordPress.org, through the normal
	 * upgrader (so it is snapshotted and probed like any other update).
	 * Mutually exclusive with --snapshot.
	 *
	 * [--snapshot=<id>]
	 * : Restore this specific snapshot id (from `snapshots list`). Default:
	 * the newest retained snapshot for the package. Mutually exclusive with --to.
	 *
	 * [--tables]
	 * : Also restore the package's own database tables, when a snapshot has them.
	 *
	 * [--options]
	 * : Also restore every option this snapshot can safely replay.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates rollback akismet
	 *     wp dragon-safe-updates rollback akismet --snapshot=42 --tables --options
	 *     wp dragon-safe-updates rollback akismet --to=5.2
	 *
	 * @param array<int,string>    $args       Positional args: the slug.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function rollback( $args, $assoc_args ): void {
		$slug = isset( $args[0] ) ? sanitize_text_field( $args[0] ) : '';

		if ( '' === $slug ) {
			\WP_CLI::error( 'Provide a plugin or theme slug.' );
		}

		$type = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'type', 'plugin' );

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			\WP_CLI::error( 'Invalid --type. Use plugin or theme.' );
		}

		$to          = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'to', '' );
		$snapshot_id = absint( \WP_CLI\Utils\get_flag_value( $assoc_args, 'snapshot', 0 ) );

		if ( '' !== $to && $snapshot_id > 0 ) {
			\WP_CLI::error( 'Use either --to or --snapshot, not both.' );
		}

		// Sign in as an administrator FIRST when no --user was given, so the
		// capability checks right below (which a real, logged-out WP-CLI
		// invocation would otherwise always fail) pass for the common case,
		// while an explicit low-privilege --user is still refused by them.
		CLI_Support::ensure_admin_user();

		CLI_Support::require_cap( 'theme' === $type ? 'update_themes' : 'update_plugins' );
		CLI_Support::require_cap( 'theme' === $type ? 'install_themes' : 'install_plugins' );

		if ( '' !== $to ) {
			self::rollback_to_wporg_version( $type, $slug, $to );
			return;
		}

		if ( ! Admin_Actions::filesystem_is_direct() ) {
			\WP_CLI::error( "This site's filesystem method does not support a manual rollback." );
		}

		$plugin = Plugin::get_instance();
		$row    = $snapshot_id > 0
			? $plugin->snapshots()->get( $snapshot_id )
			: ( $plugin->snapshots()->for_package( $type, $slug )[0] ?? null );

		if ( null === $row || (string) $row['type'] !== $type || (string) $row['slug'] !== $slug ) {
			\WP_CLI::error( 'No matching snapshot was found to roll back to.' );
		}

		$tables       = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'tables', false );
		$want_options = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'options', false );
		$option_names = $want_options ? Manual_Rollback::restorable_option_names( $row ) : array();

		$result = Manual_Rollback::perform( $row, $tables, $option_names );

		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}

		\WP_CLI::log( sprintf( '%s %s: %s', $type, $slug, strtoupper( $result['verdict'] ) ) );

		$report = self::rollback_report( (string) $result['notice'] );

		if ( '' !== $report['warning'] ) {
			\WP_CLI::warning( $report['warning'] );
		}

		if ( 0 !== $report['exit'] ) {
			\WP_CLI::halt( $report['exit'] );
		}

		\WP_CLI::success( $report['success'] );
	}

	/**
	 * What `rollback` prints for a notice code, and what it exits with. PURE.
	 *
	 * `rolled_back_incomplete` exits 0: the package's files came back and the
	 * site is running the old code again, so the rollback DID work - a table
	 * or option step that did not complete is something to read, not a
	 * failed command. A script that rolls back and checks `$?` must not be
	 * told a working site failed.
	 *
	 * The two non-zero cases are the ones a script has to act on, and they
	 * are different problems: the files could not be put back
	 * (`rollback_failed`), or they were put back and the site still fails
	 * its check (`rolled_back_site_failing`).
	 *
	 * @param string $notice A `Manual_Rollback::perform()` notice code.
	 * @return array{warning:string,success:string,exit:int}
	 */
	public static function rollback_report( string $notice ): array {
		if ( 'rolled_back' === $notice ) {
			return array(
				'warning' => '',
				'success' => 'Rolled back.',
				'exit'    => 0,
			);
		}

		if ( 'rolled_back_incomplete' === $notice ) {
			return array(
				'warning' => 'Part of the restore did not complete. See history for which steps failed.',
				'success' => 'Rolled back.',
				'exit'    => 0,
			);
		}

		// The files went back, so the rollback itself worked - but the site
		// still fails its check, which IS something a script must act on.
		// Different problem from "the files could not be put back", and it
		// says so rather than sending anyone to look at the filesystem.
		if ( 'rolled_back_site_failing' === $notice ) {
			return array(
				'warning' => 'The files were restored, but the site still failed its check afterwards. See history for the detail.',
				'success' => '',
				'exit'    => 1,
			);
		}

		return array(
			'warning' => 'The rollback did not finish: the files could not be put back. See history for details.',
			'success' => '',
			'exit'    => 1,
		);
	}

	/**
	 * `rollback --to=<version>`: validate against WordPress.org, then
	 * install through the normal upgrader.
	 *
	 * @param string $type    'plugin' or 'theme'.
	 * @param string $slug    Package slug.
	 * @param string $version Requested version.
	 */
	private static function rollback_to_wporg_version( string $type, string $slug, string $version ): void {
		if ( ! Tab_Snapshots::is_wporg( $type, $slug ) ) {
			\WP_CLI::error( sprintf( '"%s" is not served by WordPress.org.', $slug ) );
		}

		if ( ! in_array( $version, Tab_Snapshots::wporg_versions( $type, $slug ), true ) ) {
			\WP_CLI::error( sprintf( 'WordPress.org does not list version %1$s for "%2$s".', $version, $slug ) );
		}

		$installed = Manual_Rollback::install_wporg_version( $type, $slug, $version );

		if ( is_wp_error( $installed ) ) {
			\WP_CLI::error( $installed->get_error_message() );
		}

		if ( ! $installed ) {
			\WP_CLI::error( 'The reinstall failed. Check the site error log.' );
		}

		// `install_wporg_version()` reads the version back off disk, so this
		// only ever prints for an install that actually landed.
		\WP_CLI::success( sprintf( '%1$s is now on %2$s. See history for the test result.', $slug, $version ) );
	}

	/**
	 * Probe the site right now, the same targets/verdict logic a real
	 * update's post-install check uses.
	 *
	 * The reading is also saved as this site's baseline, so the next update
	 * has something trustworthy to compare against.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (one line per target) or json (the full results and decision).
	 * Default: table. `--json` is WP-CLI's own shorthand for
	 * `--format=json`; see `update` above.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates probe
	 *     wp dragon-safe-updates probe --json
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function probe( $args, $assoc_args ): void {
		unset( $args );

		$json = self::wants_json( $assoc_args );

		CLI_Support::ensure_admin_user();
		CLI_Support::require_cap( 'update_plugins' );

		$targets  = Probe_Targets::resolve( new Settings() );
		$results  = Prober::run( $targets );
		$decision = Verdict::decide( array(), $results );

		// Keep the reading, exactly as the Probes screen's "Run probes now"
		// button does (`Ajax::handle_run_probes()`). Without this a site
		// driven entirely from WP-CLI never records a baseline before its
		// first update, and the bulk path - which is what `wp plugin update`
		// uses, and where core's maintenance mode makes an in-run baseline
		// impossible - then has nothing to compare against, so a white screen
		// after an update reads as `home_not_ok` with no trusted baseline and
		// is never rolled back.
		$saved = array() !== Baseline::usable( $results );

		Baseline::remember( $results, $targets );

		if ( $json ) {
			\WP_CLI::log(
				(string) wp_json_encode(
					array(
						'results'  => $results,
						'decision' => $decision,
						'saved'    => $saved,
					)
				)
			);
			return;
		}

		$hard  = (array) $decision['hard'];
		$flags = (array) $decision['flags'];

		foreach ( $results as $key => $result ) {
			unset( $result );

			if ( isset( $hard[ $key ] ) ) {
				\WP_CLI::log( sprintf( '%s: HARD FAILURE (%s)', $key, $hard[ $key ] ) );
			} elseif ( isset( $flags[ $key ] ) ) {
				\WP_CLI::log( sprintf( '%s: flagged (%s)', $key, implode( ', ', (array) $flags[ $key ] ) ) );
			} else {
				\WP_CLI::log( sprintf( '%s: ok', $key ) );
			}
		}

		\WP_CLI::log(
			$saved
				? 'Saved as this site\'s baseline for the next update.'
				: 'Nothing conclusive to save: this site\'s baseline is unchanged.'
		);

		if ( array() !== $hard ) {
			\WP_CLI::warning( 'One or more probes hard-failed.' );
			\WP_CLI::halt( 1 );
		}

		\WP_CLI::success( 'Probes passed.' );
	}

	/**
	 * List past updates Dragon Safe Updates recorded.
	 *
	 * ## OPTIONS
	 *
	 * [--verdict=<verdict>]
	 * : Only rows with this verdict (passed, passed_with_flags, rolled_back,
	 * rollback_failed, held, untested).
	 *
	 * [--limit=<n>]
	 * : Max rows. Default: 20.
	 *
	 * [--format=<format>]
	 * : table, json, or csv. CSV cells are neutralised against spreadsheet
	 * formula injection. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates history
	 *     wp dragon-safe-updates history --verdict=rolled_back --limit=5
	 *     wp dragon-safe-updates history --format=csv > history.csv
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function history( $args, $assoc_args ): void {
		unset( $args );

		$verdict = sanitize_key( (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'verdict', '' ) );
		$limit   = max( 1, absint( \WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 20 ) ) );
		$format  = CLI_Support::require_table_format( $assoc_args );

		$filters = '' !== $verdict ? array( 'verdict' => $verdict ) : array();
		$rows    = Plugin::get_instance()->updates()->query( $filters, $limit, 0 );
		$items   = CLI_Format::history_rows( $rows );

		if ( array() === $items ) {
			\WP_CLI::success( 'No matching rows.' );
			return;
		}

		if ( 'csv' === $format ) {
			CLI_Support::output_csv( $items, self::HISTORY_FIELDS );
			return;
		}

		\WP_CLI\Utils\format_items( $format, $items, self::HISTORY_FIELDS );
	}

	/**
	 * Show the last recorded change-risk report for a package.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Plugin directory slug or theme stylesheet.
	 *
	 * [--type=<type>]
	 * : `plugin` or `theme`. Default: plugin.
	 *
	 * [--version=<version>]
	 * : Only a row that updated TO this version. Default: the most recent
	 * recorded row for the package that has a risk report.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates risk akismet
	 *     wp dragon-safe-updates risk akismet --version=5.3
	 *
	 * @param array<int,string>    $args       Positional args: the slug.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function risk( $args, $assoc_args ): void {
		$slug = isset( $args[0] ) ? sanitize_text_field( $args[0] ) : '';

		if ( '' === $slug ) {
			\WP_CLI::error( 'Provide a plugin or theme slug.' );
		}

		$type = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'type', 'plugin' );

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			\WP_CLI::error( 'Invalid --type. Use plugin or theme.' );
		}

		$version = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'version', '' );
		$rows    = Plugin::get_instance()->updates()->query(
			array(
				'type' => $type,
				'slug' => $slug,
			),
			50,
			0
		);

		foreach ( $rows as $row ) {
			if ( '' !== $version && (string) ( $row['to_version'] ?? '' ) !== $version ) {
				continue;
			}

			$risk = is_array( $row['risk'] ?? null ) ? $row['risk'] : array();

			if ( array() === $risk ) {
				continue;
			}

			\WP_CLI::log(
				sprintf(
					'%1$s %2$s -> %3$s: max %4$s',
					$slug,
					(string) ( $row['from_version'] ?? '' ),
					(string) ( $row['to_version'] ?? '' ),
					strtoupper( (string) ( $risk['max'] ?? 'none' ) )
				)
			);

			foreach ( (array) ( $risk['signals'] ?? array() ) as $signal ) {
				\WP_CLI::log(
					sprintf(
						'  [%1$s] %2$s %3$s: %4$s',
						strtoupper( (string) ( $signal['severity'] ?? '' ) ),
						(string) ( $signal['code'] ?? '' ),
						(string) ( $signal['file'] ?? '' ),
						(string) ( $signal['detail'] ?? '' )
					)
				);
			}

			\WP_CLI::log( Risk_Scanner::DISCLAIMER );
			return;
		}

		\WP_CLI::error( 'No recorded risk report for that package. Run an update first.' );
	}

	/**
	 * Re-measure how much protection this site's environment can give.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-safe-updates preflight
	 *     wp dragon-safe-updates preflight --format=json
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function preflight( $args, $assoc_args ): void {
		unset( $args );

		$format = (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( 'Invalid --format. Use table or json.' );
		}

		$result = Preflight::run( true );
		$level  = Preflight::level( $result );

		if ( 'json' === $format ) {
			\WP_CLI::log( (string) wp_json_encode( array_merge( $result, array( 'level' => $level ) ) ) );
			return;
		}

		\WP_CLI::log( sprintf( 'Protection level: %s', strtoupper( $level ) ) );

		foreach ( Preflight::reasons( $result ) as $reason ) {
			\WP_CLI::log( ' - ' . $reason );
		}

		if ( 'full' === $level ) {
			\WP_CLI::success( 'Full protection.' );
			return;
		}

		\WP_CLI::warning( sprintf( 'Protection is %s.', $level ) );
	}

	/**
	 * Whether this call asked for JSON.
	 *
	 * WP-CLI rewrites a bare `--json` to `--format=json` in its runner,
	 * before the command's own synopsis is validated, so a command that
	 * declares `[--json]` is refused outright ("unknown --format parameter")
	 * and can never see the flag. Both spellings are read here, and
	 * `--format` is what the synopsis declares.
	 *
	 * Public only so the rule can be asserted directly in the unit suite -
	 * nothing outside this class calls it.
	 *
	 * @param array<string,string> $assoc_args Flags.
	 */
	public static function wants_json( array $assoc_args ): bool {
		if ( (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'json', false ) ) {
			return true;
		}

		return 'json' === (string) \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
	}

	/**
	 * Resolve requested slugs (or every offered package, for --all) against
	 * the site's OWN update transients into `Queue_Handler::start()`'s
	 * `{type, file}` shape - a slug that has no pending update is silently
	 * dropped, same as the ability path.
	 *
	 * @param array<int,string> $slugs       Requested slugs (plugin directory or theme stylesheet).
	 * @param bool               $all         Whether to take every offered package regardless of `$slugs`.
	 * @param string             $type_filter '', 'plugin', or 'theme'.
	 * @return array<int,array{type:string,file:string}>
	 */
	private static function resolve_update_packages( array $slugs, bool $all, string $type_filter ): array {
		$transients = array(
			'plugin' => get_site_transient( 'update_plugins' ),
			'theme'  => get_site_transient( 'update_themes' ),
		);

		$packages = array();

		foreach ( $transients as $type => $transient ) {
			if ( '' !== $type_filter && $type_filter !== $type ) {
				continue;
			}

			if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				continue;
			}

			foreach ( array_keys( $transient->response ) as $file ) {
				$meta = Package_Context::package_meta( $type, (string) $file );

				if ( $all || in_array( $meta['slug'], $slugs, true ) || in_array( (string) $file, $slugs, true ) ) {
					$packages[] = array(
						'type' => $type,
						'file' => (string) $file,
					);
				}
			}
		}

		return $packages;
	}
}
