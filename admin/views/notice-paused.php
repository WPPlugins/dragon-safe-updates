<?php
/**
 * Notice: a package WordPress paused that has a snapshot to restore.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

?>
<?php foreach ( (array) $dragonsafeupdates_view['items'] as $dragonsafeupdates_item ) : ?>
	<div class="notice notice-error dragon-ui dragonsafeupdates-notice">
		<p>
			<strong>
				<?php
				printf(
					/* translators: %s: package slug. */
					esc_html__( 'WordPress paused %s after a fatal error', 'dragon-safe-updates' ),
					esc_html( (string) $dragonsafeupdates_item['slug'] )
				);
				?>
			</strong>
		</p>
		<?php if ( '' !== (string) $dragonsafeupdates_item['message'] ) : ?>
			<p><code><?php echo esc_html( (string) $dragonsafeupdates_item['message'] ); ?></code></p>
		<?php endif; ?>
		<p><?php esc_html_e( 'Safe Updates holds a snapshot of this package from before its last update, so you can put it back.', 'dragon-safe-updates' ); ?></p>
		<p>
			<a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_item['url'] ); ?>"><?php esc_html_e( 'Open its snapshots', 'dragon-safe-updates' ); ?></a>
			<?php if ( '' !== (string) ( $dragonsafeupdates_item['key'] ?? '' ) ) : ?>
				<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
					<?php wp_nonce_field( 'dragonsafeupdates_dismiss' ); ?>
					<input type="hidden" name="action" value="dragonsafeupdates_dismiss" />
					<input type="hidden" name="key" value="<?php echo esc_attr( (string) $dragonsafeupdates_item['key'] ); ?>" />
					<input type="hidden" name="tab" value="snapshots" />
					<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'dragon-safe-updates' ); ?></button>
				</form>
			<?php endif; ?>
		</p>
	</div>
<?php endforeach; ?>
