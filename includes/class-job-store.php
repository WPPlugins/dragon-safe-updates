<?php
/**
 * Job persistence for the safe-update queue.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Job_Store class.
 *
 * Owns the `dsu_jobs`/`dsu_job_log` tables (schema: `Installer::jobs_sql()`/
 * `job_log_sql()`) - adapted from Dragon Migrate's `Job_Store`, whose job
 * queue this one is copied from. Two
 * differences from that copy, both deliberate:
 *
 * - Constructor-injected `\wpdb`, not `global $wpdb`, matching every other
 *   store in this plugin (`Updates_Store`, `Snapshot_Store`, `Versions`), so
 *   it is testable against `FakeWpdb` the same way they are.
 * - `claim()` drops Migrate's batch-size-halving recovery (a fatal mid-batch
 *   there means "retry with a smaller batch"; a Safe Updates queue job has
 *   no batch to shrink - it is always exactly one package per tick).
 * - No `install()` (`Installer` owns the schema) and no `active_filenames()`
 *   (Migrate-specific: nothing here retains a queue job's referenced file).
 */
class Job_Store {

	/**
	 * Job is queued but has not run a tick yet.
	 */
	public const STATUS_PENDING = 'pending';

	/**
	 * Job is mid-run.
	 */
	public const STATUS_RUNNING = 'running';

	/**
	 * Job finished successfully.
	 */
	public const STATUS_COMPLETE = 'complete';

	/**
	 * Job stopped with an error.
	 */
	public const STATUS_FAILED = 'failed';

	/**
	 * Job was cancelled by a user.
	 */
	public const STATUS_CANCELLED = 'cancelled';

	/**
	 * Database object.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Fully-prefixed jobs table name.
	 *
	 * @var string
	 */
	private string $jobs_table;

	/**
	 * Fully-prefixed job log table name.
	 *
	 * @var string
	 */
	private string $log_table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database object.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb       = $wpdb;
		$this->jobs_table = $wpdb->prefix . 'dsu_jobs';
		$this->log_table  = $wpdb->prefix . 'dsu_job_log';
	}

	/**
	 * The jobs table name.
	 *
	 * @return string
	 */
	public function jobs_table(): string {
		return $this->jobs_table;
	}

	/**
	 * The job log table name.
	 *
	 * @return string
	 */
	public function log_table(): string {
		return $this->log_table;
	}

	/**
	 * Create a job.
	 *
	 * @param string               $type   Job type, e.g. `queue`.
	 * @param array<string,mixed> $config Job configuration.
	 * @return int New job ID, or 0 on failure.
	 */
	public function create( string $type, array $config ): int {
		$now = current_time( 'mysql', true );

		$row = array(
			'type'         => $type,
			'status'       => self::STATUS_PENDING,
			'config'       => wp_json_encode( $config ),
			'cursor_state' => wp_json_encode( array() ),
			'created_at'   => $now,
			'updated_at'   => $now,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no core API available.
		$inserted = $this->wpdb->insert( $this->jobs_table, $row, array( '%s', '%s', '%s', '%s', '%s', '%s' ) );

		return $inserted ? (int) $this->wpdb->insert_id : 0;
	}

	/**
	 * Fetch a job.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string,mixed>|null Job row with decoded JSON, or null if not found.
	 */
	public function get( int $job_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table, and job state must never be served stale; the table name is %i-placeholder'd through prepare().
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->jobs_table, $job_id ), ARRAY_A );

		if ( null === $row ) {
			return null;
		}

		$config = json_decode( $row['config'], true );
		$cursor = json_decode( $row['cursor_state'], true );

		$row['config']       = is_array( $config ) ? $config : array();
		$row['cursor_state'] = is_array( $cursor ) ? $cursor : array();

		return $row;
	}

	/**
	 * Update a job.
	 *
	 * @param int                  $job_id Job ID.
	 * @param array<string,mixed> $fields Columns to update. Arrays are JSON encoded.
	 * @return bool
	 */
	public function update( int $job_id, array $fields ): bool {
		$fields = $this->encode_json_fields( $job_id, $fields );

		if ( null === $fields ) {
			return false;
		}

		$fields['updated_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no core API available.
		return false !== $this->wpdb->update( $this->jobs_table, $fields, array( 'id' => $job_id ) );
	}

	/**
	 * Update a job only while it still has a given status.
	 *
	 * This is how a tick's write-back loses to a cancellation racing it: the
	 * cancel flips the status first, this conditional write then matches
	 * nothing, and the caller can see that instead of silently reviving the job.
	 *
	 * @param int                  $job_id Job ID.
	 * @param array<string,mixed> $fields Columns to update. Arrays are JSON encoded.
	 * @param string               $status Status the row must still have.
	 * @return int|false Rows updated, or false on error.
	 */
	public function update_if_status( int $job_id, array $fields, string $status ) {
		$fields = $this->encode_json_fields( $job_id, $fields );

		if ( null === $fields ) {
			return false;
		}

		$fields['updated_at'] = current_time( 'mysql', true );
		$where                = array(
			'id'     => $job_id,
			'status' => $status,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write; a cached read would defeat the point.
		return $this->wpdb->update( $this->jobs_table, $fields, $where );
	}

	/**
	 * Update a job only while this caller still holds its claim.
	 *
	 * `claim()` hands the job to another worker once `locked_until` has
	 * passed, which a tick slower than its lease cannot detect on its own.
	 * Carrying the token means a tick that has been superseded writes
	 * nothing: the new holder's cursor, status and results stand, and the
	 * slow tick is told so instead of quietly overwriting them.
	 *
	 * @param int                 $job_id Job ID.
	 * @param array<string,mixed> $fields Columns to update. Arrays are JSON encoded.
	 * @param string              $token  Token `claim()` returned.
	 * @return int|false Rows updated (0 when the claim has moved on), or false on error.
	 */
	public function update_if_claim( int $job_id, array $fields, string $token ) {
		$fields = $this->encode_json_fields( $job_id, $fields );

		if ( null === $fields ) {
			return false;
		}

		$fields['updated_at'] = current_time( 'mysql', true );
		$where                = array(
			'id'         => $job_id,
			'lock_token' => $token,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write; a cached read would defeat the point.
		return $this->wpdb->update( $this->jobs_table, $fields, $where );
	}

	/**
	 * Push this caller's claim lease further out, without changing hands.
	 *
	 * Called immediately before an install, which is the one step of a tick
	 * that can outlast a lease: the lease is sized for the whole tick, and
	 * this restarts that clock so the slow part gets all of it.
	 *
	 * @param int    $job_id        Job ID.
	 * @param string $token         Token `claim()` returned.
	 * @param int    $lease_seconds Seconds from now the new lease expires.
	 * @return bool Whether this caller still holds the claim.
	 */
	public function renew_claim( int $job_id, string $token, int $lease_seconds ): bool {
		$until = gmdate( 'Y-m-d H:i:s', time() + $lease_seconds );
		$sql   = 'UPDATE %i SET locked_until = %s WHERE id = %d AND lock_token = %s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Conditional renewal of this caller's own claim; every placeholder is filled by prepare().
		$this->wpdb->query( $this->wpdb->prepare( $sql, $this->jobs_table, $until, $job_id, $token ) );

		// Read back rather than counting affected rows: a renewal landing in
		// the same second writes an identical value, which matches nothing.
		return $this->holds_claim( $job_id, $token );
	}

	/**
	 * JSON-encode a fields array's array values, logging and refusing the
	 * write if any value cannot be encoded.
	 *
	 * @param int                  $job_id Job ID, for the log line.
	 * @param array<string,mixed> $fields Fields to encode.
	 * @return array<string,mixed>|null Encoded fields, or null on failure.
	 */
	private function encode_json_fields( int $job_id, array $fields ): ?array {
		foreach ( $fields as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			$encoded = wp_json_encode( $value );

			// A cursor/config that cannot be encoded must not be written as an
			// empty value: the job would restart the same package every tick
			// and never progress.
			if ( false === $encoded ) {
				$this->log(
					$job_id,
					__( 'The job state could not be saved, so the job was stopped.', 'dragon-safe-updates' ),
					'error'
				);

				return null;
			}

			$fields[ $key ] = $encoded;
		}

		return $fields;
	}

	/**
	 * Append a line to a job's log.
	 *
	 * @param int                  $job_id  Job ID.
	 * @param string               $message Log message.
	 * @param string               $level   Severity: info, warning or error.
	 * @param array<string,mixed> $context Optional structured context.
	 */
	public function log( int $job_id, string $message, string $level = 'info', array $context = array() ): void {
		$row = array(
			'job_id'     => $job_id,
			'level'      => $level,
			'message'    => $message,
			'context'    => $context ? wp_json_encode( $context ) : null,
			'created_at' => current_time( 'mysql', true ),
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, no core API available.
		$this->wpdb->insert( $this->log_table, $row, array( '%d', '%s', '%s', '%s', '%s' ) );
	}

	/**
	 * Get a job's log lines, newest first.
	 *
	 * @param int $job_id Job ID.
	 * @param int $limit  Maximum lines to return.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_log( int $job_id, int $limit = 200 ): array {
		$sql = 'SELECT * FROM %i WHERE job_id = %d ORDER BY id DESC LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table, and log output must reflect the running job; every placeholder is filled by prepare().
		return (array) $this->wpdb->get_results( $this->wpdb->prepare( $sql, $this->log_table, $job_id, $limit ), ARRAY_A );
	}

	/**
	 * Claim a job for one tick.
	 *
	 * The AJAX endpoint is not serialised even though the admin screen ticks
	 * in sequence: two browser tabs or a retrying request could both tick
	 * the same job at once, read the same config and start the same package
	 * twice. The claim is a single
	 * conditional UPDATE, so exactly one caller can win it.
	 *
	 * @param int $job_id        Job ID.
	 * @param int $lease_seconds How long the claim is held before it can be retaken.
	 * @return string|null The claim token, or null if another caller holds it.
	 */
	public function claim( int $job_id, int $lease_seconds = 300 ): ?string {
		$now   = current_time( 'mysql', true );
		$until = gmdate( 'Y-m-d H:i:s', time() + $lease_seconds );
		$token = bin2hex( random_bytes( 16 ) );
		$sql   = 'UPDATE %i SET locked_until = %s, lock_token = %s WHERE id = %d AND ( locked_until IS NULL OR locked_until < %s )';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Atomic claim; a cached read would defeat the point; every placeholder is filled by prepare().
		$claimed = $this->wpdb->query( $this->wpdb->prepare( $sql, $this->jobs_table, $until, $token, $job_id, $now ) );

		return 1 === (int) $claimed ? $token : null;
	}

	/**
	 * Release a claim, but only if this caller still holds it.
	 *
	 * The token matters. A tick that overran its lease has its lock taken by
	 * another worker; without checking ownership, the slow one would then
	 * release the new holder's lock on its way out and let a third worker in
	 * while the second is still mid-install.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $token  Token returned by claim().
	 */
	public function release( int $job_id, string $token ): void {
		$sql = 'UPDATE %i SET locked_until = NULL, lock_token = NULL WHERE id = %d AND lock_token = %s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table, no core API available; every placeholder is filled by prepare().
		$this->wpdb->query( $this->wpdb->prepare( $sql, $this->jobs_table, $job_id, $token ) );
	}

	/**
	 * Whether this caller still holds the claim on a job.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $token  Token returned by claim().
	 * @return bool
	 */
	public function holds_claim( int $job_id, string $token ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Lock ownership must never be read from cache; every placeholder is filled by prepare().
		$held = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT lock_token FROM %i WHERE id = %d', $this->jobs_table, $job_id ) );

		return is_string( $held ) && hash_equals( $held, $token );
	}

	/**
	 * Get the most recent jobs.
	 *
	 * @param int $limit Maximum jobs to return.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_jobs( int $limit = 25 ): array {
		$sql = 'SELECT * FROM %i ORDER BY id DESC LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table, and a running job's progress must not be served stale; every placeholder is filled by prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $this->jobs_table, $limit ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Remove finished jobs (and their log lines) after a retention period.
	 *
	 * Jobs are operational history, not content: every queue run adds a row
	 * with a LONGTEXT config blob that has no value once the job is done. 60
	 * days keeps plenty of history for support questions.
	 *
	 * @param int $older_than_seconds Age at which a finished job is dropped.
	 * @return int Jobs removed.
	 */
	public function prune_finished( int $older_than_seconds = 5184000 ): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $older_than_seconds );
		$sql    = 'SELECT id FROM %i WHERE status IN ( %s, %s, %s ) AND updated_at < %s LIMIT 500';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table housekeeping; every placeholder is filled by prepare().
		$ids = $this->wpdb->get_col( $this->wpdb->prepare( $sql, $this->jobs_table, self::STATUS_COMPLETE, self::STATUS_FAILED, self::STATUS_CANCELLED, $cutoff ) );

		if ( empty( $ids ) ) {
			return 0;
		}

		$ids          = array_map( 'intval', $ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $placeholders is only %d markers, and every value it stands for is filled by prepare().
		self::pruned( $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM %i WHERE job_id IN ( {$placeholders} )", array_merge( array( $this->log_table ), $ids ) ) ), 'the log lines of finished jobs' );
		$removed = self::pruned( $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM %i WHERE id IN ( {$placeholders} )", array_merge( array( $this->jobs_table ), $ids ) ) ), 'finished jobs' );
		// phpcs:enable

		return $removed;
	}

	/**
	 * Delete log lines whose job no longer exists. `prune_finished()` removes
	 * a job's lines with the job, but a job row deleted any other way - or a
	 * prune interrupted between its two statements - strands them for good.
	 *
	 * @return int Lines removed.
	 */
	public function prune_orphan_log(): int {
		// `job_id = 0` is the engine's own error trail, which belongs to no
		// job by design. It is aged out below instead of being deleted daily.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Housekeeping on this plugin's own tables; both names are %i-placeholder'd through prepare().
		$removed = self::pruned( $this->wpdb->query( $this->wpdb->prepare( 'DELETE l FROM %i l LEFT JOIN %i j ON j.id = l.job_id WHERE j.id IS NULL AND l.job_id > 0', $this->log_table, $this->jobs_table ) ), 'log lines whose job is gone' );

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::ENGINE_LOG_MAX_AGE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Housekeeping on this plugin's own table; every placeholder is filled by prepare().
		$removed += self::pruned( $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE job_id = 0 AND created_at < %s', $this->log_table, $cutoff ) ), 'engine log lines past their age' );

		return $removed;
	}

	/**
	 * How long a line the engine logged under job 0 is kept.
	 */
	private const ENGINE_LOG_MAX_AGE = 30 * DAY_IN_SECONDS;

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
	 * Mark jobs abandoned: running with no tick for a while (a browser tab
	 * closed mid-queue would otherwise leave a job permanently "running",
	 * holding the run lock forever and telling the user nothing), OR still
	 * `pending` a day after it was created (a job whose first tick never
	 * arrived at all - `start_queue` succeeded but the browser navigated
	 * away, or crashed - would otherwise sit
	 * queued forever with nothing to ever notice it).
	 *
	 * @param int $stale_after_seconds   Seconds of silence before a `running` job is failed.
	 * @param int $pending_after_seconds Age before a `pending` job (never ticked) is failed.
	 * @return int Number of jobs failed.
	 */
	public function fail_stale_jobs( int $stale_after_seconds = 900, int $pending_after_seconds = 86400 ): int {
		$running_cutoff = gmdate( 'Y-m-d H:i:s', time() - $stale_after_seconds );
		$pending_cutoff = gmdate( 'Y-m-d H:i:s', time() - $pending_after_seconds );
		$message        = __( 'Stopped responding and was marked failed.', 'dragon-safe-updates' );
		$sql            = 'UPDATE %i SET status = %s, message = %s WHERE ( status = %s AND updated_at < %s ) OR ( status = %s AND created_at < %s )';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table, no core API available; every placeholder is filled by prepare().
		return (int) $this->wpdb->query( $this->wpdb->prepare( $sql, $this->jobs_table, self::STATUS_FAILED, $message, self::STATUS_RUNNING, $running_cutoff, self::STATUS_PENDING, $pending_cutoff ) );
	}

	/**
	 * Jobs that look abandoned: running with no tick for a while, or queued
	 * and never started.
	 *
	 * @param int $running_after_seconds Silence after which a running job is stale.
	 * @param int $pending_after_seconds Age after which a queued job is abandoned.
	 * @return array<int,array<string,mixed>> Job rows with decoded JSON.
	 */
	public function abandoned_jobs( int $running_after_seconds = 900, int $pending_after_seconds = 86400 ): array {
		$running_cutoff = gmdate( 'Y-m-d H:i:s', time() - $running_after_seconds );
		$pending_cutoff = gmdate( 'Y-m-d H:i:s', time() - $pending_after_seconds );
		$sql            = 'SELECT * FROM %i WHERE ( status = %s AND updated_at < %s ) OR ( status = %s AND created_at < %s ) LIMIT 100';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table housekeeping; every placeholder is filled by prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $this->jobs_table, self::STATUS_RUNNING, $running_cutoff, self::STATUS_PENDING, $pending_cutoff ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		foreach ( $rows as $index => $row ) {
			$config = json_decode( $row['config'], true );
			$cursor = json_decode( $row['cursor_state'], true );

			$rows[ $index ]['config']       = is_array( $config ) ? $config : array();
			$rows[ $index ]['cursor_state'] = is_array( $cursor ) ? $cursor : array();
		}

		return $rows;
	}
}
