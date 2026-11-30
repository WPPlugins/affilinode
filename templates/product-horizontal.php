<?php
/**
 * Waagerechte, kompakte Produktbox – [affilinode_product id="…" template="horizontal"], auch Listenansicht von [affilinode_list].
 *
 * Bild links · Badge, Titel, Sterne, bis zu 3 Kernaussagen in der Mitte · Preis, Versand/Lieferzeit und CTA rechts.
 * Unter ca. 36rem Containerbreite: Bild + Infos oben, Preis + CTA unten.
 *
 * @var array                      $item     Anzeige-Modell.
 * @var array                      $ctx      Darstellungskontext.
 * @var array|null                 $entry    Listeneintrag: position, badge, note, ranking.
 * @var bool                       $in_list  Teil einer Liste (Hinweis einmal unter der Liste).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Presenter;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p       = $item['product'];
$acp_best    = $item['best'];
$acp_in_list = ! empty( $in_list );
$acp_badge   = ! empty( $entry['badge'] ) ? $entry['badge'] : $acp_p['badge'];
$acp_rank    = ! empty( $entry['ranking'] ) && ! empty( $entry['position'] ) ? (int) $entry['position'] : null;
// Ohne Kernaussagen, wenn die Begründungen des Eintrags sie ersetzen (Alternativen, #108: highlights = false)
$acp_facts   = false === ( $entry['highlights'] ?? true ) ? array() : Presenter::key_facts( $acp_p, 3 );
?>
<article class="acp-card acp-hz<?php echo $item['purchasable'] || ! empty( $item['link_offers'] ) ? '' : ' is-unavailable'; ?><?php echo $acp_rank ? ' has-rank' : ''; ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<?php if ( ! $acp_in_list ) : ?>
		<?php $renderer->part( 'partials/notice', array( 'item' => $item ) ); ?>
	<?php endif; ?>
	<div class="acp-hz__grid">
		<div class="acp-hz__media">
			<?php if ( $acp_rank ) : ?>
				<?php /* translators: %d: rank in the list */ ?>
				<span class="acp-rank"><span class="acp-sr"><?php echo esc_html( sprintf( __( 'Rank %d', 'affilinode' ), $acp_rank ) ); ?></span><span aria-hidden="true"><?php echo (int) $acp_rank; ?></span></span>
			<?php endif; ?>
			<div class="acp-hz__img">
				<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '(max-width: 640px) 96px, 128px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
			</div>
		</div>

		<div class="acp-hz__info">
			<?php if ( $acp_badge || $acp_p['brand'] ) : ?>
				<p class="acp-kicker">
					<?php if ( $acp_badge ) : ?>
						<span class="<?php echo esc_attr( View::badge_class( (string) $acp_badge, 'acp-badge--sm' ) ); ?>"><?php echo esc_html( $acp_badge ); ?></span>
					<?php endif; ?>
					<?php if ( $acp_p['brand'] ) : ?>
						<span class="acp-brand"><?php echo esc_html( $acp_p['brand'] ); ?></span>
					<?php endif; ?>
				</p>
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
			<?php if ( $acp_facts ) : ?>
				<ul class="acp-facts">
					<?php foreach ( $acp_facts as $acp_fact ) : ?>
						<li><?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><span><?php if ( null !== $acp_fact['label'] ) : ?><span class="acp-facts__label"><?php echo esc_html( $acp_fact['label'] ); ?></span> <?php endif; ?><?php echo esc_html( $acp_fact['value'] ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php $renderer->part( 'partials/reasons', array( 'entry' => $entry ?? null ) ); ?>
		</div>

		<div class="acp-hz__buy">
			<?php if ( $item['purchasable'] ) : ?>
				<div class="acp-hz__price">
					<?php $renderer->part( 'partials/price', array( 'offer' => $acp_best, 'ctx' => $ctx ) ); ?>
					<p class="acp-hz__ship"><?php echo wp_kses( View::ship_line( $acp_best ), View::allowed_html() ); ?></p>
				</div>
				<?php
				$renderer->part(
					'partials/cta',
					array(
						'offer' => $acp_best,
						'item'  => $item,
						'ctx'   => $ctx,
						'class' => 'acp-hz__btn',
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
