<?php
/**
 * Plain-text notifications about rollbacks.
 *
 * @package DragonSafeUpdates
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Emails class.
 *
 * Two audiences. The site owner gets a mail when an update was rolled back, or
 * when a rollback itself failed: who, which versions, why, what was restored,
 * and where to read the rest. And core's own auto-update summary gets a short
 * "Safe Updates" section appended, so the one mail that already lands after a
 * background update carries our verdicts instead of a second mail arriving
 * beside it.
 *
 * Everything is plain text: these go out through `wp_mail()` with no HTML
 * content type, so markup would show up as markup.
 */
class Emails {

	/**
	 * Settings accessor.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Update row store.
	 *
	 * @var Updates_Store
	 */
	private Updates_Store $updates;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings accessor.
	 * @param Updates_Store $updates  Update row store.
	 */
	public function __construct( Settings $settings, Updates_Store $updates ) {
		$this->settings = $settings;
		$this->updates  = $updates;
	}

	/**
	 * Tell the owner an update was rolled back.
	 *
	 * Silently does nothing when the `email_on_rollback` setting is off -
	 * the one switch for every mail about a broken update.
	 *
	 * @param array<string,mixed> $update_row The `dsu_updates` row, decoded.
	 * @return bool Whether the mail was accepted for delivery.
	 */
	public function rollback( array $update_row ): bool {
		$slug = (string) ( $update_row['slug'] ?? '' );

		$subject = sprintf(
			/* translators: 1: site name, 2: package slug. */
			__( '[%1$s] Safe Updates rolled back %2$s', 'dragon-safe-updates' ),
			self::site_name(),
			$slug
		);

		$body = self::intro(
			$update_row,
			sprintf(
				/* translators: %s: package slug. */
				__( 'The update to %s was rolled back because the site stopped working.', 'dragon-safe-updates' ),
				$slug
			),
			'rolled_back'
		);

		return $this->send( $update_row, $subject, $body );
	}

	/**
	 * Tell the owner a rollback did not fix the site.
	 *
	 * @param array<string,mixed> $update_row The `dsu_updates` row, decoded.
	 * @return bool Whether the mail was accepted for delivery.
	 */
	public function rollback_failed( array $update_row ): bool {
		$slug = (string) ( $update_row['slug'] ?? '' );

		$subject = sprintf(
			/* translators: 1: site name, 2: package slug. */
			__( '[%1$s] Safe Updates: %2$s could not be rolled back', 'dragon-safe-updates' ),
			self::site_name(),
			$slug
		);

		$body = self::intro(
			$update_row,
			sprintf(
				/* translators: %s: package slug. */
				__( 'The update to %s broke the site and the rollback did not fix it. The site is still failing and needs attention.', 'dragon-safe-updates' ),
				$slug
			),
			'rollback_failed'
		);

		return $this->send( $update_row, $subject, $body );
	}

	/**
	 * The update broke the site and was NOT rolled back (automatic rollback
	 * is off, or there was nothing to roll back from). Same urgency as a
	 * failed rollback: the site is failing right now.
	 *
	 * Governed by the same setting as the other two, via `send()`: one
	 * switch covers every mail about a broken update, and the settings
	 * screen says so.
	 *
	 * @param array<string,mixed> $update_row The `dsu_updates` row.
	 * @return bool Whether a mail was handed to `wp_mail()`.
	 */
	public function update_failed( array $update_row ): bool {
		$slug = (string) ( $update_row['slug'] ?? '' );

		$subject = sprintf(
			/* translators: 1: site name, 2: package slug. */
			__( '[%1$s] Safe Updates: %2$s broke the site and was NOT rolled back', 'dragon-safe-updates' ),
			self::site_name(),
			$slug
		);

		$body = self::intro(
			$update_row,
			sprintf(
				/* translators: %s: package slug. */
				__( 'The update to %s broke the site and was NOT rolled back, because automatic rollback is switched off or there was no snapshot to roll back from. The site is still failing and needs attention. If a snapshot was taken, History offers a one-click rollback.', 'dragon-safe-updates' ),
				$slug
			),
			'updated'
		);

		return $this->send( $update_row, $subject, $body );
	}

	/**
	 * Append a "Safe Updates" section to core's auto-update email.
	 *
	 * Hooked to `auto_plugin_theme_update_email`, whose first argument is the
	 * `wp_mail()` argument array (`to`, `subject`, `body`, `headers`) - not a
	 * body string. Each package named in the two result sets is looked up in
	 * `dsu_updates` for the last hour; packages with no row (Safe Updates was
	 * not involved, or the run failed before it could record one) are simply
	 * not listed, and a section with nothing in it is not added at all.
	 *
	 * @param array<string,mixed>|mixed                  $email              The `wp_mail()` arguments.
	 * @param string                                     $type               'success', 'fail', 'critical' or 'mixed'.
	 * @param array<string,array<int,object>>            $successful_updates Updates that worked, keyed by type.
	 * @param array<string,array<int,object>>            $failed_updates     Updates that did not, keyed by type.
	 * @return array<string,mixed>|mixed The (possibly amended) arguments.
	 */
	public function append_auto_update_lines( $email, string $type, array $successful_updates, array $failed_updates ) {
		unset( $type );

		if ( ! is_array( $email ) || ! isset( $email['body'] ) || ! is_string( $email['body'] ) ) {
			return $email;
		}

		$heading = self::section_heading();

		if ( str_contains( $email['body'], $heading ) ) {
			return $email;
		}

		$since = time() - HOUR_IN_SECONDS;
		$lines = array();

		foreach ( self::packages_in( $successful_updates, $failed_updates ) as $package ) {
			$row = $this->updates->recent_for_package( $package['type'], $package['slug'], $since );

			if ( null === $row ) {
				continue;
			}

			$lines[] = sprintf(
				/* translators: 1: package slug, 2: version before the update, 3: version after it, 4: what Safe Updates found, e.g. "tested OK". */
				__( '- %1$s %2$s -> %3$s: %4$s', 'dragon-safe-updates' ),
				(string) $row['slug'],
				(string) ( $row['from_version'] ?? '?' ),
				(string) ( $row['to_version'] ?? '?' ),
				self::verdict_phrase( (string) ( $row['verdict'] ?? '' ) )
			);
		}

		if ( array() === $lines ) {
			return $email;
		}

		$email['body'] = rtrim( $email['body'] )
			. "\n\n"
			. $heading
			. "\n\n"
			. implode( "\n", $lines )
			. "\n\n"
			. self::history_url();

		return $email;
	}

	/**
	 * The heading that opens the section appended to core's auto-update
	 * email. Also how `append_auto_update_lines()` recognises a body it has
	 * already appended to, so a filter that runs twice adds it once.
	 *
	 * @return string
	 */
	public static function section_heading(): string {
		return __( 'Safe Updates checked these after they installed:', 'dragon-safe-updates' );
	}

	/**
	 * The History screen's URL.
	 *
	 * @return string
	 */
	public static function history_url(): string {
		return admin_url( 'index.php?page=dragon-safe-updates&tab=history' );
	}

	/**
	 * Every package named in core's two auto-update result sets, as type/slug
	 * pairs. A plugin is identified by its basename, a theme by its
	 * stylesheet directory, exactly as `WP_Automatic_Updater` puts them on
	 * `$item->item`.
	 *
	 * @param array<string,array<int,object>> $successful_updates Updates that worked.
	 * @param array<string,array<int,object>> $failed_updates     Updates that did not.
	 * @return array<int,array{type:string,slug:string}>
	 */
	private static function packages_in( array $successful_updates, array $failed_updates ): array {
		$packages = array();
		$seen     = array();

		foreach ( array( $successful_updates, $failed_updates ) as $set ) {
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				foreach ( (array) ( $set[ $type ] ?? array() ) as $entry ) {
					$item = is_object( $entry ) && isset( $entry->item ) ? $entry->item : null;

					if ( ! is_object( $item ) ) {
						continue;
					}

					$slug = 'plugin' === $type
						? dirname( (string) ( $item->plugin ?? '' ) )
						: (string) ( $item->theme ?? '' );

					if ( '' === $slug || '.' === $slug || isset( $seen[ $type . '|' . $slug ] ) ) {
						continue;
					}

					$seen[ $type . '|' . $slug ] = true;

					$packages[] = array(
						'type' => $type,
						'slug' => $slug,
					);
				}
			}
		}

		return $packages;
	}

	/**
	 * A verdict as a sentence fragment.
	 *
	 * @param string $verdict The row's verdict.
	 * @return string
	 */
	private static function verdict_phrase( string $verdict ): string {
		$phrases = array(
			'passed'            => __( 'tested OK', 'dragon-safe-updates' ),
			'passed_with_flags' => __( 'tested OK, with flags to review', 'dragon-safe-updates' ),
			'rolled_back'       => __( 'rolled back', 'dragon-safe-updates' ),
			'rollback_failed'   => __( 'rolled back, and the site is still failing', 'dragon-safe-updates' ),
			'failed'            => __( 'broke the site and was NOT rolled back', 'dragon-safe-updates' ),
			'unprotected'       => __( 'not protected (single-file plugin)', 'dragon-safe-updates' ),
			'untested'          => __( 'untested', 'dragon-safe-updates' ),
			'held'              => __( 'held, so it was not installed', 'dragon-safe-updates' ),
		);

		return $phrases[ $verdict ] ?? $verdict;
	}

	/**
	 * The versions line, worded for what happened to them.
	 *
	 * @param array<string,mixed> $row      The `dsu_updates` row.
	 * @param string              $versions `rolled_back`, `rollback_failed` or `updated`.
	 * @return string
	 */
	private static function versions_line( array $row, string $versions ): string {
		$from = (string) ( $row['from_version'] ?? '?' );
		$to   = (string) ( $row['to_version'] ?? '?' );

		if ( 'rolled_back' === $versions ) {
			return sprintf(
				/* translators: 1: the new version the rollback moved away from, 2: the old version it went back to. */
				__( 'Rolled back from %1$s to %2$s', 'dragon-safe-updates' ),
				$to,
				$from
			);
		}

		if ( 'rollback_failed' === $versions ) {
			return sprintf(
				/* translators: 1: the new version, 2: the old version the rollback tried to go back to. */
				__( 'Tried to roll back from %1$s to %2$s', 'dragon-safe-updates' ),
				$to,
				$from
			);
		}

		return sprintf(
			/* translators: 1: the version before the update, 2: the version the update installed. */
			__( 'Updated from %1$s to %2$s', 'dragon-safe-updates' ),
			$from,
			$to
		);
	}

	/**
	 * The body every rollback mail shares: what happened, the versions, what
	 * was blamed, every restore step, and where to read more.
	 *
	 * @param array<string,mixed> $row      The `dsu_updates` row.
	 * @param string              $lead     The opening sentence.
	 * @param string              $versions `rolled_back`, `rollback_failed` or `updated`:
	 *                                      which way round the versions are read.
	 * @return string
	 */
	private static function intro( array $row, string $lead, string $versions ): string {
		$path = (string) ( $row['path'] ?? '' );

		$lines = array(
			$lead,
			'',
			sprintf(
				/* translators: 1: package slug, 2: package type, e.g. "Plugin". */
				__( 'Package: %1$s (%2$s)', 'dragon-safe-updates' ),
				(string) ( $row['slug'] ?? '' ),
				Labels::package_type( (string) ( $row['type'] ?? '' ) )
			),
			self::versions_line( $row, $versions ),
			sprintf(
				/* translators: %s: where the update was started from, e.g. "Automatic update". */
				__( 'Started from: %s', 'dragon-safe-updates' ),
				'' === $path ? __( 'unknown', 'dragon-safe-updates' ) : ( Admin::path_choices()[ $path ] ?? $path )
			),
		);

		$attributed = (string) ( $row['attributed_to'] ?? '' );

		if ( '' !== $attributed ) {
			$lines[] = sprintf(
				/* translators: 1: package slug, 2: how the failure was traced to it. */
				__( 'Blamed on: %1$s (%2$s)', 'dragon-safe-updates' ),
				$attributed,
				Labels::attribution_strategy( (string) ( $row['attribution_strategy'] ?? 'unknown' ) )
			);
		}

		$reason = trim( (string) ( $row['skin_message'] ?? '' ) );

		if ( '' !== $reason ) {
			$lines[] = '';
			$lines[] = $reason;
		}

		$steps = self::step_lines( $row );

		if ( array() !== $steps ) {
			$lines[] = '';
			$lines[] = __( 'What was restored:', 'dragon-safe-updates' );
			$lines[] = '';

			foreach ( $steps as $step ) {
				$lines[] = $step;
			}
		}

		$lines[] = '';
		$lines[] = __( 'Full detail, including every probe result:', 'dragon-safe-updates' );
		$lines[] = self::history_url();

		return implode( "\n", $lines );
	}

	/**
	 * The restore steps, one readable line each.
	 *
	 * @param array<string,mixed> $row The `dsu_updates` row.
	 * @return array<int,string>
	 */
	private static function step_lines( array $row ): array {
		$lines = array();

		foreach ( (array) ( $row['restore_steps'] ?? array() ) as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}

			$name   = Labels::step( (string) ( $step['step'] ?? '' ) );
			$detail = Labels::step_detail( (string) ( $step['detail'] ?? '' ) );

			$lines[] = empty( $step['ok'] )
				? sprintf(
					/* translators: 1: restore step, e.g. "files", 2: what happened. */
					__( '- [failed] %1$s: %2$s', 'dragon-safe-updates' ),
					$name,
					$detail
				)
				: sprintf(
					/* translators: 1: restore step, e.g. "files", 2: what happened. */
					__( '- [ok] %1$s: %2$s', 'dragon-safe-updates' ),
					$name,
					$detail
				);
		}

		return $lines;
	}

	/**
	 * Send to the site admin, plus the user who started the update when that
	 * is someone else.
	 *
	 * @param array<string,mixed> $row     The `dsu_updates` row.
	 * @param string              $subject Subject line.
	 * @param string              $body    Plain-text body.
	 * @return bool
	 */
	private function send( array $row, string $subject, string $body ): bool {
		if ( ! $this->settings->get( 'email_on_rollback' ) ) {
			return false;
		}

		$recipients = self::recipients( $row );

		if ( array() === $recipients ) {
			return false;
		}

		return (bool) wp_mail( $recipients, $subject, $body );
	}

	/**
	 * The de-duplicated recipient list.
	 *
	 * @param array<string,mixed> $row The `dsu_updates` row.
	 * @return array<int,string>
	 */
	private static function recipients( array $row ): array {
		$recipients = array();

		$admin = (string) get_option( 'admin_email' );

		if ( '' !== $admin ) {
			$recipients[] = $admin;
		}

		$user_id = (int) ( $row['initiated_by'] ?? 0 );

		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );

			if ( is_object( $user ) && ! empty( $user->user_email ) ) {
				$recipients[] = (string) $user->user_email;
			}
		}

		return array_values( array_unique( $recipients ) );
	}

	/**
	 * The site's name, for the subject line.
	 *
	 * @return string
	 */
	private static function site_name(): string {
		$name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );

		return '' !== $name ? $name : (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	}
}
