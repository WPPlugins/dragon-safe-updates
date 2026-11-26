<?php
/**
 * Admin page shell: title, notice, tabs, active tab body.
 *
 * @package DragonSafeUpdates
 * @var array $dragonsafeupdates_view
 */

namespace DragonSafeUpdates;

defined( 'ABSPATH' ) || exit;

?>
<div class="wrap dragon-ui dragonsafeupdates-wrap">
	<h1 class="dragon-title"><span class="dragon-mark" aria-hidden="true"></span><?php esc_html_e( 'Dragon Safe Updates', 'dragon-safe-updates' ); ?></h1>
	<p class="dragon-sub"><?php esc_html_e( 'Every plugin and theme update is snapshotted, installed, then probe-tested. If the site stops answering, the update is put back.', 'dragon-safe-updates' ); ?></p>

	<?php if ( null !== $dragonsafeupdates_view['notice'] ) : ?>
		<div class="notice notice-<?php echo esc_attr( $dragonsafeupdates_view['notice']['type'] ); ?>">
			<p><?php echo esc_html( $dragonsafeupdates_view['notice']['message'] ); ?></p>
		</div>
	<?php endif; ?>

	<nav class="nav-tab-wrapper">
		<?php foreach ( $dragonsafeupdates_view['tabs'] as $dragonsafeupdates_slug => $dragonsafeupdates_label ) : ?>
			<a
				href="<?php echo esc_url( Admin::url( array( 'tab' => (string) $dragonsafeupdates_slug ) ) ); ?>"
				class="nav-tab<?php echo $dragonsafeupdates_view['active'] === $dragonsafeupdates_slug ? ' nav-tab-active' : ''; ?>"
			><?php echo esc_html( (string) $dragonsafeupdates_label ); ?></a>
		<?php endforeach; ?>
	</nav>

	<?php Admin::render_tab( (string) $dragonsafeupdates_view['active'] ); ?>

	<p class="dragon-family-note">
		<?php esc_html_e( 'Part of the Dragon Core plugin family.', 'dragon-safe-updates' ); ?>
		<a href="https://dragoncore.ltd/plugins"><?php esc_html_e( 'See all plugins', 'dragon-safe-updates' ); ?></a>
	</p>
</div>
