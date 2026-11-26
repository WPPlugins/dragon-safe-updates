<?php
/**
 * Settings tab.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

use DragonSafeUpdates\Admin\Tab_Settings;

defined( 'ABSPATH' ) || exit;

$dragonsafeupdates_settings = (array) $dragonsafeupdates_view['settings'];
$dragonsafeupdates_mu       = (string) $dragonsafeupdates_view['mu_status'];

?>
<div class="dragonsafeupdates-tab dragonsafeupdates-tab--settings">

	<div class="dragon-finding dragon-finding--<?php echo 'full' === $dragonsafeupdates_view['level'] ? 'ok' : 'warning'; ?>">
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
			<input type="hidden" name="tab" value="settings" />
			<button type="submit" class="button"><?php esc_html_e( 'Check now', 'dragon-safe-updates' ); ?></button>
		</form>
	</div>

	<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>">
		<?php wp_nonce_field( 'dragonsafeupdates_settings' ); ?>
		<input type="hidden" name="action" value="dragonsafeupdates_save_settings" />

		<h2><?php esc_html_e( 'Behaviour', 'dragon-safe-updates' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Automatic rollback', 'dragon-safe-updates' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="settings[auto_rollback]" value="1" <?php checked( ! empty( $dragonsafeupdates_settings['auto_rollback'] ) ); ?> />
						<?php esc_html_e( 'Put an update back automatically when the probes find the site broken', 'dragon-safe-updates' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'With this off, a failing update is still recorded, and still emailed when the setting below is on - it is just left in place for you to decide about.', 'dragon-safe-updates' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Email about a broken update', 'dragon-safe-updates' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="settings[email_on_rollback]" value="1" <?php checked( ! empty( $dragonsafeupdates_settings['email_on_rollback'] ) ); ?> />
						<?php esc_html_e( 'Send an email when an update is put back, when putting it back fails, or when a broken update was left in place', 'dragon-safe-updates' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-watch-hours"><?php esc_html_e( 'Watch window', 'dragon-safe-updates' ); ?></label></th>
				<td>
					<input type="number" id="dragonsafeupdates-watch-hours" name="settings[watch_hours]" min="1" max="720" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['watch_hours'] ); ?>" class="small-text" />
					<span class="dragonsafeupdates-muted"><?php esc_html_e( 'hours', 'dragon-safe-updates' ); ?></span>
					<p class="description"><?php esc_html_e( 'How long after a passing update a fatal error is still attributed to it.', 'dragon-safe-updates' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Snapshots', 'dragon-safe-updates' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="dragonsafeupdates-retention"><?php esc_html_e( 'Keep per package', 'dragon-safe-updates' ); ?></label></th>
				<td>
					<input type="number" id="dragonsafeupdates-retention" name="settings[retention_per_package]" min="1" max="20" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['retention_per_package'] ); ?>" class="small-text" />
					<span class="dragonsafeupdates-muted"><?php esc_html_e( 'snapshots', 'dragon-safe-updates' ); ?></span>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-storage-cap"><?php esc_html_e( 'Total storage cap', 'dragon-safe-updates' ); ?></label></th>
				<td><input type="number" id="dragonsafeupdates-storage-cap" name="settings[storage_cap_mb]" min="16" max="8192" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['storage_cap_mb'] ); ?>" class="small-text" /> <span class="dragonsafeupdates-muted"><?php echo esc_html_x( 'MB', 'megabytes', 'dragon-safe-updates' ); ?></span></td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-package-cap"><?php esc_html_e( 'Per-package file cap', 'dragon-safe-updates' ); ?></label></th>
				<td><input type="number" id="dragonsafeupdates-package-cap" name="settings[package_cap_mb]" min="16" max="8192" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['package_cap_mb'] ); ?>" class="small-text" /> <span class="dragonsafeupdates-muted"><?php echo esc_html_x( 'MB', 'megabytes', 'dragon-safe-updates' ); ?></span></td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-table-cap"><?php esc_html_e( 'Per-table cap', 'dragon-safe-updates' ); ?></label></th>
				<td><input type="number" id="dragonsafeupdates-table-cap" name="settings[table_cap_mb]" min="16" max="8192" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['table_cap_mb'] ); ?>" class="small-text" /> <span class="dragonsafeupdates-muted"><?php echo esc_html_x( 'MB', 'megabytes', 'dragon-safe-updates' ); ?></span></td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-tables-cap"><?php esc_html_e( 'All tables cap', 'dragon-safe-updates' ); ?></label></th>
				<td><input type="number" id="dragonsafeupdates-tables-cap" name="settings[tables_cap_mb]" min="16" max="8192" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['tables_cap_mb'] ); ?>" class="small-text" /> <span class="dragonsafeupdates-muted"><?php echo esc_html_x( 'MB', 'megabytes', 'dragon-safe-updates' ); ?></span></td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonsafeupdates-options-cap"><?php esc_html_e( 'Options cap', 'dragon-safe-updates' ); ?></label></th>
				<td><input type="number" id="dragonsafeupdates-options-cap" name="settings[options_cap_mb]" min="16" max="8192" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_settings['options_cap_mb'] ); ?>" class="small-text" /> <span class="dragonsafeupdates-muted"><?php echo esc_html_x( 'MB', 'megabytes', 'dragon-safe-updates' ); ?></span></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Tables per package', 'dragon-safe-updates' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Safe Updates works out which tables belong to a package from its slug. Use these boxes when it misses one, or claims one it should not. Table names only, separated by spaces or commas.', 'dragon-safe-updates' ); ?></p>

		<table class="wp-list-table widefat fixed striped dragonsafeupdates-pins">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Package slug', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Also snapshot', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Never snapshot', 'dragon-safe-updates' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( (array) $dragonsafeupdates_view['table_pins'] as $dragonsafeupdates_slug => $dragonsafeupdates_pin ) : ?>
					<tr>
						<td><code><?php echo esc_html( (string) $dragonsafeupdates_slug ); ?></code></td>
						<td>
							<input
								type="text"
								class="regular-text code"
								name="table_pins[<?php echo esc_attr( (string) $dragonsafeupdates_slug ); ?>][pins]"
								value="<?php echo esc_attr( implode( ' ', array_map( 'strval', (array) $dragonsafeupdates_pin['pins'] ) ) ); ?>"
								aria-label="<?php esc_attr_e( 'Extra tables to snapshot', 'dragon-safe-updates' ); ?>"
							/>
						</td>
						<td>
							<input
								type="text"
								class="regular-text code"
								name="table_pins[<?php echo esc_attr( (string) $dragonsafeupdates_slug ); ?>][unpins]"
								value="<?php echo esc_attr( implode( ' ', array_map( 'strval', (array) $dragonsafeupdates_pin['unpins'] ) ) ); ?>"
								aria-label="<?php esc_attr_e( 'Tables never to snapshot', 'dragon-safe-updates' ); ?>"
							/>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<td>
						<input type="text" name="new_pin_slug" value="" class="regular-text code" placeholder="<?php esc_attr_e( 'package slug', 'dragon-safe-updates' ); ?>" aria-label="<?php esc_attr_e( 'New package slug', 'dragon-safe-updates' ); ?>" />
					</td>
					<td><input type="text" name="table_pins[__new__][pins]" value="" class="regular-text code" aria-label="<?php esc_attr_e( 'Extra tables to snapshot for the new slug', 'dragon-safe-updates' ); ?>" /></td>
					<td><input type="text" name="table_pins[__new__][unpins]" value="" class="regular-text code" aria-label="<?php esc_attr_e( 'Tables never to snapshot for the new slug', 'dragon-safe-updates' ); ?>" /></td>
				</tr>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Uninstalling', 'dragon-safe-updates' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'On uninstall', 'dragon-safe-updates' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $dragonsafeupdates_view['delete_data'] ) ); ?> />
						<?php esc_html_e( 'Delete every snapshot, history row and setting when this plugin is deleted', 'dragon-safe-updates' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Off by default: deleting the plugin leaves your snapshots and history alone.', 'dragon-safe-updates' ); ?></p>
				</td>
			</tr>
		</table>

		<?php submit_button( __( 'Save settings', 'dragon-safe-updates' ) ); ?>
	</form>

	<h2><?php esc_html_e( 'Update-safety loader', 'dragon-safe-updates' ); ?></h2>
	<p>
		<?php Admin::pill( Tab_Settings::mu_variant( $dragonsafeupdates_mu ), Labels::mu_status( $dragonsafeupdates_mu ) ); ?>
		<?php echo esc_html( Tab_Settings::mu_message( $dragonsafeupdates_mu ) ); ?>
	</p>
	<p><code><?php echo esc_html( (string) $dragonsafeupdates_view['mu_path'] ); ?></code></p>
	<p class="dragonsafeupdates-row-actions">
		<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
			<?php wp_nonce_field( 'dragonsafeupdates_settings' ); ?>
			<input type="hidden" name="action" value="dragonsafeupdates_install_mu" />
			<button type="submit" class="button"><?php echo 'installed' === $dragonsafeupdates_mu ? esc_html__( 'Reinstall loader', 'dragon-safe-updates' ) : esc_html__( 'Install loader', 'dragon-safe-updates' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
			<?php wp_nonce_field( 'dragonsafeupdates_settings' ); ?>
			<input type="hidden" name="action" value="dragonsafeupdates_remove_mu" />
			<button type="submit" class="button"><?php esc_html_e( 'Remove loader', 'dragon-safe-updates' ); ?></button>
		</form>
	</p>

	<h2><?php esc_html_e( 'Held versions', 'dragon-safe-updates' ); ?></h2>
	<?php if ( array() === (array) $dragonsafeupdates_view['held'] ) : ?>
		<p class="dragonsafeupdates-muted"><?php esc_html_e( 'Nothing is being held back. A version is held only after Safe Updates has rolled it back. WordPress still lists a held update; Safe Updates refuses to install it until the hold is cleared here.', 'dragon-safe-updates' ); ?></p>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Package', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Version', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reason', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Since', 'dragon-safe-updates' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'dragon-safe-updates' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( (array) $dragonsafeupdates_view['held'] as $dragonsafeupdates_hold ) : ?>
					<tr>
						<td>
							<strong><?php echo esc_html( (string) $dragonsafeupdates_hold['slug'] ); ?></strong>
							<?php Admin::pill( 'muted', Labels::package_type( (string) $dragonsafeupdates_hold['type'] ) ); ?>
						</td>
						<td><?php echo esc_html( (string) $dragonsafeupdates_hold['version'] ); ?></td>
						<td><?php echo esc_html( (string) $dragonsafeupdates_hold['hold_reason'] ); ?></td>
						<td><?php echo esc_html( (string) $dragonsafeupdates_hold['held_at'] ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
								<?php wp_nonce_field( 'dragonsafeupdates_settings' ); ?>
								<input type="hidden" name="action" value="dragonsafeupdates_clear_hold" />
								<input type="hidden" name="type" value="<?php echo esc_attr( (string) $dragonsafeupdates_hold['type'] ); ?>" />
								<input type="hidden" name="slug" value="<?php echo esc_attr( (string) $dragonsafeupdates_hold['slug'] ); ?>" />
								<button type="submit" class="button"><?php esc_html_e( 'Clear the hold', 'dragon-safe-updates' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Probe secret', 'dragon-safe-updates' ); ?></h2>
	<p><?php esc_html_e( 'Probe requests carry a signed marker so the site can tell its own test requests apart from real traffic. Rotate it if you think it has leaked.', 'dragon-safe-updates' ); ?></p>
	<details class="dragon-confirm">
		<summary class="button"><?php esc_html_e( 'Rotate secret', 'dragon-safe-updates' ); ?></summary>
		<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>">
			<?php wp_nonce_field( 'dragonsafeupdates_settings' ); ?>
			<input type="hidden" name="action" value="dragonsafeupdates_rotate_secret" />
			<p><?php esc_html_e( 'Any probe request already in flight will not be recognised. This is safe to do at any quiet moment.', 'dragon-safe-updates' ); ?></p>
			<p><button type="submit" class="button"><?php esc_html_e( 'Rotate it now', 'dragon-safe-updates' ); ?></button></p>
		</form>
	</details>

</div>
