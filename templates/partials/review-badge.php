<?php
/**
 * Testnote kompakt (Boxen mit rating="1", Zeile „Testnote“ der Vergleichstabelle): Note, Skala und Urteil als Text –
 * die Farbe ist nur Zierde, gelesen wird der Text.
 *
 * @var array|null $review  Anzeige-Modell (Rating::model()).
 * @var bool|null  $compact Ohne Beschriftung „Test rating“ (Tabellenzelle).
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

if ( ! is_array( $review ) ) {
	return;
}
?>
<span class="acp-rv-chip acp-rv--l<?php echo (int) $review['level']; ?>">
	<?php if ( empty( $compact ) ) : ?>
		<span class="acp-rv-chip__label"><?php esc_html_e( 'Test rating', 'affilinode' ); ?></span>
	<?php endif; ?>
	<span class="acp-rv-chip__score" aria-hidden="true"><?php echo esc_html( $review['score_text'] . ( '' !== $review['max_text'] ? '/' . $review['max_text'] : '' ) ); ?></span>
	<span class="acp-rv-chip__verdict" aria-hidden="true"><?php echo esc_html( $review['verdict'] ); ?></span>
	<span class="acp-sr"><?php echo esc_html( $review['label'] ); ?></span>
</span>
