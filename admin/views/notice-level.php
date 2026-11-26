<?php
/**
 * Notice: this site's protection level is below Full.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

?>
<div class="notice notice-warning dragon-ui dragonsafeupdates-notice">
	<p>
		<strong><?php esc_html_e( 'Safe Updates is running with reduced protection', 'dragon-safe-updates' ); ?></strong>
		<?php Admin::pill( Admin::level_variant( (string) $dragonsafeupdates_view['level'] ), (string) $dragonsafeupdates_view['level_label'] ); ?>
	</p>
	<?php if ( array() !== (array) $dragonsafeupdates_view['reasons'] ) : ?>
		<ul class="dragonsafeupdates-reasons">
			<?php foreach ( (array) $dragonsafeupdates_view['reasons'] as $dragonsafeupdates_reason ) : ?>
				<li><?php echo esc_html( (string) $dragonsafeupdates_reason ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<p>
		<a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_view['url'] ); ?>"><?php esc_html_e( 'Open Safe Updates', 'dragon-safe-updates' ); ?></a>
		<?php if ( '' !== (string) ( $dragonsafeupdates_view['key'] ?? '' ) ) : ?>
			<form method="post" action="<?php echo esc_url( (string) ( $dragonsafeupdates_view['action_url'] ?? '' ) ); ?>" class="dragonsafeupdates-inline-form">
				<?php wp_nonce_field( 'dragonsafeupdates_dismiss' ); ?>
				<input type="hidden" name="action" value="dragonsafeupdates_dismiss" />
				<input type="hidden" name="key" value="<?php echo esc_attr( (string) $dragonsafeupdates_view['key'] ); ?>" />
				<input type="hidden" name="tab" value="settings" />
				<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'dragon-safe-updates' ); ?></button>
			</form>
		<?php endif; ?>
	</p>
</div>
