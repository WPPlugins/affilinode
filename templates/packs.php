<?php
/**
 * Packungsgrößen (#121) – [affilinode_packs id="…" sort="quantity|unit" only_available="1"] und unter der Produktbox
 * ([affilinode_product … packs_box="1"] bzw. Einstellung „Packungsgrößen unter Produktboxen zeigen“).
 *
 * Je Packungsgröße eine Zeile: Name („Einzeln“, „3er-Pack“), Gesamtpreis, Stückpreis, Ersparnis je Stück gegenüber dem
 * günstigsten Einzelstück, Shop und Button zum günstigsten kaufbaren Angebot dieser Größe. Der günstigste Stückpreis
 * ist hervorgehoben („Bester Stückpreis“). Größen ohne kaufbares Angebot stehen ohne Preis und Button da.
 *
 * Überschreibbar im Theme: {theme}/affilinode/packs.php
 *
 * @var array                      $packs    Modell: sizes (Packs::view()), title, show_title.
 * @var int                        $heading  Ebene der Überschrift (2 als eigene Box, 3 unter der Produktbox).
 * @var array                      $item     Anzeige-Modell des Produkts (Tracking, Klickstatistik).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_sizes = (array) ( $packs['sizes'] ?? array() );
if ( ! $acp_sizes ) {
	return;
}
$acp_id     = View::uid( 'acp-packs' );
$acp_level  = 3 === (int) $heading ? 'h3' : 'h2';
$acp_title  = (string) ( $packs['title'] ?? '' );
$acp_show   = ! empty( $packs['show_title'] );
$acp_offers = array_values( array_filter( array_column( $acp_sizes, 'offer' ) ) );
?>
<section class="acp-packs<?php echo 3 === (int) $heading ? ' acp-packs--box' : ''; ?>"<?php echo $acp_show ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( $acp_title ) . '"'; ?><?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<?php if ( $acp_show ) : ?>
		<<?php echo esc_attr( $acp_level ); ?> class="acp-packs__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></<?php echo esc_attr( $acp_level ); ?>>
	<?php endif; ?>
	<ul class="acp-packs__list" role="list">
		<?php foreach ( $acp_sizes as $acp_size ) : ?>
			<?php $acp_offer = is_array( $acp_size['offer'] ?? null ) ? $acp_size['offer'] : null; ?>
			<li class="acp-pack<?php echo ! empty( $acp_size['best'] ) ? ' is-best' : ''; ?><?php echo $acp_offer ? '' : ' is-out'; ?>" data-acp-pack="<?php echo (int) $acp_size['quantity']; ?>">
				<div class="acp-pack__name">
					<strong><?php echo esc_html( (string) $acp_size['label'] ); ?></strong>
					<?php if ( ! empty( $acp_size['best'] ) ) : ?>
						<span class="acp-badge acp-badge--best"><?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><?php esc_html_e( 'Best price per piece', 'affilinode' ); ?></span>
					<?php endif; ?>
				</div>
				<?php if ( ! $acp_offer ) : ?>
					<p class="acp-pack__out"><?php esc_html_e( 'Currently unavailable', 'affilinode' ); ?></p>
				<?php else : ?>
					<div class="acp-pack__prices">
						<span class="acp-pack__total"><?php echo esc_html( (string) $acp_size['total_text'] ); ?></span>
						<?php if ( (int) $acp_size['quantity'] > 1 ) : ?>
							<?php /* translators: %s: price per piece */ ?>
							<span class="acp-pack__unit"><?php echo esc_html( sprintf( __( '%s each', 'affilinode' ), (string) $acp_size['unit_text'] ) ); ?></span>
						<?php endif; ?>
						<?php if ( ! empty( $acp_size['saving'] ) ) : ?>
							<?php /* translators: 1: saving per piece, 2: saving in percent */ ?>
							<span class="acp-pack__save"><?php echo esc_html( sprintf( __( 'saves %1$s per piece (−%2$s %%)', 'affilinode' ), (string) $acp_size['save_text'], number_format_i18n( (int) $acp_size['saving']['percent'] ) ) ); ?></span>
						<?php endif; ?>
						<?php if ( empty( $acp_size['shipping_known'] ) ) : ?>
							<span class="acp-pack__ship"><?php esc_html_e( 'plus shipping', 'affilinode' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="acp-pack__shop">
						<span><?php echo esc_html( View::shop_name( $acp_offer ) ); ?></span>
						<?php if ( (int) $acp_size['offers'] > 1 ) : ?>
							<?php /* translators: %s: number of offers */ ?>
							<small><?php echo esc_html( sprintf( _n( '%s offer', '%s offers', (int) $acp_size['offers'], 'affilinode' ), number_format_i18n( (int) $acp_size['offers'] ) ) ); ?></small>
						<?php endif; ?>
					</div>
					<?php
					$renderer->part(
						'partials/cta',
						array(
							'offer' => $acp_offer,
							'item'  => $item,
							'ctx'   => array( 'position' => (int) $acp_size['quantity'] ) + $ctx,
							'class' => 'acp-btn--sm' . ( empty( $acp_size['best'] ) ? ' acp-btn--soft' : '' ),
							'label' => __( 'View offer', 'affilinode' ),
						)
					);
					?>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( $acp_offers ) : ?>
		<p class="acp-packs__note"><?php esc_html_e( 'Price per piece = total price (incl. shipping where known) divided by the number of pieces; savings compared with the cheapest single item.', 'affilinode' ); ?></p>
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => $acp_offers,
				'ctx'    => $ctx,
			)
		);
		?>
	<?php endif; ?>
</section>
