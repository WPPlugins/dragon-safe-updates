<?php
/**
 * Runs scrape-key probes against a set of site URLs and collects verdicts.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The engine (Task 11) calls `run()` after an update with the targets
 * `Probe_Targets::resolve()` built. Each target is probed with a fresh
 * scrape key, retried on maintenance mode, once more as a GET when nothing
 * came back at all, and once more as a POST when a cache appears to have
 * swallowed the scrape markers, and short-circuited early when `stop_on` says
 * to and a probe already looks bad enough.
 *
 * `DRAGONSAFEUPDATES_LOOPBACK_BASE` (optional constant, define in `wp-config.php`):
 * an escape hatch for reverse proxies and containers where the site's own
 * public host is not reachable from the server itself - the same mechanism
 * Dragon Speed Doctor's `Loopback` class uses (`loopback_base()`/`validate_base()`/
 * `apply_base()`/`is_private_ip()`/`resolve_host()` below are that same code,
 * copied and renamed). It is honoured ONLY when it resolves to a private or
 * loopback address; a public host is silently ignored, so a probe can never
 * be tricked into sending cookies, tokens or Basic-auth credentials off-site.
 * When honoured, the request goes to the base instead of the target's own
 * host, with the target's original host sent as a `Host` header so WordPress
 * still routes it correctly.
 */
class Prober {
	/**
	 * Response body cap: a fatal error page or a runaway output buffer
	 * should never make a probe read gigabytes.
	 */
	private const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

	/**
	 * How long a minted scrape key transient lives.
	 */
	private const SCRAPE_KEY_TTL = 60;

	/**
	 * How long an attached auth cookie is valid for.
	 */
	private const AUTH_COOKIE_TTL = 2 * MINUTE_IN_SECONDS;

	/**
	 * Maintenance-mode retries before giving up on a target.
	 */
	private const MAINTENANCE_RETRIES = 3;

	/**
	 * Seconds to wait between maintenance retries.
	 */
	private const MAINTENANCE_WAIT = 2;

	/**
	 * Seconds to wait before retrying a target that did not answer at all.
	 * One second is enough for a PHP-FPM pool that was still restarting when
	 * the first request arrived, and short enough not to blow the budget.
	 */
	private const TRANSPORT_RETRY_WAIT = 1;

	/**
	 * What `run()`'s `stop_on` option accepts.
	 *
	 * @var array<int,string>
	 */
	private const STOP_MODES = array( 'none', 'broken', 'hard' );

	/**
	 * Probe every target, in order.
	 *
	 * `opts`:
	 * - `timeout` (int): per-request timeout, defaults to `Settings::get( 'probe_timeout' )`.
	 * - `budget` (int): total wall-clock seconds for the whole run, defaults to `Settings::get( 'run_budget' )`.
	 * - `stop_on` (string): when to stop probing further targets - `none` (the default),
	 *   `broken` (stop only on a breakage: a fatal, a 5xx, or no response at all - spec 1.7's
	 *   rule that a status-only candidate must not cut the run short) or `hard` (stop on any
	 *   hard-failure reason, which needs the run's `baseline` to judge).
	 * - `stop_on_hard` (bool): DEPRECATED alias kept for callers written before `stop_on` -
	 *   true maps to `hard`, false to `none`. `stop_on` wins when both are given.
	 * - `transport_retry` (bool): whether a target that did not answer at all is asked once more
	 *   (the default). Switched off where a bounded wall-clock cost matters more than confirming
	 *   a non-answer - the first-view preflight, which runs inside a page render.
	 * - `force_active` (string[]): plugin/theme basenames a Task 7 MU-plugin should force active for this probe.
	 * - `user_id` (int): user to mint auth cookies for; falls back to the current user, then the
	 *   lowest-ID administrator.
	 * - `baseline` (array<string,array>|null): the same targets' pre-update results, keyed by target key.
	 * - `mu_token` (callable|null): `fn( string $path, string $method ): string`, supplied by Task 7;
	 *   only consulted when `force_active` is non-empty.
	 * - `dns_resolver` (callable|null): `fn( string $host ): string[]`, overrides real DNS when validating
	 *   `DRAGONSAFEUPDATES_LOOPBACK_BASE`; tests inject one so a run never does a real lookup.
	 * - `sleep` (callable): the maintenance-retry waiter, defaults to `sleep()`; tests inject a no-op.
	 * - `clock` (callable): `fn(): float`, defaults to `microtime( true )`; tests inject a fake clock
	 *   so the budget cutoff is testable without a real wait.
	 *
	 * @param array<int,array{key:string,url:string,auth?:bool}> $targets Targets, as `Probe_Targets::resolve()` builds them.
	 * @param array<string,mixed>                                $opts    See above.
	 * @return array<string,array<string,mixed>> Keyed by target key.
	 */
	public static function run( array $targets, array $opts = array() ): array {
		$budget   = isset( $opts['budget'] ) ? (int) $opts['budget'] : (int) Settings::get( 'run_budget' );
		$stop_on  = self::stop_mode( $opts );
		$baseline = is_array( $opts['baseline'] ?? null ) ? $opts['baseline'] : array();
		$sleeper  = is_callable( $opts['sleep'] ?? null ) ? $opts['sleep'] : 'sleep';
		$clock    = is_callable( $opts['clock'] ?? null ) ? $opts['clock'] : static fn() => microtime( true );

		$ctx = array(
			'timeout'         => isset( $opts['timeout'] ) ? (int) $opts['timeout'] : (int) Settings::get( 'probe_timeout' ),
			'transport_retry' => ! array_key_exists( 'transport_retry', $opts ) || (bool) $opts['transport_retry'],
			'force_active'    => array_values( array_filter( (array) ( $opts['force_active'] ?? array() ) ) ),
			'mu_token'        => is_callable( $opts['mu_token'] ?? null ) ? $opts['mu_token'] : null,
			'user_id'         => self::resolve_user_id( $opts ),
			'dns_resolver'    => is_callable( $opts['dns_resolver'] ?? null ) ? $opts['dns_resolver'] : null,
		);

		$results = array();
		$start   = $clock();

		foreach ( $targets as $i => $target ) {
			$key = (string) ( $target['key'] ?? ( 'target-' . $i ) );

			if ( ( $clock() - $start ) > $budget ) {
				$results[ $key ] = array(
					'key'     => $key,
					'skipped' => 'budget',
				);
				continue;
			}

			$validated = self::validate_target_url( (string) ( $target['url'] ?? '' ) );

			if ( is_wp_error( $validated ) ) {
				// Never requested, so never tested: `skipped` keeps it out of
				// the verdict, the baseline and the "tested ..." line.
				$results[ $key ] = array(
					'key'     => $key,
					'error'   => 'invalid_url',
					'skipped' => 'invalid_url',
				);
				continue;
			}

			$result          = self::probe_target( $target, $key, $ctx, $sleeper, $baseline[ $key ] ?? null );
			$results[ $key ] = $result;

			if ( self::stops_here( $stop_on, $result, $baseline[ $key ] ?? null ) ) {
				break;
			}
		}

		return $results;
	}

	/**
	 * The stop mode a caller asked for, honouring the deprecated
	 * `stop_on_hard` boolean when `stop_on` is absent.
	 *
	 * @param array<string,mixed> $opts `run()`'s opts.
	 */
	private static function stop_mode( array $opts ): string {
		$mode = (string) ( $opts['stop_on'] ?? '' );

		if ( in_array( $mode, self::STOP_MODES, true ) ) {
			return $mode;
		}

		if ( array_key_exists( 'stop_on_hard', $opts ) ) {
			return empty( $opts['stop_on_hard'] ) ? 'none' : 'hard';
		}

		return 'none';
	}

	/**
	 * Whether this result ends the run.
	 *
	 * @param string                   $stop_on  Stop mode from `stop_mode()`.
	 * @param array<string,mixed>      $result   The result just collected.
	 * @param array<string,mixed>|null $baseline The same target's pre-update result, if known.
	 */
	private static function stops_here( string $stop_on, array $result, ?array $baseline ): bool {
		if ( 'broken' === $stop_on ) {
			$broken = Verdict::is_broken( $result );

			if ( null === $broken ) {
				return false;
			}

			// A target that was already failing this way before the update
			// is exonerated by the verdict, so it must not end the run
			// either: the targets after it are the only evidence left.
			return ! ( is_array( $baseline ) && Verdict::is_broken( $baseline ) === $broken );
		}

		if ( 'hard' === $stop_on ) {
			return null !== Verdict::is_hard( $result, $baseline );
		}

		return false;
	}

	/**
	 * Whether a URL is safe to probe: same host/scheme/port as `home_url()`,
	 * no userinfo. Re-checks what `Settings::sanitize()` already checked at
	 * save time, since a custom URL is stored ahead of the site it targets
	 * potentially changing (a domain move, a scheme switch to HTTPS).
	 *
	 * @param string $url Target URL.
	 * @return true|\WP_Error
	 */
	public static function validate_target_url( string $url ) {
		$result = Probe_Targets::validate_custom_url( $url, home_url( '/' ) );

		if ( ! is_wp_error( $result ) ) {
			return true;
		}

		// wp-admin, wp-login.php and the REST root are built from the
		// WordPress address, which may sit on another host, scheme or port
		// than the site address. Both are this site.
		$site = Probe_Targets::validate_custom_url( $url, site_url( '/' ) );

		return is_wp_error( $site ) ? $result : true;
	}

	/**
	 * Auth cookies for a user, valid for `AUTH_COOKIE_TTL` seconds - the same
	 * pattern Dragon Speed Doctor's `Loopback::fetch()` uses.
	 *
	 * @param int $user_id User to mint cookies for.
	 * @return \WP_Http_Cookie[]
	 */
	public static function auth_cookies( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$expire = time() + self::AUTH_COOKIE_TTL;

		return array(
			new \WP_Http_Cookie(
				array(
					'name'  => AUTH_COOKIE,
					'value' => wp_generate_auth_cookie( $user_id, $expire, 'auth' ),
				)
			),
			new \WP_Http_Cookie(
				array(
					'name'  => SECURE_AUTH_COOKIE,
					'value' => wp_generate_auth_cookie( $user_id, $expire, 'secure_auth' ),
				)
			),
			new \WP_Http_Cookie(
				array(
					'name'  => LOGGED_IN_COOKIE,
					'value' => wp_generate_auth_cookie( $user_id, $expire, 'logged_in' ),
				)
			),
		);
	}

	/**
	 * Reduce a loopback base to its origin (scheme://host[:port]), or ''
	 * unless the host is provably local.
	 *
	 * Copied from Dragon Speed Doctor's `Loopback::validate_base()` verbatim
	 * (see that class for the full rationale): the base names where the
	 * server can reach itself, not a page, so any path on the base is
	 * dropped. Accepted hosts are "localhost", a canonical dotted IPv4 or
	 * bracketed IPv6 literal in a loopback, private or link-local range, or a
	 * hostname whose every DNS address is in such a range - anything else,
	 * including a name that does not resolve, is refused, so cookies, tokens
	 * and Basic-auth credentials can only ever travel to the site's own host
	 * or a local address.
	 *
	 * @param string        $base     Configured base.
	 * @param callable|null $resolver fn(string $host): string[] returning A/AAAA addresses; DNS when null.
	 */
	public static function validate_base( string $base, ?callable $resolver = null ): string {
		$parts = wp_parse_url( trim( $base ) );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host   = strtolower( (string) $parts['host'] );
		$origin = strtolower( (string) ( $parts['scheme'] ?? 'http' ) ) . '://' . $host
			. ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );

		if ( 'localhost' === $host ) {
			return $origin;
		}

		// Bracketed IPv6 literal.
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$ip = substr( $host, 1, -1 );

			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return '';
			}

			return self::is_private_ip( $ip ) ? $origin : '';
		}

		// Anything made only of numeric labels (decimal, octal-looking or
		// 0x hex) must be a canonical dotted-quad IPv4; shorthand and integer
		// forms are refused rather than left to the resolver's own parsing.
		if ( preg_match( '/^(0x[0-9a-f]+|[0-9]+)(\.(0x[0-9a-f]+|[0-9]+))*$/', $host ) ) {
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return '';
			}

			return self::is_private_ip( $host ) ? $origin : '';
		}

		/*
		 * Hostname: syntactically valid labels, then every address it resolves to
		 * must be local. Underscores are allowed in a label because Docker
		 * Compose service names routinely contain them and they resolve normally;
		 * what keeps this safe is the address check below, not the label syntax.
		 */
		if ( ! preg_match( '/^[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*$/', $host ) ) {
			return '';
		}

		$addresses = null === $resolver ? self::resolve_host( $host ) : (array) $resolver( $host );

		if ( empty( $addresses ) ) {
			return '';
		}

		foreach ( $addresses as $address ) {
			if ( ! is_string( $address ) || ! self::is_private_ip( $address ) ) {
				return '';
			}
		}

		return $origin;
	}

	/**
	 * Point a request at the loopback base while keeping its own path and
	 * query, and report the Host header that keeps WordPress routing right.
	 *
	 * Copied from Dragon Speed Doctor's `Loopback::apply_base()` verbatim.
	 *
	 * @param string $url  Absolute URL on this site.
	 * @param string $base Validated origin from `validate_base()`.
	 * @return array{url: string, host: string} host is '' when the URL has no host and was left untouched.
	 */
	public static function apply_base( string $url, string $base ): array {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return array(
				'url'  => $url,
				'host' => '',
			);
		}

		$suffix = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

		return array(
			'url'  => rtrim( $base, '/' ) . $suffix,
			'host' => $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ),
		);
	}

	/**
	 * The validated `DRAGONSAFEUPDATES_LOOPBACK_BASE`, or '' when unset or
	 * not a private/loopback host. Validation can involve a DNS lookup, so
	 * the answer is kept for the rest of the request.
	 *
	 * Public so `Baseline::fingerprint()` can record which base a cached
	 * probe set was taken through: the same URL probed direct and through a
	 * container's loopback base can answer with different statuses, so a
	 * baseline taken through one is not a reading of the other.
	 *
	 * @param callable|null $resolver Passed straight through to `validate_base()`.
	 */
	public static function loopback_base( ?callable $resolver = null ): string {
		static $cached = null;

		if ( ! defined( 'DRAGONSAFEUPDATES_LOOPBACK_BASE' ) ) {
			return '';
		}

		if ( null === $cached ) {
			$cached = self::validate_base( (string) DRAGONSAFEUPDATES_LOOPBACK_BASE, $resolver );
		}

		return $cached;
	}

	/**
	 * Whether an IP literal is loopback, private or link-local.
	 *
	 * Copied from Dragon Speed Doctor's `Loopback::is_private_ip()` verbatim.
	 *
	 * @param string $ip Address to test.
	 */
	private static function is_private_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$ip = self::unmap_ipv4( $ip );

		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * The IPv4 address inside an IPv4-mapped IPv6 one (`::ffff:8.8.8.8`,
	 * `::ffff:808:808`), or the address unchanged. PURE.
	 *
	 * The whole `::ffff:0:0/96` block counts as reserved, so a mapped PUBLIC
	 * address would otherwise pass as local while the request it names goes
	 * to the public IPv4 host inside it.
	 *
	 * @param string $ip A valid IP literal.
	 */
	private static function unmap_ipv4( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Already validated; a failure is the handled case below.

		if ( ! is_string( $packed ) || 16 !== strlen( $packed ) || "\0\0\0\0\0\0\0\0\0\0\xff\xff" !== substr( $packed, 0, 12 ) ) {
			return $ip;
		}

		$ipv4 = inet_ntop( substr( $packed, 12 ) );

		return is_string( $ipv4 ) ? $ipv4 : $ip;
	}

	/**
	 * A and AAAA addresses for a hostname, empty when it does not resolve.
	 *
	 * Copied from Dragon Speed Doctor's `Loopback::resolve_host()` verbatim.
	 *
	 * @param string $host Hostname.
	 * @return string[]
	 */
	private static function resolve_host( string $host ): array {
		$addresses = array();

		$a = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Resolver failure is a normal, handled case.

		if ( is_array( $a ) ) {
			$addresses = $a;
		}

		$aaaa = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Resolver failure is a normal, handled case.

		if ( is_array( $aaaa ) ) {
			foreach ( $aaaa as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$addresses[] = (string) $record['ipv6'];
				}
			}
		}

		return $addresses;
	}

	/**
	 * Probe one target: GET, retried on maintenance mode, then one more GET
	 * when nothing came back at all, then a single POST retry if the GET's
	 * markers went missing on an otherwise-200 response.
	 *
	 * @param array<string,mixed>      $target   Target being probed.
	 * @param string                   $key      Target key.
	 * @param array<string,mixed>      $ctx      Run-wide context (see `run()`'s `$ctx` build-up).
	 * @param callable                 $sleeper  Maintenance-retry waiter.
	 * @param array<string,mixed>|null $baseline The same target's pre-update result, if known.
	 * @return array<string,mixed>
	 */
	private static function probe_target( array $target, string $key, array $ctx, callable $sleeper, ?array $baseline ): array {
		$url      = (string) ( $target['url'] ?? '' );
		$auth     = ! empty( $target['auth'] );
		$attempts = array();
		$result   = array(
			'key'          => $key,
			'status'       => 0,
			'ms'           => 0.0,
			'bytes'        => 0,
			'scrape'       => 'missing',
			'fatal'        => null,
			'expect_ok'    => false,
			'maintenance'  => false,
			'inconclusive' => true,
			'error'        => null,
		);

		for ( $try = 1; $try <= self::MAINTENANCE_RETRIES; $try++ ) {
			$result     = self::attempt( $target, $url, $key, 'get', $auth, $ctx, $baseline );
			$attempts[] = 'get';

			if ( ! $result['maintenance'] ) {
				break;
			}

			if ( $try < self::MAINTENANCE_RETRIES ) {
				( $sleeper )( self::MAINTENANCE_WAIT );
			}
		}

		// Nothing came back at all: a connection refused while PHP-FPM was
		// still coming back up, or a request that died before the end marker
		// with no status to show for it. That is exactly the shape an update
		// gets rolled back for, so it is confirmed with one more GET before
		// it is believed (spec 1.7).
		if ( ! empty( $ctx['transport_retry'] ) && self::needs_transport_retry( $result ) ) {
			( $sleeper )( self::TRANSPORT_RETRY_WAIT );

			$result     = self::attempt( $target, $url, $key, 'get', $auth, $ctx, $baseline );
			$attempts[] = 'get';
		}

		if ( Probe_Result::needs_post_retry( $result ) ) {
			$result     = self::attempt( $target, $url, $key, 'post', $auth, $ctx, $baseline );
			$attempts[] = 'post';
		}

		$result['attempts'] = $attempts;

		return $result;
	}

	/**
	 * Whether an attempt came back with no usable answer at all - a transport
	 * failure, or a missing end marker with no status code.
	 *
	 * @param array<string,mixed> $result A `Probe_Result::parse()` result.
	 */
	private static function needs_transport_retry( array $result ): bool {
		if ( ! empty( $result['maintenance'] ) ) {
			return false;
		}

		$status = (int) ( $result['status'] ?? 0 );

		// A 5xx with no markers is the web server answering for a PHP worker
		// that did not: the same shape a restarting pool gives for a moment.
		return null !== ( $result['error'] ?? null )
			|| ( 'missing' === ( $result['scrape'] ?? null ) && ( 0 === $status || $status >= 500 ) );
	}

	/**
	 * One HTTP attempt: mint a scrape key, send the request, parse the result.
	 *
	 * @param array<string,mixed>      $target   Target being probed.
	 * @param string                   $url      Target URL.
	 * @param string                   $key      Target key.
	 * @param string                   $method   'get' or 'post'.
	 * @param bool                     $auth     Whether to attach auth cookies.
	 * @param array<string,mixed>      $ctx      Run-wide context.
	 * @param array<string,mixed>|null $baseline The same target's pre-update result, if known.
	 * @return array<string,mixed>
	 */
	private static function attempt( array $target, string $url, string $key, string $method, bool $auth, array $ctx, ?array $baseline ): array {
		$minted   = Scrape_Key::mint( self::SCRAPE_KEY_TTL );
		$started  = microtime( true );
		$response = self::send( $url, $minted['key'], $minted['nonce'], $method, $auth, $ctx );
		$ms       = ( microtime( true ) - $started ) * 1000;

		return Probe_Result::parse(
			$target,
			$response,
			$minted['key'],
			$baseline,
			array(
				'ms'      => $ms,
				'attempt' => $method,
			)
		);
	}

	/**
	 * Send one scrape-key request.
	 *
	 * @param string              $url          Target URL.
	 * @param string              $scrape_key   Scrape key.
	 * @param string              $scrape_nonce Scrape nonce.
	 * @param string              $method       'get' or 'post'.
	 * @param bool                $auth         Whether to attach auth cookies.
	 * @param array<string,mixed> $ctx          Run-wide context (`timeout`, `force_active`, `mu_token`,
	 *                                          `user_id`, `dns_resolver`).
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function send( string $url, string $scrape_key, string $scrape_nonce, string $method, bool $auth, array $ctx ) {
		$url = add_query_arg(
			array(
				'wp_scrape_key'           => $scrape_key,
				'wp_scrape_nonce'         => $scrape_nonce,
				'dragonsafeupdates_probe' => (string) wp_rand( 100000, 999999 ),
			),
			$url
		);

		$headers = array(
			'Cache-Control'         => 'no-cache',
			'Pragma'                => 'no-cache',
			'X-Dragon-Safe-Updates' => 'probe',
		);

		$force_active = (array) $ctx['force_active'];
		$mu_token     = $ctx['mu_token'];

		if ( array() !== $force_active && null !== $mu_token ) {
			// Bound to the whole request target, query string included: the
			// path alone would let a captured token be replayed against any
			// other action on the same path for the rest of its 60 seconds.
			$target = Token::bound_target( $url );

			$headers['X-DSU-Token'] = (string) $mu_token( $target, strtoupper( $method ) );
		}

		// Pass through Basic auth exactly as core's own auto-updater loopback
		// does (`WP_Automatic_Updater::has_fatal_error()`), so a site behind
		// HTTP Basic auth (staging, an .htpasswd-gated dev box) can still be probed.
		// The credentials are opaque, so only control characters are removed
		// (FILTER_FLAG_STRIP_LOW): any other byte may be part of a valid password.
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$auth_user = (string) filter_var( wp_unslash( $_SERVER['PHP_AUTH_USER'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW );
			$auth_pass = (string) filter_var( wp_unslash( $_SERVER['PHP_AUTH_PW'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW );

			$headers['Authorization'] = 'Basic ' . base64_encode( $auth_user . ':' . $auth_pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic-auth credential encoding, not obfuscating code; matches core's own WP_Automatic_Updater::has_fatal_error().
		}

		// Escape hatch for reverse proxies and containers where the public
		// host is not reachable from the server itself: requests go to the
		// override base while the Host header keeps WordPress routing right.
		// The base is only honoured when it points at a private/loopback
		// host (validate_base() enforces this), so privileged cookies,
		// tokens and Basic-auth credentials can never be sent to a public one.
		$loopback_base = self::loopback_base( $ctx['dns_resolver'] );
		$allow_filter  = null;

		if ( '' !== $loopback_base ) {
			$rewritten = self::apply_base( $url, $loopback_base );

			if ( '' !== $rewritten['host'] ) {
				$headers['Host'] = $rewritten['host'];
				$url             = $rewritten['url'];
				$allow_filter    = self::loopback_host_allowance( $loopback_base );

				add_filter( 'http_request_host_is_external', $allow_filter, 10, 3 );
			}
		}

		$args = array(
			'timeout'             => (int) $ctx['timeout'],
			'headers'             => $headers,
			'redirection'         => 0,
			'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ),
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
		);

		if ( $auth ) {
			$args['cookies'] = self::auth_cookies( (int) $ctx['user_id'] );
		}

		try {
			// Same-host probe only - see validate_target_url(), checked again
			// just before this call. `wp_safe_remote_*()` sets `reject_unsafe_urls`,
			// which is why a rewritten loopback-base request needs the
			// `http_request_host_is_external` allowance above: the base host
			// legitimately differs from `home_url()`'s host and, when private,
			// core's own `wp_http_validate_url()` refuses it otherwise.
			return 'post' === $method
				? wp_safe_remote_post( $url, $args )
				: wp_safe_remote_get( $url, $args );
		} finally {
			if ( null !== $allow_filter ) {
				remove_filter( 'http_request_host_is_external', $allow_filter, 10 );
			}
		}
	}

	/**
	 * Build the `http_request_host_is_external` callback that lets a
	 * request-scoped loopback-base rewrite through `wp_safe_remote_*()`'s
	 * `reject_unsafe_urls` check, without opening that filter up for any
	 * other host - including one an unrelated `pre_http_request`/redirect
	 * chain might introduce while this callback happens to still be
	 * registered (it never is for long: `send()` removes it in a `finally`
	 * right after the request, success or not).
	 *
	 * @param string $loopback_base Validated origin from `validate_base()`.
	 */
	private static function loopback_host_allowance( string $loopback_base ): callable {
		$base_host = strtolower( rtrim( (string) wp_parse_url( $loopback_base, PHP_URL_HOST ), '.' ) );

		return static function ( $is_external, $host, $url ) use ( $base_host, $loopback_base ) {
			$host = strtolower( rtrim( (string) $host, '.' ) );

			if ( '' !== $base_host && $host === $base_host && str_starts_with( (string) $url, $loopback_base ) ) {
				return true;
			}

			return $is_external;
		};
	}

	/**
	 * The user to mint auth cookies for: the caller's explicit `user_id`,
	 * else the current user, else the lowest-ID administrator.
	 *
	 * @param array<string,mixed> $opts `run()`'s opts.
	 */
	private static function resolve_user_id( array $opts ): int {
		if ( isset( $opts['user_id'] ) && (int) $opts['user_id'] > 0 ) {
			return (int) $opts['user_id'];
		}

		$current = (int) get_current_user_id();

		if ( $current > 0 ) {
			return $current;
		}

		$ids = get_users(
			array(
				'role__in' => array( 'administrator' ),
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'number'   => 1,
				'fields'   => 'ID',
			)
		);

		return ! empty( $ids ) ? (int) $ids[0] : 0;
	}
}
