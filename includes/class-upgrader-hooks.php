<?php
/**
 * Where Safe Updates hooks into the core upgrader.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Upgrader_Hooks class.
 *
 * The three hooks of spec 1.2, in the order core actually fires them inside
 * `WP_Upgrader::install_package()` and `run()`:
 *
 * 1. `upgrader_pre_install` - baseline probes (once per run) and the snapshot.
 *    Core fires this at line 555 of `class-wp-upgrader.php`, BEFORE
 *    `upgrader_source_selection` at line 600 (spec 1.1 has the two the other
 *    way round; core is the authority). It is passed only `$response` and
 *    `$hook_extra` - no upgrader - which is why the run registry below can
 *    start a run without one and bind it when the upgrader first appears.
 * 2. `upgrader_source_selection` - the change-risk scan and the Pro hold. The
 *    snapshot already exists by now, and core has not yet moved anything on
 *    disk (the temp-backup move is line 606, after this filter), so returning
 *    a `WP_Error` here still aborts with nothing changed.
 * 3. `upgrader_process_complete` - opcache guard, probes, verdict, rollback,
 *    rows, skin lines, transients, holds, the recorded action and the emails.
 *
 * Only `plugin`/`theme` updates are handled. On the bulk and AJAX paths core
 * passes neither `type` nor `action` in the per-package `hook_extra` (see
 * `Plugin_Upgrader::bulk_upgrade()`), so `resolve_package_context()` infers
 * both from the `plugin`/`theme` keys - one shared guard, used by all three
 * handlers, so they cannot drift apart.
 *
 * Fail open (spec 1.9): every handler body is wrapped in `try`/`catch
 * (\Throwable)` and returns its incoming value. Nothing this plugin does may
 * block, delay or revert an update; the one deliberate block is the Pro hold.
 *
 * Collaborators come in through the constructor's `$deps` array so tests can
 * run the whole engine without a filesystem, a loopback or MySQL. Keys, all
 * optional:
 * `wpdb`, `settings`, `snapshot`, `snapshots`, `updates`, `versions`,
 * `rollback`, `emails` (objects), and the callables `targets( Settings )`,
 * `probe( array $targets, array $opts )`, `risk( string $old, string $new )`,
 * `opcache()` (an `Opcache::decide()` result), `sleep( int )` and `clock()`.
 */
class Upgrader_Hooks {

	/**
	 * How long a per-package verdict transient lives, for the Plugins-screen
	 * badge that reads it.
	 */
	private const VERDICT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds to give PHP for the probe set, when we are allowed to ask.
	 */
	private const TIME_LIMIT = 300;

	/**
	 * How long a force-active probe token stays valid.
	 */
	private const TOKEN_TTL = 60;

	/**
	 * Option holding the last probe set this site recorded, used as a
	 * baseline when the in-run one is unusable.
	 *
	 * The store itself is `Baseline` (Task 16b); this alias stays because the
	 * option name is referenced from screens, tests and `uninstall.php`, and
	 * a literal string duplicated across files is how copies drift apart.
	 */
	public const LAST_PROBE_OPTION = Baseline::OPTION;

	/**
	 * Injected collaborators; see the class docblock.
	 *
	 * @var array<string,mixed>
	 */
	private array $deps;

	/**
	 * Upgrader instance to its run.
	 *
	 * @var \SplObjectStorage
	 */
	private \SplObjectStorage $runs;

	/**
	 * The run being built. `upgrader_pre_install` has no upgrader to key on,
	 * so a run starts here and is attached to the upgrader the first time one
	 * is in hand; it is cleared when `upgrader_process_complete` finishes, so
	 * the next update in the same request starts a fresh run.
	 *
	 * @var Run|null
	 */
	private ?Run $current = null;

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $deps Collaborator overrides; see the class docblock.
	 */
	public function __construct( array $deps = array() ) {
		$this->deps = $deps;
		$this->runs = new \SplObjectStorage();
	}

	/**
	 * Add the hooks.
	 *
	 * `upgrader_pre_install` is registered at priority 10 deliberately: core
	 * adds `Plugin_Upgrader::deactivate_plugin_before_upgrade()` at the same
	 * priority from inside `upgrade()`, and this plugin registers first (on
	 * `plugins_loaded`), so at equal priority ours runs first and
	 * `is_plugin_active()` still tells the truth. Raising this to a later
	 * priority would silently record every legacy and cron update as having
	 * been inactive.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_install', array( $this, 'on_pre_install' ), 10, 2 );
		add_filter( 'upgrader_source_selection', array( $this, 'on_source_selection' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( $this, 'on_process_complete' ), 10, 2 );
		add_filter( 'auto_plugin_theme_update_email', array( $this, 'on_auto_update_email' ), 10, 4 );
		add_filter( 'upgrader_package_options', array( __CLASS__, 'drop_unsafe_temp_backup' ), PHP_INT_MAX );
	}

	/**
	 * Remove a temp backup that names a root directory. PURE.
	 *
	 * A single-file plugin's directory is `.`, and core passes that as the
	 * `temp_backup` slug. `WP_Upgrader::move_to_temp_backup_dir()` skips it,
	 * but `restore_temp_backup()` does not: after a failed install it
	 * resolves `plugins/.`, deletes it recursively and moves the whole
	 * temp-backup directory into its place. Without the entry core neither
	 * backs the package up nor restores over the plugins root.
	 *
	 * Last in the chain so nothing re-adds the entry afterwards.
	 *
	 * @param mixed $options `WP_Upgrader::run()` options.
	 * @return mixed
	 */
	public static function drop_unsafe_temp_backup( $options ) {
		if ( ! is_array( $options ) || ! isset( $options['hook_extra'] ) || ! is_array( $options['hook_extra'] ) || ! isset( $options['hook_extra']['temp_backup'] ) ) {
			return $options;
		}

		$backup = $options['hook_extra']['temp_backup'];
		$slug   = is_array( $backup ) ? ( $backup['slug'] ?? '' ) : '';
		$dir    = is_array( $backup ) ? ( $backup['dir'] ?? '' ) : '';

		if ( ! is_string( $slug ) || ! is_string( $dir ) || ! Storage::is_package_slug( $slug ) || ! Storage::is_package_slug( $dir ) ) {
			unset( $options['hook_extra']['temp_backup'] );
		}

		return $options;
	}

	/**
	 * The transient the Plugins/Themes screen reads a fresh verdict from.
	 *
	 * @param string $type Package type.
	 * @param string $slug Package slug.
	 * @return string
	 */
	public static function verdict_transient_key( string $type, string $slug ): string {
		return 'dragonsafeupdates_verdict_' . $type . '_' . $slug;
	}

	/**
	 * Record an exception that escaped one of our hooks, without ever letting
	 * it reach the upgrader.
	 *
	 * @param \Throwable $e The exception.
	 */
	public function log_failure( \Throwable $e ): void {
		// The job log is readable from the screen, so it is held to the same
		// rule as a History row: no storage path, no licence key on a URL.
		$message = sprintf(
			'Dragon Safe Updates: %s in %s:%d',
			Redactor::redact_urls( Redactor::storage_paths( $e->getMessage() ) ),
			$e->getFile(),
			$e->getLine()
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fail-open (spec 1.9) needs a trace somewhere even when the database write below is the thing that failed.
		error_log( $message );

		try {
			$wpdb = $this->wpdb();

			$wpdb->insert(
				$wpdb->prefix . 'dsu_job_log',
				array(
					// `job_id` is NOT NULL and an upgrader run is not a queue
					// job, so 0 is this plugin's "no job" sentinel.
					'job_id'     => 0,
					'level'      => 'error',
					'message'    => $message,
					'context'    => wp_json_encode( array( 'run_id' => null === $this->current ? null : $this->current->id ) ),
					'created_at' => (string) current_time( 'mysql', true ),
				)
			);
		} catch ( \Throwable $nested ) {
			unset( $nested );
		}
	}

	/**
	 * `upgrader_source_selection`: scan the incoming files for change risk and
	 * give the Pro policy seam its one chance to stop the update.
	 *
	 * @param string|\WP_Error    $source        The unpacked source directory.
	 * @param string              $remote_source The working directory.
	 * @param object|null         $upgrader      The upgrader.
	 * @param array<string,mixed> $hook_extra    Upgrader `hook_extra`.
	 * @return string|\WP_Error
	 */
	public function on_source_selection( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
		unset( $remote_source );

		try {
			$hook_extra = (array) $hook_extra;
			$context    = Package_Context::resolve_package_context( $hook_extra );

			if ( ! is_string( $source ) ) {
				return $source;
			}

			if ( null === $context ) {
				// Not an update. An INSTALL over a package that is already
				// here (an uploaded ZIP replacing the current one, a forced
				// reinstall) is still a way to put a held version back.
				$refusal = $this->held_install_error( $source, $hook_extra );

				return null === $refusal ? $source : $refusal;
			}

			$files = Package_Context::packages_from( $hook_extra, $context['type'] );

			if ( 1 !== count( $files ) ) {
				return $source;
			}

			$package = Package_Context::package_meta( $context['type'], $files[0] );

			// A package with no directory of its own (a single-file plugin)
			// cannot be snapshotted, compared or held: its slug is "", which
			// a policy keyed on slug could match by accident. Core installs
			// it untouched and the run records it as unprotected.
			if ( ! Storage::is_package_slug( (string) $package['slug'] ) ) {
				return $source;
			}

			$run = $this->run_for( $upgrader, $hook_extra );

			$risk        = $this->scan_risk( $run, $package, $source );
			$new_version = Package_Context::offered_version( $package );

			// Kept on the run: core has refreshed the update transient by
			// the time the completion hook fires, so this is the last moment
			// the offered version can be read.
			if ( '' !== $new_version ) {
				$run->update_package( (string) $package['file'], array( 'offered' => $new_version ) );
			}

			$hold = $this->hold_reason( $run, $package, $new_version, $risk );

			if ( null !== $hold ) {
				$this->record_hold( $run, $package, $new_version, $hold );

				return new \WP_Error( 'dragonsafeupdates_held', esc_html( $hold ) );
			}
		} catch ( \Throwable $e ) {
			$this->log_failure( $e );
		}

		return $source;
	}

	/**
	 * The refusal for an install that would put a held version over a
	 * package already on disk, or null to let the install through.
	 *
	 * Installs are not snapshotted or tested: this only keeps the promise a
	 * hold makes. A first install of anything is never refused, and neither
	 * is a package whose version cannot be read.
	 *
	 * @param string              $source     The unpacked source directory.
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @return \WP_Error|null
	 */
	private function held_install_error( string $source, array $hook_extra ): ?\WP_Error {
		$type = (string) ( $hook_extra['type'] ?? '' );

		if ( 'install' !== (string) ( $hook_extra['action'] ?? '' ) || ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}

		$slug = basename( rtrim( $source, '/\\' ) );

		if ( ! Storage::is_package_slug( $slug ) ) {
			return null;
		}

		$installed = Rollback::package_dir( $type, $slug );

		if ( '' === $installed || ! is_dir( $installed ) ) {
			return null;
		}

		$version = Package_Context::version_in_dir( $type, rtrim( $source, '/\\' ) );

		return Versions::held_download_error(
			array(
				'type' => $type,
				'slug' => $slug,
			),
			'' === $version ? null : $version,
			function ( string $type, string $slug, string $version ): bool {
				return $this->versions()->is_held( $type, $slug, $version );
			}
		);
	}

	/**
	 * `upgrader_pre_install`: take the run's baseline probes (once) and this
	 * package's snapshot, while nothing has changed on disk yet.
	 *
	 * @param bool|\WP_Error      $response   Core's installation response so far.
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @return bool|\WP_Error Always the incoming `$response`.
	 */
	public function on_pre_install( $response, $hook_extra = array() ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		try {
			// The last chance to record what was on offer before the install
			// replaces it. Guarded on its own so first-seen bookkeeping can
			// never cost the snapshot a rollback depends on.
			try {
				$this->versions()->observe_current();
			} catch ( \Throwable $e ) {
				$this->log_failure( $e );
			}

			$hook_extra = (array) $hook_extra;
			$context    = Package_Context::resolve_package_context( $hook_extra );

			if ( null === $context ) {
				return $response;
			}

			$files = Package_Context::packages_from( $hook_extra, $context['type'] );

			if ( 1 !== count( $files ) ) {
				return $response;
			}

			$run = $this->run_for( null, $hook_extra );

			try {
				$this->baseline( $run );
			} catch ( \Throwable $e ) {
				// A baseline that could not be taken costs confidence, never
				// the snapshot the rollback depends on.
				$this->log_failure( $e );
			}

			$this->snapshot_package( $run, Package_Context::package_meta( $context['type'], $files[0] ), $hook_extra );
		} catch ( \Throwable $e ) {
			$this->log_failure( $e );
		}

		return $response;
	}

	/**
	 * `upgrader_process_complete`: the whole verdict pipeline.
	 *
	 * @param object|null         $upgrader   The upgrader.
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 */
	public function on_process_complete( $upgrader = null, $hook_extra = array() ): void {
		$run     = null;
		$context = null;
		$files   = array();

		// Decided BEFORE the try, so the `finally` below only ever ends a run
		// for a completion that is ours. Somebody else's (a translation, a
		// core update, an install) fired in the middle of a bulk would
		// otherwise throw the run away, and the packages still to come would
		// be recorded as strangers with no snapshot.
		try {
			$hook_extra = (array) $hook_extra;
			$context    = Package_Context::resolve_package_context( $hook_extra );
			$files      = null === $context ? array() : Package_Context::packages_from( $hook_extra, $context['type'] );
		} catch ( \Throwable $e ) {
			$this->log_failure( $e );

			return;
		}

		if ( null === $context || array() === $files ) {
			return;
		}

		// "Update now" for something WordPress no longer offers installs
		// nothing: core answers `up_to_date` and still fires this action.
		// There is no update to record.
		if ( null === $this->current && 1 === count( $files ) && self::skin_says_up_to_date( $upgrader ) ) {
			return;
		}

		try {
			$run = $this->run_for( $upgrader, $hook_extra );

			/*
			 * Re-detect path here rather than trusting on_pre_install()'s guess,
			 * because only now (with an upgrader in hand) can the skin-based
			 * native-ajax/native-bulk distinction be made - on_pre_install()
			 * always sees a null skin. But on the BULK path, core's own
			 * `Plugin_Upgrader::bulk_upgrade()` fires this action once for the
			 * whole batch with a hand-built hook_extra (`action`/`type`/`bulk`/
			 * `plugins`) instead of the per-package one `upgrader_package_options`
			 * carried our `dragonsafeupdates_queue`/`dragonsafeupdates_rollback`
			 * flag through - so re-detecting from THIS hook_extra would silently
			 * downgrade a queue tick built on `WP_Ajax_Upgrader_Skin` back to
			 * `native-ajax`. Those two flags are only ever set by this plugin's
			 * own code at the point it starts the install, so once
			 * on_pre_install() has established one, it is authoritative for the
			 * rest of the run and is never overwritten by a later re-detect.
			 */
			if ( ! in_array( $run->path, array( 'queue', 'rollback' ), true ) ) {
				$run->path = Run::path_for( $hook_extra, is_object( $upgrader ) && isset( $upgrader->skin ) ? $upgrader->skin : null );
			}

			$this->complete( $run, $upgrader, $context, $files );
		} catch ( \Throwable $e ) {
			$this->log_failure( $e );
			$this->record_untested( $run, $context, $files );
		} finally {
			if ( is_object( $upgrader ) && $this->runs->contains( $upgrader ) ) {
				$this->runs->detach( $upgrader );
			}

			$this->current = null;
		}
	}

	/**
	 * `auto_plugin_theme_update_email`: hand core's summary to `Emails`.
	 *
	 * @param array<string,mixed>|mixed       $email              `wp_mail()` arguments.
	 * @param string                          $type               Email type.
	 * @param array<string,array<int,object>> $successful_updates Successful updates.
	 * @param array<string,array<int,object>> $failed_updates     Failed updates.
	 * @return array<string,mixed>|mixed
	 */
	public function on_auto_update_email( $email, $type = '', $successful_updates = array(), $failed_updates = array() ) {
		try {
			return $this->emails()->append_auto_update_lines( $email, (string) $type, (array) $successful_updates, (array) $failed_updates );
		} catch ( \Throwable $e ) {
			$this->log_failure( $e );
		}

		return $email;
	}

	// -----------------------------------------------------------------------
	// Run registry
	// -----------------------------------------------------------------------

	/**
	 * The run for this upgrader, created on first sight.
	 *
	 * @param object|null         $upgrader   The upgrader, when one is in hand.
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 * @return Run
	 */
	private function run_for( $upgrader, array $hook_extra ): Run {
		if ( is_object( $upgrader ) && $this->runs->contains( $upgrader ) ) {
			$this->current = $this->runs[ $upgrader ];

			return $this->current;
		}

		if ( null === $this->current ) {
			$skin = is_object( $upgrader ) && isset( $upgrader->skin ) ? $upgrader->skin : null;

			$this->current = new Run( Run::path_for( $hook_extra, $skin ), $this->now(), (int) get_current_user_id() );
		}

		if ( is_object( $upgrader ) ) {
			$this->runs->attach( $upgrader, $this->current );
		}

		return $this->current;
	}

	// -----------------------------------------------------------------------
	// upgrader_pre_install steps
	// -----------------------------------------------------------------------

	/**
	 * Probe the site before anything changes, once per run.
	 *
	 * @param Run $run Run context.
	 */
	private function baseline( Run $run ): void {
		if ( $run->baseline_done ) {
			return;
		}

		$run->baseline_done = true;
		$run->targets       = (array) ( $this->dep( 'targets' ) )( $this->settings() );

		// On the bulk and AJAX paths core raises maintenance mode BEFORE
		// `upgrader_pre_install`, so every probe would meet the 503 page,
		// be retried, slept on and thrown away. Skip straight to the cached
		// baseline: no probes, no retries, no sleeps.
		if ( wp_is_maintenance_mode() ) {
			$this->use_cached_baseline( $run );

			return;
		}

		$results = (array) ( $this->dep( 'probe' ) )(
			$run->targets,
			array(
				'baseline' => null,
				'stop_on'  => 'none',
			)
		);

		$usable = Baseline::usable( $results );

		if ( array() !== $usable ) {
			$run->baseline         = $usable;
			$run->baseline_source  = 'in_run';
			$run->baseline_trusted = true;

			return;
		}

		// Nothing usable was measured, which on the bulk and AJAX paths is
		// the normal case rather than the exception (see `Baseline::usable()`).
		// The last probe set this site recorded is a far better comparison
		// than no comparison at all: without one, `home_not_ok` and
		// `no_response` can never fire, so a white screen after an update
		// would pass. `Baseline::cached()` also says whether that reading may
		// be used to call an update a failure - it may not when the site has
		// changed shape since (spec 1.7: the false rollback task 16b fixes).
		$this->use_cached_baseline( $run );
	}

	/**
	 * Fall back to the last probe set this site recorded.
	 *
	 * @param Run $run Run context.
	 */
	private function use_cached_baseline( Run $run ): void {
		$cached = Baseline::cached( $run->targets );

		$run->baseline         = $cached['results'];
		$run->baseline_source  = $cached['source'];
		$run->baseline_trusted = $cached['trusted'];
		$run->baseline_at      = $cached['at'];
	}

	/**
	 * Remember this run's probe set, so the next run has something to compare
	 * against even when its own baseline is taken during maintenance mode.
	 *
	 * A FAILING set is kept too (spec 1.7): a site whose steady state includes
	 * a target that 404s can only ever be exonerated by the "already broken
	 * before the update" rule if that reading was written down. What is not
	 * kept is a set taken before a rollback - those results describe code that
	 * is no longer on disk.
	 *
	 * @param Run                               $run      Run context (for the targets the set was taken over).
	 * @param array<string,array<string,mixed>> $results  Post-update probe results.
	 * @param array<string,mixed>|null          $rollback The rollback result, or null when none ran.
	 */
	private static function remember_probe( Run $run, array $results, ?array $rollback ): void {
		if ( array() === $results || null !== $rollback ) {
			return;
		}

		// The probes saw these packages ACTIVE (forced on through the
		// loader), and core's skin turns them back on in the next request.
		// A fingerprint taken from `active_plugins` as it stands right now,
		// on the legacy path, would describe a site without them, and the
		// next update would find its baseline untrusted.
		$also_active = array();

		foreach ( $run->updated_list() as $package ) {
			if ( 'plugin' === ( $package['type'] ?? '' )
				&& ! empty( $package['was_active'] )
				&& ! Package_Context::is_active( $package )
				&& ! in_array( (string) ( $package['slug'] ?? '' ), $run->not_active_during_test, true ) ) {
				$also_active[] = (string) $package['file'];
			}
		}

		Baseline::remember( $results, $run->targets, $also_active );
	}

	/**
	 * Drop the run's confidence when it is judging against a cached baseline.
	 *
	 * ANY cached reading earns this (spec 1.7, revised): it is not what the
	 * site looked like ten seconds before this update, whatever its age, and
	 * the verdict should say so. One older than a day says so twice.
	 *
	 * @param Run $run Run context.
	 */
	private static function age_baseline( Run $run ): void {
		if ( 'none' === $run->baseline_source ) {
			$run->confidence = 'reduced';

			if ( ! in_array( 'no_baseline', $run->flags, true ) ) {
				$run->flags[] = 'no_baseline';
			}

			return;
		}

		if ( ! in_array( $run->baseline_source, array( 'cache', 'cache_mismatch' ), true ) ) {
			return;
		}

		$run->confidence = 'reduced';

		if ( ! in_array( 'cached_baseline', $run->flags, true ) ) {
			$run->flags[] = 'cached_baseline';
		}

		if ( $run->baseline_at > 0 && ( time() - $run->baseline_at ) <= DAY_IN_SECONDS ) {
			return;
		}

		if ( ! in_array( 'stale_baseline', $run->flags, true ) ) {
			$run->flags[] = 'stale_baseline';
		}
	}

	/**
	 * Record what the package looks like now, and snapshot it.
	 *
	 * @param Run                 $run        Run context.
	 * @param array<string,mixed> $package    `package_meta()` output.
	 * @param array<string,mixed> $hook_extra Upgrader `hook_extra`.
	 */
	private function snapshot_package( Run $run, array $package, array $hook_extra ): void {
		$file = (string) $package['file'];

		if ( $run->has_package( $file ) ) {
			return;
		}

		$from = Package_Context::installed_version( $package );

		// A single-file plugin (`hello.php`) has no directory. Its slug is ''
		// and resolving that against the plugins root names the WHOLE plugins
		// directory, so it is never snapshotted and never rolled back; core
		// takes no temp backup of one either. Recorded as `unprotected`.
		if ( ! Storage::is_package_slug( (string) $package['slug'] ) ) {
			$run->add_package( $file, self::unprotected_package( $package, $from ) );

			return;
		}

		// Registered BEFORE the snapshot is attempted, with core's own temp
		// backup attached. If `create()` throws (a full disk, an unwritable
		// store) the package must still be one the run knows and can roll
		// back from that temp backup - not an "adopted" stranger that is
		// recorded as untested while the site stays broken.
		$run->add_package(
			$file,
			array(
				'type'        => $package['type'],
				'slug'        => $package['slug'],
				'from'        => $from,
				'to'          => null,
				'was_active'  => Package_Context::is_active( $package ),
				'snapshot_id' => 0,
				'snapshot'    => array(),
				'risk'        => null,
				'temp_backup' => is_array( $hook_extra['temp_backup'] ?? null ) ? $hook_extra['temp_backup'] : null,
				'flags'       => array(),
			)
		);

		try {
			$snapshot = $this->dep( 'snapshot' )->create( $package['type'], $package['slug'], $from, 'update', $run->id );
			$id       = (int) ( $snapshot['id'] ?? 0 );

			$run->update_package(
				$file,
				array(
					'snapshot_id' => $id,
					'snapshot'    => (array) ( $snapshot['row'] ?? array() ),
				)
			);

			// A snapshot whose row did not insert cannot be found again, so
			// it is no more use than one that threw, and is flagged the same
			// way: the run falls back to core's temp backup.
			if ( 0 === $id ) {
				$run->update_package( $file, array( 'flags' => array( 'snapshot_failed' ) ) );
			} else {
				$run->update_package( $file, array( 'flags' => self::snapshot_flags( (array) $snapshot ) ) );
			}
		} catch ( \Throwable $e ) {
			$this->log_failure( $e );

			$run->update_package( $file, array( 'flags' => array( 'snapshot_failed' ) ) );
		}
	}

	/**
	 * A run entry for a package that cannot be protected.
	 *
	 * @param array<string,mixed> $package `package_meta()` output.
	 * @param string|null         $from    Installed version, when known.
	 * @return array<string,mixed>
	 */
	private static function unprotected_package( array $package, ?string $from ): array {
		return array(
			'type'        => $package['type'],
			'slug'        => $package['slug'],
			'from'        => $from,
			'to'          => null,
			'was_active'  => Package_Context::is_active( $package ),
			'snapshot_id' => 0,
			'snapshot'    => array(),
			'risk'        => null,
			'temp_backup' => null,
			'unprotected' => 'single_file_plugin',
			'flags'       => array( 'single_file_plugin' ),
		);
	}

	// -----------------------------------------------------------------------
	// upgrader_source_selection steps
	// -----------------------------------------------------------------------

	/**
	 * Diff the incoming files against the ones on disk. Skipped entirely when
	 * there is nothing on disk to compare against (a fresh install of a
	 * package the update transient offered an update for).
	 *
	 * @param Run                 $run     Run context.
	 * @param array<string,mixed> $package `package_meta()` output.
	 * @param string              $source  The unpacked source directory.
	 * @return array<string,mixed>
	 */
	private function scan_risk( Run $run, array $package, string $source ): array {
		$current_dir = Rollback::package_dir( $package['type'], $package['slug'] );

		if ( '' === $current_dir || ! is_dir( $current_dir ) ) {
			return array();
		}

		$risk = (array) ( $this->dep( 'risk' ) )( $current_dir, $source );

		$run->update_package( (string) $package['file'], array( 'risk' => $risk ) );

		return $risk;
	}

	/**
	 * Ask the Pro policy seam whether this update should be stopped.
	 *
	 * @param Run                 $run         Run context.
	 * @param array<string,mixed> $package     `package_meta()` output.
	 * @param string              $new_version The version being installed.
	 * @param array<string,mixed> $risk        The change-risk report.
	 * @return string|null The hold reason, or null to let the update through.
	 */
	private function hold_reason( Run $run, array $package, string $new_version, array $risk ): ?string {
		/**
		 * Filters whether an update is held back.
		 *
		 * Frozen Pro seam: the free plugin never holds here. Return anything
		 * other than null to stop the update - a string is used as the reason
		 * shown to the user, anything else falls back to a generic one.
		 *
		 * @param mixed               $hold        Null to allow, anything else to hold.
		 * @param string              $type        'plugin' or 'theme'.
		 * @param string              $slug        Package slug.
		 * @param string              $new_version The version being installed.
		 * @param array<string,mixed> $risk        The change-risk report.
		 * @param Run                 $run         The run context.
		 */
		$hold = apply_filters( 'dragonsafeupdates_hold_update', null, $package['type'], $package['slug'], $new_version, $risk, $run );

		if ( null === $hold ) {
			return null;
		}

		$reason = is_string( $hold ) ? trim( $hold ) : '';

		return '' !== $reason ? $reason : __( 'This update was held back by an update policy.', 'dragon-safe-updates' );
	}

	/**
	 * Write the `held` row for an update that never ran.
	 *
	 * @param Run                 $run         Run context.
	 * @param array<string,mixed> $package     `package_meta()` output.
	 * @param string              $new_version The version that was held.
	 * @param string              $reason      Why.
	 */
	private function record_hold( Run $run, array $package, string $new_version, string $reason ): void {
		$existing = $run->package( (string) $package['file'] );

		$row = $this->base_row( $run, $package['type'], $package['slug'] );

		$row['from_version'] = null === $existing ? Package_Context::installed_version( $package ) : ( $existing['from'] ?? null );
		$row['to_version']   = '' !== $new_version ? $new_version : null;
		$row['verdict']      = 'held';
		$row['snapshot_id']  = null === $existing ? null : self::snapshot_id_or_null( $existing );
		$row['risk']         = null === $existing ? null : $existing['risk'];
		$row['skin_message'] = $reason;
		$row['finished_at']  = (string) current_time( 'mysql', true );

		$this->updates()->insert( $row );

		// The bulk path fires `upgrader_process_complete` once for every
		// package it was asked to update, held ones included. Marking it here
		// keeps the completion handler from writing a second, meaningless
		// verdict row for an update that never ran.
		$run->update_package( (string) $package['file'], array( 'held' => true ) );
	}

	// -----------------------------------------------------------------------
	// upgrader_process_complete pipeline
	// -----------------------------------------------------------------------

	/**
	 * The whole post-update pipeline for one run.
	 *
	 * @param Run                 $run      Run context.
	 * @param object|null         $upgrader The upgrader.
	 * @param array<string,string> $context `resolve_package_context()` output.
	 * @param array<int,string>   $files    Package file identifiers.
	 */
	private function complete( Run $run, $upgrader, array $context, array $files ): void {
		self::bump_time_limit();

		// The install has just finished: this is the moment OPcache's
		// revalidation clock runs from (spec 1.5).
		$run->files_written_at = $this->now();

		$packages = $this->adopt( $run, $context['type'], $files );

		$this->record_refusals( $run, $packages );

		$packages = $run->package_list();

		$this->guard_opcache( $run, $packages );
		$this->read_new_versions( $run, $packages );

		self::mark_failed_installs( $run, $upgrader );
		self::age_baseline( $run );

		if ( array() === $run->updated_list() ) {
			// Everything was held or never landed, so not one byte on disk
			// changed. Probing could only tell us the site is as it was, at
			// the cost of a loopback round trip per target.
			$this->announce( $run, $upgrader, self::nothing_installed_decision( $run ), null, array(), array(), 0.0 );

			return;
		}

		$started = $this->now();
		$results = $this->probe( $run );
		$elapsed = $this->now() - $started;

		$diffs    = $this->diffs( $run );
		$decision = $this->decide( $run, $results, $diffs );

		$rollback = $this->maybe_roll_back( $run, $upgrader, $decision, $results );

		self::remember_probe( $run, $results, $rollback );

		$this->announce( $run, $upgrader, $decision, $rollback, $results, $diffs, $elapsed );
	}

	/**
	 * Record, as `held`, every package this request refused to download.
	 *
	 * A version held at `upgrader_pre_download` never reaches
	 * `install_package()`, so nothing changed on disk - but
	 * `Plugin_Upgrader::bulk_upgrade()` (which the Plugins screen's AJAX
	 * path and WP-CLI both go through) fires `upgrader_process_complete` for
	 * the whole batch regardless. Left alone, the run adopts a package it
	 * has never heard of, records it `untested` with no from_version and a
	 * to_version that is merely the version still installed, and tells the
	 * owner it "could not test" an update it had deliberately refused.
	 *
	 * Marking the package `held` is what `record_hold()` already does for
	 * the Pro hold at `upgrader_source_selection`: it writes the one `held`
	 * row and takes the package out of `updated_list()` and
	 * `recorded_list()`, so there are no probes, no rollback, no second row
	 * and no skin line.
	 *
	 * @param Run                            $run      Run context.
	 * @param array<int,array<string,mixed>> $packages The run's packages.
	 */
	private function record_refusals( Run $run, array $packages ): void {
		foreach ( $packages as $package ) {
			$file = (string) ( $package['file'] ?? '' );
			$type = (string) ( $package['type'] ?? '' );

			if ( '' === $file || ! empty( $package['held'] ) ) {
				continue;
			}

			$refusal = $this->versions()->refusal( $type, $file );

			if ( null === $refusal ) {
				continue;
			}

			$meta = Package_Context::package_meta( $type, $file );

			// The version still installed, read from disk. Nothing was
			// installed, so this is both the version being left and the
			// version that is still there - the empty from_version on the
			// old phantom row was the run simply never having been told.
			$run->update_package( $file, array( 'from' => Package_Context::installed_version( $meta ) ) );

			$this->record_hold( $run, $meta, (string) $refusal['version'], (string) $refusal['message'] );
			$this->versions()->forget_refusal( $type, $file );
		}
	}

	/**
	 * Flag the packages whose install did not take.
	 *
	 * Core fires `upgrader_process_complete` for every package it was asked
	 * to update, including ones whose `install_package()` returned a
	 * `WP_Error` - a bad zip, a failed download, an incompatible WP or PHP
	 * version. Those packages are byte-for-byte unchanged, so probing them,
	 * diffing them, rolling them back or holding their version would all be
	 * wrong; but the run still records that we know the update did not land.
	 *
	 * Detection is the version on disk: an update that landed always changes
	 * it. On a single-package run a `WP_Error` result is taken as
	 * authoritative on top of that - read from BOTH `$upgrader->result` and
	 * `$upgrader->skin->result`, because core only ever assigns
	 * `WP_Upgrader::$result` on SUCCESS (`install_package()` line 718); on a
	 * failure `run()` passes the `WP_Error` to `$this->skin->set_result()` and
	 * leaves `$upgrader->result` holding whatever was there before. The skin
	 * is therefore the one that actually carries a failure, and both are
	 * checked so neither core's current behaviour nor its documented one can
	 * be the thing that breaks this.
	 *
	 * @param Run         $run      Run context.
	 * @param object|null $upgrader The upgrader.
	 */
	private static function mark_failed_installs( Run $run, $upgrader ): void {
		if ( 'rollback' === $run->path ) {
			// A rollback install deliberately puts the OLD version back, so
			// "the version did not go up" is the expected outcome, not a
			// failure.
			return;
		}

		$packages = $run->updated_list();

		// The errored check is gated on the run's FULL package list, held
		// packages included, not on the unheld ones. `WP_Upgrader::run()`
		// calls `$this->skin->set_result( $result )` once per package it
		// installs and never clears it, so in a bulk the skin carries
		// whichever package failed last, not necessarily the one being
		// judged here. Counting only the unheld packages would see "one
		// package, and the upgrader is reporting an error" and blame a
		// perfectly good update for a failure that was not its own. With
		// more than one package in the run there is no way to tell whose
		// result is on the skin, so the version heuristic decides alone.
		//
		// A held version never reaches `set_result()` at all: the refusal is
		// returned from `upgrader_pre_download`, and `run()` hands that
		// `WP_Error` to `$this->skin->error()` - which does not touch
		// `$skin->result` - and returns before `install_package()`. So a
		// hold is invisible here, whether the bulk held one package or all
		// of them.
		$errored = 1 === count( $run->package_list() ) && self::upgrader_errored( $upgrader );

		foreach ( $packages as $package ) {
			$from = (string) ( $package['from'] ?? '' );
			$to   = (string) ( $package['to'] ?? '' );

			$unchanged = '' !== $from && $from === $to;

			if ( $unchanged || $errored ) {
				$run->update_package( (string) $package['file'], array( 'install_failed' => true ) );
			}
		}
	}

	/**
	 * Whether core skipped the one package it was asked to update because
	 * there was nothing newer to install.
	 *
	 * @param object|null $upgrader The upgrader.
	 */
	private static function skin_says_up_to_date( $upgrader ): bool {
		$skin = is_object( $upgrader ) ? ( $upgrader->skin ?? null ) : null;

		return is_object( $skin ) && isset( $skin->result ) && 'up_to_date' === $skin->result;
	}

	/**
	 * Whether the upgrader is reporting this install as failed.
	 *
	 * @param object|null $upgrader The upgrader.
	 */
	private static function upgrader_errored( $upgrader ): bool {
		if ( ! is_object( $upgrader ) ) {
			return false;
		}

		if ( isset( $upgrader->result ) && is_wp_error( $upgrader->result ) ) {
			return true;
		}

		$skin = $upgrader->skin ?? null;

		return is_object( $skin ) && isset( $skin->result ) && is_wp_error( $skin->result );
	}

	/**
	 * The decision for a run where nothing was installed.
	 *
	 * @param Run $run Run context.
	 * @return array<string,mixed>
	 */
	private static function nothing_installed_decision( Run $run ): array {
		return array(
			'verdict'          => 'untested',
			'hard'             => array(),
			'flags'            => array(),
			'already_broken'   => array(),
			'confidence'       => $run->confidence,
			'baseline_source'  => $run->baseline_source,
			'baseline_trusted' => $run->baseline_trusted,
		);
	}

	/**
	 * Make sure the run knows every package the completion hook names. One it
	 * has never seen (our filters were added after the update started) gets a
	 * bare entry, which the pipeline then records as `untested`.
	 *
	 * @param Run               $run   Run context.
	 * @param string            $type  Package type.
	 * @param array<int,string> $files Package file identifiers.
	 * @return array<int,array<string,mixed>> The run's packages, in update order.
	 */
	private function adopt( Run $run, string $type, array $files ): array {
		foreach ( $files as $file ) {
			if ( $run->has_package( $file ) ) {
				continue;
			}

			$package = Package_Context::package_meta( $type, $file );

			if ( ! Storage::is_package_slug( (string) $package['slug'] ) ) {
				$run->add_package( $file, self::unprotected_package( $package, null ) );

				continue;
			}

			$run->add_package(
				$file,
				array(
					'type'        => $package['type'],
					'slug'        => $package['slug'],
					'from'        => null,
					'to'          => null,
					'was_active'  => Package_Context::is_active( $package ),
					'snapshot_id' => 0,
					'snapshot'    => array(),
					'risk'        => null,
					'temp_backup' => null,
					'adopted'     => true,
				)
			);
		}

		return $run->package_list();
	}

	/**
	 * Make sure PHP is reading the files that were just installed, not the
	 * copies OPcache compiled from the old ones (spec 1.5).
	 *
	 * @param Run                            $run      Run context.
	 * @param array<int,array<string,mixed>> $packages The run's packages.
	 */
	private function guard_opcache( Run $run, array $packages ): void {
		$decision = (array) ( $this->dep( 'opcache' ) )( $this->seconds_since_files_written( $run ) );

		if ( 'invalidate' === ( $decision['action'] ?? '' ) ) {
			$files = array();

			foreach ( $packages as $package ) {
				foreach ( self::php_files( $package ) as $path ) {
					$files[] = $path;
				}
			}

			Opcache::invalidate( $files );
		} elseif ( 'wait' === ( $decision['action'] ?? '' ) ) {
			$wait = Opcache::wait_seconds( $decision );

			if ( $wait > 0 ) {
				( $this->dep( 'sleep' ) )( $wait );
			}
		}

		$run->confidence = (string) ( $decision['confidence'] ?? 'full' );

		if ( ! empty( $decision['reason'] ) && 'full' !== $run->confidence ) {
			$run->flags[] = (string) $decision['reason'];
		}
	}

	/**
	 * The row's `options_diff`, with the rows an automatic rollback chose not
	 * to put back.
	 *
	 * Spec 1.7 (amended 2026-09-21): an automatic rollback restores only the
	 * options attributable to the package. Everything else that moved during
	 * the update window is recorded here as `not_restored`, so History can
	 * say "changed during the update, not restored" and offer it for a manual
	 * restore instead of silently reverting another plugin's state.
	 *
	 * Public because it is pure and worth asserting directly: the de-duplication
	 * below is invisible in an end-to-end run whose fixture happens to have no
	 * option diff at all.
	 *
	 * @param array<string,mixed>|null $options  The diff `diffs()` produced, if any.
	 * @param array<string,mixed>|null $rollback The rollback result, or null when none ran.
	 * @param string                   $file     Package file identifier.
	 * @return array<string,mixed>|null
	 */
	public static function options_diff_for( ?array $options, ?array $rollback, string $file ): ?array {
		$not_restored = array_values( array_filter( (array) ( $rollback['not_restored'][ $file ] ?? array() ), 'is_string' ) );

		if ( array() === $not_restored ) {
			return $options;
		}

		$options = is_array( $options ) ? $options : array();

		/*
		 * Each name appears exactly once. `restore`/`delete` came from the
		 * full diff, before the rollback narrowed it to the package's own
		 * rows, so without this the skipped names would be listed twice on
		 * the History row - once as "changed or removed" and again as
		 * "changed during the update, not restored".
		 */
		foreach ( array( 'restore', 'delete' ) as $key ) {
			if ( isset( $options[ $key ] ) ) {
				$options[ $key ] = array_values( array_diff( (array) $options[ $key ], $not_restored ) );
			}
		}

		$options['not_restored'] = $not_restored;

		// Which of them the update ADDED. Putting one of those back means
		// deleting it, which the manual rollback path does not do, so the
		// screen must not offer it.
		$added = array_values( array_filter( (array) ( $rollback['not_restored_added'][ $file ] ?? array() ), 'is_string' ) );

		if ( array() !== $added ) {
			$options['not_restored_added'] = $added;
		}

		// Why, when the answer is not simply "these are somebody else's".
		$reason = $rollback['not_restored_reason'][ $file ] ?? '';

		if ( is_string( $reason ) && '' !== $reason ) {
			$options['not_restored_reason'] = $reason;
		}

		return $options;
	}

	/**
	 * Whole seconds since this run last wrote package files.
	 *
	 * The OPcache wait is measured from the write, not from the moment the
	 * guard is asked (spec 1.5: "since install finished"), so the snapshot
	 * bookkeeping, the version read-back and a rollback's table and option
	 * restores all count towards it.
	 *
	 * @param Run $run Run context.
	 */
	private function seconds_since_files_written( Run $run ): int {
		if ( $run->files_written_at <= 0.0 ) {
			return 0;
		}

		return (int) max( 0, floor( $this->now() - $run->files_written_at ) );
	}

	/**
	 * Wait out OPcache's revalidation window again, before a re-probe.
	 *
	 * `guard_opcache()` does this once, between the install and the first
	 * probe. A rollback writes the package's files a SECOND time, so the
	 * cache has to be given the same chance to notice before the re-probe
	 * that decides `rolled_back` versus `rollback_failed` - otherwise, on a
	 * path where invalidation cannot reach the process serving the probes
	 * (WP-CLI: see `Opcache::decide()`), the restored site is judged on the
	 * bytecode of the version that was just rolled back.
	 *
	 * Only the wait is repeated. The confidence and the run flag belong to
	 * the run and were already recorded by `guard_opcache()`.
	 */
	private function wait_for_opcache( Run $run ): void {
		$decision = (array) ( $this->dep( 'opcache' ) )( $this->seconds_since_files_written( $run ) );

		if ( 'wait' !== ( $decision['action'] ?? '' ) ) {
			return;
		}

		$wait = Opcache::wait_seconds( $decision );

		if ( $wait > 0 ) {
			( $this->dep( 'sleep' ) )( $wait );
		}
	}

	/**
	 * Read each package's version back off disk, now that the new files are
	 * in place.
	 *
	 * @param Run                            $run      Run context.
	 * @param array<int,array<string,mixed>> $packages The run's packages.
	 */
	private function read_new_versions( Run $run, array $packages ): void {
		foreach ( $packages as $package ) {
			// Not `installed_version()`: an update can MOVE a package out of
			// the file the run started with - a single-file plugin whose new
			// release ships a folder - and reading the old path then leaves
			// the one field that says what the site is now running empty.
			$to = Package_Context::version_after_update( $package );

			if ( '' === $to ) {
				$to = (string) ( $package['offered'] ?? '' );
			}

			$run->update_package( (string) $package['file'], array( 'to' => $to ) );
		}
	}

	/**
	 * Probe the site now the update is in place.
	 *
	 * @param Run $run Run context.
	 * @return array<string,array<string,mixed>>
	 */
	private function probe( Run $run ): array {
		if ( self::maintenance_blocks_probing( $run ) ) {
			if ( ! in_array( 'maintenance_mode', $run->flags, true ) ) {
				$run->flags[] = 'maintenance_mode';
			}

			return array();
		}

		$force_active = array();

		foreach ( $run->updated_list() as $package ) {
			if ( ! empty( $package['was_active'] ) && ! Package_Context::is_active( $package ) ) {
				$force_active[] = (string) $package['file'];
			}
		}

		$opts = array(
			'baseline'     => $run->baseline,
			// Breakage only: a status-only candidate (a 404 on home, a login
			// page without its form) must not cut the run short, so the other
			// targets can corroborate before a rollback is considered.
			'stop_on'      => 'broken',
			'force_active' => $force_active,
			'user_id'      => $run->user_id,
		);

		$secret = array() === $force_active ? '' : (string) get_option( Installer::SECRET_OPTION );

		if ( array() !== $force_active && 'installed' === Mu_Manager::status() && '' !== $secret ) {
			$opts['mu_token'] = static function ( string $path, string $method ) use ( $force_active, $secret ): string {
				return Token::sign( array( 'force_active' => $force_active ), time() + self::TOKEN_TTL, $secret, $path, $method );
			};
		}

		/*
		 * Spec 1.6: without the mu-loader (or without a secret to sign a
		 * token with) the probe cannot force a package WordPress deactivated
		 * back on, so the site it measures is a site that package was not
		 * part of. That is a real result about the site, but it is NOT a test
		 * of the update, and the run must say so rather than reporting a pass
		 * it did not earn.
		 */
		$run->not_active_during_test = array();

		if ( array() !== $force_active && ! isset( $opts['mu_token'] ) ) {
			foreach ( $force_active as $file ) {
				$package = $run->package( (string) $file );

				if ( null !== $package && '' !== (string) ( $package['slug'] ?? '' ) ) {
					$run->not_active_during_test[] = (string) $package['slug'];
				}
			}
		}

		$results = (array) ( $this->dep( 'probe' ) )( $run->targets, $opts );

		foreach ( $results as $key => $result ) {
			/**
			 * Filters one probe result before the verdict weighs it.
			 *
			 * Frozen Pro seam.
			 *
			 * @param array<string,mixed> $result The `Probe_Result::parse()` result.
			 * @param array<string,mixed> $target The target it came from.
			 * @param Run                 $run    The run context.
			 */
			$filtered = apply_filters( 'dragonsafeupdates_probe_result', $result, $run->target_for( (string) $key ), $run );

			// Anything that is not a probe result leaves the prober's own
			// standing: an empty array has no `scrape`, so it would read as a
			// conclusive, healthy answer and turn a fatal into a pass.
			$results[ $key ] = self::is_probe_result( $filtered ) ? $filtered : $result;
		}

		return $results;
	}

	/**
	 * The options and tables each package's update changed, keyed by file.
	 *
	 * Both the live options table and `SHOW TABLE STATUS` are read at most
	 * once per run, however many packages it holds.
	 *
	 * @param Run $run Run context.
	 * @return array<string,array{options:array<string,mixed>,tables:array<int,string>}>
	 */
	private function diffs( Run $run ): array {
		$out         = array();
		$options_now = null;
		$tables_now  = null;

		foreach ( $run->updated_list() as $package ) {
			$snapshot = (array) ( $package['snapshot'] ?? array() );
			$options  = array();
			$tables   = array();

			if ( ! empty( $snapshot['options_retained'] ) && ! empty( $snapshot['options_path'] ) && is_file( (string) $snapshot['options_path'] )
				&& Snapshot::part_is_intact( $snapshot, 'options_sha256', (string) $snapshot['options_path'] ) ) {
				if ( null === $options_now ) {
					$options_now = Options_Snapshot::current( $this->wpdb() );
				}

				try {
					$options = Options_Diff::restorable(
						Options_Diff::diff( Options_Snapshot::load( (string) $snapshot['options_path'] ), $options_now ),
						(string) $package['type'],
						Rollback::denylist( (string) $package['type'], (string) $package['slug'] )
					);
				} catch ( \RuntimeException $e ) {
					// An unreadable snapshot costs this package its options
					// diff, never the rest of the run's bookkeeping.
					$options = array();
				}
			}

			if ( array() !== (array) ( $snapshot['tables']['candidates'] ?? array() ) ) {
				if ( null === $tables_now ) {
					$tables_now = Table_Detector::status( $this->wpdb() );
				}

				$tables = Rollback::changed_tables(
					$snapshot,
					$tables_now,
					Table_Detector::checksums( $this->wpdb(), Rollback::candidate_names( $snapshot ), $tables_now )
				);
			}

			$out[ (string) $package['file'] ] = array(
				'options' => $options,
				'tables'  => $tables,
			);
		}

		return $out;
	}

	/**
	 * Fold the probe results, diffs and risk into one decision.
	 *
	 * @param Run                                                                      $run     Run context.
	 * @param array<string,array<string,mixed>>                                        $results Post-update probe results.
	 * @param array<string,array{options:array<string,mixed>,tables:array<int,string>}> $diffs   Per-package diffs.
	 * @return array<string,mixed>
	 */
	private function decide( Run $run, array $results, array $diffs ): array {
		$options_changed = 0;
		$tables_changed  = 0;

		foreach ( $diffs as $diff ) {
			$options_changed += count( (array) ( $diff['options']['restore'] ?? array() ) ) + count( (array) ( $diff['options']['delete'] ?? array() ) );
			$tables_changed  += count( (array) $diff['tables'] );
		}

		$conclusive = 0;

		foreach ( $results as $result ) {
			if ( is_array( $result ) && Probe_Result::is_conclusive( $result ) ) {
				++$conclusive;
			}
		}

		$decision = Verdict::decide(
			(array) $run->baseline,
			$results,
			array(
				'options_changed'  => $options_changed,
				'tables_changed'   => $tables_changed,
				'risk_max'         => self::risk_max( $run ),
				'confidence'       => $run->confidence,
				'probe_capability' => $conclusive > 0,
				'baseline_source'  => $run->baseline_source,
				'baseline_trusted' => $run->baseline_trusted,
				'not_active'       => $run->not_active_during_test,
			)
		);

		/**
		 * Filters the verdict before the engine acts on it.
		 *
		 * FROZEN Pro seam. The signature is fixed as
		 * `( array $decision, Run $run, array $packages )`, where `$packages`
		 * is the run's package list in update order. The verdict is one
		 * decision over one probe set for the whole run, not a per-package
		 * one, so this fires once per run and not once per package.
		 *
		 * @param array<string,mixed>            $decision The `Verdict::decide()` result.
		 * @param Run                            $run      The run context.
		 * @param array<int,array<string,mixed>> $packages Every package in the run, in update order.
		 */
		$filtered = apply_filters( 'dragonsafeupdates_verdict', $decision, $run, $run->package_list() );

		// The engine acts on this, so a filter that answers with anything
		// but a decision carrying a verdict it knows leaves the engine's own
		// standing. A null here used to call the rollback off.
		if ( ! is_array( $filtered ) || ! in_array( $filtered['verdict'] ?? null, Verdict::DECISIONS, true ) ) {
			return $decision;
		}

		return $filtered;
	}

	/**
	 * Whether a filtered value is still a probe result. PURE.
	 *
	 * @param mixed $result What `dragonsafeupdates_probe_result` returned.
	 */
	private static function is_probe_result( $result ): bool {
		if ( ! is_array( $result ) ) {
			return false;
		}

		// A target that was never requested carries `skipped` and nothing else.
		return array_key_exists( 'skipped', $result )
			|| ( array_key_exists( 'scrape', $result ) && array_key_exists( 'status', $result ) );
	}

	/**
	 * What a snapshot said about itself, as package flags. PURE.
	 *
	 * `Snapshot::create()` reports why part of a snapshot is missing; the
	 * detail after a colon is an exception message and stays out of the row.
	 * A table the dump skipped is one flag for the package, and the row's
	 * snapshot names each table and the reason.
	 *
	 * @param array<string,mixed> $snapshot A `Snapshot::create()` result.
	 * @return array<int,string>
	 */
	public static function snapshot_flags( array $snapshot ): array {
		$flags = array();

		foreach ( (array) ( $snapshot['flags'] ?? array() ) as $flag ) {
			$code = strtok( (string) $flag, ':' );

			if ( is_string( $code ) && '' !== $code && ! in_array( $code, $flags, true ) ) {
				$flags[] = $code;
			}
		}

		foreach ( (array) ( $snapshot['tables'] ?? array() ) as $table ) {
			if ( is_array( $table ) && isset( $table['skipped_reason'] ) ) {
				$flags[] = 'tables_not_snapshotted';

				break;
			}
		}

		return $flags;
	}

	/**
	 * Roll the update back, when the decision asks for it and the owner has
	 * left auto-rollback on.
	 *
	 * A run that is itself a rollback never rolls back again (spec 1.7: never
	 * loops).
	 *
	 * @param Run                               $run      Run context.
	 * @param object|null                       $upgrader The upgrader.
	 * @param array<string,mixed>               $decision The (filtered) decision.
	 * @param array<string,array<string,mixed>> $results  Post-update probe results.
	 * @return array<string,mixed>|null The `Rollback::apply()` result, or null when nothing was rolled back.
	 */
	private function maybe_roll_back( Run $run, $upgrader, array $decision, array $results ): ?array {
		if ( 'rolled_back_candidate' !== ( $decision['verdict'] ?? '' ) ) {
			return null;
		}

		if ( 'rollback' === $run->path || ! $this->settings()->get( 'auto_rollback' ) ) {
			return null;
		}

		$attribution = Attribution::attribute( self::first_fatal( $decision, $results ), $run->slug_list() );
		$plan        = Rollback::plan( $decision, $run->updated_list(), $attribution );

		if ( array() === $plan ) {
			return null;
		}

		$result = (array) $this->dep( 'rollback' )->apply(
			$run,
			$plan,
			$upgrader,
			function () use ( $run ): array {
				$this->wait_for_opcache( $run );

				return $this->probe( $run );
			}
		);

		$result['attribution'] = $attribution;
		$result['plan']        = $plan;

		return $result;
	}

	/**
	 * Write the rows, the skin lines, the transients and the holds, then fire
	 * the seam actions and send the emails.
	 *
	 * @param Run                                                                      $run      Run context.
	 * @param object|null                                                              $upgrader The upgrader.
	 * @param array<string,mixed>                                                      $decision The decision.
	 * @param array<string,mixed>|null                                                 $rollback The rollback result, if any.
	 * @param array<string,array<string,mixed>>                                        $results  Post-update probe results.
	 * @param array<string,array{options:array<string,mixed>,tables:array<int,string>}> $diffs    Per-package diffs.
	 * @param float                                                                    $elapsed  Probe wall time.
	 */
	private function announce( Run $run, $upgrader, array $decision, ?array $rollback, array $results, array $diffs, float $elapsed ): void {
		$restored = array_flip( (array) ( $rollback['restored'] ?? array() ) );
		$finished = (string) current_time( 'mysql', true );

		foreach ( $run->recorded_list() as $package ) {
			$file    = (string) $package['file'];
			$failed  = ! empty( $package['install_failed'] );
			$verdict = $failed
				? 'untested'
				: Skin_Messages::verdict_for( $decision, $rollback, isset( $restored[ $file ] ), ! empty( $package['adopted'] ), ! empty( $package['unprotected'] ) );

			// The hold is written BEFORE this package's row, not after it, so
			// a hold that would not land is on the very row that reports the
			// rollback instead of being discovered once it is already
			// written. Holding is also the safety-critical write of the two:
			// a row nobody reads is a lost record, but a version left
			// unheld is the same broken update again tomorrow.
			$notes = $this->hold_rolled_back( $run, $package, isset( $restored[ $file ] ), $failed );

			// What the snapshot could not keep is part of what happened: a
			// pass with no restore point behind it is not a clean pass.
			$snapshot_notes = array_values( array_intersect( array_map( 'strval', (array) ( $package['flags'] ?? array() ) ), Labels::SNAPSHOT_FLAGS ) );

			if ( array() !== $snapshot_notes ) {
				$notes = array_merge( $notes, $snapshot_notes );

				if ( 'passed' === $verdict ) {
					$verdict = 'passed_with_flags';
				}
			}

			// A rollback that put the files back while a table or option
			// step failed keeps its verdict - the site works - but the row
			// and the line say which part did not complete.
			$incomplete = isset( $restored[ $file ] ) && null !== $rollback
				? Rollback::incomplete_steps( (array) ( $rollback['steps'] ?? array() ), $file )
				: array();

			if ( array() !== $incomplete ) {
				$notes[] = 'restore_incomplete';
			}

			if ( null !== $rollback ) {
				foreach ( Rollback::step_flags( (array) ( $rollback['steps'] ?? array() ), $file ) as $step_flag ) {
					$notes[] = $step_flag;
				}
			}

			if ( array() !== $notes ) {
				$package['flags'] = array_values(
					array_unique( array_merge( array_map( 'strval', (array) ( $package['flags'] ?? array() ) ), $notes ) )
				);

				$run->update_package( $file, array( 'flags' => $package['flags'] ) );
			}

			$message = $failed ? '' : $this->message_for( $run, $package, $verdict, $decision, $rollback, $results, $elapsed );

			if ( '' !== $message && array() !== $notes ) {
				$message = Skin_Messages::with_notes(
					$message,
					Skin_Messages::run_flag_phrases( $notes, array( 'incomplete_steps' => Labels::steps( $incomplete ) ) )
				);
			}

			// A single-file plugin has no slug; its row is named after its file
			// so History has something to show. Nothing keys a lookup on it.
			$row = $this->base_row( $run, (string) $package['type'], '' !== (string) $package['slug'] ? (string) $package['slug'] : (string) $package['file'] );

			$row['from_version']         = $package['from'];
			$row['to_version']           = $package['to'];
			$row['finished_at']          = $finished;
			$row['verdict']              = $verdict;
			$row['attributed_to']        = $rollback['attribution']['attributed_to'] ?? null;
			$row['attribution_strategy'] = $rollback['attribution']['strategy'] ?? null;
			$row['probes']               = array(
				'results'          => $results,
				'hard'             => (array) ( $decision['hard'] ?? array() ),
				'flags'            => (array) ( $decision['flags'] ?? array() ),
				'already_broken'   => (array) ( $decision['already_broken'] ?? array() ),
				'run_flags'        => $run->flags,
				'package_flags'    => array_values( array_map( 'strval', (array) ( $package['flags'] ?? array() ) ) ),
				'baseline_source'  => (string) ( $decision['baseline_source'] ?? $run->baseline_source ),
				'baseline_trusted' => (bool) ( $decision['baseline_trusted'] ?? $run->baseline_trusted ),
			);
			$row['baseline']             = $run->baseline;
			$row['risk']                 = $package['risk'];
			$row['options_diff']         = self::options_diff_for( $diffs[ $file ]['options'] ?? null, $rollback, $file );
			$row['tables_diff']          = $diffs[ $file ]['tables'] ?? null;
			$row['restore_steps']        = $failed
				? array(
					array(
						'package' => $file,
						'step'    => 'install',
						'ok'      => false,
						'detail'  => 'install_failed',
					),
				)
				: ( null === $rollback ? null : self::steps_for( $rollback, $file ) );
			$row['snapshot_id']          = self::snapshot_id_or_null( $package );
			$row['skin_message']         = $message;

			$id = $this->updates()->insert( $row );

			$row['id'] = $id;

			self::write_skin_line( $upgrader, $verdict, $message );

			if ( $id <= 0 ) {
				// The row did not land. The skin line above still tells the
				// person at the screen what happened; nothing downstream is
				// told about a History row that does not exist, with id 0.
				$this->log_failure( new \RuntimeException( sprintf( 'the update row for %s could not be written: %s', $file, (string) ( $this->wpdb()->last_error ?? '' ) ) ) );

				continue;
			}

			set_transient( self::verdict_transient_key( (string) $package['type'], (string) $package['slug'] ), $row, self::VERDICT_TTL );

			// Guarded per package. A listener that throws (this is a Pro
			// seam) must not unwind out of the loop: the remaining packages
			// would go unrecorded, and the caller's catch would then write a
			// second, `untested` row for every package in the run.
			try {
				$this->fire_recorded( $id, $row, $run, $verdict, $rollback );
			} catch ( \Throwable $e ) {
				$this->log_failure( $e );
			}
		}

		$run->recorded = true;
	}

	/**
	 * Spec 1.8: after ANY rollback the version that was rolled back is held
	 * for that package. On a rollback-path run (the admin "Reinstall from
	 * WordPress.org" button, `wp dragon-safe-updates rollback --to=`), the
	 * version being LEFT is `from` - the one the site is moving off - and the
	 * install landing is what makes it a rollback rather than a no-op. A
	 * `failed` update is NOT held: nothing was rolled back.
	 *
	 * A hold that did not write is reported, not swallowed: the version that
	 * just broke this site is still on offer, and this row is the only place
	 * anyone would ever learn it.
	 *
	 * Gated on whether the package's FILES came back, never on the verdict.
	 * A rollback that restored the files but whose re-probe still failed is
	 * recorded as `rollback_failed` - and holding on the verdict meant that
	 * run held nothing, so the version that had just broken the site was
	 * offered again, on the very site it had broken. The same invariant
	 * `Manual_Rollback::should_hold()` uses: the files are what decide.
	 *
	 * @param Run                 $run      Run context.
	 * @param array<string,mixed> $package  The run's package entry.
	 * @param bool                $restored Whether the rollback put this package's files back.
	 * @param bool                $failed   Whether the install itself failed.
	 * @return array<int,string> `[ 'hold_failed' ]` when a hold was attempted and did not land.
	 */
	private function hold_rolled_back( Run $run, array $package, bool $restored, bool $failed ): array {
		if ( $failed ) {
			return array();
		}

		$type = (string) $package['type'];
		$slug = (string) $package['slug'];
		$held = true;

		try {
			if ( 'rollback' === $run->path && ! empty( $package['from'] )
				&& ( $package['from'] ?? null ) !== ( $package['to'] ?? null ) ) {
				$held = $this->versions()->hold( $type, $slug, (string) $package['from'], 'rolled_back' ) && $held;
			}

			if ( $restored && ! empty( $package['to'] ) ) {
				$held = $this->versions()->hold( $type, $slug, (string) $package['to'], 'rolled_back' ) && $held;
			} elseif ( $restored && 'rollback' !== $run->path ) {
				// The version that broke the site could not be read, so there
				// is nothing to hold it by. That is a hold that did not land.
				$held = false;
			}
		} catch ( \Throwable $throwable ) {
			// Fail open, as everywhere in these hooks: a database fault here
			// must not stop the remaining packages being recorded.
			$this->log_failure( $throwable );

			$held = false;
		}

		if ( $held ) {
			return array();
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A version left on offer after it broke the site is worth a line wherever this ran.
		error_log( sprintf( 'Dragon Safe Updates: the version hold for %s "%s" could not be written, so nothing will refuse that version next time it is installed.', $type, $slug ) );

		return array( 'hold_failed' );
	}

	/**
	 * Fire the seam actions for one recorded row, and send its email.
	 *
	 * @param int                      $id       The new row's id.
	 * @param array<string,mixed>      $row      The row as written.
	 * @param Run                      $run      Run context.
	 * @param string                   $verdict  The row's verdict.
	 * @param array<string,mixed>|null $rollback The rollback result, if any.
	 */
	private function fire_recorded( int $id, array $row, Run $run, string $verdict, ?array $rollback ): void {
		/**
		 * Fires once per package, after its update row has been written.
		 *
		 * Frozen Pro seam.
		 *
		 * @param int                 $row_id The new `dsu_updates` row's id.
		 * @param array<string,mixed> $row    The row as written.
		 * @param Run                 $run    The run context.
		 */
		do_action( 'dragonsafeupdates_update_recorded', $id, $row, $run );

		if ( 'failed' === $verdict ) {
			// Nothing was rolled back, so neither rollback seam fires; the
			// Activity Log bridge reads the verdict off `update_recorded`.
			$this->emails()->update_failed( $row );

			return;
		}

		if ( 'rolled_back' !== $verdict && 'rollback_failed' !== $verdict ) {
			return;
		}

		$steps = (array) ( $rollback['steps'] ?? array() );

		if ( 'rolled_back' === $verdict ) {
			/**
			 * Fires after a package was successfully rolled back.
			 *
			 * Frozen Pro seam.
			 *
			 * @param int                            $row_id The `dsu_updates` row's id.
			 * @param array<string,mixed>            $row    The row as written.
			 * @param array<int,array<string,mixed>> $steps  Every restore step, in order.
			 */
			do_action( 'dragonsafeupdates_rollback_performed', $id, $row, $steps );

			$this->emails()->rollback( $row );

			return;
		}

		/**
		 * Fires after a rollback failed to bring the site back.
		 *
		 * Frozen Pro seam.
		 *
		 * @param int                            $row_id The `dsu_updates` row's id.
		 * @param array<string,mixed>            $row    The row as written.
		 * @param array<int,array<string,mixed>> $steps  Every restore step, in order.
		 */
		do_action( 'dragonsafeupdates_rollback_failed', $id, $row, $steps );

		$this->emails()->rollback_failed( $row );
	}

	/**
	 * The last-resort record: fail open, but still say the package was not
	 * verified. Wrapped in its own try/catch, because the exception that got
	 * us here may well have been the database.
	 *
	 * @param Run|null                  $run     Run context, when one was built.
	 * @param array<string,string>|null $context `resolve_package_context()` output.
	 * @param array<int,string>         $files   Package file identifiers.
	 */
	private function record_untested( ?Run $run, ?array $context, array $files ): void {
		if ( null === $run || null === $context || $run->recorded ) {
			return;
		}

		try {
			$finished = (string) current_time( 'mysql', true );

			foreach ( $files as $file ) {
				$package = $run->package( (string) $file ) ?? Package_Context::package_meta( $context['type'], (string) $file );

				if ( ! empty( $package['held'] ) ) {
					continue;
				}

				$row = $this->base_row( $run, (string) $package['type'], (string) $package['slug'] );

				$row['from_version'] = $package['from'] ?? null;
				$row['to_version']   = $package['to'] ?? null;
				$row['finished_at']  = $finished;
				$row['verdict']      = 'untested';
				$row['snapshot_id']  = self::snapshot_id_or_null( $package );
				$row['skin_message'] = __( 'Safe Updates could not test this update. The update itself was not affected.', 'dragon-safe-updates' );

				$this->updates()->insert( $row );
			}
		} catch ( \Throwable $nested ) {
			unset( $nested );
		}
	}

	// -----------------------------------------------------------------------
	// Pure helpers
	// -----------------------------------------------------------------------

	/**
	 * Absolute paths of every PHP file in a package's live directory.
	 *
	 * @param array<string,mixed> $package A run package.
	 * @return array<int,string>
	 */
	private static function php_files( array $package ): array {
		$dir = Rollback::package_dir( (string) $package['type'], (string) $package['slug'] );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}

		$files = array();

		foreach ( array_keys( (array) ( Manifest::list_dir( $dir )['files'] ?? array() ) ) as $relative ) {
			if ( str_ends_with( strtolower( (string) $relative ), '.php' ) ) {
				$files[] = $dir . '/' . $relative;
			}
		}

		return $files;
	}

	/**
	 * The highest change-risk severity any package in the run reported.
	 *
	 * @param Run $run Run context.
	 * @return string
	 */
	private static function risk_max( Run $run ): string {
		$order = array(
			'none'   => 0,
			'info'   => 1,
			'low'    => 2,
			'medium' => 3,
			'high'   => 4,
		);

		$max = 'none';

		foreach ( $run->package_list() as $package ) {
			$level = (string) ( $package['risk']['max'] ?? 'none' );

			if ( ( $order[ $level ] ?? 0 ) > ( $order[ $max ] ?? 0 ) ) {
				$max = $level;
			}
		}

		return $max;
	}

	/**
	 * Whether core's maintenance mode makes probing pointless.
	 *
	 * `WP_Automatic_Updater::update()` turns maintenance mode on for the
	 * whole auto-update and relies on `Plugin_Upgrader::active_after()` /
	 * `Theme_Upgrader::current_after()` to turn it off - and those only run
	 * for an ACTIVE package. Updating an inactive plugin or a non-active
	 * theme in the background therefore leaves `.maintenance` in place at
	 * `upgrader_process_complete`, where nothing will lift it before we
	 * finish. Probing then can only ever return the maintenance page, so the
	 * honest answer is `untested` - taken immediately rather than after three
	 * retries per target. Judged by core's own `wp_is_maintenance_mode()`,
	 * the same test the probed request will meet: a marker older than ten
	 * minutes no longer serves the maintenance page there either.
	 *
	 * @param Run $run Run context.
	 */
	private static function maintenance_blocks_probing( Run $run ): bool {
		return 'cron' === $run->path && wp_is_maintenance_mode();
	}

	/**
	 * The fatal a rollback should be attributed to: the first hard-failing
	 * target's own fatal detail.
	 *
	 * @param array<string,mixed>               $decision The decision.
	 * @param array<string,array<string,mixed>> $results  Post-update probe results.
	 * @return array<string,mixed>|null
	 */
	private static function first_fatal( array $decision, array $results ): ?array {
		foreach ( (array) ( $decision['hard'] ?? array() ) as $key => $reason ) {
			unset( $reason );

			$fatal = $results[ $key ]['fatal'] ?? null;

			if ( is_array( $fatal ) ) {
				return $fatal;
			}
		}

		return null;
	}

	/**
	 * The restore steps that belong to one package.
	 *
	 * @param array<string,mixed> $rollback The rollback result.
	 * @param string              $file     Package file identifier.
	 * @return array<int,array<string,mixed>>
	 */
	private static function steps_for( array $rollback, string $file ): array {
		$steps = array();

		foreach ( (array) ( $rollback['steps'] ?? array() ) as $step ) {
			if ( is_array( $step ) && ( $step['package'] ?? '' ) === $file ) {
				$steps[] = $step;
			}
		}

		return $steps;
	}

	/**
	 * The line the skin gets for one package.
	 *
	 * @param Run                               $run      Run context.
	 * @param array<string,mixed>               $package  The run's package entry.
	 * @param string                            $verdict  The package's verdict.
	 * @param array<string,mixed>               $decision The decision.
	 * @param array<string,mixed>|null          $rollback The rollback result, if any.
	 * @param array<string,array<string,mixed>> $results  Post-update probe results.
	 * @param float                             $elapsed  Probe wall time.
	 * @return string
	 */
	private function message_for( Run $run, array $package, string $verdict, array $decision, ?array $rollback, array $results, float $elapsed ): string {
		$snapshot = (array) ( $package['snapshot'] ?? array() );

		switch ( $verdict ) {
			case 'passed':
				return Skin_Messages::success( $package, $results, $elapsed, array() === $snapshot ? null : $snapshot );

			case 'rolled_back':
				$fatal = self::first_fatal( $decision, $results );

				return Skin_Messages::rolled_back(
					$package,
					is_array( $fatal ) ? $fatal : array( 'reason' => Skin_Messages::hard_summary( $decision ) ),
					true
				);

			case 'rollback_failed':
				return Skin_Messages::failed( $package, Skin_Messages::remaining_summary( $rollback, $decision ), Emails::history_url() );

			case 'untested':
				return __( 'Safe Updates could not test this update. The update itself was not affected.', 'dragon-safe-updates' );

			case 'failed':
				return Skin_Messages::update_failed( $package, Skin_Messages::hard_summary( $decision ), Emails::history_url(), array() !== $snapshot && ! empty( $snapshot['files_retained'] ) );

			case 'unprotected':
				return Skin_Messages::unprotected( (string) ( $package['unprotected'] ?? '' ) );

			default:
				return Skin_Messages::flags(
					$package,
					array_merge(
						Skin_Messages::flag_phrases( $decision, $results ),
						Skin_Messages::run_flag_phrases( $run->flags, array( 'baseline_date' => self::baseline_date( $run ) ) )
					)
				);
		}
	}

	/**
	 * The date a cached baseline was captured, as the owner reads dates on
	 * this site, or '' when the run is not using one.
	 *
	 * @param Run $run Run context.
	 */
	private static function baseline_date( Run $run ): string {
		if ( $run->baseline_at <= 0 ) {
			return '';
		}

		return (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $run->baseline_at );
	}

	/**
	 * Write one line through the skin. A rollback (successful or not) goes
	 * through `error()`, which is what makes the AJAX Plugins screen report
	 * the update as failed - deliberate, per spec 1.1.
	 *
	 * @param object|null $upgrader The upgrader.
	 * @param string      $verdict  The package's verdict.
	 * @param string      $message  The line.
	 */
	private static function write_skin_line( $upgrader, string $verdict, string $message ): void {
		if ( ! is_object( $upgrader ) || ! isset( $upgrader->skin ) || ! is_object( $upgrader->skin ) || '' === $message ) {
			return;
		}

		if ( in_array( $verdict, Verdict::BROKEN, true ) ) {
			/*
			 * A WP_Error, not the string. `Bulk_Upgrader_Skin::error()` only
			 * keeps a STRING when it is a key of `$upgrader->strings`, and
			 * ours never is - so on the bulk Updates screen the rollback line
			 * was thrown away and the package was reported as updated, while
			 * it had in fact been rolled back. Every other skin's `error()`
			 * documents `string|WP_Error` and handles the WP_Error branch:
			 * `WP_Upgrader_Skin` (legacy, cron, WP-CLI) feeds back each
			 * message, and `WP_Ajax_Upgrader_Skin` adds the code and message
			 * to the errors it answers the Plugins screen with.
			 */
			$upgrader->skin->error( new \WP_Error( 'dragonsafeupdates_' . $verdict, $message ) );

			/*
			 * And fed back, on the bulk path only. `Plugin_Upgrader::
			 * bulk_upgrade()` fires `upgrader_process_complete` AFTER the
			 * whole loop, so by the time we get here every `skin->after()`
			 * has already run - and `after()` is the only thing that ever
			 * renders what `Bulk_Upgrader_Skin::error()` stored. `feedback()`
			 * echoes there and then, which is how the line actually reaches
			 * the Updates screen. Every other skin's `error()` already ends
			 * in `feedback()`, so this is scoped to the bulk one to avoid
			 * saying it twice.
			 */
			if ( $upgrader->skin instanceof \Bulk_Upgrader_Skin ) {
				$upgrader->skin->feedback( $message );
			}

			return;
		}

		$upgrader->skin->feedback( $message );
	}

	/**
	 * The columns every `dsu_updates` row shares.
	 *
	 * @param Run    $run  Run context.
	 * @param string $type Package type.
	 * @param string $slug Package slug.
	 * @return array<string,mixed>
	 */
	private function base_row( Run $run, string $type, string $slug ): array {
		return array(
			'run_id'               => $run->id,
			'type'                 => $type,
			'slug'                 => $slug,
			'from_version'         => null,
			'to_version'           => null,
			'path'                 => $run->path,
			'initiated_by'         => (string) $run->user_id,
			'started_at'           => $run->started_at,
			'finished_at'          => null,
			'verdict'              => null,
			'confidence'           => $run->confidence,
			'attributed_to'        => null,
			'attribution_strategy' => null,
			'probes'               => null,
			'baseline'             => null,
			'risk'                 => null,
			'options_diff'         => null,
			'tables_diff'          => null,
			'restore_steps'        => null,
			'snapshot_id'          => null,
			'skin_message'         => null,
		);
	}

	/**
	 * A package's snapshot id as the column wants it: the id, or null when
	 * there is no snapshot (never 0, which would point at a row that cannot
	 * exist).
	 *
	 * @param array<string,mixed> $package A run package.
	 * @return int|null
	 */
	private static function snapshot_id_or_null( array $package ): ?int {
		$id = (int) ( $package['snapshot_id'] ?? 0 );

		return $id > 0 ? $id : null;
	}

	/**
	 * Give PHP long enough for a loopback probe set, when the host allows it.
	 *
	 * The `safe_mode` check is kept because hosts still ship `set_time_limit()`
	 * as a no-op behind it; the directive itself went in PHP 5.4, so on the
	 * 8.0+ this plugin requires `ini_get()` simply returns false. PHPCompatibility
	 * is told so rather than left to warn about a directive that is being
	 * deliberately probed for, not relied on.
	 */
	private static function bump_time_limit(): void {
		// phpcs:ignore PHPCompatibility.IniDirectives.RemovedIniDirectives.safe_modeDeprecatedRemoved -- Read-only probe for a directive that cannot exist on PHP 8; see the docblock.
		if ( function_exists( 'set_time_limit' ) && ! ini_get( 'safe_mode' ) ) {
			set_time_limit( self::TIME_LIMIT );
		}
	}

	// -----------------------------------------------------------------------
	// Dependencies
	// -----------------------------------------------------------------------

	/**
	 * One collaborator, built on first use when it was not injected.
	 *
	 * @param string $key Dependency key.
	 * @return mixed
	 */
	private function dep( string $key ) {
		if ( ! isset( $this->deps[ $key ] ) ) {
			$this->deps[ $key ] = $this->build( $key );
		}

		return $this->deps[ $key ];
	}

	/**
	 * The production collaborator behind a key.
	 *
	 * @param string $key Dependency key.
	 * @return mixed
	 */
	private function build( string $key ) {
		switch ( $key ) {
			case 'wpdb':
				return $GLOBALS['wpdb'];

			case 'settings':
				return new Settings();

			case 'snapshots':
				return new Snapshot_Store( $this->wpdb() );

			case 'snapshot':
				return new Snapshot( new Storage(), $this->settings(), $this->dep( 'snapshots' ), $this->wpdb() );

			case 'updates':
				return new Updates_Store( $this->wpdb() );

			case 'versions':
				return new Versions( $this->wpdb() );

			case 'rollback':
				return new Rollback( $this->dep( 'snapshot' ), $this->dep( 'snapshots' ), $this->wpdb() );

			case 'emails':
				return new Emails( $this->settings(), $this->dep( 'updates' ) );

			case 'targets':
				return static function ( Settings $settings ): array {
					return Probe_Targets::resolve( $settings );
				};

			case 'probe':
				return static function ( array $targets, array $opts ): array {
					return Prober::run( $targets, $opts );
				};

			case 'risk':
				return static function ( string $old_dir, string $new_dir ): array {
					return Risk_Scanner::for_dirs( $old_dir, $new_dir );
				};

			case 'opcache':
				return static function ( int $elapsed = 0 ): array {
					return Opcache::decide( array_merge( Opcache::env(), array( 'elapsed' => $elapsed ) ) );
				};

			case 'sleep':
				return static function ( int $seconds ): void {
					sleep( $seconds ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep, WordPress.PHP.DiscouragedPHPFunctions.system_calls_sleep -- Spec 1.5: waiting out OPcache's revalidation window is the only way to probe the new code on a host without the invalidate API.
				};

			case 'clock':
				return static function (): float {
					return microtime( true );
				};

			default:
				return null;
		}
	}

	/**
	 * Database object.
	 *
	 * @return \wpdb
	 */
	private function wpdb(): \wpdb {
		return $this->dep( 'wpdb' );
	}

	/**
	 * Settings accessor.
	 *
	 * @return Settings
	 */
	private function settings(): Settings {
		return $this->dep( 'settings' );
	}

	/**
	 * Update row store.
	 *
	 * @return Updates_Store
	 */
	private function updates(): Updates_Store {
		return $this->dep( 'updates' );
	}

	/**
	 * Version first-seen/held tracking.
	 *
	 * @return Versions
	 */
	private function versions(): Versions {
		return $this->dep( 'versions' );
	}

	/**
	 * Notifications.
	 *
	 * @return Emails
	 */
	private function emails(): Emails {
		return $this->dep( 'emails' );
	}

	/**
	 * The clock.
	 *
	 * @return float
	 */
	private function now(): float {
		return (float) ( $this->dep( 'clock' ) )();
	}
}
