<?php
/**
 * Pure rollback-attribution rules: which updated package caused a fatal.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * On a hard failure, the engine (Task 11) needs to know which package to
 * roll back. No `$wpdb`: `attribute()` only looks at the fatal detail
 * `Probe_Result::parse()` reported, the list of packages this run updated
 * and the plugin and theme directories WordPress reports.
 */
class Attribution {

	/**
	 * Resolve a plugin/theme file path to the package that owns it.
	 *
	 * The file must sit in a folder directly under the plugins directory or
	 * a registered theme root, read from WordPress itself (`Paths`, the
	 * registered theme directories and `get_theme_root()`), so a site that
	 * moved its content directory is attributed correctly. The path may be
	 * absolute or relative to the WordPress root, with either slash
	 * direction.
	 *
	 * @param string                                   $file    Absolute or root-relative file path.
	 * @param array<int,array{0:string,1:string}>|null $roots   `[type, directory]` pairs; defaults to `roots()`.
	 * @param string|null                              $abspath WordPress root; defaults to `Paths::core_root()`.
	 * @return array{type:string,slug:string}|null
	 */
	public static function package_from_path( string $file, ?array $roots = null, ?string $abspath = null ): ?array {
		$located = self::locate( $file, $roots, $abspath );

		if ( null === $located ) {
			return null;
		}

		$slash = strpos( $located['rest'], '/' );

		if ( false === $slash || 0 === $slash ) {
			return null;
		}

		return array(
			'type' => $located['type'],
			'slug' => substr( $located['rest'], 0, $slash ),
		);
	}

	/**
	 * Find the plugin or theme root a path sits under.
	 *
	 * @param string                                   $file    Absolute or root-relative file path.
	 * @param array<int,array{0:string,1:string}>|null $roots   `[type, directory]` pairs; defaults to `roots()`.
	 * @param string|null                              $abspath WordPress root; defaults to `Paths::core_root()`.
	 * @return array{type:string,rest:string,root:string}|null The root's type, the path below it, and the root as matched.
	 */
	public static function locate( string $file, ?array $roots = null, ?string $abspath = null ): ?array {
		$path = self::normalise( $file );

		if ( '' === $path ) {
			return null;
		}

		$base       = rtrim( self::normalise( null !== $abspath ? $abspath : Paths::core_root() ), '/' ) . '/';
		$candidates = array();

		foreach ( null !== $roots ? $roots : self::roots() as $root ) {
			$dir = rtrim( self::normalise( (string) $root[1] ), '/' );

			if ( '' === $dir ) {
				continue;
			}

			$dir         .= '/';
			$candidates[] = array( (string) $root[0], $dir );

			if ( '/' !== $base && str_starts_with( $dir, $base ) && strlen( $dir ) > strlen( $base ) ) {
				$candidates[] = array( (string) $root[0], substr( $dir, strlen( $base ) ) );
			}

			// PHP reports a fatal under the REAL path. When the plugins or
			// themes directory is a symlink, that is not the path WordPress
			// names it by.
			$real = realpath( rtrim( $dir, '/' ) );

			if ( is_string( $real ) && '' !== $real ) {
				$real = rtrim( self::normalise( $real ), '/' ) . '/';

				if ( $real !== $dir ) {
					$candidates[] = array( (string) $root[0], $real );
				}
			}
		}

		// Longest prefix first, so a theme root nested inside another root wins.
		usort(
			$candidates,
			static function ( array $a, array $b ): int {
				return strlen( $b[1] ) <=> strlen( $a[1] );
			}
		);

		foreach ( $candidates as $candidate ) {
			if ( str_starts_with( $path, $candidate[1] ) ) {
				return array(
					'type' => $candidate[0],
					'rest' => substr( $path, strlen( $candidate[1] ) ),
					'root' => $candidate[1],
				);
			}
		}

		return null;
	}

	/**
	 * The plugins directory and every registered theme root, as
	 * `[type, directory]` pairs.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function roots(): array {
		$roots = array( array( 'plugin', Paths::plugins_root() ) );

		$theme_dirs = isset( $GLOBALS['wp_theme_directories'] ) ? (array) $GLOBALS['wp_theme_directories'] : array();

		// get_theme_root() runs the `theme_root` filter, which can belong to
		// the very update being watched. If it throws, only the default theme
		// root is lost; the fatal is still recorded.
		try {
			if ( function_exists( 'get_theme_root' ) ) {
				$theme_dirs[] = get_theme_root();
			}
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
		}

		foreach ( array_unique( array_map( 'strval', $theme_dirs ) ) as $dir ) {
			$roots[] = array( 'theme', $dir );
		}

		return $roots;
	}

	/**
	 * Forward slashes, no repeated slashes, upper-case drive letter.
	 *
	 * @param string $path Path.
	 */
	public static function normalise( string $path ): string {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return wp_normalize_path( trim( $path ) );
		}

		$path = (string) preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', trim( $path ) ) );

		return ':' === substr( $path, 1, 1 ) ? ucfirst( $path ) : $path;
	}

	/**
	 * Attribute a fatal to the package most likely responsible.
	 *
	 * - No fatal at all: nothing to attribute.
	 * - The fatal's own file resolves to a package this run updated: `direct`.
	 * - Otherwise, a message shape that only happens when code is missing
	 *   entirely (an undefined function/method, a class/interface that
	 *   can't be found, a redeclare collision) points at the newest updated
	 *   package - the one most likely to have dropped a dependency another
	 *   package needed: `dependent`.
	 * - Anything else: `unknown`, but still names the fatal's own package
	 *   (if any) as `attributed_to` so the UI can show where the fatal was,
	 *   even though it can't say which update caused it.
	 *
	 * @param array{type?:string,message?:string,file?:string,line?:int}|null $fatal            `Probe_Result::parse()`'s `fatal` detail.
	 * @param array<int,array{type:string,slug:string}>                       $updated_packages Packages this run updated, oldest first.
	 * @return array{attributed_to:?string,type:?string,strategy:string}
	 */
	public static function attribute( ?array $fatal, array $updated_packages ): array {
		if ( null === $fatal ) {
			return array(
				'attributed_to' => null,
				'type'          => null,
				'strategy'      => 'unknown',
			);
		}

		$file    = (string) ( $fatal['file'] ?? '' );
		$message = (string) ( $fatal['message'] ?? '' );
		$package = '' !== $file ? self::package_from_path( $file ) : null;

		if ( null !== $package && self::in_updated_set( $package, $updated_packages ) ) {
			return array(
				'attributed_to' => $package['slug'],
				'type'          => $package['type'],
				'strategy'      => 'direct',
			);
		}

		if ( array() !== $updated_packages && 1 === preg_match( Verdict::DEPENDENT_FATAL_PATTERN, $message ) ) {
			$newest = $updated_packages[ count( $updated_packages ) - 1 ];

			return array(
				'attributed_to' => (string) ( $newest['slug'] ?? '' ),
				'type'          => (string) ( $newest['type'] ?? '' ),
				'strategy'      => 'dependent',
			);
		}

		return array(
			'attributed_to' => null !== $package ? $package['slug'] : null,
			'type'          => null !== $package ? $package['type'] : null,
			'strategy'      => 'unknown',
		);
	}

	/**
	 * Whether a package (matched by type and slug) is in the updated set.
	 *
	 * @param array{type:string,slug:string}             $package          Package to look for.
	 * @param array<int,array{type:string,slug:string}> $updated_packages Packages this run updated.
	 */
	private static function in_updated_set( array $package, array $updated_packages ): bool {
		foreach ( $updated_packages as $updated ) {
			if ( ( $updated['type'] ?? null ) === $package['type'] && ( $updated['slug'] ?? null ) === $package['slug'] ) {
				return true;
			}
		}

		return false;
	}
}
