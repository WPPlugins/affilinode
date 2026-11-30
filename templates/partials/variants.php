<?php
/**
 * Varianten-Wähler (Farben, Speichergrößen …).
 *
 * Elternprodukt (alt): nur mit [affilinode_product … variants="1"]. Jede Variante führt direkt zu ihrem günstigsten
 * Angebot, ohne JavaScript, damit er auch aus dem Seiten-Cache heraus funktioniert.
 *
 * Modellprodukt (docs/modellprodukte.md): automatisch (variants="0" schaltet ihn ab). Die Linkliste bleibt ohne
 * JavaScript und auf AMP-Seiten; mit JavaScript (assets/js/variants.js) macht daraus Chips je Achse (Farbe mit
 * Farbpunkt, Speicher …), die Bild und Kaufbereich umschalten. Den Kaufbereich je Variante liefert das Template
 * schon fertig mit (<template data-acp-buy>, gleiche Bausteine wie die Box) – es wird nichts nachgeladen.
 *
 * @var array                      $product  Produkt aus der API (mit variants, lowestVariant, variantAxes).
 * @var array                      $item     Anzeige-Modell.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Assets;
use AffiliateCentral\Presenter;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_variants = is_array( $product['variants'] ?? null ) ? $product['variants'] : array();
if ( empty( $ctx['variants'] ) || ! $acp_variants ) {
	return;
}
$acp_model = Presenter::is_model( $product ) && ! empty( $item['variant_items'] ) && ! Amp::is_request();

if ( $acp_model ) {
	// Nur die Varianten, die das Presenter-Item kennt (die ersten Presenter::MAX_VARIANTS), in Reihenfolge der Pflege
	$acp_entries = array();
	foreach ( $acp_variants as $acp_v ) {
		if ( isset( $item['variant_items'][ (string) ( $acp_v['id'] ?? '' ) ] ) ) {
			$acp_entries[] = $acp_v;
		}
	}
} else {
	$acp_own     = array(
		'id'        => $product['id'],
		'label'     => $product['variantLabel'] ?? null,
		'title'     => $product['title'],
		'price'     => null,
		'available' => true,
		'url'       => null,
		'current'   => true,
	);
	$acp_entries = array_merge( array( $acp_own ), $acp_variants );
}
$acp_lowest = $product['lowestVariant'] ?? null;

// Daten für den Wähler (JavaScript): Achsen mit Werten, je Variante Werte, Preis (Zahl) und Bild
$acp_payload = array();
if ( $acp_model ) {
	$acp_axes = array();
	foreach ( (array) ( $product['variantAxes'] ?? array() ) as $acp_axis ) {
		$acp_values   = array();
		$acp_swatches = array();
		foreach ( (array) ( $acp_axis['values'] ?? array() ) as $acp_value ) {
			$acp_values[] = (string) ( $acp_value['value'] ?? '' );
			// Farbfeld aus der normalisierten Farbe der API (Hex, bei Kombinationen zwei Hex; Mehrfarbig/Transparent als Marke)
			$acp_color = is_array( $acp_value['color'] ?? null ) ? $acp_value['color'] : null;
			if ( $acp_color ) {
				$acp_hexes = array_values(
					array_filter(
						array_map( 'strval', (array) ( $acp_color['hexes'] ?? ( isset( $acp_color['hex'] ) ? array( $acp_color['hex'] ) : array() ) ) ),
						static function ( $h ) {
							return (bool) preg_match( '/^#[0-9a-fA-F]{6}$/', $h );
						}
					)
				);
				$acp_ckey  = (string) ( $acp_color['key'] ?? '' );
				if ( $acp_hexes ) {
					$acp_swatches[ (string) ( $acp_value['value'] ?? '' ) ] = implode( ',', array_slice( $acp_hexes, 0, 2 ) );
				} elseif ( in_array( $acp_ckey, array( 'multicolor', 'transparent' ), true ) ) {
					$acp_swatches[ (string) ( $acp_value['value'] ?? '' ) ] = $acp_ckey;
				}
			}
		}
		$acp_axes[] = array(
			'key'      => (string) ( $acp_axis['key'] ?? '' ),
			'label'    => (string) ( $acp_axis['label'] ?? '' ),
			'values'   => $acp_values,
			'swatches' => (object) $acp_swatches,
		);
	}
	$acp_map = array();
	foreach ( $acp_entries as $acp_v ) {
		$acp_vitem = $item['variant_items'][ (string) $acp_v['id'] ];
		$acp_vaxes = array();
		foreach ( (array) ( $acp_v['axes'] ?? array() ) as $acp_a ) {
			$acp_vaxes[ (string) ( $acp_a['key'] ?? '' ) ] = (string) ( $acp_a['value'] ?? '' );
		}
		// Ohne Achsenwerte dient die Bezeichnung als einzige Achse „Variante“
		if ( ! $acp_vaxes && ! empty( $acp_v['label'] ) ) {
			$acp_vaxes['label'] = (string) $acp_v['label'];
		}
		$acp_map[ (string) $acp_v['id'] ] = array(
			'axes'      => $acp_vaxes,
			'label'     => (string) ( $acp_v['label'] ?? $acp_v['title'] ?? '' ),
			'available' => ! empty( $acp_vitem['purchasable'] ),
			'amount'    => ! empty( $acp_vitem['best']['price']['amount'] ) ? (float) $acp_vitem['best']['price']['amount'] : null,
			// Als Daten, nicht als HTML: variants.js baut das <img> per DOM aus der geprüften Adresse
			'image'     => View::img_data(
				$acp_vitem['product']['images'][0] ?? null,
				array(
					'sizes' => '(max-width: 640px) 90vw, 260px',
					'alt'   => (string) ( $acp_vitem['product']['images'][0]['alt'] ?? '' ) !== '' ? (string) $acp_vitem['product']['images'][0]['alt'] : (string) $product['title'],
				)
			),
		);
	}
	// Ohne Achsen aus dem Datenblatt: die Bezeichnungen der Varianten als eine Achse
	if ( ! $acp_axes ) {
		$acp_labels = array();
		foreach ( $acp_map as $acp_d ) {
			if ( isset( $acp_d['axes']['label'] ) ) {
				$acp_labels[] = $acp_d['axes']['label'];
			}
		}
		if ( count( $acp_labels ) === count( $acp_map ) ) {
			$acp_axes[] = array(
				'key'    => 'label',
				'label'  => '',
				'values' => $acp_labels,
			);
		}
	}
	$acp_payload = array(
		'axes'        => $acp_axes,
		'variants'    => $acp_map,
		'from'        => __( 'from', 'affilinode' ),
		'range'       => is_array( $product['priceRange'] ?? null ),
		'label'       => __( 'Choose a variant', 'affilinode' ),
		'reset'       => __( 'Clear selection', 'affilinode' ),
		'unavailable' => __( 'not available', 'affilinode' ),
	);
	if ( ! $acp_payload['axes'] ) {
		$acp_model = false; // nichts zum Wählen – nur die Linkliste
	} elseif ( ! Amp::is_request() && class_exists( Assets::class ) && function_exists( 'wp_enqueue_script' ) ) {
		Assets::enqueue_parts( array( 'variants' ) );
	}
}
?>
<div class="acp-variants<?php echo $acp_model ? ' acp-variants--model' : ''; ?>"<?php echo $acp_model ? ' data-acp-variants="' . esc_attr( (string) wp_json_encode( $acp_payload ) ) . '"' : ''; ?>>
	<?php if ( is_array( $acp_lowest ) && ! empty( $acp_lowest['price']['formatted'] ) ) : ?>
		<p class="acp-variants__from">
			<?php
			echo esc_html(
				$acp_lowest['label']
					/* translators: 1: price, 2: variant */
					? sprintf( __( 'from %1$s (%2$s)', 'affilinode' ), $acp_lowest['price']['formatted'], $acp_lowest['label'] )
					/* translators: %s: price */
					: sprintf( __( 'from %s', 'affilinode' ), $acp_lowest['price']['formatted'] )
			);
			?>
		</p>
	<?php endif; ?>
	<ul class="acp-variants__list" aria-label="<?php esc_attr_e( 'Variants', 'affilinode' ); ?>">
		<?php foreach ( $acp_entries as $acp_v ) : ?>
			<?php $acp_label = ! empty( $acp_v['label'] ) ? $acp_v['label'] : ( $acp_v['title'] ?? '' ); ?>
			<li>
				<?php if ( ! empty( $acp_v['current'] ) ) : ?>
					<span class="acp-variant is-current" aria-current="true"><?php echo esc_html( $acp_label ); ?></span>
				<?php elseif ( ! empty( $acp_v['url'] ) && ! empty( $acp_v['available'] ) ) : ?>
					<?php
					// Wie ein Angebot verlinken: gleiche Awin-Zuordnung, gleiches Klick-Tracking wie jeder CTA.
					$acp_offer = array(
						'url'     => $acp_v['url'],
						'shop'    => array(
							'name' => (string) ( $acp_v['shopName'] ?? '' ),
							'type' => (string) ( $acp_v['shopType'] ?? '' ),
						),
						'price'   => is_array( $acp_v['price'] ?? null ) ? $acp_v['price'] : array( 'amount' => 0, 'currency' => '' ),
						'_stale'  => empty( $acp_v['price'] ),
						'country' => (string) ( $ctx['country'] ?? '' ),
					);
					$acp_item  = array(
						'product'  => array(
							'id'    => $acp_v['id'],
							'title' => $acp_v['title'],
						),
						'replaced' => false,
					);
					?>
					<a class="acp-variant"<?php View::print_attrs( View::link_attr_list( $acp_offer, $ctx, $acp_item ) ); ?>>
						<span><?php echo esc_html( $acp_label ); ?></span>
						<?php if ( ! empty( $acp_v['price']['formatted'] ) ) : ?>
							<span class="acp-variant__price"><?php echo esc_html( $acp_v['price']['formatted'] ); ?></span>
						<?php endif; ?>
					</a>
				<?php else : ?>
					<span class="acp-variant is-unavailable"><?php echo esc_html( $acp_label ); ?> <span class="acp-sr"><?php esc_html_e( 'not available', 'affilinode' ); ?></span></span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( $acp_model ) : ?>
		<?php foreach ( $acp_entries as $acp_v ) : ?>
			<template data-acp-buy="<?php echo esc_attr( (string) $acp_v['id'] ); ?>">
				<?php $renderer->part( 'partials/box-buy', array( 'item' => $item['variant_items'][ (string) $acp_v['id'] ], 'ctx' => $ctx ) ); ?>
			</template>
		<?php endforeach; ?>
	<?php endif; ?>
</div>
