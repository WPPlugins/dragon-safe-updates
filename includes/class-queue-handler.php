<?php
/**
 * The "Update safely" queue: one package per AJAX tick, through core's own
 * `bulk_upgrade()`, so the engine's three upgrader hooks (spec 1.2) do the
 * snapshot/probe/rollback work exactly as they would for a native update.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Queue_Handler class.
 *
 * `start()` resolves the requested packages against the site's OWN update
 * transients (never trusting a caller's slug/version), takes the run lock,
 * and creates a `dsu_jobs` row. `tick()` claims that row, advances it by
 * exactly one package, and hands back progress; `cancel()` only sets a flag
 * the NEXT tick acts on, so an install already in flight is never interrupted.
 *
 * The upgrader is built through an injectable factory
 * (`callable( string $type ): object`) so tests can supply a recording fake
 * instead of a real `Plugin_Upgrader`/`Theme_Upgrader`; `$wp_filesystem` is
 * injectable the same way, so `test_tick_returns_fs_credentials_error_without_advancing`
 * can simulate a failed filesystem connection without a real one.
 */
class Queue_Handler {

	/**
	 * Name the run lock is taken under.
	 */
	public const LOCK_NAME = 'dragonsafeupdates_queue';

	/**
	 * How long the run lock is held for, refreshed on every tick.
	 */
	public const LOCK_LEASE = 600;

	/**
	 * How long a single tick's claim is held before another caller may
	 * retake it (a stuck/died request should not wedge the queue forever).
	 */
	private const CLAIM_LEASE = 300;

	/**
	 * How long a `cancel()` flag transient lives. Longer than the longest a
	 * job can sit untouched before the daily maintenance fails it, so a
	 * queue cancelled at night and ticked again next morning still stops.
	 */
	private const CANCEL_TTL = 2 * DAY_IN_SECONDS;

	/**
	 * Job store.
	 *
	 * @var Job_Store
	 */
	private Job_Store $jobs;

	/**
	 * Run lock.
	 *
	 * @var Lock
	 */
	private Lock $lock;

	/**
	 * Update row store, read back after each `bulk_upgrade()` call.
	 *
	 * @var Updates_Store
	 */
	private Updates_Store $updates;

	/**
	 * `callable( string $type ): object`, building the upgrader for one
	 * package; null uses `default_upgrader_factory()`.
	 *
	 * @var callable|null
	 */
	private $upgrader_factory;

	/**
	 * `callable( array|false $creds ): bool`, defaulting to core's own
	 * `WP_Filesystem()`.
	 *
	 * @var callable
	 */
	private $wp_filesystem;

	/**
	 * Held-version lookup. The plugin always supplies one; a test that does
	 * not care about holds may leave it out, and no package is then held.
	 *
	 * @var Versions|null
	 */
	private ?Versions $versions;

	/**
	 * Constructor.
	 *
	 * @param Job_Store     $jobs             Job store.
	 * @param Lock          $lock             Run lock.
	 * @param Updates_Store $updates          Update row store.
	 * @param callable|null $upgrader_factory Overrides the default upgrader factory.
	 * @param callable|null $wp_filesystem    Overrides `WP_Filesystem()`.
	 * @param Versions|null $versions         Held-version lookup.
	 */
	public function __construct(
		Job_Store $jobs,
		Lock $lock,
		Updates_Store $updates,
		?callable $upgrader_factory = null,
		?callable $wp_filesystem = null,
		?Versions $versions = null
	) {
		$this->jobs             = $jobs;
		$this->lock             = $lock;
		$this->updates          = $updates;
		$this->versions         = $versions;
		$this->upgrader_factory = $upgrader_factory;
		$this->wp_filesystem    = $wp_filesystem ?? static function ( $creds ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			return \WP_Filesystem( $creds );
		};
	}

	/**
	 * Start a queue job.
	 *
	 * @param array<int,array{type?:string,file?:string}> $requested Requested
	 *        packages; only `type` ('plugin'|'theme') and `file` (plugin file
	 *        or theme stylesheet) are read - anything else (a caller-supplied
	 *        slug/from/to) is ignored, because every field the job actually
	 *        runs on is rebuilt from the site's own update transients below.
	 * @param int $user_id Initiating user id.
	 * @return int|\WP_Error New job id, or an error.
	 */
	public function start( array $requested, int $user_id ) {
		$lock_token = $this->lock->acquire( self::LOCK_NAME, self::LOCK_LEASE );

		if ( null === $lock_token ) {
			return new \WP_Error(
				'dragonsafeupdates_locked',
				__( 'A safe update queue is already running.', 'dragon-safe-updates' )
			);
		}

		$packages = $this->build_packages( $requested );

		if ( array() === $packages ) {
			$this->lock->release( self::LOCK_NAME, $lock_token );

			return new \WP_Error(
				'dragonsafeupdates_nothing_to_update',
				__( 'None of the requested packages have an update available.', 'dragon-safe-updates' )
			);
		}

		$config = array(
			'packages'   => $packages,
			'index'      => 0,
			'results'    => array(),
			'lock_token' => $lock_token,
			'user_id'    => $user_id,
			'started_at' => current_time( 'mysql', true ),
		);

		/**
		 * Filters the queue job's configuration before it is created.
		 *
		 * Frozen Pro seam.
		 *
		 * @since 1.0.0
		 *
		 * @param array $config   Job configuration.
		 * @param array $packages Resolved packages.
		 * @param int   $user_id  Initiating user id.
		 */
		$filtered = apply_filters( 'dragonsafeupdates_queue_config', $config, $packages, $user_id );

		// A filter may add to the job and may narrow its packages; it may not
		// take away what ties the job to the run lock, and a package list it
		// removed altogether is an empty one, so nothing is installed.
		$config = is_array( $filtered ) ? $filtered : $config;

		$config['lock_token'] = $lock_token;
		$config['packages']   = is_array( $config['packages'] ?? null ) ? array_values( $config['packages'] ) : array();
		$config['index']      = max( 0, (int) ( $config['index'] ?? 0 ) );
		$config['results']    = is_array( $config['results'] ?? null ) ? $config['results'] : array();

		try {
			$job_id = $this->jobs->create( 'queue', $config );
		} catch ( \Throwable $throwable ) {
			$job_id = 0;
		}

		if ( 0 === $job_id ) {
			$this->lock->release( self::LOCK_NAME, $lock_token );

			return new \WP_Error(
				'dragonsafeupdates_job_create_failed',
				__( 'The update queue could not be created.', 'dragon-safe-updates' )
			);
		}

		$this->jobs->update( $job_id, array( 'rows_total' => count( $packages ) ) );

		return $job_id;
	}

	/**
	 * Advance a job by exactly one package.
	 *
	 * @param int        $job_id   Job id.
	 * @param array|null $fs_creds Filesystem credentials for this one call
	 *                             (non-`direct` filesystems only); never
	 *                             stored, logged or written to the job config.
	 * @return array{done:bool,index:int,total:int,result:?array,job:?array}|\WP_Error
	 */
	public function tick( int $job_id, ?array $fs_creds = null ) {
		$claim_token = $this->jobs->claim( $job_id, self::CLAIM_LEASE );

		if ( null === $claim_token ) {
			return new \WP_Error(
				'dragonsafeupdates_job_busy',
				__( 'This update queue is already being advanced.', 'dragon-safe-updates' )
			);
		}

		try {
			return $this->tick_claimed( $job_id, $fs_creds, $claim_token );
		} finally {
			$this->jobs->release( $job_id, $claim_token );
		}
	}

	/**
	 * The body of `tick()`, run while the job's claim is held.
	 *
	 * @param int        $job_id      Job id.
	 * @param array|null $fs_creds    Filesystem credentials for this one call.
	 * @param string     $claim_token This tick's own claim token; every state
	 *                                write it makes is conditional on it.
	 * @return array{done:bool,index:int,total:int,result:?array,job:?array}|\WP_Error
	 */
	private function tick_claimed( int $job_id, ?array $fs_creds, string $claim_token ) {
		$job = $this->jobs->get( $job_id );

		if ( null === $job ) {
			return new \WP_Error( 'dragonsafeupdates_job_not_found', __( 'That update queue no longer exists.', 'dragon-safe-updates' ) );
		}

		$config   = $job['config'];
		$packages = array_values( (array) ( $config['packages'] ?? array() ) );
		$index    = max( 0, (int) ( $config['index'] ?? 0 ) );
		$total    = count( $packages );

		if ( in_array( $job['status'], array( Job_Store::STATUS_COMPLETE, Job_Store::STATUS_CANCELLED, Job_Store::STATUS_FAILED ), true ) ) {
			self::clear_cancel_flag( $job_id );

			return array(
				'done'   => true,
				'index'  => $index,
				'total'  => $total,
				'result' => null,
				'job'    => $job,
			);
		}

		$cancel_requested = self::cancel_requested( $job_id );

		if ( $cancel_requested || $index >= $total ) {
			return $this->finish( $job_id, $index, $total, $cancel_requested, $claim_token );
		}

		// Losing the run lock means another queue owns the site now. Nothing
		// may be installed from here: stopping AFTER the install would be
		// two queues updating at once, which is the whole thing the lock is
		// for. The job is put into an error state that says so, its cursor
		// untouched, and the lock this tick no longer owns is left alone.
		if ( ! empty( $config['lock_token'] )
			&& ! $this->lock->refresh( self::LOCK_NAME, (string) $config['lock_token'], self::LOCK_LEASE ) ) {
			$this->jobs->log( $job_id, __( 'Stopped: another update queue took over while this one was running.', 'dragon-safe-updates' ) );
			$this->jobs->update_if_claim( $job_id, array( 'status' => Job_Store::STATUS_FAILED ), $claim_token );
			self::clear_cancel_flag( $job_id );

			return new \WP_Error(
				'dragonsafeupdates_lock_lost',
				__( 'This queue lost its place to another update run, so nothing further was installed.', 'dragon-safe-updates' )
			);
		}

		$fs_ok = ( $this->wp_filesystem )( $fs_creds ?? false );

		if ( ! $fs_ok ) {
			return new \WP_Error(
				'dragonsafeupdates_fs_credentials',
				__( 'The filesystem could not be accessed with the credentials given.', 'dragon-safe-updates' )
			);
		}

		$package = is_array( $packages[ $index ] ?? null ) ? $packages[ $index ] : array();
		$type    = (string) ( $package['type'] ?? 'plugin' );
		$file    = (string) ( $package['file'] ?? '' );
		$slug    = (string) ( $package['slug'] ?? '' );

		if ( '' === $file ) {
			// Nothing to hand the upgrader: the job's own record is broken.
			return $this->finish( $job_id, $index, $total, false, $claim_token );
		}

		$factory  = $this->upgrader_factory ?? array( $this, 'default_upgrader_factory' );
		$upgrader = $factory( $type );

		$flag_filter = static function ( $options ) {
			$options               = (array) $options;
			$options['hook_extra'] = array_merge(
				(array) ( $options['hook_extra'] ?? array() ),
				array( 'dragonsafeupdates_queue' => true )
			);

			return $options;
		};

		add_filter( 'upgrader_package_options', $flag_filter );

		$since_ts = time() - 2;

		// The install is the one step that can outlast a claim lease, so the
		// lease clock is restarted immediately before it rather than being
		// spent on everything above - and this is the LAST moment this tick
		// can find out it has been superseded. A renewal that fails means
		// another worker already holds the claim, so installing now would be
		// two workers installing the same package, which is the whole thing
		// the claim exists to prevent. Nothing is written here: the cursor
		// and the status belong to whoever holds the claim.
		$still_claimed = $this->jobs->renew_claim( $job_id, $claim_token, self::CLAIM_LEASE );

		// The run lock's lease restarts here too, for the same reason: the
		// install is the step that can outlast it.
		if ( $still_claimed && ! empty( $config['lock_token'] ) ) {
			$this->lock->refresh( self::LOCK_NAME, (string) $config['lock_token'], self::LOCK_LEASE );
		}

		if ( ! $still_claimed ) {
			$named = 'theme' === $type
				? sprintf(
					/* translators: %s: theme slug. */
					__( 'Another worker took this queue over before the theme %s was installed, so this tick stopped.', 'dragon-safe-updates' ),
					$slug
				)
				: sprintf(
					/* translators: %s: plugin slug. */
					__( 'Another worker took this queue over before the plugin %s was installed, so this tick stopped.', 'dragon-safe-updates' ),
					$slug
				);

			$this->jobs->log( $job_id, $named );

			return new \WP_Error( 'dragonsafeupdates_claim_lost', $named );
		}

		try {
			$upgrader->bulk_upgrade( array( $file ) );
		} finally {
			remove_filter( 'upgrader_package_options', $flag_filter );
		}

		$row  = $this->updates->recent_for_package( $type, $slug, $since_ts );
		$skin = is_object( $upgrader ) && isset( $upgrader->skin ) ? $upgrader->skin : null;

		$result = array(
			'type'     => $type,
			'slug'     => $slug,
			'from'     => (string) ( $package['from'] ?? '' ),
			'to'       => (string) ( $package['to'] ?? '' ),
			'verdict'  => $row['verdict'] ?? null,
			'row_id'   => (int) ( $row['id'] ?? 0 ),
			'messages' => self::skin_messages( $skin ),
			'errors'   => self::skin_errors( $skin ),
		);

		$new_index = $index + 1;

		$this->jobs->log(
			$job_id,
			self::redact_urls(
				sprintf(
					'theme' === $type
						/* translators: 1: theme slug, 2: the update's verdict, e.g. "Rolled back". */
						? __( 'Theme %1$s: %2$s', 'dragon-safe-updates' )
						/* translators: 1: plugin slug, 2: the update's verdict, e.g. "Rolled back". */
						: __( 'Plugin %1$s: %2$s', 'dragon-safe-updates' ),
					$slug,
					null === $result['verdict'] ? __( 'unknown', 'dragon-safe-updates' ) : Admin::verdict_label( (string) $result['verdict'] )
				)
			)
		);

		// Re-check the cancel flag right before this write: a cancel() call
		// racing the bulk_upgrade() above must still be seen now, not missed
		// because this tick started before it landed.
		$cancel_requested = self::cancel_requested( $job_id );

		$config['index']     = $new_index;
		$config['results'][] = $result;

		$done   = ( $new_index >= $total ) || $cancel_requested;
		$status = ! $done ? Job_Store::STATUS_RUNNING : ( $cancel_requested ? Job_Store::STATUS_CANCELLED : Job_Store::STATUS_COMPLETE );

		// Conditional on THIS tick's claim, and checked. A write that did not
		// land means the cursor still points at the package just installed:
		// reporting progress would show the owner a step that was not
		// recorded, and letting the job stay runnable would install that
		// same package again on the next tick. The run lock is deliberately
		// NOT released - the site is still this queue's until someone has
		// looked at it.
		$saved = $this->jobs->update_if_claim(
			$job_id,
			array(
				'status'     => $status,
				'config'     => $config,
				'rows_done'  => $new_index,
				'rows_total' => $total,
			),
			$claim_token
		);

		if ( 1 !== (int) $saved ) {
			return $this->not_saved( $job_id, $type, $slug, $claim_token, false !== $saved );
		}

		if ( $done ) {
			self::clear_cancel_flag( $job_id );

			if ( ! empty( $config['lock_token'] ) ) {
				$this->lock->release( self::LOCK_NAME, (string) $config['lock_token'] );
			}
		}

		$job = $this->jobs->get( $job_id );

		/**
		 * Fires after each queue tick.
		 *
		 * Frozen seam.
		 *
		 * @since 1.0.0
		 *
		 * @param int        $job_id Job id.
		 * @param array      $result The package's result.
		 * @param array|null $job    The job row, decoded, after this tick's write.
		 */
		do_action( 'dragonsafeupdates_queue_tick', $job_id, $result, $job );

		return array(
			'done'   => $done,
			'index'  => $new_index,
			'total'  => $total,
			'result' => $result,
			'job'    => $job,
		);
	}

	/**
	 * Finish a job without running another package: either it was already
	 * complete (`$index >= $total`) or a `cancel()` flag was seen before this
	 * tick started one.
	 *
	 * @param int    $job_id      Job id.
	 * @param int    $index       Current index.
	 * @param int    $total       Total packages.
	 * @param bool   $cancelled   Whether a cancel flag was seen.
	 * @param string $claim_token This tick's own claim token.
	 * @return array{done:bool,index:int,total:int,result:?array,job:?array}|\WP_Error
	 */
	private function finish( int $job_id, int $index, int $total, bool $cancelled, string $claim_token ) {
		$status = $cancelled ? Job_Store::STATUS_CANCELLED : Job_Store::STATUS_COMPLETE;

		// Status only - cancel() never touches (and this never needs to
		// re-touch) the config blob itself. Checked, and conditional on this
		// tick's claim: a job reported as finished while the row still says
		// `running` stays runnable, and the run lock would be handed back
		// under a queue that is not actually done.
		$saved = $this->jobs->update_if_claim( $job_id, array( 'status' => $status ), $claim_token );

		if ( 1 !== (int) $saved ) {
			return $this->not_saved( $job_id, '', '', $claim_token, false !== $saved );
		}

		$job        = $this->jobs->get( $job_id );
		$lock_token = $job['config']['lock_token'] ?? null;

		if ( ! empty( $lock_token ) ) {
			$this->lock->release( self::LOCK_NAME, (string) $lock_token );
		}

		self::clear_cancel_flag( $job_id );

		return array(
			'done'   => true,
			'index'  => $index,
			'total'  => $total,
			'result' => null,
			'job'    => $job,
		);
	}

	/**
	 * The answer for a tick whose state write did not land.
	 *
	 * Two causes, one outcome. Either the database refused the write, or
	 * this tick's claim was taken over by another worker while it ran. In
	 * both cases nothing about this tick has been recorded, so no progress
	 * is reported, the run lock is kept, and the job is taken out of the
	 * runnable states so the package that was just installed is never
	 * installed a second time by the next tick.
	 *
	 * Marking the job failed is itself conditional on this tick's claim, so
	 * a superseded tick cannot fail a job the new holder is still running.
	 *
	 * @param int    $job_id      Job id.
	 * @param string $type        Package type, for the log line; '' when there is no package.
	 * @param string $slug        Package slug, for the log line; '' when there is no package.
	 * @param string $claim_token This tick's own claim token.
	 * @param bool   $superseded  Whether the write was refused by the claim rather than by the database.
	 * @return \WP_Error
	 */
	private function not_saved( int $job_id, string $type, string $slug, string $claim_token, bool $superseded ): \WP_Error {
		if ( '' === $slug ) {
			$named = __( 'This queue could not record that it had finished, so it stopped.', 'dragon-safe-updates' );
		} elseif ( 'theme' === $type ) {
			$named = sprintf(
				/* translators: %s: theme slug. */
				__( 'The result for the theme %s could not be saved, so this queue stopped.', 'dragon-safe-updates' ),
				$slug
			);
		} else {
			$named = sprintf(
				/* translators: %s: plugin slug. */
				__( 'The result for the plugin %s could not be saved, so this queue stopped.', 'dragon-safe-updates' ),
				$slug
			);
		}

		$this->jobs->log( $job_id, $named );

		if ( ! $superseded ) {
			// Only a database failure leaves the job wrongly runnable; a
			// superseded tick's job belongs to whoever holds the claim now.
			$this->jobs->update_if_claim( $job_id, array( 'status' => Job_Store::STATUS_FAILED ), $claim_token );
		}

		return new \WP_Error( 'dragonsafeupdates_job_not_saved', $named );
	}

	/**
	 * Ask a job to stop after its current package finishes.
	 *
	 * Never interrupts an install already in flight, and never races a
	 * tick's own write-back: this sets a transient flag ENTIRELY separate
	 * from `dsu_jobs.config` - a cancel that read-modified-wrote the config
	 * blob (as an earlier version of this did) could land between a tick
	 * reading its config and writing its own updated one back, and have its
	 * flag silently overwritten by that later write. `tick()` checks this
	 * flag at the start of every call, and again right before it writes its
	 * own result, so a cancel issued mid-`bulk_upgrade()` is still honoured
	 * on the very next tick rather than lost.
	 *
	 * @param int $job_id Job id.
	 */
	public function cancel( int $job_id ): void {
		$job = $this->jobs->get( $job_id );

		if ( null === $job || ! in_array( $job['status'], array( Job_Store::STATUS_PENDING, Job_Store::STATUS_RUNNING ), true ) ) {
			return;
		}

		set_transient( self::cancel_transient_key( $job_id ), true, self::CANCEL_TTL );
	}

	/**
	 * The transient `cancel()` sets and `tick()` reads.
	 *
	 * @param int $job_id Job id.
	 * @return string
	 */
	private static function cancel_transient_key( int $job_id ): string {
		return 'dragonsafeupdates_cancel_' . $job_id;
	}

	/**
	 * Whether `cancel()` has been called for a job.
	 *
	 * @param int $job_id Job id.
	 * @return bool
	 */
	private static function cancel_requested( int $job_id ): bool {
		return (bool) get_transient( self::cancel_transient_key( $job_id ) );
	}

	/**
	 * Clear a job's cancel flag once it can no longer matter (the job is
	 * finished one way or another), so the transient does not linger for its
	 * full TTL after it has already done its job.
	 *
	 * @param int $job_id Job id.
	 */
	private static function clear_cancel_flag( int $job_id ): void {
		delete_transient( self::cancel_transient_key( $job_id ) );
	}

	/**
	 * Build the job's package list from the requested keys, resolved
	 * entirely against the site's own update transients.
	 *
	 * A caller cannot queue an arbitrary slug: a requested key with no
	 * matching entry in `update_plugins`/`update_themes` is silently
	 * dropped, and every field the job runs on (`slug`, `from`, `to`) is
	 * read off the transient and the installed package, never off the
	 * request.
	 *
	 * A held version is dropped here too. WordPress still lists it (the
	 * update transients are never filtered - spec 1.8, amended 2026-09-21),
	 * so the queue has to ask `Versions::is_held()` itself rather than
	 * assume anything missing from `response` is already refused.
	 *
	 * @param array<int,array{type?:string,file?:string}> $requested Requested packages.
	 * @return array<int,array{type:string,file:string,slug:string,from:string,to:string}>
	 */
	private function build_packages( array $requested ): array {
		$transients = array(
			'plugin' => get_site_transient( 'update_plugins' ),
			'theme'  => get_site_transient( 'update_themes' ),
		);

		$packages = array();
		$seen     = array();

		foreach ( $requested as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$type = isset( $item['type'] ) && is_scalar( $item['type'] ) ? (string) $item['type'] : '';
			$file = isset( $item['file'] ) && is_scalar( $item['file'] ) ? (string) $item['file'] : '';

			if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $file || isset( $seen[ $type . ':' . $file ] ) ) {
				continue;
			}

			$seen[ $type . ':' . $file ] = true;

			$transient = $transients[ $type ];

			if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				continue;
			}

			if ( ! array_key_exists( $file, $transient->response ) ) {
				continue;
			}

			$meta = Package_Context::package_meta( $type, $file );
			$to   = Package_Context::offered_version( $meta );

			if ( null !== $this->versions && '' !== $to && $this->versions->is_held( $type, (string) $meta['slug'], $to ) ) {
				continue;
			}

			$packages[] = array(
				'type' => $type,
				'file' => $file,
				'slug' => $meta['slug'],
				'from' => Package_Context::installed_version( $meta ),
				'to'   => $to,
			);
		}

		return $packages;
	}

	/**
	 * The default upgrader factory: core's own `Plugin_Upgrader`/
	 * `Theme_Upgrader`, each with a fresh `WP_Ajax_Upgrader_Skin` - the same
	 * skin core's own AJAX plugin/theme update handlers use, so its lines
	 * read the way a native update's would.
	 *
	 * A queue tick also runs from WP-Cron and WP-CLI, outside wp-admin, so
	 * the two files are loaded exactly as core's own `wp_maybe_auto_update()`
	 * loads them before it constructs its upgrader: the admin API (the
	 * filesystem, plugin and theme functions the upgraders call) and the
	 * upgrader classes.
	 *
	 * @param string $type Package type.
	 * @return object
	 */
	private function default_upgrader_factory( string $type ) {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		return 'theme' === $type
			? new \Theme_Upgrader( new \WP_Ajax_Upgrader_Skin() )
			: new \Plugin_Upgrader( new \WP_Ajax_Upgrader_Skin() );
	}

	/**
	 * A skin's feedback lines, via core's `Automatic_Upgrader_Skin::get_upgrade_messages()`
	 * - `$messages` itself is `protected`, so it has to be read through this
	 * accessor, not the property directly.
	 *
	 * @param object|null $skin The upgrader's skin.
	 * @return array<int,string>
	 */
	private static function skin_messages( $skin ): array {
		if ( ! is_object( $skin ) || ! method_exists( $skin, 'get_upgrade_messages' ) ) {
			return array();
		}

		return array_values(
			array_map(
				static fn( $message ): string => self::redact_urls( (string) $message ),
				(array) $skin->get_upgrade_messages()
			)
		);
	}

	/**
	 * A skin's recorded errors.
	 *
	 * `WP_Ajax_Upgrader_Skin::get_errors()` ALWAYS returns a `WP_Error`
	 * object - its constructor creates one unconditionally - so
	 * `is_wp_error()` alone can never tell a real failure from a clean
	 * success; whether anything actually went wrong is
	 * `get_error_codes()` being non-empty. `get_error_messages( $code )`
	 * (plural) is used rather than `get_error_message( $code )` (singular,
	 * first match only) because a real `WP_Error` can hold more than one
	 * message per code - the singular form would silently collapse/drop
	 * every message after the first for a code that has several.
	 *
	 * @param object|null $skin The upgrader's skin.
	 * @return array<int,string>
	 */
	private static function skin_errors( $skin ): array {
		if ( ! is_object( $skin ) || ! method_exists( $skin, 'get_errors' ) ) {
			return array();
		}

		$errors = $skin->get_errors();

		if ( ! is_wp_error( $errors ) ) {
			return array();
		}

		$messages = array();

		foreach ( $errors->get_error_codes() as $code ) {
			foreach ( $errors->get_error_messages( $code ) as $message ) {
				$messages[] = self::redact_urls( (string) $message );
			}
		}

		return $messages;
	}

	/**
	 * Redact the query string off any URL in a line of text.
	 *
	 * Core's own "Downloading update from <package URL>…" feedback line
	 * carries the package URL verbatim, and a commercial plugin/theme's
	 * update package URL often embeds a licence key or token as a query
	 * parameter - which this plugin then stores (`dsu_jobs.config`) and
	 * returns over AJAX (`Ajax::handle_tick()` et al.). The host and path
	 * are kept (useful for diagnosing a failed download); only the query
	 * string is replaced.
	 *
	 * @param string $text Text to redact.
	 * @return string
	 */
	private static function redact_urls( string $text ): string {
		return Redactor::redact_urls( $text );
	}
}
