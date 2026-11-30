<?php
/**
 * Gutschein-Box (#115) – [affilinode_coupons shop="…" merchant="…" product="…" limit="…"] und unter Produktboxen
 * ([affilinode_product … coupons="1"] bzw. Einstellung „Gutscheine des Händlers unter Produktboxen zeigen“).
 *
 * Je Gutschein eine Karte: Wert bzw. Art, Händler, Titel, Beschreibung, Gültigkeit, Mindestbestellwert, „Exklusiv“,
 * Bedingungen zum Aufklappen. Code-Gutscheine: Der Code steht sichtbar im HTML (ohne JavaScript, auf AMP-Seiten und
 * für Screenreader); assets/js/coupons.js verdeckt ihn hinter „Code anzeigen“, deckt ihn per Klick auf, kopiert ihn
 * und öffnet – wenn das Netzwerk es erlaubt – zugleich den Link in einem neuen Tab. Der Link „Zum Shop“ bleibt immer.
 *
 * Überschreibbar im Theme: {theme}/affilinode/coupons.php – coupons.js braucht data-acp-coupon, data-acp-code,
 * data-acp-reveal und den Link mit data-acp-coupon-link. Eigene Rabattcodes (#175) tragen data-acp-creator (ID) und
 * data-acp-copied-url – coupons.js meldet dorthin das erste Kopieren („Code kopiert“).
 *
 * @var array                      $coupons  Modell: cards (Coupons::cards()), title, show_title.
 * @var int                        $heading  Ebene der Überschrift (2 als eigene Box, 3 unter der Produktbox).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Coupons;
use AffiliateCentral\Rest;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_cards = (array) ( $coupons['cards'] ?? array() );
if ( ! $acp_cards ) {
	return;
}
$acp_id     = View::uid( 'acp-coupons' );
$acp_level  = 3 === (int) $heading ? 'h3' : 'h2';
$acp_card_h = 3 === (int) $heading ? 'h4' : 'h3';
$acp_title  = (string) ( $coupons['title'] ?? '' );
$acp_show   = ! empty( $coupons['show_title'] );
$acp_amp    = Amp::is_request();
$acp_ad     = (string) ( $ctx['texts']['ad_label'] ?? __( 'Ad', 'affilinode' ) );
?>
<section class="acp-coupons<?php echo 3 === (int) $heading ? ' acp-coupons--box' : ''; ?>" data-acp-coupons<?php echo $acp_show ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( $acp_title ) . '"'; ?>>
	<?php if ( $acp_show ) : ?>
		<<?php echo esc_attr( $acp_level ); ?> class="acp-coupons__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></<?php echo esc_attr( $acp_level ); ?>>
	<?php endif; ?>
	<ul class="acp-coupons__list" role="list">
		<?php foreach ( $acp_cards as $acp_card ) : ?>
			<?php
			$acp_cid  = View::uid( 'acp-coupon' );
			$acp_code = (string) $acp_card['code'];
			?>
			<li class="acp-coupon acp-coupon--<?php echo esc_attr( (string) $acp_card['kind'] ); ?>" data-acp-coupon<?php echo $acp_card['opens'] ? ' data-acp-opens' : ''; ?><?php echo ! empty( $acp_card['creator'] ) && ! $acp_amp ? ' data-acp-creator="' . esc_attr( (string) $acp_card['id'] ) . '" data-acp-copied-url="' . esc_url( rest_url( Rest::NS . '/code-copied' ) ) . '"' : ''; ?>>
				<div class="acp-coupon__head">
					<span class="acp-coupon__badge"><?php echo esc_html( (string) $acp_card['badge'] ); ?></span>
					<span class="acp-coupon__merchant"><?php echo esc_html( (string) $acp_card['merchant'] ); ?></span>
					<?php if ( $acp_card['exclusive'] ) : ?>
						<span class="acp-coupon__exclusive"><?php esc_html_e( 'Exclusive', 'affilinode' ); ?></span>
					<?php endif; ?>
				</div>
				<<?php echo esc_attr( $acp_card_h ); ?> class="acp-coupon__title" id="<?php echo esc_attr( $acp_cid ); ?>-t"><?php echo esc_html( (string) $acp_card['title'] ); ?></<?php echo esc_attr( $acp_card_h ); ?>>
				<?php if ( '' !== $acp_card['description'] ) : ?>
					<p class="acp-coupon__desc"><?php echo esc_html( (string) $acp_card['description'] ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $acp_card['validity'] || '' !== $acp_card['minimum'] ) : ?>
					<p class="acp-coupon__meta"><?php echo esc_html( implode( ' · ', array_filter( array( (string) $acp_card['validity'], (string) $acp_card['minimum'] ) ) ) ); ?></p>
				<?php endif; ?>
				<div class="acp-coupon__actions">
					<?php if ( '' !== $acp_code ) : ?>
						<p class="acp-coupon__code" data-acp-code-wrap>
							<span class="acp-coupon__label"><?php esc_html_e( 'Code:', 'affilinode' ); ?></span>
							<code class="acp-coupon__codetext" data-acp-code><?php echo esc_html( $acp_code ); ?></code>
						</p>
						<?php if ( ! $acp_amp ) : ?>
							<button type="button" class="acp-btn acp-coupon__reveal" data-acp-reveal hidden aria-describedby="<?php echo esc_attr( $acp_cid ); ?>-t" data-acp-copied="<?php echo esc_attr__( 'Code copied', 'affilinode' ); ?>" data-acp-copy="<?php echo esc_attr__( 'Copy code', 'affilinode' ); ?>">
								<span class="acp-coupon__mask" aria-hidden="true"><?php echo esc_html( (string) $acp_card['masked'] ); ?></span>
								<span class="acp-coupon__reveal-text"><?php echo esc_html( $acp_card['opens'] ? __( 'Show code and go to shop', 'affilinode' ) : __( 'Show and copy code', 'affilinode' ) ); ?></span>
							</button>
						<?php endif; ?>
					<?php endif; ?>
					<?php if ( '' !== $acp_card['url'] ) : ?>
						<a class="acp-btn acp-btn--soft acp-coupon__link" data-acp-coupon-link<?php View::print_attrs( Coupons::link_attrs( $acp_card, (array) $ctx ) ); ?>>
							<?php
							/* translators: %s: shop or merchant name */
							echo esc_html( sprintf( __( 'To %s', 'affilinode' ), (string) $acp_card['merchant'] ) );
							?>
							<?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
							<?php if ( ! empty( $ctx['new_tab'] ) || $acp_card['opens'] ) : ?>
								<span class="acp-sr"><?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span>
							<?php endif; ?>
						</a>
					<?php endif; ?>
				</div>
				<?php if ( '' !== $acp_card['terms'] ) : ?>
					<details class="acp-coupon__terms">
						<summary><?php esc_html_e( 'Conditions', 'affilinode' ); ?></summary>
						<p><?php echo esc_html( (string) $acp_card['terms'] ); ?></p>
					</details>
				<?php endif; ?>
				<?php if ( ! $acp_amp ) : ?>
					<span class="acp-sr" role="status" aria-live="polite" data-acp-coupon-status></span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<p class="acp-coupons__note"><?php echo esc_html( $acp_ad . ' · ' . __( 'Vouchers are provided by the shops; conditions of the shop apply.', 'affilinode' ) ); ?></p>
</section>
