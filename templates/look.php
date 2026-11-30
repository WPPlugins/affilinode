<?php
/**
 * „Shop my Look“ (#172) – [affilinode_look id="…"].
 *
 * Je Bild ein Rahmen mit dem Foto und den Punkten (absolut positionierte Links, Position in % – passt sich jeder
 * Breite an) auf den Eintrag der Produktliste darunter: Nummer, Bild, Bezeichnung, Preis (Amazon nur ≤ 24 h aus der
 * API) und Knopf. Ohne JavaScript bedienbar, auch per Tastatur und Screenreader (Anker, :target hebt den Eintrag
 * hervor). Auf AMP-Seiten nur Bilder und Liste, ohne Punkte (Looks.php). Darunter Kennzeichnung und – bei Amazon-
 * Knöpfen – der Amazon-Partnerhinweis (partials/disclaimer).
 *
 * Überschreibbar im Theme: {theme}/affilinode/look.php.
 *
 * @var array                      $look     Looks::model() samt heading (Überschrift), show_title.
 * @var int                        $heading  Ebene der Überschrift (2 oder 3).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Looks;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_images = (array) ( $look['images'] ?? array() );
if ( ! $acp_images ) {
	return;
}
$acp_items  = (array) ( $look['items'] ?? array() );
$acp_amp    = Amp::is_request();
$acp_id     = View::uid( 'acp-look' );
$acp_level  = 3 === (int) $heading ? 'h3' : 'h2';
$acp_item_h = 3 === (int) $heading ? 'h4' : 'h3';
$acp_title  = (string) ( $look['heading'] ?? '' );
$acp_show   = ! empty( $look['show_title'] ) && '' !== $acp_title;
$acp_anchor = static fn( string $spot ): string => $acp_id . '-' . $spot;
?>
<section class="acp-look"<?php echo $acp_show ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( (string) ( $look['title'] ?? '' ) ) . '"'; ?>>
	<?php if ( $acp_show ) : ?>
		<<?php echo esc_attr( $acp_level ); ?> class="acp-look__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></<?php echo esc_attr( $acp_level ); ?>>
	<?php endif; ?>
	<?php if ( '' !== (string) ( $look['description'] ?? '' ) ) : ?>
		<p class="acp-look__desc"><?php echo esc_html( (string) $look['description'] ); ?></p>
	<?php endif; ?>
	<?php foreach ( $acp_images as $acp_image ) : ?>
		<?php
		$acp_img = View::img(
			array(
				'url'    => (string) $acp_image['url'],
				'width'  => $acp_image['width'] ? (int) $acp_image['width'] : null,
				'height' => $acp_image['height'] ? (int) $acp_image['height'] : null,
			),
			array(
				'alt'   => (string) $acp_image['alt'],
				'class' => 'acp-look__img',
			)
		);
		?>
		<figure class="acp-look__fig">
			<div class="acp-look__frame">
				<?php echo wp_kses( $acp_img, View::allowed_html(), View::protocols() ); ?>
				<?php if ( ! $acp_amp ) : ?>
					<?php foreach ( (array) $acp_image['spots'] as $acp_spot ) : ?>
						<?php
						/* translators: 1: number of the spot, 2: label of the spot */
						$acp_spot_label = sprintf( __( 'Spot %1$d: %2$s', 'affilinode' ), (int) $acp_spot['number'], (string) $acp_spot['label'] );
						?>
						<a class="acp-look__dot<?php echo $acp_spot['available'] ? '' : ' is-off'; ?>" href="#<?php echo esc_attr( $acp_anchor( (string) $acp_spot['id'] ) ); ?>" style="<?php echo esc_attr( 'left:' . $acp_spot['left'] . ';top:' . $acp_spot['top'] ); ?>" aria-label="<?php echo esc_attr( $acp_spot_label ); ?>"><span aria-hidden="true"><?php echo (int) $acp_spot['number']; ?></span></a>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
			<?php if ( '' !== (string) $acp_image['caption'] ) : ?>
				<figcaption class="acp-look__caption"><?php echo esc_html( (string) $acp_image['caption'] ); ?></figcaption>
			<?php endif; ?>
		</figure>
	<?php endforeach; ?>
	<?php if ( $acp_items ) : ?>
		<ol class="acp-look__items" role="list" aria-label="<?php esc_attr_e( 'Products in the picture', 'affilinode' ); ?>">
			<?php foreach ( $acp_items as $acp_item ) : ?>
				<?php
				/* translators: 1: number of the spot, 2: label of the spot */
				$acp_name = sprintf( __( 'Spot %1$d: %2$s', 'affilinode' ), (int) $acp_item['number'], (string) $acp_item['label'] );
				$acp_pic  = is_array( $acp_item['image'] ) ? View::img(
					array(
						'url'    => (string) ( $acp_item['image']['url'] ?? '' ),
						'width'  => 64,
						'height' => 64,
					),
					array(
						'alt'   => (string) ( $acp_item['image']['alt'] ?? $acp_item['title'] ),
						'class' => 'acp-look__thumb',
					)
				) : '';
				?>
				<li class="acp-look__item" id="<?php echo esc_attr( $acp_anchor( (string) $acp_item['id'] ) ); ?>">
					<span class="acp-look__no" aria-hidden="true"><?php echo (int) $acp_item['number']; ?></span>
					<?php if ( '' !== $acp_pic ) : ?>
						<?php echo wp_kses( $acp_pic, View::allowed_html(), View::protocols() ); ?>
					<?php endif; ?>
					<div class="acp-look__body">
						<<?php echo esc_attr( $acp_item_h ); ?> class="acp-look__name"><?php echo esc_html( $acp_name ); ?></<?php echo esc_attr( $acp_item_h ); ?>>
						<?php if ( '' !== $acp_item['title'] && $acp_item['title'] !== $acp_item['label'] ) : ?>
							<p class="acp-look__sub"><?php echo esc_html( (string) $acp_item['title'] ); ?></p>
						<?php endif; ?>
						<?php if ( '' !== $acp_item['price'] ) : ?>
							<p class="acp-look__price"><strong><?php echo esc_html( (string) $acp_item['price'] ); ?></strong><?php if ( '' !== $acp_item['old_price'] ) : ?> <s><?php echo esc_html( (string) $acp_item['old_price'] ); ?></s><?php endif; ?></p>
						<?php elseif ( $acp_item['price_note'] ) : ?>
							<p class="acp-look__sub"><?php esc_html_e( 'See price on Amazon', 'affilinode' ); ?></p>
						<?php endif; ?>
						<?php if ( '' !== $acp_item['url'] ) : ?>
							<a class="acp-btn acp-look__btn"<?php View::print_attrs( Looks::link_attrs( $acp_item, (array) $ctx ) ); ?>>
								<?php echo esc_html( (string) $acp_item['button'] ); ?>
								<?php if ( ! empty( $ctx['new_tab'] ) ) : ?>
									<span class="acp-sr"><?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span>
								<?php endif; ?>
							</a>
						<?php else : ?>
							<p class="acp-look__sub"><?php esc_html_e( 'No offer in your country at the moment.', 'affilinode' ); ?></p>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ol>
	<?php endif; ?>
	<?php
	$renderer->part(
		'partials/disclaimer',
		array(
			'offers' => (array) ( $look['offers'] ?? array() ),
			'ctx'    => $ctx,
		)
	);
	?>
</section>
