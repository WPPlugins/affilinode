<?php
/**
 * Produktliste bzw. Produkt-Grid – [affilinode_list id="…"] und [affilinode_products ids="…"].
 *
 * @var array|null                 $list       Listen-Metadaten (id, type, title, description) oder null.
 * @var array<int, array>          $entries    Einträge: item, position, badge, note.
 * @var string                     $layout     grid|rows|carousel
 * @var int|null                   $autoplay   Karussell: Sekunden je automatischem Wechsel, 0 = aus.
 * @var string                     $row        Template für rows: horizontal|compact|box|card.
 * @var int                        $columns    Spalten im Grid (2–4).
 * @var bool                       $show_title Listentitel und Beschreibung anzeigen.
 * @var bool                       $ranking    Platznummern anzeigen.
 * @var array                      $ctx        Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer   Renderer.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_title = $show_title ? trim( (string) ( $list['title'] ?? '' ) ) : '';
$acp_desc  = $show_title ? trim( (string) ( $list['description'] ?? '' ) ) : '';
?>
<section class="acp-list"<?php echo '' !== $acp_title ? ' aria-labelledby="' . esc_attr( 'acp-list-' . md5( (string) ( $list['id'] ?? '' ) ) ) . '"' : ''; ?>>
	<?php if ( '' !== $acp_title || '' !== $acp_desc ) : ?>
		<header class="acp-list__head">
			<?php if ( '' !== $acp_title ) : ?>
				<h2 class="acp-list__title" id="<?php echo esc_attr( 'acp-list-' . md5( (string) ( $list['id'] ?? '' ) ) ); ?>"><?php echo esc_html( $acp_title ); ?></h2>
			<?php endif; ?>
			<?php if ( '' !== $acp_desc ) : ?>
				<p class="acp-list__desc"><?php echo esc_html( $acp_desc ); ?></p>
			<?php endif; ?>
		</header>
	<?php endif; ?>

	<?php
	$renderer->part(
		'carousel' === $layout ? 'list-carousel' : ( 'grid' === $layout ? 'list-grid' : 'list-rows' ),
		array(
			'entries'  => $entries,
			'row'      => $row,
			'columns'  => $columns,
			'ranking'  => $ranking,
			'ctx'      => $ctx,
			// Karussell (#80): Name des Bereichs und automatischer Wechsel in Sekunden (0 = aus)
			'label'    => '' !== trim( (string) ( $list['title'] ?? '' ) ) ? trim( (string) $list['title'] ) : __( 'Products', 'affilinode' ),
			'autoplay' => (int) ( $autoplay ?? 0 ),
		)
	);
	?>

	<?php
	$renderer->part(
		'partials/disclaimer',
		array(
			'offers' => array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ),
			'ctx'    => $ctx,
		)
	);
	?>
</section>
