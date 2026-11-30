<?php
/**
 * Preisalarm – [affilinode_price_alert id="…" title="…" target="…"].
 *
 * Adresse und Wunschpreis; abgeschickt wird über die REST-Route des Plugins. Ohne JavaScript bleibt der
 * Hinweis stehen, dass dafür JavaScript nötig ist – ein Formular, das ohne Rückmeldung abschickt, wäre
 * schlechter als keins. Auf AMP-Seiten (#78) schickt amp-form das Formular per action-xhr an dieselbe Route.
 *
 * @var array                      $config   Konfiguration für assets/js/price-alert.js.
 * @var string                     $title    Überschrift.
 * @var string                     $current  Aktueller günstigster Preis, formatiert (oder '').
 * @var string                     $suggest  Vorschlag für das Feld „Wunschpreis“ (oder '').
 * @var array|null                 $notice   Rückmeldung nach Bestätigen/Abmelden.
 * @var string                     $privacy  Adresse der Datenschutzerklärung (oder '').
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_amp = Amp::is_request();

$acp_id = View::uid( 'acp-alert' );
?>
<section class="acp-alert" data-acp-alert="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>" aria-labelledby="<?php echo esc_attr( $acp_id ); ?>-t">
	<h2 class="acp-alert__title" id="<?php echo esc_attr( $acp_id ); ?>-t"><?php echo esc_html( $title ); ?></h2>
	<?php if ( is_array( $notice ) ) : ?>
		<p class="acp-alert__notice acp-alert__notice--<?php echo 'ok' === $notice['type'] ? 'ok' : 'error'; ?>" role="status">
			<?php echo esc_html( (string) $notice['text'] ); ?>
		</p>
	<?php endif; ?>
	<?php if ( '' !== $current ) : ?>
		<p class="acp-alert__current">
			<?php
			printf(
				/* translators: %s: price */
				esc_html__( 'Lowest price right now: %s', 'affilinode' ),
				'<strong>' . esc_html( $current ) . '</strong>'
			);
			?>
		</p>
	<?php endif; ?>
	<?php if ( $acp_amp ) : // AMP (#78): amp-form schickt direkt an die REST-Route, Rückmeldung aus submit-success/-error. ?>
	<form class="acp-alert__form" method="post" action-xhr="<?php echo esc_url( (string) $config['rest'] . '/price-alert' ); ?>" target="_top">
		<input type="hidden" name="id" value="<?php echo esc_attr( (string) $config['id'] ); ?>">
		<input type="hidden" name="post_id" value="<?php echo (int) $config['post']; ?>">
		<input type="hidden" name="locale" value="<?php echo esc_attr( (string) $config['locale'] ); ?>">
		<input type="hidden" name="country" value="<?php echo esc_attr( (string) $config['country'] ); ?>">
	<?php else : ?>
	<form class="acp-alert__form" method="post" action="">
	<?php endif; ?>
		<p class="acp-alert__field">
			<label for="<?php echo esc_attr( $acp_id ); ?>-p"><?php esc_html_e( 'Target price', 'affilinode' ); ?></label>
			<input class="acp-alert__price" id="<?php echo esc_attr( $acp_id ); ?>-p" name="target" type="number"
				inputmode="decimal" step="0.01" min="0.01" required
				value="<?php echo esc_attr( $suggest ); ?>">
		</p>
		<p class="acp-alert__field">
			<label for="<?php echo esc_attr( $acp_id ); ?>-e"><?php esc_html_e( 'Email address', 'affilinode' ); ?></label>
			<input class="acp-alert__email" id="<?php echo esc_attr( $acp_id ); ?>-e" name="email" type="email"
				autocomplete="email" required placeholder="name@example.com">
		</p>
		<button class="acp-alert__submit acp-btn" type="submit"><?php esc_html_e( 'Set up price alert', 'affilinode' ); ?></button>
		<?php if ( $acp_amp ) : ?>
			<div submit-success><p class="acp-alert__notice acp-alert__notice--ok" role="status"><?php esc_html_e( 'Almost done: we have sent you an email. Please click the link in it to start the price alert.', 'affilinode' ); ?></p></div>
			<div submit-error><p class="acp-alert__notice acp-alert__notice--error" role="alert"><?php echo esc_html( (string) $config['texts']['error'] ); ?></p></div>
		<?php endif; ?>
	</form>
	<p class="acp-alert__status" role="status" aria-live="polite"></p>
	<p class="acp-alert__hint">
		<?php esc_html_e( 'We send one email to confirm and after that at most one when the price drops. You can unsubscribe with one click in every email.', 'affilinode' ); ?>
		<?php if ( '' !== $privacy ) : ?>
			<a href="<?php echo esc_url( $privacy ); ?>" rel="nofollow"><?php esc_html_e( 'Privacy', 'affilinode' ); ?></a>
		<?php endif; ?>
	</p>
	<?php if ( ! $acp_amp ) : ?>
	<noscript>
		<p class="acp-alert__notice acp-alert__notice--error"><?php esc_html_e( 'JavaScript must be enabled for the price alert.', 'affilinode' ); ?></p>
	</noscript>
	<?php endif; ?>
</section>
