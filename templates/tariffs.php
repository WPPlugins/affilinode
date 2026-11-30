<?php
/**
 * Gerät + Tarife – [affilinode_tariffs id="…" limit="6" sort="effective" offers="3" title=""].
 *
 * Oben das Gerät ohne Vertrag bei den Shops (die besten Angebote wie in [affilinode_offers]), darunter die
 * Vertragsangebote (Gerät + Mobilfunktarif) in der Reihenfolge der API: Tarifname, Anbieter · Netz · Shop,
 * Merkmale als Chips, rechts Monatspreis, Gerätepreis, Anschlusspreis und effektiver Monatspreis.
 *
 * @var array                      $item     Anzeige-Modell des Geräts.
 * @var array<int, array>          $offers   Gezeigte Shop-Angebote ohne Vertrag (Presenter::offers).
 * @var array<int, array>          $tariffs  Vertragsangebote (Presenter::tariffs).
 * @var string                     $title    Überschrift (Gerätename oder eigener Titel).
 * @var array                      $ctx      Darstellungskontext (offers_wanted).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Presenter;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p       = $item['product'];
$acp_offers  = (array) ( $offers ?? array() );
$acp_tariffs = (array) ( $tariffs ?? array() );
$acp_title   = '' !== (string) $title ? (string) $title : (string) $acp_p['title'];
$acp_id      = View::uid( 'acp-tf' );
$acp_best    = $item['best']['id'] ?? null;
$acp_checked = View::oldest_check( $acp_tariffs );
$acp_img     = ! empty( $acp_p['images'][0]['url'] );
$acp_view    = in_array( $view, array( 'full', 'compact', 'details' ), true ) ? $view : 'full';
// Ja/Nein-Werte sind dreiwertig: unbekannt (null) bleibt unsichtbar
$acp_yn = static fn( $value ) => null === $value ? null : ( $value ? __( 'Yes', 'affilinode' ) : __( 'No', 'affilinode' ) );
?>
<section class="acp-card acp-tf" aria-labelledby="<?php echo esc_attr( $acp_id ); ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<?php $renderer->part( 'partials/notice', array( 'item' => $item ) ); ?>

	<header class="acp-tf__head<?php echo $acp_img ? '' : ' acp-tf__head--text'; ?>">
		<?php if ( $acp_img ) : ?>
			<div class="acp-tf__img">
				<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '64px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
			</div>
		<?php endif; ?>
		<div class="acp-head">
			<?php if ( $acp_p['brand'] ) : ?>
				<p class="acp-kicker"><span class="acp-brand"><?php echo esc_html( $acp_p['brand'] ); ?></span></p>
			<?php endif; ?>
			<h3 class="acp-title acp-title--sm" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></h3>
		</div>
	</header>

	<?php if ( $acp_offers || ( ! empty( $ctx['offers_wanted'] ) && ! $item['purchasable'] ) ) : ?>
		<div class="acp-tf__part" role="group" aria-labelledby="<?php echo esc_attr( $acp_id . '-free' ); ?>">
			<h4 class="acp-tf__h" id="<?php echo esc_attr( $acp_id . '-free' ); ?>"><?php esc_html_e( 'Without contract', 'affilinode' ); ?></h4>
			<?php if ( ! $acp_offers ) : ?>
				<?php $renderer->part( 'partials/status', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
			<?php else : ?>
				<ul class="acp-tf__offers">
					<?php foreach ( $acp_offers as $acp_i => $acp_offer ) : ?>
						<?php
						$acp_is_best = $acp_offer['id'] === $acp_best && ! $acp_offer['_stale'];
						$acp_link    = array( 'position' => $acp_i + 1 ) + $ctx;
						?>
						<li class="acp-tf__offer<?php echo $acp_is_best ? ' is-best' : ''; ?>">
							<span class="acp-tf__shop"><?php echo wp_kses( View::shop( $acp_offer ), View::allowed_html(), View::protocols() ); ?></span>
							<span class="acp-tf__oprice">
								<?php if ( $acp_offer['_stale'] ) : ?>
									<span class="acp-tf__check"><?php esc_html_e( 'Price out of date', 'affilinode' ); ?></span>
								<?php else : ?>
									<?php if ( $acp_is_best ) : ?>
										<span class="acp-badge acp-badge--best acp-badge--sm"><?php esc_html_e( 'Best price', 'affilinode' ); ?></span>
									<?php endif; ?>
									<strong class="acp-tf__amount"><?php echo esc_html( $acp_offer['price']['formatted'] ); ?></strong>
									<span class="acp-tf__ship"><?php echo esc_html( View::shipping( $acp_offer ) ); ?></span>
								<?php endif; ?>
							</span>
							<a class="acp-btn acp-btn--sm<?php echo $acp_is_best ? '' : ' acp-btn--soft'; ?>"<?php View::print_attrs( View::link_attr_list( $acp_offer, $acp_link, $item ) ); ?>>
								<span><?php echo esc_html( $acp_offer['_stale'] ? __( 'Check current price', 'affilinode' ) : __( 'View offer', 'affilinode' ) ); ?><span class="acp-sr"> <?php /* translators: %s: shop name */ echo esc_html( sprintf( __( 'at %s', 'affilinode' ), View::shop_name( $acp_offer ) ) ); ?></span></span>
								<?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<div class="acp-tf__part" role="group" aria-labelledby="<?php echo esc_attr( $acp_id . '-plans' ); ?>">
		<h4 class="acp-tf__h" id="<?php echo esc_attr( $acp_id . '-plans' ); ?>"><?php echo esc_html( 'details' === $acp_view ? __( 'Tariff details', 'affilinode' ) : __( 'With contract', 'affilinode' ) ); ?></h4>
		<?php if ( ! $acp_tariffs ) : ?>
			<p class="acp-tf__empty"><?php esc_html_e( 'There are currently no contract offers for this device.', 'affilinode' ); ?></p>
		<?php elseif ( 'details' === $acp_view ) : ?>
			<?php /* „Tarifdetails“: alle bekannten Werte als Datenblatt; unbekannte (null) Werte erscheinen nicht – nie als „nein“ geraten */ ?>
			<ol class="acp-tf__list">
				<?php foreach ( $acp_tariffs as $acp_i => $acp_t ) : ?>
					<?php
					$acp_name = '' !== $acp_t['tariffName'] ? $acp_t['tariffName'] : $acp_t['title'];
					$acp_link = array( 'position' => $acp_i + 1 ) + $ctx;
					/* translators: %s: data volume in gigabytes, e.g. "20" */
					$acp_gb_of = static fn( $gb ) => null === $gb ? null : sprintf( __( '%s GB', 'affilinode' ), number_format_i18n( $gb, floor( $gb ) === $gb ? 0 : 1 ) );
					/* translators: %s: speed in megabits per second, e.g. "300" */
					$acp_mbit = static fn( $mbit ) => null === $mbit ? null : sprintf( __( '%s Mbit/s', 'affilinode' ), number_format_i18n( $mbit ) );
					/* translators: %s: number of months, e.g. "24" */
					$acp_months = static fn( $months ) => $months ? sprintf( _n( '%s month', '%s months', (int) $months, 'affilinode' ), number_format_i18n( $months ) ) : null;
					/* translators: 1: promotional monthly price, 2: number of months */
					$acp_promo = static fn( $promo ) => sprintf( $promo['months'] ? __( '%1$s/month for the first %2$s months', 'affilinode' ) : '%1$s', $promo['price']['formatted'], $promo['months'] ? number_format_i18n( $promo['months'] ) : '' );
					$acp_gb   = $acp_gb_of( $acp_t['dataGb'] );
					$acp_fee = is_array( $acp_t['connectionFee'] ) && (float) $acp_t['connectionFee']['amount'] > 0 ? $acp_t['connectionFee']['formatted'] : null;
					/* translators: %s: monthly price */
					$acp_per  = static fn( $money ) => is_array( $money ) ? sprintf( __( '%s/month', 'affilinode' ), $money['formatted'] ) : null;
					$acp_rows = array(
						__( 'Provider', 'affilinode' )                 => $acp_t['provider'],
						__( 'Network', 'affilinode' )                  => Presenter::network_label( $acp_t['network'] ),
						__( 'Data allowance', 'affilinode' )           => $acp_t['unlimitedData'] ? __( 'unlimited', 'affilinode' ) : $acp_gb,
						__( 'After the allowance', 'affilinode' )      => $acp_t['throttleNote'],
						__( 'Calls flat rate', 'affilinode' )          => $acp_yn( $acp_t['allnetFlat'] ),
						__( 'Texts flat rate', 'affilinode' )          => $acp_yn( $acp_t['smsFlat'] ),
						__( 'Price per text', 'affilinode' )           => is_array( $acp_t['smsPrice'] ) ? $acp_t['smsPrice']['formatted'] : null,
						__( 'Mobile standard', 'affilinode' )          => implode( ' · ', array_filter( array( true === $acp_t['fiveG'] ? '5G' : '', true === $acp_t['lte'] ? 'LTE' : '' ) ) ),
						__( 'Max. download', 'affilinode' )            => $acp_mbit( $acp_t['maxDownloadMbit'] ),
						__( 'Max. upload', 'affilinode' )              => $acp_mbit( $acp_t['maxUploadMbit'] ),
						__( 'EU roaming', 'affilinode' )               => $acp_yn( $acp_t['euRoaming'] ),
						__( 'Data in the EU', 'affilinode' )           => $acp_gb_of( $acp_t['euRoamingGb'] ),
						__( 'Wi-Fi calling', 'affilinode' )            => $acp_yn( $acp_t['wifiCalling'] ),
						'VoLTE'                                        => $acp_yn( $acp_t['volte'] ),
						'eSIM'                                         => $acp_yn( $acp_t['esim'] ),
						__( 'Multi-SIM', 'affilinode' )                => $acp_yn( $acp_t['multiSim'] ),
						__( 'Hotspot/tethering', 'affilinode' )        => $acp_yn( $acp_t['hotspot'] ),
						__( 'Streaming options', 'affilinode' )        => $acp_t['streamingNote'],
						__( 'Contract term', 'affilinode' )             => $acp_months( $acp_t['contractMonths'] ),
						__( 'Cancellation', 'affilinode' )             => $acp_t['cancellationNote'],
						__( 'Monthly price', 'affilinode' )            => $acp_t['_stale'] ? null : $acp_per( $acp_t['monthlyPrice'] ),
						__( 'Promo price', 'affilinode' )              => $acp_t['_stale'] || ! $acp_t['promo'] ? null : $acp_promo( $acp_t['promo'] ),
						__( 'One-off (device/payment)', 'affilinode' ) => $acp_t['_stale'] || ! is_array( $acp_t['upfrontPrice'] ) ? null : $acp_t['upfrontPrice']['formatted'],
						__( 'Connection fee', 'affilinode' )           => $acp_t['_stale'] ? null : $acp_fee,
						__( 'Total cost over the term', 'affilinode' ) => $acp_t['_stale'] || ! is_array( $acp_t['totalCost'] ) ? null : $acp_t['totalCost']['formatted'],
						__( 'Effective monthly price', 'affilinode' )  => $acp_t['_stale'] ? null : $acp_per( $acp_t['effectiveMonthly'] ),
						__( 'Bonus', 'affilinode' )                    => is_array( $acp_t['bonus'] ) ? implode( ' – ', array_filter( array( is_array( $acp_t['bonus']['amount'] ) ? $acp_t['bonus']['amount']['formatted'] : '', $acp_t['bonus']['note'] ) ) ) : null,
						__( 'Note from the provider', 'affilinode' )   => $acp_t['providerNote'],
					);
					?>
					<li class="acp-tf__row acp-tf__row--sheet<?php echo 0 === $acp_i ? ' is-first' : ''; ?><?php echo $acp_t['_stale'] ? ' is-stale' : ''; ?>">
						<div class="acp-tf__main">
							<p class="acp-tf__name"><?php echo esc_html( $acp_name ); ?></p>
							<?php if ( '' !== $acp_t['providerLogo'] && esc_url( $acp_t['providerLogo'] ) ) : ?>
								<p class="acp-tf__logo"><img src="<?php echo esc_url( $acp_t['providerLogo'] ); ?>" alt="" loading="lazy" decoding="async" width="96" height="24"></p>
							<?php endif; ?>
							<?php /* Tabelle wie die Datenblätter der Produktdetails (gleiche Klassen, kein zusätzliches CSS: AMP-Grenze) */ ?>
							<table class="acp-specs__t">
								<tbody>
								<?php foreach ( $acp_rows as $acp_label => $acp_value ) : ?>
									<?php
									if ( null === $acp_value || '' === (string) $acp_value ) {
										continue;
									}
									?>
									<tr><th scope="row"><?php echo esc_html( $acp_label ); ?></th><td><?php echo esc_html( (string) $acp_value ); ?></td></tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						</div>
						<div class="acp-tf__prices">
							<a class="acp-btn acp-btn--sm<?php echo 0 === $acp_i ? '' : ' acp-btn--soft'; ?>"<?php View::print_attrs( View::link_attr_list( $acp_t, $acp_link, $item ) ); ?>>
								<span><?php echo esc_html( $acp_t['_stale'] ? __( 'Check current price', 'affilinode' ) : __( 'View offer', 'affilinode' ) ); ?><span class="acp-sr"> <?php /* translators: %s: shop name */ echo esc_html( sprintf( __( 'at %s', 'affilinode' ), View::shop_name( $acp_t ) ) ); ?></span></span>
								<?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
							</a>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
		<?php else : ?>
			<ol class="acp-tf__list<?php echo 'compact' === $acp_view ? ' acp-tf__list--compact' : ''; ?>">
				<?php foreach ( $acp_tariffs as $acp_i => $acp_t ) : ?>
					<?php
					$acp_name = '' !== $acp_t['tariffName'] ? $acp_t['tariffName'] : $acp_t['title'];
					$acp_meta = array_values( array_unique( array_filter( array( $acp_t['provider'], Presenter::network_label( $acp_t['network'] ), View::shop_name( $acp_t ) ) ) ) );
					$acp_link = array( 'position' => $acp_i + 1 ) + $ctx;
					$acp_gb   = null === $acp_t['dataGb'] ? '' : number_format_i18n( $acp_t['dataGb'], floor( $acp_t['dataGb'] ) === $acp_t['dataGb'] ? 0 : 1 );
					$acp_fee  = is_array( $acp_t['connectionFee'] ) && (float) $acp_t['connectionFee']['amount'] > 0 ? $acp_t['connectionFee'] : null;
					?>
					<li class="acp-tf__row<?php echo 0 === $acp_i ? ' is-first' : ''; ?><?php echo $acp_t['_stale'] ? ' is-stale' : ''; ?>">
						<div class="acp-tf__main">
							<p class="acp-tf__name"><?php echo esc_html( $acp_name ); ?></p>
							<?php if ( $acp_meta ) : ?>
								<p class="acp-tf__meta"><?php echo esc_html( implode( ' · ', $acp_meta ) ); ?></p>
							<?php endif; ?>
							<ul class="acp-tf__chips">
								<?php if ( $acp_t['unlimitedData'] ) : ?>
									<li class="acp-chip acp-chip--data"><span class="acp-sr"><?php esc_html_e( 'Data:', 'affilinode' ); ?> </span><?php esc_html_e( 'unlimited', 'affilinode' ); ?></li>
								<?php elseif ( '' !== $acp_gb ) : ?>
									<?php /* translators: %s: data volume in gigabytes */ ?>
									<li class="acp-chip acp-chip--data"><span class="acp-sr"><?php esc_html_e( 'Data:', 'affilinode' ); ?> </span><?php echo esc_html( sprintf( __( '%s GB', 'affilinode' ), $acp_gb ) ); ?></li>
								<?php endif; ?>
								<?php if ( $acp_t['fiveG'] ) : ?>
									<li class="acp-chip">5G</li>
								<?php endif; ?>
								<?php if ( $acp_t['allnetFlat'] && 'compact' !== $acp_view ) : ?>
									<li class="acp-chip"><?php esc_html_e( 'Unlimited calls', 'affilinode' ); ?></li>
								<?php endif; ?>
								<?php if ( $acp_t['smsFlat'] && 'compact' !== $acp_view ) : ?>
									<li class="acp-chip"><?php esc_html_e( 'Unlimited texts', 'affilinode' ); ?></li>
								<?php endif; ?>
								<?php if ( $acp_t['contractMonths'] ) : ?>
									<?php /* translators: %s: minimum term in months */ ?>
									<li class="acp-chip"><?php echo esc_html( sprintf( _n( '%s month', '%s months', $acp_t['contractMonths'], 'affilinode' ), number_format_i18n( $acp_t['contractMonths'] ) ) ); ?></li>
								<?php endif; ?>
							</ul>
						</div>
						<div class="acp-tf__prices">
							<?php if ( $acp_t['_stale'] ) : ?>
								<p class="acp-tf__check"><?php esc_html_e( 'Price out of date', 'affilinode' ); ?></p>
							<?php else : ?>
								<?php /* translators: %s: monthly price, e.g. €49.95 */ ?>
								<p class="acp-tf__monthly"><?php echo wp_kses( sprintf( esc_html__( '%s/month', 'affilinode' ), '<strong class="acp-tf__amount">' . esc_html( $acp_t['monthlyPrice']['formatted'] ) . '</strong>' ), View::allowed_html() ); ?></p>
								<?php if ( $acp_t['promo'] && $acp_t['promo']['months'] ) : ?>
									<?php /* translators: 1: promotional monthly price, 2: number of months */ ?>
									<p class="acp-tf__once acp-tf__promo"><?php echo esc_html( sprintf( __( 'Promo: %1$s/month for the first %2$s months', 'affilinode' ), $acp_t['promo']['price']['formatted'], number_format_i18n( $acp_t['promo']['months'] ) ) ); ?></p>
								<?php endif; ?>
								<?php if ( is_array( $acp_t['upfrontPrice'] ) ) : ?>
									<?php /* translators: %s: one-off price (device or payment) */ ?>
									<p class="acp-tf__once"><?php echo esc_html( sprintf( __( 'One-off: %s', 'affilinode' ), $acp_t['upfrontPrice']['formatted'] ) ); ?></p>
								<?php endif; ?>
								<?php if ( $acp_fee ) : ?>
									<?php /* translators: %s: one-off connection fee */ ?>
									<p class="acp-tf__fee"><?php echo esc_html( sprintf( __( 'incl. connection fee %s', 'affilinode' ), $acp_fee['formatted'] ) ); ?></p>
								<?php endif; ?>
								<?php if ( $acp_t['contractMonths'] ) : ?>
									<?php /* translators: %s: minimum term in months */ ?>
									<p class="acp-tf__once acp-tf__term"><?php echo esc_html( sprintf( _n( 'Term %s month', 'Term %s months', $acp_t['contractMonths'], 'affilinode' ), number_format_i18n( $acp_t['contractMonths'] ) ) ); ?></p>
								<?php endif; ?>
								<?php if ( is_array( $acp_t['totalCost'] ) ) : ?>
									<?php /* translators: %s: total cost over the term */ ?>
									<p class="acp-tf__once acp-tf__total"><?php echo esc_html( sprintf( __( 'Total cost over the term: %s', 'affilinode' ), $acp_t['totalCost']['formatted'] ) ); ?></p>
								<?php endif; ?>
								<?php if ( is_array( $acp_t['effectiveMonthly'] ) ) : ?>
									<?php /* translators: %s: effective monthly price over the term */ ?>
									<p class="acp-tf__eff"><?php echo esc_html( sprintf( __( 'effectively %s/month', 'affilinode' ), $acp_t['effectiveMonthly']['formatted'] ) ); ?></p>
								<?php endif; ?>
							<?php endif; ?>
							<a class="acp-btn acp-btn--sm<?php echo 0 === $acp_i ? '' : ' acp-btn--soft'; ?>"<?php View::print_attrs( View::link_attr_list( $acp_t, $acp_link, $item ) ); ?>>
								<span><?php echo esc_html( $acp_t['_stale'] ? __( 'Check current price', 'affilinode' ) : __( 'View offer', 'affilinode' ) ); ?><span class="acp-sr"> <?php /* translators: %s: shop name */ echo esc_html( sprintf( __( 'at %s', 'affilinode' ), View::shop_name( $acp_t ) ) ); ?></span></span>
								<?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
							</a>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
		<?php endif; ?>
	</div>

	<div class="acp-foot">
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => $acp_offers,
				'ctx'    => $ctx,
			)
		);
		?>
		<?php if ( $acp_tariffs ) : ?>
			<?php
			$acp_note = __( 'Effective monthly price = (device + connection fee + monthly price × term) / term. Prices incl. VAT.', 'affilinode' );
			if ( $acp_checked ) {
				/* translators: %s: date and time of the oldest price check of the tariffs */
				$acp_note = sprintf( __( 'Effective monthly price = (device + connection fee + monthly price × term) / term. Prices incl. VAT, last updated: %s.', 'affilinode' ), View::datetime( $acp_checked ) );
			}
			?>
			<p class="acp-tf__note"><?php echo esc_html( $acp_note ); ?></p>
		<?php endif; ?>
	</div>
</section>
