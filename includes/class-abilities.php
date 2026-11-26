<?php
/**
 * WordPress Abilities API registrations. Read-only: they list pending
 * updates and past update history. No ability installs, updates, restores
 * or changes anything.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abilities class.
 *
 * `register()` hooks `register_abilities()` onto `wp_abilities_api_init`
 * (the Abilities API's own bootstrap action; abilities registered
 * anywhere else are refused by core - see `wp_register_ability()`'s
 * docblock). `register_abilities()` itself is guarded by
 * `function_exists( 'wp_register_ability' )` - the Abilities API may not be
 * present at all (it shipped in WordPress 6.9) - which is a guard against a
 * CORE function, not a plugin function, so it stays even though this
 * codebase otherwise never wraps its own functions that way.
 *
 * Every execute/permission callback is a named static method rather than an
 * inline closure so `AbilitiesTest` can call them directly - with a fake
 * `Updates_Store` in hand, or the bootstrap's `current_user_can()` stub
 * toggled - without a real WordPress environment.
 *
 * The `site` category (registered by core: "Abilities that retrieve or
 * modify site information and settings") fits every ability here,
 * so this never registers its own category.
 */
class Abilities {

	/**
	 * Ability names.
	 */
	const LIST_UPDATES = 'dragon-safe-updates/list-updates';
	const HISTORY      = 'dragon-safe-updates/history';

	/**
	 * Wire the registration hook. Safe to call unconditionally - nothing
	 * runs unless `wp_abilities_api_init` fires, and `register_abilities()`
	 * itself no-ops without the Abilities API.
	 */
	public static function register(): void {
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Register every ability. No-op when the Abilities API is not present.
	 */
	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			self::LIST_UPDATES,
			array(
				'label'               => __( 'List pending updates', 'dragon-safe-updates' ),
				'description'         => __( 'Lists the plugin and theme updates WordPress currently offers, including which versions Dragon Safe Updates is holding back after a rollback.', 'dragon-safe-updates' ),
				'category'            => 'site',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'updates' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'type' => array(
										'type' => 'string',
										'enum' => array( 'plugin', 'theme' ),
									),
									'slug' => array( 'type' => 'string' ),
									'from' => array( 'type' => 'string' ),
									'to'   => array( 'type' => 'string' ),
									'held' => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_list_updates' ),
				'permission_callback' => array( __CLASS__, 'permission_list_updates' ),
				'meta'                => array(
					'public'      => true,
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			self::HISTORY,
			array(
				'label'               => __( 'View update history', 'dragon-safe-updates' ),
				'description'         => __( 'Lists past updates Dragon Safe Updates recorded, with their verdicts.', 'dragon-safe-updates' ),
				'category'            => 'site',
				'input_schema'        => self::history_input_schema(),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'history' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_history' ),
				'permission_callback' => array( __CLASS__, 'permission_history' ),
				'meta'                => array(
					'public'      => true,
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * `list-updates`: a user who may update plugins OR themes. What each one
	 * sees is filtered by `allowed_types()`, so plugins need `update_plugins`
	 * and themes need `update_themes`.
	 *
	 * @param mixed $input Ability input (unused).
	 * @return true|\WP_Error
	 */
	public static function permission_list_updates( $input = null ) {
		unset( $input );

		return self::require_any_type();
	}

	/**
	 * `history`: same rule as `permission_list_updates()`, kept as its own
	 * method so each ability's check reads independently.
	 *
	 * @param mixed $input Ability input (unused).
	 * @return true|\WP_Error
	 */
	public static function permission_history( $input = null ) {
		unset( $input );

		return self::require_any_type();
	}

	/**
	 * The package types the current user may see: `plugin` with
	 * `update_plugins`, `theme` with `update_themes`.
	 *
	 * @return array<int,string>
	 */
	public static function allowed_types(): array {
		$types = array();

		if ( current_user_can( 'update_plugins' ) ) {
			$types[] = 'plugin';
		}

		if ( current_user_can( 'update_themes' ) ) {
			$types[] = 'theme';
		}

		return $types;
	}

	/**
	 * Allow a user who may update at least one package type.
	 *
	 * @return true|\WP_Error
	 */
	private static function require_any_type(): bool|\WP_Error {
		if ( array() !== self::allowed_types() ) {
			return true;
		}

		return new \WP_Error(
			'dragonsafeupdates_forbidden',
			__( 'You do not have permission to do that.', 'dragon-safe-updates' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * `list-updates`.
	 *
	 * @param mixed $input Ability input (unused).
	 * @return array<string,mixed>
	 */
	public static function execute_list_updates( $input = null ) {
		unset( $input );

		return self::run_list_updates( Plugin::get_instance() );
	}

	/**
	 * The body of `execute_list_updates()`, for the package types the
	 * current user may update.
	 *
	 * @param Plugin $plugin Plugin singleton.
	 * @return array{updates: array<int,array<string,mixed>>}
	 */
	public static function run_list_updates( Plugin $plugin ): array {
		$versions = $plugin->versions();

		return self::list_updates(
			self::allowed_types(),
			static function ( string $type, string $slug, string $to ) use ( $versions ): bool {
				return $versions->is_held( $type, $slug, $to );
			}
		);
	}

	/**
	 * Pending updates of the given package types, read from the site's own
	 * update data.
	 *
	 * @param array<int,string> $types   Package types to include (`plugin`, `theme`).
	 * @param callable          $is_held `( $type, $slug, $to ): bool`.
	 * @return array{updates: array<int,array<string,mixed>>}
	 */
	public static function list_updates( array $types, callable $is_held ): array {
		$updates = array();

		foreach ( array(
			'plugin' => 'update_plugins',
			'theme'  => 'update_themes',
		) as $type => $transient_name ) {
			if ( ! in_array( $type, $types, true ) ) {
				continue;
			}

			$transient = get_site_transient( $transient_name );

			if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				continue;
			}

			foreach ( array_keys( $transient->response ) as $file ) {
				$meta = Package_Context::package_meta( $type, (string) $file );
				$to   = Package_Context::offered_version( $meta );

				$updates[] = array(
					'type' => $type,
					'slug' => $meta['slug'],
					'from' => Package_Context::installed_version( $meta ),
					'to'   => $to,
					'held' => (bool) $is_held( $type, (string) $meta['slug'], (string) $to ),
				);
			}
		}

		return array( 'updates' => $updates );
	}

	/**
	 * Input schema for the history ability. `verdict` is an enum of the
	 * recorded verdicts, so an agent cannot filter on a value that matches
	 * nothing and read the empty list as "no failures".
	 *
	 * @return array<string,mixed>
	 */
	public static function history_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'limit'   => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
				),
				'verdict' => array(
					'type' => 'string',
					'enum' => Verdict::RECORDED,
				),
			),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * `history`.
	 *
	 * @param mixed $input Ability input: `{ limit?, verdict? }`.
	 * @return array<string,mixed>
	 */
	public static function execute_history( $input = null ) {
		return self::run_history( Plugin::get_instance()->updates(), $input );
	}

	/**
	 * The body of `execute_history()`.
	 *
	 * @param Updates_Store          $updates Update row store.
	 * @param mixed                  $input   Ability input.
	 * @param array<int,string>|null $types   Package types to include; null for the current user's.
	 * @return array{history: array<int,array<string,mixed>>}
	 */
	public static function run_history( Updates_Store $updates, $input, ?array $types = null ): array {
		$input = is_array( $input ) ? $input : array();
		$limit = isset( $input['limit'] ) ? max( 1, min( 100, (int) $input['limit'] ) ) : 20;
		$types = array_values( array_intersect( array( 'plugin', 'theme' ), $types ?? self::allowed_types() ) );

		if ( array() === $types ) {
			return array( 'history' => array() );
		}

		$filters = array();

		// Filtered in the query, so `limit` still returns a full page.
		if ( 1 === count( $types ) ) {
			$filters['type'] = $types[0];
		}

		if ( ! empty( $input['verdict'] ) && is_string( $input['verdict'] ) && in_array( $input['verdict'], Verdict::RECORDED, true ) ) {
			$filters['verdict'] = $input['verdict'];
		}

		return array( 'history' => CLI_Format::history_rows( $updates->query( $filters, $limit, 0 ) ) );
	}
}
