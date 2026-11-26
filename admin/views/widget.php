<?php
/**
 * Dashboard widget body.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

?>
<div class="dragon-ui dragonsafeupdates-widget">

	<p>
		<?php esc_html_e( 'Protection', 'dragon-safe-updates' ); ?>
		<?php Admin::pill( Admin::level_variant( (string) $dragonsafeupdates_view['level'] ), (string) $dragonsafeupdates_view['level_label'] ); ?>
	</p>

	<?php if ( array() === (array) $dragonsafeupdates_view['recent'] ) : ?>
		<p class="dragonsafeupdates-muted"><?php esc_html_e( 'No updates recorded yet. The next plugin or theme update will be snapshotted and probe-tested.', 'dragon-safe-updates' ); ?></p>
	<?php else : ?>
		<ul class="dragonsafeupdates-widget-list">
			<?php foreach ( (array) $dragonsafeupdates_view['recent'] as $dragonsafeupdates_row ) : ?>
				<li>
					<?php Admin::pill( (string) $dragonsafeupdates_row['verdict_variant'], (string) $dragonsafeupdates_row['verdict_label'] ); ?>
					<strong><?php echo esc_html( (string) $dragonsafeupdates_row['slug'] ); ?></strong>
					<span><?php echo esc_html( (string) $dragonsafeupdates_row['to_version'] ); ?></span>
					<span class="dragonsafeupdates-muted"><?php echo esc_html( (string) $dragonsafeupdates_row['created_at'] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( array() !== (array) $dragonsafeupdates_view['watch'] ) : ?>
		<p><strong><?php esc_html_e( 'Inside the watch window', 'dragon-safe-updates' ); ?></strong></p>
		<ul class="dragonsafeupdates-widget-list">
			<?php foreach ( (array) $dragonsafeupdates_view['watch'] as $dragonsafeupdates_item ) : ?>
				<li>
					<?php Admin::pill( 'broken', __( 'fatal', 'dragon-safe-updates' ) ); ?>
					<strong><?php echo esc_html( (string) $dragonsafeupdates_item['slug'] ); ?></strong>
					<?php
					printf(
						/* translators: 1: number of fatal errors, 2: file, 3: line. */
						esc_html( _n( '%1$s error in %2$s line %3$d', '%1$s errors in %2$s line %3$d', (int) $dragonsafeupdates_item['count'], 'dragon-safe-updates' ) ),
						esc_html( number_format_i18n( (int) $dragonsafeupdates_item['count'] ) ),
						esc_html( (string) $dragonsafeupdates_item['file'] ),
						(int) $dragonsafeupdates_item['line']
					);
					?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<p>
		<?php esc_html_e( 'Snapshot storage', 'dragon-safe-updates' ); ?>
	</p>
	<div class="dragonsafeupdates-bar">
		<span class="dragonsafeupdates-bar-fill dragonsafeupdates-bar-fill--<?php echo esc_attr( (int) $dragonsafeupdates_view['percent'] >= 90 ? 'high' : ( (int) $dragonsafeupdates_view['percent'] >= 70 ? 'mid' : 'low' ) ); ?>" style="width: <?php echo esc_attr( (string) (int) $dragonsafeupdates_view['percent'] ); ?>%"></span>
	</div>
	<p class="dragonsafeupdates-muted">
		<?php
		printf(
			/* translators: 1: bytes used, 2: storage cap. */
			esc_html__( '%1$s of %2$s used.', 'dragon-safe-updates' ),
			esc_html( size_format( (int) $dragonsafeupdates_view['used'], 1 ) ),
			esc_html( size_format( (int) $dragonsafeupdates_view['cap'], 1 ) )
		);
		?>
	</p>

	<p><a href="<?php echo esc_url( (string) $dragonsafeupdates_view['url'] ); ?>"><?php esc_html_e( 'Open Safe Updates', 'dragon-safe-updates' ); ?></a></p>
</div>
