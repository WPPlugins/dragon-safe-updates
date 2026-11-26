<?php
/**
 * Secret-shaped option masking, for display and export.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Redactor class.
 *
 * Masks option values before an options diff is shown on a results screen or
 * exported anywhere a snapshot's raw content might be exposed. Two
 * independent triggers: the option's NAME looking secret-shaped, and the
 * VALUE itself looking like a bearer token/API key regardless of name - a
 * third-party plugin can store a key under an innocuous-looking option name.
 */
class Redactor {

	/**
	 * Matches an option name that suggests its value is sensitive.
	 */
	private const SECRET_NAME_PATTERN = '/(key|secret|token|password|passwd|salt|auth|credential|private)/i';

	/**
	 * Matches a value that looks like an opaque token/API key: 20 or more
	 * characters of only letters, digits, underscore or hyphen - regardless
	 * of the option name it's stored under.
	 */
	private const TOKEN_LOOKING_PATTERN = '/^[A-Za-z0-9_\-]{20,}$/';

	/**
	 * The mask prefix every redacted value gets.
	 */
	private const MASK = '****';

	/**
	 * Whether an option name suggests a secret value.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function is_secret_name( string $name ): bool {
		return 1 === preg_match( self::SECRET_NAME_PATTERN, $name );
	}

	/**
	 * Mask a value, keeping its last two characters when the value is long
	 * enough for that to still hide it - a short value has two of its
	 * characters be too much of the whole secret to leave visible.
	 *
	 * @param string $value Value to mask.
	 * @return string
	 */
	public static function mask( string $value ): string {
		if ( strlen( $value ) > 8 ) {
			return self::MASK . substr( $value, -2 );
		}

		return self::MASK;
	}

	/**
	 * Mask every row whose name looks secret or whose value looks like a
	 * token, leaving everything else untouched.
	 *
	 * @param array<string,array{v:string,a:string}> $rows Option rows, keyed by name.
	 * @return array<string,array{v:string,a:string}>
	 */
	public static function redact_options( array $rows ): array {
		foreach ( $rows as $name => $row ) {
			$value = (string) ( $row['v'] ?? '' );

			if ( self::is_secret_name( (string) $name ) || 1 === preg_match( self::TOKEN_LOOKING_PATTERN, $value ) ) {
				$row['v']      = self::mask( $value );
				$rows[ $name ] = $row;
			}
		}

		return $rows;
	}

	/**
	 * What a URL is reduced to when PCRE gives up on the whole text, in
	 * English; the text itself is translated where it is returned.
	 */
	public const REDACTION_FAILED = '[redaction failed]';

	/**
	 * Reduce every URL in a piece of text to its scheme, host and the last
	 * segment of its path.
	 *
	 * A premium plugin's download URL carries its licence key, and a failed
	 * download quotes the URL into a restore step, a History row and an
	 * email. The key is not only ever in the query string: vendors put it in
	 * the userinfo (`https://key:x@vendor.example/...`) and in a path
	 * segment (`/download/<key>/package.zip`) just as often. So the host is
	 * kept, because it is what makes a failed download diagnosable, and
	 * everything that can carry a secret goes: the userinfo entirely, the
	 * path down to `/.../<basename>`, and the query with it.
	 *
	 * On a PCRE failure the whole text becomes `[redaction failed]` rather
	 * than passing through unredacted. This is the one place that trade is
	 * the right way round: everywhere else an unredacted message is worse
	 * than a blank one only in theory, whereas here the text is KNOWN to be
	 * the kind that carries licence keys.
	 *
	 * @param string $text Text to redact.
	 */
	public static function redact_urls( string $text ): string {
		$redacted = preg_replace_callback(
			'/https?:\/\/\S+/',
			static function ( array $matches ): string {
				return self::safe_url( $matches[0] );
			},
			$text
		);

		return null === $redacted ? __( '[redaction failed]', 'dragon-safe-updates' ) : $redacted;
	}

	/**
	 * One URL, reduced to what is safe to show. PURE.
	 *
	 * Split with a regex rather than `wp_parse_url()`, which is not
	 * byte-safe: PHP's `parse_url()` rewrites bytes it dislikes inside the
	 * path, turning a multibyte character in a filename into mojibake. This
	 * text goes on a screen and into an email, so the bytes it keeps have to
	 * be the bytes that were there.
	 *
	 * Any trailing punctuation the surrounding sentence contributed (a full
	 * stop, a closing bracket, an ellipsis) is carried through untouched, so
	 * a redacted URL still reads as part of the sentence it was quoted in.
	 *
	 * @param string $url The matched URL, possibly with trailing punctuation.
	 */
	public static function safe_url( string $url ): string {
		$trailing = '';

		// ASCII punctuation only, so a multibyte character at the end of the
		// match is left whole: every byte of one is >= 0x80 and cannot match
		// this class.
		if ( 1 === preg_match( '/[.,;:!?)\]}\'"]+$/', $url, $tail ) ) {
			$trailing = $tail[0];
			$url      = substr( $url, 0, -strlen( $tail[0] ) );
		}

		if ( 1 !== preg_match( '#^(https?)://([^/?\#]*)([^?\#]*)#i', $url, $parts ) ) {
			// Not a URL this can take apart, so nothing about it can be
			// trusted to be safe to show.
			return self::MASK . $trailing;
		}

		$scheme = strtolower( $parts[1] );

		// The userinfo is DROPPED, never masked into the result: half a
		// credential is still a credential, and the host alone is what makes
		// a failed download diagnosable. Split at the LAST `@`, since a
		// password may legitimately contain one.
		$authority = (string) $parts[2];
		$at        = strrpos( $authority, '@' );
		$host      = false === $at ? $authority : substr( $authority, $at + 1 );

		if ( '' === $host ) {
			return self::MASK . $trailing;
		}

		// `user:pa/ss@host`: a password holding a slash ends the authority
		// early, and what is left looks like a host with a port that is not
		// a number. That is a credential, and no part of it is shown.
		if ( ! str_starts_with( $host, '[' ) && 1 === preg_match( '/:(?!\d*$)/', $host ) ) {
			return self::MASK . $trailing;
		}

		$segments = array_values( array_filter( explode( '/', (string) $parts[3] ), static fn( string $part ): bool => '' !== $part ) );

		if ( array() === $segments ) {
			return $scheme . '://' . $host . '/' . $trailing;
		}

		$last = (string) end( $segments );

		if ( self::looks_like_a_token( $last ) ) {
			return $scheme . '://' . $host . '/...' . $trailing;
		}

		return $scheme . '://' . $host . '/.../' . $last . $trailing;
	}

	/**
	 * Whether a URL's last path segment is more likely a key than a name.
	 * PURE.
	 *
	 * Vendors put the licence token there as often as in the query string
	 * (`/package_download/<token>`), and some name the file after the key
	 * (`<key>.zip`). A segment of twenty or more characters with no file
	 * extension is dropped; so is a file whose name, extension aside, is
	 * one unbroken run of letters and digits with a digit in it. A readable
	 * package name (`advanced-custom-fields-pro.zip`) is kept.
	 *
	 * @param string $segment Last path segment.
	 */
	private static function looks_like_a_token( string $segment ): bool {
		if ( 1 !== preg_match( '/^(.*)\.([A-Za-z0-9]{1,5})$/', $segment, $parts ) ) {
			return strlen( $segment ) >= 20;
		}

		$stem = (string) $parts[1];

		return strlen( $stem ) >= 20 && 1 === preg_match( '/^[A-Za-z0-9]+$/', $stem ) && 1 === preg_match( '/\d/', $stem );
	}

	/**
	 * Reduce every path into the snapshot store to its basename.
	 *
	 * The store's random directory name is what keeps its files from being
	 * fetched, so it never goes into a message a person or a mailbox sees:
	 * History, restore steps, emails, `WP_Error` messages. The full path
	 * belongs in the error's data and the PHP error log only. The store's own
	 * root has no safe basename - that IS the secret - so it becomes a label.
	 *
	 * @param string $text Text that may quote a storage path.
	 */
	public static function storage_paths( string $text ): string {
		$redacted = preg_replace_callback(
			'#(?:[A-Za-z]:)?[^\s"\'<>()]*[/\\\\]dragon-safe-updates-[A-Za-z0-9]+((?:[/\\\\][^\s"\'<>()]*)?)#',
			static function ( array $matches ): string {
				$rest = trim( str_replace( '\\', '/', (string) $matches[1] ), '/' );

				return '' === $rest ? __( '[snapshot store]', 'dragon-safe-updates' ) : basename( $rest );
			},
			$text
		);

		return self::or_unchanged( $redacted, $text );
	}

	/**
	 * A `preg_replace_callback()` result, or the original text when the
	 * engine gave up.
	 *
	 * PCRE returns null on a backtrack or recursion limit, and casting that
	 * to a string blanks the text: a `WP_Error` message, a restore step or
	 * an email body would arrive empty, which reads as "nothing went wrong".
	 * The unredacted original is the lesser of the two, and these patterns
	 * only ever run over messages this plugin is about to show anyway.
	 *
	 * @param string|null $result   What PCRE returned.
	 * @param string      $original The text it was given.
	 */
	private static function or_unchanged( ?string $result, string $original ): string {
		return null === $result ? $original : $result;
	}
}
