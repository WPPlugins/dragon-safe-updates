<?php
/**
 * Synchronous table dump/restore.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages here are plain text for History, emails and logs; every place that prints one escapes it there.

/**
 * Table_Dump class.
 *
 * Writes a gzipped SQL dump of a set of tables before an update runs, and
 * replays it on rollback. Unlike Migrate's job-queued exporter/importer, this
 * runs synchronously inside one request: Snapshot only ever dumps a handful
 * of small tables a package owns, never a whole-site export, so the caps
 * (`$per_table_cap`, `$total_cap`, `$seconds`) exist to bail out of anything
 * that turns out to be larger than that assumption, not to page through a
 * long-running job.
 *
 * `restore()` replays a table via a rename-swap, not the dump's own literal
 * DROP-then-CREATE: a live table is renamed to `{table}__dsu_old` first, so
 * a CREATE or INSERT failure never leaves the table missing. See `restore()`
 * for exactly what state a failure leaves the database in.
 */
class Table_Dump {

	/**
	 * Rows fetched per SELECT batch, keyset or offset paged alike.
	 */
	private const BATCH_SIZE = 1000;

	/**
	 * Highest row count the LIMIT/OFFSET fallback will attempt. Offset
	 * pagination re-scans skipped rows on every page, so it gets slower the
	 * further in it gets; past this many rows a composite/no-PK table is
	 * skipped outright rather than dumped partially (a partial dump of a
	 * table is not a safe rollback point).
	 */
	private const OFFSET_FALLBACK_ROW_LIMIT = 200000;

	/**
	 * The marker line `restore()` splits the dump on to find where one
	 * table's statements end and the next one's begin.
	 */
	private const TABLE_MARKER = '-- dsu:table ';

	/**
	 * Marker line appended to a table's block when its dump was abandoned
	 * part way through (the LIMIT/OFFSET fallback hit `OFFSET_FALLBACK_ROW_LIMIT`
	 * with a still-full final page - see `write_rows_by_offset()`).
	 * `restore()` treats any block carrying this marker as absent, because
	 * the statements before it are a known-incomplete row set, not a safe
	 * rollback point.
	 */
	private const ABORT_MARKER = '-- dsu:abort ';

	/**
	 * Suffix `restore()` appends to a table name while it holds the live
	 * table renamed aside during a rename-swap.
	 */
	private const OLD_SUFFIX = '__dsu_old';

	/**
	 * What a statement must open with to rebuild a TABLE. `SHOW CREATE
	 * TABLE` answers for a view too (`CREATE ALGORITHM=... VIEW`), and a
	 * view is not something to fill with INSERTs.
	 */
	private const CREATE_TABLE_PATTERN = '/^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\s/i';

	/**
	 * The one sql_mode flag a replay cannot run under: the dump escapes with
	 * backslashes, which this mode turns into literal characters.
	 */
	private const BACKSLASH_MODE = 'NO_BACKSLASH_ESCAPES';

	/**
	 * Dump a set of tables to a single gzipped SQL file.
	 *
	 * @param \wpdb              $wpdb          Database object.
	 * @param array<int,string>  $tables        Tables to dump.
	 * @param string             $dest_gz       Destination file path.
	 * @param int                $per_table_cap Largest single table size (bytes) to dump.
	 * @param int                $total_cap     Largest combined size (bytes) to dump.
	 * @param int                $seconds       Wall-clock time budget for the whole call.
	 * @param array<string,array{rows:int,bytes:int,update_time:?string}> $status Pre-fetched
	 *        `Table_Detector::status()` map, so this doesn't have to re-query sizes it
	 *        already has. Missing entries are fetched with one `SHOW TABLE STATUS` each.
	 * @return array{dumped:array<int,string>,skipped:array<string,string>,bytes:int}
	 * @throws \RuntimeException When the destination file can't be written in full.
	 */
	public static function dump( \wpdb $wpdb, array $tables, string $dest_gz, int $per_table_cap, int $total_cap, int $seconds, array $status = array() ): array {
		$start = microtime( true );

		$handle = gzopen( $dest_gz, 'wb9' );

		if ( false === $handle ) {
			throw new \RuntimeException( __( 'The table dump file could not be opened.', 'dragon-safe-updates' ) );
		}

		$dumped        = array();
		$skipped       = array();
		$bytes_written = 0;
		$budget_used   = 0;

		foreach ( $tables as $table ) {
			$table = (string) $table;

			if ( microtime( true ) - $start > $seconds ) {
				$skipped[ $table ] = 'timeout';
				continue;
			}

			$table_status = $status[ $table ] ?? self::table_status( $wpdb, $table );
			$size         = (int) ( $table_status['bytes'] ?? 0 );

			if ( $size > $per_table_cap ) {
				$skipped[ $table ] = 'over_table_cap';
				continue;
			}

			if ( $budget_used + $size > $total_cap ) {
				$skipped[ $table ] = 'over_total_cap';
				continue;
			}

			$primary_key = self::single_column_primary_key( $wpdb, $table );

			if ( null === $primary_key ) {
				// The status map's `rows` is SHOW TABLE STATUS's InnoDB estimate,
				// which can under-report by a wide margin; the offset fallback has
				// no keyset to fall back on if it runs past its row cap partway
				// through a table the estimate said was small enough, so this
				// decision needs the real count, not the estimate.
				if ( self::exact_row_count( $wpdb, $table ) > self::OFFSET_FALLBACK_ROW_LIMIT ) {
					$skipped[ $table ] = 'no_primary_key_and_too_many_rows';
					continue;
				}
			}

			$written        = self::write_table( $handle, $wpdb, $table, $primary_key );
			$bytes_written += $written['bytes'];

			if ( 'no_create' === ( $written['reason'] ?? '' ) ) {
				// SHOW CREATE TABLE answered nothing, so the block cannot
				// rebuild the table. It carries the abort marker and is
				// never listed as dumped: a rollback must not reach it.
				$skipped[ $table ] = 'no_create';
				continue;
			}

			if ( $written['aborted'] ) {
				// Rows grew past the cap while this table was being paged (or it
				// landed exactly on the cap - see write_rows_by_offset()): either
				// way this is a known-incomplete dump, not a safe rollback point.
				$skipped[ $table ] = 'no_primary_key_and_too_many_rows';
				continue;
			}

			$budget_used += $size;
			$dumped[]     = $table;
		}

		if ( false === gzclose( $handle ) ) {
			throw new \RuntimeException( __( 'The table dump file could not be closed. The disk may be full.', 'dragon-safe-updates' ) );
		}

		return array(
			'dumped'  => $dumped,
			'skipped' => $skipped,
			'bytes'   => $bytes_written,
		);
	}

	/**
	 * Restore the tables named in `$only_tables` from a dump written by
	 * `dump()`.
	 *
	 * Uses a rename-swap rather than replaying the dump's own literal
	 * `DROP TABLE IF EXISTS` (skipped - see `restore_table()`): a live
	 * target table is renamed to `{table}__dsu_old` before the block's
	 * CREATE/INSERTs run against a fresh `{table}`, and the renamed-aside
	 * original is only dropped once every one of them has succeeded. This
	 * means a table is never left MISSING by a failed restore - CREATE and
	 * INSERT are the only statements that can fail, and both run against
	 * the new table while the original is safely aside.
	 *
	 * On failure, this reverts as far as possible: the broken partial
	 * replacement is dropped and, if a live table existed to begin with,
	 * the original is renamed back. The returned `WP_Error`'s data says
	 * whether that fully succeeded:
	 * - `reverted => true`: the target is back to its pre-restore state -
	 *   the original table restored, or simply absent if there was none.
	 * - `reverted => false`: even the revert's own DROP/RENAME failed. The
	 *   target may be left as a broken partial table or missing entirely,
	 *   and needs manual attention (a rename-away original may still be
	 *   sitting at `{table}__dsu_old`).
	 *
	 * A block carrying an `-- dsu:abort` marker (`dump()` gave up on it
	 * part way through, see `write_rows_by_offset()`) is treated exactly
	 * like a table absent from the dump: skipped, not restored, no error.
	 *
	 * @param \wpdb             $wpdb        Database object.
	 * @param string            $gz          Path to a gzipped dump written by `dump()`.
	 * @param array<int,string> $only_tables Tables to restore; every other `-- dsu:table`
	 *        block in the file is left untouched.
	 * @return true|\WP_Error
	 */
	public static function restore( \wpdb $wpdb, string $gz, array $only_tables ) {
		$contents = self::read_gz( $gz );

		if ( null === $contents ) {
			return new \WP_Error(
				'dragonsafeupdates_restore_failed',
				__( 'The table dump file could not be read.', 'dragon-safe-updates' ),
				array(
					'table'           => null,
					'statement_index' => null,
					'reverted'        => true,
				)
			);
		}

		$splitter = new Sql_Splitter();

		// Looked up (and relaxed) only once a table is really about to be
		// replayed; `false` means "not asked yet".
		$mode = false;

		try {
			foreach ( self::table_blocks( $contents ) as $block ) {
				if ( ! in_array( $block['table'], $only_tables, true ) ) {
					continue;
				}

				if ( self::is_aborted( $block['table'], $block['sql'] ) ) {
					continue;
				}

				$error = self::restore_table( $wpdb, $block['table'], $block['sql'], $splitter, $mode );

				if ( null !== $error ) {
					return $error;
				}
			}
		} finally {
			self::restore_sql_mode( $wpdb, false === $mode ? null : $mode );
		}

		return true;
	}

	/**
	 * Whether a block carries the abort marker `dump()` writes, as a LINE of
	 * its own. PURE.
	 *
	 * Row data can hold the same words (a form entry, a log line), and a
	 * plain substring search would then skip the table and report the
	 * restore as done. `Sql_Writer::value()` escapes every newline, so
	 * nothing inside a value can ever start a line.
	 *
	 * @param string $table Table name.
	 * @param string $sql   The table's block of dump text.
	 */
	private static function is_aborted( string $table, string $sql ): bool {
		return 1 === preg_match( '/^' . preg_quote( self::ABORT_MARKER . $table, '/' ) . '\s*$/m', $sql );
	}

	/**
	 * Take `NO_BACKSLASH_ESCAPES` out of this session's sql_mode for the
	 * length of a replay.
	 *
	 * @param \wpdb $wpdb Database object.
	 * @return string|null The mode to put back, or null when nothing was changed.
	 */
	private static function relax_sql_mode( \wpdb $wpdb ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The session's live mode is the whole question.
		$mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );

		if ( ! is_string( $mode ) || false === stripos( $mode, self::BACKSLASH_MODE ) ) {
			return null;
		}

		$kept = array();

		foreach ( explode( ',', $mode ) as $flag ) {
			if ( '' !== trim( $flag ) && 0 !== strcasecmp( trim( $flag ), self::BACKSLASH_MODE ) ) {
				$kept[] = trim( $flag );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session-scoped, and put back in restore_sql_mode().
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', implode( ',', $kept ) ) );

		return $mode;
	}

	/**
	 * Hand the session's sql_mode back as it was found.
	 *
	 * @param \wpdb       $wpdb Database object.
	 * @param string|null $mode What `relax_sql_mode()` returned.
	 */
	private static function restore_sql_mode( \wpdb $wpdb, ?string $mode ): void {
		if ( null === $mode ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See relax_sql_mode().
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $mode ) );
	}

	/**
	 * Restore one table's block via a rename-swap.
	 *
	 * @param \wpdb        $wpdb     Database object.
	 * @param string       $table    Table name.
	 * @param string       $sql      This table's block of dump text (its own
	 *                                DROP/CREATE/INSERT statements).
	 * @param Sql_Splitter $splitter Splitter, shared across tables.
	 * @param string|null|false $mode The session's sql_mode to put back afterwards: false until
	 *                                the first table that is really replayed asks for it.
	 * @return \WP_Error|null Null on success.
	 */
	private static function restore_table( \wpdb $wpdb, string $table, string $sql, Sql_Splitter $splitter, &$mode = false ): ?\WP_Error {
		$old   = $table . self::OLD_SUFFIX;
		$split = $splitter->split( $sql );

		// A chunk the splitter could not get through yields no statements at
		// all, so this would otherwise read as "the dump holds no CREATE" -
		// true, but for the wrong reason, and worth saying plainly.
		if ( ! empty( $split['failed'] ) ) {
			return self::restore_failed( $table, null, true, __( 'The dump for this table could not be read, so it was left as it is.', 'dragon-safe-updates' ) );
		}

		$statements = $split['statements'];

		// Checked BEFORE anything is renamed aside. A block with no CREATE
		// rebuilds nothing: the live table would be moved away, nothing put
		// in its place, and the success path would then drop the original.
		if ( ! isset( $statements[1] ) || 1 !== preg_match( self::CREATE_TABLE_PATTERN, (string) $statements[1] ) ) {
			return self::restore_failed( $table, null, true, __( 'The dump holds no CREATE TABLE statement for this table, so it was left as it is.', 'dragon-safe-updates' ) );
		}

		if ( false === $mode ) {
			$mode = self::relax_sql_mode( $wpdb );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must know whether there is a live table to rename aside before replacing it.
		$existed = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		if ( $existed ) {
			// A stale `__dsu_old` can only be left by a previous restore that
			// failed before its own success-path cleanup ran; clear it first so
			// the rename below can't collide with it.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old ) ) ) {
				return self::restore_failed( $table, null, true, (string) $wpdb->last_error );
			}

			// Nothing has changed yet if this fails - the target is untouched.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			if ( false === $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $old ) ) ) {
				return self::restore_failed( $table, null, true, (string) $wpdb->last_error );
			}
		}

		foreach ( $statements as $index => $statement ) {
			if ( 0 === $index ) {
				// The block's own DROP TABLE IF EXISTS: superseded by the rename
				// above (or unneeded, when the table didn't exist to begin with).
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Replaying a dump this plugin wrote itself (CREATE/INSERT text produced by Sql_Writer/SHOW CREATE TABLE), not a query built from a request.
			if ( false === $wpdb->query( $statement ) ) {
				$message  = (string) $wpdb->last_error;
				$reverted = self::revert( $wpdb, $table, $old, $existed );

				return self::restore_failed( $table, $index, $reverted, $message );
			}
		}

		if ( $existed ) {
			// Best-effort: a leftover `__dsu_old` is harmless (the next restore's
			// own stale-cleanup step above removes it) and not worth failing an
			// otherwise-successful restore over.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old ) );
		}

		return null;
	}

	/**
	 * Undo a failed restore attempt as far as possible: drop the broken
	 * partial replacement and, if a live table was renamed aside at the
	 * start, rename the original back into place.
	 *
	 * @param \wpdb  $wpdb    Database object.
	 * @param string $table   Target table name.
	 * @param string $old     The `{$table}__dsu_old` name it was renamed to.
	 * @param bool   $existed Whether a live table was renamed aside at the start.
	 * @return bool Whether the database was left in its pre-restore state.
	 */
	private static function revert( \wpdb $wpdb, string $table, string $old, bool $existed ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the broken partial replacement.
		$dropped = false !== $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );

		if ( ! $existed ) {
			return $dropped;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Putting the original back.
		$renamed_back = false !== $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $table ) );

		return $dropped && $renamed_back;
	}

	/**
	 * Build the `WP_Error` `restore()`/`restore_table()` return on failure.
	 *
	 * @param string   $table           Table name.
	 * @param int|null $statement_index Index of the failed statement (within
	 *                                   the block's full statement list, so 0
	 *                                   is always the skipped DROP), or null
	 *                                   when the failure happened before any
	 *                                   statement ran.
	 * @param bool     $reverted        Whether the database was left in its
	 *                                   pre-restore state.
	 * @param string   $message         `$wpdb->last_error`.
	 * @return \WP_Error
	 */
	private static function restore_failed( string $table, ?int $statement_index, bool $reverted, string $message ): \WP_Error {
		// A syntax error quotes the statement it choked on, and the
		// statement is row data. The message goes to History and into an
		// email, so it is cut where the quotation starts.
		$near = stripos( $message, " near '" );

		if ( false !== $near ) {
			$message = rtrim( substr( $message, 0, $near ) );
		}

		return new \WP_Error(
			'dragonsafeupdates_restore_failed',
			$message,
			array(
				'table'           => $table,
				'statement_index' => $statement_index,
				'reverted'        => $reverted,
			)
		);
	}

	/**
	 * Write one table's `-- dsu:table` header, DROP, CREATE and INSERT
	 * statements.
	 *
	 * @param resource    $handle      Open gzip stream.
	 * @param \wpdb       $wpdb        Database object.
	 * @param string      $table       Table name.
	 * @param string|null $primary_key Single-column primary key, or null to page by offset.
	 * @return array{bytes:int,aborted:bool,reason?:string}
	 */
	private static function write_table( $handle, \wpdb $wpdb, string $table, ?string $primary_key ): array {
		$written  = self::gzwrite_checked( $handle, self::TABLE_MARKER . $table . "\n" );
		$written += self::gzwrite_checked( $handle, 'DROP TABLE IF EXISTS ' . Sql_Writer::identifier( $table ) . ";\n" );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE TABLE reads the schema to reproduce it in the dump; it changes nothing.
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );

		if ( ! isset( $create[1] ) || ! is_string( $create[1] ) || 1 !== preg_match( self::CREATE_TABLE_PATTERN, $create[1] ) ) {
			$written += self::gzwrite_checked( $handle, self::ABORT_MARKER . $table . "\n" );

			return array(
				'bytes'   => $written,
				'aborted' => true,
				'reason'  => 'no_create',
			);
		}

		$written += self::gzwrite_checked( $handle, $create[1] . ";\n" );

		if ( null === $primary_key ) {
			$rows     = self::write_rows_by_offset( $handle, $wpdb, $table );
			$written += $rows['bytes'];
			$aborted  = $rows['aborted'];
		} else {
			$written += self::write_rows_by_keyset( $handle, $wpdb, $table, $primary_key );
			$aborted  = false;
		}

		if ( $aborted ) {
			$written += self::gzwrite_checked( $handle, self::ABORT_MARKER . $table . "\n" );
		}

		return array(
			'bytes'   => $written,
			'aborted' => $aborted,
		);
	}

	/**
	 * Page through a table's rows by primary key, the cheap path: no OFFSET
	 * re-scan, so it stays fast regardless of how far in it gets.
	 *
	 * @param resource $handle Open gzip stream.
	 * @param \wpdb    $wpdb   Database object.
	 * @param string   $table  Table name.
	 * @param string   $primary_key Single-column primary key.
	 * @return int Bytes written.
	 */
	private static function write_rows_by_keyset( $handle, \wpdb $wpdb, string $table, string $primary_key ): int {
		$written = 0;
		$last    = null;

		do {
			if ( null === $last ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live rows being dumped.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i LIMIT %d', $table, $primary_key, self::BATCH_SIZE ), ARRAY_A );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live rows being dumped.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i LIMIT %d', $table, $primary_key, $last, $primary_key, self::BATCH_SIZE ), ARRAY_A );
			}

			if ( array() === $rows ) {
				break;
			}

			$written += self::gzwrite_checked( $handle, Sql_Writer::insert( $table, array_keys( $rows[0] ), $rows ) );

			$fetched = count( $rows );
			$last    = $rows[ $fetched - 1 ][ $primary_key ] ?? null;
		} while ( self::BATCH_SIZE === $fetched && null !== $last );

		return $written;
	}

	/**
	 * Page through a table's rows by LIMIT/OFFSET, for a composite or
	 * missing primary key. Bounded to exactly `OFFSET_FALLBACK_ROW_LIMIT`
	 * rows (`OFFSET_FALLBACK_ROW_LIMIT / BATCH_SIZE` batches); the caller
	 * only reaches here once an exact `COUNT(*)` has confirmed the table
	 * was within that bound, but rows can still be inserted while this
	 * runs, so `aborted` in the return value is true when the last batch
	 * fetched was still a full page AND the bound was reached - meaning
	 * this dump cannot tell whether more rows exist past it. The caller
	 * must not treat an aborted dump as a safe rollback point.
	 *
	 * @param resource $handle Open gzip stream.
	 * @param \wpdb    $wpdb   Database object.
	 * @param string   $table  Table name.
	 * @return array{bytes:int,aborted:bool}
	 */
	private static function write_rows_by_offset( $handle, \wpdb $wpdb, string $table ): array {
		$written = 0;
		$offset  = 0;
		$fetched = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the live rows being dumped.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $table, self::BATCH_SIZE, $offset ), ARRAY_A );

			if ( array() === $rows ) {
				break;
			}

			$written += self::gzwrite_checked( $handle, Sql_Writer::insert( $table, array_keys( $rows[0] ), $rows ) );

			$fetched = count( $rows );
			$offset += self::BATCH_SIZE;
		} while ( self::BATCH_SIZE === $fetched && $offset < self::OFFSET_FALLBACK_ROW_LIMIT );

		return array(
			'bytes'   => $written,
			'aborted' => self::BATCH_SIZE === $fetched && $offset >= self::OFFSET_FALLBACK_ROW_LIMIT,
		);
	}

	/**
	 * Write to the gzip stream, failing loudly rather than silently
	 * producing a truncated dump a rollback would then restore from.
	 *
	 * @param resource $handle Open gzip stream.
	 * @param string   $text   Text to write.
	 * @return int Bytes written.
	 * @throws \RuntimeException When the write is short or fails outright.
	 */
	private static function gzwrite_checked( $handle, string $text ): int {
		if ( '' === $text ) {
			return 0;
		}

		$written = gzwrite( $handle, $text );

		if ( false === $written || $written < strlen( $text ) ) {
			gzclose( $handle );

			throw new \RuntimeException( __( 'The table dump could not be written in full. The disk may be full.', 'dragon-safe-updates' ) );
		}

		return $written;
	}

	/**
	 * A single table's row count and size, for a table missing from the
	 * caller-supplied status map.
	 *
	 * @param \wpdb  $wpdb  Database object.
	 * @param string $table Table name.
	 * @return array{rows:int,bytes:int}
	 */
	private static function table_status( \wpdb $wpdb, string $table ): array {
		// LIKE takes a value, not an identifier: %s, not %i.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live size is exactly what the cap check needs.
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );

		return array(
			'rows'  => (int) ( $row['Rows'] ?? 0 ),
			'bytes' => (int) ( $row['Data_length'] ?? 0 ) + (int) ( $row['Index_length'] ?? 0 ),
		);
	}

	/**
	 * The table's real row count, for the one decision that can't tolerate
	 * `SHOW TABLE STATUS`'s InnoDB estimate: whether the LIMIT/OFFSET
	 * fallback (no usable primary key) can dump the whole table within
	 * `OFFSET_FALLBACK_ROW_LIMIT` rows.
	 *
	 * @param \wpdb  $wpdb  Database object.
	 * @param string $table Table name.
	 * @return int
	 */
	private static function exact_row_count( \wpdb $wpdb, string $table ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An exact count; the SHOW TABLE STATUS estimate is not safe for this decision (see caller).
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	/**
	 * The table's single-column PRIMARY KEY, or null when it has none or a
	 * composite one.
	 *
	 * @param \wpdb  $wpdb  Database object.
	 * @param string $table Table name.
	 * @return string|null
	 */
	private static function single_column_primary_key( \wpdb $wpdb, string $table ): ?string {
		// The 'PRIMARY' literal names a key, not a value from a request, so it
		// needs no placeholder of its own.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema read, no core API available.
		$keys = (array) $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", $table ), ARRAY_A );

		$columns = array();

		foreach ( $keys as $key ) {
			// A row missing either field can't be trusted to order correctly among
			// the others; treating it as "no usable single-column key" is safer
			// than defaulting its position to 0, which would collapse a composite
			// key onto one slot and send it down the keyset path as if it were
			// single-column.
			if ( ! isset( $key['Seq_in_index'], $key['Column_name'] ) ) {
				return null;
			}

			$columns[ (int) $key['Seq_in_index'] ] = (string) $key['Column_name'];
		}

		ksort( $columns );

		return 1 === count( $columns ) ? reset( $columns ) : null;
	}

	/**
	 * Read a whole gzip file into memory.
	 *
	 * @param string $gz Path to the gzip file.
	 * @return string|null Null when the file can't be opened or read.
	 */
	private static function read_gz( string $gz ): ?string {
		$handle = gzopen( $gz, 'rb' );

		if ( false === $handle ) {
			return null;
		}

		$contents = '';

		while ( ! gzeof( $handle ) ) {
			$chunk = gzread( $handle, 1048576 );

			if ( false === $chunk ) {
				gzclose( $handle );

				return null;
			}

			$contents .= $chunk;
		}

		gzclose( $handle );

		return $contents;
	}

	/**
	 * Split dump text into per-table blocks on the `-- dsu:table {name}`
	 * markers `write_table()` writes. Splitting happens before
	 * `Sql_Splitter` runs, because the splitter treats `--` lines as
	 * comments and drops them - it has no notion of a table boundary.
	 *
	 * @param string $sql Full dump text.
	 * @return array<int,array{table:string,sql:string}>
	 */
	private static function table_blocks( string $sql ): array {
		$parts = preg_split( '/^' . preg_quote( self::TABLE_MARKER, '/' ) . '(.+)$/m', $sql, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( false === $parts ) {
			return array();
		}

		$blocks = array();
		$total  = count( $parts );

		for ( $i = 1; $i < $total; $i += 2 ) {
			$blocks[] = array(
				'table' => trim( (string) $parts[ $i ] ),
				'sql'   => (string) ( $parts[ $i + 1 ] ?? '' ),
			);
		}

		return $blocks;
	}
}
