<?php
/**
 * Notice: an update that left the site broken - a rollback that did not
 * finish, or an update that failed and was never rolled back. Persistent
 * until dismissed.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

?>
<?php foreach ( (array) $dragonsafeupdates_view['rows'] as $dragonsafeupdates_row ) : ?>
	<div class="notice notice-error dragon-ui dragonsafeupdates-notice">
		<p>
			<?php $dragonsafeupdates_failed = 'failed' === (string) ( $dragonsafeupdates_row['verdict'] ?? '' ); ?>
			<strong>
				<?php
				if ( $dragonsafeupdates_failed ) {
					esc_html_e( 'An update broke this site and was not rolled back', 'dragon-safe-updates' );
				} else {
					esc_html_e( 'Safe Updates could not finish putting an update back', 'dragon-safe-updates' );
				}
				?>
			</strong>
		</p>
		<p>
			<?php echo esc_html( (string) $dragonsafeupdates_row['slug'] ); ?>
			<?php if ( '' !== (string) $dragonsafeupdates_row['message'] ) : ?>
				- <?php echo esc_html( (string) $dragonsafeupdates_row['message'] ); ?>
			<?php endif; ?>
		</p>
		<p>
			<?php if ( $dragonsafeupdates_failed && (int) ( $dragonsafeupdates_row['snapshot_id'] ?? 0 ) > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
					<?php wp_nonce_field( 'dragonsafeupdates_rollback' ); ?>
					<input type="hidden" name="action" value="dragonsafeupdates_rollback" />
					<input type="hidden" name="snapshot_id" value="<?php echo esc_attr( (string) (int) $dragonsafeupdates_row['snapshot_id'] ); ?>" />
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Roll back now', 'dragon-safe-updates' ); ?></button>
				</form>
			<?php endif; ?>
			<a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_row['url'] ); ?>"><?php $dragonsafeupdates_failed ? esc_html_e( 'See what happened', 'dragon-safe-updates' ) : esc_html_e( 'See what was restored', 'dragon-safe-updates' ); ?></a>
			<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
				<?php wp_nonce_field( 'dragonsafeupdates_dismiss' ); ?>
				<input type="hidden" name="action" value="dragonsafeupdates_dismiss" />
				<input type="hidden" name="key" value="<?php echo esc_attr( ( $dragonsafeupdates_failed ? 'update_failed_' : 'rollback_failed_' ) . (int) $dragonsafeupdates_row['id'] ); ?>" />
				<input type="hidden" name="tab" value="history" />
				<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'dragon-safe-updates' ); ?></button>
			</form>
		</p>
	</div>
<?php endforeach; ?>
