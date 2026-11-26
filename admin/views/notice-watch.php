<?php
/**
 * Notice: fatal errors correlated to a package updated inside its watch window.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

?>
<?php foreach ( (array) $dragonsafeupdates_view['items'] as $dragonsafeupdates_item ) : ?>
	<?php
	$dragonsafeupdates_ago = (int) ( $dragonsafeupdates_item['updated'] ?? 0 ) > 0
		? human_time_diff( (int) $dragonsafeupdates_item['updated'], time() )
		: '';
	?>
	<div class="notice notice-warning dragon-ui dragonsafeupdates-notice">
		<p>
			<strong>
				<?php
				printf(
					/* translators: 1: package slug, 2: how long ago it was updated, e.g. "2 hours". */
					esc_html__( 'Since %1$s was updated %2$s ago, this site has hit fatal errors', 'dragon-safe-updates' ),
					esc_html( (string) $dragonsafeupdates_item['slug'] ),
					esc_html( '' === $dragonsafeupdates_ago ? '?' : $dragonsafeupdates_ago )
				);
				?>
			</strong>
		</p>
		<p>
			<?php
			printf(
				/* translators: 1: number of fatal errors, 2: file, 3: line. */
				esc_html( _n( '%1$s error in %2$s line %3$d.', '%1$s errors in %2$s line %3$d.', (int) $dragonsafeupdates_item['count'], 'dragon-safe-updates' ) ),
				esc_html( number_format_i18n( (int) $dragonsafeupdates_item['count'] ) ),
				esc_html( (string) $dragonsafeupdates_item['file'] ),
				(int) $dragonsafeupdates_item['line']
			);
			?>
			<?php
			$dragonsafeupdates_parts = explode( 'Stack trace:', (string) $dragonsafeupdates_item['message'], 2 );
			$dragonsafeupdates_error = trim( $dragonsafeupdates_parts[0] );
			$dragonsafeupdates_trace = trim( $dragonsafeupdates_parts[1] ?? '' );
			?>
			<?php if ( '' !== $dragonsafeupdates_error ) : ?>
				<br /><code><?php echo esc_html( $dragonsafeupdates_error ); ?></code>
			<?php endif; ?>
		</p>
		<?php if ( '' !== $dragonsafeupdates_trace ) : ?>
			<details class="dragonsafeupdates-trace">
				<summary><?php esc_html_e( 'Stack trace', 'dragon-safe-updates' ); ?></summary>
				<code><?php echo esc_html( $dragonsafeupdates_trace ); ?></code>
			</details>
		<?php endif; ?>
		<p>
			<a class="button" href="<?php echo esc_url( (string) $dragonsafeupdates_item['url'] ); ?>">
				<?php
				0 < (int) $dragonsafeupdates_item['snapshot_id']
					? esc_html_e( 'Review it and roll back', 'dragon-safe-updates' )
					: esc_html_e( 'Review it in History', 'dragon-safe-updates' );
				?>
			</a>
			<?php if ( '' !== (string) ( $dragonsafeupdates_item['key'] ?? '' ) ) : ?>
				<form method="post" action="<?php echo esc_url( (string) $dragonsafeupdates_view['action_url'] ); ?>" class="dragonsafeupdates-inline-form">
					<?php wp_nonce_field( 'dragonsafeupdates_dismiss' ); ?>
					<input type="hidden" name="action" value="dragonsafeupdates_dismiss" />
					<input type="hidden" name="key" value="<?php echo esc_attr( (string) $dragonsafeupdates_item['key'] ); ?>" />
					<input type="hidden" name="tab" value="history" />
					<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss', 'dragon-safe-updates' ); ?></button>
				</form>
			<?php endif; ?>
		</p>
	</div>
<?php endforeach; ?>
