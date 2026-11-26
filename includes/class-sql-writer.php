<?php
/**
 * SQL dump writing.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Sql_Writer class.
 *
 * Turns row data into dump text. Escaping happens here rather than through the
 * database connection because a dump is written as a file, not executed, and it
 * must stay valid when replayed on a different server.
 */
class Sql_Writer {

	/**
	 * Largest INSERT statement to emit, in bytes.
	 *
	 * Well under the 4 MB minimum max_allowed_packet the transfer preflight
	 * insists on, leaving room for a single oversized row.
	 */
	public const DEFAULT_MAX_STATEMENT_BYTES = 1048576;

	/**
	 * Format a single value for a dump.
	 *
	 * @param string|null $value Raw column value.
	 * @return string
	 */
	public static function value( ?string $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		// Bytes that are not valid UTF-8 are not text: images, encrypted payloads and
		// compressed blobs all land here. Quoting them and relying on SET NAMES lets
		// the server reinterpret or reject the sequence, so they go out as a hex
		// literal and come back byte for byte. WordPress does not require mbstring,
		// so a PCRE UTF-8 validity check stands in where the extension is missing.
		if ( '' !== $value && ! self::is_utf8( $value ) ) {
			return '0x' . bin2hex( $value );
		}

		// Backslash is replaced first. Doing it later would escape the backslashes
		// introduced by the other replacements and double them.
		$escaped = str_replace(
			array( '\\', "\0", "\n", "\r", "'", "\x1A" ),
			array( '\\\\', '\\0', '\\n', '\\r', "\\'", '\\Z' ),
			$value
		);

		return "'" . $escaped . "'";
	}

	/**
	 * Whether a string is valid UTF-8.
	 *
	 * @param string $value Bytes to test.
	 * @return bool
	 */
	private static function is_utf8( string $value ): bool {
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( $value, 'UTF-8' );
		}

		// The /u modifier makes PCRE validate the subject as UTF-8; an invalid
		// sequence fails the match outright rather than matching the empty pattern.
		return 1 === preg_match( '//u', $value );
	}

	/**
	 * Quote an identifier.
	 *
	 * @param string $name Table or column name.
	 * @return string
	 */
	public static function identifier( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * Build a multi-row INSERT statement.
	 *
	 * @param string        $table   Table name.
	 * @param array<string> $columns Column names.
	 * @param array<array>  $rows    Rows of values.
	 * @return string
	 */
	public static function insert( string $table, array $columns, array $rows, int $max_bytes = self::DEFAULT_MAX_STATEMENT_BYTES ): string {
		if ( empty( $rows ) ) {
			return '';
		}

		$names  = implode( ', ', array_map( array( self::class, 'identifier' ), $columns ) );
		$prefix = 'INSERT INTO ' . self::identifier( $table ) . ' (' . $names . ') VALUES ';

		$sql    = '';
		$tuples = array();
		$length = 0;

		foreach ( $rows as $row ) {
			$values = array_map( array( self::class, 'value' ), array_values( $row ) );
			$tuple  = '(' . implode( ',', $values ) . ')';

			/*
			 * Split before the statement outgrows the receiving server's
			 * max_allowed_packet. The job engine grows batches into the thousands,
			 * and one oversized INSERT fails outright: by then the dump has already
			 * dropped the table it was about to refill.
			 */
			if ( ! empty( $tuples ) && $length + strlen( $tuple ) > $max_bytes ) {
				$sql   .= $prefix . implode( ',', $tuples ) . ";\n";
				$tuples = array();
				$length = 0;
			}

			$tuples[] = $tuple;
			$length  += strlen( $tuple ) + 1;
		}

		if ( ! empty( $tuples ) ) {
			$sql .= $prefix . implode( ',', $tuples ) . ";\n";
		}

		return $sql;
	}
}
