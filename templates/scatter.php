<?php
/**
 * Preis-Leistungs-Diagramm – [affilinode_scatter type="smartphone" field="battery_capacity" highlight="…"] (#111).
 *
 * <figure> mit Überschrift, Kennzahl (Anzahl, Ausreißer) und Lesehilfe („Besser: weiter links …“), darunter das
 * Streudiagramm als Inline-SVG ohne Bibliothek: Gitter und Punkte in Prozent der Zeichenfläche (ScatterChart),
 * Achsenbeschriftungen als HTML. Jeder Punkt ist ein Link zum Angebot (mit Tracking, per Tastatur erreichbar, mit
 * aria-label und <title> als Tooltip ohne JavaScript); scatter.js zeigt bei Zeiger und Fokus einen Tooltip. Ein
 * hervorgehobener Punkt ist größer, trägt einen Ring und eine Beschriftung, die übrigen treten zurück; dann gibt es
 * eine Legende. Alle Werte stehen zusätzlich in einer aufklappbaren Tabelle (<details>, ohne JavaScript) – auf
 * AMP-Seiten (#78, ohne scatter.js und damit ohne Tooltip) gleich aufgeklappt.
 *
 * @var string                     $uid      Kennung der Instanz (Präfix der IDs).
 * @var string                     $title    Überschrift.
 * @var array                      $scatter  ScatterChart::model() + links (je Produkt attrs, shop), height, open, offers.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_links     = (array) ( $scatter['links'] ?? array() );
$acp_highlight = is_array( $scatter['highlight'] ?? null ) ? $scatter['highlight'] : null;
$acp_height    = (int) ( $scatter['height'] ?? 0 );
$acp_callout   = is_array( $scatter['callout'] ?? null ) ? $scatter['callout'] : null;
?>
<figure class="acp-card acp-sc<?php echo $acp_highlight ? ' acp-sc--emph' : ''; ?>" aria-labelledby="<?php echo esc_attr( $uid ); ?>-t" data-acp-sc data-acp-sc-x="<?php echo esc_attr( $scatter['x']['label'] ); ?>" data-acp-sc-y="<?php echo esc_attr( $scatter['y']['label'] ); ?>">
	<figcaption class="acp-sc__head">
		<h2 class="acp-list__title" id="<?php echo esc_attr( $uid ); ?>-t"><?php echo esc_html( $title ); ?></h2>
		<?php if ( '' !== (string) ( $scatter['meta'] ?? '' ) ) : ?>
			<p class="acp-sc__meta"><?php echo esc_html( $scatter['meta'] ); ?></p>
		<?php endif; ?>
		<p class="acp-sc__hint"><?php echo esc_html( $scatter['hint'] ); ?></p>
	</figcaption>

	<div class="acp-sc__body">
		<p class="acp-sc__ytitle" aria-hidden="true"><?php echo esc_html( $scatter['y']['title'] ); ?></p>
		<div class="acp-sc__chart"<?php echo $acp_height > 0 ? ' style="--acp-sc-h:' . (int) $acp_height . 'px"' : ''; ?>>
			<div class="acp-sc__y" aria-hidden="true">
				<?php foreach ( $scatter['y']['ticks'] as $acp_tick ) : ?>
					<span style="top:<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%"><?php echo esc_html( $acp_tick['label'] ); ?></span>
				<?php endforeach; ?>
			</div>
			<div class="acp-sc__plot">
				<svg class="acp-sc__svg" role="group" aria-label="<?php echo esc_attr( $scatter['summary'] ); ?>" focusable="false">
					<g class="acp-sc__grid" aria-hidden="true">
						<?php foreach ( $scatter['y']['ticks'] as $acp_tick ) : ?>
							<line x1="0" x2="100%" y1="<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%" y2="<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%"/>
						<?php endforeach; ?>
						<?php foreach ( $scatter['x']['ticks'] as $acp_tick ) : ?>
							<line y1="0" y2="100%" x1="<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%" x2="<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%"/>
						<?php endforeach; ?>
					</g>
					<?php
					foreach ( $scatter['points'] as $acp_point ) :
						$acp_link  = $acp_links[ $acp_point['id'] ] ?? null;
						$acp_shop  = is_array( $acp_link ) ? (string) ( $acp_link['shop'] ?? '' ) : '';
						$acp_data  = array(
							'class'               => 'acp-sc__pt' . ( $acp_point['highlight'] ? ' is-hl' : '' ) . ( $acp_link ? '' : ' is-static' ),
							'aria-label'          => $acp_point['label'] . ( '' !== $acp_shop ? ' · ' . $acp_shop : '' ),
							'data-acp-sc-title'   => $acp_point['title'],
							'data-acp-sc-price'   => $acp_point['price'],
							'data-acp-sc-value'   => $acp_point['value'],
							'data-acp-sc-shop'    => $acp_shop,
						);
						$acp_cx    = (string) $acp_point['x'] . '%';
						$acp_cy    = (string) $acp_point['y'] . '%';
						$acp_r     = $acp_point['highlight'] ? 7 : 5;
						?>
						<?php if ( is_array( $acp_link ) ) : ?>
							<a<?php View::print_attrs( $acp_data + (array) $acp_link['attrs'] ); ?>><circle class="acp-sc__hit" cx="<?php echo esc_attr( $acp_cx ); ?>" cy="<?php echo esc_attr( $acp_cy ); ?>" r="12"/><circle class="acp-sc__dot" cx="<?php echo esc_attr( $acp_cx ); ?>" cy="<?php echo esc_attr( $acp_cy ); ?>" r="<?php echo (int) $acp_r; ?>"/><title><?php echo esc_html( $acp_data['aria-label'] ); ?></title></a>
						<?php else : ?>
							<g<?php View::print_attrs( array( 'role' => 'img' ) + $acp_data ); ?>><circle class="acp-sc__hit" cx="<?php echo esc_attr( $acp_cx ); ?>" cy="<?php echo esc_attr( $acp_cy ); ?>" r="12"/><circle class="acp-sc__dot" cx="<?php echo esc_attr( $acp_cx ); ?>" cy="<?php echo esc_attr( $acp_cy ); ?>" r="<?php echo (int) $acp_r; ?>"/><title><?php echo esc_html( $acp_data['aria-label'] ); ?></title></g>
						<?php endif; ?>
					<?php endforeach; ?>
					<?php if ( $acp_highlight ) : ?>
						<circle class="acp-sc__halo" cx="<?php echo esc_attr( (string) $acp_highlight['x'] ); ?>%" cy="<?php echo esc_attr( (string) $acp_highlight['y'] ); ?>%" r="11" aria-hidden="true"/>
					<?php endif; ?>
				</svg>
				<?php if ( $acp_highlight && $acp_callout ) : ?>
					<span class="acp-sc__callout is-<?php echo esc_attr( 'left' === $acp_callout['side'] ? 'left' : 'right' ); ?><?php echo ! empty( $acp_callout['below'] ) ? ' is-below' : ''; ?>" style="left:<?php echo esc_attr( (string) $acp_highlight['x'] ); ?>%;top:<?php echo esc_attr( (string) $acp_highlight['y'] ); ?>%" aria-hidden="true"><?php echo esc_html( $acp_highlight['title'] ); ?></span>
				<?php endif; ?>
			</div>
			<div class="acp-sc__x" aria-hidden="true">
				<?php foreach ( $scatter['x']['ticks'] as $acp_tick ) : ?>
					<span class="is-<?php echo esc_attr( $acp_tick['align'] ); ?>" style="left:<?php echo esc_attr( (string) $acp_tick['pos'] ); ?>%"><?php echo esc_html( $acp_tick['label'] ); ?></span>
				<?php endforeach; ?>
			</div>
		</div>
		<p class="acp-sc__xtitle" aria-hidden="true"><?php echo esc_html( $scatter['x']['title'] ); ?></p>

		<?php if ( $acp_highlight ) : ?>
			<ul class="acp-sc__legend">
				<li><svg class="acp-sc__key" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><circle class="acp-sc__dot" cx="8" cy="8" r="5"/></svg><span><?php esc_html_e( 'Other products', 'affilinode' ); ?></span></li>
				<li class="is-hl"><svg class="acp-sc__key" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><circle class="acp-sc__dot" cx="12" cy="12" r="6"/><circle class="acp-sc__halo" cx="12" cy="12" r="10"/></svg><span><?php echo esc_html( $acp_highlight['title'] ); ?></span></li>
			</ul>
		<?php endif; ?>

		<details class="acp-sc__data"<?php echo ! empty( $scatter['open'] ) || Amp::is_request() ? ' open' : ''; ?>>
			<?php /* translators: %s: number of products */ ?>
			<summary><?php echo esc_html( sprintf( _n( 'Show values as a table (%s product)', 'Show values as a table (%s products)', count( $scatter['points'] ), 'affilinode' ), number_format_i18n( count( $scatter['points'] ) ) ) ); ?></summary>
			<div class="acp-sc__scroll">
				<table class="acp-sc__table">
					<caption class="acp-sr"><?php echo esc_html( $title ); ?></caption>
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Product', 'affilinode' ); ?></th>
							<th scope="col"><?php echo esc_html( $scatter['x']['label'] ); ?></th>
							<th scope="col"><?php echo esc_html( $scatter['y']['title'] ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $scatter['points'] as $acp_point ) : ?>
							<?php $acp_link = $acp_links[ $acp_point['id'] ] ?? null; ?>
							<tr<?php echo $acp_point['highlight'] ? ' class="is-hl"' : ''; ?>>
								<th scope="row">
									<?php if ( is_array( $acp_link ) ) : ?>
										<a<?php View::print_attrs( (array) $acp_link['attrs'] ); ?>><?php echo esc_html( $acp_point['title'] ); ?></a>
									<?php else : ?>
										<?php echo esc_html( $acp_point['title'] ); ?>
									<?php endif; ?>
									<?php if ( $acp_point['highlight'] ) : ?>
										<span class="acp-sc__mark"><?php esc_html_e( 'highlighted', 'affilinode' ); ?></span>
									<?php endif; ?>
								</th>
								<td><?php echo esc_html( $acp_point['price'] ); ?><?php if ( is_array( $acp_link ) && '' !== (string) ( $acp_link['shop'] ?? '' ) ) : ?> <span class="acp-sc__shop"><?php echo esc_html( $acp_link['shop'] ); ?></span><?php endif; ?></td>
								<td><?php echo esc_html( $acp_point['value'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</details>
	</div>

	<div class="acp-foot">
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => (array) ( $scatter['offers'] ?? array() ),
				'ctx'    => $ctx,
			)
		);
		?>
	</div>
</figure>
