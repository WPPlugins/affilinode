<?php
/**
 * Kompakte Produktzeile für Fließtext – [affilinode_product id="…" template="compact"].
 *
 * @var array                      $item     Anzeige-Modell.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p    = $item['product'];
$acp_best = $item['best'];
?>
<div class="acp-card acp-row<?php echo $item['purchasable'] || ! empty( $item['link_offers'] ) ? '' : ' is-unavailable'; ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<?php $renderer->part( 'partials/notice', array( 'item' => $item ) ); ?>
	<div class="acp-row__grid">
		<div class="acp-row__img">
			<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '72px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
		</div>
		<div class="acp-row__info">
			<p class="acp-row__title">
				<?php if ( $acp_p['badge'] ) : ?>
					<span class="<?php echo esc_attr( View::badge_class( (string) $acp_p['badge'], 'acp-badge--sm' ) ); ?>"><?php echo esc_html( $acp_p['badge'] ); ?></span>
				<?php endif; ?>
				<span<?php View::print_attrs( View::lang( $acp_p, 'title' ) ); ?>><?php echo esc_html( $acp_p['title'] ); ?></span>
			</p>
			<p class="acp-row__meta">
				<?php echo wp_kses( View::stars( $acp_p['rating'] ), View::allowed_html() ); ?>
				<?php $renderer->part( 'partials/review-badge', array( 'review' => $item['review'] ?? null ) ); ?>
				<?php if ( $acp_best ) : ?>
					<?php echo wp_kses( View::availability( $acp_best ), View::allowed_html() ); ?>
					<?php if ( ! empty( $acp_best['delivery'] ) && 'out_of_stock' !== $acp_best['availability'] ) : ?>
						<?php echo wp_kses( View::delivery( $acp_best ), View::allowed_html() ); ?>
					<?php endif; ?>
				<?php endif; ?>
			</p>
		</div>
		<div class="acp-row__buy">
			<?php if ( $item['purchasable'] ) : ?>
				<?php $renderer->part( 'partials/price', array( 'offer' => $acp_best, 'ctx' => $ctx ) ); ?>
				<?php
				$renderer->part(
					'partials/cta',
					array(
						'offer' => $acp_best,
						'item'  => $item,
						'ctx'   => $ctx,
						'class' => 'acp-btn--sm',
					)
				);
				?>
			<?php else : ?>
				<?php
				$renderer->part(
					'partials/status',
					array(
						'item'    => $item,
						'compact' => true,
						'ctx'     => $ctx,
					)
				);
				?>
			<?php endif; ?>
		</div>
	</div>
	<?php if ( empty( $in_list ) ) : ?>
	<div class="acp-foot">
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => array( $acp_best ),
				'ctx'    => $ctx,
			)
		);
		?>
	</div>
	<?php endif; ?>
</div>
