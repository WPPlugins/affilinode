<?php
/**
 * Bannerbox (#170) – [affilinode_banner id="…" shop="…" program="…" network="…" format="…" max_width="…"].
 *
 * Auslieferung cdn: Bild von unserem CDN als <picture> – je Breite eine <source> (absteigend, ab Fensterbreite =
 * Bannerbreite + Rand), als <img> die schmalste Variante; mit Maßen, lazy, responsiv (frontend.css .acp img). Bis zum
 * Klick lädt nichts von Dritten. Auf AMP-Seiten nur das <img> der gewählten Variante (das AMP-Plugin macht amp-img
 * daraus), ohne eigenes CSS.
 *
 * Auslieferung network: Platzhalter in der Größe der gewählten Variante mit Hinweis auf die Datenübertragung, Knopf
 * „Banner laden“ (erst mit JavaScript sichtbar) und einem Textlink zum Klick-Link – ohne JavaScript bleibt es dabei,
 * ohne Anfrage an Dritte. Original-Bild bzw. -Code stehen nur in data-acp-banner-variants; assets/js/banners.js setzt
 * sie nach Einwilligung ein (Code nur in einem iframe mit sandbox). Auf AMP-Seiten nie (Banners::choose()).
 *
 * Überschreibbar im Theme: {theme}/affilinode/banner.php – banners.js braucht data-acp-banner am <figure>,
 * data-acp-banner-variants, data-acp-banner-slot, data-acp-banner-load und den Textlink mit data-acp-banner-link.
 *
 * @var array                      $banner   Modell: banner (publicBanner), candidates (Banners::candidates()), network,
 *                                           label, consent (click|direct).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Banners;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_b      = (array) ( $banner['banner'] ?? array() );
$acp_list   = array_values( (array) ( $banner['candidates'] ?? array() ) );
$acp_chosen = $acp_list[0] ?? null;
if ( null === $acp_chosen ) {
	return;
}
$acp_amp     = Amp::is_request();
$acp_name    = (string) ( $acp_b['name'] ?? '' );
$acp_label   = (string) ( $banner['label'] ?? __( 'Ad', 'affilinode' ) );
$acp_network = 'network' === ( $acp_b['delivery'] ?? '' );
$acp_attrs   = Banners::link_attrs( $acp_b, $acp_chosen, (array) $ctx );
$acp_link    = '' !== $acp_attrs['href'];
?>
<?php if ( ! $acp_network ) : ?>
	<?php
	// Schmalste Variante als <img>, die breiteren als <source> davor (absteigend)
	$acp_narrow = $acp_amp ? $acp_chosen : $acp_list[ count( $acp_list ) - 1 ];
	$acp_img    = View::img(
		array(
			'url'    => (string) $acp_narrow['url'],
			'width'  => (int) $acp_narrow['width'],
			'height' => (int) $acp_narrow['height'],
		),
		array(
			'alt'   => $acp_name,
			'class' => 'acp-banner__img',
		)
	);
	?>
	<figure class="acp-banner acp-banner--cdn"<?php echo $acp_amp ? '' : ' data-acp-banner="' . esc_attr( (string) $acp_b['id'] ) . '"'; ?>>
		<?php if ( $acp_link ) : ?>
			<a class="acp-banner__link"<?php View::print_attrs( $acp_attrs ); ?>>
		<?php endif; ?>
		<?php if ( $acp_amp || 1 === count( $acp_list ) ) : ?>
			<?php echo wp_kses( $acp_img, View::allowed_html(), View::protocols() ); ?>
		<?php else : ?>
			<picture>
				<?php foreach ( array_slice( $acp_list, 0, -1 ) as $acp_v ) : ?>
					<?php echo wp_kses( '<source media="' . esc_attr( Banners::media( (int) $acp_v['width'] ) ) . '" srcset="' . View::url( (string) $acp_v['url'] ) . '" width="' . (int) $acp_v['width'] . '" height="' . (int) $acp_v['height'] . '">', array( 'source' => array( 'media' => true, 'srcset' => true, 'width' => true, 'height' => true ) ), View::protocols() ); ?>
				<?php endforeach; ?>
				<?php echo wp_kses( $acp_img, View::allowed_html(), View::protocols() ); ?>
			</picture>
		<?php endif; ?>
		<?php if ( $acp_link ) : ?>
			<?php if ( ! empty( $ctx['new_tab'] ) ) : ?>
				<span class="acp-sr"><?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span>
			<?php endif; ?>
			</a>
		<?php endif; ?>
		<figcaption class="acp-banner__label"><span class="acp-ad"><?php echo esc_html( $acp_label ); ?></span></figcaption>
	</figure>
<?php else : ?>
	<?php
	$acp_w = (int) $acp_chosen['width'];
	$acp_h = (int) $acp_chosen['height'];
	?>
	<figure class="acp-banner acp-banner--network" data-acp-banner="<?php echo esc_attr( (string) $acp_b['id'] ); ?>" data-acp-banner-name="<?php echo esc_attr( $acp_name ); ?>" data-acp-banner-consent="<?php echo esc_attr( (string) ( $banner['consent'] ?? 'click' ) ); ?>" data-acp-banner-variants="<?php echo esc_attr( (string) wp_json_encode( Banners::script_variants( $acp_b, $acp_list, (array) $ctx ) ) ); ?>">
		<div class="acp-banner__slot" data-acp-banner-slot style="<?php echo esc_attr( 'width:' . $acp_w . 'px;aspect-ratio:' . $acp_w . '/' . $acp_h ); ?>">
			<div class="acp-banner__ph">
				<p class="acp-banner__consent">
					<?php
					/* translators: %s: name of the affiliate network, e.g. Awin */
					echo esc_html( sprintf( __( 'This banner is loaded from %s. Your browser then transfers data (e.g. your IP address) to the affiliate network.', 'affilinode' ), (string) $banner['network'] ) );
					?>
				</p>
				<button type="button" class="acp-btn acp-btn--soft acp-banner__load" data-acp-banner-load hidden><?php esc_html_e( 'Load banner', 'affilinode' ); ?></button>
				<?php if ( $acp_link ) : ?>
					<a class="acp-banner__text" data-acp-banner-link<?php View::print_attrs( $acp_attrs ); ?>>
						<?php echo esc_html( $acp_name ); ?>
						<?php if ( ! empty( $ctx['new_tab'] ) ) : ?>
							<span class="acp-sr"><?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span>
						<?php endif; ?>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<figcaption class="acp-banner__label"><span class="acp-ad"><?php echo esc_html( $acp_label ); ?></span></figcaption>
	</figure>
<?php endif; ?>
