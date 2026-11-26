<?php
/**
 * Persistence for `dsu_updates` rows.
 *
 * @package DragonSafeUpdates;
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Updates_Store class.
 *
 * Thin CRUD over the `dsu_updates` table (schema: `Installer::tables()`), the
 * one row per package per update run that the History screen, the Plugins-row
 * badge and the auto-update email all read back.
 *
 * Six columns hold JSON rather than scalars (`JSON_COLUMNS`); every write here
 * encodes them with `wp_json_encode()` and every read decodes them, so callers
 * only ever see arrays. A column explicitly set to null stays null - "we never
 * captured this" and "we captured an empty array" are different facts on the
 * History screen.
 *
 * Every datetime this store writes and compares is UTC (`current_time( 'mysql',
 * true )` / `gmdate()`), so a `since` filter means the same thing regardless of
 * the site's timezone setting.
 */
class Updates_Store {

	/**
	 * Columns stored as JSON.
	 *
	 * @var array<int,string>
	 */
	public const JSON_COLUMNS = array( 'probes', 'baseline', 'risk', 'options_diff', 'tables_diff', 'restore_steps' );

	/**
	 * Filters `query()`/`count()` accept, mapped to their SQL comparison.
	 * Anything else in the filter array is ignored, so an unexpected key can
	 * never reach the SQL.
	 *
	 * @var array<int,string>
	 */
	private const EXACT_FILTERS = array( 'verdict', 'type', 'path', 'slug' );

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Fully-prefixed table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database object.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = $wpdb->prefix . 'dsu_updates';
	}

	/**
	 * Insert an update row.
	 *
	 * @param array<string,mixed> $row Column values; JSON columns may be arrays.
	 * @return int The new row's id, or 0 when the write failed.
	 */
	public function insert( array $row ): int {
		if ( ! isset( $row['created_at'] ) ) {
			$row['created_at'] = (string) current_time( 'mysql', true );
		}

		$written = $this->wpdb->insert( $this->table, self::encode( $row ) );

		return false === $written ? 0 : (int) $this->wpdb->insert_id;
	}

	/**
	 * Update an existing row.
	 *
	 * @param array<string,mixed> $fields Columns to set; JSON columns may be arrays.
	 * @param int                 $id     Row id.
	 * @return bool Whether the write succeeded.
	 */
	public function update( int $id, array $fields ): bool {
		if ( array() === $fields ) {
			return false;
		}

		return false !== $this->wpdb->update( $this->table, self::encode( $fields ), array( 'id' => $id ) );
	}

	/**
	 * One row, decoded.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A verdict row is read to act on it (rollback, email, badge) and must be current, not cached; the table name is %i-placeholder'd through prepare().
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table, $id ), ARRAY_A );

		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * The most recent rows, newest first.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent( int $limit ): array {
		return $this->query( array(), $limit, 0 );
	}

	/**
	 * Rows matching optional filters, newest first.
	 *
	 * Filters: `verdict`, `type`, `path` and `slug` match exactly; `since`
	 * and `until` are Unix timestamps and bound `created_at` inclusively at
	 * each end.
	 *
	 * @param array<string,mixed> $filters See above.
	 * @param int                 $limit   Max rows; 0 for unlimited.
	 * @param int                 $offset  Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public function query( array $filters, int $limit, int $offset ): array {
		list( $where, $values ) = $this->where( $filters );

		$sql = 'SELECT * FROM %i WHERE ' . $where . ' ORDER BY created_at DESC, id DESC';

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$values[] = $limit;
			$values[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The History screen must show the update that just finished; the sniff can't see that $sql's placeholders are all filled by prepare() from $values.
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $values ), ARRAY_A );

		return array_map( array( self::class, 'decode' ), (array) $rows );
	}

	/**
	 * How many rows match the filters `query()` accepts.
	 *
	 * @param array<string,mixed> $filters See `query()`.
	 * @return int
	 */
	public function count( array $filters ): int {
		list( $where, $values ) = $this->where( $filters );

		$sql = 'SELECT COUNT(*) FROM %i WHERE ' . $where;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Pagination total for the live row set; every placeholder is filled by prepare() from $values.
		return (int) $this->wpdb->get_var( $this->wpdb->prepare( $sql, $values ) );
	}

	/**
	 * Updates that ended badly and may still need a human: every rollback,
	 * successful or not, newest first. There is no "resolved" column - the
	 * screens treat a held version or a later passing update of the same
	 * package as the resolution - so this is the full failure list, capped so
	 * a long history can't be read into memory in one go.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function unresolved_failures(): array {
		$sql = "SELECT * FROM %i WHERE verdict IN ('rolled_back','rollback_failed','failed') ORDER BY created_at DESC, id DESC LIMIT %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A failure notice must reflect the rollback that just happened; the table name is %i-placeholder'd through prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $this->table, 100 ), ARRAY_A );

		return array_map( array( self::class, 'decode' ), (array) $rows );
	}

	/**
	 * Keep History bounded: drop rows older than `$max_age_days`, then
	 * everything beyond the newest `$max_rows`. Each row carries every probe
	 * result, a baseline and a risk report, so an unbounded table grows by
	 * tens of kilobytes per update for ever.
	 *
	 * @param int $max_rows     Newest rows to keep; below 1 the count limit is skipped.
	 * @param int $max_age_days Age limit in days; below 1 the age limit is skipped.
	 * @param int $now          Unix time.
	 * @return int Rows removed.
	 */
	public function prune_history( int $max_rows, int $max_age_days, int $now ): int {
		$removed = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Housekeeping on this plugin's own table; every placeholder is filled by prepare(), which the sniff does not recognise on `$this->wpdb`.
		if ( $max_age_days >= 1 ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', $now - $max_age_days * DAY_IN_SECONDS );

			$removed += self::pruned( $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $this->table, $cutoff ) ), 'history older than ' . $max_age_days . ' days' );
		}

		if ( $max_rows >= 1 ) {
			// The id of the oldest row that stays; everything below it goes.
			$floor = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $this->table, $max_rows - 1 ) );

			if ( null !== $floor && (int) $floor > 0 ) {
				$removed += self::pruned( $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE id < %d', $this->table, (int) $floor ) ), 'history beyond the newest ' . $max_rows . ' rows' );
			}
		}
		// phpcs:enable

		return $removed;
	}

	/**
	 * Rows removed by a prune statement, reporting a refused DELETE rather
	 * than letting it read as "there was nothing to prune".
	 *
	 * The difference matters: a table that will not prune grows without
	 * limit, and the daily job would otherwise report the same quiet zero
	 * for ever.
	 *
	 * @param int|bool $result What `$wpdb->query()` returned.
	 * @param string   $what   What was being pruned, for the log line.
	 * @return int
	 */
	private static function pruned( $result, string $what ): int {
		if ( false === $result ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Housekeeping runs on cron, which has no screen to report to.
			error_log( 'Dragon Safe Updates: could not prune ' . $what . '.' );

			return 0;
		}

		return (int) $result;
	}

	/**
	 * The newest row for one package since a given time, or null.
	 *
	 * @param string $type     'plugin' or 'theme'.
	 * @param string $slug     Package slug.
	 * @param int    $since_ts Unix timestamp; rows older than this are ignored.
	 * @return array<string,mixed>|null
	 */
	public function recent_for_package( string $type, string $slug, int $since_ts ): ?array {
		$prepared = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE type = %s AND slug = %s AND created_at >= %s ORDER BY created_at DESC, id DESC LIMIT 1',
			$this->table,
			$type,
			$slug,
			gmdate( 'Y-m-d H:i:s', $since_ts )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The auto-update email is composed in the same request as the update it reports on, so a cached row would be the wrong one; $prepared was built by prepare() on the line above, not concatenated.
		$row = $this->wpdb->get_row( $prepared, ARRAY_A );

		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * Build the WHERE clause and its prepare() values (table name first).
	 *
	 * @param array<string,mixed> $filters See `query()`.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function where( array $filters ): array {
		$where  = array( '1=1' );
		$values = array( $this->table );

		foreach ( self::EXACT_FILTERS as $key ) {
			if ( isset( $filters[ $key ] ) && '' !== $filters[ $key ] ) {
				$where[]  = "{$key} = %s";
				$values[] = (string) $filters[ $key ];
			}
		}

		if ( isset( $filters['since'] ) ) {
			$where[]  = 'created_at >= %s';
			$values[] = gmdate( 'Y-m-d H:i:s', (int) $filters['since'] );
		}

		if ( isset( $filters['until'] ) ) {
			$where[]  = 'created_at <= %s';
			$values[] = gmdate( 'Y-m-d H:i:s', (int) $filters['until'] );
		}

		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * JSON-encode the JSON columns before a write, leaving an explicit null
	 * as null.
	 *
	 * @param array<string,mixed> $row Row to write.
	 * @return array<string,mixed>
	 */
	private static function encode( array $row ): array {
		foreach ( self::JSON_COLUMNS as $column ) {
			if ( array_key_exists( $column, $row ) && null !== $row[ $column ] && ! is_string( $row[ $column ] ) ) {
				$row[ $column ] = wp_json_encode( $row[ $column ] );
			}
		}

		return $row;
	}

	/**
	 * JSON-decode the JSON columns after a read. A column that isn't valid
	 * JSON decodes to null rather than throwing - a truncated longtext should
	 * lose one field on the History screen, not fatal the page.
	 *
	 * @param array<string,mixed> $row Row as read.
	 * @return array<string,mixed>
	 */
	private static function decode( array $row ): array {
		foreach ( self::JSON_COLUMNS as $column ) {
			if ( ! array_key_exists( $column, $row ) ) {
				continue;
			}

			if ( null === $row[ $column ] || '' === $row[ $column ] ) {
				$row[ $column ] = null;
				continue;
			}

			$decoded        = json_decode( (string) $row[ $column ], true );
			$row[ $column ] = is_array( $decoded ) ? $decoded : null;
		}

		return $row;
	}
}
