<?php
/**
 * Beschreibungstexte der atkp_product-Beiträge für die Migration vom Affiliate Toolkit: Beitragsinhalt (und Auszug)
 * wird VOR der Übertragung bereinigt – an affilinode geht nie der Rohinhalt. Der Server bereinigt noch einmal
 * (migration-content.ts); beide Seiten folgen denselben Regeln.
 *
 * Ergebnis ist nur Text in einer festen HTML-Teilmenge: p, br, ul, ol, li, strong, em, h2–h4 und a (nur http/https,
 * immer rel="nofollow sponsored noopener"). Weg fallen: Skripte, Stile, Rahmen, Formulare, Bilder, Ereignis-Attribute,
 * Kommentare (auch die Block-Kommentare des Gutenberg-Editors) und alle Shortcodes. Links zu Amazon, Partnernetzwerken,
 * Link-Verkürzern und Weiterleitungen von Link-Plugins werden entfernt, der Linktext bleibt. Reine PHP-Funktionen ohne
 * WordPress-Aufrufe, damit bin/atkp-content-test.php sie prüfen kann.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AtkpContent {

	/** Obergrenze der Beschreibung in Zeichen (bereinigtes HTML) */
	public const TEXT_MAX = 8000;

	/** Obergrenze des Auszugs in Zeichen (Klartext) */
	public const EXCERPT_MAX = 400;

	/** Ab so vielen Zeichen Klartext zählt eine Beschreibung als Text (wie auf dem Server) */
	public const MIN_PLAIN = 80;

	/** Elemente, die samt Inhalt wegfallen. */
	private const DROP = 'script|style|iframe|object|embed|form|noscript|svg|math|template|textarea|select|button|head|title|audio|video|canvas|applet|frameset|frame|noframes|xml';

	/** Blockelemente ohne Entsprechung in der Teilmenge: beenden den laufenden Absatz. */
	private const BLOCK_TAGS = array( 'div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'blockquote', 'figure', 'figcaption', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'dl', 'dt', 'dd', 'pre', 'address', 'hr', 'details', 'summary', 'fieldset' );

	private const HEADINGS = array(
		'h1' => 'h2',
		'h2' => 'h2',
		'h3' => 'h3',
		'h4' => 'h4',
		'h5' => 'h4',
		'h6' => 'h4',
	);

	private const INLINE = array(
		'strong' => 'strong',
		'b'      => 'strong',
		'em'     => 'em',
		'i'      => 'em',
	);

	/** Hosts von Amazon, Partnernetzwerken, Link-Verkürzern und Link-Verwaltung. */
	private const AFFILIATE_HOSTS = '/(^|\.)(amazon\.[a-z.]{2,6}|amzn\.[a-z]{2,4}|a\.co|amazon-adsystem\.com|awin1\.com|awin\.com|zanox\.com|tradedoubler\.com|tradetracker\.net|belboon\.(com|de)|adcell\.(com|de)|prf\.hn|partnerize\.com|digistore24\.com|copecart\.com|ebay\.us|ebay\.to|rover\.ebay\.[a-z.]+|shareasale\.com|anrdoezrs\.net|dpbolvw\.net|jdoqocy\.com|tkqlhce\.com|kqzyfj\.com|linksynergy\.com|sjv\.io|pxf\.io|evyy\.net|ojrq\.net|impact\.com|affili\.net|webgains\.[a-z]+|clickbank\.net|doubleclick\.net|googleadservices\.com|skimresources\.com|skimlinks\.com|redirectingat\.com|shop-links\.co|geni\.us|lassolink\.com|thrv\.me|tidd\.ly|bit\.ly|tinyurl\.com|ow\.ly|is\.gd|cutt\.ly|rebrand\.ly|buff\.ly)$/i';

	/** Erste Pfad-Segmente üblicher Weiterleitungen von Link-Plugins. */
	private const REDIRECT_SEGMENTS = array( 'go', 'goto', 'out', 'outgoing', 'recommends', 'recommend', 'empfehlung', 'empfehlungen', 'affiliate', 'aff', 'partner', 'redirect', 'redir', 'click', 'visit', 'refer', 'link', 'links', 'jump' );

	/** Abfrage-Parameter, an denen man Partner-Links erkennt. */
	private const TRACKING_PARAMS = array( 'tag', 'linkcode', 'ascsubtag', 'campid', 'mkcid', 'mkevt', 'toolid', 'affid', 'aff_id', 'affiliate', 'affiliate_id', 'partnerid', 'partner_id', 'awc', 'clickref', 'tduid', 'irclickid', 'sscid', 'adcell', 'ref_' );

	/**
	 * Beitragsinhalt und Auszug eines atkp_product-Beitrags → Eintrag `content` der Nutzlast.
	 *
	 * @param string $post_content Beitragsinhalt (roh).
	 * @param string $post_excerpt Auszug (roh).
	 * @return array{text: string, excerpt?: string}|null null, wenn nach der Bereinigung kein Text bleibt.
	 */
	public static function prepare( string $post_content, string $post_excerpt = '' ): ?array {
		$cleaned = self::clean( $post_content );
		if ( '' === trim( $cleaned['plain'] ) ) {
			return null;
		}
		$content = array( 'text' => $cleaned['html'] );
		$excerpt = '' !== trim( $post_excerpt ) ? self::excerpt( $post_excerpt ) : '';
		if ( '' !== $excerpt ) {
			$content['excerpt'] = $excerpt;
		}
		return $content;
	}

	/** Reicht der Klartext für eine Beschreibung (MIN_PLAIN Zeichen)? */
	public static function is_text( string $plain ): bool {
		return self::length( (string) preg_replace( '/\s+/u', ' ', trim( $plain ) ) ) >= self::MIN_PLAIN;
	}

	/**
	 * Beitragsinhalt bereinigen. Links entfallen ganz, wenn sie den Text dominieren (mehr als 40 % des Textes oder
	 * mehr als 10 Links).
	 *
	 * @return array{html: string, plain: string, links: int, removed: int}
	 */
	public static function clean( string $raw, int $max = self::TEXT_MAX ): array {
		$tokens = self::tokenize( $raw );
		$result = self::render( $tokens, true, $max );
		$stats  = $result['stats'];
		$over   = $stats['links'] > 10 || ( $stats['text'] > 0 && $stats['link_text'] / $stats['text'] > 0.4 );
		if ( $over ) {
			$result = self::render( $tokens, false, $max );
		}
		return array(
			'html'    => $result['html'],
			'plain'   => self::plain( $result['html'] ),
			'links'   => $over ? 0 : $result['stats']['links'],
			'removed' => $over ? $stats['links'] + $stats['removed'] : $result['stats']['removed'],
		);
	}

	/** Auszug: reiner Text in einer Zeile, höchstens $max Zeichen (am Wortende gekürzt). */
	public static function excerpt( string $raw, int $max = self::EXCERPT_MAX ): string {
		$rendered = self::render( self::tokenize( $raw ), false, self::TEXT_MAX );
		$plain    = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( array( '<', '>' ), '', self::plain( $rendered['html'] ) ) ) );
		if ( self::length( $plain ) <= $max ) {
			return $plain;
		}
		$cut   = self::substr( $plain, 0, $max - 1 );
		$space = self::strrpos( $cut, ' ' );
		if ( false !== $space && $space > self::length( $cut ) * 0.6 ) {
			$cut = self::substr( $cut, 0, $space );
		}
		return rtrim( $cut, " \t\n\r,;:.-" ) . '…';
	}

	/** Klartext aus dem bereinigten HTML: Absätze durch Leerzeilen, Listenpunkte mit „- “. */
	public static function plain( string $html ): string {
		$text = str_replace( array( '<br>', '</li>', '<li>' ), array( "\n", "\n", '- ' ), $html );
		$text = (string) preg_replace( '#</(p|h2|h3|h4|ul|ol)>#', "\n\n", $text );
		$text = (string) preg_replace( '#<[^>]+>#', '', $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( array( '/[ \t]+\n/', '/\n{3,}/', '/[ \t]{2,}/' ), array( "\n", "\n\n", ' ' ), $text );
		return trim( $text );
	}

	/** Gehört die Adresse zu Amazon, einem Partnernetzwerk, einem Link-Verkürzer oder einer Weiterleitung? */
	public static function is_affiliate_url( string $url ): bool {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain URL split, no WordPress needed.
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$host = rtrim( strtolower( (string) ( $parts['host'] ?? '' ) ), '.' );
		if ( 1 === preg_match( self::AFFILIATE_HOSTS, $host ) ) {
			return true;
		}
		if ( ! empty( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $params );
			foreach ( $params as $name => $value ) {
				$name = strtolower( (string) $name );
				if ( in_array( $name, self::TRACKING_PARAMS, true ) ) {
					return true;
				}
				if ( 'utm_medium' === $name && is_string( $value ) && 1 === preg_match( '/affiliate|partner/i', $value ) ) {
					return true;
				}
			}
		}
		$segments = array_values( array_filter( explode( '/', (string) ( $parts['path'] ?? '' ) ), 'strlen' ) );
		return isset( $segments[0] ) && in_array( strtolower( $segments[0] ), self::REDIRECT_SEGMENTS, true );
	}

	// ─── Zerlegen ────────────────────────────────────────────────────────────

	/**
	 * Eingabe → Tokens: array('t' => 'text', 'v' => …) | array('t' => 'open', 'tag' => …, 'href' => ?string)
	 * | array('t' => 'close', 'tag' => …) | array('t' => 'br') | array('t' => 'break').
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function tokenize( string $raw ): array {
		$source = self::utf8( $raw );
		$source = self::substr( $source, 0, self::TEXT_MAX * 4 );
		$source = str_replace( array( "\r\n", "\r" ), "\n", $source );
		$source = (string) preg_replace( array( '#<!--.*?-->#su', '#<!--.*$#su', '#<!\[CDATA\[.*?\]\]>#su', '#<\?.*?\?>#su', '#<![^>]*>#u' ), '', $source );
		for ( $i = 0; $i < 4; $i++ ) {
			$next = (string) preg_replace( '#<(' . self::DROP . ')\b[^>]*>.*?</\1\s*>#isu', ' ', $source );
			if ( $next === $source ) {
				break;
			}
			$source = $next;
		}
		$source = (string) preg_replace( '#<(' . self::DROP . ')\b.*$#isu', '', $source );
		$source = (string) preg_replace( self::shortcode(), ' ', $source );
		if ( 1 !== preg_match( '#<(p|br|ul|ol|li|h[1-6]|div|table|blockquote|tr)\b#i', $source ) ) {
			// Klassischer Editor: Leerzeile = neuer Absatz, einfacher Zeilenumbruch = Umbruch
			$paragraphs = array();
			foreach ( (array) preg_split( '/\n[ \t]*\n+/', $source ) as $part ) {
				$part = trim( (string) $part );
				if ( '' !== $part ) {
					$paragraphs[] = '<p>' . str_replace( "\n", '<br>', $part ) . '</p>';
				}
			}
			$source = implode( '', $paragraphs );
		}

		$tokens = array();
		$text   = static function ( string $value ) use ( &$tokens ): void {
			$value = self::decode( $value );
			$value = (string) preg_replace( self::shortcode(), ' ', $value );
			if ( '' !== $value ) {
				$tokens[] = array(
					't' => 'text',
					'v' => $value,
				);
			}
		};
		$last = 0;
		preg_match_all( '#<(/?)([a-zA-Z][a-zA-Z0-9]*)\b([^>]*)>?#u', $source, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $found as $m ) {
			$offset = (int) $m[0][1];
			if ( $offset > $last ) {
				$text( substr( $source, $last, $offset - $last ) );
			}
			$last    = $offset + strlen( $m[0][0] );
			$closing = '/' === $m[1][0];
			$name    = strtolower( $m[2][0] );
			if ( 'br' === $name ) {
				if ( ! $closing ) {
					$tokens[] = array( 't' => 'br' );
				}
			} elseif ( 'p' === $name || 'ul' === $name || 'ol' === $name || 'li' === $name ) {
				$tokens[] = array(
					't'   => $closing ? 'close' : 'open',
					'tag' => $name,
				);
			} elseif ( isset( self::HEADINGS[ $name ] ) || isset( self::INLINE[ $name ] ) ) {
				$tokens[] = array(
					't'   => $closing ? 'close' : 'open',
					'tag' => self::HEADINGS[ $name ] ?? self::INLINE[ $name ],
				);
			} elseif ( 'a' === $name ) {
				if ( $closing ) {
					$tokens[] = array(
						't'   => 'close',
						'tag' => 'a',
					);
				} else {
					$href     = self::attribute( $m[3][0], 'href' );
					$tokens[] = array(
						't'    => 'open',
						'tag'  => 'a',
						'href' => null === $href ? null : self::safe_href( $href ),
					);
				}
			} elseif ( in_array( $name, self::BLOCK_TAGS, true ) ) {
				$tokens[] = array( 't' => 'break' );
			}
			// alles andere (img, span, font, input, …): Tag weg, Text bleibt
		}
		if ( $last < strlen( $source ) ) {
			$text( substr( $source, $last ) );
		}
		return $tokens;
	}

	/** Shortcodes: [name], [name attr="x"], [/name], [name /] – Namen in Kleinbuchstaben, damit „[Hinweis]“ Text bleibt. */
	private static function shortcode(): string {
		return '#\[/?[a-z][a-z0-9_-]*(?:\s+[^\[\]]*)?/?\]#u';
	}

	private static function attribute( string $attrs, string $name ): ?string {
		if ( 1 === preg_match( '#(?:^|[\s"\'/])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $attrs, $m ) ) {
			return (string) ( $m[1] ?? '' ) . (string) ( $m[2] ?? '' ) . (string) ( $m[3] ?? '' );
		}
		return null;
	}

	/** href prüfen: nur absolute http(s)-Adressen ohne Zugangsdaten, keine Partner-Links. null = Link weglassen. */
	private static function safe_href( string $raw ): ?string {
		$url = trim( self::decode( $raw ) );
		if ( '' === $url || strlen( $url ) > 2048 || 1 === preg_match( '/\s/', $url ) || 1 !== preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain URL split, no WordPress needed.
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! str_contains( (string) $parts['host'], '.' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		return self::is_affiliate_url( $url ) ? null : $url;
	}

	// ─── Aufbauen ────────────────────────────────────────────────────────────

	/**
	 * Tokens → bereinigtes HTML (feste Teilmenge, offene Tags geschlossen, auf $max Zeichen gekürzt).
	 *
	 * @param array<int, array<string, mixed>> $tokens Ergebnis von tokenize().
	 * @return array{html: string, stats: array{links: int, removed: int, link_text: int, text: int}}
	 */
	private static function render( array $tokens, bool $links, int $max ): array {
		$stats      = array(
			'links'     => 0,
			'removed'   => 0,
			'link_text' => 0,
			'text'      => 0,
		);
		$stack      = array(); // Einträge: array(tag, emit)
		$out        = '';
		$truncated  = false;
		$line_start = true;
		$in_link    = false;
		$blocks     = array( 'p', 'h2', 'h3', 'h4', 'li' );
		$lists      = array( 'ul', 'ol' );

		$closers = static function () use ( &$stack ): int {
			$sum = 0;
			foreach ( $stack as $frame ) {
				$sum += $frame[1] ? strlen( $frame[0] ) + 3 : 0;
			}
			return $sum;
		};
		$pop_one = static function () use ( &$stack, &$out, &$in_link, $blocks, $lists ): void {
			$frame = array_pop( $stack );
			if ( ! $frame || ! $frame[1] ) {
				return;
			}
			if ( in_array( $frame[0], $blocks, true ) || in_array( $frame[0], $lists, true ) ) {
				$out = rtrim( $out, ' ' );
			}
			if ( 'a' === $frame[0] ) {
				$in_link = false;
			}
			$out .= '</' . $frame[0] . '>';
		};
		$close_all = static function () use ( &$stack, $pop_one ): void {
			while ( $stack ) {
				$pop_one();
			}
		};
		$pop_to = static function ( string $tag ) use ( &$stack, $pop_one ): bool {
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				if ( $stack[ $i ][0] === $tag ) {
					while ( count( $stack ) > $i ) {
						$pop_one();
					}
					return true;
				}
			}
			return false;
		};
		$inside = static function ( string $tag ) use ( &$stack ): bool {
			foreach ( $stack as $frame ) {
				if ( $frame[0] === $tag ) {
					return true;
				}
			}
			return false;
		};
		$open = static function ( string $tag, bool $emit = true, string $attrs = '' ) use ( &$stack, &$out, &$line_start ): void {
			$stack[] = array( $tag, $emit );
			if ( $emit ) {
				$out .= '<' . $tag . $attrs . '>';
			}
			$line_start = true;
		};
		$ensure = static function () use ( &$stack, $open, $lists ): void {
			$top = $stack ? $stack[ count( $stack ) - 1 ][0] : null;
			if ( null === $top ) {
				$open( 'p' );
			} elseif ( in_array( $top, $lists, true ) ) {
				$open( 'li' );
			}
		};

		foreach ( $tokens as $token ) {
			if ( $truncated ) {
				break;
			}
			$top = $stack ? $stack[ count( $stack ) - 1 ][0] : null;
			switch ( $token['t'] ) {
				case 'text':
					$text = (string) preg_replace( '/\s+/u', ' ', (string) $token['v'] );
					if ( $line_start ) {
						$text = ltrim( $text, ' ' );
					}
					if ( '' === $text ) {
						break;
					}
					$ensure();
					$allowed = $max - self::length( $out ) - $closers();
					if ( self::length( self::escape( $text ) ) > $allowed ) {
						// Auf freien Platz kürzen, am Wortende, ohne eine Entity zu zerschneiden
						$cut = $text;
						while ( '' !== $cut && self::length( self::escape( $cut ) ) > max( 0, $allowed - 3 ) ) {
							$cut = self::substr( $cut, 0, self::length( $cut ) - 1 );
						}
						$space = self::strrpos( $cut, ' ' );
						if ( false !== $space && $space > self::length( $cut ) * 0.6 ) {
							$cut = self::substr( $cut, 0, $space );
						}
						$cut       = rtrim( $cut, " \t\n\r,;:.-" );
						$text      = '' !== $cut ? $cut . '…' : '';
						$truncated = true;
					}
					if ( '' !== $text ) {
						$out .= self::escape( $text );
						$stats['text'] += self::length( $text );
						if ( $in_link ) {
							$stats['link_text'] += self::length( $text );
						}
						$line_start = ' ' === substr( $text, -1 );
					}
					break;

				case 'br':
					if ( null === $top || in_array( $top, $lists, true ) || $line_start || self::length( $out ) + 4 + $closers() > $max ) {
						break;
					}
					$out        = rtrim( $out, ' ' ) . '<br>';
					$line_start = true;
					break;

				case 'break':
					// Blockelement ohne eigene Entsprechung: laufenden Absatz beenden (Listen bleiben offen)
					while ( $stack && ! in_array( $stack[ count( $stack ) - 1 ][0], $lists, true ) && 'li' !== $stack[ count( $stack ) - 1 ][0] ) {
						$pop_one();
					}
					if ( $stack && 'li' === $stack[ count( $stack ) - 1 ][0] ) {
						$pop_one();
					}
					$line_start = true;
					break;

				case 'open':
					$tag = (string) $token['tag'];
					if ( self::length( $out ) + strlen( $tag ) * 2 + 8 + $closers() > $max ) {
						$truncated = true;
						break;
					}
					if ( 'p' === $tag || 'h2' === $tag || 'h3' === $tag || 'h4' === $tag ) {
						if ( $inside( 'li' ) ) {
							// In Listenpunkten kein Absatz: Umbruch statt Block
							if ( ! $line_start ) {
								$out        = rtrim( $out, ' ' ) . '<br>';
								$line_start = true;
							}
							break;
						}
						$close_all();
						$open( $tag );
					} elseif ( 'ul' === $tag || 'ol' === $tag ) {
						if ( 'li' === $top ) {
							$depth = 0;
							foreach ( $stack as $frame ) {
								$depth += in_array( $frame[0], $lists, true ) ? 1 : 0;
							}
							if ( $depth >= 2 ) {
								break; // höchstens zwei Ebenen
							}
						} else {
							$close_all();
						}
						$open( $tag );
					} elseif ( 'li' === $tag ) {
						$has_list = false;
						foreach ( $stack as $frame ) {
							$has_list = $has_list || in_array( $frame[0], $lists, true );
						}
						if ( ! $has_list ) {
							// Listenpunkt ohne Liste: wie ein Absatz behandeln
							$close_all();
							$open( 'p' );
							break;
						}
						while ( $stack && ! in_array( $stack[ count( $stack ) - 1 ][0], $lists, true ) ) {
							$pop_one();
						}
						$open( 'li' );
					} elseif ( 'a' === $tag ) {
						if ( $inside( 'a' ) ) {
							$pop_to( 'a' );
						}
						$ensure();
						if ( $links && ! empty( $token['href'] ) ) {
							++$stats['links'];
							$open( 'a', true, ' href="' . self::escape_attr( (string) $token['href'] ) . '" rel="nofollow sponsored noopener"' );
							$in_link = true;
						} else {
							++$stats['removed'];
							$open( 'a', false );
						}
						$line_start = false;
					} else {
						// strong, em
						$ensure();
						$open( $tag );
						$line_start = false;
					}
					break;

				case 'close':
					if ( ! $pop_to( (string) $token['tag'] ) ) {
						break;
					}
					// Nach einem Block beginnt eine neue Zeile, nach Hervorhebungen und Links läuft der Satz weiter
					if ( in_array( $token['tag'], $blocks, true ) || in_array( $token['tag'], $lists, true ) ) {
						$line_start = true;
					}
					break;
			}
		}
		$close_all();
		for ( $i = 0; $i < 3; $i++ ) {
			$out = (string) preg_replace(
				array( '#<a [^>]*>(?: )*</a>#', '#<(strong|em)>(?: )*</\1>#', '#<(p|li|h2|h3|h4)>(?:<br>| )*</\1>#', '#<(ul|ol)></\1>#' ),
				'',
				$out
			);
		}
		return array(
			'html'  => trim( $out ),
			'stats' => $stats,
		);
	}

	// ─── Hilfsfunktionen ─────────────────────────────────────────────────────

	/** Entities einmal auflösen (kein zweiter Durchgang), Steuerzeichen und Leerraum-Varianten bereinigen. */
	private static function decode( string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = str_replace( "\xC2\xA0", ' ', $value );
		return (string) preg_replace( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\xC2[\x80-\x9f]|\xE2\x80[\x8b-\x8f\xa8-\xae]|\xE2\x81[\xa6-\xa9]|\xEF\xBB\xBF/', '', $value );
	}

	private static function escape( string $text ): string {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );
	}

	private static function escape_attr( string $text ): string {
		return str_replace( array( '"', "'" ), array( '&quot;', '&#39;' ), self::escape( $text ) );
	}

	/** Ungültige UTF-8-Folgen entfernen. */
	private static function utf8( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		return (string) preg_replace( '/[^\x09\x0a\x0d\x20-\x7e]/', '', $text );
	}

	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}

	/** @return int|false Position des letzten Vorkommens in Zeichen */
	private static function strrpos( string $haystack, string $needle ) {
		return function_exists( 'mb_strrpos' ) ? mb_strrpos( $haystack, $needle ) : strrpos( $haystack, $needle );
	}

	private static function substr( string $text, int $start, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, $start, $length ) : substr( $text, $start, $length );
	}
}
