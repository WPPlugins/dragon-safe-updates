<?php
/**
 * Pure options diff and rollback-eligibility rules.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Options_Diff class.
 *
 * Compares two `Options_Snapshot`-shaped row maps (`name => ['v'=>..,'a'=>..]`)
 * and works out which of the differences a rollback may safely replay.
 * Entirely pure: no `$wpdb`, no option reads, no filters - the caller (the
 * rollback engine, Task 11) applies the `dragonsafeupdates_option_restore_denylist`
 * filter and passes the resulting list in, so this stays unit-testable and the
 * filter only ever runs once per rollback rather than once per candidate name.
 *
 * `DENYLIST` is the fixed list from spec section 1.7
 * (`docs/superpowers/specs/2026-09-20-dragon-safe-updates-design.md`): options
 * that identify or gate the site's own state (which plugins/theme are active,
 * WP-Cron's queue, core's own update locks) and this plugin's own bookkeeping.
 * Restoring any of these from a pre-update snapshot would fight the very
 * update that just ran, or resurrect a lock a crashed process left set.
 * `template`/`stylesheet` are deliberately NOT in this list - spec 1.7
 * excludes them only for `package_type === 'plugin'` (a plugin activation can
 * legitimately switch the theme; that's still unrelated to the update just
 * rolled back), so `restorable()` handles them separately.
 */
class Options_Diff {

	/**
	 * Option names/prefixes a rollback never restores or deletes, regardless
	 * of package type. Anchored so, e.g., `update_.*` can't also match an
	 * unrelated option that merely contains "update_" mid-name.
	 *
	 * @var array<int,string>
	 */
	public const DENYLIST = array(
		'/^cron$/',
		'/^active_plugins$/',
		'/^active_sitewide_plugins$/',
		'/^recently_activated$/',
		'/^update_.*$/',
		'/^auto_updater\.lock$/',
		'/^core_updater\.lock$/',
		'/^uninstall_plugins$/',
		'/^dragonsafeupdates_.*$/',
		// Transients are a cache with its own expiry, and a lock is a
		// statement about what is running RIGHT NOW. Writing either back from
		// a pre-update snapshot resurrects state that was deliberately
		// expired or released - the scenario suite caught
		// `action_scheduler_lock_async-request-runner` being a rollback
		// candidate on every run.
		'/^_transient_/',
		'/^_site_transient_/',
		'/(^|_)lock(_|$)/',
		'/_lock$/',
	);

	/**
	 * Option-name prefixes of widely used packages whose options do NOT start
	 * with their slug.
	 *
	 * Ownership evidence is prefix-only (see `attributable()`), so a package
	 * whose options are spelled differently from its slug gets nothing back
	 * automatically unless it is listed here. Only prefixes known from the
	 * package's real option names belong in this list, and only ones no other
	 * vendor shares: `wf_` is deliberately absent for Wordfence because other
	 * vendors use it too, and table-side aliases such as `e_` and `cf7` are
	 * not reused because two and three characters identify nothing.
	 *
	 * An alias ending in `_`, `.` or `-` is a complete prefix. Any other alias
	 * matches when the name equals it or continues with `_` or `-`. Every
	 * alias is lower case, at least four characters long or ends in `_`/`.`,
	 * and `OptionsDiffTest` asserts none is a prefix of any core option name.
	 * The core guard still runs after an alias match, as it does after every
	 * rule.
	 *
	 * @var array<string,array<int,string>>
	 */
	public const OPTION_ALIASES = array(
		'wordpress-seo'              => array( 'wpseo', 'yoast_' ),
		'woocommerce'                => array( 'woocommerce_', 'wc_' ),
		'seo-by-rank-math'           => array( 'rank_math_', 'rank-math' ),
		'wpforms-lite'               => array( 'wpforms_' ),
		'wpforms'                    => array( 'wpforms_' ),
		'contact-form-7'             => array( 'wpcf7' ),
		'updraftplus'                => array( 'updraft_' ),
		'litespeed-cache'            => array( 'litespeed.', 'litespeed_' ),
		'all-in-one-seo-pack'        => array( 'aioseo_' ),
		'google-site-kit'            => array( 'googlesitekit_' ),
		'advanced-custom-fields'     => array( 'acf_' ),
		'advanced-custom-fields-pro' => array( 'acf_' ),
		'really-simple-ssl'          => array( 'rsssl_' ),
		'gravityforms'               => array( 'gf_', 'rg_' ),
		'easy-digital-downloads'     => array( 'edd_' ),
		'sfwd-lms'                   => array( 'learndash_' ),
		'buddypress'                 => array( 'bp_' ),
		'w3-total-cache'             => array( 'w3tc_' ),
		'wp-super-cache'             => array( 'wpsupercache_' ),
		'mailchimp-for-wp'           => array( 'mc4wp' ),
		'better-wp-security'         => array( 'itsec_', 'itsec-' ),
		'the-events-calendar'        => array( 'tribe_events_' ),
		'amp'                        => array( 'amp-options' ),
	);

	/**
	 * The shortest slug-derived prefix that counts as evidence.
	 *
	 * `wp_mail_smtp` belongs to WP Mail SMTP, not to a plugin whose slug is
	 * `wp`; `seo_*` is nobody's in particular. Below four characters a prefix
	 * identifies nothing, so such a package is only ever restored through an
	 * alias (see `amp`) or by hand.
	 *
	 * @var int
	 */
	private const MIN_PREFIX_LENGTH = 4;

	/**
	 * Option names WordPress core itself owns.
	 *
	 * GENERATED, never hand-maintained. Two sources, merged:
	 * `populate_options()` in `wp-admin/includes/schema.php` for the
	 * install-time rows, and `tests/tools/extract-core-options.php` for
	 * everything core reads or writes at runtime - it tokenises
	 * `wp-includes/` and `wp-admin/` and keeps the option-name argument of
	 * `add_option()`, `update_option()`, `get_option()`, `delete_option()`
	 * and their `_site_` and `_network_` siblings wherever that argument is a
	 * string literal, a `self::CONST` or a `$this->prop` with a literal value
	 * in the same file.
	 *
	 * This list is the FLOOR, not the authority. It is a snapshot of one
	 * WordPress version and holds only what the generator could resolve; the
	 * running core's own source has the last word (`Core_Literals`, injected
	 * into `attributable()`), and `CORE_OPTION_PATTERNS` covers the names core
	 * builds at run time. `OptionsDiffTest` re-runs the extraction against the
	 * newest core tree on the machine and fails naming anything core has
	 * grown that neither this list nor a pattern covers.
	 *
	 * `attributable()` subtracts these CATEGORICALLY, after every other rule,
	 * and case-insensitively, because the options table's collation makes
	 * `SiteURL` and `siteurl` one row. An unattended rollback that rewrites
	 * the site's registration setting, reading settings, permalink rules or
	 * authentication salts while "restoring a plugin" is far worse than the
	 * breakage it was fixing.
	 *
	 * These are NOT in `DENYLIST`: they still belong in History's "options
	 * this update touched" and in the manual picker, because a human who
	 * knows what the update did may legitimately want one back. What they
	 * may never be is automatic.
	 *
	 * @var array<int,string>
	 */
	public const CORE_OPTIONS = array(
		'_split_terms',
		'_wp_suggested_policy_text_has_changed',
		'active_plugins',
		'active_sitewide_plugins',
		'add_new_users',
		'admin_email',
		'admin_email_lifespan',
		'adminhash',
		'allowed_themes',
		'allowedthemes',
		'auto_core_update_failed',
		'auto_core_update_notified',
		'auto_plugin_theme_update_emails',
		'auto_update_core_dev',
		'auto_update_core_major',
		'auto_update_core_minor',
		'auto_update_plugins',
		'auto_update_themes',
		'auto_updater.lock',
		'avatar_default',
		'avatar_rating',
		'banned_email_domains',
		'blacklist_keys',
		'blocklist_keys',
		'blog_charset',
		'blog_count',
		'blog_public',
		'blog_upload_space',
		'blogdescription',
		'blogname',
		'can_compress_scripts',
		'category_base',
		'close_comments_days_old',
		'close_comments_for_old_posts',
		'comment_max_links',
		'comment_moderation',
		'comment_order',
		'comment_previously_approved',
		'comment_registration',
		'comment_whitelist',
		'comments_notify',
		'comments_per_page',
		'core_updater.lock',
		'cron',
		'current_theme',
		'customize_stashed_theme_mods',
		'dashboard_blog',
		'dashboard_widget_options',
		'date_format',
		'db_upgraded',
		'db_version',
		'deactivated_sitewide_plugins',
		'default_category',
		'default_comment_status',
		'default_comments_page',
		'default_email_category',
		'default_link_category',
		'default_ping_status',
		'default_pingback_flag',
		'default_post_format',
		'default_privacy_policy_content',
		'default_role',
		'delete_blog_hash',
		'disallowed_keys',
		'dismissed_update_core',
		'fileupload_maxk',
		'finished_splitting_shared_terms',
		'finished_updating_comment_type',
		'first_comment',
		'first_comment_author',
		'first_comment_email',
		'first_comment_url',
		'first_page',
		'first_post',
		'fresh_site',
		'ftp_credentials',
		'global_terms_enabled',
		'gmt_offset',
		'hack_file',
		'home',
		'html_type',
		'https_detection_errors',
		'https_migration_required',
		'illegal_names',
		'image_default_align',
		'image_default_link_type',
		'image_default_size',
		'initial_db_version',
		'large_size_h',
		'large_size_w',
		'layout_columns',
		'limited_email_domains',
		'link_manager_enabled',
		'links_recently_updated_append',
		'links_recently_updated_prepend',
		'links_updated_date_format',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'mailserver_url',
		'main_site',
		'medium_large_size_h',
		'medium_large_size_w',
		'medium_size_h',
		'medium_size_w',
		'menu_items',
		'moderation_keys',
		'moderation_notify',
		'ms_files_rewriting',
		'nav_menu_options',
		'network_admin_hash',
		'new_admin_email',
		'page_comments',
		'page_for_posts',
		'page_on_front',
		'permalink_structure',
		'ping_sites',
		'post_count',
		'posts_per_page',
		'posts_per_rss',
		'recently_activated',
		'recently_edited',
		'recovery_keys',
		'recovery_mode_auth_key',
		'recovery_mode_auth_salt',
		'recovery_mode_email_last_sent',
		'registration',
		'registrationnotification',
		'require_name_email',
		'rewrite_rules',
		'rss_use_excerpt',
		'secret_key',
		'show_avatars',
		'show_comments_cookies_opt_in',
		'show_on_front',
		'sidebars_widgets',
		'site_admins',
		'site_icon',
		'site_logo',
		'site_meta_supported',
		'site_name',
		'siteurl',
		'start_of_week',
		'sticky_posts',
		'stylesheet',
		'stylesheet_root',
		'tag_base',
		'template',
		'template_root',
		'theme_switch_menu_locations',
		'theme_switched',
		'theme_switched_via_customizer',
		'thread_comments',
		'thread_comments_depth',
		'thumbnail_crop',
		'thumbnail_size_h',
		'thumbnail_size_w',
		'time_format',
		'timezone_string',
		'uninstall_plugins',
		'update_core',
		'upgrade_500_was_gutenberg_active',
		'upload_filetypes',
		'upload_path',
		'upload_space_check_disabled',
		'upload_url_path',
		'uploads_use_yearmonth_folders',
		'use_balanceTags',
		'use_smilies',
		'use_trackback',
		'user_count',
		'users_can_register',
		'using_application_passwords',
		'welcome_email',
		'welcome_user_email',
		'widget_block',
		'widget_categories',
		'widget_rss',
		'widget_text',
		'wp_attachment_pages_enabled',
		'wp_calendar_block_has_published_posts',
		'wp_force_deactivated_plugins',
		'wp_notes_notify',
		'wp_page_for_privacy_policy',
		'WPLANG',
		'wpmu_sitewide_plugins',
		'wpmu_upgrade_site',
	);

	/**
	 * Option-name patterns core owns.
	 *
	 * `CORE_OPTIONS` can only list names core spells out in full. These cover
	 * the families core builds at RUN TIME, which no list can enumerate and
	 * not even the live-core scan can see, because the whole name is never
	 * written down anywhere:
	 *
	 * - `widget_{id_base}`      one row per widget type
	 * - `{$prefix}user_roles`   the roles map, table-prefixed
	 * - `{$taxonomy}_children`  hierarchy caches, e.g. `category_children`
	 * - `theme_mods_{stylesheet}`, its pre-2.9 form `mods_{theme name}`, and
	 *   the `theme_switch*` scratch rows
	 * - `auto_update_{type}s` / `auto_core_update_*` update bookkeeping
	 * - `recovery_*`            recovery mode's keys and rate limit
	 * - `dismissed_update_{core,...}`
	 * - `{auth,secure_auth,logged_in,nonce}_{key,salt}`  the salts `wp_salt()`
	 *   keeps in the options table when wp-config.php does not define them,
	 *   read as `"{$scheme}_{$type}"`. Restoring a stale one logs everybody
	 *   out at best and revives old cookies at worst.
	 * - `plugins_delete_result_{user id}`
	 * - `default_{taxonomy}`, `default_term_{taxonomy}`, `default_{x}_status`
	 * - `{size}_size_w`, `{size}_size_h`, `{size}_crop`  image sizes; core
	 *   READS `medium_crop` and `large_crop` though it never writes them
	 * - `new_user_{key}`        multisite signup keys
	 * - `{name}.lock`           `WP_Upgrader::create_lock()` and the batch
	 *   upgrade locks, several of them written with raw SQL
	 * - `revision-upgrade-{post id}`  another raw-SQL lock
	 * - `{session}_paused_extensions` recovery mode's paused plugins/themes
	 * - `connectors_{type}_{id}_api_key`  credentials core stores for
	 *   connectors (WordPress 7.1)
	 * - `_*`                    transients and core's private rows
	 *
	 * Every pattern is tried against the LOWER-CASED name. A pattern costs
	 * any package whose own options happen to match it (`default-*` slugs,
	 * an `acme_thumb_crop` setting) its automatic restore and nothing else:
	 * those rows are reported and can be put back by hand. That trade is
	 * deliberate. `OptionsDiffTest` lists every accessor call in core whose
	 * name does not resolve to a literal and fails unless a pattern here, or
	 * a reviewed entry there, accounts for it.
	 *
	 * `theme_mods_` is the one carve-out: `attributable()` still grants a
	 * theme its OWN `theme_mods_{stylesheet}`, and only that one.
	 *
	 * @var array<int,string>
	 */
	public const CORE_OPTION_PATTERNS = array(
		'/^widget_/',
		'/_user_roles$/',
		'/_children$/',
		'/^theme_mods_/',
		'/^theme_switch/',
		'/^auto_update_/',
		'/^auto_core_update_/',
		'/^recovery_/',
		'/^dismissed_update_/',
		'/^_/',
		'/^(auth|secure_auth|logged_in|nonce)_(key|salt)$/',
		'/^mods_/',
		'/^plugins_delete_result_/',
		'/^default_/',
		'/_crop$/',
		'/_size_[hw]$/',
		'/^new_user_/',
		'/\.lock$/',
		'/^revision-upgrade-/',
		'/_paused_extensions$/',
		'/^connectors_/',
	);

	/**
	 * Which of `$names` an AUTOMATIC rollback may attribute to this package.
	 *
	 * PURE. Spec 1.7 (amended 2026-09-21): an automatic rollback restores
	 * only the option rows that belong to the package it is rolling back.
	 * Everything else that moved during the update window belongs to
	 * something else - the scenario suite watched a single fixture update
	 * become a candidate to rewrite an Activity Log hash-chain head, an
	 * Action Scheduler lock and a Compliance feed timestamp - and silently
	 * reverting another plugin's state to fix this one's is not a rollback,
	 * it is a second fault. Those rows are reported as "changed, not
	 * restored" and can be put back by hand from History.
	 *
	 * Ownership needs POSITIVE EVIDENCE, and the evidence is the name alone:
	 *
	 * a. it starts with the package's whole slug (`wp-mail-smtp` gives
	 *    `wp_mail_smtp` and `wp-mail-smtp`), or with the slug minus a leading
	 *    `wp-` when at least two words remain (`mail_smtp`, never `auth`
	 *    from `wp-auth`), and then ends or continues with `_` or `-`;
	 * b. it starts with one of the package's `OPTION_ALIASES`;
	 * c. for a theme, it is exactly `theme_mods_{stylesheet}`.
	 *
	 * A single WORD of the slug is not evidence. That rule is how
	 * `two-factor-auth` came to own `auth_salt`, and no list of "generic"
	 * words could ever be long enough. A name the package merely mentions in
	 * its source is not evidence either: plugins quote each other's option
	 * names, and core's, all the time. Under-claiming is the safe direction.
	 *
	 * Then the core guard, which applies to EVERY rule but (c): a name is
	 * dropped when it is in `CORE_OPTIONS`, matches `CORE_OPTION_PATTERNS`, or
	 * `$core_has` reports it - the running core's own source, see
	 * `Core_Literals`. `$core_has` is called at most once, with only the
	 * names that survived everything else, and returns the subset core spells
	 * out. It fails SAFE by returning every name, and an answer that is not
	 * an array is read the same way: nothing is attributable.
	 *
	 * Last, LONGEST INSTALLED SLUG WINS (amended 2026-09-21): a name that also
	 * matches a LONGER prefix of another installed package is that package's.
	 * `elementor` does not own `elementor_pro_license_key` while `elementor-pro`
	 * is installed, and `wordpress-seo` does not own `wpseo_local_*` while
	 * `wpseo-local` is. The rival's slug prefixes and its own aliases both
	 * count, and a rival claim can only ever REMOVE a name from ours.
	 *
	 * @param string[]      $names       Candidate option names.
	 * @param string        $type        'plugin' or 'theme'.
	 * @param string        $slug        Package slug (a theme's stylesheet).
	 * @param callable|null $core_has    `fn( string[] $names ): string[]`, the
	 *                                   live-core guard. Null consults the shipped
	 *                                   list and patterns only; `Rollback` always
	 *                                   supplies one.
	 * @param string[]      $other_slugs Slugs of the other installed plugins and
	 *                                   themes; `Rollback` supplies them.
	 * @return string[] The subset attributable to the package, order preserved.
	 */
	public static function attributable( array $names, string $type, string $slug, ?callable $core_has = null, array $other_slugs = array() ): array {
		$prefixes = self::slug_prefixes( $slug );

		if ( null === $prefixes ) {
			// Nothing can be proved to be this package's, so nothing is: a
			// rollback that cannot attribute an option must leave it alone,
			// not overwrite it on a guess.
			return array();
		}

		$aliases = self::OPTION_ALIASES[ strtolower( $slug ) ] ?? array();
		$rivals  = array();

		foreach ( $other_slugs as $other ) {
			if ( ! is_string( $other ) || strtolower( trim( $other ) ) === strtolower( trim( $slug ) ) ) {
				continue;
			}

			$rival_prefixes = self::slug_prefixes( $other, 1 );

			if ( null === $rival_prefixes ) {
				// A rival's prefixes only ever REMOVE a name from ours, so an
				// answer that cannot be computed would widen the claim. Refuse
				// the whole attribution instead.
				return array();
			}

			$rivals[] = array( $rival_prefixes, self::OPTION_ALIASES[ strtolower( trim( $other ) ) ] ?? array() );
		}
		$own_mods = 'theme' === $type && '' !== $slug ? 'theme_mods_' . $slug : null;

		$exempt     = array();
		$candidates = array();

		foreach ( $names as $name ) {
			$name = (string) $name;

			// A theme's own theme_mods row is the one core-patterned name a
			// package may claim, so it is decided before the core guard.
			if ( $name === $own_mods ) {
				$exempt[] = $name;
				continue;
			}

			if ( self::is_core_option( $name ) ) {
				continue;
			}

			$length = max( self::match_length( $name, $prefixes, false ), self::match_length( $name, $aliases, true ) );

			if ( 0 === $length ) {
				continue;
			}

			foreach ( $rivals as $rival ) {
				if ( max( self::match_length( $name, $rival[0], false ), self::match_length( $name, $rival[1], true ) ) > $length ) {
					continue 2;
				}
			}

			$candidates[] = $name;
		}

		if ( null !== $core_has && array() !== $candidates ) {
			$core = $core_has( $candidates );

			if ( ! is_array( $core ) ) {
				$candidates = array();
			} else {
				$core       = array_map( 'strtolower', array_map( 'strval', $core ) );
				$candidates = array_values(
					array_filter(
						$candidates,
						static function ( string $name ) use ( $core ): bool {
							return ! in_array( strtolower( $name ), $core, true );
						}
					)
				);
			}
		}

		// Order preserved, whichever rule kept the name.
		$kept = array_merge( $exempt, $candidates );

		return array_values(
			array_filter(
				array_map( 'strval', $names ),
				static function ( string $name ) use ( $kept ): bool {
					return in_array( $name, $kept, true );
				}
			)
		);
	}

	/**
	 * Whether an option name belongs to WordPress core, by the shipped list
	 * and patterns. PURE, and case-insensitive like the options table.
	 *
	 * @param string $name Option name.
	 */
	public static function is_core_option( string $name ): bool {
		static $listed = null;

		if ( null === $listed ) {
			$listed = array_fill_keys( array_map( 'strtolower', self::CORE_OPTIONS ), true );
		}

		$lower = strtolower( $name );

		if ( isset( $listed[ $lower ] ) ) {
			return true;
		}

		foreach ( self::CORE_OPTION_PATTERNS as $pattern ) {
			if ( self::pattern_matches( $pattern, $lower ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The option-name prefixes a slug is evidence for. PURE.
	 *
	 * @param string $slug       Package slug.
	 * @param int    $min_length Shortest prefix kept. A rival's is 1: its claim
	 *                           only ever removes a name from ours.
	 * @return string[]|null Lower-cased, each at least `$min_length` long; null when
	 *                        the regex engine gave up and the answer cannot be trusted.
	 */
	private static function slug_prefixes( string $slug, int $min_length = self::MIN_PREFIX_LENGTH ): ?array {
		$slug  = strtolower( trim( $slug ) );
		$forms = array( $slug );

		// `wp-mail-smtp` also answers to `mail_smtp`, but `wp-auth` does not
		// answer to `auth`: one word left over identifies nothing.
		if ( str_starts_with( $slug, 'wp-' ) ) {
			$rest  = substr( $slug, 3 );
			$words = preg_split( '/[-_]+/', $rest, -1, PREG_SPLIT_NO_EMPTY );

			if ( ! is_array( $words ) ) {
				// PCRE gave up (a backtrack or recursion limit). This decides
				// which options a rollback may overwrite, so the caller is
				// told rather than handed a list built from half an answer.
				return null;
			}

			if ( count( $words ) >= 2 ) {
				$forms[] = $rest;
			}
		}

		$prefixes = array();

		foreach ( $forms as $form ) {
			foreach ( array( $form, str_replace( '-', '_', $form ) ) as $prefix ) {
				if ( strlen( $prefix ) >= $min_length ) {
					$prefixes[ $prefix ] = true;
				}
			}
		}

		return array_map( 'strval', array_keys( $prefixes ) );
	}

	/**
	 * Length of the longest of `$prefixes` a name starts with at a boundary,
	 * 0 for none. PURE.
	 *
	 * The name must EQUAL the prefix or continue with `_` or `-`, so
	 * `akismetx_setting` is not Akismet's. A terminator on the prefix does not
	 * count towards the length, so `wpseo_` and `wpseo` tie.
	 *
	 * @param string   $name             Option name.
	 * @param string[] $prefixes         Lower-cased prefixes.
	 * @param bool     $allow_terminated Whether a prefix ending in `_`, `.` or
	 *                                   `-` is complete in itself (aliases only).
	 */
	private static function match_length( string $name, array $prefixes, bool $allow_terminated ): int {
		$lower   = strtolower( $name );
		$longest = 0;

		foreach ( $prefixes as $prefix ) {
			$prefix = strtolower( (string) $prefix );

			if ( '' === $prefix ) {
				continue;
			}

			if ( $allow_terminated && in_array( substr( $prefix, -1 ), array( '_', '.', '-' ), true ) ) {
				$hit = str_starts_with( $lower, $prefix );
			} else {
				$hit = $lower === $prefix
					|| str_starts_with( $lower, $prefix . '_' )
					|| str_starts_with( $lower, $prefix . '-' );
			}

			if ( $hit ) {
				$longest = max( $longest, strlen( rtrim( $prefix, '_.-' ) ) );
			}
		}

		return $longest;
	}

	/**
	 * Compare two option row maps.
	 *
	 * A name is `changed` when either its value OR its autoload flag
	 * differs - an autoload flip with no value change still counts, since
	 * restoring it means writing the old autoload flag back too.
	 *
	 * @param array<string,array{v:string,a:string}> $before Snapshot rows.
	 * @param array<string,array{v:string,a:string}> $after  Live rows.
	 * @return array{added:string[],changed:string[],removed:string[]}
	 */
	public static function diff( array $before, array $after ): array {
		$added   = array();
		$changed = array();

		foreach ( $after as $name => $row ) {
			if ( ! array_key_exists( $name, $before ) ) {
				$added[] = (string) $name;
				continue;
			}

			$before_row = $before[ $name ];

			if ( ( $before_row['v'] ?? null ) !== ( $row['v'] ?? null ) || ( $before_row['a'] ?? null ) !== ( $row['a'] ?? null ) ) {
				$changed[] = (string) $name;
			}
		}

		$removed = array();

		foreach ( $before as $name => $row ) {
			if ( ! array_key_exists( $name, $after ) ) {
				$removed[] = (string) $name;
			}
		}

		return array(
			'added'   => $added,
			'changed' => $changed,
			'removed' => $removed,
		);
	}

	/**
	 * Which of a diff's names a rollback may restore or delete.
	 *
	 * `changed` and `removed` names are candidates to restore (write the
	 * snapshot's row back); `added` names are candidates to delete (the
	 * update created them, so rolling back means removing them). Both lists
	 * drop anything matching `$denylist`, and, for `package_type === 'plugin'`
	 * only, also drop `template`/`stylesheet`.
	 *
	 * @param array{added:string[],changed:string[],removed:string[]} $diff         Result of `diff()`.
	 * @param string                                                   $package_type 'plugin' or 'theme'.
	 * @param string[]                                                 $denylist     Anchored regex patterns; a matching option name is excluded.
	 * @return array{restore:string[],delete:string[]}
	 */
	public static function restorable( array $diff, string $package_type, array $denylist ): array {
		$exclude = 'plugin' === $package_type ? array( 'template', 'stylesheet' ) : array();

		$restore_candidates = array_merge( $diff['changed'] ?? array(), $diff['removed'] ?? array() );
		$delete_candidates  = $diff['added'] ?? array();

		return array(
			'restore' => self::filter_names( $restore_candidates, $exclude, $denylist ),
			'delete'  => self::filter_names( $delete_candidates, $exclude, $denylist ),
		);
	}

	/**
	 * Drop excluded names and denylist matches from a candidate list.
	 *
	 * @param string[] $names    Candidate option names.
	 * @param string[] $exclude  Exact names to drop.
	 * @param string[] $denylist Anchored regex patterns to drop.
	 * @return string[]
	 */
	private static function filter_names( array $names, array $exclude, array $denylist ): array {
		$kept = array();

		foreach ( $names as $name ) {
			$name = (string) $name;

			if ( in_array( $name, $exclude, true ) ) {
				continue;
			}

			if ( self::matches_any( $name, $denylist ) ) {
				continue;
			}

			$kept[] = $name;
		}

		return $kept;
	}

	/**
	 * Whether a name matches any denylist pattern.
	 *
	 * @param string   $name     Option name.
	 * @param string[] $patterns Anchored regex patterns.
	 * @return bool
	 */
	private static function matches_any( string $name, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( self::pattern_matches( $pattern, $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a name matches a pattern, failing CLOSED. PURE.
	 *
	 * `preg_match()` answers 1, 0 or FALSE, and false is the engine giving
	 * up - not "no match". Both callers use this to decide whether a name is
	 * WordPress core's own or on the rollback denylist, and reading a
	 * failure as "no match" would hand an unattended rollback a name it
	 * could not rule out. So only a literal 0 counts as "no": anything else,
	 * the answer included, counts as a match.
	 *
	 * The failure cannot be induced from a test - none of these patterns
	 * backtracks enough to exceed a limit - so `OptionsDiffTest` guards the
	 * comparison at source instead.
	 *
	 * @param string $pattern Anchored regex pattern.
	 * @param string $subject Option name.
	 */
	private static function pattern_matches( string $pattern, string $subject ): bool {
		return 0 !== preg_match( $pattern, $subject );
	}
}
