<?php
/**
 * Alternativen zu einem Produkt (#108) – [affilinode_alternatives id="…" kinds="cheaper,better,successor"] und unter
 * der Produktbox ([affilinode_product … alternatives="1"] bzw. Einstellung „Alternativen unter Produktboxen“).
 *
 * Kleine Karten (bzw. Zeilen) mit Etikett („Günstigere Alternative“, „Besser ausgestattet“, „Nachfolger“) als Badge,
 * Begründungen als Häkchen-Liste und Abstriche mit Info-Zeichen statt der Kernaussagen, darunter Preis und Button
 * wie in [affilinode_products] (Tracking, Box-Art „alternatives“). Ein gemeinsamer Hinweis am Ende.
 *
 * @var array<int, array>          $entries    Einträge: item, badge (Etikett), reasons, trade_offs, kind.
 * @var string                     $layout     grid|rows
 * @var int                        $columns    Spalten im Grid (2–4).
 * @var string                     $title      Überschrift.
 * @var bool                       $show_title Überschrift anzeigen.
 * @var int                        $heading    Ebene der Überschrift (2 als eigene Box, 3 unter der Produktbox).
 * @var array                      $ctx        Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer   Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_id    = View::uid( 'acp-alt' );
$acp_level = 3 === (int) $heading ? 'h3' : 'h2';
$acp_box   = 3 === (int) $heading;
?>
<section class="acp-list acp-alts<?php echo $acp_box ? ' acp-alts--box' : ''; ?>"<?php echo $show_title ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( (string) $title ) . '"'; ?>>
	<?php if ( $show_title ) : ?>
		<header class="acp-list__head">
			<<?php echo esc_attr( $acp_level ); ?> class="acp-list__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( (string) $title ); ?></<?php echo esc_attr( $acp_level ); ?>>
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
