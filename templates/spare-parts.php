<?php
/**
 * Ersatzteile eines Geräts – [affilinode_spare_parts id="…" template="grid|list" columns="3" limit="0" title="1"].
 *
 * Eine Überschrift je Art (z. B. „Luftreiniger-Filter · HEPA-Filter“), darunter die Teile im selben Grid bzw.
 * in denselben Zeilen wie [affilinode_products]. Ein gemeinsamer Hinweis am Ende.
 *
 * @var string                     $device     Titel des Geräts (für die Überschrift) oder ''.
 * @var array<int, array>          $sections   Je Art: label, entries (item, position, badge, note).
 * @var string                     $layout     grid|rows
 * @var int                        $columns    Spalten im Grid (2–4).
 * @var bool                       $show_title Überschrift „Ersatzteile für …“ anzeigen.
 * @var array                      $ctx        Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer   Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_id    = View::uid( 'acp-sp' );
$acp_title = '' !== trim( (string) ( $title ?? '' ) )
	// Eigene Überschrift (Attribut title mit Text)
	? trim( (string) $title )
	: ( '' !== $device
		/* translators: %s: device */
		? sprintf( __( 'Spare parts for %s', 'affilinode' ), $device )
		: __( 'Matching spare parts', 'affilinode' ) );
?>
<section class="acp-list acp-sp"<?php echo $show_title ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( $acp_title ) . '"'; ?>>
	<?php if ( $show_title ) : ?>
		<header class="acp-list__head">
			<h2 class="acp-list__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></h2>
		</header>
	<?php endif; ?>

	<?php foreach ( $sections as $acp_i => $acp_section ) : ?>
		<div class="acp-sp__group" role="group" aria-labelledby="<?php echo esc_attr( $acp_id . '-' . $acp_i ); ?>">
			<h3 class="acp-sp__label" id="<?php echo esc_attr( $acp_id . '-' . $acp_i ); ?>"><?php echo esc_html( (string) $acp_section['label'] ); ?></h3>
			<?php
			$renderer->part(
				'grid' === $layout ? 'list-grid' : 'list-rows',
				array(
					'entries' => $acp_section['entries'],
					'row'     => 'horizontal',
					'columns' => $columns,
					'ranking' => false,
					'ctx'     => $ctx,
				)
			);
			?>
		</div>
	<?php endforeach; ?>

	<?php
	$renderer->part(
		'partials/disclaimer',
		array(
			'offers' => array_merge( ...array_map( static fn( $s ) => array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $s['entries'] ), $sections ) ),
			'ctx'    => $ctx,
		)
	);
	?>
</section>
