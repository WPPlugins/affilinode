<?php
/**
 * Produktbild mit optionalen Thumbnails (CSS-only, bis zu 3 Bilder).
 *
 * @var array  $product Produkt.
 * @var bool   $thumbs  Thumbnails anzeigen.
 * @var string $sizes   sizes-Attribut für das Hauptbild.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$images = array_slice( $product['images'], 0, 3 );
$multi  = ! empty( $thumbs ) && count( $images ) > 1;
$gid    = View::uid( 'acp-gal' );
$shown  = $multi ? $images : array_slice( $images, 0, 1 );
?>
<div class="acp-gal">
	<?php if ( $multi ) : ?>
		<?php foreach ( $images as $i => $image ) : ?>
			<input class="acp-gal__r acp-sr" type="radio" name="<?php echo esc_attr( $gid ); ?>" id="<?php echo esc_attr( $gid . '-' . $i ); ?>"<?php echo 0 === $i ? ' checked' : ''; ?>>
		<?php endforeach; ?>
	<?php endif; ?>
	<div class="acp-gal__stage">
		<?php foreach ( $shown as $image ) : ?>
			<div class="acp-gal__slide">
				<?php
				echo wp_kses(
					View::img(
						$image,
						array(
							'sizes' => $sizes ?? '',
							'alt'   => '' !== (string) ( $image['alt'] ?? '' ) ? $image['alt'] : $product['title'],
						)
					),
					View::allowed_html(),
					View::protocols()
				);
				?>
			</div>
		<?php endforeach; ?>
	</div>
	<?php if ( $multi ) : ?>
		<div class="acp-gal__thumbs">
			<?php foreach ( $images as $i => $image ) : ?>
				<label class="acp-gal__thumb" for="<?php echo esc_attr( $gid . '-' . $i ); ?>">
					<?php
					echo wp_kses(
						View::img(
							$image,
							array(
								'sizes'  => '56px',
								'alt'    => '',
								'width'  => 56,
								'height' => 56,
							)
						),
						View::allowed_html(),
						View::protocols()
					);
					/* translators: %d: image number */
					$acp_label = sprintf( __( 'Show image %d', 'affilinode' ), $i + 1 );
					?>
					<span class="acp-sr"><?php echo esc_html( $acp_label ); ?></span>
				</label>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
