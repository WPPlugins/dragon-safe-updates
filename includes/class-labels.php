<?php
/**
 * Display labels for the codes Safe Updates stores.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Labels class.
 *
 * Every code the plugin stores (restore steps, probe failure reasons, flags,
 * risk signal codes, scrape states) keeps being stored as a code; these
 * methods turn one into translated words at display time. Each map is built
 * inside its method, never in a constant, so no translation is looked up
 * before `init`. An unknown code comes back unchanged.
 */
class Labels {

	/**
	 * A package type.
	 *
	 * @param string $type `plugin` or `theme`.
	 * @return string
	 */
	public static function package_type( string $type ): string {
		$labels = array(
			'plugin' => __( 'Plugin', 'dragon-safe-updates' ),
			'theme'  => __( 'Theme', 'dragon-safe-updates' ),
		);

		return $labels[ $type ] ?? $type;
	}

	/**
	 * A restore step name.
	 *
	 * @param string $step Step code, as `Rollback::step()` records it.
	 * @return string
	 */
	public static function step( string $step ): string {
		$labels = array(
			'files'   => __( 'files', 'dragon-safe-updates' ),
			'tables'  => __( 'tables', 'dragon-safe-updates' ),
			'options' => __( 'options', 'dragon-safe-updates' ),
			'caches'  => __( 'caches', 'dragon-safe-updates' ),
			'verify'  => __( 'file check', 'dragon-safe-updates' ),
			'reprobe' => __( 're-test', 'dragon-safe-updates' ),
			'install' => __( 'install', 'dragon-safe-updates' ),
		);

		return $labels[ $step ] ?? $step;
	}

	/**
	 * A list of restore step names, joined for a sentence.
	 *
	 * @param array<int,string> $steps Step codes.
	 * @return string
	 */
	public static function steps( array $steps ): string {
		return implode( wp_get_list_item_separator(), array_map( array( self::class, 'step' ), array_map( 'strval', $steps ) ) );
	}

	/**
	 * A restore step's detail. Most details are already written in words;
	 * the few that were stored as a code are worded here.
	 *
	 * @param string $detail The stored detail.
	 * @return string
	 */
	public static function step_detail( string $detail ): string {
		$labels = array(
			'install_failed' => __( 'The update could not be installed.', 'dragon-safe-updates' ),
		);

		return $labels[ $detail ] ?? $detail;
	}

	/**
	 * A hard-failure reason from `Verdict`.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function hard_reason( string $reason ): string {
		$labels = array(
			'fatal'              => __( 'fatal', 'dragon-safe-updates' ),
			'server_error'       => __( 'server error', 'dragon-safe-updates' ),
			'no_response'        => __( 'no response', 'dragon-safe-updates' ),
			'login_form_missing' => __( 'login form missing', 'dragon-safe-updates' ),
			'admin_not_ok'       => __( 'admin screen not OK', 'dragon-safe-updates' ),
			'home_not_ok'        => __( 'home page not OK', 'dragon-safe-updates' ),
		);

		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * A per-target soft flag from `Verdict`.
	 *
	 * @param string $flag Flag code.
	 * @return string
	 */
	public static function soft_flag( string $flag ): string {
		$labels = array(
			'redirected'             => __( 'redirected', 'dragon-safe-updates' ),
			'status_changed'         => __( 'status changed', 'dragon-safe-updates' ),
			'size_delta'             => __( 'page size changed', 'dragon-safe-updates' ),
			'slower'                 => __( 'slower', 'dragon-safe-updates' ),
			'inconclusive'           => __( 'inconclusive', 'dragon-safe-updates' ),
			'expect_failed'          => __( 'expected content missing', 'dragon-safe-updates' ),
			'skipped'                => __( 'skipped', 'dragon-safe-updates' ),
			'not_active_during_test' => __( 'not active during the test', 'dragon-safe-updates' ),
			'options_changed'        => __( 'options changed', 'dragon-safe-updates' ),
			'tables_changed'         => __( 'tables changed', 'dragon-safe-updates' ),
			'risk_medium'            => __( 'medium change risk', 'dragon-safe-updates' ),
			'risk_high'              => __( 'high change risk', 'dragon-safe-updates' ),
			'unverified_failure'     => __( 'failing, with no trusted baseline to say whether this update caused it', 'dragon-safe-updates' ),
		);

		return $labels[ $flag ] ?? $flag;
	}

	/**
	 * The package flags that say a snapshot is missing a part. Each has a
	 * sentence in `run_flag()`.
	 *
	 * @var array<int,string>
	 */
	public const SNAPSHOT_FLAGS = array(
		'snapshot_failed',
		'missing_dir',
		'low_disk',
		'too_large',
		'timeout',
		'unreadable_file',
		'unreadable_dir',
		'no_zip_backend',
		'io',
		'tables_failed',
		'tables_not_snapshotted',
		'options_failed',
		'options_over_cap',
		'encryption_unavailable',
		'key_unavailable',
		'no_private_temp',
	);

	/**
	 * A run or package note with no sentence of its own in
	 * `Skin_Messages::run_flag_phrases()`.
	 *
	 * @param string $flag Flag code.
	 * @return string
	 */
	public static function run_flag( string $flag ): string {
		$labels = array(
			'snapshot_failed'         => __( 'Safe Updates could not take its own snapshot, so only WordPress\'s temporary backup was available', 'dragon-safe-updates' ),
			'missing_dir'             => __( 'no file backup was kept: the package folder was not found', 'dragon-safe-updates' ),
			'low_disk'                => __( 'no file backup was kept: disk space was low', 'dragon-safe-updates' ),
			'too_large'               => __( 'no file backup was kept: the package is over the package size cap', 'dragon-safe-updates' ),
			'timeout'                 => __( 'no file backup was kept: zipping the package ran out of time', 'dragon-safe-updates' ),
			'unreadable_file'         => __( 'no file backup was kept: a file in the package could not be read', 'dragon-safe-updates' ),
			'unreadable_dir'          => __( 'no file backup was kept: a folder or link in the package could not be read', 'dragon-safe-updates' ),
			'no_zip_backend'          => __( 'no file backup was kept: this server has no way to write a ZIP file', 'dragon-safe-updates' ),
			'io'                      => __( 'no file backup was kept: the archive could not be written', 'dragon-safe-updates' ),
			'tables_failed'           => __( 'the database tables could not be backed up', 'dragon-safe-updates' ),
			'tables_not_snapshotted'  => __( 'one or more database tables were not backed up', 'dragon-safe-updates' ),
			'options_failed'          => __( 'the options could not be backed up', 'dragon-safe-updates' ),
			'options_over_cap'        => __( 'the options were not backed up: they are over the options size cap', 'dragon-safe-updates' ),
			'encryption_unavailable'  => __( 'no snapshot was taken: this server has no PHP sodium extension to encrypt it with', 'dragon-safe-updates' ),
			'key_unavailable'         => __( 'no snapshot was taken: the encryption key could not be read from the database', 'dragon-safe-updates' ),
			'no_private_temp'         => __( 'no snapshot was taken: there is no private temporary folder outside the WordPress directories (set WP_TEMP_DIR)', 'dragon-safe-updates' ),
			'no_baseline'             => __( 'there was no baseline to compare with; confidence reduced', 'dragon-safe-updates' ),
			'maintenance_mode'        => __( 'maintenance mode', 'dragon-safe-updates' ),
			'validate_timestamps_off' => __( 'OPcache does not check files for changes (opcache.validate_timestamps is off), so the test may have run the old code', 'dragon-safe-updates' ),
			'revalidate_freq_high'    => __( 'OPcache checks files for changes too rarely (opcache.revalidate_freq is high), so the test may have run the old code', 'dragon-safe-updates' ),
		);

		return $labels[ $flag ] ?? $flag;
	}

	/**
	 * Why a table was left out of a snapshot, from `Table_Dump::dump()`.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function table_skip_reason( string $reason ): string {
		$labels = array(
			'over_table_cap'                   => __( 'it is over the size cap for one table', 'dragon-safe-updates' ),
			'over_total_cap'                   => __( 'the package\'s tables together are over the size cap', 'dragon-safe-updates' ),
			'timeout'                          => __( 'the backup ran out of time', 'dragon-safe-updates' ),
			'no_primary_key_and_too_many_rows' => __( 'it has no single-column primary key and too many rows to page through', 'dragon-safe-updates' ),
			'no_create'                        => __( 'it is not a table that can be rebuilt (a view, for example)', 'dragon-safe-updates' ),
			'unknown'                          => __( 'the reason was not recorded', 'dragon-safe-updates' ),
		);

		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * Why OPcache invalidation confidence is what it is, from `Opcache::decide()`.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function opcache_reason( string $reason ): string {
		$labels = array(
			'opcache_disabled'        => __( 'OPcache is off', 'dragon-safe-updates' ),
			'validate_timestamps_off' => __( 'opcache.validate_timestamps is off, so changed files are not noticed', 'dragon-safe-updates' ),
			'revalidate_freq_high'    => __( 'opcache.revalidate_freq is too high to wait out', 'dragon-safe-updates' ),
		);

		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * A probe target's name as it reads inside a sentence, e.g. "home" in
	 * "home: fatal". Built-in targets are translated; a custom target is
	 * shown under its own name. The leading underscore of the per-run
	 * pseudo targets (`_options`, `_tables`, `_risk`) is ignored.
	 *
	 * @param string $key Target key.
	 * @return string
	 */
	public static function target_name( string $key ): string {
		$labels = array(
			'home'     => _x( 'home', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'admin'    => _x( 'admin', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'login'    => _x( 'login', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'checkout' => _x( 'checkout', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'cart'     => _x( 'cart', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'shop'     => _x( 'shop', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'post'     => _x( 'latest post', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'page'     => _x( 'latest page', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'rest'     => _x( 'REST API', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'options'  => _x( 'options', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'tables'   => _x( 'tables', 'probe target name in a sentence', 'dragon-safe-updates' ),
			'risk'     => _x( 'risk', 'probe target name in a sentence', 'dragon-safe-updates' ),
		);

		$bare = ltrim( $key, '_' );

		return $labels[ $bare ] ?? $key;
	}

	/**
	 * Probe target names for a sentence, joined as a list.
	 *
	 * @param array<int,string> $keys Target keys.
	 * @return string
	 */
	public static function target_names( array $keys ): string {
		return implode( wp_get_list_item_separator(), array_map( array( self::class, 'target_name' ), array_map( 'strval', $keys ) ) );
	}

	/**
	 * A built-in probe target's name as a heading or table cell, e.g.
	 * "Home page". A custom target is shown under its own name.
	 *
	 * @param string $key Target key.
	 * @return string
	 */
	public static function target_label( string $key ): string {
		$labels = self::target_labels();

		return $labels[ $key ] ?? $key;
	}

	/**
	 * Every built-in probe target's heading label, keyed by target.
	 *
	 * @return array<string,string>
	 */
	public static function target_labels(): array {
		return array(
			'home'     => __( 'Home page', 'dragon-safe-updates' ),
			'admin'    => __( 'Admin dashboard (signed in)', 'dragon-safe-updates' ),
			'login'    => __( 'Login screen', 'dragon-safe-updates' ),
			'checkout' => __( 'WooCommerce checkout', 'dragon-safe-updates' ),
			'cart'     => __( 'WooCommerce cart', 'dragon-safe-updates' ),
			'shop'     => __( 'WooCommerce shop', 'dragon-safe-updates' ),
			'post'     => __( 'Latest post', 'dragon-safe-updates' ),
			'page'     => __( 'Latest page', 'dragon-safe-updates' ),
			'rest'     => __( 'REST API root', 'dragon-safe-updates' ),
		);
	}

	/**
	 * A list of soft flag codes, labelled and joined.
	 *
	 * @param array<int,string> $flags Flag codes.
	 * @return string
	 */
	public static function soft_flags( array $flags ): string {
		return implode( wp_get_list_item_separator(), array_map( array( self::class, 'soft_flag' ), array_map( 'strval', $flags ) ) );
	}

	/**
	 * `key: reason`, the one shape every per-target phrase takes.
	 *
	 * @param string $key    Probe target name.
	 * @param string $reason The reason or flag, already in words.
	 * @return string
	 */
	public static function target_phrase( string $key, string $reason ): string {
		return sprintf(
			/* translators: 1: probe target name, e.g. "home", 2: what was found, e.g. "server error". */
			__( '%1$s: %2$s', 'dragon-safe-updates' ),
			self::target_name( $key ),
			$reason
		);
	}

	/**
	 * Why a version is held. The plugin itself only ever records
	 * `rolled_back`; a policy filter can hold with a sentence of its own,
	 * which is shown as it is.
	 *
	 * @param string $reason The stored hold reason.
	 * @return string
	 */
	public static function hold_reason( string $reason ): string {
		$labels = array(
			'rolled_back' => __( 'rolled back', 'dragon-safe-updates' ),
		);

		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * How a failure was attributed to a package.
	 *
	 * @param string $strategy `direct`, `dependent` or `unknown`.
	 * @return string
	 */
	public static function attribution_strategy( string $strategy ): string {
		$labels = array(
			'direct'    => __( 'the fatal was in its own files', 'dragon-safe-updates' ),
			'dependent' => __( 'other code still needed something this update removed', 'dragon-safe-updates' ),
			'unknown'   => __( 'the fatal was in its files, but the cause is not certain', 'dragon-safe-updates' ),
		);

		return $labels[ $strategy ] ?? $strategy;
	}

	/**
	 * A risk signal code from `Risk_Rules` / `Risk_Scanner`.
	 *
	 * @param string $code Signal code.
	 * @return string
	 */
	public static function risk_code( string $code ): string {
		$labels = array(
			'unexpected_php'  => __( 'PHP in an unexpected place', 'dragon-safe-updates' ),
			'files'           => __( 'files', 'dragon-safe-updates' ),
			'header_change'   => __( 'header changed', 'dragon-safe-updates' ),
			'new_remote_host' => __( 'new remote host', 'dragon-safe-updates' ),
			'dynamic_code'    => __( 'dynamic code', 'dragon-safe-updates' ),
			'shell'           => __( 'shell command', 'dragon-safe-updates' ),
			'user_admin'      => __( 'user or role change', 'dragon-safe-updates' ),
			'fs_write'        => __( 'file write', 'dragon-safe-updates' ),
			'obfuscation'     => __( 'obfuscation', 'dragon-safe-updates' ),
			'growth'          => __( 'size growth', 'dragon-safe-updates' ),
			'scan_incomplete' => __( 'scan incomplete', 'dragon-safe-updates' ),
		);

		return $labels[ $code ] ?? $code;
	}

	/**
	 * Every risk signal code's label, for the admin script.
	 *
	 * @return array<string,string>
	 */
	public static function risk_codes(): array {
		$codes = array( 'unexpected_php', 'files', 'header_change', 'new_remote_host', 'dynamic_code', 'shell', 'user_admin', 'fs_write', 'obfuscation', 'growth', 'scan_incomplete' );

		return array_combine( $codes, array_map( array( self::class, 'risk_code' ), $codes ) );
	}

	/**
	 * A probe's scrape-marker state.
	 *
	 * @param string $state `ok`, `fatal` or `missing`.
	 * @return string
	 */
	public static function scrape( string $state ): string {
		$labels = array(
			'ok'      => __( 'ok', 'dragon-safe-updates' ),
			'fatal'   => __( 'fatal', 'dragon-safe-updates' ),
			'missing' => __( 'missing', 'dragon-safe-updates' ),
		);

		return $labels[ $state ] ?? $state;
	}

	/**
	 * Every scrape state's label, for the admin script.
	 *
	 * @return array<string,string>
	 */
	public static function scrapes(): array {
		$states = array( 'ok', 'fatal', 'missing' );

		return array_combine( $states, array_map( array( self::class, 'scrape' ), $states ) );
	}

	/**
	 * A probe error. Transport errors arrive already worded by WordPress;
	 * the one code the prober writes itself is worded here.
	 *
	 * @param string $error The stored error.
	 * @return string
	 */
	public static function probe_error( string $error ): string {
		$labels = array(
			'invalid_url' => __( 'not a URL on this site, so it was not probed', 'dragon-safe-updates' ),
		);

		return $labels[ $error ] ?? $error;
	}

	/**
	 * Every probe error code's label, for the admin script.
	 *
	 * @return array<string,string>
	 */
	public static function probe_errors(): array {
		return array( 'invalid_url' => self::probe_error( 'invalid_url' ) );
	}

	/**
	 * The mu-plugin loader's status, as a pill label.
	 *
	 * @param string $status `installed`, `missing`, `stale` or `unwritable`.
	 * @return string
	 */
	public static function mu_status( string $status ): string {
		$labels = array(
			'installed'  => __( 'installed', 'dragon-safe-updates' ),
			'missing'    => __( 'not installed', 'dragon-safe-updates' ),
			'stale'      => __( 'out of date', 'dragon-safe-updates' ),
			'unwritable' => __( 'cannot be written', 'dragon-safe-updates' ),
		);

		return $labels[ $status ] ?? $status;
	}

	/**
	 * The heuristic disclaimer shown under every risk report.
	 *
	 * @return string
	 */
	public static function risk_disclaimer(): string {
		return __( 'Heuristic signals, not a malware verdict.', 'dragon-safe-updates' );
	}
}
