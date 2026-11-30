<?php
/**
 * Preisverlauf – [affilinode_price_history id="…" days="90" height=""].
 *
 * <figure> mit Beschriftung (Titel + Zusammenfassung), Kennzahlen, Inline-SVG-Liniendiagramm (eine Linie je Shop,
 * höchstens 5), Legende und einer visuell versteckten Datentabelle für Screenreader. Das Diagramm selbst ist
 * aria-hidden; alle Werte stehen in Zusammenfassung und Tabelle.
 *
 * @var array                      $chart    PriceChart::model().
 * @var array                      $ctx      Darstellungskontext (height, disc, texts).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\PriceChart;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_id     = View::uid( 'acp-ph' );
$acp_height = (int) ( $ctx['height'] ?? 0 );
$acp_title  = (string) $chart['product']['title'];
$acp_item   = array( 'product' => array( 'title' => $acp_title ) );
?>
<figure class="acp-card acp-ph" aria-labelledby="<?php echo esc_attr( $acp_id ); ?>-t"<?php View::print_attrs( View::content_attr_list( $acp_item, $ctx ) ); ?>>
	<figcaption class="acp-ph__head">
		<p class="acp-kicker"><span class="acp-brand">
			<?php
			/* translators: %d: number of days */
			echo esc_html( sprintf( _n( 'Price history for the last %d day', 'Price history for the last %d days', (int) $chart['days'], 'affilinode' ), (int) $chart['days'] ) );
			?>
		</span></p>
		<h3 class="acp-title acp-title--sm" id="<?php echo esc_attr( $acp_id ); ?>-t"><?php echo esc_html( $acp_title ); ?></h3>
		<?php if ( '' !== $chart['summary'] ) : ?>
			<p class="acp-ph__summary"><?php echo esc_html( $chart['summary'] ); ?></p>
		<?php endif; ?>
	</figcaption>

	<div class="acp-ph__body">
		<?php if ( $chart['stats'] ) : ?>
			<dl class="acp-ph__stats">
				<?php foreach ( $chart['stats'] as $acp_stat ) : ?>
					<div class="acp-ph__stat acp-ph__stat--<?php echo esc_attr( $acp_stat['key'] ); ?>">
						<dt><?php echo esc_html( $acp_stat['label'] ); ?></dt>
						<dd><span class="acp-ph__value"><?php echo esc_html( $acp_stat['value'] ); ?></span><?php if ( '' !== $acp_stat['note'] ) : ?> <span class="acp-ph__note"><?php echo esc_html( $acp_stat['note'] ); ?></span><?php endif; ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		<?php endif; ?>

		<div class="acp-ph__chart" aria-hidden="true"<?php echo $acp_height > 0 ? ' style="--acp-ph-h:' . (int) $acp_height . 'px"' : ''; ?>>
			<div class="acp-ph__y">
				<?php foreach ( $chart['y_ticks'] as $acp_tick ) : ?>
					<span style="top:<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%"><?php echo esc_html( $acp_tick['label'] ); ?></span>
				<?php endforeach; ?>
			</div>
			<div class="acp-ph__plot">
				<svg class="acp-ph__svg" viewBox="0 0 <?php echo (int) PriceChart::WIDTH; ?> <?php echo (int) PriceChart::HEIGHT; ?>" preserveAspectRatio="none" focusable="false">
					<?php foreach ( $chart['y_ticks'] as $acp_tick ) : ?>
						<line class="acp-ph__grid" x1="0" x2="<?php echo (int) PriceChart::WIDTH; ?>" y1="<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>" y2="<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>" vector-effect="non-scaling-stroke"/>
					<?php endforeach; ?>
					<?php foreach ( array_reverse( $chart['series'] ) as $acp_s ) : ?>
						<?php if ( '' !== $acp_s['path_out'] ) : ?>
							<path class="acp-ph__line acp-ph__line--out acp-ph-s<?php echo (int) $acp_s['index']; ?>" d="<?php echo esc_attr( $acp_s['path_out'] ); ?>" vector-effect="non-scaling-stroke"/>
						<?php endif; ?>
						<?php if ( '' !== $acp_s['path'] ) : ?>
							<path class="acp-ph__line acp-ph-s<?php echo (int) $acp_s['index']; ?>" d="<?php echo esc_attr( $acp_s['path'] ); ?>" vector-effect="non-scaling-stroke"/>
						<?php endif; ?>
					<?php endforeach; ?>
				</svg>
				<?php if ( $chart['low'] ) : ?>
					<span class="acp-ph__dot" style="left:<?php echo esc_attr( (string) $chart['low']['left'] ); ?>%;top:<?php echo esc_attr( (string) $chart['low']['top'] ); ?>%"></span>
				<?php endif; ?>
			</div>
			<div class="acp-ph__x">
				<?php foreach ( $chart['x_ticks'] as $acp_tick ) : ?>
					<span class="is-<?php echo esc_attr( $acp_tick['align'] ); ?>" style="left:<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%"><?php echo esc_html( $acp_tick['label'] ); ?></span>
				<?php endforeach; ?>
			</div>
		</div>

		<ul class="acp-ph__legend">
			<?php foreach ( $chart['series'] as $acp_s ) : ?>
				<li class="acp-ph-s<?php echo (int) $acp_s['index']; ?>">
					<svg class="acp-ph__swatch" viewBox="0 0 24 8" width="24" height="8" aria-hidden="true" focusable="false"><line class="acp-ph__line" x1="1" y1="4" x2="23" y2="4"/></svg>
					<span class="acp-ph__shop"><?php echo esc_html( (string) ( $acp_s['shop']['name'] ?? '' ) ); ?></span>
					<span class="acp-ph__cur"><?php echo esc_html( null !== $acp_s['current'] ? $acp_s['current'] : __( 'unavailable', 'affilinode' ) ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( null !== $chart['since'] ) : ?>
			<?php /* translators: %s: date */ ?>
			<p class="acp-ph__since"><?php echo esc_html( sprintf( __( 'Data since %s', 'affilinode' ), $chart['since'] ) ); ?></p>
		<?php endif; ?>

		<table class="acp-sr">
			<?php /* translators: %s: product title */ ?>
			<caption><?php echo esc_html( sprintf( __( 'Price history for %s: total price incl. shipping per shop, only days with a price change', 'affilinode' ), $acp_title ) ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date', 'affilinode' ); ?></th>
					<?php foreach ( $chart['table']['head'] as $acp_shop ) : ?>
						<th scope="col"><?php echo esc_html( $acp_shop ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $chart['table']['rows'] as $acp_row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $acp_row['date'] ); ?></th>
						<?php foreach ( $acp_row['cells'] as $acp_cell ) : ?>
							<td><?php echo esc_html( $acp_cell ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<div class="acp-foot">
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => $chart['offers'],
				'ctx'    => $ctx,
			)
		);
		?>
	</div>
</figure>
