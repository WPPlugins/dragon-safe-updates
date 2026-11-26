<?php
/**
 * Site Health tests reporting how much protection this site actually gets.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Five direct tests on Tools > Site Health: the overall protection level
 * (1.11), snapshot storage over its cap, unresolved rollback failures,
 * paused packages that still have a snapshot to restore, and a stale
 * mu-loader stamp.
 *
 * Collaborators (`Updates_Store`, `Snapshot_Store`, `Watch`, `Settings`) are
 * constructor-injected so a test can pass fakes; `Preflight` and
 * `Mu_Manager` are called as the static utilities they are.
 */
class Site_Health {

	const TEST_PROTECTION_LEVEL     = 'dragonsafeupdates_protection_level';
	const TEST_STORAGE_CAP          = 'dragonsafeupdates_storage_cap';
	const TEST_UNRESOLVED_FAILURES  = 'dragonsafeupdates_unresolved_failures';
	const TEST_PAUSED_WITH_SNAPSHOT = 'dragonsafeupdates_paused_with_snapshot';
	const TEST_MU_STALE             = 'dragonsafeupdates_mu_stale';
	const TEST_CORE_SCAN            = 'dragonsafeupdates_core_scan';
	const TEST_STORAGE_GUARDED      = 'dragonsafeupdates_storage_guarded';
	const TEST_INSTALL              = 'dragonsafeupdates_install';

	/**
	 * Settings accessor.
	 *
	 * @var Settings
	 */
	private Settings $settings;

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
	 * Watch window: paused-package detection.
	 *
	 * @var Watch
	 */
	private Watch $watch;

	/**
	 * Loopback GET, injectable so the storage test needs no network.
	 *
	 * @var callable
	 */
	private $fetch;

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings  Settings accessor.
	 * @param Updates_Store  $updates   Update row store.
	 * @param Snapshot_Store $snapshots Snapshot row store.
	 * @param Watch          $watch     Watch window.
	 * @param callable|null  $fetch     `fn( string $url ): array{code:int,body:string}`; overrides the loopback GET.
	 */
	public function __construct( Settings $settings, Updates_Store $updates, Snapshot_Store $snapshots, Watch $watch, ?callable $fetch = null ) {
		$this->settings  = $settings;
		$this->updates   = $updates;
		$this->snapshots = $snapshots;
		$this->watch     = $watch;
		$this->fetch     = $fetch ?? array( __CLASS__, 'loopback_get' );
	}

	/**
	 * Fetch one of this site's own URLs.
	 *
	 * @param string $url URL under the uploads base.
	 * @return array{code:int,body:string} Code 0 when the request itself failed.
	 */
	public static function loopback_get( string $url ): array {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 3,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'code' => 0,
				'body' => '',
			);
		}

		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => substr( (string) wp_remote_retrieve_body( $response ), 0, 4096 ),
		);
	}

	/**
	 * Register this plugin's direct tests.
	 *
	 * @param array<string,mixed> $tests Site Health tests, as core assembles them.
	 * @return array<string,mixed>
	 */
	public function register( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct'][ self::TEST_PROTECTION_LEVEL ] = array(
			'label' => __( 'Safe Updates protection level', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_protection_level' ),
		);

		$tests['direct'][ self::TEST_STORAGE_CAP ] = array(
			'label' => __( 'Safe Updates snapshot storage', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_storage_cap' ),
		);

		$tests['direct'][ self::TEST_UNRESOLVED_FAILURES ] = array(
			'label' => __( 'Safe Updates unresolved rollbacks', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_unresolved_failures' ),
		);

		$tests['direct'][ self::TEST_PAUSED_WITH_SNAPSHOT ] = array(
			'label' => __( 'Safe Updates paused packages', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_paused_with_snapshot' ),
		);

		$tests['direct'][ self::TEST_MU_STALE ] = array(
			'label' => __( 'Safe Updates mu-loader', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_mu_stale' ),
		);

		$tests['direct'][ self::TEST_INSTALL ] = array(
			'label' => __( 'Safe Updates tables and schedule', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_install' ),
		);

		$tests['direct'][ self::TEST_STORAGE_GUARDED ] = array(
			'label' => __( 'Safe Updates snapshot encryption', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_storage_guarded' ),
		);

		$tests['direct'][ self::TEST_CORE_SCAN ] = array(
			'label' => __( 'Safe Updates WordPress core scan', 'dragon-safe-updates' ),
			'test'  => array( $this, 'test_core_scan' ),
		);

		return $tests;
	}

	/**
	 * Overall protection level: full, files-only or monitoring-only.
	 *
	 * @return array<string,mixed>
	 */
	public function test_protection_level(): array {
		$r       = Preflight::quick();
		$level   = Preflight::level( $r );
		$reasons = Preflight::reasons( $r );

		if ( 'full' === $level ) {
			return $this->result(
				self::TEST_PROTECTION_LEVEL,
				'good',
				__( 'Safe Updates protection level: Full', 'dragon-safe-updates' ),
				__( 'Loopback probing, snapshots and auto-rollback are all available on this site.', 'dragon-safe-updates' )
			);
		}

		if ( 'unchecked' === $level ) {
			return $this->result(
				self::TEST_PROTECTION_LEVEL,
				'recommended',
				__( 'Safe Updates protection level: Not checked yet', 'dragon-safe-updates' ),
				$this->describe(
					__( 'Safe Updates has not yet tested whether this site can reach itself over a loopback request, which probe-tested auto-rollback depends on. Open Dashboard > Safe Updates once, or wait for the daily check.', 'dragon-safe-updates' ),
					$reasons
				)
			);
		}

		if ( 'monitoring_only' === $level ) {
			return $this->result(
				self::TEST_PROTECTION_LEVEL,
				'critical',
				__( 'Safe Updates protection level: Monitoring only', 'dragon-safe-updates' ),
				$this->describe(
					__( 'File modifications are disallowed or snapshot storage is not writable, so Safe Updates can only watch for fatal errors after an update - it cannot snapshot or roll one back.', 'dragon-safe-updates' ),
					$reasons
				)
			);
		}

		return $this->result(
			self::TEST_PROTECTION_LEVEL,
			'recommended',
			__( 'Safe Updates protection level: Files only', 'dragon-safe-updates' ),
			$this->describe(
				__( 'Snapshots and manual rollback are available, but probe-tested auto-rollback is not, because this site could not confirm a working loopback request.', 'dragon-safe-updates' ),
				$reasons
			)
		);
	}

	/**
	 * Snapshot storage usage against the configured cap.
	 *
	 * @return array<string,mixed>
	 */
	public function test_storage_cap(): array {
		$bytes     = $this->snapshots->storage_bytes();
		$cap_bytes = (int) $this->settings->get( 'storage_cap_mb' ) * 1024 * 1024;

		if ( $bytes <= $cap_bytes ) {
			return $this->result(
				self::TEST_STORAGE_CAP,
				'good',
				__( 'Safe Updates snapshot storage is within its cap', 'dragon-safe-updates' ),
				__( 'Snapshot storage use is at or below the configured cap.', 'dragon-safe-updates' )
			);
		}

		return $this->result(
			self::TEST_STORAGE_CAP,
			'recommended',
			__( 'Safe Updates snapshot storage is over its cap', 'dragon-safe-updates' ),
			sprintf(
				/* translators: 1: bytes currently used, 2: configured cap in bytes. */
				__( 'Snapshot storage is using %1$s bytes, over the configured cap of %2$s bytes. Old snapshots are pruned on the next daily run, or you can raise the cap or prune manually.', 'dragon-safe-updates' ),
				number_format_i18n( $bytes ),
				number_format_i18n( $cap_bytes )
			)
		);
	}

	/**
	 * Unresolved `rollback_failed` rows, naming the affected packages.
	 *
	 * @return array<string,mixed>
	 */
	public function test_unresolved_failures(): array {
		$failures = $this->updates->unresolved_failures();

		if ( array() === $failures ) {
			return $this->result(
				self::TEST_UNRESOLVED_FAILURES,
				'good',
				__( 'Safe Updates has no unresolved rollback failures', 'dragon-safe-updates' ),
				__( 'No update needs attention from a failed rollback.', 'dragon-safe-updates' )
			);
		}

		return $this->result(
			self::TEST_UNRESOLVED_FAILURES,
			'critical',
			__( 'Safe Updates has unresolved rollback failures', 'dragon-safe-updates' ),
			sprintf(
				/* translators: %s: list of affected packages. */
				__( 'These packages could not be fully rolled back after a failed update and need attention: %s.', 'dragon-safe-updates' ),
				implode( wp_get_list_item_separator(), $this->package_names( $failures ) )
			)
		);
	}

	/**
	 * Whether the plugin's own tables and daily job are in place.
	 *
	 * Activation can half-fail without a word: `dbDelta()` does not report a
	 * refused CREATE, and `wp_schedule_event()` can return false. Without the
	 * tables no update is recorded and no snapshot is remembered; without the
	 * daily job nothing is pruned.
	 *
	 * @return array<string,mixed>
	 */
	public function test_install(): array {
		global $wpdb;

		$missing = is_object( $wpdb ) ? Installer::missing_tables( $wpdb ) : array();

		if ( array() !== $missing ) {
			return $this->result(
				self::TEST_INSTALL,
				'critical',
				__( 'Safe Updates is missing database tables', 'dragon-safe-updates' ),
				sprintf(
					/* translators: %s: list of table names. */
					__( 'These tables do not exist, so updates are not being recorded or protected: %s. Deactivate and reactivate Dragon Safe Updates to create them; if they are still missing, the database user may lack the CREATE privilege.', 'dragon-safe-updates' ),
					implode( wp_get_list_item_separator(), $missing )
				)
			);
		}

		if ( ! wp_next_scheduled( Installer::DAILY_HOOK ) ) {
			return $this->result(
				self::TEST_INSTALL,
				'recommended',
				__( 'Safe Updates daily maintenance is not scheduled', 'dragon-safe-updates' ),
				__( 'The daily job that prunes old snapshots and history is not scheduled, so storage will keep growing. Deactivate and reactivate Dragon Safe Updates to schedule it.', 'dragon-safe-updates' )
			);
		}

		return $this->result(
			self::TEST_INSTALL,
			'good',
			__( 'Safe Updates tables and daily maintenance are in place', 'dragon-safe-updates' ),
			__( 'Every table Safe Updates needs exists, and its daily maintenance job is scheduled.', 'dragon-safe-updates' )
		);
	}

	/**
	 * Whether snapshots are protected at rest.
	 *
	 * Every snapshot file is encrypted (`Sealed_File`), and a snapshot is
	 * never taken when it cannot be, so the first question is whether this
	 * server can encrypt: the PHP sodium extension, a readable key, and a
	 * private temporary folder outside the WordPress directories. A failure
	 * there is critical, because no update is protected until it is fixed.
	 *
	 * The store then sits either outside the web root
	 * (`DRAGONSAFEUPDATES_STORAGE_DIR`) or under
	 * `uploads/dragon-safe-updates/` behind a random directory name, an
	 * `index.php` and an `.htaccess`. nginx ignores `.htaccess`, so for an
	 * uploads store this asks the web server rather than trusting the files:
	 * it fetches the directory and a throwaway canary file written for the
	 * purpose. Either being served is worth fixing, but it is not critical:
	 * whatever the web server hands out is ciphertext.
	 *
	 * @return array<string,mixed>
	 */
	public function test_storage_guarded(): array {
		$problem = Snapshot::encryption_problem();

		if ( null !== $problem ) {
			return $this->result(
				self::TEST_STORAGE_GUARDED,
				'critical',
				__( 'Safe Updates cannot encrypt snapshots, so it takes none', 'dragon-safe-updates' ),
				$problem
			);
		}

		$custom_problem = Storage::custom_root_problem();
		$custom         = Storage::custom_root();

		if ( null !== $custom ) {
			// The constant's own folder: it exists (custom_root_problem()
			// checked), while the store inside it may not have been made yet.
			if ( ! Storage::is_inside_wordpress( (string) constant( Storage::ROOT_CONSTANT ) ) ) {
				return $this->result(
					self::TEST_STORAGE_GUARDED,
					'good',
					__( 'Safe Updates snapshots are encrypted and kept outside the web root', 'dragon-safe-updates' ),
					__( 'Every snapshot file is encrypted, and the store is in the folder set by DRAGONSAFEUPDATES_STORAGE_DIR, outside the WordPress directories.', 'dragon-safe-updates' )
				);
			}

			return $this->result(
				self::TEST_STORAGE_GUARDED,
				'recommended',
				__( 'Safe Updates snapshot storage is inside the WordPress directories', 'dragon-safe-updates' ),
				__( 'Every snapshot file is encrypted, so a copy fetched from the web server cannot be read. DRAGONSAFEUPDATES_STORAGE_DIR points inside the WordPress directories, though, where the web server may serve it. Point it at a folder outside the web root.', 'dragon-safe-updates' )
			);
		}

		$note = '';

		if ( 'unset' !== $custom_problem ) {
			$reasons = array(
				'not_absolute' => __( 'is not an absolute path', 'dragon-safe-updates' ),
				'missing'      => __( 'names a folder that does not exist', 'dragon-safe-updates' ),
				'not_writable' => __( 'names a folder this site cannot write to', 'dragon-safe-updates' ),
			);

			$note = ' ' . sprintf(
				/* translators: %s: why the setting cannot be used, such as "is not an absolute path". */
				__( 'DRAGONSAFEUPDATES_STORAGE_DIR %s, so snapshots are kept under uploads instead.', 'dragon-safe-updates' ),
				$reasons[ (string) $custom_problem ] ?? $reasons['missing']
			);
		}

		$storage = new Storage();
		$dir     = $storage->directory();
		$name    = basename( rtrim( $dir, '/' ) );
		$uploads = wp_upload_dir();
		$url     = trailingslashit( (string) ( $uploads['baseurl'] ?? '' ) ) . Storage::UPLOADS_DIR . '/' . $name . '/';

		// Only this site is ever asked. With uploads served from another
		// host (a CDN, offloaded media) the request would hand the store's
		// random directory name to that host, and the answer would say
		// nothing about this server anyway.
		if ( ! self::is_own_host( $url ) ) {
			return $this->result(
				self::TEST_STORAGE_GUARDED,
				'recommended',
				__( 'Safe Updates could not check its snapshot storage over the web', 'dragon-safe-updates' ),
				__( 'Every snapshot file is encrypted. This site serves its uploads from another host, so Safe Updates did not request its snapshot store there. For defence in depth, deny access to uploads/dragon-safe-updates on the web server that holds wp-content/uploads, or set DRAGONSAFEUPDATES_STORAGE_DIR to a folder outside the web root.', 'dragon-safe-updates' ) . $note
			);
		}

		$token  = wp_generate_password( 24, false, false );
		$canary = 'canary-' . wp_generate_password( 12, false, false ) . '.json';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- A throwaway random marker in this plugin's own directory, removed below; an unwritable store is reported by the storage test, not as a warning here.
		$written = false !== @file_put_contents( $dir . $canary, '{"dragonsafeupdates":"' . $token . '"}' );

		try {
			$listing = (array) ( $this->fetch )( $url );
			$file    = $written ? (array) ( $this->fetch )( $url . $canary ) : array();
		} finally {
			if ( $written ) {
				wp_delete_file( $dir . $canary );
			}
		}

		// A listing of THIS directory names it (or the canary just written
		// into it). The words "Index of" alone are any page that has them.
		$body   = (string) ( $listing['body'] ?? '' );
		$listed = 200 === (int) ( $listing['code'] ?? 0 )
			&& 1 === preg_match( '/Index of|Directory listing|Parent Directory/i', $body )
			&& ( str_contains( $body, $name ) || str_contains( $body, $canary ) );
		$served = 200 === (int) ( $file['code'] ?? 0 ) && str_contains( (string) ( $file['body'] ?? '' ), $token );

		if ( $listed || $served || ! $storage->is_guarded( $dir ) ) {
			return $this->result(
				self::TEST_STORAGE_GUARDED,
				'recommended',
				$listed
					? __( 'Safe Updates snapshot storage is listed by the web server', 'dragon-safe-updates' )
					: __( 'Safe Updates snapshot files can be fetched over the web', 'dragon-safe-updates' ),
				__( 'Every snapshot file is encrypted with a key kept in the database, so a copy fetched from the web server cannot be read. For defence in depth, stop the web server serving the store: Apache honours the .htaccess Safe Updates writes, while nginx and some other servers ignore it and need a rule denying access to uploads/dragon-safe-updates. Or set DRAGONSAFEUPDATES_STORAGE_DIR in wp-config.php to a folder outside the web root.', 'dragon-safe-updates' ) . $note
			);
		}

		return $this->result(
			self::TEST_STORAGE_GUARDED,
			'' === $note ? 'good' : 'recommended',
			__( 'Safe Updates snapshots are encrypted and not web-readable', 'dragon-safe-updates' ),
			__( 'Every snapshot file is encrypted, and the web server refused to list the snapshot store or to serve a test file from it.', 'dragon-safe-updates' ) . $note
		);
	}

	/**
	 * Whether a URL is on this site's own host (site address or WordPress
	 * address).
	 *
	 * @param string $url URL.
	 */
	private static function is_own_host( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' === $host ) {
			return false;
		}

		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $own ) {
			if ( strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) ) === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the last rollback could read WordPress core.
	 *
	 * An automatic rollback restores an option only after checking the
	 * running core's own source does not name it. When that scan cannot
	 * finish - a slow disk, unreadable core files - NO option is restored,
	 * and a site can sit in that state for good without anyone noticing
	 * until the next rollback. This surfaces it.
	 *
	 * @return array<string,mixed>
	 */
	public function test_core_scan(): array {
		$last = null;

		foreach ( $this->updates->unresolved_failures() as $candidate ) {
			// `failed` rows are in this list too, and nothing was rolled back for one.
			if ( in_array( (string) ( $candidate['verdict'] ?? '' ), array( 'rolled_back', 'rollback_failed' ), true ) ) {
				$last = $candidate;
				break;
			}
		}

		$reason = is_array( $last ) ? (string) ( ( (array) ( $last['options_diff'] ?? array() ) )['not_restored_reason'] ?? '' ) : '';

		if ( 'core_scan_incomplete' !== $reason ) {
			return $this->result(
				self::TEST_CORE_SCAN,
				'good',
				__( 'Safe Updates can read WordPress core during a rollback', 'dragon-safe-updates' ),
				__( 'The last rollback, if there was one, could check every option against the running WordPress core before restoring it.', 'dragon-safe-updates' )
			);
		}

		return $this->result(
			self::TEST_CORE_SCAN,
			'recommended',
			__( 'Safe Updates could not read WordPress core during the last rollback', 'dragon-safe-updates' ),
			sprintf(
				/* translators: %s: the package that was rolled back. */
				__( 'The last rollback (%s) could not finish reading the WordPress core files within its time budget, so it restored files and tables but no options. The changed options are listed in History for a manual restore. A slow disk or unreadable files under wp-includes or wp-admin are the usual cause.', 'dragon-safe-updates' ),
				implode( wp_get_list_item_separator(), $this->package_names( array( $last ) ) )
			)
		);
	}

	/**
	 * Paused (fatal-halted) packages that still have a snapshot to restore.
	 *
	 * @return array<string,mixed>
	 */
	public function test_paused_with_snapshot(): array {
		$with_snapshot = array_values(
			array_filter(
				$this->watch->paused(),
				static fn( array $item ): bool => isset( $item['snapshot_id'] ) && (int) $item['snapshot_id'] > 0
			)
		);

		if ( array() === $with_snapshot ) {
			return $this->result(
				self::TEST_PAUSED_WITH_SNAPSHOT,
				'good',
				__( 'Safe Updates has no paused packages with a snapshot', 'dragon-safe-updates' ),
				__( 'No paused plugin or theme is waiting for a restore.', 'dragon-safe-updates' )
			);
		}

		return $this->result(
			self::TEST_PAUSED_WITH_SNAPSHOT,
			'recommended',
			__( 'Safe Updates has paused packages with a snapshot available', 'dragon-safe-updates' ),
			sprintf(
				/* translators: %s: list of paused packages. */
				__( 'These packages are paused after a fatal error and have a snapshot ready to restore: %s.', 'dragon-safe-updates' ),
				implode( wp_get_list_item_separator(), $this->package_names( $with_snapshot ) )
			)
		);
	}

	/**
	 * Whether the mu-loader's stamp no longer matches this installation.
	 *
	 * @return array<string,mixed>
	 */
	public function test_mu_stale(): array {
		if ( 'stale' !== Mu_Manager::status() ) {
			return $this->result(
				self::TEST_MU_STALE,
				'good',
				__( 'Safe Updates mu-loader is current', 'dragon-safe-updates' ),
				__( 'The mu-loader is not installed, or is installed and stamped for this installation.', 'dragon-safe-updates' )
			);
		}

		return $this->result(
			self::TEST_MU_STALE,
			'recommended',
			__( 'Safe Updates mu-loader is stale', 'dragon-safe-updates' ),
			__( 'The mu-loader is stamped for a different plugin directory than this installation, likely after a move or reinstall at a new path. Reinstall the mu-loader from the Settings tab.', 'dragon-safe-updates' )
		);
	}

	/**
	 * A degraded-state description: a lead sentence, then every reason
	 * joined into one sentence when there are any.
	 *
	 * @param string   $lead    Lead sentence.
	 * @param string[] $reasons Reasons from `Preflight::reasons()`.
	 */
	private function describe( string $lead, array $reasons ): string {
		if ( array() === $reasons ) {
			return $lead;
		}

		return sprintf(
			/* translators: 1: a lead sentence, 2: one or more further sentences explaining it. */
			_x( '%1$s %2$s', 'sentences', 'dragon-safe-updates' ),
			$lead,
			implode( ' ', $reasons )
		);
	}

	/**
	 * `type/slug` labels for a list of update or paused-package rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows carrying `type` and `slug`.
	 * @return string[]
	 */
	private function package_names( array $rows ): array {
		return array_map(
			static fn( array $row ): string => sprintf(
				/* translators: 1: package slug, 2: package type, e.g. "Plugin". */
				__( '%1$s (%2$s)', 'dragon-safe-updates' ),
				(string) ( $row['slug'] ?? '' ),
				Labels::package_type( (string) ( $row['type'] ?? '' ) )
			),
			$rows
		);
	}

	/**
	 * Assemble one test result in the shape core's Site Health expects.
	 *
	 * Everything variable is escaped here, at the point it enters markup.
	 *
	 * @param string $test_id     Test id this result is reported under.
	 * @param string $status      `good`|`recommended`|`critical`.
	 * @param string $label       Headline shown on the Site Health row.
	 * @param string $description Plain-text description; wrapped and escaped here.
	 * @return array<string,mixed>
	 */
	private function result( string $test_id, string $status, string $label, string $description ): array {
		$url = admin_url( 'index.php?page=dragon-safe-updates&tab=settings' );

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Safe Updates', 'dragon-safe-updates' ),
				'color' => 'blue',
			),
			'description' => sprintf( '<p>%s</p>', esc_html( $description ) ),
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( $url ),
				esc_html__( 'Review Safe Updates settings', 'dragon-safe-updates' )
			),
			'test'        => $test_id,
		);
	}
}
