<?php
/**
 * Probes tab: target toggles, last results, custom URLs and budgets.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

$dragonsafeupdates_targets = (array) $dragonsafeupdates_view['targets'];

?>
<div class="dragonsafeupdates-tab dragonsafeupdates-tab--probes">

	<p><?php esc_html_e( 'After every update the site requests these URLs and checks that each one answers normally. If one of them breaks, the update is put back.', 'dragon-safe-updates' ); ?></p>

	<?php if ( '' !== (string) $dragonsafeupdates_view['error'] ) : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html( (string) $dragonsafeupdates_view['error'] ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>">
		<?php wp_nonce_field( 'dragonsafeupdates_probes' ); ?>
		<input type="hidden" name="action" value="dragonsafeupdates_save_probes" />

		<table class="wp-list-table widefat fixed striped dragonsafeupdates-targets">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'On', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Target', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'URL', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last result', 'dragon-safe-updates' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( array() === $dragonsafeupdates_targets ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No probe targets resolved on this site yet.', 'dragon-safe-updates' ); ?></td></tr>
				<?php endif; ?>

				<?php foreach ( $dragonsafeupdates_targets as $dragonsafeupdates_target ) : ?>
					<?php $dragonsafeupdates_field = 'dragonsafeupdates-target-' . sanitize_html_class( (string) $dragonsafeupdates_target['key'], 'target' ); ?>
					<tr>
						<td>
							<?php if ( ! empty( $dragonsafeupdates_target['known'] ) ) : ?>
								<input
									type="checkbox"
									id="<?php echo esc_attr( $dragonsafeupdates_field ); ?>"
									name="targets_enabled[]"
									value="<?php echo esc_attr( (string) $dragonsafeupdates_target['key'] ); ?>"
									<?php checked( ! empty( $dragonsafeupdates_target['enabled'] ) ); ?>
								/>
							<?php else : ?>
								<?php Admin::pill( 'muted', __( 'custom', 'dragon-safe-updates' ) ); ?>
							<?php endif; ?>
						</td>
						<td>
							<label for="<?php echo esc_attr( $dragonsafeupdates_field ); ?>"><?php echo esc_html( (string) $dragonsafeupdates_target['label'] ); ?></label>
						</td>
						<td><code><?php echo esc_html( '' === (string) $dragonsafeupdates_target['url'] ? '-' : (string) $dragonsafeupdates_target['url'] ); ?></code></td>
						<td>
							<?php if ( null === $dragonsafeupdates_target['last'] ) : ?>
								<span class="dragonsafeupdates-muted"><?php esc_html_e( 'Not probed yet', 'dragon-safe-updates' ); ?></span>
							<?php else : ?>
								<?php
								Admin::pill(
									null === $dragonsafeupdates_target['last']['error'] && (int) $dragonsafeupdates_target['last']['status'] < 400 ? 'ok' : 'broken',
									0 === (int) $dragonsafeupdates_target['last']['status'] ? __( 'no response', 'dragon-safe-updates' ) : (string) (int) $dragonsafeupdates_target['last']['status']
								);
								?>
								<span class="dragonsafeupdates-muted">
									<?php
									printf(
										/* translators: 1: scrape marker state, 2: duration in milliseconds. */
										esc_html__( 'markers: %1$s, %2$s ms', 'dragon-safe-updates' ),
										esc_html( '' === (string) $dragonsafeupdates_target['last']['scrape'] ? '-' : Labels::scrape( (string) $dragonsafeupdates_target['last']['scrape'] ) ),
										esc_html( number_format_i18n( (int) $dragonsafeupdates_target['last']['ms'] ) )
									);
									?>
								</span>
								<?php if ( null !== $dragonsafeupdates_target['last']['error'] ) : ?>
									<div class="dragonsafeupdates-muted"><?php echo esc_html( Labels::probe_error( (string) $dragonsafeupdates_target['last']['error'] ) ); ?></div>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h3><?php esc_html_e( 'Custom URLs', 'dragon-safe-updates' ); ?></h3>
		<p>
			<label for="dragonsafeupdates-custom-urls"><?php esc_html_e( 'One URL per line. They must be on this site\'s own scheme, host and port.', 'dragon-safe-updates' ); ?></label>
		</p>
		<textarea id="dragonsafeupdates-custom-urls" name="custom_urls" rows="5" class="large-text code"><?php echo esc_textarea( implode( "\n", array_map( 'strval', (array) $dragonsafeupdates_view['custom_urls'] ) ) ); ?></textarea>

		<h3><?php esc_html_e( 'Budgets', 'dragon-safe-updates' ); ?></h3>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="dragonsafeupdates-probe-timeout"><?php esc_html_e( 'Timeout per probe', 'dragon-safe-updates' ); ?></label></th>
				<td>
					<input type="number" id="dragonsafeupdates-probe-timeout" name="probe_timeout" min="5" max="60" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_view['probe_timeout'] ); ?>" class="small-text" />
					<span class="dragonsafeupdates-muted"><?php esc_html_e( 'seconds, 5 to 60', 'dragon-safe-updates' ); ?></span>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-run-budget"><?php esc_html_e( 'Total budget per update', 'dragon-safe-updates' ); ?></label></th>
				<td>
					<input type="number" id="dragonsafeupdates-run-budget" name="run_budget" min="20" max="300" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_view['run_budget'] ); ?>" class="small-text" />
					<span class="dragonsafeupdates-muted"><?php esc_html_e( 'seconds, 20 to 300', 'dragon-safe-updates' ); ?></span>
				</td>
			</tr>
		</table>

		<?php submit_button( __( 'Save probe settings', 'dragon-safe-updates' ) ); ?>
	</form>

	<h3><?php esc_html_e( 'Run probes now', 'dragon-safe-updates' ); ?></h3>
	<p><?php esc_html_e( 'Probes every enabled target right now. If nothing fails, the result is kept as the baseline an update is judged against.', 'dragon-safe-updates' ); ?></p>
	<p>
		<button type="button" class="button button-primary" id="dragonsafeupdates-run-probes">
			<?php esc_html_e( 'Run probes now', 'dragon-safe-updates' ); ?>
		</button>
		<?php if ( 0 < (int) $dragonsafeupdates_view['last_run_at'] ) : ?>
			<span class="dragonsafeupdates-muted">
				<?php
				printf(
					/* translators: %s: how long ago the baseline was captured, e.g. "5 mins". */
					esc_html__( 'Baseline captured %s ago.', 'dragon-safe-updates' ),
					esc_html( human_time_diff( (int) $dragonsafeupdates_view['last_run_at'], time() ) )
				);
				?>
			</span>
		<?php endif; ?>
	</p>
	<div id="dragonsafeupdates-probe-results" class="dragonsafeupdates-probe-results" data-role="probe-results"></div>
</div>
