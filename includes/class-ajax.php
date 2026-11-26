<?php
/**
 * AJAX handlers for the safe-update queue and its supporting screens.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Ajax class.
 *
 * Every handler is logged-in only and checks the request method, the nonce
 * and `update_plugins` before it reads a single field, then `update_themes`
 * as well whenever a theme is involved. The queue routes
 * (`tick`/`cancel`/`job_log`) derive that from the job's own packages
 * (`guard_job()`). Every method that reads the request makes its own nonce
 * and capability check first.
 */
class Ajax {

	/**
	 * Nonce action shared by the admin screen and these handlers.
	 */
	public const NONCE = 'dragonsafeupdates_nonce';

	/**
	 * Queue handler.
	 *
	 * @var Queue_Handler
	 */
	private Queue_Handler $queue;

	/**
	 * Job store.
	 *
	 * @var Job_Store
	 */
	private Job_Store $jobs;

	/**
	 * Update row store.
	 *
	 * @var Updates_Store
	 */
	private Updates_Store $updates;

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
	 * Constructor.
	 *
	 * @param Queue_Handler $queue    Queue handler.
	 * @param Job_Store     $jobs     Job store.
	 * @param Updates_Store $updates  Update row store.
	 * @param Settings      $settings Settings accessor.
	 * @param Storage       $storage  Storage accessor.
	 */
	public function __construct( Queue_Handler $queue, Job_Store $jobs, Updates_Store $updates, Settings $settings, Storage $storage ) {
		$this->queue    = $queue;
		$this->jobs     = $jobs;
		$this->updates  = $updates;
		$this->settings = $settings;
		$this->storage  = $storage;
	}

	/**
	 * Register handlers.
	 */
	public function init_hooks(): void {
		add_action( 'wp_ajax_dragonsafeupdates_start_queue', array( $this, 'handle_start_queue' ) );
		add_action( 'wp_ajax_dragonsafeupdates_tick', array( $this, 'handle_tick' ) );
		add_action( 'wp_ajax_dragonsafeupdates_cancel', array( $this, 'handle_cancel' ) );
		add_action( 'wp_ajax_dragonsafeupdates_job_log', array( $this, 'handle_job_log' ) );
		add_action( 'wp_ajax_dragonsafeupdates_verdict', array( $this, 'handle_verdict' ) );
		add_action( 'wp_ajax_dragonsafeupdates_preview_risk', array( $this, 'handle_preview_risk' ) );
		add_action( 'wp_ajax_dragonsafeupdates_run_probes', array( $this, 'handle_run_probes' ) );
		add_action( 'wp_ajax_dragonsafeupdates_retest', array( $this, 'handle_retest' ) );
		add_action( 'wp_ajax_dragonsafeupdates_dismiss_notice', array( $this, 'handle_dismiss_notice' ) );
	}

	/**
	 * Reject anything but a POST request.
	 */
	private function require_post(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request method.', 'dragon-safe-updates' ) ), 405 );
		}
	}

	/**
	 * End the request with a 403.
	 */
	private function deny(): void {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dragon-safe-updates' ) ), 403 );
	}

	/**
	 * Refuse the request unless the user holds every capability listed.
	 *
	 * @param array<int,string> $capabilities Capabilities required.
	 */
	private function require_caps( array $capabilities ): void {
		foreach ( $capabilities as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				$this->deny();
			}
		}
	}

	/**
	 * Method, nonce and `update_plugins`, plus `update_themes` for a theme.
	 *
	 * @param string $extra_cap_type When `'theme'`, also requires `update_themes`.
	 */
	private function guard( string $extra_cap_type = '' ): void {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->require_caps( 'theme' === $extra_cap_type ? array( 'update_plugins', 'update_themes' ) : array( 'update_plugins' ) );
	}

	/**
	 * Method and nonce, then the capabilities the job's own packages need.
	 * Checking only `update_plugins` would let someone who may update
	 * plugins but not themes drive a theme job's installs.
	 *
	 * @return int The posted job id (0 when none was given).
	 */
	private function guard_job(): int {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		$job_id = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;
		$job    = $job_id > 0 ? $this->jobs->get( $job_id ) : null;

		$this->require_caps( self::job_capabilities( is_array( $job ) ? $job : array() ) );

		return $job_id;
	}

	/**
	 * The capabilities a job's own packages require. PURE.
	 *
	 * `update_plugins` is always required - it is what gates this plugin's
	 * screens and every queue route - and a job containing a theme requires
	 * `update_themes` as well. A job whose packages cannot be read requires
	 * both: an unreadable package list is not a reason to ask for less.
	 *
	 * @param array<string,mixed> $job A `Job_Store::get()` row, or an empty array when there is none.
	 * @return array<int,string>
	 */
	public static function job_capabilities( array $job ): array {
		$packages = $job['config']['packages'] ?? null;

		if ( ! is_array( $packages ) || array() === $packages ) {
			return array( 'update_plugins', 'update_themes' );
		}

		$capabilities = array( 'update_plugins' );

		foreach ( $packages as $package ) {
			if ( is_array( $package ) && 'theme' === ( $package['type'] ?? '' ) ) {
				$capabilities[] = 'update_themes';

				break;
			}
		}

		return $capabilities;
	}

	/**
	 * Start a safe-update queue.
	 */
	public function handle_start_queue(): void {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		$raw_packages = isset( $_POST['packages'] ) && is_array( $_POST['packages'] ) ? map_deep( wp_unslash( $_POST['packages'] ), 'sanitize_text_field' ) : array();

		$requested = array();
		$has_theme = false;

		foreach ( (array) $raw_packages as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$type = isset( $item['type'] ) && is_scalar( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : '';
			$file = isset( $item['file'] ) && is_scalar( $item['file'] ) ? sanitize_text_field( (string) $item['file'] ) : '';

			if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $file ) {
				continue;
			}

			if ( 'theme' === $type ) {
				$has_theme = true;
			}

			// Only `type`/`file` are kept - Queue_Handler::start() rebuilds
			// slug/from/to itself from the site's own update transients, so
			// anything else the caller sent here is simply never read.
			$requested[] = array(
				'type' => $type,
				'file' => $file,
			);
		}

		if ( $has_theme && ! current_user_can( 'update_themes' ) ) {
			$this->deny();
		}

		if ( array() === $requested ) {
			wp_send_json_error( array( 'message' => __( 'No packages were given.', 'dragon-safe-updates' ) ), 400 );
		}

		$result = $this->queue->start( $requested, get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'job_id' => $result,
				'job'    => self::job_summary( $this->jobs->get( $result ) ),
			)
		);
	}

	/**
	 * Advance a queue by one package.
	 */
	public function handle_tick(): void {
		$job_id = $this->guard_job();

		if ( 0 === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'No job was given.', 'dragon-safe-updates' ) ), 400 );
		}

		$outcome = $this->queue->tick( $job_id, $this->filesystem_credentials() );

		if ( is_wp_error( $outcome ) ) {
			wp_send_json_error(
				array(
					'message' => $outcome->get_error_message(),
					'code'    => $outcome->get_error_code(),
				),
				400
			);
		}

		wp_send_json_success(
			array(
				'done'   => (bool) $outcome['done'],
				'job'    => self::job_summary( $outcome['job'] ),
				'result' => $outcome['result'],
			)
		);
	}

	/**
	 * A job's response-safe fields only: `id`, `status`, `index`, `total`,
	 * `rows_done`, `rows_total`, `message`. The full job row's `config`
	 * carries `lock_token` (the run lock's own secret), `user_id`, the full
	 * package list, and whatever a `dragonsafeupdates_queue_config` filter
	 * added - none of which a caller needs back, and the lock token must
	 * never be echoed to any requester.
	 *
	 * @param array<string,mixed>|null $job Job row, as `Job_Store::get()` returns it.
	 * @return array<string,mixed>
	 */
	private static function job_summary( ?array $job ): array {
		if ( null === $job ) {
			return array();
		}

		$rows_done  = (int) ( $job['rows_done'] ?? 0 );
		$rows_total = (int) ( $job['rows_total'] ?? 0 );

		return array(
			'id'         => (int) ( $job['id'] ?? 0 ),
			'status'     => (string) ( $job['status'] ?? '' ),
			'index'      => $rows_done,
			'total'      => $rows_total,
			'rows_done'  => $rows_done,
			'rows_total' => $rows_total,
			'message'    => $job['message'] ?? null,
		);
	}

	/**
	 * Read the filesystem credentials posted with this one tick, if any.
	 *
	 * These are passed straight to `WP_Filesystem()` by `Queue_Handler::tick()`
	 * and never stored, logged or written to the job config - only the
	 * `direct` filesystem method needs none of this, and every non-`direct`
	 * host requires them on every request, so there is nowhere safe to keep
	 * them between ticks even if it were convenient to.
	 *
	 * The nonce and the capability are checked here as well as by the
	 * handler, before any field is read. The password is opaque, so it only
	 * loses its control characters (`FILTER_FLAG_STRIP_LOW`);
	 * `sanitize_text_field()` would strip `%XX` sequences and repeated spaces
	 * a real one can hold. The key fields are file paths on the server, as in
	 * core's own credentials form.
	 *
	 * @return array<string,string>|null
	 */
	private function filesystem_credentials(): ?array {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		if ( ! isset( $_POST['fs_hostname'] ) && ! isset( $_POST['fs_username'] ) && ! isset( $_POST['fs_password'] ) ) {
			return null;
		}

		return array(
			'hostname'        => isset( $_POST['fs_hostname'] ) ? sanitize_text_field( wp_unslash( $_POST['fs_hostname'] ) ) : '',
			'username'        => isset( $_POST['fs_username'] ) ? sanitize_text_field( wp_unslash( $_POST['fs_username'] ) ) : '',
			'password'        => isset( $_POST['fs_password'] ) ? (string) filter_var( wp_unslash( $_POST['fs_password'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) : '',
			'public_key'      => isset( $_POST['fs_public_key'] ) ? sanitize_text_field( wp_unslash( $_POST['fs_public_key'] ) ) : '',
			'private_key'     => isset( $_POST['fs_private_key'] ) ? sanitize_text_field( wp_unslash( $_POST['fs_private_key'] ) ) : '',
			'connection_type' => isset( $_POST['fs_connection_type'] ) ? sanitize_key( wp_unslash( $_POST['fs_connection_type'] ) ) : 'ftpext',
		);
	}

	/**
	 * Cancel a running queue after its current package finishes.
	 */
	public function handle_cancel(): void {
		$job_id = $this->guard_job();

		if ( 0 === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'No job was given.', 'dragon-safe-updates' ) ), 400 );
		}

		$this->queue->cancel( $job_id );

		wp_send_json_success(
			array(
				'message' => __( 'Cancelling after the current package finishes.', 'dragon-safe-updates' ),
				'job'     => self::job_summary( $this->jobs->get( $job_id ) ),
			)
		);
	}

	/**
	 * Return a job's log lines.
	 */
	public function handle_job_log(): void {
		$job_id = $this->guard_job();

		// Job 0 is where the engine files its own errors. That is not a
		// queue's log, and this route does not serve it.
		if ( 0 === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'No job was given.', 'dragon-safe-updates' ) ), 400 );
		}

		wp_send_json_success(
			array(
				'lines' => $this->jobs->get_log( $job_id ),
				'job'   => self::job_summary( $this->jobs->get( $job_id ) ),
			)
		);
	}

	/**
	 * Return the cached per-package verdict the Plugins/Themes screen badge reads.
	 */
	public function handle_verdict(): void {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';

		if ( 'theme' === $type && ! current_user_can( 'update_themes' ) ) {
			$this->deny();
		}

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $slug ) {
			wp_send_json_error( array( 'message' => __( 'Invalid package.', 'dragon-safe-updates' ) ), 400 );
		}

		$verdict = get_transient( Upgrader_Hooks::verdict_transient_key( $type, $slug ) );

		wp_send_json_success( array( 'verdict' => false !== $verdict ? $verdict : null ) );
	}

	/**
	 * Preview a package's change-risk report before installing it.
	 *
	 * Downloads ONLY the `package` URL found on the site's OWN
	 * `update_plugins`/`update_themes` transient for the requested
	 * type/file - never a URL taken from the request - to core's own temp
	 * file, reads the ZIP in memory (`Risk_Scanner::for_zip()`), and always
	 * deletes the temp file before returning. Nothing is unpacked.
	 */
	public function handle_preview_risk(): void {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$file = isset( $_POST['file'] ) ? sanitize_text_field( wp_unslash( $_POST['file'] ) ) : '';

		if ( 'theme' === $type && ! current_user_can( 'update_themes' ) ) {
			$this->deny();
		}

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $file ) {
			wp_send_json_error( array( 'message' => __( 'Invalid package.', 'dragon-safe-updates' ) ), 400 );
		}

		$entry = self::transient_entry( $type, $file );

		if ( null === $entry || '' === $entry['new_version'] ) {
			wp_send_json_error( array( 'message' => __( 'No update is available for that package.', 'dragon-safe-updates' ) ), 400 );
		}

		$meta    = Package_Context::package_meta( $type, $file );
		$slug    = $meta['slug'];
		$version = $entry['new_version'];

		// Per type, and hashed: a plugin and a theme can share a slug and a
		// version, and a transient name has a length limit a long slug
		// would run past.
		$cache_key = 'dragonsafeupdates_risk_' . $type . '_' . md5( $slug . '|' . $version );

		$cached = get_transient( $cache_key );

		if ( false !== $cached ) {
			wp_send_json_success( $cached );
		}

		if ( '' === $entry['package'] ) {
			wp_send_json_error( array( 'message' => __( 'That package has no downloadable file.', 'dragon-safe-updates' ) ), 400 );
		}

		// Checked before the download: without ZIP support the package
		// could only be read by unpacking it, which this never does.
		if ( ! class_exists( '\ZipArchive' ) ) {
			wp_send_json_error( array( 'message' => Risk_Scanner::zip_unavailable()->get_error_message() ), 500 );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp_file = download_url( $entry['package'] );

		if ( is_wp_error( $tmp_file ) ) {
			// The package URL of a premium plugin carries its licence key.
			wp_send_json_error( array( 'message' => Redactor::storage_paths( Redactor::redact_urls( (string) $tmp_file->get_error_message() ) ) ), 502 );
		}

		try {
			$risk = Risk_Scanner::for_zip( Rollback::package_dir( $type, $slug ), $tmp_file );
		} finally {
			wp_delete_file( $tmp_file );
		}

		if ( is_wp_error( $risk ) ) {
			wp_send_json_error( array( 'message' => $risk->get_error_message() ), 500 );
		}

		set_transient( $cache_key, $risk, DAY_IN_SECONDS );

		wp_send_json_success( $risk );
	}

	/**
	 * A transient's `new_version`/`package` for one package, from whichever
	 * shape core uses (an object for plugins, an array for themes).
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $file Plugin file or theme stylesheet.
	 * @return array{new_version:string,package:string}|null
	 */
	private static function transient_entry( string $type, string $file ): ?array {
		$transient = get_site_transient( 'theme' === $type ? 'update_themes' : 'update_plugins' );

		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			return null;
		}

		$entry = $transient->response[ $file ] ?? null;

		if ( is_object( $entry ) ) {
			return array(
				'new_version' => (string) ( $entry->new_version ?? '' ),
				'package'     => (string) ( $entry->package ?? '' ),
			);
		}

		if ( is_array( $entry ) ) {
			return array(
				'new_version' => (string) ( $entry['new_version'] ?? '' ),
				'package'     => (string) ( $entry['package'] ?? '' ),
			);
		}

		return null;
	}

	/**
	 * Probe the site now and save the result as the baseline the engine falls
	 * back to when its own in-run baseline is unusable.
	 *
	 * The set is stored through `Baseline::remember()`, the one place that
	 * rule lives, so this and the engine agree on what is worth keeping: any
	 * conclusive reading, INCLUDING one with a failing target. A site whose
	 * steady state includes a 404 can only be exonerated later ("already
	 * broken before the update") if that reading was written down, and the
	 * stored fingerprint is what stops it being trusted once the site has
	 * changed shape underneath it.
	 */
	public function handle_run_probes(): void {
		$this->guard();

		$targets = Probe_Targets::resolve( $this->settings );
		$results = Prober::run( $targets );

		// What was actually STORED, not what was merely worth storing: the
		// screen says "baseline saved", and it used to say it whether or not
		// the option had taken the write.
		$saved = Baseline::remember( $results, $targets );

		wp_send_json_success(
			array(
				'results' => $results,
				'saved'   => $saved,
			)
		);
	}

	/**
	 * Re-probe now for one update row and append the result to its `probes`
	 * JSON under a `retest` key.
	 */
	public function handle_retest(): void {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;

		$row = $this->updates->get( $id );

		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'That update record no longer exists.', 'dragon-safe-updates' ) ), 404 );
		}

		$targets = Probe_Targets::resolve( $this->settings );
		$results = Prober::run(
			$targets,
			array( 'baseline' => is_array( $row['baseline'] ?? null ) ? $row['baseline'] : null )
		);

		$probes             = is_array( $row['probes'] ?? null ) ? $row['probes'] : array();
		$probes['retest'][] = array(
			'at'      => time(),
			'results' => $results,
		);

		if ( ! $this->updates->update( $id, array( 'probes' => $probes ) ) ) {
			// The probe ran, but the row did not take it. Reporting success
			// would put a retest in front of the operator that History will
			// not have when they go looking for it.
			wp_send_json_error(
				array(
					'message' => __( 'The site was probed, but the result could not be saved to this update record.', 'dragon-safe-updates' ),
					'results' => $results,
				),
				500
			);
		}

		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Dismiss an admin notice for the current user.
	 */
	public function handle_dismiss_notice(): void {
		$this->require_post();
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			$this->deny();
		}

		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';

		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'No notice was given.', 'dragon-safe-updates' ) ), 400 );
		}

		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, 'dragonsafeupdates_dismissed', true );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();

		$dismissed[] = $key;

		update_user_meta( $user_id, 'dragonsafeupdates_dismissed', array_values( array_unique( $dismissed ) ) );

		wp_send_json_success( array( 'message' => __( 'Dismissed.', 'dragon-safe-updates' ) ) );
	}
}
