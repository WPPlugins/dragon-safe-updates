<?php
/**
 * Change-risk report: compares two directory trees for signals worth a
 * human's attention before/after an update.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Risk_Scanner class.
 *
 * `compare()` is entirely pure - two manifests (`Manifest::for_dir()` shape),
 * two file-text readers, and two header arrays in; a sorted signal report
 * out. No WordPress calls, no filesystem access - the caller supplies both
 * trees' content through the injected `$read_old`/`$read_new` callables, so
 * this is unit-testable with hand-built fixtures alone.
 *
 * `for_dirs()` and `for_zip()` are the only glue: they build the manifests,
 * the header arrays (from the plugin/theme's main file) and the readers from
 * two real directories, or from a directory and a package ZIP read in
 * memory, then apply the `dragonsafeupdates_risk_signals` filter once so
 * every caller - Preview changes, the History row, and the Pro risk-based
 * hold - sees the same, filterable report.
 *
 * The individual per-signal pattern matching lives in `Risk_Rules`, kept
 * separate so this class stays orchestration-only.
 */
class Risk_Scanner {

	/**
	 * Shown on every surface that renders a risk report, per spec: these are
	 * pattern matches, not a verdict.
	 */
	public const DISCLAIMER = 'Heuristic signals, not a malware verdict.';

	/**
	 * Largest new-side file `for_zip()` reads as text: the cap the rules
	 * already apply by size (`Risk_Rules::TEXT_MAX_BYTES`).
	 */
	private const ZIP_TEXT_MAX_BYTES = 1024 * 1024;

	/**
	 * How much of a file `get_file_data()` reads headers from.
	 */
	private const HEADER_BYTES = 8 * 1024;

	/**
	 * The headers `header_change` compares, keyed as `Risk_Rules::HEADER_KEYS`,
	 * with the labels `Risk_Rules::read_headers()` reads them by.
	 *
	 * @var array<string,string>
	 */
	private const HEADER_LABELS = array(
		'Author'          => 'Author',
		'AuthorURI'       => 'Author URI',
		'PluginURI'       => 'Plugin URI',
		'UpdateURI'       => 'Update URI',
		'RequiresWP'      => 'Requires at least',
		'RequiresPHP'     => 'Requires PHP',
		'RequiresPlugins' => 'Requires Plugins',
	);

	/**
	 * Hosts common to nearly every WordPress plugin/theme (core update
	 * checks, W3C doctype/profile URIs, Google Fonts) that never count as a
	 * "new remote host" signal on their own.
	 *
	 * @var array<int,string>
	 */
	public const ALLOWLIST_HOSTS = array(
		'wordpress.org',
		'w3.org',
		'schema.org',
		'gmpg.org',
		'fonts.googleapis.com',
		'fonts.gstatic.com',
	);

	/**
	 * Compare two file trees and report every heuristic risk signal found.
	 *
	 * @param array<string,mixed>  $old_manifest Pre-update manifest (`Manifest::for_dir()` shape).
	 * @param array<string,mixed>  $new_manifest New tree's manifest.
	 * @param callable             $read_old     `fn( string $path ): ?string` - old tree's file text.
	 * @param callable             $read_new     `fn( string $path ): ?string` - new tree's file text.
	 * @param array<string,string> $headers_old  Old plugin/theme headers, keyed as `Risk_Rules::HEADER_KEYS`.
	 * @param array<string,string> $headers_new  New plugin/theme headers, same keys.
	 * @return array{signals:array<int,array{code:string,severity:string,file:string,detail:string}>,max:string,counts:array{added:int,changed:int,removed:int}}
	 */
	public static function compare( array $old_manifest, array $new_manifest, callable $read_old, callable $read_new, array $headers_old, array $headers_new ): array {
		$diff = Manifest::diff( $old_manifest, $new_manifest );

		$counts = array(
			'added'   => count( $diff['added'] ),
			'changed' => count( $diff['changed'] ),
			'removed' => count( $diff['removed'] ),
		);

		$signals = Risk_Rules::header_signals( $headers_old, $headers_new );

		foreach ( array_merge( $diff['added'], $diff['changed'] ) as $path ) {
			$is_added = in_array( $path, $diff['added'], true );

			if ( $is_added && Risk_Rules::is_unexpected_php_path( $path ) ) {
				$signals[] = Risk_Rules::make_signal( 'unexpected_php', 'medium', $path, $path );
			}

			$new_text = Risk_Rules::maybe_read( $read_new, $new_manifest, $path );

			if ( null === $new_text ) {
				continue;
			}

			$old_text = $is_added ? '' : (string) ( Risk_Rules::maybe_read( $read_old, $old_manifest, $path ) ?? '' );

			array_push( $signals, ...Risk_Rules::file_signals( $path, $old_text, $new_text ) );
		}

		array_push( $signals, ...Risk_Rules::new_remote_host_signals( $old_manifest, $new_manifest, $read_old, $read_new, $diff ) );

		$growth = Risk_Rules::growth_signal( $old_manifest, $new_manifest );

		if ( null !== $growth ) {
			$signals[] = $growth;
		}

		if ( 0 !== $counts['added'] || 0 !== $counts['changed'] || 0 !== $counts['removed'] ) {
			$signals[] = Risk_Rules::make_signal(
				'files',
				'info',
				'',
				sprintf(
					/* translators: 1: e.g. "2 added", 2: e.g. "1 changed", 3: e.g. "0 removed". */
					__( '%1$s, %2$s, %3$s', 'dragon-safe-updates' ),
					sprintf(
						/* translators: %s: number of files added. */
						_n( '%s added', '%s added', (int) $counts['added'], 'dragon-safe-updates' ),
						number_format_i18n( (int) $counts['added'] )
					),
					sprintf(
						/* translators: %s: number of files changed. */
						_n( '%s changed', '%s changed', (int) $counts['changed'], 'dragon-safe-updates' ),
						number_format_i18n( (int) $counts['changed'] )
					),
					sprintf(
						/* translators: %s: number of files removed. */
						_n( '%s removed', '%s removed', (int) $counts['removed'], 'dragon-safe-updates' ),
						number_format_i18n( (int) $counts['removed'] )
					)
				)
			);
		}

		$signals = Risk_Rules::sort_signals( $signals );

		return array(
			'signals' => $signals,
			'max'     => Risk_Rules::max_severity( $signals ),
			'counts'  => $counts,
		);
	}

	/**
	 * Glue: build both manifests, both header arrays and both readers from
	 * two real directories, run `compare()`, and apply the Pro seam filter.
	 *
	 * @param string $old_dir Directory holding the current (pre-update) files.
	 * @param string $new_dir Directory holding the new (unpacked) files.
	 * @return array{signals:array<int,array{code:string,severity:string,file:string,detail:string}>,max:string,counts:array{added:int,changed:int,removed:int}}
	 */
	public static function for_dirs( string $old_dir, string $new_dir ): array {
		$old_manifest = Manifest::for_dir( $old_dir );
		$new_manifest = Manifest::for_dir( $new_dir );

		$read_old = static function ( string $path ) use ( $old_dir ): ?string {
			return Risk_Rules::read_file( $old_dir, $path );
		};

		$read_new = static function ( string $path ) use ( $new_dir ): ?string {
			return Risk_Rules::read_file( $new_dir, $path );
		};

		$result = self::compare(
			$old_manifest,
			$new_manifest,
			$read_old,
			$read_new,
			Risk_Rules::read_headers( $old_dir ),
			Risk_Rules::read_headers( $new_dir )
		);

		/**
		 * Filters the change-risk report for an update, before anything acts
		 * on it. Frozen Pro seam: the risk-based hold (Task 14) reads this
		 * to decide whether to keep an update from ever going live.
		 *
		 * @param array  $result  The `compare()` result.
		 * @param string $old_dir Directory of the current (pre-update) files.
		 * @param string $new_dir Directory of the new (unpacked) files.
		 */
		return apply_filters( 'dragonsafeupdates_risk_signals', $result, $old_dir, $new_dir );
	}

	/**
	 * Glue for a package that has not been unpacked: the current files from
	 * a directory, the new ones read straight from the downloaded ZIP in
	 * memory. Nothing is written anywhere. A package with one top-level
	 * folder is read relative to it, as an unpacked copy would be scanned.
	 *
	 * The `dragonsafeupdates_risk_signals` filter is applied as in
	 * `for_dirs()`, with the ZIP's path as its third argument.
	 *
	 * @param string $old_dir  Directory holding the current (pre-update) files.
	 * @param string $zip_path The downloaded package.
	 * @return array{signals:array<int,array{code:string,severity:string,file:string,detail:string}>,max:string,counts:array{added:int,changed:int,removed:int}}|\WP_Error
	 */
	public static function for_zip( string $old_dir, string $zip_path ) {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return self::zip_unavailable();
		}

		$unreadable = new \WP_Error( 'dragonsafeupdates_package_unreadable', __( 'The package could not be read, so its changes could not be checked.', 'dragon-safe-updates' ) );
		$zip        = new \ZipArchive();

		if ( true !== $zip->open( $zip_path, \ZipArchive::RDONLY ) ) {
			return $unreadable;
		}

		try {
			$files = Manifest::zip_files( $zip, true );

			if ( null === $files ) {
				return $unreadable;
			}

			$read_old = static function ( string $path ) use ( $old_dir ): ?string {
				return Risk_Rules::read_file( $old_dir, $path );
			};

			$read_new = static function ( string $path ) use ( $zip, $files ): ?string {
				return isset( $files[ $path ] ) ? Manifest::read_zip_file( $zip, (int) $files[ $path ]['index'], self::ZIP_TEXT_MAX_BYTES ) : null;
			};

			$result = self::compare(
				Manifest::for_dir( $old_dir ),
				Manifest::for_zip( $zip, $files ),
				$read_old,
				$read_new,
				Risk_Rules::read_headers( $old_dir ),
				self::zip_headers( $zip, $files )
			);
		} finally {
			$zip->close();
		}

		/** This filter is documented in includes/class-risk-scanner.php */
		return apply_filters( 'dragonsafeupdates_risk_signals', $result, $old_dir, $zip_path );
	}

	/**
	 * The error a preview reports when PHP has no ZIP support to read the
	 * package with.
	 */
	public static function zip_unavailable(): \WP_Error {
		return new \WP_Error( 'dragonsafeupdates_no_ziparchive', __( 'The change-risk preview cannot be shown: this server\'s PHP has no ZIP support to read the package with.', 'dragon-safe-updates' ) );
	}

	/**
	 * A ZIP package's plugin/theme headers, found the way
	 * `Risk_Rules::read_headers()` finds them on disk: the first top-level
	 * `.php` file (in name order) with a `Plugin Name` header, otherwise a
	 * top-level `style.css` with a `Theme Name` header.
	 *
	 * @param \ZipArchive                                         $zip   Open archive.
	 * @param array<string,array{index:int,name:string,size:int}> $files `Manifest::zip_files()` output.
	 * @return array<string,string>
	 */
	private static function zip_headers( \ZipArchive $zip, array $files ): array {
		$candidates = array();

		foreach ( array_keys( $files ) as $path ) {
			$path = (string) $path;

			if ( ! str_contains( $path, '/' ) && ! str_starts_with( $path, '.' ) && str_ends_with( $path, '.php' ) ) {
				$candidates[] = $path;
			}
		}

		sort( $candidates, SORT_STRING );

		$main = null;

		foreach ( $candidates as $candidate ) {
			$text = self::zip_head( $zip, $files[ $candidate ] );

			if ( '' !== trim( self::header_value( $text, 'Plugin Name' ) ) ) {
				$main = $text;

				break;
			}
		}

		if ( null === $main && isset( $files['style.css'] ) ) {
			$text = self::zip_head( $zip, $files['style.css'] );

			if ( '' !== trim( self::header_value( $text, 'Theme Name' ) ) ) {
				$main = $text;
			}
		}

		if ( null === $main ) {
			return array();
		}

		$headers = array();

		foreach ( self::HEADER_LABELS as $key => $label ) {
			$headers[ $key ] = self::header_value( $main, $label );
		}

		return $headers;
	}

	/**
	 * The first 8 KB of a ZIP entry, with line endings normalised: the part
	 * of a file `get_file_data()` reads headers from.
	 *
	 * @param \ZipArchive                         $zip  Open archive.
	 * @param array{index:int,name:string,size:int} $meta `Manifest::zip_files()` entry.
	 */
	private static function zip_head( \ZipArchive $zip, array $meta ): string {
		$head = $zip->getFromIndex( (int) $meta['index'], self::HEADER_BYTES );

		return str_replace( "\r", "\n", is_string( $head ) ? $head : '' );
	}

	/**
	 * One header's value from a file's opening text, matched and cleaned
	 * exactly as core's `get_file_data()` does. PURE.
	 *
	 * @param string $text  Opening text, line endings normalised.
	 * @param string $label Header label, e.g. `Plugin Name`.
	 */
	private static function header_value( string $text, string $label ): string {
		if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $label, '/' ) . ':(.*)$/mi', $text, $match ) && $match[1] ) {
			return trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] ) );
		}

		return '';
	}

	/**
	 * Pure: every `https?://host[:port]` literal in a blob of text, as
	 * lower-cased, de-duplicated hosts (no scheme, no path).
	 *
	 * Null when the regex engine gave up: "no hosts found" and "could not
	 * look" are different answers, and only the second one means the scan
	 * has to say it is incomplete.
	 *
	 * @param string $text Text to scan.
	 * @return array<int,string>|null
	 */
	public static function extract_hosts( string $text ): ?array {
		if ( '' === $text ) {
			return array();
		}

		$found = preg_match_all( '/https?:\/\/([a-zA-Z0-9.\-]+(?::\d+)?)/', $text, $matches );

		if ( false === $found ) {
			return null;
		}

		$hosts = array();

		foreach ( $matches[1] as $match ) {
			$hosts[] = strtolower( $match );
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Pure: Shannon entropy of a line, in bits per byte.
	 *
	 * @param string $line Line to measure.
	 * @return float
	 */
	public static function entropy( string $line ): float {
		$length = strlen( $line );

		if ( 0 === $length ) {
			return 0.0;
		}

		$counts  = array_count_values( str_split( $line ) );
		$entropy = 0.0;

		foreach ( $counts as $count ) {
			$probability = $count / $length;
			$entropy    -= $probability * log( $probability, 2 );
		}

		return $entropy;
	}

	/**
	 * Whether a host is on the small allowlist of hosts nearly every
	 * plugin/theme references, matching the host itself or any subdomain.
	 *
	 * @param string $host Host to check (any case).
	 * @return bool
	 */
	public static function is_allowlisted_host( string $host ): bool {
		$host = strtolower( $host );

		foreach ( self::ALLOWLIST_HOSTS as $allowed ) {
			if ( $host === $allowed || str_ends_with( $host, '.' . $allowed ) ) {
				return true;
			}
		}

		return false;
	}
}
