<?php
/**
 * History tab: filters, the update log, and each row's detail panel.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

$dragonsafeupdates_rows    = (array) $dragonsafeupdates_view['rows'];
$dragonsafeupdates_filters = (array) $dragonsafeupdates_view['filters'];
$dragonsafeupdates_changes = $dragonsafeupdates_view['view_changes'];

?>
<div class="dragonsafeupdates-tab dragonsafeupdates-tab--history dragon-ui--dense">

	<form method="get" action="" class="dragonsafeupdates-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( Admin::PAGE_SLUG ); ?>" />
		<input type="hidden" name="tab" value="history" />

		<label for="dragonsafeupdates-filter-verdict"><?php esc_html_e( 'Verdict', 'dragon-safe-updates' ); ?></label>
		<select name="verdict" id="dragonsafeupdates-filter-verdict">
			<option value=""><?php esc_html_e( 'Any verdict', 'dragon-safe-updates' ); ?></option>
			<?php foreach ( (array) $dragonsafeupdates_view['verdicts'] as $dragonsafeupdates_key => $dragonsafeupdates_label ) : ?>
				<option value="<?php echo esc_attr( (string) $dragonsafeupdates_key ); ?>" <?php selected( (string) $dragonsafeupdates_key, (string) $dragonsafeupdates_filters['verdict'] ); ?>>
					<?php echo esc_html( (string) $dragonsafeupdates_label ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<label for="dragonsafeupdates-filter-type"><?php esc_html_e( 'Type', 'dragon-safe-updates' ); ?></label>
		<select name="type" id="dragonsafeupdates-filter-type">
			<option value=""><?php esc_html_e( 'Plugins and themes', 'dragon-safe-updates' ); ?></option>
			<?php foreach ( (array) $dragonsafeupdates_view['types'] as $dragonsafeupdates_key => $dragonsafeupdates_label ) : ?>
				<option value="<?php echo esc_attr( (string) $dragonsafeupdates_key ); ?>" <?php selected( (string) $dragonsafeupdates_key, (string) $dragonsafeupdates_filters['type'] ); ?>>
					<?php echo esc_html( (string) $dragonsafeupdates_label ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<label for="dragonsafeupdates-filter-path"><?php esc_html_e( 'Started from', 'dragon-safe-updates' ); ?></label>
		<select name="path" id="dragonsafeupdates-filter-path">
			<option value=""><?php esc_html_e( 'Anywhere', 'dragon-safe-updates' ); ?></option>
			<?php foreach ( (array) $dragonsafeupdates_view['paths'] as $dragonsafeupdates_key => $dragonsafeupdates_label ) : ?>
				<option value="<?php echo esc_attr( (string) $dragonsafeupdates_key ); ?>" <?php selected( (string) $dragonsafeupdates_key, (string) $dragonsafeupdates_filters['path'] ); ?>>
					<?php echo esc_html( (string) $dragonsafeupdates_label ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<label for="dragonsafeupdates-filter-from"><?php esc_html_e( 'From', 'dragon-safe-updates' ); ?></label>
		<input type="date" name="from" id="dragonsafeupdates-filter-from" value="<?php echo esc_attr( (string) $dragonsafeupdates_filters['from'] ); ?>" />

		<label for="dragonsafeupdates-filter-to"><?php esc_html_e( 'To', 'dragon-safe-updates' ); ?></label>
		<input type="date" name="to" id="dragonsafeupdates-filter-to" value="<?php echo esc_attr( (string) $dragonsafeupdates_filters['to'] ); ?>" />

		<button type="submit" class="button"><?php esc_html_e( 'Filter', 'dragon-safe-updates' ); ?></button>
		<a class="button" href="<?php echo esc_url( Admin::url( array( 'tab' => 'history' ) ) ); ?>"><?php esc_html_e( 'Clear', 'dragon-safe-updates' ); ?></a>
	</form>

	<?php if ( null !== $dragonsafeupdates_changes ) : ?>
		<div class="dragonsafeupdates-diff">
			<h2>
				<?php
				printf(
					/* translators: 1: package slug, 2: snapshot version. */
					esc_html__( 'Changes since %1$s %2$s', 'dragon-safe-updates' ),
					esc_html( (string) $dragonsafeupdates_changes['slug'] ),
					esc_html( (string) $dragonsafeupdates_changes['version'] )
				);
				?>
			</h2>

			<?php if ( '' !== (string) $dragonsafeupdates_changes['message'] ) : ?>
				<p><?php echo esc_html( (string) $dragonsafeupdates_changes['message'] ); ?></p>
			<?php else : ?>
				<p class="dragonsafeupdates-muted">
					<?php
					$dragonsafeupdates_added   = count( (array) $dragonsafeupdates_changes['added'] );
					$dragonsafeupdates_removed = count( (array) $dragonsafeupdates_changes['removed'] );

					printf(
						/* translators: 1: e.g. "3 files added", 2: e.g. "1 file removed". */
						esc_html__( '%1$s, %2$s.', 'dragon-safe-updates' ),
						esc_html(
							sprintf(
								/* translators: %s: number of files added. */
								_n( '%s file added', '%s files added', $dragonsafeupdates_added, 'dragon-safe-updates' ),
								number_format_i18n( $dragonsafeupdates_added )
							)
						),
						esc_html(
							sprintf(
								/* translators: %s: number of files removed. */
								_n( '%s file removed', '%s files removed', $dragonsafeupdates_removed, 'dragon-safe-updates' ),
								number_format_i18n( $dragonsafeupdates_removed )
							)
						)
					);
					?>
				</p>

				<?php foreach ( (array) $dragonsafeupdates_changes['files'] as $dragonsafeupdates_file ) : ?>
					<h3><?php echo esc_html( (string) $dragonsafeupdates_file['path'] ); ?></h3>
					<?php echo wp_kses_post( (string) $dragonsafeupdates_file['diff'] ); ?>
				<?php endforeach; ?>

				<?php if ( array() !== (array) $dragonsafeupdates_changes['skipped'] ) : ?>
					<p class="dragonsafeupdates-muted">
						<?php
						printf(
							/* translators: %s: number of changed files that were not rendered. */
							esc_html( _n( '%s more changed file is not shown (binary, too large, or past the display cap).', '%s more changed files are not shown (binary, too large, or past the display cap).', count( (array) $dragonsafeupdates_changes['skipped'] ), 'dragon-safe-updates' ) ),
							esc_html( number_format_i18n( count( (array) $dragonsafeupdates_changes['skipped'] ) ) )
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>

			<p><a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_changes['close'] ); ?>"><?php esc_html_e( 'Close', 'dragon-safe-updates' ); ?></a></p>
		</div>
	<?php endif; ?>

	<?php if ( array() === $dragonsafeupdates_rows ) : ?>
		<div class="dragon-empty">
			<h2><?php esc_html_e( 'No updates recorded yet', 'dragon-safe-updates' ); ?></h2>
			<p><?php esc_html_e( 'Once a plugin or theme updates - from this screen, the Plugins screen, WP-CLI or an automatic update - what happened is recorded here.', 'dragon-safe-updates' ); ?></p>
		</div>
	<?php else : ?>

		<table class="wp-list-table widefat fixed striped dragonsafeupdates-history">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Package', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Version', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Started from', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Verdict', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'When', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Who', 'dragon-safe-updates' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $dragonsafeupdates_rows as $dragonsafeupdates_row ) : ?>
					<tr class="dragon-sev--<?php echo esc_attr( 'broken' === $dragonsafeupdates_row['verdict_variant'] ? 'broken' : ( 'ok' === $dragonsafeupdates_row['verdict_variant'] ? 'ok' : 'warning' ) ); ?>" id="dragonsafeupdates-row-<?php echo esc_attr( (string) $dragonsafeupdates_row['id'] ); ?>">
						<td>
							<strong><?php echo esc_html( (string) $dragonsafeupdates_row['slug'] ); ?></strong>
							<div class="dragonsafeupdates-muted"><?php echo esc_html( (string) ( $dragonsafeupdates_row['type_label'] ?? $dragonsafeupdates_row['type'] ) ); ?></div>
						</td>
						<td>
							<?php
							printf(
								/* translators: 1: version before the update, 2: version after it. */
								esc_html__( '%1$s to %2$s', 'dragon-safe-updates' ),
								esc_html( '' === (string) $dragonsafeupdates_row['from_version'] ? '?' : (string) $dragonsafeupdates_row['from_version'] ),
								esc_html( '' === (string) $dragonsafeupdates_row['to_version'] ? '?' : (string) $dragonsafeupdates_row['to_version'] )
							);
							?>
						</td>
						<td><?php echo esc_html( (string) $dragonsafeupdates_row['path_label'] ); ?></td>
						<td>
							<?php Admin::pill( (string) $dragonsafeupdates_row['verdict_variant'], (string) $dragonsafeupdates_row['verdict_label'] ); ?>
							<?php if ( 'reduced' === (string) $dragonsafeupdates_row['confidence'] ) : ?>
								<?php Admin::pill( 'muted', __( 'reduced confidence', 'dragon-safe-updates' ) ); ?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $dragonsafeupdates_row['created_at'] ); ?></td>
						<td><?php echo esc_html( (string) $dragonsafeupdates_row['initiated_by'] ); ?></td>
					</tr>
					<tr class="dragonsafeupdates-detail-row">
						<td colspan="6">
							<details>
								<summary><?php esc_html_e( 'Details', 'dragon-safe-updates' ); ?></summary>

								<?php if ( '' !== (string) $dragonsafeupdates_row['skin_message'] ) : ?>
									<p><?php echo esc_html( (string) $dragonsafeupdates_row['skin_message'] ); ?></p>
								<?php endif; ?>

								<?php if ( array() !== (array) $dragonsafeupdates_row['probe_rows'] ) : ?>
									<h4><?php esc_html_e( 'Probes', 'dragon-safe-updates' ); ?></h4>
									<table class="widefat striped dragonsafeupdates-probes">
										<thead>
											<tr>
												<th scope="col"><?php esc_html_e( 'Target', 'dragon-safe-updates' ); ?></th>
												<th scope="col"><?php esc_html_e( 'Status', 'dragon-safe-updates' ); ?></th>
												<th scope="col"><?php esc_html_e( 'Markers', 'dragon-safe-updates' ); ?></th>
												<th scope="col"><?php esc_html_e( 'Time', 'dragon-safe-updates' ); ?></th>
												<th scope="col"><?php esc_html_e( 'Flags', 'dragon-safe-updates' ); ?></th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ( (array) $dragonsafeupdates_row['probe_rows'] as $dragonsafeupdates_probe ) : ?>
												<tr>
													<td><?php echo esc_html( (string) ( $dragonsafeupdates_probe['label'] ?? $dragonsafeupdates_probe['key'] ) ); ?></td>
													<td>
														<?php echo esc_html( 0 === (int) $dragonsafeupdates_probe['status'] ? '-' : (string) $dragonsafeupdates_probe['status'] ); ?>
														<?php if ( '' !== (string) $dragonsafeupdates_probe['error'] ) : ?>
															<div class="dragonsafeupdates-muted"><?php echo esc_html( (string) $dragonsafeupdates_probe['error'] ); ?></div>
														<?php endif; ?>
													</td>
													<td><?php echo esc_html( '' === (string) $dragonsafeupdates_probe['scrape'] ? '-' : (string) $dragonsafeupdates_probe['scrape'] ); ?></td>
													<td>
														<?php
														printf(
															/* translators: %s: duration in milliseconds. */
															esc_html__( '%s ms', 'dragon-safe-updates' ),
															esc_html( number_format_i18n( (int) $dragonsafeupdates_probe['ms'] ) )
														);
														?>
													</td>
													<td><?php echo esc_html( implode( wp_get_list_item_separator(), array_map( 'strval', (array) $dragonsafeupdates_probe['flags'] ) ) ); ?></td>
												</tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								<?php endif; ?>

								<?php if ( array() !== (array) $dragonsafeupdates_row['hard'] ) : ?>
									<h4><?php esc_html_e( 'Hard failures', 'dragon-safe-updates' ); ?></h4>
									<ul>
										<?php foreach ( (array) $dragonsafeupdates_row['hard'] as $dragonsafeupdates_item ) : ?>
											<li><?php echo esc_html( (string) $dragonsafeupdates_item ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>

								<?php if ( array() !== (array) $dragonsafeupdates_row['soft'] ) : ?>
									<h4><?php esc_html_e( 'Soft flags', 'dragon-safe-updates' ); ?></h4>
									<ul>
										<?php foreach ( (array) $dragonsafeupdates_row['soft'] as $dragonsafeupdates_item ) : ?>
											<li><?php echo esc_html( (string) $dragonsafeupdates_item ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>

								<?php if ( array() !== (array) ( $dragonsafeupdates_row['notes'] ?? array() ) ) : ?>
									<h4><?php esc_html_e( 'Notes', 'dragon-safe-updates' ); ?></h4>
									<ul>
										<?php foreach ( (array) $dragonsafeupdates_row['notes'] as $dragonsafeupdates_item ) : ?>
											<li><?php echo esc_html( (string) $dragonsafeupdates_item ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>

								<?php if ( array() !== (array) ( $dragonsafeupdates_row['tables_not_snapshotted'] ?? array() ) ) : ?>
									<h4><?php esc_html_e( 'Tables not snapshotted', 'dragon-safe-updates' ); ?></h4>
									<ul>
										<?php foreach ( (array) $dragonsafeupdates_row['tables_not_snapshotted'] as $dragonsafeupdates_item ) : ?>
											<li>
												<code><?php echo esc_html( (string) $dragonsafeupdates_item['table'] ); ?></code>
												<?php echo esc_html( (string) $dragonsafeupdates_item['reason'] ); ?>
											</li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>

								<?php if ( ! empty( $dragonsafeupdates_row['speed_doctor_url'] ) ) : ?>
									<p>
										<a href="<?php echo esc_url( (string) $dragonsafeupdates_row['speed_doctor_url'] ); ?>">
											<?php esc_html_e( 'This update looked slower - diagnose with Dragon Speed Doctor.', 'dragon-safe-updates' ); ?>
										</a>
									</p>
								<?php endif; ?>

								<?php if ( is_array( $dragonsafeupdates_row['risk'] ) ) : ?>
									<h4><?php esc_html_e( 'Change-risk signals', 'dragon-safe-updates' ); ?></h4>
									<?php if ( array() === (array) $dragonsafeupdates_row['risk']['signals'] ) : ?>
										<p><?php esc_html_e( 'No risk signals.', 'dragon-safe-updates' ); ?></p>
									<?php else : ?>
										<ul class="dragonsafeupdates-signals">
											<?php foreach ( (array) $dragonsafeupdates_row['risk']['signals'] as $dragonsafeupdates_signal ) : ?>
												<li>
													<?php Admin::pill( Admin::severity_variant( (string) $dragonsafeupdates_signal['severity'] ), (string) ( $dragonsafeupdates_signal['label'] ?? $dragonsafeupdates_signal['code'] ) ); ?>
													<code><?php echo esc_html( (string) $dragonsafeupdates_signal['file'] ); ?></code>
													<span><?php echo esc_html( (string) $dragonsafeupdates_signal['detail'] ); ?></span>
												</li>
											<?php endforeach; ?>
										</ul>
									<?php endif; ?>
									<p class="dragonsafeupdates-muted"><?php echo esc_html( (string) $dragonsafeupdates_view['disclaimer'] ); ?></p>
								<?php endif; ?>

								<?php if ( array() !== (array) $dragonsafeupdates_row['options_restore'] || array() !== (array) $dragonsafeupdates_row['options_delete'] || array() !== (array) $dragonsafeupdates_row['options_not_restored'] ) : ?>
									<h4><?php esc_html_e( 'Options this update touched', 'dragon-safe-updates' ); ?></h4>
									<ul class="dragonsafeupdates-options">
										<?php foreach ( (array) $dragonsafeupdates_row['options_restore'] as $dragonsafeupdates_name ) : ?>
											<li>
												<code><?php echo esc_html( (string) $dragonsafeupdates_name ); ?></code>
												<?php Admin::pill( 'warning', __( 'changed or removed', 'dragon-safe-updates' ) ); ?>
											</li>
										<?php endforeach; ?>
										<?php foreach ( (array) $dragonsafeupdates_row['options_delete'] as $dragonsafeupdates_name ) : ?>
											<li>
												<code><?php echo esc_html( (string) $dragonsafeupdates_name ); ?></code>
												<?php Admin::pill( 'info', __( 'added', 'dragon-safe-updates' ) ); ?>
											</li>
										<?php endforeach; ?>
										<?php foreach ( (array) $dragonsafeupdates_row['options_not_restored'] as $dragonsafeupdates_name ) : ?>
											<li>
												<code><?php echo esc_html( (string) $dragonsafeupdates_name ); ?></code>
												<?php Admin::pill( 'warning', __( 'changed during the update, not restored', 'dragon-safe-updates' ) ); ?>
											</li>
										<?php endforeach; ?>
									</ul>
									<?php if ( array() !== (array) $dragonsafeupdates_row['options_not_restored'] ) : ?>
										<p class="dragonsafeupdates-muted">
											<?php
											$dragonsafeupdates_pickable = array() !== (array) ( $dragonsafeupdates_row['options_not_restored_pickable'] ?? array() );

											if ( 'options_restore_failed' === ( $dragonsafeupdates_row['options_not_restored_reason'] ?? '' ) ) {
												esc_html_e( 'The options backup for this update could not be used: it failed its integrity check, or it was encrypted with a key this site no longer has. No option was restored. Files and tables were not affected.', 'dragon-safe-updates' );
											} elseif ( 'core_scan_incomplete' === ( $dragonsafeupdates_row['options_not_restored_reason'] ?? '' ) ) {
												if ( $dragonsafeupdates_pickable ) {
													esc_html_e( 'Safe Updates could not read this site\'s WordPress core files to check which options are WordPress\'s own, so the automatic rollback left every option as it is. The ones that are not WordPress\'s own, and that this update changed, can be ticked below to put back by hand; the rest are listed for information only.', 'dragon-safe-updates' );
												} else {
													esc_html_e( 'Safe Updates could not read this site\'s WordPress core files to check which options are WordPress\'s own, so the automatic rollback left every option as it is. They are listed for information only.', 'dragon-safe-updates' );
												}
											} elseif ( $dragonsafeupdates_pickable ) {
												esc_html_e( 'These belong to WordPress itself or could not be shown by name to be this package\'s own, so the automatic rollback left them as they are. The ones that are not WordPress\'s own, and that this update changed, can be ticked below to put back by hand. WordPress\'s own options and any option the update added are listed for information only and cannot be restored from this screen.', 'dragon-safe-updates' );
											} else {
												esc_html_e( 'These belong to WordPress itself or could not be shown by name to be this package\'s own, so the automatic rollback left them as they are. They are listed for information only.', 'dragon-safe-updates' );
											}
											?>
										</p>
									<?php endif; ?>
									<p class="dragonsafeupdates-muted"><?php esc_html_e( 'Only option names are listed. Values are never shown on this screen.', 'dragon-safe-updates' ); ?></p>
								<?php endif; ?>

								<?php if ( array() !== (array) $dragonsafeupdates_row['tables_diff'] ) : ?>
									<h4><?php esc_html_e( 'Tables this update touched', 'dragon-safe-updates' ); ?></h4>
									<p><code><?php echo esc_html( implode( ', ', array_map( 'strval', (array) $dragonsafeupdates_row['tables_diff'] ) ) ); ?></code></p>
								<?php endif; ?>

								<?php if ( array() !== (array) $dragonsafeupdates_row['restore_steps'] ) : ?>
									<h4><?php esc_html_e( 'Restore steps', 'dragon-safe-updates' ); ?></h4>
									<ul class="dragonsafeupdates-steps">
										<?php foreach ( (array) $dragonsafeupdates_row['restore_steps'] as $dragonsafeupdates_step ) : ?>
											<li>
												<?php Admin::pill( $dragonsafeupdates_step['ok'] ? 'ok' : 'broken', (string) $dragonsafeupdates_step['step'] ); ?>
												<code><?php echo esc_html( (string) $dragonsafeupdates_step['package'] ); ?></code>
												<span><?php echo esc_html( (string) $dragonsafeupdates_step['detail'] ); ?></span>
											</li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>

								<div class="dragonsafeupdates-row-actions">
									<?php if ( ! empty( $dragonsafeupdates_row['can_rollback'] ) && empty( $dragonsafeupdates_view['fs_direct'] ) ) : ?>
										<p class="dragonsafeupdates-muted dragonsafeupdates-fs-note">
											<?php esc_html_e( 'This site writes files over FTP or SSH, so restoring a snapshot by hand is not available here. Automatic rollback during an update still works, because the updater has already made that connection.', 'dragon-safe-updates' ); ?>
										</p>
									<?php endif; ?>

									<?php if ( ! empty( $dragonsafeupdates_row['can_rollback'] ) && ! empty( $dragonsafeupdates_view['fs_direct'] ) ) : ?>
										<details class="dragon-confirm">
											<summary class="button"><?php esc_html_e( 'Roll back', 'dragon-safe-updates' ); ?></summary>
											<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>">
												<?php wp_nonce_field( 'dragonsafeupdates_rollback' ); ?>
												<input type="hidden" name="action" value="dragonsafeupdates_rollback" />
												<input type="hidden" name="snapshot_id" value="<?php echo esc_attr( (string) $dragonsafeupdates_row['snapshot_id'] ); ?>" />

												<p>
													<?php
													printf(
														/* translators: %s: package slug. */
														esc_html__( 'This puts %s back to the files in the snapshot taken before the update, then probe-tests the site again. The version you are leaving is held back, so Safe Updates will not install it again until you clear the hold.', 'dragon-safe-updates' ),
														esc_html( (string) $dragonsafeupdates_row['slug'] )
													);
													?>
												</p>

												<?php if ( array() !== (array) $dragonsafeupdates_row['restorable_tables'] ) : ?>
													<p>
														<label>
															<input type="checkbox" name="tables" value="1" />
															<?php
															printf(
																/* translators: %s: list of table names. */
																esc_html__( 'Also restore this package\'s tables (%s)', 'dragon-safe-updates' ),
																esc_html( implode( wp_get_list_item_separator(), array_map( 'strval', (array) $dragonsafeupdates_row['restorable_tables'] ) ) )
															);
															?>
														</label>
													</p>
												<?php endif; ?>

												<?php if ( array() !== (array) $dragonsafeupdates_row['options_pickable'] ) : ?>
													<fieldset class="dragonsafeupdates-option-picks">
														<legend><?php esc_html_e( 'Options to put back (all off by default)', 'dragon-safe-updates' ); ?></legend>
														<?php foreach ( (array) $dragonsafeupdates_row['options_pickable'] as $dragonsafeupdates_name ) : ?>
															<label>
																<input type="checkbox" name="options[]" value="<?php echo esc_attr( (string) $dragonsafeupdates_name ); ?>" />
																<code><?php echo esc_html( (string) $dragonsafeupdates_name ); ?></code>
															</label>
														<?php endforeach; ?>
													</fieldset>
												<?php endif; ?>

												<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Roll back now', 'dragon-safe-updates' ); ?></button></p>
											</form>
										</details>
									<?php endif; ?>

									<button
										type="button"
										class="button dragonsafeupdates-retest"
										data-id="<?php echo esc_attr( (string) $dragonsafeupdates_row['id'] ); ?>"
									><?php esc_html_e( 'Re-test', 'dragon-safe-updates' ); ?></button>
									<span class="dragonsafeupdates-retest-result" data-role="retest-result"></span>

									<?php if ( ! empty( $dragonsafeupdates_row['snapshot_exists'] ) ) : ?>
										<a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_row['changes_url'] ); ?>"><?php esc_html_e( 'View changes', 'dragon-safe-updates' ); ?></a>
									<?php endif; ?>
								</div>
							</details>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( (int) $dragonsafeupdates_view['pages'] > 1 ) : ?>
			<div class="tablenav"><div class="tablenav-pages">
				<?php
				echo wp_kses_post(
					(string) paginate_links(
						array(
							'base'    => add_query_arg( 'paged', '%#%', (string) $dragonsafeupdates_view['base_url'] ),
							'format'  => '',
							'current' => (int) $dragonsafeupdates_view['page'],
							'total'   => (int) $dragonsafeupdates_view['pages'],
						)
					)
				);
				?>
			</div></div>
		<?php endif; ?>

	<?php endif; ?>
</div>
