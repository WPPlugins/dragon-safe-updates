<?php
/**
 * Admin write actions: every `admin_post_dragonsafeupdates_*` handler.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

use DragonSafeUpdates\Admin\Tab_Settings;
use DragonSafeUpdates\Admin\Tab_Snapshots;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One mechanism for every state change: a POST to `admin-post.php` carrying
 * an action-specific nonce, checked here alongside the capability that
 * action needs, then a redirect back to the screen with a notice CODE - never
 * a message - in the query string, so nothing attacker-influenced is ever
 * reflected back into the page.
 */
class Admin_Actions {

	/**
	 * Capability for the actions that change how updates are PROTECTED rather
	 * than how the plugin is configured: the loader that catches a fatal, and
	 * the secret the probes authenticate with. `update_plugins`, not
	 * `manage_options` - on a site where updating is delegated, the person
	 * who may run updates is the one who must be able to keep them safe, and
	 * a role with `manage_options` alone has no business disarming them.
	 *
	 * @var array<string,string>
	 */
	public const UPDATE_SAFETY_CAPS = array(
		'install_mu'    => 'update_plugins',
		'remove_mu'     => 'update_plugins',
		'rotate_secret' => 'update_plugins',
	);

	/**
	 * Action slug => handler method.
	 *
	 * @var array<string,string>
	 */
	const ACTIONS = array(
		'save_settings'   => 'handle_save_settings',
		'save_probes'     => 'handle_save_probes',
		'preflight'       => 'handle_preflight',
		'rollback'        => 'handle_rollback',
		'rollback_wporg'  => 'handle_rollback_wporg',
		'pin_snapshot'    => 'handle_pin_snapshot',
		'delete_snapshot' => 'handle_delete_snapshot',
		'clear_hold'      => 'handle_clear_hold',
		'install_mu'      => 'handle_install_mu',
		'remove_mu'       => 'handle_remove_mu',
		'rotate_secret'   => 'handle_rotate_secret',
		'dismiss'         => 'handle_dismiss',
	);

	/**
	 * The reserved slug key the blank "add a package" row in the Settings
	 * form posts under.
	 */
	const NEW_PIN_KEY = '__new__';

	/**
	 * A probe URL never contains '<' or '>', so a URL textarea with either is
	 * refused whole; stripping tags instead would cut off the lines after an
	 * unclosed '<' without a word.
	 */
	const NO_MARKUP = '/^[^<>]*$/D';

	/**
	 * Register the handlers.
	 */
	public static function register(): void {
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'admin_post_dragonsafeupdates_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Turn the posted rollback fields into the three the handler acts on.
	 *
	 * PURE: no capability check, no database, no options. It proves the
	 * request is well-formed, nothing more - the handler is what checks the
	 * capability, and what intersects these option names against the
	 * snapshot's OWN restorable list before restoring any of them.
	 *
	 * @param array<string,mixed> $post Posted fields, unslashed and sanitized.
	 * @return array{snapshot_id:int,tables:bool,options:array<int,string>}|\WP_Error
	 */
	public static function parse_rollback_request( array $post ) {
		$raw_id = isset( $post['snapshot_id'] ) && is_scalar( $post['snapshot_id'] ) ? trim( (string) $post['snapshot_id'] ) : '';

		if ( 1 !== preg_match( '/^[1-9][0-9]*$/', $raw_id ) ) {
			return new \WP_Error(
				'dragonsafeupdates_rollback_no_snapshot',
				__( 'That rollback request did not name a snapshot.', 'dragon-safe-updates' )
			);
		}

		$raw_options = $post['options'] ?? array();

		// The checkboxes post `options[]`. On a non-`direct` filesystem the
		// handler re-posts the same list through core's credentials form,
		// which can only carry a scalar hidden field, so a newline-joined
		// string is accepted here too. An option name never contains a
		// newline - the loop below rejects every control character - so the
		// two shapes cannot be confused.
		if ( is_string( $raw_options ) ) {
			$raw_options = '' === trim( $raw_options ) ? array() : preg_split( '/\R/', $raw_options );
		}

		$options = array();

		foreach ( (array) ( is_array( $raw_options ) ? $raw_options : array() ) as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}

			$name = trim( $name );

			// An option name is at most 191 characters in core's schema, and
			// never contains a control character or a tag delimiter. A value
			// that breaks either rule is not an option name, so it is
			// dropped rather than cleaned up into a different name.
			if ( '' === $name || strlen( $name ) > 191 || 1 === preg_match( '/[\x00-\x1f<>]/', $name ) ) {
				continue;
			}

			$options[] = $name;
		}

		return array(
			'snapshot_id' => (int) $raw_id,
			'tables'      => ! empty( $post['tables'] ),
			'options'     => array_values( array_unique( $options ) ),
		);
	}

	/**
	 * Save the Settings tab.
	 */
	public static function handle_save_settings(): void {
		check_admin_referer( 'dragonsafeupdates_settings' );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny();
		}

		// Every field is a checkbox or a number, so sanitize_text_field()
		// leaves each one as posted; Settings::sanitize() then coerces and
		// clamps them. The table pins are textareas of table names.
		$posted = array();

		if ( isset( $_POST['settings'] ) ) {
			$posted['settings'] = map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' );
		}

		$pins        = isset( $_POST['table_pins'] ) && is_array( $_POST['table_pins'] ) ? map_deep( wp_unslash( $_POST['table_pins'] ), 'sanitize_textarea_field' ) : array();
		$new_slug    = isset( $_POST['new_pin_slug'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['new_pin_slug'] ) ) ) : '';
		$delete_data = ! empty( $_POST['delete_data_on_uninstall'] );

		// A request that does not carry the form is not a request to untick
		// every box on it.
		if ( ! self::is_settings_request( $posted ) ) {
			self::redirect( 'save_failed', 'settings' );
		}

		$raw = self::scalars( (array) $posted['settings'] );

		// The probe-facing settings are owned by the Probes tab; carry the
		// stored values through so saving Settings never silently clears a
		// target list or a custom URL this form does not contain.
		$stored                 = new Settings();
		$raw['targets_enabled'] = (array) $stored->get( 'targets_enabled' );
		$raw['custom_urls']     = (array) $stored->get( 'custom_urls' );
		$raw['probe_timeout']   = $stored->get( 'probe_timeout' );
		$raw['run_budget']      = $stored->get( 'run_budget' );
		$raw['table_pins']      = self::table_pins( $pins, $new_slug );

		$clean = Settings::sanitize( $raw, self::table_prefix(), Package_Context::installed_slugs() );

		update_option( Settings::OPTION, $clean );
		update_option( Tab_Settings::DELETE_DATA_OPTION, $delete_data );

		Preflight::run( true );
		Admin::forget_preflight();

		// `update_option()` returns false both when the write failed and when
		// the value was already what we asked for, so the only honest test is
		// to read it back.
		if ( ! self::option_is( Settings::OPTION, $clean ) || (bool) get_option( Tab_Settings::DELETE_DATA_OPTION ) !== $delete_data ) {
			self::redirect( 'save_failed', 'settings' );
		}

		self::redirect( 'settings_saved', 'settings' );
	}

	/**
	 * Whether a posted Settings form is one at all. PURE.
	 *
	 * The form always posts its number fields under `settings[...]`, so a
	 * request with no such array (a truncated POST, a hand-built one) would
	 * otherwise read as "every checkbox unticked" and silently switch
	 * automatic rollback and the emails off.
	 *
	 * @param array<string,mixed> $post Posted fields, unslashed and sanitized.
	 */
	public static function is_settings_request( array $post ): bool {
		return isset( $post['settings'] ) && is_array( $post['settings'] ) && array() !== $post['settings'];
	}

	/**
	 * Whether an option now holds exactly the value we just wrote.
	 *
	 * @param string $name     Option name.
	 * @param mixed  $expected The value written.
	 * @return bool
	 */
	private static function option_is( string $name, $expected ): bool {
		return get_option( $name ) === $expected;
	}

	/**
	 * Save the Probes tab.
	 */
	public static function handle_save_probes(): void {
		check_admin_referer( 'dragonsafeupdates_probes' );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny();
		}

		$targets = isset( $_POST['targets_enabled'] ) && is_array( $_POST['targets_enabled'] ) ? map_deep( wp_unslash( $_POST['targets_enabled'] ), 'sanitize_key' ) : array();
		$timeout = isset( $_POST['probe_timeout'] ) ? absint( wp_unslash( $_POST['probe_timeout'] ) ) : null;
		$budget  = isset( $_POST['run_budget'] ) ? absint( wp_unslash( $_POST['run_budget'] ) ) : null;

		// One URL per line: a textarea containing markup is refused whole,
		// otherwise each line is trimmed and run through esc_url_raw(), then
		// Settings::sanitize() validates every one.
		$text  = isset( $_POST['custom_urls'] ) && is_string( $_POST['custom_urls'] ) ? filter_var( wp_unslash( $_POST['custom_urls'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => self::NO_MARKUP ) ) ) : '';
		$lines = false === $text ? null : map_deep( array_map( 'trim', (array) preg_split( '/\R/', $text ) ), 'esc_url_raw' );

		$stored = new Settings();
		$raw    = array();

		foreach ( Settings::defaults() as $key => $default ) {
			$raw[ $key ] = $stored->get( $key );
		}

		$raw['targets_enabled'] = self::targets( $targets );
		$raw['probe_timeout']   = $timeout ?? $raw['probe_timeout'];
		$raw['run_budget']      = $budget ?? $raw['run_budget'];

		$submitted          = null === $lines ? (array) $raw['custom_urls'] : self::custom_urls( $lines );
		$raw['custom_urls'] = $submitted;

		$clean = Settings::sanitize( $raw, self::table_prefix() );

		update_option( Settings::OPTION, $clean );

		// The probe targets and budgets are exactly what the protection
		// level is measured against, so re-measure it here too.
		Preflight::run( true );
		Admin::forget_preflight();

		if ( ! self::option_is( Settings::OPTION, $clean ) ) {
			self::redirect( 'save_failed', 'probes' );
		}

		// sanitize() drops a rejected URL silently; say so rather than
		// letting the admin find their entry simply gone.
		$rejected = null === $lines || count( $submitted ) !== count( (array) $clean['custom_urls'] );

		self::redirect( $rejected ? 'probe_url_invalid' : 'probes_saved', 'probes' );
	}

	/**
	 * Re-measure the protection level now.
	 */
	public static function handle_preflight(): void {
		check_admin_referer( 'dragonsafeupdates_preflight' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			self::deny();
		}

		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';

		Preflight::run( true );
		Admin::forget_preflight();

		self::redirect( 'preflight_done', self::tab_or( $tab, 'updates' ) );
	}

	/**
	 * Restore a snapshot by hand, then probe the site and record the result
	 * as its own History row.
	 */
	public static function handle_rollback(): void {
		// Nonce first, before a single field is read or the database is
		// touched: nothing below runs for a request that did not come from
		// this site's own screen.
		check_admin_referer( 'dragonsafeupdates_rollback' );

		// The option names are a list of checkboxes, or one newline-joined
		// field; sanitize_textarea_field() keeps the newlines between them.
		// parse_rollback_request() is the validator for all three fields.
		$posted = array( 'tables' => ! empty( $_POST['tables'] ) );

		if ( isset( $_POST['snapshot_id'] ) ) {
			$posted['snapshot_id'] = map_deep( wp_unslash( $_POST['snapshot_id'] ), 'sanitize_text_field' );
		}

		if ( isset( $_POST['options'] ) ) {
			$posted['options'] = map_deep( wp_unslash( $_POST['options'] ), 'sanitize_textarea_field' );
		}

		$parsed = self::parse_rollback_request( $posted );

		$snapshot_id = is_wp_error( $parsed ) ? 0 : (int) $parsed['snapshot_id'];
		$row         = $snapshot_id > 0 ? Plugin::get_instance()->snapshots()->get( $snapshot_id ) : null;
		$type        = null === $row ? 'plugin' : (string) $row['type'];

		if ( ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' ) ) {
			self::deny();
		}

		if ( ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' ) ) {
			self::redirect( 'not_allowed', 'history' );
		}

		$blocked = self::rollback_blocked_reason( self::filesystem_is_direct(), $parsed, $row );

		if ( null !== $blocked ) {
			self::redirect( $blocked, 'history' );
		}

		$result = Manual_Rollback::perform( (array) $row, (bool) $parsed['tables'], (array) $parsed['options'] );

		if ( is_wp_error( $result ) ) {
			self::redirect( self::rollback_error_notice( $result->get_error_code(), 'rollback_failed' ), 'history' );
		}

		self::redirect( $result['notice'], 'history' );
	}

	/**
	 * The notice code a restore's `WP_Error` deserves. PURE.
	 *
	 * Both rollback handlers used to collapse every `WP_Error` into
	 * `fs_not_direct`, which told the owner of a site that simply had a
	 * queue running that it "writes files over FTP or SSH" - untrue, and
	 * nothing they could act on. Each refusal the two entry points can
	 * actually return now has its own notice; anything else falls back to
	 * what the calling handler means by "it did not work", which differs
	 * between them.
	 *
	 * @param string $code     `WP_Error::get_error_code()`.
	 * @param string $fallback The caller's own failure notice.
	 * @return string
	 */
	public static function rollback_error_notice( string $code, string $fallback ): string {
		$notices = array(
			'dragonsafeupdates_fs_not_direct'      => 'fs_not_direct',
			'dragonsafeupdates_busy'               => 'busy',
			'dragonsafeupdates_single_file_plugin' => 'single_file_plugin',
			'dragonsafeupdates_version_held'       => 'version_held',
		);

		return $notices[ $code ] ?? $fallback;
	}

	/**
	 * Why a rollback request cannot go ahead, or null when it can.
	 *
	 * PURE: the three facts are passed in. The screen already hides the
	 * button on a non-`direct` filesystem, but the screen is not the control,
	 * so the same rule is applied here.
	 *
	 * @param bool                 $fs_direct Whether this site writes files itself.
	 * @param array<string,mixed>|\WP_Error $parsed  `parse_rollback_request()`'s result.
	 * @param array<string,mixed>|null      $row     The snapshot row, or null.
	 * @return string|null Notice code, or null to proceed.
	 */
	public static function rollback_blocked_reason( bool $fs_direct, $parsed, ?array $row ): ?string {
		if ( ! $fs_direct ) {
			return 'fs_not_direct';
		}

		if ( is_wp_error( $parsed ) ) {
			return 'rollback_invalid';
		}

		if ( null === $row ) {
			return 'snapshot_missing';
		}

		return null;
	}

	/**
	 * Install a specific WordPress.org version through the normal upgrader,
	 * so the engine snapshots and tests it exactly like any other update.
	 */
	public static function handle_rollback_wporg(): void {
		check_admin_referer( 'dragonsafeupdates_rollback_wporg' );

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$type = in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin';

		if ( ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' ) ) {
			self::deny();
		}

		if ( ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' ) ) {
			self::redirect( 'not_allowed', 'snapshots' );
		}

		// Core's upgrader cannot collect filesystem credentials from an
		// `admin-post.php` request (`WP_Ajax_Upgrader_Skin` suppresses the
		// form and returns false), so this is offered on a `direct`
		// filesystem only, like the manual restore beside it.
		if ( ! self::filesystem_is_direct() ) {
			self::redirect( 'fs_not_direct', 'snapshots' );
		}

		$slug    = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';
		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';

		// A WordPress.org slug is lower-case letters, digits and hyphens,
		// starting with a letter or digit. Nothing wider than that is worth
		// accepting into a download URL.
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]*$/', $slug ) || '' === $version ) {
			self::redirect( 'wporg_unknown', 'snapshots' );
		}

		// The package must actually be one the directory serves, judged from
		// this site's OWN update transient, not from the form that was
		// posted.
		if ( ! Tab_Snapshots::is_wporg( $type, $slug ) ) {
			self::redirect( 'wporg_unknown', 'snapshots' );
		}

		// And the version must be one WordPress.org itself lists for that
		// slug. Nothing from the request reaches the download URL until it
		// has matched an entry in that list.
		if ( ! in_array( $version, Tab_Snapshots::wporg_versions( $type, $slug ), true ) ) {
			self::redirect( 'wporg_unknown', 'snapshots' );
		}

		$installed = Manual_Rollback::install_wporg_version( $type, $slug, $version );

		if ( is_wp_error( $installed ) ) {
			self::redirect( self::rollback_error_notice( $installed->get_error_code(), 'wporg_failed' ), 'snapshots' );
		}

		self::redirect( $installed ? 'wporg_started' : 'wporg_failed', 'history' );
	}

	/**
	 * Pin or unpin a snapshot.
	 */
	public static function handle_pin_snapshot(): void {
		check_admin_referer( 'dragonsafeupdates_snapshots' );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny();
		}

		$id     = isset( $_POST['snapshot_id'] ) ? absint( wp_unslash( $_POST['snapshot_id'] ) ) : 0;
		$pinned = ! empty( $_POST['pinned'] );

		if ( 0 === $id || null === Plugin::get_instance()->snapshots()->get( $id ) ) {
			self::redirect( 'snapshot_missing', 'snapshots' );
		}

		if ( ! Plugin::get_instance()->snapshots()->pin( $id, $pinned ) ) {
			self::redirect( 'write_failed', 'snapshots' );
		}

		self::redirect( $pinned ? 'pinned' : 'unpinned', 'snapshots' );
	}

	/**
	 * Delete a snapshot and its files.
	 */
	public static function handle_delete_snapshot(): void {
		check_admin_referer( 'dragonsafeupdates_snapshots' );

		if ( ! current_user_can( 'manage_options' ) ) {
			self::deny();
		}

		$id = isset( $_POST['snapshot_id'] ) ? absint( wp_unslash( $_POST['snapshot_id'] ) ) : 0;

		if ( 0 === $id || null === Plugin::get_instance()->snapshots()->get( $id ) ) {
			self::redirect( 'snapshot_missing', 'snapshots' );
		}

		if ( ! Plugin::get_instance()->snapshot()->delete( $id ) ) {
			self::redirect( 'write_failed', 'snapshots' );
		}

		self::redirect( 'deleted', 'snapshots' );
	}

	/**
	 * Offer a held version again.
	 */
	public static function handle_clear_hold(): void {
		check_admin_referer( 'dragonsafeupdates_settings' );

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$slug = isset( $_POST['slug'] ) ? sanitize_text_field( wp_unslash( $_POST['slug'] ) ) : '';

		if ( ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' ) ) {
			self::deny();
		}

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $slug ) {
			self::redirect( 'write_failed', 'settings' );
		}

		$versions = Plugin::get_instance()->versions();

		if ( $versions->clear( $type, $slug ) ) {
			self::redirect( 'hold_cleared', 'settings' );
		}

		// Nothing changed. Either the write was refused, or there was no
		// hold to lift - the table itself says which, and reporting "done"
		// for both is how a failed write looked like a success.
		self::redirect( $versions->is_holding( $type, $slug ) ? 'write_failed' : 'nothing_held', 'settings' );
	}

	/**
	 * Install the mu-loader.
	 */
	public static function handle_install_mu(): void {
		check_admin_referer( 'dragonsafeupdates_settings' );

		if ( ! current_user_can( self::UPDATE_SAFETY_CAPS['install_mu'] ) ) {
			self::deny();
		}

		$result = Mu_Manager::install();

		Preflight::run( true );
		Admin::forget_preflight();

		self::redirect( is_wp_error( $result ) ? 'mu_failed' : 'mu_installed', 'settings' );
	}

	/**
	 * Remove the mu-loader.
	 */
	public static function handle_remove_mu(): void {
		check_admin_referer( 'dragonsafeupdates_settings' );

		if ( ! current_user_can( self::UPDATE_SAFETY_CAPS['remove_mu'] ) ) {
			self::deny();
		}

		$removed = Mu_Manager::remove();

		Preflight::run( true );
		Admin::forget_preflight();

		self::redirect( $removed ? 'mu_removed' : 'mu_failed', 'settings' );
	}

	/**
	 * Rotate the probe/scrape secret.
	 */
	public static function handle_rotate_secret(): void {
		check_admin_referer( 'dragonsafeupdates_settings' );

		if ( ! current_user_can( self::UPDATE_SAFETY_CAPS['rotate_secret'] ) ) {
			self::deny();
		}

		self::redirect( self::rotate_secret() ? 'secret_rotated' : 'write_failed', 'settings' );
	}

	/**
	 * Replace the probe secret, and confirm the new one is what is stored.
	 *
	 * `update_option()` answers false both for a failed write and for an
	 * unchanged value, so the only honest check is to read it back.
	 *
	 * @return bool Whether the stored secret is now the new one.
	 */
	public static function rotate_secret(): bool {
		$secret = bin2hex( random_bytes( 32 ) );

		update_option( Installer::SECRET_OPTION, $secret, false );

		return hash_equals( $secret, (string) get_option( Installer::SECRET_OPTION, '' ) );
	}

	/**
	 * Dismiss a notice for the current user.
	 */
	public static function handle_dismiss(): void {
		check_admin_referer( 'dragonsafeupdates_dismiss' );

		if ( ! current_user_can( 'update_plugins' ) ) {
			self::deny();
		}

		// sanitize_key() is Admin_Notices::dismiss_key(): the stored keys go
		// through it too, so a dotted or capitalised package directory still
		// matches.
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';

		if ( '' !== $key ) {
			Admin_Notices::dismiss( $key );
		}

		self::redirect( 'dismissed', self::tab_or( $tab, 'history' ) );
	}

	/**
	 * Stop a request whose user lacks the capability the handler checked.
	 */
	private static function deny(): void {
		wp_die( esc_html__( 'You do not have permission to do that.', 'dragon-safe-updates' ) );
	}

	/**
	 * Whether this site writes files itself.
	 *
	 * Manual snapshot restore is only offered on a `direct` filesystem:
	 * `Snapshot::restore_files()` moves and unpacks files with PHP's own
	 * functions rather than through `$wp_filesystem`, so collecting an FTP
	 * password here would take the credential and then fail anyway.
	 * Automatic rollback during an update is unaffected - core's upgrader has
	 * already connected by the time the engine runs.
	 *
	 * @return bool
	 */
	public static function filesystem_is_direct(): bool {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return 'direct' === (string) get_filesystem_method();
	}

	/**
	 * Redirect back to a tab with a notice code.
	 *
	 * @param string $notice Notice code.
	 * @param string $tab    Tab slug.
	 */
	private static function redirect( string $notice, string $tab ): void {
		wp_safe_redirect(
			Admin::url(
				array(
					'tab'    => $tab,
					'notice' => $notice,
				)
			)
		);
		exit;
	}

	/**
	 * The tab a form said to return to, validated against the tab list. PURE
	 * apart from the tab list.
	 *
	 * @param string $tab      Posted tab, already through sanitize_key().
	 * @param string $fallback Tab to use when none was posted or it is unknown.
	 * @return string
	 */
	private static function tab_or( string $tab, string $fallback ): string {
		return isset( Admin::tabs()[ $tab ] ) ? $tab : $fallback;
	}

	/**
	 * A posted array's scalar members, keyed by field name. PURE.
	 *
	 * Values are handed straight to `Settings::sanitize()`, which is what
	 * coerces and clamps every one of them.
	 *
	 * @param array<mixed> $raw Posted array, unslashed and sanitized.
	 * @return array<string,mixed>
	 */
	private static function scalars( array $raw ): array {
		$clean = array();

		foreach ( $raw as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$clean[ (string) $name ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * The probe targets the Probes form ticked. PURE.
	 *
	 * @param array<mixed> $raw Posted targets, already through sanitize_key().
	 * @return array<int,string>
	 */
	private static function targets( array $raw ): array {
		$targets = array();

		foreach ( $raw as $target ) {
			if ( is_string( $target ) ) {
				$targets[] = $target;
			}
		}

		return array_values( array_filter( $targets, 'strlen' ) );
	}

	/**
	 * The custom probe URLs the Probes form submitted, blank lines and
	 * repeats dropped. PURE.
	 *
	 * @param array<mixed> $lines One trimmed, esc_url_raw()'d URL per line.
	 * @return array<int,string>
	 */
	private static function custom_urls( array $lines ): array {
		$urls = array();

		foreach ( $lines as $line ) {
			if ( is_string( $line ) && '' !== $line ) {
				$urls[] = $line;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * The site's table prefix, for validating pins.
	 */
	private static function table_prefix(): string {
		global $wpdb;

		return is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
	}

	/**
	 * The per-package table pins the Settings form submitted: one textarea
	 * of table names per slug, for pins and for unpins. PURE.
	 *
	 * @param array<mixed> $raw      Posted `table_pins`, unslashed and sanitized.
	 * @param string       $new_slug The slug typed for the blank "add a package" row.
	 * @return array<string,array{pins:array<int,string>,unpins:array<int,string>}>
	 */
	private static function table_pins( array $raw, string $new_slug ): array {
		$clean = array();

		foreach ( $raw as $slug => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$slug = (string) $slug;

			// The blank bottom row posts under a reserved key; it becomes a
			// real entry only when the admin also typed a slug for it.
			if ( self::NEW_PIN_KEY === $slug ) {
				if ( '' === $new_slug ) {
					continue;
				}

				$slug = $new_slug;
			}

			$clean[ $slug ] = array(
				'pins'   => self::split_names( (string) ( $entry['pins'] ?? '' ) ),
				'unpins' => self::split_names( (string) ( $entry['unpins'] ?? '' ) ),
			);
		}

		return $clean;
	}

	/**
	 * Split a comma/newline separated list into trimmed names.
	 *
	 * @param string $raw Raw field value.
	 * @return array<int,string>
	 */
	private static function split_names( string $raw ): array {
		$parts = preg_split( '/[\s,]+/', $raw );

		return array_values( array_filter( array_map( 'trim', (array) $parts ), 'strlen' ) );
	}
}
