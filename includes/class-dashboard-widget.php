<?php
/**
 * The "Safe Updates" dashboard widget.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The last five updates with their verdicts, storage use against the cap,
 * and any package currently inside its watch window with a correlated fatal.
 */
class Dashboard_Widget {

	/**
	 * Widget id.
	 */
	const WIDGET_ID = 'dragonsafeupdates_widget';

	/**
	 * Updates listed.
	 */
	const RECENT = 5;

	/**
	 * Register the widget.
	 */
	public static function register(): void {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_widget' ) );
	}

	/**
	 * Add the widget for users who can update plugins.
	 */
	public static function add_widget(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Safe Updates', 'dragon-safe-updates' ),
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Render the widget.
	 */
	public static function render(): void {
		try {
			$dragonsafeupdates_view = self::view_data();

			require DRAGONSAFEUPDATES_PLUGIN_DIR . 'admin/views/widget.php';
		} catch ( \Throwable $throwable ) {
			// A widget is never worth taking the dashboard down for.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Dragon Safe Updates widget: ' . $throwable->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, matching the fail-open rule in spec 1.9.
			}
		}
	}

	/**
	 * The widget's data.
	 *
	 * @return array<string,mixed>
	 */
	public static function view_data(): array {
		$plugin    = Plugin::get_instance();
		$snapshots = $plugin->snapshots();
		$used      = $snapshots->storage_bytes();
		$cap       = max( 1, (int) Settings::get( 'storage_cap_mb' ) ) * 1024 * 1024;

		$recent = array();

		foreach ( $plugin->updates()->recent( self::RECENT ) as $row ) {
			$verdict = (string) ( $row['verdict'] ?? '' );

			$recent[] = array(
				'id'              => (int) $row['id'],
				'slug'            => (string) ( $row['slug'] ?? '' ),
				'to_version'      => (string) ( $row['to_version'] ?? '' ),
				'verdict_label'   => Admin::verdict_label( $verdict ),
				'verdict_variant' => Admin::verdict_variant( $verdict ),
				'created_at'      => Admin::local_datetime( (string) ( $row['created_at'] ?? '' ) ),
			);
		}

		$window = max( 1, (int) Settings::get( 'watch_hours' ) ) * HOUR_IN_SECONDS;
		$watch  = array();

		foreach ( Watch::correlate( $plugin->watch()->recent_fatals( 500 ), $plugin->updates()->recent( 200 ), time(), $window ) as $item ) {
			$watch[] = array(
				'slug'       => (string) $item['slug'],
				'to_version' => (string) $item['to_version'],
				'count'      => (int) $item['count'],
				'file'       => (string) $item['file'],
				'line'       => (int) $item['line'],
				'update_id'  => (int) $item['update_id'],
			);
		}

		return array_merge(
			Admin::protection(),
			array(
				'recent'  => $recent,
				'watch'   => $watch,
				'used'    => $used,
				'cap'     => $cap,
				'percent' => (int) min( 100, round( ( $used / $cap ) * 100 ) ),
				'url'     => Admin::url(),
			)
		);
	}
}
