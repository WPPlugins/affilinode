<?php
/**
 * Länderumschalter (nur mit JavaScript sichtbar; die Wahl merkt sich loader.js in sessionStorage).
 *
 * @var array{current: string, countries: string[]}|null $switcher
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $switcher ) ) {
	return;
}
$acp_id = \AffiliateCentral\View::uid( 'acp-geo' );
?>
<div class="acp-geo" data-acp-switch hidden>
	<label for="<?php echo esc_attr( $acp_id ); ?>"><?php esc_html_e( 'Offers for', 'affilinode' ); ?></label>
	<select id="<?php echo esc_attr( $acp_id ); ?>">
		<?php foreach ( $switcher['countries'] as $acp_code ) : ?>
			<option value="<?php echo esc_attr( $acp_code ); ?>"<?php echo $acp_code === $switcher['current'] ? ' selected' : ''; ?>><?php echo esc_html( $acp_code ); ?></option>
		<?php endforeach; ?>
	</select>
</div>
