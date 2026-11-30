<?php
/**
 * Folgekosten (#112) – [affilinode_energy id="…" compare="…" years="5" price="…"].
 *
 * Je Produkt die Verbrauchswerte des EU-Energielabels, Strom (und Wasser) pro Jahr, die Kosten pro Jahr und für den
 * Zeitraum; mit zweitem Produkt ein Vergleichssatz („In 5 Jahren rund 120 € weniger Stromkosten als …“). Die Annahmen
 * stehen immer sichtbar da; das Formular zum Ändern zeigt assets/js/energy.js (ohne JavaScript bleibt es verborgen,
 * die Zahlen gelten dann für die Standardannahmen). Ohne Affiliate-Links, außer dem optionalen Button ($offer).
 *
 * Überschreibbar im Theme: {theme}/affilinode/energy.php – die Elemente mit data-acp-out füllt energy.js.
 *
 * @var array                      $energy   Energy::model() + title, show_title.
 * @var int                        $heading  Ebene der Überschrift (2 oder 3).
 * @var array|null                 $item     Anzeige-Modell des Hauptprodukts (nur mit Button).
 * @var array|null                 $offer    Bestes Angebot für den Button (null = kein Button).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Energy;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_cols = (array) ( $energy['cols'] ?? array() );
if ( ! $acp_cols ) {
	return;
}
$acp_id     = View::uid( 'acp-energy' );
$acp_level  = 3 === (int) $heading ? 'h3' : 'h2';
$acp_title  = (string) ( $energy['title'] ?? '' );
$acp_show   = ! empty( $energy['show_title'] );
$acp_kind   = (string) $energy['kind'];
$acp_text   = (array) $energy['text'];
$acp_assume = (array) $energy['assume'];
$acp_water  = ! empty( $energy['water'] );
// Eingabefelder: Name => Beschriftung, Einheit, Wert, min, max, step
$acp_inputs = array();
if ( 'cycles' === $acp_kind ) {
	$acp_inputs['cycles'] = array( __( 'Cycles per week', 'affilinode' ), '', $acp_assume['cycles'], Energy::CYCLES['min'], Energy::CYCLES['max'], '0.1' );
} elseif ( 'hours' === $acp_kind ) {
	$acp_inputs['hours'] = array( __( 'Hours of use per day', 'affilinode' ), 'h', $acp_assume['hours'], Energy::HOURS['min'], Energy::HOURS['max'], '0.1' );
}
$acp_inputs['price'] = array( __( 'Electricity price', 'affilinode' ), 'ct/kWh', $acp_assume['price'], Energy::PRICE['min'], Energy::PRICE['max'], '0.1' );
if ( $acp_water ) {
	$acp_inputs['water'] = array( __( 'Water price incl. waste water', 'affilinode' ), '€/m³', $acp_assume['water'], Energy::WATER['min'], Energy::WATER['max'], '0.01' );
}
$acp_inputs['years'] = array( __( 'Period in years', 'affilinode' ), '', $acp_assume['years'], Energy::YEARS['min'], Energy::YEARS['max'], '1' );
?>
<section class="acp-energy<?php echo count( $acp_cols ) > 1 ? ' acp-energy--compare' : ''; ?>" data-acp-energy="<?php echo esc_attr( (string) wp_json_encode( $energy['config'] ) ); ?>"<?php echo $acp_show ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( $acp_title ) . '"'; ?>>
	<?php if ( $acp_show ) : ?>
		<<?php echo esc_attr( $acp_level ); ?> class="acp-energy__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></<?php echo esc_attr( $acp_level ); ?>>
	<?php endif; ?>
	<div class="acp-energy__cols">
		<?php foreach ( $acp_cols as $acp_i => $acp_col ) : ?>
			<div class="acp-energy__col" data-acp-col="<?php echo (int) $acp_i; ?>">
				<p class="acp-energy__name"><?php echo esc_html( (string) $acp_col['title'] ); ?></p>
				<ul class="acp-energy__facts" role="list">
					<?php if ( is_array( $acp_col['class'] ) ) : ?>
						<li class="acp-energy__class"><?php echo esc_html( $acp_col['class']['label'] . ': ' . $acp_col['class']['value'] ); ?></li>
					<?php endif; ?>
					<?php foreach ( (array) $acp_col['facts'] as $acp_fact ) : ?>
						<li><?php echo esc_html( $acp_fact['label'] . ': ' . $acp_fact['value'] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<dl class="acp-energy__costs">
					<div class="acp-energy__row">
						<dt><?php esc_html_e( 'Electricity per year', 'affilinode' ); ?></dt>
						<dd><span data-acp-out="kwh"><?php echo esc_html( $acp_col['text']['kwh'] ); ?></span> · <span data-acp-out="power"><?php echo esc_html( $acp_col['text']['power'] ); ?></span></dd>
					</div>
					<?php if ( '' !== $acp_col['text']['m3'] ) : ?>
						<div class="acp-energy__row">
							<dt><?php esc_html_e( 'Water per year', 'affilinode' ); ?></dt>
							<dd><span data-acp-out="m3"><?php echo esc_html( $acp_col['text']['m3'] ); ?></span> · <span data-acp-out="water"><?php echo esc_html( $acp_col['text']['water'] ); ?></span></dd>
						</div>
					<?php endif; ?>
					<div class="acp-energy__row is-sum">
						<dt><?php esc_html_e( 'Per year', 'affilinode' ); ?></dt>
						<dd data-acp-out="year"><?php echo esc_html( $acp_col['text']['year'] ); ?></dd>
					</div>
					<div class="acp-energy__row is-total">
						<dt data-acp-out="in-years"><?php echo esc_html( $acp_text['in_years'] ); ?></dt>
						<dd data-acp-out="total"><?php echo esc_html( $acp_col['text']['total'] ); ?></dd>
					</div>
				</dl>
			</div>
		<?php endforeach; ?>
	</div>
	<?php if ( '' !== (string) $energy['verdict'] ) : ?>
		<p class="acp-energy__verdict" data-acp-out="verdict" role="status"><?php echo esc_html( (string) $energy['verdict'] ); ?></p>
	<?php endif; ?>
	<div class="acp-energy__assume">
		<p class="acp-energy__assume-title"><?php esc_html_e( 'Assumptions', 'affilinode' ); ?></p>
		<ul class="acp-energy__assume-list" role="list">
			<?php if ( 'annual' === $acp_kind ) : ?>
				<li><?php esc_html_e( 'Continuous operation, 365 days a year (as on the EU energy label)', 'affilinode' ); ?></li>
			<?php elseif ( 'cycles' === $acp_kind ) : ?>
				<?php /* translators: %s: number of cycles per week, e.g. 4.2 */ ?>
				<li><?php echo wp_kses( sprintf( __( '%s cycles per week, 52 weeks a year', 'affilinode' ), '<span data-acp-out="a-cycles">' . esc_html( $acp_text['cycles'] ) . '</span>' ), array( 'span' => array( 'data-acp-out' => true ) ) ); ?></li>
			<?php else : ?>
				<?php /* translators: %s: hours per day, e.g. 4 */ ?>
				<li><?php echo wp_kses( sprintf( __( '%s hours of use per day, 365 days a year', 'affilinode' ), '<span data-acp-out="a-hours">' . esc_html( $acp_text['hours'] ) . '</span>' ), array( 'span' => array( 'data-acp-out' => true ) ) ); ?></li>
			<?php endif; ?>
			<?php /* translators: %s: electricity price in cents per kWh, e.g. 35 */ ?>
			<li><?php echo wp_kses( sprintf( __( 'Electricity price %s ct/kWh', 'affilinode' ), '<span data-acp-out="a-price">' . esc_html( $acp_text['price'] ) . '</span>' ), array( 'span' => array( 'data-acp-out' => true ) ) ); ?></li>
			<?php if ( $acp_water ) : ?>
				<?php /* translators: %s: water price in euros per cubic metre, e.g. 4.50 */ ?>
				<li><?php echo wp_kses( sprintf( __( 'Water price %s €/m³ incl. waste water', 'affilinode' ), '<span data-acp-out="a-water">' . esc_html( $acp_text['water'] ) . '</span>' ), array( 'span' => array( 'data-acp-out' => true ) ) ); ?></li>
			<?php endif; ?>
			<li data-acp-out="a-years"><?php echo esc_html( $acp_text['years'] ); ?></li>
		</ul>
		<?php if ( ! Amp::is_request() ) : // AMP (#78): ohne energy.js bleibt es bei den Standardannahmen – kein Formular. ?>
		<form class="acp-energy__form" hidden>
			<fieldset>
				<legend><?php esc_html_e( 'Change assumptions', 'affilinode' ); ?></legend>
				<?php foreach ( $acp_inputs as $acp_name => $acp_input ) : ?>
					<?php $acp_field = $acp_id . '-' . $acp_name; ?>
					<label class="acp-energy__field" for="<?php echo esc_attr( $acp_field ); ?>">
						<span><?php echo esc_html( $acp_input[0] ); ?></span>
						<span class="acp-energy__input">
							<input id="<?php echo esc_attr( $acp_field ); ?>" name="<?php echo esc_attr( $acp_name ); ?>" type="number" inputmode="decimal" min="<?php echo esc_attr( (string) $acp_input[3] ); ?>" max="<?php echo esc_attr( (string) $acp_input[4] ); ?>" step="<?php echo esc_attr( $acp_input[5] ); ?>" value="<?php echo esc_attr( (string) $acp_input[2] ); ?>">
							<?php if ( '' !== $acp_input[1] ) : ?>
								<span class="acp-energy__unit"><?php echo esc_html( $acp_input[1] ); ?></span>
							<?php endif; ?>
						</span>
					</label>
				<?php endforeach; ?>
			</fieldset>
		</form>
		<?php endif; ?>
	</div>
	<p class="acp-energy__source">
		<?php
		if ( ! empty( $energy['rough'] ) ) {
			esc_html_e( 'Rough estimate: rated power from the data sheet at full load – actual consumption is usually lower.', 'affilinode' );
		} else {
			esc_html_e( 'Consumption: EU energy label (EPREL).', 'affilinode' );
		}
		echo ' ';
		esc_html_e( 'Prices are assumptions; without purchase price and without future price changes.', 'affilinode' );
		?>
	</p>
	<?php if ( is_array( $offer ) && is_array( $item ) ) : ?>
		<div class="acp-energy__cta"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
			<?php
			$renderer->part(
				'partials/cta',
				array(
					'offer' => $offer,
					'item'  => $item,
					'ctx'   => $ctx,
					'class' => 'acp-btn--lg',
				)
			);
			$renderer->part(
				'partials/disclaimer',
				array(
					'offers' => array( $offer ),
					'ctx'    => $ctx,
				)
			);
			?>
		</div>
	<?php endif; ?>
</section>
