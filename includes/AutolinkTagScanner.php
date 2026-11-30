<?php
/**
 * Tag-Prozessor von WordPress (ab 6.5 mit next_token()) mit Zugriff auf die Byte-Position des aktuellen Tokens –
 * die automatische Verlinkung (AutolinkHtml.php) braucht sie, um Text an genau dieser Stelle zu ersetzen, ohne
 * den Rest des HTML anzufassen. Nur laden, wenn WP_HTML_Tag_Processor existiert (AutolinkHtml::engine()).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AutolinkTagScanner extends \WP_HTML_Tag_Processor {

	/**
	 * Byte-Position und -Länge des aktuellen Tokens im HTML (über ein Lesezeichen; WP_HTML_Span hat seit 6.5
	 * start und length).
	 *
	 * @return array{0: int, 1: int}|null
	 */
	public function span(): ?array {
		if ( ! $this->set_bookmark( 'acp-autolink' ) ) {
			return null;
		}
		$span = $this->bookmarks['acp-autolink'] ?? null;
		$this->release_bookmark( 'acp-autolink' );
		if ( ! is_object( $span ) || ! isset( $span->start ) ) {
			return null;
		}
		$length = isset( $span->length ) ? (int) $span->length : ( isset( $span->end ) ? (int) $span->end - (int) $span->start : -1 );
		return $length >= 0 ? array( (int) $span->start, $length ) : null;
	}
}
