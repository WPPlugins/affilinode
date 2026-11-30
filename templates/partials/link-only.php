<?php
/**
 * „Amazon (nur Link)“: Knopf „Bei Amazon ansehen“ OHNE Preis.
 *
 * Titel, Bild und Preise kommen von den anderen Shops; von Amazon gibt es nur den Link mit der Tracking-ID der Website.
 * Der Eintrag zählt nie für Bestpreis oder Reihenfolge und trägt keinen Preis, kein Bild und keinen Bestand von Amazon.
 * Ein Amazon-Angebot mit Preis (Amazon-Schnittstelle freigeschaltet) ersetzt ihn von selbst.
 *
 * Im Theme überschreibbar: {theme}/affilinode/partials/link-only.php
 *
 * @var array  $item  Anzeige-Modell (item['link_offers']).
 * @var array  $ctx   Darstellungskontext.
 * @var string $class Zusätzliche Klassen des Knopfs.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_links = (array) ( $item['link_offers'] ?? array() );
if ( ! $acp_links ) {
	return;
}
?>
<div class="acp-linkonly">
	<?php foreach ( $acp_links as $acp_i => $acp_offer ) : ?>
		<a class="acp-btn acp-btn--linkonly <?php echo esc_attr( $class ?? '' ); ?>"<?php View::print_attrs( View::link_attr_list( $acp_offer, array( 'position' => $acp_i + 1 ) + (array) $ctx, $item ) ); ?>><span><?php echo esc_html( View::link_only_label( $acp_offer ) ); ?></span><?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?></a>
	<?php endforeach; ?>
</div>
