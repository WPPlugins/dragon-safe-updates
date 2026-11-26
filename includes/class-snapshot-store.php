<?php
/**
 * Persistence for `dsu_snapshots` rows.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot_Store class.
 *
 * Thin CRUD over the `dsu_snapshots` table (schema: `Installer::tables()`).
 * The only column with structure beyond a plain scalar is `tables`: JSON
 * shaped `{"candidates":[{"name":...,"rows":...,"bytes":...,"update_time":...,
 * "path"|"skipped_reason":...}, ...], "tables_bytes":int, "options_bytes":int}`
 * - see `Snapshot::create()`'s docblock. `tables_bytes`/`options_bytes` live
 * here rather than in dedicated columns because the schema (fixed by
 * `Installer::tables()`) has none for them. Every read here decodes the
 * column back into that array; every write here encodes it.
 */
class Snapshot_Store {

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
		$this->table = $wpdb->prefix . 'dsu_snapshots';
	}

	/**
	 * Insert a snapshot row.
	 *
	 * A refused INSERT leaves `insert_id` as whatever the LAST successful
	 * insert on this connection set, so returning it unchecked would hand
	 * back some other row's id and every later restore, prune and seam call
	 * would act on that row instead.
	 *
	 * @param array<string,mixed> $row Column values; `tables`, when given as
	 *                                  an array, is JSON-encoded here.
	 * @return int The new row's id, or 0 when nothing was recorded.
	 */
	public function insert( array $row ): int {
		if ( false === $this->wpdb->insert( $this->table, self::encode( $row ) ) ) {
			return 0;
		}

		return (int) $this->wpdb->insert_id;
	}

	/**
	 * A single snapshot row, decoded.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A snapshot row read right before a restore must be current, not a cached copy; the table name is %i-placeholder'd through prepare(), not concatenated.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table, $id ), ARRAY_A );

		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * Every snapshot for one package, newest first.
	 *
	 * @param string $type 'plugin' or 'theme'.
	 * @param string $slug Plugin or theme slug.
	 * @return array<int,array<string,mixed>>
	 */
	public function for_package( string $type, string $slug ): array {
		$sql = $this->wpdb->prepare( 'SELECT * FROM %i WHERE type = %s AND slug = %s ORDER BY created_at DESC, id DESC', $this->table, $type, $slug );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A restore/rollback listing must reflect snapshots taken moments ago; $sql was built by prepare() on the line above, not concatenated.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return array_map( array( self::class, 'decode' ), (array) $rows );
	}

	/**
	 * Snapshots matching optional filters, newest first.
	 *
	 * @param array<string,mixed> $filters `type`, `slug` and/or `pinned` to match exactly.
	 * @param int                 $limit   Max rows; 0 for unlimited.
	 * @param int                 $offset  Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public function all( array $filters = array(), int $limit = 0, int $offset = 0 ): array {
		$where  = array( '1=1' );
		$values = array( $this->table );

		foreach ( array( 'type', 'slug' ) as $key ) {
			if ( isset( $filters[ $key ] ) ) {
				$where[]  = "{$key} = %s";
				$values[] = (string) $filters[ $key ];
			}
		}

		if ( isset( $filters['pinned'] ) ) {
			$where[]  = 'pinned = %d';
			$values[] = $filters['pinned'] ? 1 : 0;
		}

		$sql = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY created_at DESC, id DESC';

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$values[] = $limit;
			$values[] = $offset;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Storage accounting and retention pruning both need the live row set; the sniff can't see that $sql's placeholders are all filled via prepare()'s $values array below.
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $values ), ARRAY_A );

		return array_map( array( self::class, 'decode' ), (array) $rows );
	}

	/**
	 * Pin or unpin a snapshot against retention pruning.
	 *
	 * @param int  $id     Row id.
	 * @param bool $pinned New pinned state.
	 * @return bool Whether the write succeeded.
	 */
	public function pin( int $id, bool $pinned ): bool {
		// 0 rows is "already so", not a failure; only false is.
		return false !== $this->wpdb->update( $this->table, array( 'pinned' => $pinned ? 1 : 0 ), array( 'id' => $id ) );
	}

	/**
	 * Total bytes on disk across every snapshot: each row's zip
	 * (`files_bytes`) plus its tables/options dump sizes, stashed in the
	 * `tables` JSON (see the class docblock).
	 *
	 * @return int
	 */
	public function storage_bytes(): int {
		$total = 0;

		foreach ( $this->all() as $row ) {
			$tables = (array) ( $row['tables'] ?? array() );

			$total += (int) ( $row['files_bytes'] ?? 0 );
			$total += (int) ( $tables['tables_bytes'] ?? 0 );
			$total += (int) ( $tables['options_bytes'] ?? 0 );
		}

		return $total;
	}

	/**
	 * Delete a snapshot row. Files are the caller's responsibility -
	 * `Snapshot::delete()` removes them first, then calls this.
	 *
	 * @param int $id Row id.
	 * @return bool Whether the row is gone.
	 */
	public function delete( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Removing this plugin's own bookkeeping row for a snapshot whose files are already gone; the id is %d-placeholder'd through prepare().
		return false !== $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $this->table, $id ) );
	}

	/**
	 * JSON-encode the `tables` column before a write.
	 *
	 * @param array<string,mixed> $row Row to write.
	 * @return array<string,mixed>
	 */
	private static function encode( array $row ): array {
		if ( isset( $row['tables'] ) && is_array( $row['tables'] ) ) {
			$row['tables'] = wp_json_encode( $row['tables'] );
		}

		return $row;
	}

	/**
	 * JSON-decode the `tables` column after a read.
	 *
	 * @param array<string,mixed> $row Row read from the database.
	 * @return array<string,mixed>
	 */
	private static function decode( array $row ): array {
		$tables = $row['tables'] ?? null;

		if ( is_string( $tables ) && '' !== $tables ) {
			$decoded       = json_decode( $tables, true );
			$row['tables'] = is_array( $decoded ) ? $decoded : array();
		} else {
			$row['tables'] = array();
		}

		return $row;
	}
}
