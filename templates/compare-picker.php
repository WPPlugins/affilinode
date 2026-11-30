<?php
/**
 * Vergleichswähler – [affilinode_compare_picker type="smartphone" max="5" ids="" title=""].
 *
 * Suchfeld mit Trefferliste, gewählte Produkte als entfernbare Chips und darunter die Vergleichstabelle
 * ([affilinode_compare]). Ohne JavaScript bleibt die serverseitig gerenderte Tabelle der vorgewählten Produkte.
 *
 * @var array                      $config   Konfiguration für assets/js/compare-picker.js.
 * @var string                     $title    Überschrift (optional).
 * @var string                     $table    Serverseitig gerenderte Tabelle der vorgewählten Produkte.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_id = View::uid( 'acp-picker' );
?>
<section class="acp-picker" data-acp-picker="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>"<?php echo '' !== $title ? ' aria-labelledby="' . esc_attr( $acp_id ) . '-t"' : ' aria-label="' . esc_attr__( 'Compare products', 'affilinode' ) . '"'; ?>>
	<?php if ( '' !== $title ) : ?>
		<h2 class="acp-list__title" id="<?php echo esc_attr( $acp_id ); ?>-t"><?php echo esc_html( $title ); ?></h2>
	<?php endif; ?>
	<?php if ( ! Amp::is_request() ) : // AMP (#78): Suche und Auswahl brauchen compare-picker.js – dort nur der voreingestellte Vergleich. ?>
	<div class="acp-picker__search">
		<label class="acp-sr" for="<?php echo esc_attr( $acp_id ); ?>-q"><?php esc_html_e( 'Search product', 'affilinode' ); ?></label>
		<input class="acp-picker__input" id="<?php echo esc_attr( $acp_id ); ?>-q" type="search" autocomplete="off"
			placeholder="<?php echo esc_attr( (string) $config['texts']['placeholder'] ); ?>"
			aria-controls="<?php echo esc_attr( $acp_id ); ?>-r">
		<ul class="acp-picker__results" id="<?php echo esc_attr( $acp_id ); ?>-r" hidden></ul>
	</div>
	<ul class="acp-picker__chips" aria-label="<?php esc_attr_e( 'In the comparison', 'affilinode' ); ?>"></ul>
	<p class="acp-picker__status" role="status" aria-live="polite"></p>
	<?php endif; ?>
	<div class="acp-picker__table"><?php echo wp_kses( (string) $table, View::allowed_html(), View::protocols() ); ?></div>
</section>
