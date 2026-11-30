<?php
/**
 * Tarifrechner als eigene Box – [affilinode_calculator key="…"]. Eingabefelder nur für die Platzhalter des Links; der
 * Button ist ein normaler Link, den assets/js/calculator.js beim Klick mit den Eingaben füllt. Ohne JavaScript
 * führt er auf die Startseite des Vergleichs (Link ohne Platzhalter).
 *
 * Auf AMP-Seiten (#78) läuft calculator.js nicht: Stehen die Platzhalter als ganze Werte in der Query eines
 * https-Links, wird die Box ein GET-Formular, das die Ergebnisse des Anbieters mit den Eingaben in einem neuen Tab
 * öffnet (Calculators::amp_form()); sonst bleibt nur der Button mit dem Link ohne Eingabefelder.
 *
 * Überschreibbar im Theme: {theme}/affilinode/calculator.php
 *
 * @var array    $calc     Eintrag aus Calculators::all() (key, label, provider, category, link).
 * @var string[] $fields   Platzhalter im Link: plz, verbrauch.
 * @var string   $provider Anzeigename des Anbieters.
 * @var string   $category Anzeigename des Bereichs.
 * @var array    $texts    I18n::texts() – Anzeige-Label.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Calculators;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_title    = '' !== $calc['label'] ? $calc['label'] : trim( $category . ' ' . __( 'compare', 'affilinode' ) );
$acp_fallback = (string) preg_replace( '/([?&])[a-z0-9_]+=\[(plz|verbrauch)\]&?/i', '$1', (string) $calc['link'] );
$acp_fallback = rtrim( $acp_fallback, '?&' );
$acp_id       = 'acp-calc-' . sanitize_html_class( (string) $calc['key'] ) . '-' . wp_rand( 1000, 9999 );
$acp_by       = '' !== $provider && 'other' !== $calc['provider'] ? $provider : '';
$acp_amp      = Amp::is_request();
$acp_form     = $acp_amp && $fields ? Calculators::amp_form( (string) $calc['link'] ) : null;
// Eingabefelder ohne Wirkung (AMP ohne Formular) fallen weg
$acp_fields   = $acp_amp && null === $acp_form ? array() : $fields;
$acp_name     = static fn( string $field ): array => null !== $acp_form ? array( 'name' => (string) ( $acp_form['fields'][ $field ] ?? $field ) ) : array();
?>
<div class="acp acp-calc" data-acp-calc="<?php echo esc_attr( (string) $calc['link'] ); ?>">
	<p class="acp-calc__head">
		<span class="acp-ad"><?php echo esc_html( (string) ( $texts['ad_label'] ?? __( 'Ad', 'affilinode' ) ) ); ?></span>
		<?php if ( '' !== $acp_by ) : ?>
			<?php /* translators: %s: provider, e.g. CHECK24 */ ?>
			<span class="acp-calc__by"><?php echo esc_html( sprintf( __( 'Comparison at %s', 'affilinode' ), $acp_by ) ); ?></span>
		<?php endif; ?>
	</p>
	<p class="acp-calc__title"><?php echo esc_html( $acp_title ); ?></p>
	<?php if ( null !== $acp_form ) : ?>
	<form class="acp-calc__form" method="get" action="<?php echo esc_url( $acp_form['action'] ); ?>" target="_blank">
		<?php foreach ( $acp_form['hidden'] as [ $acp_param, $acp_value ] ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $acp_param ); ?>" value="<?php echo esc_attr( $acp_value ); ?>">
		<?php endforeach; ?>
	<?php endif; ?>
	<?php if ( $acp_fields ) : ?>
		<div class="acp-calc__fields">
			<?php if ( in_array( 'plz', $acp_fields, true ) ) : ?>
				<label class="acp-calc__field" for="<?php echo esc_attr( $acp_id ); ?>-plz">
					<span><?php esc_html_e( 'Postcode', 'affilinode' ); ?></span>
					<input id="<?php echo esc_attr( $acp_id ); ?>-plz" data-acp-field="plz"<?php View::print_attrs( $acp_name( 'plz' ) ); ?> type="text" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" autocomplete="postal-code" required>
				</label>
			<?php endif; ?>
			<?php if ( in_array( 'verbrauch', $acp_fields, true ) ) : ?>
				<label class="acp-calc__field" for="<?php echo esc_attr( $acp_id ); ?>-verbrauch">
					<span><?php esc_html_e( 'Consumption (kWh per year)', 'affilinode' ); ?></span>
					<input id="<?php echo esc_attr( $acp_id ); ?>-verbrauch" data-acp-field="verbrauch"<?php View::print_attrs( $acp_name( 'verbrauch' ) ); ?> type="number" min="100" max="200000" step="100" value="<?php echo esc_attr( 'gas' === $calc['category'] ? '12000' : '2500' ); ?>" required>
				</label>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ( null !== $acp_form ) : ?>
		<button class="acp-btn acp-calc__go" type="submit"><?php esc_html_e( 'Compare tariffs', 'affilinode' ); ?></button>
	</form>
	<?php else : ?>
	<a class="acp-btn acp-calc__go" href="<?php echo esc_url( $acp_fallback ); ?>" target="_blank" rel="sponsored nofollow noopener"><?php esc_html_e( 'Compare tariffs', 'affilinode' ); ?></a>
	<?php endif; ?>
	<?php if ( '' !== $acp_by ) : ?>
		<?php /* translators: %s: provider */ ?>
		<p class="acp-calc__note"><?php echo esc_html( sprintf( __( 'Opens the results of %s in a new tab.', 'affilinode' ), $acp_by ) ); ?></p>
	<?php endif; ?>
</div>
