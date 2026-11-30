<?php
/**
 * Kaufbereich der großen Produktbox: Preis, Angaben (Lieferbarkeit, Versand, Shop), Button, weitere Angebote und der
 * Packungshinweis – oder, wenn nicht lieferbar, der Status. Eigenes Teil, damit der Variantenwähler eines
 * Modellprodukts (partials/variants) den Bereich je Variante noch einmal mit denselben Bausteinen ausgeben kann.
 *
 * @var array                      $item     Anzeige-Modell (Presenter::item(), bei Varianten ein kleines Item).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_best = $item['best'];
?>
<?php if ( $item['purchasable'] ) : ?>
	<div class="acp-buy">
		<?php $renderer->part( 'partials/price', array( 'offer' => $acp_best, 'ctx' => $ctx ) ); ?>
		<ul class="acp-meta">
			<li><?php echo wp_kses( View::availability( $acp_best ), View::allowed_html() ); ?></li>
			<?php if ( empty( $acp_best['_stale'] ) ) : ?>
				<li><?php echo esc_html( View::shipping( $acp_best ) ); ?></li>
			<?php endif; ?>
			<?php if ( ! empty( $acp_best['delivery'] ) ) : ?>
				<li><?php echo wp_kses( View::delivery( $acp_best ), View::allowed_html() ); ?></li>
			<?php endif; ?>
			<li class="acp-shop"><span><?php esc_html_e( 'at', 'affilinode' ); ?></span> <?php echo wp_kses( View::shop( $acp_best ), View::allowed_html(), View::protocols() ); ?></li>
			<?php $acp_rank = ! empty( $ctx['sales_rank'] ) ? View::sales_rank( $acp_best ) : ''; ?>
			<?php if ( '' !== $acp_rank ) : ?>
				<li class="acp-salesrank"><?php echo esc_html( $acp_rank ); ?></li>
			<?php endif; ?>
		</ul>
		<?php
		$renderer->part(
			'partials/cta',
			array(
				'offer' => $acp_best,
				'item'  => $item,
				'ctx'   => $ctx,
				'class' => 'acp-btn--block acp-btn--lg',
			)
		);
		?>
		<?php if ( $item['others_count'] > 0 ) : ?>
			<p class="acp-others">
				<?php
				/* translators: 1: number of further offers, 2: lowest price */
				echo esc_html( sprintf( _n( '%1$s more offer from %2$s', '%1$s more offers from %2$s', $item['others_count'], 'affilinode' ), number_format_i18n( $item['others_count'] ), $item['others_from'] ) );
				?>
			</p>
		<?php endif; ?>
		<?php if ( ! empty( $ctx['pack_hint']['text'] ) ) : ?>
			<?php /* Packungsgrößen (#121): ein Stück im Pack ist günstiger als einzeln */ ?>
			<p class="acp-packhint acp-packhint--box"><?php echo esc_html( (string) $ctx['pack_hint']['text'] ); ?></p>
		<?php endif; ?>
		<?php /* „Amazon (nur Link)“: zusätzlicher Knopf ohne Preis neben dem besten Angebot */ ?>
		<?php $renderer->part( 'partials/link-only', array( 'item' => $item, 'ctx' => $ctx, 'class' => 'acp-btn--block acp-btn--soft' ) ); ?>
	</div>
<?php else : ?>
	<?php $renderer->part( 'partials/status', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
<?php endif; ?>
