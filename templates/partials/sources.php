<?php
/**
 * Data sources with an attribution duty (CC BY, ODbL, Open Icecat …) – shown under specs and comparisons.
 * Can be overridden in the theme: {theme}/affilinode/partials/sources.php
 *
 * @var array<int, array{source: string, name: string, url: string, license: ?string, licenseUrl: ?string, notice: ?string}> $sources
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $sources ) ) {
	return;
}
?>
<p class="acp-sources">
	<span class="acp-sources__label"><?php esc_html_e( 'Data sources:', 'affilinode' ); ?></span>
	<?php foreach ( array_values( $sources ) as $acp_i => $acp_source ) : ?>
		<?php echo $acp_i > 0 ? ' · ' : ' '; ?>
		<a href="<?php echo esc_url( (string) $acp_source['url'] ); ?>" rel="nofollow noopener" target="_blank"><?php echo esc_html( (string) $acp_source['name'] ); ?></a>
		<?php if ( ! empty( $acp_source['license'] ) ) : ?>
			(<?php if ( ! empty( $acp_source['licenseUrl'] ) ) : ?><a href="<?php echo esc_url( (string) $acp_source['licenseUrl'] ); ?>" rel="nofollow noopener license" target="_blank"><?php echo esc_html( (string) $acp_source['license'] ); ?></a><?php else : ?><?php echo esc_html( (string) $acp_source['license'] ); ?><?php endif; ?>)
		<?php endif; ?>
		<?php if ( ! empty( $acp_source['notice'] ) ) : ?>
			– <?php echo esc_html( (string) $acp_source['notice'] ); ?>
		<?php endif; ?>
	<?php endforeach; ?>
</p>
