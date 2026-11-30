<?php
/**
 * Karussell für Listen und Raster (#80): view="carousel" bzw. template="carousel" an [affilinode_list],
 * [affilinode_products], [affilinode_amazon_list], [affilinode_deals] und [affilinode_context].
 *
 * Nach dem APG-Muster „Carousel“ (https://www.w3.org/WAI/ARIA/apg/patterns/carousel/): ein Bereich (role="region",
 * aria-roledescription „Karussell“, Name = Listentitel), die Knöpfe stehen vor den Folien und damit zuerst in der
 * Lesereihenfolge – mit automatischem Wechsel zuerst der Knopf zum Anhalten –, jede Folie ist eine Gruppe
 * („Folie“, „2 von 8“). Wohin es geht, sagt eine Statuszeile für Screenreader (nur nach Knopf oder Taste, nie
 * während des automatischen Wechsels).
 *
 * Ohne JavaScript ist es eine waagerecht scrollbare Reihe mit Scroll-Snap: Alle Karten sind da und per Tab, Wischen
 * oder Scrollen erreichbar, die Knöpfe bleiben verborgen. carousel.js blendet sie ein und steuert Knöpfe, Tasten
 * und den optionalen Wechsel. Kein Wechsel ohne autoplay, nie mit „Bewegung reduzieren“.
 *
 * Auf AMP-Seiten (#78) bleibt es bei der scrollbaren Reihe: ohne Knöpfe, ohne Wechsel und ohne
 * aria-roledescription (das AMP nicht erlaubt) – Bereich und Folien behalten ihre Namen.
 *
 * Überschreibbar im Theme: {theme}/affilinode/list-carousel.php
 *
 * @var array<int, array>          $entries  Einträge: item, position, badge, note.
 * @var int                        $columns  Sichtbare Karten auf breiten Flächen (2–4).
 * @var bool                       $ranking  Platznummern anzeigen.
 * @var string                     $label    Name des Karussells (Listentitel oder „Produkte“).
 * @var int|null                   $autoplay Sekunden je automatischem Wechsel, 0 = aus.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_amp   = Amp::is_request();
$acp_cols  = max( 2, min( 4, (int) $columns ) );
$acp_count = count( (array) $entries );
$acp_auto  = $acp_amp ? 0 : max( 0, (int) ( $autoplay ?? 0 ) );
$acp_id    = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'acp-carousel-' ) : 'acp-carousel-' . substr( md5( uniqid( '', true ) ), 0, 8 );
$acp_sizes = sprintf( '(max-width: 640px) 85vw, (max-width: 1024px) 45vw, %dpx', (int) ceil( 1140 / $acp_cols ) );
?>
<div
	class="acp-carousel acp-carousel--c<?php echo (int) $acp_cols; ?>"
	id="<?php echo esc_attr( $acp_id ); ?>"
	role="region"
	<?php if ( ! $acp_amp ) : ?>
		aria-roledescription="<?php echo esc_attr__( 'carousel', 'affilinode' ); ?>"
	<?php endif; ?>
	aria-label="<?php echo esc_attr( (string) $label ); ?>"
	data-acp-carousel
	<?php if ( $acp_auto > 0 ) : ?>
		data-acp-autoplay="<?php echo (int) $acp_auto; ?>"
	<?php endif; ?>
	data-acp-status-text="<?php echo esc_attr( /* translators: 1: first visible product, 2: last visible product, 3: number of products */ __( 'Products %1$s to %2$s of %3$s', 'affilinode' ) ); ?>"
>
	<?php if ( ! $acp_amp ) : ?>
	<div class="acp-carousel__controls" hidden>
		<?php if ( $acp_auto > 0 ) : ?>
			<button
				type="button"
				class="acp-carousel__btn acp-carousel__rotation"
				data-acp-rotation
				aria-label="<?php esc_attr_e( 'Stop automatic slide show', 'affilinode' ); ?>"
				data-acp-label-stop="<?php esc_attr_e( 'Stop automatic slide show', 'affilinode' ); ?>"
				data-acp-label-start="<?php esc_attr_e( 'Start automatic slide show', 'affilinode' ); ?>"
			><?php echo wp_kses( View::icon( 'pause' ) . View::icon( 'play' ), View::allowed_html() ); ?></button>
		<?php endif; ?>
		<button type="button" class="acp-carousel__btn acp-carousel__prev" data-acp-prev aria-controls="<?php echo esc_attr( $acp_id . '-slides' ); ?>" aria-label="<?php esc_attr_e( 'Previous products', 'affilinode' ); ?>"><?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?></button>
		<button type="button" class="acp-carousel__btn acp-carousel__next" data-acp-next aria-controls="<?php echo esc_attr( $acp_id . '-slides' ); ?>" aria-label="<?php esc_attr_e( 'Next products', 'affilinode' ); ?>"><?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?></button>
	</div>
	<?php endif; ?>
	<div class="acp-carousel__track" id="<?php echo esc_attr( $acp_id . '-slides' ); ?>">
		<?php foreach ( (array) $entries as $acp_index => $acp_entry ) : ?>
			<div
				class="acp-carousel__slide"
				role="group"
				<?php if ( ! $acp_amp ) : ?>
					aria-roledescription="<?php echo esc_attr__( 'slide', 'affilinode' ); ?>"
				<?php endif; ?>
				aria-label="<?php echo esc_attr( sprintf( /* translators: 1: number of the slide, 2: number of slides */ __( '%1$s of %2$s', 'affilinode' ), number_format_i18n( $acp_index + 1 ), number_format_i18n( $acp_count ) ) ); ?>"
			>
				<?php
				$renderer->part(
					'product-card',
					array(
						'item'    => $acp_entry['item'],
						'entry'   => $acp_entry + array( 'ranking' => $ranking ),
						'in_list' => true,
						'ctx'     => array(
							'sizes'    => $acp_sizes,
							'position' => $acp_entry['position'] ?? $acp_index + 1,
						) + $ctx,
					)
				);
				?>
			</div>
		<?php endforeach; ?>
	</div>
	<p class="acp-sr" aria-live="polite" aria-atomic="true" data-acp-status></p>
</div>
