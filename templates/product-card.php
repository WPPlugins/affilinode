<?php
/**
 * Vertikale Produktkarte – [affilinode_product id="…" template="card"] und Karten in Grids/Listen.
 *
 * Fünf feste Bereiche (Kopf, Titel, Highlights, Preis, CTA), damit Karten im Grid per Subgrid bündig sind.
 *
 * @var array                      $item     Anzeige-Modell.
 * @var array                      $ctx      Darstellungskontext (sizes, position, list).
 * @var array|null                 $entry    Listeneintrag: position, badge, note, ranking.
 * @var bool                       $in_list  Teil eines Grids (Hinweis einmal unter dem Grid, Kurzmarkierung statt Ersatz-Hinweis).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p       = $item['product'];
$acp_best    = $item['best'];
$acp_in_list = ! empty( $in_list );
$acp_badge   = ! empty( $entry['badge'] ) ? $entry['badge'] : $acp_p['badge'];
$acp_rank    = ! empty( $entry['ranking'] ) && ! empty( $entry['position'] ) ? (int) $entry['position'] : null;
?>
<article class="acp-card acp-tile<?php echo $item['purchasable'] || ! empty( $item['link_offers'] ) ? '' : ' is-unavailable'; ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<div class="acp-tile__top">
		<?php if ( ! $acp_in_list ) : ?>
			<?php $renderer->part( 'partials/notice', array( 'item' => $item ) ); ?>
		<?php endif; ?>
		<div class="acp-tile__media">
			<?php if ( $acp_rank || $acp_badge ) : ?>
				<span class="acp-tile__flags">
					<?php if ( $acp_rank ) : ?>
						<?php /* translators: %d: rank in the list */ ?>
						<span class="acp-rank"><span class="acp-sr"><?php echo esc_html( sprintf( __( 'Rank %d', 'affilinode' ), $acp_rank ) ); ?></span><span aria-hidden="true"><?php echo (int) $acp_rank; ?></span></span>
					<?php endif; ?>
					<?php if ( $acp_badge ) : ?>
						<span class="<?php echo esc_attr( View::badge_class( (string) $acp_badge ) ); ?>"><?php echo esc_html( $acp_badge ); ?></span>
					<?php endif; ?>
				</span>
			<?php endif; ?>
			<div class="acp-tile__img">
				<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => $ctx['sizes'] ?? '(max-width: 640px) 90vw, 360px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
			</div>
		</div>
	</div>

	<div class="acp-tile__head acp-head">
		<?php if ( $acp_p['brand'] ) : ?>
			<p class="acp-kicker"><span class="acp-brand"><?php echo esc_html( $acp_p['brand'] ); ?></span></p>
		<?php endif; ?>
		<h3 class="acp-title acp-title--sm"<?php View::print_attrs( View::lang( $acp_p, 'title' ) ); ?>><?php echo esc_html( $acp_p['title'] ); ?></h3>
		<?php if ( ! empty( $entry['note'] ) ) : ?>
			<p class="acp-note-line"><?php echo esc_html( (string) $entry['note'] ); ?></p>
		<?php endif; ?>
		<?php if ( $acp_in_list && $item['marker'] ) : ?>
			<p class="acp-marker"><?php echo wp_kses( View::icon( 'swap' ), View::allowed_html() ); ?><span><?php echo esc_html( $item['marker'] ); ?></span></p>
		<?php endif; ?>
		<?php echo wp_kses( View::stars( $acp_p['rating'] ), View::allowed_html() ); ?>
		<?php $renderer->part( 'partials/review-badge', array( 'review' => $item['review'] ?? null ) ); ?>
	</div>

	<div class="acp-tile__facts">
		<?php
		// Ohne Highlights, wenn die Begründungen des Eintrags sie ersetzen (Alternativen, #108: highlights = false)
		if ( false !== ( $entry['highlights'] ?? true ) ) {
			$renderer->part(
				'partials/highlights',
				array(
					'product' => $acp_p,
					'limit'   => 3,
				)
			);
		}
		?>
		<?php $renderer->part( 'partials/reasons', array( 'entry' => $entry ?? null ) ); ?>
	</div>

	<div class="acp-tile__buy">
		<?php if ( $item['purchasable'] ) : ?>
			<?php $renderer->part( 'partials/price', array( 'offer' => $acp_best, 'ctx' => $ctx ) ); ?>
			<p class="acp-tile__meta"><?php echo wp_kses( View::ship_line( $acp_best ), View::allowed_html() ); ?></p>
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

	<div class="acp-tile__cta">
		<?php if ( $item['purchasable'] ) : ?>
			<?php
			$renderer->part(
				'partials/cta',
				array(
					'offer' => $acp_best,
					'item'  => $item,
					'ctx'   => $ctx,
					'class' => 'acp-btn--block',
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
			<?php /* „Amazon (nur Link)“: zusätzlicher Knopf ohne Preis neben dem besten Angebot */ ?>
			<?php $renderer->part( 'partials/link-only', array( 'item' => $item, 'ctx' => $ctx, 'class' => 'acp-btn--block acp-btn--soft' ) ); ?>
		<?php endif; ?>
	</div>

	<?php if ( ! $acp_in_list ) : ?>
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
</article>
