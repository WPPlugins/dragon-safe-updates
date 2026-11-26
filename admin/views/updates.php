<?php
/**
 * Updates tab: protection banner, pending updates, the safe-update queue.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

$dragonsafeupdates_rows = (array) $dragonsafeupdates_view['rows'];

?>
<div class="dragonsafeupdates-tab dragonsafeupdates-tab--updates">

	<div class="dragon-finding dragon-finding--<?php echo 'full' === $dragonsafeupdates_view['level'] ? 'ok' : 'warning'; ?> dragonsafeupdates-protection">
		<strong>
			<?php esc_html_e( 'Protection level', 'dragon-safe-updates' ); ?>
			<?php Admin::pill( Admin::level_variant( (string) $dragonsafeupdates_view['level'] ), (string) $dragonsafeupdates_view['level_label'] ); ?>
		</strong>

		<?php if ( array() === (array) $dragonsafeupdates_view['reasons'] ) : ?>
			<p><?php esc_html_e( 'Snapshots, probe tests and automatic rollback are all available on this site.', 'dragon-safe-updates' ); ?></p>
		<?php else : ?>
			<ul class="dragonsafeupdates-reasons">
				<?php foreach ( (array) $dragonsafeupdates_view['reasons'] as $dragonsafeupdates_reason ) : ?>
					<li><?php echo esc_html( (string) $dragonsafeupdates_reason ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
			<?php wp_nonce_field( 'dragonsafeupdates_preflight' ); ?>
			<input type="hidden" name="action" value="dragonsafeupdates_preflight" />
			<input type="hidden" name="tab" value="updates" />
			<button type="submit" class="button"><?php esc_html_e( 'Check now', 'dragon-safe-updates' ); ?></button>
			<?php if ( 0 < (int) $dragonsafeupdates_view['checked_at'] ) : ?>
				<span class="dragonsafeupdates-muted">
					<?php
					printf(
						/* translators: %s: how long ago the protection level was measured, e.g. "5 mins". */
						esc_html__( 'Last checked %s ago.', 'dragon-safe-updates' ),
						esc_html( human_time_diff( (int) $dragonsafeupdates_view['checked_at'], time() ) )
					);
					?>
				</span>
			<?php endif; ?>
		</form>
	</div>

	<?php if ( array() === $dragonsafeupdates_rows ) : ?>
		<div class="dragon-empty">
			<h2><?php esc_html_e( 'Nothing to update', 'dragon-safe-updates' ); ?></h2>
			<p><?php esc_html_e( 'Every plugin and theme on this site is on its latest version. When an update appears, it will be listed here so you can install it with a snapshot and a probe test.', 'dragon-safe-updates' ); ?></p>
		</div>
	<?php else : ?>

		<form
			id="dragonsafeupdates-queue-form"
			method="post"
			action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>"
		>
			<table class="wp-list-table widefat fixed striped dragonsafeupdates-updates">
				<thead>
					<tr>
						<td class="check-column">
							<input type="checkbox" id="dragonsafeupdates-check-all" aria-label="<?php esc_attr_e( 'Select every update', 'dragon-safe-updates' ); ?>" />
						</td>
						<th scope="col"><?php esc_html_e( 'Package', 'dragon-safe-updates' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Version', 'dragon-safe-updates' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Source', 'dragon-safe-updates' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Changes', 'dragon-safe-updates' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $dragonsafeupdates_rows as $dragonsafeupdates_row ) : ?>
						<?php $dragonsafeupdates_id = 'dragonsafeupdates-pkg-' . md5( (string) $dragonsafeupdates_row['type'] . '|' . (string) $dragonsafeupdates_row['file'] ); ?>
						<tr>
							<th scope="row" class="check-column">
								<?php if ( empty( $dragonsafeupdates_row['held'] ) ) : ?>
									<input
										type="checkbox"
										class="dragonsafeupdates-pick"
										id="<?php echo esc_attr( $dragonsafeupdates_id ); ?>"
										data-type="<?php echo esc_attr( (string) $dragonsafeupdates_row['type'] ); ?>"
										data-file="<?php echo esc_attr( (string) $dragonsafeupdates_row['file'] ); ?>"
										data-slug="<?php echo esc_attr( (string) $dragonsafeupdates_row['slug'] ); ?>"
										data-name="<?php echo esc_attr( (string) $dragonsafeupdates_row['name'] ); ?>"
									/>
								<?php endif; ?>
							</th>
							<td>
								<label for="<?php echo esc_attr( $dragonsafeupdates_id ); ?>">
									<strong><?php echo esc_html( (string) $dragonsafeupdates_row['name'] ); ?></strong>
								</label>
								<div class="dragonsafeupdates-muted"><?php echo esc_html( (string) $dragonsafeupdates_row['slug'] ); ?></div>
								<?php if ( ! empty( $dragonsafeupdates_row['held'] ) ) : ?>
									<?php Admin::pill( 'warning', __( 'Held by Safe Updates', 'dragon-safe-updates' ) ); ?>
									<div class="dragonsafeupdates-muted">
										<?php echo esc_html( (string) $dragonsafeupdates_row['hold_reason'] ); ?>
										<?php // Navigation to the Settings tab, not the clearing control itself - which lives there, and is the one thing called "Clear the hold". ?>
										<a href="<?php echo esc_url( (string) $dragonsafeupdates_row['hold_url'] ); ?>"><?php esc_html_e( 'Manage held versions', 'dragon-safe-updates' ); ?></a>
									</div>
								<?php endif; ?>
							</td>
							<td>
								<?php
								printf(
									/* translators: 1: version before the update, 2: version after it. */
									esc_html__( '%1$s to %2$s', 'dragon-safe-updates' ),
									esc_html( '' === (string) $dragonsafeupdates_row['from'] ? '?' : (string) $dragonsafeupdates_row['from'] ),
									esc_html( (string) $dragonsafeupdates_row['to'] )
								);
								?>
							</td>
							<td>
								<?php Admin::pill( ! empty( $dragonsafeupdates_row['is_wporg'] ) ? 'info' : 'muted', (string) $dragonsafeupdates_row['source'] ); ?>
							</td>
							<td>
								<button
									type="button"
									class="button dragonsafeupdates-preview"
									data-type="<?php echo esc_attr( (string) $dragonsafeupdates_row['type'] ); ?>"
									data-file="<?php echo esc_attr( (string) $dragonsafeupdates_row['file'] ); ?>"
								><?php esc_html_e( 'Preview changes', 'dragon-safe-updates' ); ?></button>
								<div class="dragonsafeupdates-risk" data-role="risk"></div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<p class="dragonsafeupdates-actions">
				<button type="submit" class="button button-primary" id="dragonsafeupdates-start"><?php esc_html_e( 'Update safely', 'dragon-safe-updates' ); ?></button>
				<span class="dragonsafeupdates-muted"><?php esc_html_e( 'Each package is snapshotted, installed, then the site is probe-tested before the next one starts.', 'dragon-safe-updates' ); ?></span>
			</p>

			<p class="dragonsafeupdates-muted dragonsafeupdates-claim">
				<?php esc_html_e( '"Tested" means the probes you have configured answered normally after the update. It is a check of this site, not a review of the code.', 'dragon-safe-updates' ); ?>
				<?php echo esc_html( (string) $dragonsafeupdates_view['disclaimer'] ); ?>
			</p>
		</form>

		<div id="dragonsafeupdates-credentials" class="dragon-finding dragon-finding--warning dragonsafeupdates-hidden" data-role="credentials">
			<strong><?php esc_html_e( 'Filesystem credentials', 'dragon-safe-updates' ); ?></strong>
			<p><?php esc_html_e( 'This site does not write files directly, so WordPress needs connection details to install updates. They are kept in this browser tab for the length of this queue and are never stored on the site.', 'dragon-safe-updates' ); ?></p>
			<p>
				<label for="dragonsafeupdates-fs-hostname"><?php esc_html_e( 'Hostname', 'dragon-safe-updates' ); ?></label>
				<input type="text" id="dragonsafeupdates-fs-hostname" class="regular-text" autocomplete="off" />
			</p>
			<p>
				<label for="dragonsafeupdates-fs-username"><?php esc_html_e( 'Username', 'dragon-safe-updates' ); ?></label>
				<input type="text" id="dragonsafeupdates-fs-username" class="regular-text" autocomplete="off" />
			</p>
			<p>
				<label for="dragonsafeupdates-fs-password"><?php esc_html_e( 'Password', 'dragon-safe-updates' ); ?></label>
				<input type="password" id="dragonsafeupdates-fs-password" class="regular-text" autocomplete="off" />
			</p>
			<p>
				<label for="dragonsafeupdates-fs-connection"><?php esc_html_e( 'Connection type', 'dragon-safe-updates' ); ?></label>
				<select id="dragonsafeupdates-fs-connection">
					<option value="ftpext"><?php esc_html_e( 'FTP', 'dragon-safe-updates' ); ?></option>
					<option value="ftps"><?php esc_html_e( 'FTPS (SSL)', 'dragon-safe-updates' ); ?></option>
					<option value="ssh2"><?php esc_html_e( 'SSH2', 'dragon-safe-updates' ); ?></option>
				</select>
			</p>
			<p>
				<button type="button" class="button button-primary" data-role="credentials-continue"><?php esc_html_e( 'Continue', 'dragon-safe-updates' ); ?></button>
			</p>
		</div>

		<div id="dragonsafeupdates-progress" class="dragonsafeupdates-progress dragonsafeupdates-hidden" data-role="progress">
			<h2><?php esc_html_e( 'Updating safely', 'dragon-safe-updates' ); ?></h2>
			<p class="dragonsafeupdates-status" data-role="status"></p>
			<ul class="dragonsafeupdates-packages" data-role="packages"></ul>
			<p>
				<button type="button" class="button" data-role="cancel"><?php esc_html_e( 'Cancel', 'dragon-safe-updates' ); ?></button>
				<span class="dragonsafeupdates-muted"><?php esc_html_e( 'Cancelling stops the queue after the current package finishes.', 'dragon-safe-updates' ); ?></span>
			</p>
			<div class="dragonsafeupdates-results" data-role="results"></div>
		</div>

	<?php endif; ?>
</div>
