<?php
/**
 * Preisvergleich – [affilinode_offers id="…" limit="5" header="1"].
 *
 * Jede Zeile: Shop-Logo · Angebotstitel · Preis · Versand · Lieferzeit · CTA.
 * Breite Container: Tabelle; mittlere: zweizeilige Zeilen; schmale: Karten (per Container Query).
 * Die expliziten ARIA-Rollen erhalten die Tabellensemantik, auch wenn Zeilen per CSS als Grid dargestellt werden.
 *
 * @var array                      $item     Anzeige-Modell.
 * @var array                      $ctx      Darstellungskontext (limit, header, switcher).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Packs;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p      = $item['product'];
$acp_limit  = max( 1, (int) ( $ctx['limit'] ?? 5 ) );
$acp_offers = array_slice( $item['offers'], 0, $acp_limit );
$acp_best   = $item['best']['id'] ?? null;
$acp_count  = count( $item['offers'] );
/* translators: %s: product title */
$acp_label = sprintf( __( 'Price comparison: %s', 'affilinode' ), $acp_p['title'] );
?>
<section class="acp-card acp-offers<?php echo $item['purchasable'] || ! empty( $item['link_offers'] ) ? '' : ' is-unavailable'; ?>" aria-label="<?php echo esc_attr( $acp_label ); ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<?php $renderer->part( 'partials/notice', array( 'item' => $item ) ); ?>

	<?php if ( ! empty( $ctx['header'] ) ) : ?>
		<header class="acp-offers__head">
			<div class="acp-offers__img">
				<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '64px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
			</div>
			<div class="acp-head">
				<?php if ( $acp_p['brand'] ) : ?>
					<p class="acp-kicker"><span class="acp-brand"><?php echo esc_html( $acp_p['brand'] ); ?></span></p>
				<?php endif; ?>
				<h3 class="acp-title acp-title--sm"><?php echo esc_html( $acp_p['title'] ); ?></h3>
				<?php echo wp_kses( View::stars( $acp_p['rating'] ), View::allowed_html() ); ?>
			</div>
			<?php if ( $item['purchasable'] ) : ?>
				<p class="acp-offers__count">
					<?php
					/* translators: %s: number of offers */
					echo esc_html( sprintf( _n( '%s offer', '%s offers', $acp_count, 'affilinode' ), number_format_i18n( $acp_count ) ) );
					?>
				</p>
			<?php endif; ?>
		</header>
	<?php endif; ?>

	<?php if ( ! $item['purchasable'] ) : ?>
		<div class="acp-offers__body"><?php $renderer->part( 'partials/status', array( 'item' => $item, 'ctx' => $ctx ) ); ?></div>
		<?php if ( ! empty( $item['used'] ) ) : ?>
			<?php /* Neu nicht lieferbar, aber Gebrauchtes: eigener Abschnitt „Gebraucht“ */ ?>
			<div class="acp-offers__body">
				<h4 class="acp-cpane__title"><?php echo esc_html( sprintf( /* translators: %s: number of used offers */ __( 'Used (%s)', 'affilinode' ), number_format_i18n( count( $item['used'] ) ) ) ); ?></h4>
				<?php $renderer->part( 'partials/used', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
			</div>
		<?php endif; ?>
		<?php $renderer->part( 'partials/ebay', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
		<?php if ( ! empty( $item['link_offers'] ) ) : ?>
			<?php /* „Amazon (nur Link)“ ist ein Affiliate-Link: Kennzeichnung und Amazon-Hinweis gehören darunter */ ?>
			<div class="acp-foot"><?php $renderer->part( 'partials/disclaimer', array( 'offers' => (array) $item['link_offers'], 'ctx' => $ctx ) ); ?></div>
		<?php endif; ?>
	<?php else : ?>
		<div class="acp-offers__body">
			<?php
			/*
			 * Packungsgrößen (#121): Hinweis auf den günstigeren Stückpreis und – bei packs="tabs" – je Packungsgröße ein
			 * Abschnitt mit Überschrift. assets/js/packs.js macht daraus Reiter („Einzeln“ vorausgewählt); ohne JavaScript
			 * und auf AMP-Seiten stehen die Abschnitte untereinander, der Link im Hinweis springt zum Abschnitt.
			 */
			$acp_tabs   = (array) ( $ctx['pack_tabs'] ?? array() );
			$acp_groups = $acp_tabs ? $acp_tabs : array( 0 => $acp_offers );
			$acp_tab_id = $acp_tabs ? View::uid( 'acp-ptabs' ) : '';
			$acp_hint   = is_array( $ctx['pack_hint'] ?? null ) ? $ctx['pack_hint'] : null;
			// Reiter „Neu | Gebraucht“ (docs/gebraucht-refurbished.md): Gebrauchtes steht getrennt von der Neuware, nie als Bestpreis
			$acp_used   = (array) ( $item['used'] ?? array() );
			$acp_cid    = $acp_used ? View::uid( 'acp-ctabs' ) : '';
			if ( $acp_used ) {
				if ( ! Amp::is_request() && function_exists( 'wp_enqueue_script' ) ) {
					wp_enqueue_script( 'affilinode-condition' );
				}
			}
			?>
			<?php if ( $acp_used ) : ?>
				<?php /* translators: %s: product title */ ?>
				<div class="acp-ctabs acp-ptabs" data-acp-ctabs aria-label="<?php echo esc_attr( sprintf( __( 'Condition: %s', 'affilinode' ), $acp_p['title'] ) ); ?>">
				<section class="acp-cpane acp-ptab" id="<?php echo esc_attr( $acp_cid . '-new' ); ?>" data-acp-cpane="new" data-acp-start="1">
					<h4 class="acp-cpane__title"><?php esc_html_e( 'New', 'affilinode' ); ?></h4>
			<?php endif; ?>
			<?php if ( $acp_hint ) : ?>
				<p class="acp-packhint">
					<?php echo esc_html( (string) $acp_hint['text'] ); ?>
					<?php if ( isset( $acp_tabs[ (int) $acp_hint['quantity'] ] ) ) : ?>
						<?php /* translators: %s: name of the pack size, e.g. "3-pack" */ ?>
						<a class="acp-packhint__link" href="#<?php echo esc_attr( $acp_tab_id . '-' . (int) $acp_hint['quantity'] ); ?>"><?php echo esc_html( sprintf( __( 'Show the %s', 'affilinode' ), Packs::label( (int) $acp_hint['quantity'] ) ) ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
			<?php if ( $acp_tabs ) : ?>
				<?php /* translators: %s: product title */ ?>
				<div class="acp-ptabs" data-acp-ptabs aria-label="<?php echo esc_attr( sprintf( __( 'Pack sizes: %s', 'affilinode' ), $acp_p['title'] ) ); ?>">
			<?php endif; ?>
			<?php foreach ( $acp_groups as $acp_qty => $acp_group ) : ?>
				<?php if ( $acp_tabs ) : ?>
					<?php $acp_group = array_slice( $acp_group, 0, $acp_limit ); ?>
					<section class="acp-ptab" id="<?php echo esc_attr( $acp_tab_id . '-' . (int) $acp_qty ); ?>" data-acp-pack="<?php echo (int) $acp_qty; ?>" aria-labelledby="<?php echo esc_attr( $acp_tab_id . '-' . (int) $acp_qty . '-h' ); ?>">
						<h4 class="acp-ptab__title" id="<?php echo esc_attr( $acp_tab_id . '-' . (int) $acp_qty . '-h' ); ?>"><?php echo esc_html( Packs::label( (int) $acp_qty ) ); ?></h4>
				<?php endif; ?>
			<table class="acp-otable" role="table">
				<?php /* translators: %s: product title */ ?>
				<caption class="acp-sr"><?php echo esc_html( sprintf( __( 'Offers for %s, best price first, then sorted by total price', 'affilinode' ), $acp_p['title'] ) ); ?></caption>
				<thead role="rowgroup">
					<tr role="row" class="acp-orow acp-orow--head">
						<th scope="col" role="columnheader" class="acp-oc-shop"><?php esc_html_e( 'Shop', 'affilinode' ); ?></th>
						<th scope="col" role="columnheader" class="acp-oc-title"><?php esc_html_e( 'Offer', 'affilinode' ); ?></th>
						<th scope="col" role="columnheader" class="acp-oc-price"><?php esc_html_e( 'Price', 'affilinode' ); ?></th>
						<th scope="col" role="columnheader" class="acp-oc-ship"><?php esc_html_e( 'Shipping', 'affilinode' ); ?></th>
						<th scope="col" role="columnheader" class="acp-oc-deliv"><?php esc_html_e( 'Delivery', 'affilinode' ); ?></th>
						<th scope="col" role="columnheader" class="acp-oc-cta"><span class="acp-sr"><?php esc_html_e( 'Go to shop', 'affilinode' ); ?></span></th>
					</tr>
				</thead>
				<tbody role="rowgroup">
					<?php foreach ( $acp_group as $acp_i => $acp_offer ) : ?>
						<?php
						$acp_is_best = $acp_offer['id'] === $acp_best && ! $acp_offer['_stale'];
						$acp_classes = 'acp-orow' . ( $acp_is_best ? ' is-best' : '' ) . ( $acp_offer['_available'] ? '' : ' is-out' ) . ( $acp_offer['_stale'] ? ' is-stale' : '' );
						$acp_title   = '' !== trim( (string) $acp_offer['title'] ) ? (string) $acp_offer['title'] : (string) $acp_p['title'];
						$acp_link    = array( 'position' => $acp_i + 1 ) + $ctx;
						?>
						<tr role="row" class="<?php echo esc_attr( $acp_classes ); ?>">
							<th scope="row" role="rowheader" class="acp-oc-shop">
								<span class="acp-logo<?php echo empty( $acp_offer['shop']['logoUrl'] ) ? ' acp-logo--text' : ''; ?>"><?php echo wp_kses( View::shop( $acp_offer ), View::allowed_html(), View::protocols() ); ?></span>
							</th>
							<td role="cell" class="acp-oc-title">
								<?php if ( $acp_is_best ) : ?>
									<span class="acp-badge acp-badge--best"><?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><?php esc_html_e( 'Best price', 'affilinode' ); ?></span>
								<?php endif; ?>
								<span class="acp-oc-name" title="<?php echo esc_attr( $acp_title ); ?>"><?php echo esc_html( $acp_title ); ?></span>
								<?php if ( 'new' !== $acp_offer['condition'] ) : ?>
									<span class="acp-cond"><?php echo esc_html( View::condition( $acp_offer ) ); ?></span>
								<?php endif; ?>
								<?php $acp_rank = ! empty( $ctx['sales_rank'] ) ? View::sales_rank( $acp_offer ) : ''; ?>
								<?php if ( '' !== $acp_rank ) : ?>
									<span class="acp-salesrank"><?php echo esc_html( $acp_rank ); ?></span>
								<?php endif; ?>
							</td>
							<td role="cell" class="acp-oc-price">
								<?php if ( $acp_offer['_stale'] ) : ?>
									<span class="acp-oc-check"><?php esc_html_e( 'Price out of date', 'affilinode' ); ?></span>
								<?php else : ?>
									<span class="acp-oc-fresh" data-acp-price>
									<span class="acp-oc-amount"><?php echo esc_html( $acp_offer['price']['formatted'] ); ?></span>
									<?php if ( (int) ( $acp_offer['packQuantity'] ?? 1 ) > 1 && ! empty( $acp_offer['unitPrice']['formatted'] ) ) : ?>
										<?php /* translators: 1: number of pieces, 2: price per piece */ ?>
										<span class="acp-pack"><?php echo esc_html( sprintf( __( '%1$s pieces · %2$s each', 'affilinode' ), number_format_i18n( (int) $acp_offer['packQuantity'] ), $acp_offer['unitPrice']['formatted'] ) ); ?></span>
									<?php endif; ?>
									<?php if ( $acp_offer['_savings'] ) : ?>
										<span class="acp-oc-old"><s><span class="acp-sr"><?php esc_html_e( 'instead of', 'affilinode' ); ?> </span><?php echo esc_html( $acp_offer['oldPrice']['formatted'] ); ?></s> <?php echo wp_kses( View::savings( $acp_offer ), View::allowed_html() ); ?></span>
									<?php endif; ?>
									<?php echo wp_kses( View::price_age( $acp_offer, $ctx ), View::allowed_html() ); ?>
									</span>
								<?php endif; ?>
							</td>
							<td role="cell" class="acp-oc-ship">
								<?php if ( ! $acp_offer['_stale'] ) : ?>
									<span class="acp-oc-lbl"><?php esc_html_e( 'Shipping', 'affilinode' ); ?> </span><span class="<?php echo is_array( $acp_offer['shipping'] ) && (float) $acp_offer['shipping']['amount'] <= 0 ? 'acp-free' : ''; ?>"><?php echo esc_html( View::shipping( $acp_offer, 'short' ) ); ?></span>
									<?php if ( is_array( $acp_offer['shipping'] ) && (float) $acp_offer['shipping']['amount'] > 0 ) : ?>
										<?php /* translators: %s: total price */ ?>
										<span class="acp-oc-total"><?php echo esc_html( sprintf( __( 'Total %s', 'affilinode' ), $acp_offer['total']['formatted'] ) ); ?></span>
									<?php endif; ?>
								<?php endif; ?>
							</td>
							<td role="cell" class="acp-oc-deliv"><?php echo wp_kses( View::delivery( $acp_offer ), View::allowed_html() ); ?></td>
							<td role="cell" class="acp-oc-cta">
								<a class="acp-btn acp-btn--sm<?php echo $acp_is_best ? '' : ' acp-btn--soft'; ?>"<?php View::print_attrs( View::link_attr_list( $acp_offer, $acp_link, $item ) ); ?>>
									<span><?php echo esc_html( $acp_offer['_stale'] ? __( 'Check current price', 'affilinode' ) : __( 'View offer', 'affilinode' ) ); ?><span class="acp-sr"> <?php /* translators: %s: shop name */ echo esc_html( sprintf( __( 'at %s', 'affilinode' ), $acp_offer['shop']['name'] ) ); ?></span></span>
									<?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
				<?php if ( $acp_tabs ) : ?>
					</section>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php if ( $acp_tabs ) : ?>
				</div>
			<?php endif; ?>
			<?php if ( $acp_used ) : ?>
				</section>
				<section class="acp-cpane acp-ptab" id="<?php echo esc_attr( $acp_cid . '-used' ); ?>" data-acp-cpane="used">
					<?php /* translators: %s: number of used offers */ ?>
					<h4 class="acp-cpane__title"><?php echo esc_html( sprintf( __( 'Used (%s)', 'affilinode' ), number_format_i18n( count( $acp_used ) ) ) ); ?></h4>
					<?php $renderer->part( 'partials/used', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
				</section>
				</div>
			<?php endif; ?>
			<?php /* „Amazon (nur Link)“: eigener Knopf ohne Preis unter dem Vergleich – nie in die Preisreihenfolge gemischt */ ?>
			<?php $renderer->part( 'partials/link-only', array( 'item' => $item, 'ctx' => $ctx, 'class' => 'acp-btn--soft' ) ); ?>
			<?php /* Direkt unter dem Vergleich, aber als eigener, abgesetzter Block (eBay API License 8.1(b)) */ ?>
			<?php $renderer->part( 'partials/ebay', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
			<?php $renderer->part( 'partials/country-switch', array( 'switcher' => $ctx['switcher'] ?? null ) ); ?>
		</div>
		<div class="acp-foot">
			<?php
			$renderer->part(
				'partials/disclaimer',
				array(
					'offers' => array_merge( $acp_offers, (array) ( $item['used'] ?? array() ), (array) ( $item['link_offers'] ?? array() ) ),
					'ctx'    => $ctx,
				)
			);
			?>
		</div>
	<?php endif; ?>
</section>
