<?php
/**
 * The running WordPress core's own source, as the authority on which option
 * names are core's.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers one question for an automatic rollback: which of these option
 * names does WordPress core itself spell out?
 *
 * `Options_Diff::CORE_OPTIONS` is a snapshot of one WordPress version and can
 * only hold the names its generator could resolve. Core keeps others in class
 * constants, properties, arrays and raw SQL, and grows new ones with every
 * release. So the shipped list is the floor, and the LIVE core is the
 * authority: a candidate name that appears as a quoted string literal
 * anywhere under `wp-includes` or `wp-admin` is never restored unattended
 * (spec 1.7), however it reaches `get_option()`.
 *
 * FAIL SAFE, not fail open. When the pass cannot finish - the budget ran
 * out, a directory or file could not be read, no PHP file was found at all -
 * there is no authority to say "this name is not WordPress's own", so
 * `find()` reports EVERY name as core and `incomplete()` says why. Nothing is
 * thrown, ever: this runs inside the upgrader.
 *
 * One batched pass per set of new names, memoised for the life of the object,
 * which `Rollback` keeps for the whole run.
 */
final class Core_Literals {

	/**
	 * Wall-clock budget for ONE pass, in seconds. Per pass, not per run: a
	 * rollback of several packages makes one pass each, and the fifth package
	 * must not lose its options to the time the first four took. A pass that
	 * does blow its budget still ends the run's scanning (`incomplete()` is
	 * sticky), so a slow disk costs the upgrader one budget, not one each.
	 *
	 * @var float
	 */
	public const BUDGET_SECONDS = 5.0;

	/**
	 * How long a completed pass is remembered. The key already carries the
	 * core version, so this is only a backstop for a core file edited in
	 * place without a version change.
	 */
	private const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Transient key prefix for a completed pass.
	 */
	private const CACHE_PREFIX = 'dragonsafeupdates_core_lit_';

	/**
	 * Directories to read.
	 *
	 * @var string[]
	 */
	private array $dirs;

	/**
	 * Budget in seconds.
	 *
	 * @var float
	 */
	private float $budget;

	/**
	 * Clock, injectable so the budget can be tested without waiting.
	 *
	 * @var callable():float
	 */
	private $clock;

	/**
	 * Lower-cased name => whether core spells it out.
	 *
	 * @var array<string,bool>
	 */
	private array $known = array();

	/**
	 * Whether a pass failed to finish. Sticky for the run.
	 *
	 * @var bool
	 */
	private bool $incomplete = false;

	/**
	 * Passes made over the directories.
	 *
	 * @var int
	 */
	private int $passes = 0;

	/**
	 * PHP files read by the most recent pass.
	 *
	 * @var int
	 */
	private int $files_scanned = 0;

	/**
	 * The core version a completed pass is cached under, or null to do no
	 * caching at all.
	 *
	 * @var string|null
	 */
	private ?string $cache_version;

	/**
	 * Constructor.
	 *
	 * @param string[]      $dirs          Absolute directories to read, recursively.
	 * @param float         $budget        Wall-clock budget for the run, in seconds.
	 * @param callable|null $clock         Returns the time in seconds as a float; defaults to `microtime( true )`.
	 * @param string|null   $cache_version The core version a completed pass is remembered under; null caches nothing.
	 */
	public function __construct( array $dirs, float $budget = self::BUDGET_SECONDS, ?callable $clock = null, ?string $cache_version = null ) {
		$this->dirs          = array_values( array_map( 'strval', $dirs ) );
		$this->budget        = $budget;
		$this->cache_version = $cache_version;
		$this->clock         = $clock ?? static function (): float {
			return microtime( true );
		};
	}

	/**
	 * A scanner over the running site's core, remembering a completed pass
	 * against the version of core it read.
	 */
	public static function for_site(): self {
		return new self(
			array(
				Paths::includes_root(),
				Paths::core_root() . '/wp-admin',
			),
			self::BUDGET_SECONDS,
			null,
			(string) ( $GLOBALS['wp_version'] ?? '' )
		);
	}

	/**
	 * The directories this scanner reads.
	 *
	 * @return string[]
	 */
	public function directories(): array {
		return $this->dirs;
	}

	/**
	 * Whether a pass could not finish, so every answer is "core".
	 */
	public function incomplete(): bool {
		return $this->incomplete;
	}

	/**
	 * Passes made over core so far.
	 */
	public function passes(): int {
		return $this->passes;
	}

	/**
	 * PHP files the most recent pass read.
	 */
	public function files_scanned(): int {
		return $this->files_scanned;
	}

	/**
	 * The transient key a completed pass is remembered under, or null when
	 * this scanner does not cache.
	 *
	 * Keyed on the running core's version (new options arrive with a
	 * release), the directories actually read, and the exact set of names
	 * asked about - a cached answer for one set says nothing about another.
	 *
	 * @param array<int,string> $keys Lower-cased names in this pass.
	 * @return string|null
	 */
	private function cache_key( array $keys ): ?string {
		if ( null === $this->cache_version ) {
			return null;
		}

		sort( $keys );

		return self::CACHE_PREFIX . md5( $this->cache_version . '|' . implode( '|', $this->dirs ) . '|' . implode( ',', $keys ) );
	}

	/**
	 * The subset of `$names` core spells out as a quoted string literal.
	 *
	 * Matching ignores case, because the options table does: `SiteURL` and
	 * `siteurl` are one row.
	 *
	 * @param string[] $names Option names.
	 * @return string[] The names found, in the order given. ALL of them when
	 *                  the scan is incomplete.
	 */
	public function find( array $names ): array {
		$names = array_values( array_filter( array_map( 'strval', $names ), 'strlen' ) );

		if ( array() === $names ) {
			return array();
		}

		if ( $this->incomplete ) {
			return $names;
		}

		$pending = array();

		foreach ( $names as $name ) {
			$key = strtolower( $name );

			if ( isset( $this->known[ $key ] ) ) {
				continue;
			}

			// A quote or a backslash cannot be searched for as a plain
			// literal, so the name cannot be cleared. Treat it as core.
			if ( false !== strpbrk( $key, '\'"\\' ) ) {
				$this->known[ $key ] = true;
				continue;
			}

			$pending[ $key ] = array( "'" . $key . "'", '"' . $key . '"' );
		}

		if ( array() !== $pending ) {
			$cache_key = $this->cache_key( array_keys( $pending ) );
			$cached    = null === $cache_key ? false : get_transient( $cache_key );

			if ( self::cache_answers( $cached, array_keys( $pending ) ) ) {
				foreach ( array_keys( $pending ) as $key ) {
					$this->known[ $key ] = $cached[ $key ];
				}
			} else {
				try {
					$found = $this->pass( $pending );
				} catch ( \Throwable $e ) {
					$found = null;
				}

				if ( null === $found ) {
					$this->incomplete = true;

					return $names;
				}

				$verdicts = array();

				foreach ( array_keys( $pending ) as $key ) {
					$verdicts[ $key ]    = isset( $found[ $key ] );
					$this->known[ $key ] = $verdicts[ $key ];
				}

				// Only a pass that finished is worth remembering: an
				// incomplete one answers "everything is core's", and caching
				// that would make one slow moment permanent.
				if ( null !== $cache_key ) {
					set_transient( $cache_key, $verdicts, self::CACHE_TTL );
				}
			}
		}

		return array_values(
			array_filter(
				$names,
				function ( string $name ): bool {
					return $this->known[ strtolower( $name ) ] ?? true;
				}
			)
		);
	}

	/**
	 * Whether a cached value answers for every name asked about. PURE.
	 *
	 * A name with no verdict in it must never read as "not core": a stale
	 * or foreign value under the key would otherwise clear a name WordPress
	 * spells out. Anything short of a bool for every name means the pass is
	 * made again.
	 *
	 * @param mixed             $cached What the transient held.
	 * @param array<int,string> $keys   Lower-cased names asked about.
	 */
	private static function cache_answers( $cached, array $keys ): bool {
		if ( ! is_array( $cached ) ) {
			return false;
		}

		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $cached ) || ! is_bool( $cached[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One pass over every PHP file, looking for all pending names at once.
	 *
	 * @param array<string,array{0:string,1:string}> $pending Lower-cased name => its two quoted forms.
	 * @return array<string,true>|null Names found, or null when the pass could not finish.
	 */
	private function pass( array $pending ): ?array {
		++$this->passes;

		$this->files_scanned = 0;

		if ( array() === $this->dirs ) {
			return null;
		}

		$found   = array();
		$started = ( $this->clock )();

		foreach ( $this->dirs as $dir ) {
			if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
				return null;
			}

			$files = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
			);

			foreach ( $files as $file ) {
				if ( ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
					continue;
				}

				if ( ( $this->clock )() - $started > $this->budget ) {
					return null;
				}

				$path = $file->getPathname();

				if ( ! is_readable( $path ) ) {
					return null;
				}

				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local core file, and a read that fails is a handled case (the scan is incomplete); nothing here may warn into the upgrader.
				$source = @file_get_contents( $path );

				if ( false === $source ) {
					return null;
				}

				++$this->files_scanned;

				$source = strtolower( $source );

				foreach ( $pending as $key => $needles ) {
					if ( false !== strpos( $source, $needles[0] ) || false !== strpos( $source, $needles[1] ) ) {
						$found[ $key ] = true;
						unset( $pending[ $key ] );
					}
				}

				// Every name is already known to be core: nothing left to learn.
				if ( array() === $pending ) {
					break 2;
				}
			}
		}

		if ( 0 === $this->files_scanned || ( $this->clock )() - $started > $this->budget ) {
			return null;
		}

		return $found;
	}
}
