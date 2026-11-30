<?php
/**
 * „Bester in der Kategorie“ – [affilinode_top type="smartphone" by="rating" limit="3" view="podium"] (#109).
 *
 * Podium: Karten mit Platz 1–3, auf breiten Flächen Platz 1 in der Mitte und hervorgehoben (top.css) – die
 * Reihenfolge im HTML und für Screenreader bleibt 1, 2, 3. grid: Karten in Reihenfolge, list: Zeilen. Jeder Platz
 * trägt Platznummer, Badge (Platz 1) und „Darum auf diesem Platz“ (partials/reasons.php).
 *
 * @var string                     $uid      Kennung der Instanz (Präfix der IDs).
 * @var string                     $title    Überschrift.
 * @var array                      $top      view (podium|grid|list), meta (Erklärzeile, '' = keine).
 * @var array<int, array>          $entries  Einträge: item, position, badge, reasons, reasons_title.
 * @var int                        $columns  Spalten im Grid.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_view = in_array( $top['view'] ?? '', array( 'podium', 'grid', 'list' ), true ) ? (string) $top['view'] : 'podium';
$acp_meta = trim( (string) ( $top['meta'] ?? '' ) );
?>
<section class="acp-top acp-top--<?php echo esc_attr( $acp_view ); ?>" aria-labelledby="<?php echo esc_attr( $uid ); ?>-t">
	<header class="acp-top__head">
		<h2 class="acp-list__title" id="<?php echo esc_attr( $uid ); ?>-t"><?php echo esc_html( $title ); ?></h2>
		<?php if ( '' !== $acp_meta ) : ?>
			<p class="acp-top__meta"><?php echo esc_html( $acp_meta ); ?></p>
		<?php endif; ?>
	</header>

	<?php
	$renderer->part(
		'list' === $acp_view ? 'list-rows' : 'list-grid',
		array(
			'entries' => $entries,
			'row'     => 'horizontal',
			'columns' => $columns,
			'ranking' => true,
			'ctx'     => $ctx,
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
