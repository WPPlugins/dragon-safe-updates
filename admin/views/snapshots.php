<?php
/**
 * Snapshots tab: storage use, per-package snapshots, .org version rollback.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

$dragonsafeupdates_groups = (array) $dragonsafeupdates_view['groups'];

?>
<div class="dragonsafeupdates-tab dragonsafeupdates-tab--snapshots">

	<h2><?php esc_html_e( 'Storage', 'dragon-safe-updates' ); ?></h2>
	<div class="dragonsafeupdates-bar" role="img" aria-label="
	<?php
	printf(
		/* translators: 1: bytes used, 2: storage cap. */
		esc_attr__( '%1$s of %2$s used', 'dragon-safe-updates' ),
		esc_attr( size_format( (int) $dragonsafeupdates_view['used'], 1 ) ),
		esc_attr( size_format( (int) $dragonsafeupdates_view['cap'], 1 ) )
	);
	?>
	">
		<span class="dragonsafeupdates-bar-fill dragonsafeupdates-bar-fill--<?php echo esc_attr( (int) $dragonsafeupdates_view['percent'] >= 90 ? 'high' : ( (int) $dragonsafeupdates_view['percent'] >= 70 ? 'mid' : 'low' ) ); ?>" style="width: <?php echo esc_attr( (string) (int) $dragonsafeupdates_view['percent'] ); ?>%"></span>
	</div>
	<p class="dragonsafeupdates-muted">
		<?php
		printf(
			/* translators: 1: bytes used, 2: storage cap, 3: percentage. */
			esc_html__( '%1$s of %2$s used (%3$s%%).', 'dragon-safe-updates' ),
			esc_html( size_format( (int) $dragonsafeupdates_view['used'], 1 ) ),
			esc_html( size_format( (int) $dragonsafeupdates_view['cap'], 1 ) ),
			esc_html( number_format_i18n( (int) $dragonsafeupdates_view['percent'] ) )
		);
		?>
		<?php if ( null !== $dragonsafeupdates_view['free'] ) : ?>
			<?php
			printf(
				/* translators: %s: free disk space. */
				esc_html__( '%s free on disk.', 'dragon-safe-updates' ),
				esc_html( size_format( (int) $dragonsafeupdates_view['free'], 1 ) )
			);
			?>
		<?php endif; ?>
	</p>

	<?php if ( array() === $dragonsafeupdates_groups ) : ?>
		<div class="dragon-empty">
			<h2><?php esc_html_e( 'No snapshots yet', 'dragon-safe-updates' ); ?></h2>
			<p><?php esc_html_e( 'A snapshot is taken automatically before each plugin or theme update. Once one runs, its snapshot is listed here with the option to restore, pin or delete it.', 'dragon-safe-updates' ); ?></p>
		</div>
	<?php else : ?>

		<?php foreach ( $dragonsafeupdates_groups as $dragonsafeupdates_group ) : ?>
			<div class="dragonsafeupdates-package">
				<h3>
					<?php echo esc_html( (string) $dragonsafeupdates_group['slug'] ); ?>
					<?php Admin::pill( 'muted', Labels::package_type( (string) $dragonsafeupdates_group['type'] ) ); ?>
					<?php if ( ! empty( $dragonsafeupdates_group['is_wporg'] ) ) : ?>
						<?php Admin::pill( 'info', __( 'WordPress.org', 'dragon-safe-updates' ) ); ?>
					<?php endif; ?>
				</h3>

				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Version', 'dragon-safe-updates' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Taken', 'dragon-safe-updates' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'dragon-safe-updates' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Holds', 'dragon-safe-updates' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Actions', 'dragon-safe-updates' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( (array) $dragonsafeupdates_group['snapshots'] as $dragonsafeupdates_snapshot ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( '' === (string) $dragonsafeupdates_snapshot['version'] ? '?' : (string) $dragonsafeupdates_snapshot['version'] ); ?></strong>
									<?php if ( ! empty( $dragonsafeupdates_snapshot['pinned'] ) ) : ?>
										<?php Admin::pill( 'ok', __( 'Pinned', 'dragon-safe-updates' ) ); ?>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( (string) $dragonsafeupdates_snapshot['created_at'] ); ?></td>
								<td><?php echo esc_html( size_format( (int) $dragonsafeupdates_snapshot['bytes'], 1 ) ); ?></td>
								<td>
									<?php if ( ! empty( $dragonsafeupdates_snapshot['files'] ) ) : ?>
										<?php Admin::pill( 'ok', __( 'files', 'dragon-safe-updates' ) ); ?>
									<?php endif; ?>
									<?php if ( ! empty( $dragonsafeupdates_snapshot['tables'] ) ) : ?>
										<?php Admin::pill( 'info', __( 'tables', 'dragon-safe-updates' ) ); ?>
									<?php endif; ?>
									<?php if ( ! empty( $dragonsafeupdates_snapshot['options'] ) ) : ?>
										<?php Admin::pill( 'info', __( 'options', 'dragon-safe-updates' ) ); ?>
									<?php endif; ?>
								</td>
								<td class="dragonsafeupdates-row-actions">
									<?php if ( ! empty( $dragonsafeupdates_snapshot['key_lost'] ) ) : ?>
										<p class="dragonsafeupdates-muted dragonsafeupdates-fs-note">
											<?php esc_html_e( 'This snapshot was encrypted with a key this site no longer has, so it cannot be restored. It is removed by retention, or you can delete it.', 'dragon-safe-updates' ); ?>
										</p>
									<?php elseif ( empty( $dragonsafeupdates_view['fs_direct'] ) ) : ?>
										<p class="dragonsafeupdates-muted dragonsafeupdates-fs-note">
											<?php esc_html_e( 'This site writes files over FTP or SSH, so restoring a snapshot by hand is not available here. Automatic rollback during an update still works, because the updater has already made that connection.', 'dragon-safe-updates' ); ?>
										</p>
									<?php else : ?>
									<details class="dragon-confirm">
										<summary class="button"><?php esc_html_e( 'Restore', 'dragon-safe-updates' ); ?></summary>
										<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>">
											<?php wp_nonce_field( 'dragonsafeupdates_rollback' ); ?>
											<input type="hidden" name="action" value="dragonsafeupdates_rollback" />
											<input type="hidden" name="snapshot_id" value="<?php echo esc_attr( (string) $dragonsafeupdates_snapshot['id'] ); ?>" />
											<p><?php esc_html_e( 'This replaces the package\'s files with the ones in this snapshot, then probe-tests the site. The version you are leaving is held back, so Safe Updates will not install it again until you clear the hold.', 'dragon-safe-updates' ); ?></p>
											<?php if ( ! empty( $dragonsafeupdates_snapshot['tables'] ) ) : ?>
												<p><label><input type="checkbox" name="tables" value="1" /> <?php esc_html_e( 'Also restore this package\'s tables', 'dragon-safe-updates' ); ?></label></p>
											<?php endif; ?>
											<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Restore now', 'dragon-safe-updates' ); ?></button></p>
										</form>
									</details>
									<?php endif; ?>

									<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
										<?php wp_nonce_field( 'dragonsafeupdates_snapshots' ); ?>
										<input type="hidden" name="action" value="dragonsafeupdates_pin_snapshot" />
										<input type="hidden" name="snapshot_id" value="<?php echo esc_attr( (string) $dragonsafeupdates_snapshot['id'] ); ?>" />
										<input type="hidden" name="pinned" value="<?php echo empty( $dragonsafeupdates_snapshot['pinned'] ) ? '1' : ''; ?>" />
										<button type="submit" class="button">
											<?php echo empty( $dragonsafeupdates_snapshot['pinned'] ) ? esc_html__( 'Pin', 'dragon-safe-updates' ) : esc_html__( 'Unpin', 'dragon-safe-updates' ); ?>
										</button>
									</form>

									<details class="dragon-confirm">
										<summary class="button"><?php esc_html_e( 'Delete', 'dragon-safe-updates' ); ?></summary>
										<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>">
											<?php wp_nonce_field( 'dragonsafeupdates_snapshots' ); ?>
											<input type="hidden" name="action" value="dragonsafeupdates_delete_snapshot" />
											<input type="hidden" name="snapshot_id" value="<?php echo esc_attr( (string) $dragonsafeupdates_snapshot['id'] ); ?>" />
											<p><?php esc_html_e( 'The snapshot files are deleted. This cannot be undone, and this version can no longer be restored from here.', 'dragon-safe-updates' ); ?></p>
											<p><button type="submit" class="button"><?php esc_html_e( 'Delete snapshot', 'dragon-safe-updates' ); ?></button></p>
										</form>
									</details>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( ! empty( $dragonsafeupdates_group['is_wporg'] ) && ! empty( $dragonsafeupdates_view['fs_direct'] ) ) : ?>
					<div class="dragonsafeupdates-wporg">
						<h4><?php esc_html_e( 'Roll back to a WordPress.org version', 'dragon-safe-updates' ); ?></h4>
						<?php if ( array() === (array) $dragonsafeupdates_group['versions'] ) : ?>
							<p>
								<a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_group['load_url'] ); ?>"><?php esc_html_e( 'Load versions', 'dragon-safe-updates' ); ?></a>
								<span class="dragonsafeupdates-muted"><?php esc_html_e( 'Asks WordPress.org which versions it still serves for this package.', 'dragon-safe-updates' ); ?></span>
							</p>
						<?php else : ?>
							<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
								<?php wp_nonce_field( 'dragonsafeupdates_rollback_wporg' ); ?>
								<input type="hidden" name="action" value="dragonsafeupdates_rollback_wporg" />
								<input type="hidden" name="type" value="<?php echo esc_attr( (string) $dragonsafeupdates_group['type'] ); ?>" />
								<input type="hidden" name="slug" value="<?php echo esc_attr( (string) $dragonsafeupdates_group['slug'] ); ?>" />

								<label for="dragonsafeupdates-version-<?php echo esc_attr( md5( (string) $dragonsafeupdates_group['slug'] ) ); ?>"><?php esc_html_e( 'Version', 'dragon-safe-updates' ); ?></label>
								<select name="version" id="dragonsafeupdates-version-<?php echo esc_attr( md5( (string) $dragonsafeupdates_group['slug'] ) ); ?>">
									<?php foreach ( (array) $dragonsafeupdates_group['versions'] as $dragonsafeupdates_version ) : ?>
										<option value="<?php echo esc_attr( (string) $dragonsafeupdates_version ); ?>"><?php echo esc_html( (string) $dragonsafeupdates_version ); ?></option>
									<?php endforeach; ?>
								</select>

								<button type="submit" class="button"><?php esc_html_e( 'Install that version', 'dragon-safe-updates' ); ?></button>
								<span class="dragonsafeupdates-muted"><?php esc_html_e( 'It runs through the normal updater, so it is snapshotted and probe-tested like any other update.', 'dragon-safe-updates' ); ?></span>
							</form>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>

	<?php endif; ?>
</div>
