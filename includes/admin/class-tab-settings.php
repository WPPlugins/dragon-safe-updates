<?php
/**
 * Data for the Settings tab.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates\Admin;

use DragonSafeUpdates\Admin;
use DragonSafeUpdates\Labels;
use DragonSafeUpdates\Mu_Manager;
use DragonSafeUpdates\Plugin;
use DragonSafeUpdates\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Settings tab's data: every stored setting, the mu-loader's state, the
 * protection panel, the held-version list and the uninstall toggle.
 */
class Tab_Settings {

	/**
	 * Option holding the uninstall opt-in.
	 */
	const DELETE_DATA_OPTION = 'dragonsafeupdates_delete_data_on_uninstall';

	/**
	 * The Settings tab's view data.
	 *
	 * @return array<string,mixed>
	 */
	public static function view_data(): array {
		$settings = new Settings();
		$keys     = array(
			'auto_rollback',
			'retention_per_package',
			'storage_cap_mb',
			'package_cap_mb',
			'table_cap_mb',
			'tables_cap_mb',
			'options_cap_mb',
			'watch_hours',
			'email_on_rollback',
		);

		$values = array();

		foreach ( $keys as $key ) {
			$values[ $key ] = $settings->get( $key );
		}

		$pins  = (array) $settings->get( 'table_pins' );
		$clean = array();

		foreach ( $pins as $slug => $entry ) {
			$clean[ (string) $slug ] = array(
				'pins'   => array_values( array_filter( (array) ( $entry['pins'] ?? array() ), 'is_string' ) ),
				'unpins' => array_values( array_filter( (array) ( $entry['unpins'] ?? array() ), 'is_string' ) ),
			);
		}

		return array_merge(
			Admin::protection(),
			array(
				'settings'       => $values,
				'table_pins'     => $clean,
				'mu_status'      => Mu_Manager::status(),
				'mu_path'        => Mu_Manager::path(),
				'delete_data'    => (bool) get_option( self::DELETE_DATA_OPTION, false ),
				'held'           => self::held(),
				'action_url'     => Admin::post_url(),
				'nonce'          => wp_create_nonce( 'dragonsafeupdates_settings' ),
				'secret_rotated' => 0,
			)
		);
	}

	/**
	 * Every held version, shaped for the table.
	 *
	 * @return array<int,array<string,string>>
	 */
	private static function held(): array {
		$rows = array();

		foreach ( Plugin::get_instance()->versions()->held_list() as $row ) {
			$rows[] = array(
				'type'        => (string) ( $row['type'] ?? '' ),
				'slug'        => (string) ( $row['slug'] ?? '' ),
				'version'     => (string) ( $row['version'] ?? '' ),
				'hold_reason' => Labels::hold_reason( (string) ( $row['hold_reason'] ?? '' ) ),
				'held_at'     => Admin::local_datetime( (string) ( $row['held_at'] ?? '' ) ),
			);
		}

		return $rows;
	}

	/**
	 * The mu-loader status, in a sentence.
	 *
	 * @param string $status `installed`, `missing`, `stale` or `unwritable`.
	 * @return string
	 */
	public static function mu_message( string $status ): string {
		$messages = array(
			'installed'  => __( 'Installed. Fatal errors are captured from the very first line of every request, including ones that kill WordPress before this plugin loads.', 'dragon-safe-updates' ),
			'missing'    => __( 'Not installed. Safe Updates still watches for fatal errors, but only from the point WordPress has loaded its plugins.', 'dragon-safe-updates' ),
			'stale'      => __( 'Installed, but stamped for a different plugin directory - reinstall it so it points at this copy.', 'dragon-safe-updates' ),
			'unwritable' => __( 'Not installed, and the mu-plugins directory cannot be written, so installing it here will not work.', 'dragon-safe-updates' ),
		);

		return $messages[ $status ] ?? $status;
	}

	/**
	 * The pill variant for a mu-loader status.
	 *
	 * @param string $status `installed`, `missing`, `stale` or `unwritable`.
	 * @return string
	 */
	public static function mu_variant( string $status ): string {
		$variants = array(
			'installed'  => 'ok',
			'missing'    => 'muted',
			'stale'      => 'warning',
			'unwritable' => 'broken',
		);

		return $variants[ $status ] ?? 'info';
	}
}
