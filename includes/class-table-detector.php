<?php
/**
 * Owned-table detection.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Table_Detector class.
 *
 * Works out which database tables a plugin "owns", so Snapshot knows what to
 * back up before an update - and, because an automatic rollback DROPs and
 * recreates what was backed up, what it is allowed to rewrite.
 *
 * Spec 1.3 (amended 2026-09-21). Ownership needs POSITIVE EVIDENCE, and the
 * evidence is the table's name alone, the same rule `Options_Diff::attributable()`
 * uses for options:
 *
 * a. minus the site prefix, it equals the package's WHOLE slug (`-` -> `_`) or
 *    continues it with `_` - `wp_akismet_log` is Akismet's, `wp_akismetx_log`
 *    is not; or
 * b. it starts with one of the package's vetted `ALIASES`.
 *
 * One WORD of a slug is not evidence. That rule made `display-posts` the owner
 * of `wp_posts` and `import-users-from-csv-with-meta` the owner of `wp_users`.
 *
 * Then three guards, in the under-claiming direction:
 *
 * - CORE TABLES AND THIS PLUGIN'S OWN are never eligible, by any route: slug,
 *   alias, admin pin or the `dragonsafeupdates_tables_for_package` filter.
 * - every name must sit under the site prefix, pins and filter results too;
 * - LONGEST INSTALLED SLUG WINS: a table that also matches a longer prefix of
 *   ANOTHER installed package is that package's (`elementor` does not own
 *   `wp_elementor_pro_*` while `elementor-pro` is installed). A pin is the
 *   owner's explicit word and is not subject to this.
 *
 * Themes always get `[]`, with no pins/unpins/filter applied: WordPress themes
 * do not create their own tables.
 */
class Table_Detector {

	/**
	 * Table prefixes used by well-known plugins whose table names don't
	 * derive from their slug (`woocommerce` ships `wp_wc_*` as well as
	 * `wp_woocommerce_*`).
	 *
	 * Every alias is at least four characters long or ends in `_`, and none
	 * matches a core table (`TableDetectorTest` holds both). An alias ending
	 * in `_` is a complete prefix; any other must equal the table's remainder
	 * or be followed by `_`.
	 *
	 * @var array<string,array<int,string>>
	 */
	public const ALIASES = array(
		'woocommerce'            => array( 'wc_', 'woocommerce_' ),
		'gravityforms'           => array( 'gf_' ),
		'contact-form-7'         => array( 'cf7_' ),
		'wpforms'                => array( 'wpforms_' ),
		'wpforms-lite'           => array( 'wpforms_' ),
		'elementor'              => array( 'e_' ),
		'wordpress-seo'          => array( 'yoast_' ),
		'seo-by-rank-math'       => array( 'rank_math' ),
		'action-scheduler'       => array( 'actionscheduler_' ),
		'easy-digital-downloads' => array( 'edd_' ),
		'learndash'              => array( 'learndash_' ),
		'buddypress'             => array( 'bp_' ),
		'bbpress'                => array( 'bbp_' ),
	);

	/**
	 * Every table WordPress core owns, single site and multisite, as
	 * `$wpdb->tables( 'all' )` names them without a prefix. Held as a constant
	 * so `candidates()` stays pure.
	 *
	 * @var array<int,string>
	 */
	public const CORE_TABLES = array(
		'posts',
		'postmeta',
		'comments',
		'commentmeta',
		'links',
		'options',
		'terms',
		'termmeta',
		'term_taxonomy',
		'term_relationships',
		'users',
		'usermeta',
		'blogs',
		'blogmeta',
		'signups',
		'site',
		'sitemeta',
		'registration_log',
	);

	/**
	 * A slug shorter than this, once normalised, identifies nothing: a plugin
	 * whose slug is `wc` does not own WooCommerce's tables. The same floor
	 * `Options_Diff` uses.
	 */
	public const MIN_PREFIX_LENGTH = 4;

	/**
	 * Work out which of `$all_tables` belong to a package.
	 *
	 * Pure: takes the full table list and the other installed slugs rather
	 * than querying either, so this is unit-testable without a database.
	 *
	 * @param string             $type        'plugin' or 'theme'.
	 * @param string             $slug        Plugin or theme slug.
	 * @param array<int,string>  $all_tables  Every table name in the database.
	 * @param string             $prefix      The site's table prefix (`$wpdb->prefix`).
	 * @param array<int,string>  $pins        Tables to always include, regardless of match.
	 * @param array<int,string>  $unpins      Tables to always exclude, even if matched.
	 * @param array<int,string>  $other_slugs Slugs of the other installed plugins and themes.
	 * @return array<int,string>
	 */
	public static function candidates( string $type, string $slug, array $all_tables, string $prefix, array $pins, array $unpins, array $other_slugs = array() ): array {
		if ( 'theme' === $type ) {
			return array();
		}

		$matched = self::matching_tables( $slug, $all_tables, $prefix, $other_slugs );
		$pins    = self::eligible( array_filter( $pins, 'is_string' ), $prefix );

		$list = self::without( array_unique( array_merge( $matched, $pins ) ), $unpins );

		/**
		 * Filters the tables considered owned by a package.
		 *
		 * @param array<int,string> $list Tables matched so far (heuristic + pins - unpins).
		 * @param string            $type 'plugin' or 'theme'.
		 * @param string            $slug Plugin or theme slug.
		 */
		// Filtered to strings rather than cast with `strval`: a filter that
		// returns a nested array (or an object) would otherwise be coerced
		// into "Array"/a fatal rather than simply ignored.
		$filtered = array_values(
			array_filter(
				(array) apply_filters( 'dragonsafeupdates_tables_for_package', $list, $type, $slug ),
				'is_string'
			)
		);

		// Guarded again AFTER the filter, and deliberately last. The filter
		// is a Pro/integration seam that may return anything at all, and
		// neither "core's tables and this plugin's own are never a package's
		// to restore" nor an explicit unpin is a default a caller gets to
		// override: a rollback DROPs and recreates what it restores, and an
		// unpin is the one way an owner says "never that table".
		return self::without( array_unique( self::eligible( $filtered, $prefix ) ), $unpins );
	}

	/**
	 * A table list minus the unpinned names, whatever case either was typed
	 * in. PURE.
	 *
	 * MySQL can be case-insensitive about table names, and an unpin is the
	 * one way an owner says "never that table": it must not be missed over a
	 * capital letter.
	 *
	 * @param array<int,string> $tables Table names.
	 * @param array<int,mixed>  $unpins Names to leave out.
	 * @return array<int,string>
	 */
	private static function without( array $tables, array $unpins ): array {
		$drop = array();

		foreach ( $unpins as $unpin ) {
			if ( is_string( $unpin ) ) {
				$drop[ strtolower( $unpin ) ] = true;
			}
		}

		return array_values(
			array_filter(
				$tables,
				static function ( $table ) use ( $drop ): bool {
					return is_string( $table ) && ! isset( $drop[ strtolower( $table ) ] );
				}
			)
		);
	}

	/**
	 * Whether a table is WordPress core's or this plugin's own, and so never
	 * a package's to dump or restore. PURE, and case-insensitive because
	 * MySQL can be (`lower_case_table_names`).
	 *
	 * A multisite blog's copy (`wp_2_posts`) counts as the core table it is.
	 *
	 * @param string $table  Full table name.
	 * @param string $prefix Site table prefix.
	 */
	public static function is_protected( string $table, string $prefix ): bool {
		$remainder = self::remainder( $table, $prefix );

		if ( null === $remainder ) {
			return false;
		}

		$remainder = (string) preg_replace( '/^\d+_/', '', $remainder );

		return in_array( $remainder, self::CORE_TABLES, true ) || in_array( $remainder, Installer::TABLE_BASENAMES, true );
	}

	/**
	 * The names a package may own at all: under the site prefix, with
	 * something after it, and neither core's nor ours. PURE.
	 *
	 * @param array<int,string> $tables Table names.
	 * @param string            $prefix Site table prefix.
	 * @return array<int,string>
	 */
	public static function eligible( array $tables, string $prefix ): array {
		$kept = array();

		foreach ( $tables as $table ) {
			$table     = (string) $table;
			$remainder = self::remainder( $table, $prefix );

			if ( null === $remainder || '' === $remainder || '' === $prefix || self::is_protected( $table, $prefix ) ) {
				continue;
			}

			$kept[] = $table;
		}

		return $kept;
	}

	/**
	 * A table's lower-cased name minus the site prefix, or null when it is
	 * not under the prefix.
	 *
	 * @param string $table  Full table name.
	 * @param string $prefix Site table prefix.
	 */
	private static function remainder( string $table, string $prefix ): ?string {
		$table  = strtolower( $table );
		$prefix = strtolower( $prefix );

		if ( '' !== $prefix && ! str_starts_with( $table, $prefix ) ) {
			return null;
		}

		return substr( $table, strlen( $prefix ) );
	}

	/**
	 * The table-name prefixes a slug is evidence for: its whole normalised
	 * slug when long enough, and its aliases. PURE.
	 *
	 * @param string $slug      Package slug.
	 * @param bool   $any_length Whether to keep a slug under `MIN_PREFIX_LENGTH`
	 *                           (true for the OTHER packages: a rival claim only
	 *                           ever removes a table from ours).
	 * @return array<int,string> Lower-cased.
	 */
	private static function prefixes( string $slug, bool $any_length ): array {
		$slug       = strtolower( trim( $slug ) );
		$normalised = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', $slug ), '_' );
		$prefixes   = array();

		if ( '' !== $normalised && ( $any_length || strlen( $normalised ) >= self::MIN_PREFIX_LENGTH ) ) {
			$prefixes[] = $normalised;
		}

		foreach ( self::ALIASES[ $slug ] ?? array() as $alias ) {
			$prefixes[] = strtolower( $alias );
		}

		return $prefixes;
	}

	/**
	 * Length of the longest of `$prefixes` that `$remainder` matches at a
	 * boundary, 0 for none. A trailing `_` does not count towards the length,
	 * so `elementor_` and `elementor` tie.
	 *
	 * @param string            $remainder Table name with the site prefix stripped.
	 * @param array<int,string> $prefixes  Lower-cased prefixes.
	 */
	private static function match_length( string $remainder, array $prefixes ): int {
		$longest = 0;

		foreach ( $prefixes as $prefix ) {
			$bare = rtrim( $prefix, '_' );

			if ( '' === $bare ) {
				continue;
			}

			$hit = str_ends_with( $prefix, '_' )
				? str_starts_with( $remainder, $prefix )
				: ( $remainder === $bare || str_starts_with( $remainder, $bare . '_' ) );

			if ( $hit ) {
				$longest = max( $longest, strlen( $bare ) );
			}
		}

		return $longest;
	}

	/**
	 * Eligible tables whose name is evidence for this slug and for no longer
	 * installed one.
	 *
	 * @param string            $slug        Plugin slug.
	 * @param array<int,string> $all_tables  Every table name.
	 * @param string            $prefix      Site table prefix.
	 * @param array<int,string> $other_slugs Other installed package slugs.
	 * @return array<int,string>
	 */
	private static function matching_tables( string $slug, array $all_tables, string $prefix, array $other_slugs ): array {
		$ours = self::prefixes( $slug, false );

		if ( array() === $ours ) {
			return array();
		}

		$rivals = array();

		foreach ( $other_slugs as $other ) {
			if ( is_string( $other ) && strtolower( trim( $other ) ) !== strtolower( trim( $slug ) ) ) {
				$rivals = array_merge( $rivals, self::prefixes( $other, true ) );
			}
		}

		$matched = array();

		foreach ( self::eligible( array_filter( $all_tables, 'is_string' ), $prefix ) as $table ) {
			$remainder = (string) self::remainder( $table, $prefix );
			$length    = self::match_length( $remainder, $ours );

			if ( $length > 0 && self::match_length( $remainder, $rivals ) <= $length ) {
				$matched[] = $table;
			}
		}

		return $matched;
	}

	/**
	 * Row counts, sizes and last-modified time for every table under the
	 * site's prefix.
	 *
	 * Glue: reads `$wpdb`. Keyed by the full (prefixed) table name so the
	 * result can be passed straight to `candidates()`/`Table_Dump` without
	 * re-deriving names.
	 *
	 * @param \wpdb $wpdb Database object.
	 * @return array<string,array{rows:int,bytes:int,update_time:?string}>
	 */
	public static function status( \wpdb $wpdb ): array {
		// LIKE takes a value, not an identifier, so this is %s - not %i - and
		// the prefix is escaped with esc_like() so a literal `_`/`%` in it
		// (unusual, but $table_prefix is admin-configurable) isn't read as a
		// wildcard.
		$like = $wpdb->esc_like( $wpdb->prefix ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live sizes are the entire point; a cached count would defeat the cap check that reads this.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $like ), ARRAY_A );

		$status = array();

		foreach ( (array) $rows as $row ) {
			$name = (string) ( $row['Name'] ?? '' );

			if ( '' === $name ) {
				continue;
			}

			// A view is listed here too, with no engine. It is not a table
			// to dump rows from or to rebuild.
			if ( 'VIEW' === strtoupper( (string) ( $row['Comment'] ?? '' ) ) || ( array_key_exists( 'Engine', $row ) && null === $row['Engine'] ) ) {
				continue;
			}

			$status[ $name ] = array(
				'rows'        => (int) ( $row['Rows'] ?? 0 ),
				'bytes'       => (int) ( $row['Data_length'] ?? 0 ) + (int) ( $row['Index_length'] ?? 0 ),
				'update_time' => isset( $row['Update_time'] ) && '' !== $row['Update_time'] ? (string) $row['Update_time'] : null,
			);
		}

		return $status;
	}

	/**
	 * The largest a table may be before its checksum is skipped.
	 *
	 * `CHECKSUM TABLE` reads every row on InnoDB, so it is only worth it on
	 * a table small enough for that to be cheap. Above this, the size and
	 * timestamp signals decide on their own, as they always did.
	 */
	public const CHECKSUM_MAX_BYTES = 64 * 1024 * 1024;

	/**
	 * Content checksums for the named tables, keyed by table name.
	 *
	 * A table over `CHECKSUM_MAX_BYTES`, one that is not in `$status`, and
	 * one whose query fails or answers nothing all come back as null - "no
	 * checksum". Callers treat that as "this signal says nothing", never as
	 * an error: this runs inside an upgrader hook, where an exception is the
	 * one thing that must not happen.
	 *
	 * @param \wpdb                             $wpdb   Database object.
	 * @param array<int,string>                 $tables Table names.
	 * @param array<string,array<string,mixed>> $status `status()` output, for the size cap.
	 * @return array<string,string|null>
	 */
	public static function checksums( \wpdb $wpdb, array $tables, array $status ): array {
		$out = array();

		foreach ( $tables as $table ) {
			$table = (string) $table;

			if ( '' === $table ) {
				continue;
			}

			$bytes = (int) ( $status[ $table ]['bytes'] ?? 0 );

			$out[ $table ] = ( array_key_exists( $table, $status ) && $bytes <= self::CHECKSUM_MAX_BYTES )
				? self::checksum( $wpdb, $table )
				: null;
		}

		return $out;
	}

	/**
	 * One table's content checksum, or null when it cannot be had.
	 *
	 * @param \wpdb  $wpdb  Database object.
	 * @param string $table Table name.
	 * @return string|null
	 */
	private static function checksum( \wpdb $wpdb, string $table ): ?string {
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The live contents are the entire point; a cached answer would defeat the comparison this feeds.
			$row = $wpdb->get_row( $wpdb->prepare( 'CHECKSUM TABLE %i', $table ), ARRAY_A );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );

			return null;
		}

		if ( ! is_array( $row ) || ! isset( $row['Checksum'] ) || null === $row['Checksum'] || '' === $row['Checksum'] ) {
			// A view, a table the engine cannot checksum, or a refused query.
			return null;
		}

		return (string) $row['Checksum'];
	}
}
