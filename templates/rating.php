<?php
/**
 * Testbewertung – [affilinode_rating id="…"] bzw. Block „Testbewertung“ (#68, Vorbild ATKP).
 *
 * Note groß mit Skala und Urteil, Testdatum, Fazit, Einzelkriterien als Balken, Vor- und Nachteile, Badge und
 * Button zum besten Angebot. Barrierefrei: Note und Kriterien stehen als Text da (Screenreader lesen „Note 1,7
 * (gut)“), Balken und Farben sind nur Zierde.
 *
 * Überschreibbar im Theme: {theme}/affilinode/rating.php
 *
 * @var array                      $item     Anzeige-Modell (Presenter::item()).
 * @var array                      $review   Testbewertung (Rating::model()).
 * @var array                      $ctx      Darstellungskontext (rating_title, criteria, proscons, button).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p     = $item['product'];
$acp_best  = $item['best'];
$acp_id    = View::uid( 'acp-rv' );
$acp_title = '' !== (string) ( $ctx['rating_title'] ?? '' ) ? (string) $ctx['rating_title'] : (string) $acp_p['title'];
$acp_crit  = ! empty( $ctx['criteria'] ) ? $review['criteria'] : array();
$acp_pc    = ! empty( $ctx['proscons'] ) ? array(
	'pros' => $review['pros'],
	'cons' => $review['cons'],
) : null;
$acp_buy   = ! empty( $ctx['button'] );
?>
<article class="acp-card acp-rv<?php echo $item['purchasable'] || ! empty( $item['link_offers'] ) ? '' : ' is-unavailable'; ?>" aria-labelledby="<?php echo esc_attr( $acp_id ); ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<div class="acp-rv__head">
		<div class="acp-rv__score acp-rv--l<?php echo (int) $review['level']; ?>">
			<span class="acp-rv__kicker" aria-hidden="true"><?php esc_html_e( 'Test rating', 'affilinode' ); ?></span>
			<span class="acp-rv__num" aria-hidden="true"><?php echo esc_html( $review['score_text'] ); ?><?php if ( '' !== $review['max_text'] ) : ?><span class="acp-rv__max">/<?php echo esc_html( $review['max_text'] ); ?></span><?php endif; ?></span>
			<span class="acp-rv__verdict" aria-hidden="true"><?php echo esc_html( $review['verdict'] ); ?></span>
			<span class="acp-rv__steps" aria-hidden="true">
				<?php for ( $acp_i = 5; $acp_i >= 1; $acp_i-- ) : ?>
					<span<?php echo $acp_i >= (int) $review['level'] ? ' class="is-on"' : ''; ?>></span>
				<?php endfor; ?>
			</span>
			<span class="acp-sr"><?php echo esc_html( __( 'Test rating', 'affilinode' ) . ': ' . $review['label'] ); ?></span>
		</div>
		<div class="acp-rv__intro acp-head">
			<?php if ( '' !== (string) $review['badge'] || $acp_p['brand'] ) : ?>
				<p class="acp-kicker">
					<?php if ( '' !== (string) $review['badge'] ) : ?>
						<span class="<?php echo esc_attr( View::badge_class( (string) $review['badge'] ) ); ?>"><?php echo esc_html( (string) $review['badge'] ); ?></span>
					<?php endif; ?>
					<?php if ( $acp_p['brand'] ) : ?>
						<span class="acp-brand"><?php echo esc_html( $acp_p['brand'] ); ?></span>
					<?php endif; ?>
				</p>
			<?php endif; ?>
			<h3 class="acp-title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></h3>
			<?php if ( '' !== (string) $review['tested'] ) : ?>
				<p class="acp-rv__date">
					<?php
					/* translators: %s: date of the test */
					echo wp_kses( sprintf( esc_html__( 'Tested on %s', 'affilinode' ), '<time datetime="' . esc_attr( (string) $review['tested'] ) . '">' . esc_html( (string) $review['tested_text'] ) . '</time>' ), array( 'time' => array( 'datetime' => true ) ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php if ( ! empty( $acp_p['images'][0] ) ) : ?>
			<div class="acp-rv__img">
				<?php echo wp_kses( View::img( $acp_p['images'][0], array( 'sizes' => '120px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
			</div>
		<?php endif; ?>
	</div>

	<div class="acp-rv__body">
		<?php if ( '' !== (string) $review['summary'] ) : ?>
			<div class="acp-rv__summary">
				<p class="acp-rv__h"><?php esc_html_e( 'Verdict', 'affilinode' ); ?></p>
				<p><?php echo wp_kses( nl2br( esc_html( (string) $review['summary'] ) ), array( 'br' => array() ) ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( $acp_crit ) : ?>
			<div class="acp-rv__crit">
				<p class="acp-rv__h"><?php esc_html_e( 'Ratings in detail', 'affilinode' ); ?></p>
				<ul class="acp-rv__list">
					<?php foreach ( $acp_crit as $acp_c ) : ?>
						<li class="acp-rv__row">
							<span class="acp-rv__name"><?php echo esc_html( $acp_c['name'] ); ?></span>
							<span class="acp-rv__bar" aria-hidden="true"><span style="--acp-v:<?php echo esc_attr( sprintf( '%.1F', (float) $acp_c['normalized'] ) ); ?>%"></span></span>
							<span class="acp-rv__val"><span aria-hidden="true"><?php echo esc_html( $acp_c['score_text'] ); ?></span><span class="acp-sr"><?php echo esc_html( $acp_c['label'] ); ?></span></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>

		<?php
		if ( $acp_pc ) {
			$renderer->part( 'partials/proscons', array( 'pros_cons' => $acp_pc ) );
		}
		?>
	</div>

	<?php if ( $acp_buy ) : ?>
		<div class="acp-rv__buy">
			<?php if ( $item['purchasable'] ) : ?>
				<div class="acp-rv__price">
					<?php $renderer->part( 'partials/price', array( 'offer' => $acp_best, 'ctx' => $ctx ) ); ?>
					<span class="acp-shop"><span><?php esc_html_e( 'at', 'affilinode' ); ?></span> <?php echo wp_kses( View::shop( $acp_best ), View::allowed_html(), View::protocols() ); ?></span>
				</div>
				<?php
				$renderer->part(
					'partials/cta',
					array(
						'offer' => $acp_best,
						'item'  => $item,
						'ctx'   => $ctx,
						'class' => 'acp-btn--lg',
					)
				);
				?>
			<?php else : ?>
				<?php $renderer->part( 'partials/status', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="acp-foot">
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => $acp_buy ? array( $acp_best ) : array(),
				'ctx'    => $ctx,
			)
		);
		?>
	</div>
</article>
