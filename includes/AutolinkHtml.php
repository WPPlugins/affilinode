<?php
/**
 * HTML für die automatische Verlinkung (Autolink.php): Textstellen finden, die verlinkt werden dürfen, und genau
 * dort einen Link setzen – ohne reguläre Ausdrücke über HTML.
 *
 * Zwei Wege, dieselben Regeln:
 * - WordPress ab 6.5: WP_HTML_Tag_Processor (AutolinkTagScanner) liest das HTML Token für Token nach der
 *   HTML5-Spezifikation; Links entstehen per Byte-Position im Originaltext. Alles Übrige bleibt Byte für Byte
 *   gleich (auch Entitäten, Attribut-Schreibweisen, Leerraum).
 * - Sonst (WordPress 6.4, Tests): DOMDocument mit UTF-8. Nur wenn wirklich ein Link entsteht, wird neu
 *   serialisiert – ohne Treffer bleibt der Inhalt unverändert.
 *
 * Nie verlinkt wird Text in Überschriften, bestehenden Links, Code (code, pre, kbd, samp, var), Skripten und
 * Formularen, Bildunterschriften (figcaption, caption, .wp-caption-text, .wp-element-caption),
 * Inhaltsverzeichnissen (Klasse oder ID mit „toc“ bzw. „table-of-contents“, z. B. Easy Table of Contents, Rank
 * Math, Yoast, LuckyWP), Navigation, SVG/MathML, Ausgaben von affilinode (Klassen acp…, affilinode…, Blöcke
 * wp-block-affilinode-…), Elementen mit der Klasse „no-autolink“ bzw. data-affilinode-autolink="off" und in nicht
 * ausgeführten Shortcodes ([…] im Text).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AutolinkHtml {

	/** Elemente, deren Text nie verlinkt wird. */
	public const SKIP_TAGS = array( 'A', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'CODE', 'PRE', 'KBD', 'SAMP', 'VAR', 'TT', 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'BUTTON', 'SELECT', 'OPTION', 'LABEL', 'FIGCAPTION', 'CAPTION', 'NAV', 'SVG', 'MATH', 'IFRAME', 'NOSCRIPT', 'TEMPLATE', 'OBJECT', 'HEAD', 'XMP', 'NOEMBED', 'NOFRAMES' );

	/** Leere Elemente (ohne schließendes Tag). */
	private const VOID = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'SOURCE', 'TRACK', 'WBR', 'PARAM', 'KEYGEN' );

	/** Elemente, die der Tag-Prozessor samt Inhalt und schließendem Tag als ein Token liefert. */
	private const ATOMIC = array( 'SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'IFRAME', 'NOEMBED', 'NOFRAMES', 'XMP' );

	/** Klassen und IDs, deren Inhalt nicht verlinkt wird (siehe oben). */
	private const SKIP_NAMES = '/(?:^|\s)(?:acp|affilinode|wp-block-affilinode)(?:[\s_-]|$)|(?:^|\s)(?:no-?autolink|affilinode-no-autolink|wp-caption-text|wp-element-caption)(?:\s|$)|(?:^|[\s_-])toc(?:$|[\s_-])|table-of-content|lwptoc/i';

	/** Geschützte Leerzeichen als Entität: bleiben für die Erkennung Leerraum. */
	private const SPACE_ENTITIES = '/^&(?:nbsp|ensp|emsp|thinsp|#160|#x0*a0|#8239|#x202f);$/i';

	private string $html;
	private string $engine;

	/** @var array<int, array{text: string, start?: int, node?: \DOMText}> Verlinkbare Textstellen. */
	private array $segments = array();

	/** @var array<int, array<int, array{offset: int, length: int, tag: string, attrs: array<string, string|bool>}>> */
	private array $wraps = array();

	private ?\DOMDocument $dom = null;
	private ?\DOMElement $root = null;

	/**
	 * @param string      $html   Inhalt (UTF-8).
	 * @param string|null $engine tags|dom – nur für Tests; sonst automatisch.
	 */
	public function __construct( string $html, ?string $engine = null ) {
		$this->html   = $html;
		$this->engine = $engine ?? self::engine();
		if ( 'tags' === $this->engine ) {
			$this->scan_tags();
		} else {
			$this->scan_dom();
		}
	}

	/** tags = WP_HTML_Tag_Processor mit next_token() (WordPress 6.5+), sonst dom. */
	public static function engine(): string {
		return class_exists( '\WP_HTML_Tag_Processor' ) && method_exists( '\WP_HTML_Tag_Processor', 'next_token' ) ? 'tags' : 'dom';
	}

	public function engine_used(): string {
		return $this->engine;
	}

	/**
	 * Verlinkbare Texte in Dokumentreihenfolge – zum Erkennen. Jede Position (Byte) entspricht der im Abschnitt; nicht
	 * ausgeführte Shortcodes und Entitäten (außer Leerzeichen) sind unkenntlich gemacht (gleiche Länge).
	 *
	 * @return array<int, string>
	 */
	public function texts(): array {
		return array_map( static fn( array $s ): string => $s['text'], $this->segments );
	}

	/**
	 * Ein Stück eines Abschnitts in ein Element einschließen (z. B. einen Link). Attribute unescaped – sie werden
	 * beim Schreiben escaped (URLs mit esc_url).
	 *
	 * @param array<string, string|bool> $attrs Name => Wert (true = ohne Wert).
	 */
	public function wrap( int $segment, int $offset, int $length, array $attrs, string $tag = 'a' ): void {
		if ( ! isset( $this->segments[ $segment ] ) || $offset < 0 || $length < 1 || $offset + $length > strlen( $this->segments[ $segment ]['text'] ) ) {
			return;
		}
		$this->wraps[ $segment ][] = array(
			'offset' => $offset,
			'length' => $length,
			'tag'    => preg_match( '/^[a-z][a-z0-9]*$/', $tag ) ? $tag : 'a',
			'attrs'  => $attrs,
		);
	}

	/** Ergebnis; ohne wrap() das unveränderte HTML. */
	public function html(): string {
		if ( ! $this->wraps ) {
			return $this->html;
		}
		return 'tags' === $this->engine ? $this->html_tags() : $this->html_dom();
	}

	/**
	 * Wird der Inhalt dieses Elements übersprungen?
	 *
	 * @param string                    $tag   Tag-Name (beliebige Schreibweise).
	 * @param array<string, mixed>      $attrs class, id, role, data-affilinode-autolink.
	 */
	public static function skips( string $tag, array $attrs ): bool {
		if ( in_array( strtoupper( $tag ), self::SKIP_TAGS, true ) ) {
			return true;
		}
		$flag = strtolower( trim( is_string( $attrs['data-affilinode-autolink'] ?? null ) ? $attrs['data-affilinode-autolink'] : '' ) );
		if ( in_array( $flag, array( 'off', '0', 'false', 'no' ), true ) ) {
			return true;
		}
		$role = strtolower( is_string( $attrs['role'] ?? null ) ? $attrs['role'] : '' );
		if ( in_array( $role, array( 'heading', 'navigation', 'button', 'link', 'code' ), true ) ) {
			return true;
		}
		foreach ( array( 'class', 'id' ) as $name ) {
			$value = $attrs[ $name ] ?? null;
			if ( is_string( $value ) && '' !== $value && preg_match( self::SKIP_NAMES, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Text für die Erkennung unkenntlich machen, ohne Längen zu ändern: nicht ausgeführte Shortcodes ([…]) und – im
	 * Roh-HTML – Entitäten (Leerzeichen-Entitäten werden Leerzeichen, alle übrigen trennen Wörter).
	 */
	public static function mask( string $text, bool $raw ): string {
		$text = (string) preg_replace_callback( '/\[[^\[\]<>\n]{0,300}\]/', static fn( array $m ): string => str_repeat( "\x01", strlen( $m[0] ) ), $text );
		if ( $raw && str_contains( $text, '&' ) ) {
			$text = (string) preg_replace_callback(
				'/&#?[a-z0-9]{1,32};/i',
				static fn( array $m ): string => str_repeat( preg_match( self::SPACE_ENTITIES, $m[0] ) ? ' ' : "\x01", strlen( $m[0] ) ),
				$text
			);
		}
		return $text;
	}

	// ─── WordPress-Tag-Prozessor ─────────────────────────────────────────────────

	private function scan_tags(): void {
		$p       = new AutolinkTagScanner( $this->html );
		$stack   = array();
		$blocked = 0;
		while ( $p->next_token() ) {
			$type = $p->get_token_type();
			if ( '#tag' === $type ) {
				$tag = strtoupper( (string) $p->get_tag() );
				if ( $p->is_tag_closer() ) {
					for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
						if ( $stack[ $i ][0] === $tag ) {
							foreach ( array_splice( $stack, $i ) as $popped ) {
								$blocked -= $popped[1] ? 1 : 0;
							}
							break;
						}
					}
					continue;
				}
				$skip = self::skips(
					$tag,
					array(
						'class'                    => $p->get_attribute( 'class' ),
						'id'                       => $p->get_attribute( 'id' ),
						'role'                     => $p->get_attribute( 'role' ),
						'data-affilinode-autolink' => $p->get_attribute( 'data-affilinode-autolink' ),
					)
				);
				// Elemente mit Inhalt in einem Token (script, style, textarea …) und leere Elemente kommen nicht auf den Stapel
				if ( in_array( $tag, self::VOID, true ) || in_array( $tag, self::ATOMIC, true ) ) {
					continue;
				}
				$stack[]  = array( $tag, $skip );
				$blocked += $skip ? 1 : 0;
				continue;
			}
			if ( '#text' !== $type || $blocked > 0 ) {
				continue;
			}
			$span = $p->span();
			if ( null === $span || $span[1] < 1 ) {
				continue;
			}
			$raw = substr( $this->html, $span[0], $span[1] );
			if ( ! preg_match( '/[\p{L}\p{N}]/u', $raw ) ) {
				continue;
			}
			$this->segments[] = array(
				'text'  => self::mask( $raw, true ),
				'start' => $span[0],
			);
		}
	}

	private function html_tags(): string {
		$cuts = array();
		foreach ( $this->wraps as $segment => $wraps ) {
			$start = (int) $this->segments[ $segment ]['start'];
			foreach ( $wraps as $wrap ) {
				$cuts[] = array( $start + $wrap['offset'], $wrap );
			}
		}
		// Von hinten nach vorn, damit die Positionen davor gültig bleiben
		usort( $cuts, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		$html = $this->html;
		$last = PHP_INT_MAX;
		foreach ( $cuts as [ $at, $wrap ] ) {
			if ( $at + $wrap['length'] > $last ) {
				continue; // überlappt den nächsten – nie zwei Links ineinander
			}
			$inner = substr( $html, $at, $wrap['length'] );
			$html  = substr_replace( $html, '<' . $wrap['tag'] . self::attrs( $wrap['attrs'] ) . '>' . $inner . '</' . $wrap['tag'] . '>', $at, $wrap['length'] );
			$last  = $at;
		}
		return $html;
	}

	/**
	 * Attribute als HTML (mit führendem Leerzeichen je Attribut), URLs mit esc_url.
	 *
	 * @param array<string, string|bool> $attrs Name => Wert.
	 */
	private static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( false === $value || null === $value || ! preg_match( '/^[a-z][a-z0-9_:-]*$/', $name ) ) {
				continue;
			}
			if ( true === $value ) {
				$out .= ' ' . $name;
				continue;
			}
			$out .= ' ' . $name . '="' . ( 'href' === $name ? esc_url( (string) $value ) : esc_attr( (string) $value ) ) . '"';
		}
		return $out;
	}

	// ─── DOMDocument ─────────────────────────────────────────────────────────────

	private function scan_dom(): void {
		if ( ! class_exists( '\DOMDocument' ) || '' === trim( $this->html ) ) {
			return;
		}
		$dom      = new \DOMDocument( '1.0', 'UTF-8' );
		$internal = libxml_use_internal_errors( true );
		$loaded   = $dom->loadHTML( '<?xml encoding="UTF-8"?><div data-acp-autolink-root="1">' . $this->html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $internal );
		if ( ! $loaded ) {
			return;
		}
		foreach ( $dom->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $child->hasAttribute( 'data-acp-autolink-root' ) ) {
				$this->root = $child;
				break;
			}
		}
		if ( ! $this->root ) {
			return;
		}
		$this->dom = $dom;
		$this->walk( $this->root );
	}

	private function walk( \DOMNode $node ): void {
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			if ( $child instanceof \DOMElement ) {
				$attrs = array();
				foreach ( array( 'class', 'id', 'role', 'data-affilinode-autolink' ) as $name ) {
					$attrs[ $name ] = $child->hasAttribute( $name ) ? $child->getAttribute( $name ) : null;
				}
				if ( ! self::skips( $child->nodeName, $attrs ) ) {
					$this->walk( $child );
				}
			} elseif ( $child instanceof \DOMText && ! ( $child instanceof \DOMCdataSection ) && preg_match( '/[\p{L}\p{N}]/u', (string) $child->nodeValue ) ) {
				$this->segments[] = array(
					'text' => self::mask( (string) $child->nodeValue, false ),
					'node' => $child,
				);
			}
		}
	}

	private function html_dom(): string {
		if ( ! $this->dom || ! $this->root ) {
			return $this->html;
		}
		foreach ( $this->wraps as $segment => $wraps ) {
			$node   = $this->segments[ $segment ]['node'];
			$text   = (string) $node->nodeValue;
			$parent = $node->parentNode;
			if ( ! $parent ) {
				continue;
			}
			usort( $wraps, static fn( array $a, array $b ): int => $a['offset'] <=> $b['offset'] );
			$pos = 0;
			foreach ( $wraps as $wrap ) {
				if ( $wrap['offset'] < $pos ) {
					continue;
				}
				if ( $wrap['offset'] > $pos ) {
					$parent->insertBefore( $this->dom->createTextNode( substr( $text, $pos, $wrap['offset'] - $pos ) ), $node );
				}
				$el = $this->dom->createElement( $wrap['tag'] );
				foreach ( $wrap['attrs'] as $name => $value ) {
					$name = strtolower( (string) $name );
					if ( false === $value || null === $value || ! preg_match( '/^[a-z][a-z0-9_:-]*$/', $name ) ) {
						continue;
					}
					$value = true === $value ? '' : (string) $value;
					$el->setAttribute( $name, 'href' === $name ? html_entity_decode( esc_url( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $value );
				}
				$el->appendChild( $this->dom->createTextNode( substr( $text, $wrap['offset'], $wrap['length'] ) ) );
				$parent->insertBefore( $el, $node );
				$pos = $wrap['offset'] + $wrap['length'];
			}
			if ( $pos < strlen( $text ) ) {
				$parent->insertBefore( $this->dom->createTextNode( substr( $text, $pos ) ), $node );
			}
			$parent->removeChild( $node );
		}
		$out = '';
		foreach ( $this->root->childNodes as $child ) {
			$out .= (string) $this->dom->saveHTML( $child );
		}
		return $out;
	}
}
