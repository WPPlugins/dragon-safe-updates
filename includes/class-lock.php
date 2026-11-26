<?php
/**
 * The run lock: prevents two safe-update queues running at once.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Lock class.
 *
 * A single option (`dragonsafeupdates_run_lock`, `[ 'name', 'token', 'expires' ]`).
 *
 * `add_option()` is UNSUITABLE for the fast (uncontended) path: core's real
 * implementation is an upsert - `INSERT ... ON DUPLICATE KEY UPDATE
 * option_name = VALUES(option_name), option_value = VALUES(option_value),
 * autoload = VALUES(autoload)` - whose duplicate-key branch OVERWRITES
 * `option_value`. Two callers racing an empty lock can both have their
 * `INSERT` "succeed" (the second as an update), and whichever writes LAST
 * wins, silently replacing whoever the first writer's `add_option()` thought
 * had already won - the exact double-acquire this lock exists to prevent.
 *
 * Exclusion on the fast path instead comes from a raw `INSERT IGNORE`
 * against the unique `option_name` key: MySQL guarantees at most one row can
 * ever exist for that key, so of any number of callers racing an empty lock,
 * exactly one `INSERT IGNORE` actually inserts (`$wpdb->rows_affected === 1`)
 * and every other one silently affects zero rows. A caller that loses the
 * fast path (0 rows affected) falls through to the SAME expired-lock
 * compare-and-swap `acquire()` already used: a raw `$wpdb->update()` whose
 * `WHERE option_value = '<old>'` matches the exact row just read, so of any
 * number of callers racing the SAME expired lock, only the first writer's
 * `UPDATE` matches anything - every later one's `WHERE` no longer matches
 * once the row has changed, and affects zero rows.
 *
 * Both write paths are followed by busting the option caches and reading
 * the row straight back from the database with a prepared `SELECT`, as
 * defence in depth against a backend that reports affected rows loosely.
 *
 * Deliberately not a generic options-table lock: `acquire()`/`release()`/`held()`
 * only ever touch `dragonsafeupdates_run_lock`, so there is exactly one lock
 * this class can be used for.
 */
class Lock {

	/**
	 * The option this lock lives in.
	 */
	public const OPTION = 'dragonsafeupdates_run_lock';

	/**
	 * Database object, needed for the raw insert/compare-and-swap and the
	 * confirm-read after every write.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb Database object.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Try to take the lock.
	 *
	 * @param string $name  Lock name (a caller-chosen label, not itself a key -
	 *                      there is one lock; a mismatched `held()`/`release()`
	 *                      name simply reports "not held"/does nothing).
	 * @param int    $lease Seconds before the lease expires.
	 * @return string|null The token to `release()`/`refresh()` with, or null if
	 *                      the lock is held by someone else and not expired, or
	 *                      if this caller lost a race to take it.
	 */
	public function acquire( string $name, int $lease ): ?string {
		$token = bin2hex( random_bytes( 16 ) );
		$value = array(
			'name'    => $name,
			'token'   => $token,
			'expires' => time() + max( 1, $lease ),
		);

		$won = $this->attempt_insert( $value, $token );

		if ( null !== $won ) {
			return $won;
		}

		$current = get_option( self::OPTION );
		$expires = ( is_array( $current ) && is_numeric( $current['expires'] ?? null ) ) ? (int) $current['expires'] : 0;

		if ( false === $current ) {
			// The row vanished between the failed INSERT IGNORE and this read
			// (released concurrently elsewhere) - one more try at the insert.
			return $this->attempt_insert( $value, $token );
		}

		// A row with no expires (or a non-numeric one) is malformed, not a
		// legitimately-held lock with an infinite lease - it is treated as
		// already expired so it is recoverable via the compare-and-swap below,
		// rather than wedging every future acquire() forever.
		if ( $expires > time() ) {
			return null;
		}

		$updated = $this->wpdb->update(
			$this->wpdb->options,
			array( 'option_value' => maybe_serialize( $value ) ),
			array(
				'option_name'  => self::OPTION,
				'option_value' => maybe_serialize( $current ),
			)
		);

		if ( ! $updated ) {
			return null;
		}

		return $this->confirm( $token );
	}

	/**
	 * The fast, uncontended path: `INSERT IGNORE` against the unique
	 * `option_name` key. Returns the token when this call is the one that
	 * actually inserted the row (`rows_affected === 1`); null when a row
	 * already existed (0 affected) - the caller falls through to the
	 * expired-lock path, never re-attempting this insert against a row it
	 * knows is already there.
	 *
	 * @param array<string,mixed> $value The lock value to insert.
	 * @param string              $token The token this caller is trying to take the lock with.
	 * @return string|null
	 */
	private function attempt_insert( array $value, string $token ): ?string {
		$sql = 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Exclusion comes from INSERT IGNORE against the unique option_name key (add_option() is an upsert and cannot provide this - see the class docblock); every placeholder is filled by prepare().
		$this->wpdb->query( $this->wpdb->prepare( $sql, $this->wpdb->options, self::OPTION, maybe_serialize( $value ), 'off' ) );

		if ( 1 !== (int) $this->wpdb->rows_affected ) {
			return null;
		}

		return $this->confirm( $token );
	}

	/**
	 * After a write, bust the option caches and read the row straight back
	 * from the database, returning the token only if it is genuinely this
	 * caller's write that landed.
	 *
	 * @param string $token The token this caller just tried to write.
	 * @return string|null
	 */
	private function confirm( string $token ): ?string {
		$this->bust_option_caches();

		$sql = 'SELECT option_value FROM %i WHERE option_name = %s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Confirming who actually won a race must read the live row, not a cache; every placeholder is filled by prepare().
		$raw = $this->wpdb->get_var( $this->wpdb->prepare( $sql, $this->wpdb->options, self::OPTION ) );

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$decoded = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Reversing maybe_serialize() on our own plain array (allowed_classes: false, so no object can ever be instantiated); a malformed row (corrupted/foreign data) must read as "not ours", not throw.

		return ( is_array( $decoded ) && ( $decoded['token'] ?? null ) === $token ) ? $token : null;
	}

	/**
	 * Bust every cache layer `get_option()` could otherwise serve a stale
	 * value from, mirroring what core's own option-writing functions do:
	 * the option's own cache key, plus the `alloptions`/`notoptions` caches
	 * an autoload='off' option can still be served through depending on
	 * whether it was ever primed.
	 */
	private function bust_option_caches(): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Release the lock, but only when the caller still holds it.
	 *
	 * The ownership read cannot be trusted on its own: between it and the
	 * write, an expired lease can change hands, and `delete_option()` would
	 * then remove the NEW owner's lock and let two queues run at once -
	 * precisely what this class exists to prevent. So the DELETE carries the
	 * exact row that was read (`WHERE option_value = '<old>'`, the same
	 * compare-and-swap `acquire()` uses) and matches nothing once anyone
	 * else has written.
	 *
	 * @param string $name  Lock name, as passed to `acquire()`.
	 * @param string $token Token `acquire()` returned.
	 */
	public function release( string $name, string $token ): void {
		$current = get_option( self::OPTION );

		if ( ! is_array( $current ) || ( $current['name'] ?? null ) !== $name || ! hash_equals( (string) ( $current['token'] ?? '' ), $token ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A conditional delete is the whole point (see above); delete_option() cannot carry the old value. The caches it would have cleared are busted immediately below.
		$this->wpdb->delete(
			$this->wpdb->options,
			array(
				'option_name'  => self::OPTION,
				'option_value' => maybe_serialize( $current ),
			)
		);

		$this->bust_option_caches();
	}

	/**
	 * Whether a lock with this name is currently held and unexpired.
	 *
	 * @param string $name Lock name.
	 * @return bool
	 */
	public function held( string $name ): bool {
		$current = get_option( self::OPTION );

		return is_array( $current )
			&& ( $current['name'] ?? null ) === $name
			&& (int) ( $current['expires'] ?? 0 ) > time();
	}

	/**
	 * When a currently-held lock's lease runs out, or null when this lock is
	 * not held.
	 *
	 * The lease is long (ten minutes) and a tick that cannot record its
	 * result deliberately keeps the lock, so a dead queue can refuse a
	 * manual rollback for a while with nothing in the UI to release it. The
	 * least a refusal can do is say when the wait ends.
	 *
	 * An expired lease answers null: the next caller takes it over, so there
	 * is no wait to describe.
	 *
	 * @param string $name Lock name.
	 * @return int|null Unix timestamp.
	 */
	public function expires_at( string $name ): ?int {
		$current = get_option( self::OPTION );

		if ( ! is_array( $current ) || ( $current['name'] ?? null ) !== $name ) {
			return null;
		}

		$expires = (int) ( $current['expires'] ?? 0 );

		return $expires > time() ? $expires : null;
	}

	/**
	 * Extend the lease, only when the caller still holds it.
	 *
	 * Same compare-and-swap as `release()`, and for the same reason: an
	 * unconditional `update_option()` would overwrite a new owner's row with
	 * this caller's, and report success while doing it.
	 *
	 * The answer comes from reading the row back, never from the count of
	 * affected rows. Two refreshes landing in the same second write a
	 * byte-identical row, so the UPDATE legitimately matches nothing - and
	 * that is still "yes, you hold this", while a takeover is not. Only the
	 * caller's own token can be on the row afterwards, so a matching token
	 * proves both ownership and that the lease this call wanted is in place.
	 *
	 * @param string $name  Lock name.
	 * @param string $token Token `acquire()` returned.
	 * @param int    $lease Seconds before the new lease expires.
	 * @return bool Whether the caller still holds this lock.
	 */
	public function refresh( string $name, string $token, int $lease ): bool {
		$current = get_option( self::OPTION );

		if ( ! is_array( $current ) || ( $current['name'] ?? null ) !== $name || ! hash_equals( (string) ( $current['token'] ?? '' ), $token ) ) {
			return false;
		}

		$extended            = $current;
		$extended['expires'] = time() + max( 1, $lease );

		$this->wpdb->update(
			$this->wpdb->options,
			array( 'option_value' => maybe_serialize( $extended ) ),
			array(
				'option_name'  => self::OPTION,
				'option_value' => maybe_serialize( $current ),
			)
		);

		return null !== $this->confirm( $token );
	}
}
