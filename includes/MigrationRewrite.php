<?php
/**
 * Beiträge beim Umzug umschreiben – reine Funktionen ohne WordPress (geprüft von den Selbsttests der Quellen):
 * aus einer Zuordnung [Aktion, Attribute] (LassoMigration, AmaLinksMigration, AsaMigration) bzw. einem Amazon-Link
 * (AmazonLinks) den Text des affilinode-Shortcodes bauen, Blöcke eines Namensraums finden und Ersetzungen anwenden.
 * Das Speichern mit Revision und das Rückgängigmachen erledigt PostRewrite.php.
 *
 * Grundsatz: Ersetzt wird nur, was sich eindeutig übersetzen lässt (ASIN/EAN → affilinode, Fremd-Link → derselbe
 * Link als normales HTML). Hinweise für Redakteure („note“) bleiben unverändert im Beitrag stehen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class MigrationRewrite {

	/** Aktionen, die als gleichnamiger affilinode-Shortcode geschrieben werden. */
	public const SHORTCODES = array( 'affilinode_product', 'affilinode_products', 'affilinode_button', 'affilinode_compare', 'affilinode_amazon_list', 'affilinode_offers' );

	/** Umwandlung von Amazon-Links: auto (Textlink bleibt Textlink, Bild/iframe/Adresse → Box), box, link. */
	public const MODES = array( 'auto', 'box', 'link' );

	/**
	 * Ersatztext „ersatzlos entfernen“ (Zählpixel der alten SiteStripe-Ausgabe): '' heißt in den Änderungen „bleibt
	 * stehen“, deshalb eine eigene Marke.
	 */
	public const REMOVE = "\x01remove\x01";

	/**
	 * Attributwert für einen Shortcode: ohne Zeichen, die den Shortcode beenden oder HTML öffnen könnten.
	 */
	public static function att( string $value ): string {
		$value = (string) preg_replace( '/["\[\]<>\x00-\x1F]+/', '', $value );
		return trim( function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 300 ) : substr( $value, 0, 300 ) );
	}

	/**
	 * Shortcode-Text: [tag a="…" b="…"] bzw. mit Inhalt [tag …]Inhalt[/tag]. Leere Attribute fallen weg.
	 *
	 * @param array<string, string> $atts Attribute.
	 */
	public static function shortcode( string $tag, array $atts, string $content = '' ): string {
		$out = '[' . $tag;
		foreach ( $atts as $key => $value ) {
			$key   = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $key ) );
			$value = self::att( (string) $value );
			if ( '' !== $key && '' !== $value ) {
				$out .= ' ' . $key . '="' . $value . '"';
			}
		}
		$out .= ']';
		$content = trim( $content );
		if ( '' !== $content ) {
			// Eckige Klammern im Linktext würden einen Shortcode öffnen
			$out .= str_replace( array( '[', ']', '<', '>' ), array( '&#91;', '&#93;', '&lt;', '&gt;' ), $content ) . '[/' . $tag . ']';
		}
		return $out;
	}

	/**
	 * Zuordnung [Aktion, Attribute] → Ersatztext oder '' (bleibt stehen).
	 *
	 *   affilinode_*  → derselbe Shortcode
	 *   field         → [affilinode_link …]Text[/affilinode_link] (Feld link) bzw. [affilinode_field …]
	 *   link          → fremder Affiliate-Link als normales HTML (url, text, image) – Ziel unverändert
	 *   note, table   → '' (Hinweis bzw. leere Tabelle: nichts zu ersetzen)
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 */
	public static function from_mapped( array $resolved ): string {
		$action = (string) ( $resolved[0] ?? '' );
		$atts   = array_map( 'strval', array_filter( (array) ( $resolved[1] ?? array() ), 'is_scalar' ) );
		if ( in_array( $action, self::SHORTCODES, true ) ) {
			return self::shortcode( $action, $atts );
		}
		if ( 'field' === $action && '' !== ( $atts['id'] ?? '' ) ) {
			$field = $atts['field'] ?? 'link';
			$text  = $atts['text'] ?? '';
			unset( $atts['field'], $atts['text'] );
			if ( 'link' === $field ) {
				return self::shortcode( 'affilinode_link', $atts, $text );
			}
			return self::shortcode( 'affilinode_field', array( 'id' => $atts['id'], 'field' => $field ) + $atts + ( '' !== $text ? array( 'text' => $text ) : array() ) );
		}
		if ( 'link' === $action ) {
			return self::link_html( $atts['url'] ?? '', $atts['text'] ?? '', $atts['image'] ?? '' );
		}
		return '';
	}

	/**
	 * Fremder Affiliate-Link als normales HTML: Ziel unverändert, rel="sponsored nofollow", neuer Tab. Ohne gültige
	 * http(s)-Adresse '' (dann bleibt der alte Shortcode stehen).
	 */
	public static function link_html( string $url, string $text, string $image = '' ): string {
		$url = trim( $url );
		if ( ! preg_match( '#^https?://[^\s"\'<>]+$#i', $url ) ) {
			return '';
		}
		$text  = trim( $text );
		$esc   = static fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
		$inner = '' !== $text ? $esc( $text ) : $esc( $url );
		if ( '' !== $image && preg_match( '#^https?://[^\s"\'<>]+$#i', $image ) ) {
			$inner = '<img src="' . $esc( $image ) . '" alt="' . $esc( $text ) . '" loading="lazy">';
		}
		return '<a href="' . $esc( $url ) . '" rel="sponsored nofollow noopener" target="_blank">' . $inner . '</a>';
	}

	/**
	 * Amazon-Link (AmazonLinks::find()) → Ersatztext oder '' (ohne ASIN, z. B. nicht aufgelöster Kurzlink).
	 *
	 * @param array{kind: string, asin: string, tag: string, text: string} $found    Fund.
	 * @param string                                                       $mode     auto, box oder link (MODES).
	 * @param bool                                                         $keep_tag Tracking-ID des Links als tracking="…" behalten.
	 */
	public static function amazon_link( array $found, string $mode = 'auto', bool $keep_tag = true ): string {
		$asin = strtoupper( (string) ( $found['asin'] ?? '' ) );
		if ( ! MigrationRequests::is_asin( $asin ) ) {
			return '';
		}
		$atts = array( 'id' => 'asin:' . $asin );
		$tag  = trim( (string) ( $found['tag'] ?? '' ) );
		if ( $keep_tag && preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,62}[A-Za-z0-9]$/', $tag ) ) {
			$atts['tracking'] = $tag;
		}
		$kind = (string) ( $found['kind'] ?? 'text' );
		$mode = in_array( $mode, self::MODES, true ) ? $mode : 'auto';
		$box  = 'box' === $mode || ( 'auto' === $mode && 'text' !== $kind );
		if ( $box ) {
			return self::shortcode( 'affilinode_product', $atts );
		}
		$text = (string) ( $found['text'] ?? '' );
		// Linktext, der nur die Adresse wiederholt, ersetzt affilinode durch den Produkttitel
		if ( preg_match( '#^(?:https?://|www\.|amzn\.)#i', $text ) ) {
			$text = '';
		}
		return self::shortcode( 'affilinode_link', $atts, $text );
	}

	/**
	 * Blöcke mit Namen unter einem Präfix (z. B. „affiliate-plugin/“), auch verschachtelt in anderen Blöcken.
	 * Selbstschließend (<!-- wp:x {…} /-->) oder mit Inhalt (<!-- wp:x {…} -->…<!-- /wp:x -->).
	 *
	 * @return array<int, array{html: string, name: string, attrs: array<string, mixed>}>
	 */
	public static function blocks( string $content, string $prefix ): array {
		$out = array();
		if ( ! str_contains( $content, '<!-- wp:' . $prefix ) ) {
			return $out;
		}
		$quoted = preg_quote( $prefix, '#' );
		if ( preg_match_all( '#<!--\s+wp:(' . $quoted . '[a-z0-9_/-]*)(\s+\{.*?\})?\s+(/)?-->(?(3)|(.*?)<!--\s+/wp:\1\s+-->)#s', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$attrs = '' !== trim( (string) ( $m[2] ?? '' ) ) ? json_decode( trim( (string) $m[2] ), true ) : array();
				$out[] = array(
					'html'  => (string) $m[0],
					'name'  => (string) $m[1],
					'attrs' => is_array( $attrs ) ? $attrs : array(),
				);
			}
		}
		return $out;
	}

	/** Ersatz für einen ganzen Block: als Shortcode-Block, damit der Block-Editor ihn bearbeiten kann. */
	public static function block_wrap( string $replacement ): string {
		if ( '' === $replacement || ! str_starts_with( $replacement, '[' ) ) {
			return '' === $replacement ? '' : "<!-- wp:html -->\n" . $replacement . "\n<!-- /wp:html -->";
		}
		return "<!-- wp:shortcode -->\n" . $replacement . "\n<!-- /wp:shortcode -->";
	}

	/**
	 * Ersetzungen anwenden: jeder alte Text wird überall ersetzt, längere zuerst (ein kurzer Shortcode kann Teil
	 * eines längeren sein). Gleiche alte Texte zählen einmal.
	 *
	 * @param array<int, array{from: string, to: string}> $changes Ersetzungen.
	 * @return array{0: string, 1: int} [neuer Inhalt, Anzahl ersetzter Stellen]
	 */
	public static function apply( string $content, array $changes ): array {
		$map = array();
		foreach ( $changes as $change ) {
			$from = (string) ( $change['from'] ?? '' );
			$to   = (string) ( $change['to'] ?? '' );
			if ( '' !== $from && '' !== $to && $from !== $to ) {
				$map[ $from ] = self::REMOVE === $to ? '' : $to;
			}
		}
		if ( ! $map ) {
			return array( $content, 0 );
		}
		uksort( $map, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
		// Zählen wie strtr ersetzt: längere zuerst, ersetzte Stellen zählen für kürzere nicht mehr
		$count = 0;
		$rest  = $content;
		foreach ( array_keys( $map ) as $from ) {
			$count += substr_count( $rest, (string) $from );
			$rest   = str_replace( (string) $from, "\x00", $rest );
		}
		// strtr ersetzt in einem Durchgang: Ersatztexte werden nicht erneut ersetzt
		return array( strtr( $content, $map ), $count );
	}

	/** Prüfsumme eines Inhalts (Rückgängig nur, solange der Beitrag seit dem Umschreiben unverändert ist). */
	public static function hash( string $content ): string {
		return md5( str_replace( "\r\n", "\n", $content ) );
	}
}
