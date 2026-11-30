<?php
/**
 * Kopf der Fakten- und Reise-Boxen: Überschrift (h2 oder h3; mit title="0" nur als aria-label am Abschnitt, siehe die
 * Templates) und darunter eine Zeile (Produkt, Reiseziel).
 *
 * Im Theme überschreibbar: {theme}/affilinode/partials/fact-head.php
 *
 * @var array                      $args Schlüssel: uid, title, show_title, level (2|3), lead.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_head  = (array) ( $args['head'] ?? array() );
$acp_level = 3 === (int) ( $acp_head['level'] ?? 2 ) ? 'h3' : 'h2';
?>
<?php if ( ! empty( $acp_head['show_title'] ) ) : ?>
	<<?php echo esc_attr( $acp_level ); ?> class="acp-fact__title" id="<?php echo esc_attr( (string) $acp_head['uid'] ); ?>"><?php echo esc_html( (string) $acp_head['title'] ); ?></<?php echo esc_attr( $acp_level ); ?>>
<?php endif; ?>
<?php if ( '' !== (string) ( $acp_head['lead'] ?? '' ) ) : ?>
	<p class="acp-fact__lead"><?php echo esc_html( (string) $acp_head['lead'] ); ?></p>
<?php endif; ?>
