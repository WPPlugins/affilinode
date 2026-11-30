<?php
/**
 * „Dazu passt auch“ (Issue #231) – [affilinode_complements id="…"].
 *
 * Andere Geräte, die man zu einem Produkt oft zusätzlich kauft, als Karten (bzw. Zeilen) wie in [affilinode_products],
 * mit Preis und Button (Tracking, Box-Art „complements“). Ein gemeinsamer Hinweis am Ende.
 *
 * @var array<int, array>          $entries    Einträge: item.
 * @var string                     $layout     grid|rows
 * @var int                        $columns    Spalten im Grid (2–4).
 * @var string                     $title      Überschrift.
 * @var bool                       $show_title Überschrift anzeigen.
 * @var array                      $ctx        Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer   Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_id = View::uid( 'acp-cmp' );
?>
<section class="acp-list acp-alts acp-complements"<?php echo $show_title ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( (string) $title ) . '"'; ?>>
	<?php if ( $show_title ) : ?>
		<header class="acp-list__head">
			<h2 class="acp-list__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( (string) $title ); ?></h2>
		</header>
	<?php endif; ?>
	<?php
	$renderer->part(
		'grid' === $layout ? 'list-grid' : 'list-rows',
		array(
			'entries' => $entries,
			'row'     => 'horizontal',
			'columns' => $columns,
			'ranking' => false,
			'ctx'     => $ctx,
		)
	);
	$renderer->part(
		'partials/disclaimer',
		array(
			'offers' => array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ),
			'ctx'    => $ctx,
		)
	);
	?>
</section>
