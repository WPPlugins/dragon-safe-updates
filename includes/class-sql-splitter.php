<?php
/**
 * SQL statement splitting.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Sql_Splitter class.
 *
 * Splits dump text into executable statements. Semicolons inside quoted strings
 * and comments are not statement boundaries, and a chunk that ends mid-statement
 * hands the tail back so it can be joined to the next chunk.
 */
class Sql_Splitter {

	/**
	 * Split SQL text into complete statements.
	 *
	 * A chunk the regex engine could not get through comes back with
	 * `failed` true and NO statements: half a dump applied is worse than
	 * none, so the caller refuses the restore rather than running what was
	 * found before the failure.
	 *
	 * @param string $sql Chunk of dump text.
	 * @return array{statements: array<string>, ends: array<int>, remainder: string, failed: bool}
	 */
	public function split( string $sql ): array {
		$statements = array();
		$ends       = array();
		$current    = '';
		$quote      = '';
		$escaped    = false;
		$length     = strlen( $sql );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $sql[ $i ];

			if ( '' !== $quote ) {
				$current .= $char;

				if ( $escaped ) {
					$escaped = false;
					continue;
				}

				if ( '\\' === $char ) {
					$escaped = true;
					continue;
				}

				if ( $char === $quote ) {
					$quote = '';
				}

				continue;
			}

			// Outside a string, a comment runs to the end of the line and anything in
			// it, semicolons included, is not SQL.
			if ( $this->starts_comment( $sql, $i ) ) {
				$newline = strpos( $sql, "\n", $i );

				if ( false === $newline ) {
					// The comment is unterminated, so it may continue past this chunk.
					return $this->result( $statements, $ends, ltrim( substr( $sql, $i ) ) );
				}

				// The newline that ends the comment still separates the tokens either
				// side of it; dropping it would fuse them into one word.
				$current .= "\n";
				$i        = $newline;
				continue;
			}

			// Block comments. mysqldump files are full of these, and the /*! form is
			// an executable comment whose body is real SQL that must be kept.
			if ( '/' === $char && '*' === ( $sql[ $i + 1 ] ?? '' ) ) {
				$close = strpos( $sql, '*/', $i + 2 );

				if ( false === $close ) {
					// Unterminated: it may continue past this chunk.
					return $this->result( $statements, $ends, substr( $sql, $i ) );
				}

				if ( '!' === ( $sql[ $i + 2 ] ?? '' ) ) {
					// Executable comment: keep the body, dropping the version prefix.
					$stripped = $this->strip_version_prefix( substr( $sql, $i + 3, $close - ( $i + 3 ) ) );

					if ( null === $stripped ) {
						// PCRE gave up. Casting null to a string would drop
						// the whole executable comment - SQL that has to run,
						// silently missing from a restore that then reported
						// success. The chunk is refused instead.
						return $this->refused();
					}

					$current .= $stripped;
				} else {
					// A plain block comment is a token separator, so it leaves one
					// behind rather than fusing whatever surrounded it.
					$current .= ' ';
				}

				$i = $close + 1;
				continue;
			}

			if ( "'" === $char || '"' === $char ) {
				$quote    = $char;
				$current .= $char;
				continue;
			}

			if ( ';' === $char ) {
				$current .= $char;
				$trimmed  = trim( $current );

				if ( '' !== $trimmed ) {
					$statements[] = $trimmed;
					// Offset just past the terminator, so a caller executing only
					// part of a chunk can resume at a real statement boundary.
					$ends[] = $i + 1;
				}

				$current = '';
				continue;
			}

			$current .= $char;
		}

		// Only the tail's leading whitespace is stripped: nothing quoted can start
		// before the first non-whitespace byte, so that is inter-statement padding.
		// Its trailing bytes are kept exactly - the tail can end mid-string, where
		// "whitespace" is real row data the caller will rejoin with the next chunk.
		return $this->result( $statements, $ends, ltrim( $current ) );
	}

	/**
	 * Whether a comment starts at this position.
	 *
	 * @param string $sql      Full chunk.
	 * @param int    $position Offset to test.
	 * @return bool
	 */
	private function starts_comment( string $sql, int $position ): bool {
		if ( '#' === $sql[ $position ] ) {
			return true;
		}

		// Only "-- " (or -- at end of line) is a comment in MySQL; "--" alone can be
		// part of an expression.
		return '-' === $sql[ $position ]
			&& '-' === ( $sql[ $position + 1 ] ?? '' )
			&& in_array( $sql[ $position + 2 ] ?? "\n", array( ' ', "\t", "\n", "\r" ), true );
	}

	/**
	 * Build the return value.
	 *
	 * @param array<string> $statements Complete statements.
	 * @param array<int>    $ends       Byte offset just past each statement.
	 * @param string        $remainder  Incomplete tail.
	 * @return array{statements: array<string>, ends: array<int>, remainder: string, failed: bool}
	 */
	private function result( array $statements, array $ends, string $remainder ): array {
		return array(
			'statements' => $statements,
			'ends'       => $ends,
			'remainder'  => $remainder,
			'failed'     => false,
		);
	}

	/**
	 * Drop the version prefix from an executable comment's body
	 * (`/*!40101 SET ...` -> ` SET ...`), or null when the regex engine gave
	 * up.
	 *
	 * Its own method, and `protected`, so the null branch can be exercised:
	 * `\d+` does not backtrack, so no input can make PCRE give up on it
	 * once the pattern is JIT-compiled, and the branch would otherwise be
	 * unreachable from a test while remaining entirely reachable on a host
	 * with different PCRE limits.
	 *
	 * @param string $body The comment body, after the `!`.
	 * @return string|null
	 */
	protected function strip_version_prefix( string $body ): ?string {
		$stripped = preg_replace( '/^\d+/', '', $body );

		return is_string( $stripped ) ? $stripped : null;
	}

	/**
	 * The answer when the chunk could not be split safely.
	 *
	 * No statements at all, deliberately: a caller that ran the ones found
	 * before the failure would have applied half a dump. The caller reports
	 * a failed restore.
	 *
	 * @return array{statements: array<string>, ends: array<int>, remainder: string, failed: bool}
	 */
	private function refused(): array {
		return array(
			'statements' => array(),
			'ends'       => array(),
			'remainder'  => '',
			'failed'     => true,
		);
	}
}
