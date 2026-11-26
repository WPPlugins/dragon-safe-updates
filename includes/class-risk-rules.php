<?php
/**
 * Pure per-signal pattern matching behind `Risk_Scanner::compare()`.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Risk_Rules class.
 *
 * Every detection method here is pure - no WordPress calls, no filesystem
 * access - `Risk_Scanner::compare()` calls these against text it already
 * has in hand. The exception is the small `read_file()`/`read_headers()`
 * pair, which `Risk_Scanner::for_dirs()` uses to build the readers and
 * header arrays `compare()` needs from two real directories. Kept apart
 * from `Risk_Scanner` so that class stays orchestration-only.
 */
class Risk_Rules {

	/**
	 * Extensions read as text - anything else (images, archives, binaries)
	 * is skipped for every text-based rule.
	 *
	 * @var array<int,string>
	 */
	private const TEXT_EXTENSIONS = array( 'php', 'js', 'json', 'htaccess', 'ini', 'txt' );

	/**
	 * Files above this size are never read as text, even with an eligible
	 * extension.
	 */
	private const TEXT_MAX_BYTES = 1024 * 1024;

	/**
	 * Plugin/theme header keys `header_change` compares. `Risk_Scanner::for_dirs()`
	 * reads them with these exact keys via `get_file_data()`.
	 *
	 * @var array<int,string>
	 */
	public const HEADER_KEYS = array( 'Author', 'AuthorURI', 'PluginURI', 'UpdateURI', 'RequiresWP', 'RequiresPHP', 'RequiresPlugins' );

	/**
	 * Severity rank used to sort signals high -> info.
	 *
	 * @var array<string,int>
	 */
	private const SEVERITY_ORDER = array(
		'high'   => 0,
		'medium' => 1,
		'low'    => 2,
		'info'   => 3,
	);

	/**
	 * Matches an assignment/label whose value looks secret-shaped, mirroring
	 * `Redactor`'s secret-name words but anchored to an immediate `=`, `:` or
	 * `=>` (optionally past the key's own closing quote or bracket) so it only
	 * fires on a real assignment, not an unrelated word (e.g. "Author")
	 * appearing earlier in the same line.
	 */
	private const SECRET_LINE_PATTERN = '/((?:key|secret|token|password|passwd|salt|auth|credential|private)[\'"\]]?\s*(?:=>|[=:])\s*)([\'"]?)([^\'";,\s]*)/i';

	/**
	 * A run long enough to be a credential with no keyword beside it: an API
	 * key concatenated into a URL, a hash, a bearer token.
	 */
	private const ENTROPY_RUN_PATTERN = '/[A-Za-z0-9_\-]{24,}/';

	/**
	 * `header_change` signals: one per header whose value differs.
	 *
	 * @param array<string,string> $headers_old Old headers.
	 * @param array<string,string> $headers_new New headers.
	 * @return array<int,array{code:string,severity:string,file:string,detail:string}>
	 */
	public static function header_signals( array $headers_old, array $headers_new ): array {
		$signals = array();

		foreach ( self::HEADER_KEYS as $key ) {
			$old_value = (string) ( $headers_old[ $key ] ?? '' );
			$new_value = (string) ( $headers_new[ $key ] ?? '' );

			if ( $old_value === $new_value ) {
				continue;
			}

			$signals[] = self::make_signal(
				'header_change',
				'medium',
				'',
				sprintf(
					/* translators: 1: plugin or theme header name, e.g. "Requires PHP", 2: old value, 3: new value. */
					__( '%1$s: %2$s -> %3$s', 'dragon-safe-updates' ),
					self::header_label( $key ),
					'' === $old_value ? __( '(none)', 'dragon-safe-updates' ) : $old_value,
					'' === $new_value ? __( '(none)', 'dragon-safe-updates' ) : $new_value
				)
			);
		}

		return $signals;
	}

	/**
	 * A package header's name as it is written in the header block.
	 *
	 * @param string $key Header key, from `HEADER_KEYS`.
	 * @return string
	 */
	public static function header_label( string $key ): string {
		$labels = array(
			'Author'          => __( 'Author', 'dragon-safe-updates' ),
			'AuthorURI'       => __( 'Author URI', 'dragon-safe-updates' ),
			'PluginURI'       => __( 'Plugin URI', 'dragon-safe-updates' ),
			'UpdateURI'       => __( 'Update URI', 'dragon-safe-updates' ),
			'RequiresWP'      => __( 'Requires at least', 'dragon-safe-updates' ),
			'RequiresPHP'     => __( 'Requires PHP', 'dragon-safe-updates' ),
			'RequiresPlugins' => __( 'Requires Plugins', 'dragon-safe-updates' ),
		);

		return $labels[ $key ] ?? $key;
	}

	/**
	 * `new_remote_host` signals: a host present anywhere in the new tree's
	 * readable text but nowhere in the old tree's, and not allowlisted -
	 * reported against the added/changed file it was found in. Escalates to
	 * `high` when that same file also gained a `wp_remote_post(`,
	 * `curl_exec(` or `file_get_contents('http` call.
	 *
	 * @param array<string,mixed>                                                   $old_manifest Old manifest.
	 * @param array<string,mixed>                                                   $new_manifest New manifest.
	 * @param callable                                                              $read_old     Old tree reader.
	 * @param callable                                                              $read_new     New tree reader.
	 * @param array{added:array<string>,removed:array<string>,changed:array<string>} $diff        `Manifest::diff()` result.
	 * @return array<int,array{code:string,severity:string,file:string,detail:string}>
	 */
	public static function new_remote_host_signals( array $old_manifest, array $new_manifest, callable $read_old, callable $read_new, array $diff ): array {
		$old_hosts = array();

		foreach ( array_keys( (array) ( $old_manifest['files'] ?? array() ) ) as $old_path ) {
			$text = self::maybe_read( $read_old, $old_manifest, (string) $old_path );

			if ( null === $text ) {
				continue;
			}

			$found = Risk_Scanner::extract_hosts( $text );

			if ( null === $found ) {
				// The engine gave up on a file of the CURRENT tree, so the
				// set of hosts this package already talks to is short. Every
				// comparison below would read hosts it has always used as
				// new, so the scan says it could not finish instead of
				// inventing findings.
				return array( self::incomplete_scan_signal( (string) $old_path ) );
			}

			$old_hosts = array_merge( $old_hosts, $found );
		}

		$old_hosts = array_unique( $old_hosts );
		$signals   = array();

		foreach ( array_merge( $diff['added'], $diff['changed'] ) as $path ) {
			$new_text = self::maybe_read( $read_new, $new_manifest, $path );

			if ( null === $new_text ) {
				continue;
			}

			$is_added = in_array( $path, $diff['added'], true );
			$old_text = $is_added ? '' : (string) ( self::maybe_read( $read_old, $old_manifest, $path ) ?? '' );

			// Same for every host found in this file, so it only needs computing once.
			$gained_call = self::has_new_substring( $old_text, $new_text, 'wp_remote_post(' )
				|| self::has_new_substring( $old_text, $new_text, 'curl_exec(' )
				|| self::has_new_substring( $old_text, $new_text, "file_get_contents('http" );

			$new_hosts = Risk_Scanner::extract_hosts( $new_text );

			if ( null === $new_hosts ) {
				// This file was never looked at, so a clean report would be a
				// claim the scan is not entitled to make.
				return array( self::incomplete_scan_signal( (string) $path ) );
			}

			foreach ( $new_hosts as $host ) {
				if ( in_array( $host, $old_hosts, true ) || Risk_Scanner::is_allowlisted_host( $host ) ) {
					continue;
				}

				$signals[] = self::make_signal(
					'new_remote_host',
					$gained_call ? 'high' : 'medium',
					$path,
					self::first_line_containing( $new_text, $host )
				);
			}
		}

		return $signals;
	}

	/**
	 * Every per-file signal that only needs a single file's old/new text:
	 * `dynamic_code`, `shell`, `user_admin`, `fs_write`, `obfuscation`.
	 *
	 * @param string $path     Relative file path.
	 * @param string $old_text Old text ('' when the file is new).
	 * @param string $new_text New text.
	 * @return array<int,array{code:string,severity:string,file:string,detail:string}>
	 */
	public static function file_signals( string $path, string $old_text, string $new_text ): array {
		$signals = array();

		foreach ( self::dynamic_code_lines( $old_text, $new_text ) as $line ) {
			$signals[] = self::make_signal( 'dynamic_code', 'high', $path, $line );
		}

		foreach ( self::shell_lines( $old_text, $new_text ) as $line ) {
			$signals[] = self::make_signal( 'shell', 'high', $path, $line );
		}

		$user_admin_line = self::user_admin_line( $old_text, $new_text );

		if ( null !== $user_admin_line ) {
			$signals[] = self::make_signal( 'user_admin', 'high', $path, $user_admin_line );
		}

		$fs_write_line = self::fs_write_line( $old_text, $new_text );

		if ( null !== $fs_write_line ) {
			$signals[] = self::make_signal( 'fs_write', 'medium', $path, $fs_write_line );
		}

		foreach ( self::obfuscation_lines( $new_text, $path ) as $line ) {
			$signals[] = self::make_signal( 'obfuscation', 'medium', $path, $line );
		}

		return $signals;
	}

	/**
	 * `growth` signal: new tree more than 3x the old tree's total bytes.
	 *
	 * @param array<string,mixed> $old_manifest Old manifest.
	 * @param array<string,mixed> $new_manifest New manifest.
	 * @return array{code:string,severity:string,file:string,detail:string}|null
	 */
	public static function growth_signal( array $old_manifest, array $new_manifest ): ?array {
		$old_bytes = (int) ( $old_manifest['bytes'] ?? 0 );
		$new_bytes = (int) ( $new_manifest['bytes'] ?? 0 );

		if ( $old_bytes <= 0 || $new_bytes <= ( 3 * $old_bytes ) ) {
			return null;
		}

		return self::make_signal(
			'growth',
			'low',
			'',
			sprintf(
				/* translators: 1: package size before the update, 2: size after, e.g. "1.2 MB". */
				__( '%1$s -> %2$s', 'dragon-safe-updates' ),
				size_format( $old_bytes, 1 ),
				size_format( $new_bytes, 1 )
			)
		);
	}

	/**
	 * Whether a newly added `.php` file lands somewhere PHP has no business
	 * running from - an asset directory, or a dotfile.
	 *
	 * @param string $path Relative file path.
	 * @return bool
	 */
	public static function is_unexpected_php_path( string $path ): bool {
		if ( 'php' !== self::file_extension( $path ) ) {
			return false;
		}

		foreach ( array( 'assets/', 'images/', 'css/', 'fonts/' ) as $prefix ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return true;
			}
		}

		return 0 === strpos( basename( $path ), '.' );
	}

	/**
	 * Read a path's text through the given reader, but only when it is an
	 * eligible text file per its own manifest entry - an extension read as
	 * text, and no larger than `TEXT_MAX_BYTES`. A path absent from the
	 * manifest (an added file's "old" side) is never eligible.
	 *
	 * @param callable            $reader   `fn( string $path ): ?string`.
	 * @param array<string,mixed> $manifest Manifest the path belongs to.
	 * @param string              $path     Relative file path.
	 * @return string|null
	 */
	public static function maybe_read( callable $reader, array $manifest, string $path ): ?string {
		if ( ! self::is_text_eligible( $path, $manifest ) ) {
			return null;
		}

		$text = $reader( $path );

		return is_string( $text ) ? $text : null;
	}

	/**
	 * The signal a scan that could not finish reports instead of findings.
	 *
	 * `medium`, not `info`: a scan that did not look is not a scan that
	 * found nothing, and the run should be flagged for a human rather than
	 * reported clean.
	 *
	 * @param string $file The file the scan gave up on.
	 * @return array{code:string,severity:string,file:string,detail:string}
	 */
	public static function incomplete_scan_signal( string $file ): array {
		return self::make_signal(
			'scan_incomplete',
			'medium',
			$file,
			__( 'The change-risk scan could not read this file, so new remote hosts were not checked for.', 'dragon-safe-updates' )
		);
	}

	/**
	 * Build one signal row: truncate and, when the line looks secret-shaped,
	 * redact its detail.
	 *
	 * @param string $code       Signal code.
	 * @param string $severity   Severity.
	 * @param string $file       Relative file path, or '' when not file-specific.
	 * @param string $raw_detail Untruncated, unredacted detail text.
	 * @return array{code:string,severity:string,file:string,detail:string}
	 */
	public static function make_signal( string $code, string $severity, string $file, string $raw_detail ): array {
		return array(
			'code'     => $code,
			'severity' => $severity,
			'file'     => $file,
			'detail'   => self::build_detail( $raw_detail ),
		);
	}

	/**
	 * Sort signals high -> medium -> low -> info, stable by file then code.
	 *
	 * @param array<int,array{code:string,severity:string,file:string,detail:string}> $signals Signals.
	 * @return array<int,array{code:string,severity:string,file:string,detail:string}>
	 */
	public static function sort_signals( array $signals ): array {
		usort(
			$signals,
			static function ( array $a, array $b ): int {
				$rank_a = self::SEVERITY_ORDER[ $a['severity'] ] ?? 4;
				$rank_b = self::SEVERITY_ORDER[ $b['severity'] ] ?? 4;

				if ( $rank_a !== $rank_b ) {
					return $rank_a <=> $rank_b;
				}

				$file_cmp = $a['file'] <=> $b['file'];

				if ( 0 !== $file_cmp ) {
					return $file_cmp;
				}

				return $a['code'] <=> $b['code'];
			}
		);

		return $signals;
	}

	/**
	 * Highest severity present among `high`/`medium`/`low` signals - an
	 * `info` signal (the `files` summary) never raises `max` on its own.
	 *
	 * @param array<int,array{code:string,severity:string,file:string,detail:string}> $signals Signals.
	 * @return string
	 */
	public static function max_severity( array $signals ): string {
		$rank   = array(
			'high'   => 3,
			'medium' => 2,
			'low'    => 1,
		);
		$best   = 0;
		$result = 'none';

		foreach ( $signals as $signal ) {
			$severity = $signal['severity'];

			if ( isset( $rank[ $severity ] ) && $rank[ $severity ] > $best ) {
				$best   = $rank[ $severity ];
				$result = $severity;
			}
		}

		return $result;
	}

	/**
	 * Read a relative path's text from a directory on disk, for
	 * `Risk_Scanner::for_dirs()`'s readers.
	 *
	 * @param string $dir  Directory root.
	 * @param string $path Relative path.
	 * @return string|null
	 */
	public static function read_file( string $dir, string $path ): ?string {
		$absolute = rtrim( $dir, '/\\' ) . '/' . ltrim( $path, '/\\' );

		if ( ! is_file( $absolute ) ) {
			return null;
		}

		$contents = file_get_contents( $absolute ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a package's own unpacked files on disk, not a remote URL.

		return false !== $contents ? $contents : null;
	}

	/**
	 * Read a plugin/theme's headers for `header_change`, from the main file
	 * found by `find_main_file()`. An unresolved main file (an unusual
	 * package layout) reports every header as empty rather than fail.
	 *
	 * @param string $dir Directory root.
	 * @return array<string,string>
	 */
	public static function read_headers( string $dir ): array {
		$main_file = self::find_main_file( rtrim( $dir, '/\\' ) );

		if ( null === $main_file ) {
			return array();
		}

		return get_file_data(
			$main_file,
			array(
				'Author'          => 'Author',
				'AuthorURI'       => 'Author URI',
				'PluginURI'       => 'Plugin URI',
				'UpdateURI'       => 'Update URI',
				'RequiresWP'      => 'Requires at least',
				'RequiresPHP'     => 'Requires PHP',
				'RequiresPlugins' => 'Requires Plugins',
			)
		);
	}

	/**
	 * The plugin's main file (a top-level `.php` file with a `Plugin Name`
	 * header) or, for a theme, `style.css` with a `Theme Name` header.
	 *
	 * @param string $dir Directory root.
	 * @return string|null
	 */
	private static function find_main_file( string $dir ): ?string {
		if ( ! is_dir( $dir ) ) {
			return null;
		}

		$php_files = glob( $dir . '/*.php' );
		$php_files = false !== $php_files ? $php_files : array();

		foreach ( $php_files as $candidate ) {
			$headers = get_file_data( $candidate, array( 'Name' => 'Plugin Name' ) );

			if ( '' !== trim( (string) ( $headers['Name'] ?? '' ) ) ) {
				return $candidate;
			}
		}

		$style = $dir . '/style.css';

		if ( is_file( $style ) ) {
			$headers = get_file_data( $style, array( 'Name' => 'Theme Name' ) );

			if ( '' !== trim( (string) ( $headers['Name'] ?? '' ) ) ) {
				return $style;
			}
		}

		return null;
	}

	/**
	 * `dynamic_code` offending lines: `eval(`/`create_function(` appearing
	 * new, `assert(` newly called with a string, a `preg_replace()` pattern
	 * newly gaining the deprecated `/e` modifier, or `base64_decode(`
	 * newly paired with `eval(`/`gzinflate(`/`str_rot13(` in the same file.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @return array<int,string>
	 */
	private static function dynamic_code_lines( string $old_text, string $new_text ): array {
		foreach ( array( 'eval(', 'create_function(' ) as $needle ) {
			if ( self::has_new_substring( $old_text, $new_text, $needle ) ) {
				return array( self::first_line_containing( $new_text, $needle ) );
			}
		}

		$assert_pattern = '/assert\s*\(\s*[\'"]/';

		if ( self::has_new_regex( $old_text, $new_text, $assert_pattern ) ) {
			return array( self::first_line_matching( $new_text, $assert_pattern ) );
		}

		$new_e_positions = self::preg_replace_e_positions( $new_text );

		if ( array() !== $new_e_positions && array() === self::preg_replace_e_positions( $old_text ) ) {
			return array( self::line_at( $new_text, $new_e_positions[0] ) );
		}

		$decode_paired = static function ( string $text ): bool {
			if ( false === strpos( $text, 'base64_decode(' ) ) {
				return false;
			}

			return false !== strpos( $text, 'eval(' ) || false !== strpos( $text, 'gzinflate(' ) || false !== strpos( $text, 'str_rot13(' );
		};

		if ( $decode_paired( $new_text ) && ! $decode_paired( $old_text ) ) {
			return array( self::first_line_containing( $new_text, 'base64_decode(' ) );
		}

		return array();
	}

	/**
	 * Byte offsets of every `preg_replace()` call in `$text` whose first
	 * argument is a quoted regex literal ending in the deprecated `/e`
	 * modifier (or `#e`, `~e`, etc. - any of PCRE's non-alphanumeric
	 * delimiters). The quoted-literal match is lazy and bounded by the next
	 * occurrence of the same quote character, so this stays linear in the
	 * text length; it does not need to understand escaped quotes inside the
	 * pattern to catch the canonical `preg_replace( '/.../e', ... )` shape.
	 * `preg_replace_callback(` never matches, since `\s*\(` cannot bridge
	 * the `_callback` in between.
	 *
	 * @param string $text Text to scan.
	 * @return array<int,int>
	 */
	private static function preg_replace_e_positions( string $text ): array {
		if ( 1 > preg_match_all( '/preg_replace\s*\(\s*([\'"])(.*?)\1/is', $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$positions = array();

		foreach ( $matches[0] as $index => $whole_match ) {
			$pattern_literal = $matches[2][ $index ][0];

			if ( 1 === preg_match( '/[\/#~%|!]([a-z]*e[a-z]*)$/i', $pattern_literal ) ) {
				$positions[] = $whole_match[1];
			}
		}

		return $positions;
	}

	/**
	 * `shell` offending lines: any of the shell-execution calls appearing
	 * new. Checked most-specific-needle-first so e.g. a new `shell_exec(`
	 * is reported as such rather than matching the `exec(` substring inside it.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @return array<int,string>
	 */
	private static function shell_lines( string $old_text, string $new_text ): array {
		foreach ( array( 'shell_exec(', 'passthru(', 'proc_open(', 'popen(', 'system(', 'exec(' ) as $needle ) {
			if ( self::has_new_substring( $old_text, $new_text, $needle ) ) {
				return array( self::first_line_containing( $new_text, $needle ) );
			}
		}

		return array();
	}

	/**
	 * `user_admin` offending line: a user/role-creation call appearing new,
	 * or the literal `'administrator'`/`"administrator"` newly appearing
	 * within 200 characters of any such call (whether or not that call
	 * itself is new).
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @return string|null
	 */
	private static function user_admin_line( string $old_text, string $new_text ): ?string {
		$needles = array( 'wp_create_user(', 'wp_insert_user(', 'add_role(', 'set_role(' );

		foreach ( $needles as $needle ) {
			if ( self::has_new_substring( $old_text, $new_text, $needle ) ) {
				return self::first_line_containing( $new_text, $needle );
			}
		}

		foreach ( $needles as $needle ) {
			$new_pos = self::first_administrator_near_call( $new_text, $needle );

			if ( null !== $new_pos && null === self::first_administrator_near_call( $old_text, $needle ) ) {
				return self::line_at( $new_text, $new_pos );
			}
		}

		return null;
	}

	/**
	 * The byte offset of the first occurrence of `$needle` in `$text` that
	 * has the literal `'administrator'`/`"administrator"` within 200
	 * characters of it, checking every occurrence of `$needle` in turn (not
	 * just the first) - a second or later call can be the one that gains
	 * the literal nearby even when an earlier one never does.
	 *
	 * @param string $text   Text to search.
	 * @param string $needle Call to search near, e.g. `set_role(`.
	 * @return int|null
	 */
	private static function first_administrator_near_call( string $text, string $needle ): ?int {
		$offset = 0;

		while ( false !== ( $pos = strpos( $text, $needle, $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Idiomatic strpos loop, compared against false explicitly.
			$start  = max( 0, $pos - 200 );
			$window = substr( $text, $start, 200 + strlen( $needle ) + 200 );

			if ( false !== strpos( $window, "'administrator'" ) || false !== strpos( $window, '"administrator"' ) ) {
				return $pos;
			}

			$offset = $pos + 1;
		}

		return null;
	}

	/**
	 * `fs_write` offending line: a new `file_put_contents(` call whose first
	 * argument (up to the next comma) mentions `ABSPATH`, `.htaccess` or
	 * `wp-config`.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @return string|null
	 */
	private static function fs_write_line( string $old_text, string $new_text ): ?string {
		if ( ! self::has_new_substring( $old_text, $new_text, 'file_put_contents(' ) ) {
			return null;
		}

		$needle = 'file_put_contents(';
		$offset = 0;

		while ( false !== ( $pos = strpos( $new_text, $needle, $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Idiomatic strpos loop, compared against false explicitly.
			$arg_start = $pos + strlen( $needle );
			$comma_pos = strpos( $new_text, ',', $arg_start );
			$arg_text  = false !== $comma_pos ? substr( $new_text, $arg_start, $comma_pos - $arg_start ) : substr( $new_text, $arg_start, 200 );

			if ( false !== strpos( $arg_text, 'ABSPATH' ) || false !== strpos( $arg_text, '.htaccess' ) || false !== strpos( $arg_text, 'wp-config' ) ) {
				return self::line_at( $new_text, $pos );
			}

			$offset = $pos + 1;
		}

		return null;
	}

	/**
	 * `obfuscation` offending lines: a line over 5000 characters dense with
	 * `\x` hex escapes, or (for a PHP file) a line of 200+ characters whose
	 * Shannon entropy exceeds 5.5 bits/byte.
	 *
	 * @param string $new_text New text.
	 * @param string $path     Relative file path.
	 * @return array<int,string>
	 */
	private static function obfuscation_lines( string $new_text, string $path ): array {
		$is_php = 'php' === self::file_extension( $path );
		$lines  = preg_split( '/\r\n|\r|\n/', $new_text );

		if ( false === $lines ) {
			return array();
		}

		foreach ( $lines as $line ) {
			$length = strlen( $line );

			if ( $length > 5000 && preg_match_all( '/\\\\x[0-9A-Fa-f]{2}/', $line ) > 50 ) {
				return array( $line );
			}

			if ( $is_php && $length >= 200 && Risk_Scanner::entropy( $line ) > 5.5 ) {
				return array( $line );
			}
		}

		return array();
	}

	/**
	 * Whether a path is an eligible text file: an extension read as text,
	 * present in the given manifest, and no larger than `TEXT_MAX_BYTES`.
	 *
	 * @param string              $path     Relative file path.
	 * @param array<string,mixed> $manifest Manifest the path belongs to.
	 * @return bool
	 */
	private static function is_text_eligible( string $path, array $manifest ): bool {
		if ( ! in_array( self::file_extension( $path ), self::TEXT_EXTENSIONS, true ) ) {
			return false;
		}

		$meta = $manifest['files'][ $path ] ?? null;

		if ( ! is_array( $meta ) ) {
			return false;
		}

		return (int) ( $meta['size'] ?? 0 ) <= self::TEXT_MAX_BYTES;
	}

	/**
	 * A path's lower-cased extension, treating a bare `.htaccess` as its own
	 * extension rather than an extension-less dotfile.
	 *
	 * @param string $path Relative or absolute file path.
	 * @return string
	 */
	private static function file_extension( string $path ): string {
		$basename = basename( $path );

		if ( '.htaccess' === $basename ) {
			return 'htaccess';
		}

		$dot = strrpos( $basename, '.' );

		if ( false === $dot || 0 === $dot ) {
			return '';
		}

		return strtolower( substr( $basename, $dot + 1 ) );
	}

	/**
	 * Whether a literal substring appears in the new text but not the old -
	 * the shared "is this new?" test for the substring-based rules.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @param string $needle   Substring to look for.
	 * @return bool
	 */
	private static function has_new_substring( string $old_text, string $new_text, string $needle ): bool {
		return false !== strpos( $new_text, $needle ) && false === strpos( $old_text, $needle );
	}

	/**
	 * Whether a regex matches the new text but not the old - the
	 * regex-based equivalent of `has_new_substring()`.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @param string $pattern  PCRE pattern.
	 * @return bool
	 */
	private static function has_new_regex( string $old_text, string $new_text, string $pattern ): bool {
		return 1 === preg_match( $pattern, $new_text ) && 1 !== preg_match( $pattern, $old_text );
	}

	/**
	 * The first line in `$text` containing `$needle`, or '' when absent.
	 *
	 * @param string $text   Text to search.
	 * @param string $needle Substring to find.
	 * @return string
	 */
	private static function first_line_containing( string $text, string $needle ): string {
		$pos = stripos( $text, $needle );

		return false !== $pos ? self::line_at( $text, $pos ) : '';
	}

	/**
	 * The first line in `$text` matching `$pattern`, or '' when it doesn't.
	 *
	 * @param string $text    Text to search.
	 * @param string $pattern PCRE pattern.
	 * @return string
	 */
	private static function first_line_matching( string $text, string $pattern ): string {
		if ( 1 === preg_match( $pattern, $text, $match, PREG_OFFSET_CAPTURE ) ) {
			return self::line_at( $text, $match[0][1] );
		}

		return '';
	}

	/**
	 * The full line of `$text` containing byte offset `$pos`.
	 *
	 * @param string $text Text.
	 * @param int    $pos  Byte offset within `$text`.
	 * @return string
	 */
	private static function line_at( string $text, int $pos ): string {
		$newline_before = strrpos( substr( $text, 0, $pos ), "\n" );
		$start          = false === $newline_before ? 0 : $newline_before + 1;
		$newline_after  = strpos( $text, "\n", $pos );
		$end            = false === $newline_after ? strlen( $text ) : $newline_after;

		return substr( $text, $start, $end - $start );
	}

	/**
	 * Truncate a signal's detail to 200 characters, first masking every
	 * secret-shaped value it contains.
	 *
	 * @param string $raw Untruncated, unredacted detail text.
	 * @return string
	 */
	private static function build_detail( string $raw ): string {
		$raw = trim( $raw );

		// EVERY keyworded value on the line, replaced right to left so the
		// earlier offsets stay true: a config array puts three secrets on one
		// line, and masking the first used to print the other two.
		if ( preg_match_all( self::SECRET_LINE_PATTERN, $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) > 0 ) {
			foreach ( array_reverse( $matches ) as $match ) {
				if ( '' === $match[3][0] ) {
					continue;
				}

				$masked = $match[1][0] . $match[2][0] . Redactor::mask( $match[3][0] );
				$raw    = substr_replace( $raw, $masked, $match[0][1], strlen( $match[0][0] ) );
			}
		}

		// Then anything that still looks like a credential with no keyword to
		// give it away. A long run that is all one case and has no digit is an
		// identifier, and the detail is useless without those.
		$masked = preg_replace_callback(
			self::ENTROPY_RUN_PATTERN,
			static function ( array $run ): string {
				$text  = $run[0];
				$mixed = 1 === preg_match( '/\d/', $text ) || ( 1 === preg_match( '/[a-z]/', $text ) && 1 === preg_match( '/[A-Z]/', $text ) );

				return $mixed ? Redactor::mask( $text ) : $text;
			},
			$raw
		);

		// PCRE returns null on a backtrack or recursion limit, and casting
		// that to a string would hand back an empty detail - which reads as
		// "nothing to see" rather than "this pass gave up". The text as the
		// keyword pass above left it is what stands.
		if ( null !== $masked ) {
			$raw = $masked;
		}

		return substr( $raw, 0, 200 );
	}
}
