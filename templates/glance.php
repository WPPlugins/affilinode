<?php
/**
 * „Auf einen Blick“ (#110) – [affilinode_glance id="…" count="6"] und in der Produktbox ([affilinode_product …
 * glance="1"] bzw. Einstellung „‚Auf einen Blick‘ in Produktboxen zeigen“).
 *
 * Kacheln mit Symbol je Feldgruppe, Bezeichnung, Wert samt Einheit und – wo die API einordnet – fünf Stufen für das
 * Perzentil mit Kurztext („besser als 80 % der Smartphones“). Sichtbare Teile sind für Screenreader ausgeblendet; je
 * Kachel steht stattdessen ein ganzer Satz als Text-Alternative (Glance::sr_text()). Ohne Affiliate-Links, außer dem
 * optionalen Button zum besten Angebot ($offer).
 *
 * Überschreibbar im Theme: {theme}/affilinode/glance.php
 *
 * @var array                      $glance   Modell: tiles (Glance::tiles()), title, show_title.
 * @var int                        $heading  Ebene der Überschrift (2 als eigene Box, 3 in der Produktbox).
 * @var array|null                 $item     Anzeige-Modell des Produkts (nur mit Button).
 * @var array|null                 $offer    Bestes Angebot für den Button (null = kein Button).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Glance;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_tiles = (array) ( $glance['tiles'] ?? array() );
if ( ! $acp_tiles ) {
	return;
}
$acp_id    = View::uid( 'acp-glance' );
$acp_level = 3 === (int) $heading ? 'h3' : 'h2';
$acp_title = (string) ( $glance['title'] ?? '' );
$acp_show  = ! empty( $glance['show_title'] );
?>
<section class="acp-glance<?php echo 3 === (int) $heading ? ' acp-glance--box' : ''; ?>"<?php echo $acp_show ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( $acp_title ) . '"'; ?>>
	<?php if ( $acp_show ) : ?>
		<<?php echo esc_attr( $acp_level ); ?> class="acp-glance__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></<?php echo esc_attr( $acp_level ); ?>>
	<?php endif; ?>
	<ul class="acp-glance__tiles" role="list">
		<?php foreach ( $acp_tiles as $acp_tile ) : ?>
			<li class="acp-glance__tile<?php echo $acp_tile['rating'] ? ' has-rating' : ''; ?>" data-acp-field="<?php echo esc_attr( (string) $acp_tile['key'] ); ?>">
				<span class="acp-glance__icon"><?php echo wp_kses( Glance::icon( (string) $acp_tile['icon'] ), View::allowed_html() ); ?></span>
				<span class="acp-glance__body" aria-hidden="true">
					<span class="acp-glance__label"><?php echo esc_html( (string) $acp_tile['label'] ); ?></span>
					<span class="acp-glance__value"><?php echo esc_html( (string) $acp_tile['value'] ); ?></span>
					<?php if ( $acp_tile['rating'] ) : ?>
						<span class="acp-glance__steps" data-tier="<?php echo (int) $acp_tile['rating']['tier']; ?>">
							<?php for ( $acp_i = 1; $acp_i <= Glance::TIERS; $acp_i++ ) : ?>
								<span class="acp-glance__step<?php echo $acp_i <= (int) $acp_tile['rating']['tier'] ? ' is-on' : ''; ?>"></span>
							<?php endfor; ?>
						</span>
						<span class="acp-glance__rank"><?php echo esc_html( (string) $acp_tile['rating']['summary'] ); ?></span>
					<?php endif; ?>
				</span>
				<span class="acp-sr"><?php echo esc_html( (string) $acp_tile['sr'] ); ?></span>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( is_array( $offer ) && is_array( $item ) ) : ?>
		<div class="acp-glance__cta"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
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
