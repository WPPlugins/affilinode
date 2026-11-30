<?php
/**
 * Platzhalter-Sprache der eigenen Vorlagen (#79): ein kleiner, Mustache-ähnlicher Parser ohne eval, ohne PHP-Ausführung
 * und ohne Abhängigkeit.
 *
 * Sprache:
 *   {{title}}                      Wert, escaped (im Text mit esc_html, in Attributwerten mit esc_attr, in href/src als URL)
 *   {{{button}}}                   fertiges HTML eines Helfers (nur Werte vom Typ TemplateHtml, sonst escaped)
 *   <a {{{link_attrs}}}>…</a>      href, rel, target und Tracking eines Affiliate-Links (nur in einem <a>-Tag)
 *   {{#offers}}…{{/offers}}        Abschnitt: Liste → je Eintrag, sonst einmal, wenn der Wert „wahr“ ist
 *   {{^offers}}…{{/offers}}        Umkehrung: nur, wenn der Wert leer bzw. „falsch“ ist
 *   {{#each offers}}…{{/each}}     Schleife (wie ein Abschnitt)
 *   {{#if rating}}…{{else}}…{{/if}}, {{#unless stale}}…{{/unless}}
 *   {{@index}} {{@number}} {{@first}} {{@last}} {{.}}   in Schleifen; {{! Kommentar }}
 *   Pfade mit Punkt: {{best.price}} (höchstens vier Teile, nur Buchstaben, Ziffern, _)
 *
 * Sicherheit:
 * - Platzhalter liefern nur Daten (Arrays, Texte, Zahlen, TemplateHtml); es gibt keine Funktionen, keine Methoden-
 *   aufrufe, keine Teilvorlagen, keine Rekursion. Objekte außer TemplateHtml und den Closures des Plugins (verzögert
 *   berechnete Werte) gelten als leer.
 * - Beim Übersetzen wird der HTML-Kontext jedes Platzhalters bestimmt (Text, Attributwert, im Tag, Kommentar,
 *   <script>/<style>): Platzhalter in Ereignis-Attributen (on…), ohne Anführungszeichen, in Kommentaren oder in
 *   <script>/<style> sind Fehler; {{{…}}} nur zwischen Tags, {{{link_attrs}}} nur in <a …>.
 * - Ungeescapte Teile kommen nicht direkt in die Ausgabe, sondern als Marke (<acp-slot>), die erst nach der Bereinigung
 *   (wp_kses in CustomTemplates) ersetzt wird – so prüft wp_kses nur, was die Vorlage selbst schreibt.
 * - Grenzen: Größe der Vorlage, Verschachtelungstiefe, Anzahl der Platzhalter, Schleifendurchläufe, Größe der Ausgabe.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TemplateLanguage {

	/** Höchstlänge einer Vorlage (Bytes). */
	public const MAX_SOURCE = 30000;

	/** Höchste Verschachtelungstiefe von Abschnitten und Bedingungen. */
	public const MAX_DEPTH = 8;

	/** Höchstzahl der Platzhalter einer Vorlage. */
	public const MAX_TAGS = 1500;

	/** Höchstgröße der Ausgabe (Bytes); danach bricht die Ausgabe ab. */
	public const MAX_OUTPUT = 300000;

	/** Höchstzahl der Schleifendurchläufe je Ausgabe. */
	public const MAX_LOOPS = 2000;

	/** Höchstzahl der Teile eines Pfads (a.b.c.d). */
	public const MAX_PATH = 4;

	/** Attribute, deren Wert eine URL ist (Platzhalter darin über View::url()). */
	private const URL_ATTRS = array( 'href', 'src', 'action', 'formaction', 'poster', 'cite', 'background', 'xlink:href', 'data', 'ping', 'longdesc', 'manifest', 'codebase' );

	/** Elemente, deren Inhalt kein HTML ist (Platzhalter darin sind Fehler). */
	private const RAW_TEXT = array( 'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext' );

	/** Attribute, die View::link_attr_list() setzt – in einem <a {{{link_attrs}}}> zählen nur seine Werte. */
	private const LINK_OWNED = array( 'href', 'rel', 'target', 'ping', 'data-content-target' );

	/** @var array<string, array> Übersetzte Vorlagen je md5 der Quelle. */
	private static array $compiled = array();

	// ─── Übersetzen ─────────────────────────────────────────────────────────────

	/**
	 * Vorlage übersetzen.
	 *
	 * @return array{tree: array, errors: array<int, array{line: int, message: string}>, vars: array<string, true>}
	 */
	public static function compile( string $source ): array {
		$key = md5( $source );
		if ( isset( self::$compiled[ $key ] ) ) {
			return self::$compiled[ $key ];
		}
		$result = self::parse( $source );
		if ( count( self::$compiled ) > 50 ) {
			self::$compiled = array();
		}
		return self::$compiled[ $key ] = $result;
	}

	/**
	 * @return array{tree: array, errors: array<int, array{line: int, message: string}>, vars: array<string, true>}
	 */
	private static function parse( string $source ): array {
		$errors = array();
		if ( strlen( $source ) > self::MAX_SOURCE ) {
			return array(
				'tree'   => array(),
				/* translators: %s: maximum number of characters */
				'errors' => array( self::error( 1, sprintf( __( 'The template is longer than %s characters.', 'affilinode' ), number_format_i18n( self::MAX_SOURCE ) ) ) ),
				'vars'   => array(),
			);
		}
		if ( 1 !== preg_match( '//u', $source ) ) {
			return array(
				'tree'   => array(),
				'errors' => array( self::error( 1, __( 'The template is not valid UTF-8 text.', 'affilinode' ) ) ),
				'vars'   => array(),
			);
		}

		$html  = self::html_state();
		$vars  = array();
		$tags  = 0;
		$stack = array( self::frame( 'root', array(), '', 1 ) );
		$pos   = 0;
		$len   = strlen( $source );
		while ( $pos < $len ) {
			$open = strpos( $source, '{{', $pos );
			if ( false === $open ) {
				self::text( $stack, substr( $source, $pos ), $html );
				break;
			}
			if ( $open > $pos ) {
				self::text( $stack, substr( $source, $pos, $open - $pos ), $html );
			}
			$line   = substr_count( $source, "\n", 0, $open ) + 1;
			$triple = '{' === ( $source[ $open + 2 ] ?? '' );
			$close  = strpos( $source, $triple ? '}}}' : '}}', $open + ( $triple ? 3 : 2 ) );
			if ( false === $close ) {
				$errors[] = self::error( $line, __( 'A placeholder is not closed with }}.', 'affilinode' ) );
				break;
			}
			$inner = trim( substr( $source, $open + ( $triple ? 3 : 2 ), $close - $open - ( $triple ? 3 : 2 ) ) );
			$pos   = $close + ( $triple ? 3 : 2 );
			if ( ++$tags > self::MAX_TAGS ) {
				/* translators: %s: maximum number of placeholders */
				$errors[] = self::error( $line, sprintf( __( 'The template has more than %s placeholders.', 'affilinode' ), number_format_i18n( self::MAX_TAGS ) ) );
				break;
			}
			$raw = $triple;
			if ( ! $triple && str_starts_with( $inner, '&' ) ) {
				$raw   = true;
				$inner = trim( substr( $inner, 1 ) );
			}
			if ( $raw ) {
				self::raw_tag( $stack, $inner, $line, $html, $errors, $vars );
				continue;
			}
			if ( '' === $inner ) {
				$errors[] = self::error( $line, __( 'Empty placeholder {{}}.', 'affilinode' ) );
				continue;
			}
			$first = $inner[0];
			if ( '!' === $first ) {
				continue; // Kommentar
			}
			if ( '#' === $first || '^' === $first ) {
				self::open_block( $stack, $inner, $line, $errors, $vars );
				continue;
			}
			if ( '/' === $first ) {
				self::close_block( $stack, trim( substr( $inner, 1 ) ), $line, $errors );
				continue;
			}
			if ( 'else' === $inner ) {
				$top = count( $stack ) - 1;
				if ( 0 === $top || $stack[ $top ]['in_else'] ) {
					$errors[] = self::error( $line, __( '{{else}} only belongs inside {{#if}}, {{#unless}}, {{#each}} or a section.', 'affilinode' ) );
				} else {
					$stack[ $top ]['in_else'] = true;
				}
				continue;
			}
			self::var_tag( $stack, $inner, $line, $html, $errors, $vars );
		}

		while ( count( $stack ) > 1 ) {
			$frame = array_pop( $stack );
			/* translators: %s: name of the section, e.g. #if */
			$errors[] = self::error( $frame['line'], sprintf( __( '{{%s}} is not closed.', 'affilinode' ), $frame['label'] ) );
		}
		return array(
			'tree'   => $errors ? array() : $stack[0]['children'],
			'errors' => $errors,
			'vars'   => $vars,
		);
	}

	/** @return array{line: int, message: string} */
	private static function error( int $line, string $message ): array {
		return array(
			'line'    => $line,
			'message' => $message,
		);
	}

	/**
	 * Rahmen eines offenen Abschnitts.
	 *
	 * @param array|string $path Pfad.
	 */
	private static function frame( string $kind, $path, string $label, int $line ): array {
		return array(
			'kind'     => $kind,
			'path'     => $path,
			'label'    => $label,
			'line'     => $line,
			'children' => array(),
			'else'     => array(),
			'in_else'  => false,
		);
	}

	/**
	 * Knoten an den obersten Rahmen anhängen.
	 *
	 * @param array $stack Rahmen.
	 * @param array $node  Knoten.
	 */
	private static function append( array &$stack, array $node ): void {
		$top = count( $stack ) - 1;
		if ( $stack[ $top ]['in_else'] ) {
			$stack[ $top ]['else'][] = $node;
		} else {
			$stack[ $top ]['children'][] = $node;
		}
	}

	/**
	 * Text anhängen und den HTML-Zustand fortschreiben.
	 *
	 * @param array $stack Rahmen.
	 * @param array $html  HTML-Zustand.
	 */
	private static function text( array &$stack, string $text, array &$html ): void {
		if ( '' === $text ) {
			return;
		}
		self::feed( $html, $text );
		self::append( $stack, array( 't', $text ) );
	}

	/**
	 * Pfad lesen: „.“/„this“ (aktueller Wert), @index/@number/@first/@last oder a.b.c; null = ungültig.
	 *
	 * @return array<int, string>|string|null
	 */
	private static function path( string $raw ) {
		$raw = trim( $raw );
		if ( '.' === $raw || 'this' === $raw ) {
			return array();
		}
		if ( in_array( $raw, array( '@index', '@number', '@first', '@last' ), true ) ) {
			return $raw;
		}
		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/', $raw ) ) {
			return null;
		}
		$parts = explode( '.', $raw );
		return count( $parts ) <= self::MAX_PATH ? $parts : null;
	}

	/**
	 * @param array $errors Fehler.
	 */
	private static function bad_path( string $raw, int $line, array &$errors ): void {
		$short = function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 40 ) : (string) preg_replace( '/^(.{0,40}).*$/us', '$1', $raw );
		/* translators: %s: the placeholder as written */
		$errors[] = self::error( $line, sprintf( __( 'Unknown placeholder syntax: {{%s}}. Allowed are names like title or best.price.', 'affilinode' ), $short ) );
	}

	/**
	 * Gebrauchte Variable merken (erster Teil des Pfads).
	 *
	 * @param array<string, true>       $vars Variablen.
	 * @param array<int, string>|string $path Pfad.
	 */
	private static function note_var( array &$vars, $path ): void {
		if ( is_array( $path ) && isset( $path[0] ) ) {
			$vars[ $path[0] ] = true;
		}
	}

	/**
	 * {{name}} – escaped.
	 *
	 * @param array $stack  Rahmen.
	 * @param array $html   HTML-Zustand.
	 * @param array $errors Fehler.
	 * @param array $vars   Variablen.
	 */
	private static function var_tag( array &$stack, string $inner, int $line, array $html, array &$errors, array &$vars ): void {
		$path = self::path( $inner );
		if ( null === $path ) {
			self::bad_path( $inner, $line, $errors );
			return;
		}
		$ctx = self::context( $html );
		$url = false;
		switch ( $ctx['kind'] ) {
			case 'text':
				break;
			case 'attr':
				if ( str_starts_with( $ctx['attr'], 'on' ) ) {
					/* translators: %s: attribute name, e.g. onclick */
					$errors[] = self::error( $line, sprintf( __( 'Placeholders are not allowed in the event attribute %s.', 'affilinode' ), $ctx['attr'] ) );
					return;
				}
				$url = in_array( $ctx['attr'], self::URL_ATTRS, true );
				break;
			default:
				$errors[] = self::error( $line, self::context_error( $ctx['kind'] ) );
				return;
		}
		self::note_var( $vars, $path );
		self::append( $stack, array( 'v', $path, $url ) );
	}

	/**
	 * {{{name}}} bzw. {{&name}} – fertiges HTML eines Helfers, {{{link_attrs}}} im <a>-Tag.
	 *
	 * @param array $stack  Rahmen.
	 * @param array $html   HTML-Zustand.
	 * @param array $errors Fehler.
	 * @param array $vars   Variablen.
	 */
	private static function raw_tag( array &$stack, string $inner, int $line, array $html, array &$errors, array &$vars ): void {
		$path = self::path( $inner );
		if ( null === $path || ! is_array( $path ) || ! $path ) {
			self::bad_path( $inner, $line, $errors );
			return;
		}
		$ctx   = self::context( $html );
		$attrs = 'link_attrs' === $path[ count( $path ) - 1 ];
		if ( $attrs ) {
			if ( 'tag' !== $ctx['kind'] || 'a' !== $ctx['tag'] ) {
				$errors[] = self::error( $line, __( '{{{link_attrs}}} belongs inside an <a> tag, e.g. <a class="my-link" {{{link_attrs}}}>.', 'affilinode' ) );
				return;
			}
		} elseif ( 'text' !== $ctx['kind'] ) {
			$errors[] = self::error( $line, __( 'Placeholders with three braces {{{…}}} only belong between tags, not inside a tag or an attribute.', 'affilinode' ) );
			return;
		}
		self::note_var( $vars, $path );
		self::append( $stack, array( 'r', $path, $attrs ? 'attrs' : 'html' ) );
	}

	/** Meldung zu einem Platzhalter an falscher Stelle. */
	private static function context_error( string $kind ): string {
		switch ( $kind ) {
			case 'unquoted':
				return __( 'Put attribute values with placeholders in quotes, e.g. class="{{badge_type}}".', 'affilinode' );
			case 'tag':
			case 'name':
				return __( 'Placeholders only belong in attribute values or between tags, not in tag or attribute names.', 'affilinode' );
			case 'comment':
				return __( 'Placeholders are not allowed inside HTML comments.', 'affilinode' );
			default:
				return __( 'Placeholders are not allowed inside <script>, <style>, <textarea> or similar elements.', 'affilinode' );
		}
	}

	/**
	 * {{#name}}, {{^name}}, {{#if x}}, {{#unless x}}, {{#each x}} öffnen.
	 *
	 * @param array $stack  Rahmen.
	 * @param array $errors Fehler.
	 * @param array $vars   Variablen.
	 */
	private static function open_block( array &$stack, string $inner, int $line, array &$errors, array &$vars ): void {
		$inverted = '^' === $inner[0];
		$rest     = trim( substr( $inner, 1 ) );
		$kind     = $inverted ? 'inv' : 'sec';
		$label    = '' !== $rest ? $rest : '#';
		$name     = $rest;
		if ( ! $inverted && preg_match( '/^(if|unless|each)(?:\s+(.*))?$/s', $rest, $m ) ) {
			$kind = $m[1];
			$rest = trim( $m[2] ?? '' );
			$name = $m[1];
			if ( '' === $rest ) {
				/* translators: %s: helper name, e.g. if */
				$errors[] = self::error( $line, sprintf( __( '{{#%s}} needs a value, e.g. {{#if rating}}.', 'affilinode' ), $m[1] ) );
				return;
			}
			$label = '#' . $m[1];
		} else {
			$label = ( $inverted ? '^' : '#' ) . $rest;
		}
		$path = self::path( $rest );
		if ( null === $path || ( is_string( $path ) && 'sec' !== $kind && 'inv' !== $kind && 'if' !== $kind && 'unless' !== $kind ) ) {
			self::bad_path( $rest, $line, $errors );
			return;
		}
		if ( count( $stack ) > self::MAX_DEPTH ) {
			/* translators: %s: maximum depth */
			$errors[] = self::error( $line, sprintf( __( 'Sections and conditions are nested more than %s levels deep.', 'affilinode' ), number_format_i18n( self::MAX_DEPTH ) ) );
			return;
		}
		self::note_var( $vars, $path );
		$frame         = self::frame( $kind, $path, $label, $line );
		$frame['name'] = $name;
		$stack[]       = $frame;
	}

	/**
	 * {{/name}} schließen.
	 *
	 * @param array $stack  Rahmen.
	 * @param array $errors Fehler.
	 */
	private static function close_block( array &$stack, string $name, int $line, array &$errors ): void {
		$top = count( $stack ) - 1;
		if ( 0 === $top ) {
			/* translators: %s: closing tag as written */
			$errors[] = self::error( $line, sprintf( __( '{{/%s}} closes nothing.', 'affilinode' ), $name ) );
			return;
		}
		$frame = $stack[ $top ];
		if ( $frame['name'] !== $name ) {
			/* translators: 1: closing tag as written, 2: expected closing tag */
			$errors[] = self::error( $line, sprintf( __( '{{/%1$s}} does not match – expected {{/%2$s}}.', 'affilinode' ), $name, $frame['name'] ) );
			return;
		}
		array_pop( $stack );
		self::append( $stack, array( 'b', $frame['kind'], $frame['path'], $frame['children'], $frame['else'] ) );
	}

	// ─── HTML-Kontext ───────────────────────────────────────────────────────────

	/** Anfangszustand: Text. */
	private static function html_state(): array {
		return array(
			's'    => 'text',
			'tag'  => '',
			'attr' => '',
			'raw'  => '',
		);
	}

	/**
	 * Kontext eines Platzhalters an der aktuellen Stelle.
	 *
	 * @param array $html HTML-Zustand.
	 * @return array{kind: string, tag: string, attr: string}
	 */
	private static function context( array $html ): array {
		$map  = array(
			'text'       => 'text',
			'dq'         => 'attr',
			'sq'         => 'attr',
			'beforevalue' => 'unquoted',
			'uq'         => 'unquoted',
			'intag'      => 'tag',
			'afterattr'  => 'tag',
			'tagname'    => 'name',
			'lt'         => 'name',
			'attrname'   => 'name',
			'endtag'     => 'name',
			'comment'    => 'comment',
			'rawtext'    => 'rawtext',
		);
		return array(
			'kind' => $map[ $html['s'] ] ?? 'rawtext',
			'tag'  => strtolower( $html['tag'] ),
			'attr' => strtolower( $html['attr'] ),
		);
	}

	/**
	 * HTML-Zustand über einen Textteil fortschreiben (vereinfachter Tokenizer nach HTML5).
	 *
	 * @param array $html HTML-Zustand.
	 */
	private static function feed( array &$html, string $text ): void {
		$n = strlen( $text );
		$i = 0;
		while ( $i < $n ) {
			$s = $html['s'];
			if ( 'comment' === $s ) {
				$end = strpos( $text, '-->', $i );
				if ( false === $end ) {
					return;
				}
				$i          = $end + 3;
				$html['s'] = 'text';
				continue;
			}
			if ( 'rawtext' === $s ) {
				$end = stripos( $text, '</' . $html['raw'], $i );
				if ( false === $end ) {
					return;
				}
				$i          = $end + 2 + strlen( $html['raw'] );
				$html['s'] = 'endtag';
				continue;
			}
			$c = $text[ $i ];
			switch ( $s ) {
				case 'lt':
					// „<“ am Ende des vorigen Textteils, z. B. <{{tag}} – der Platzhalter dazwischen war ein Fehler
					$html['s'] = 'text';
					if ( ctype_alpha( $c ) ) {
						$html['s']   = 'tagname';
						$html['tag'] = $c;
					} elseif ( '/' === $c ) {
						$html['s'] = 'endtag';
					} else {
						continue 2; // Zeichen als Text neu lesen
					}
					break;
				case 'text':
					if ( '<' === $c && $i + 1 === $n ) {
						$html['s'] = 'lt';
						break;
					}
					if ( '<' === $c ) {
						$next = $text[ $i + 1 ] ?? '';
						if ( '!' === $next && '<!--' === substr( $text, $i, 4 ) ) {
							$html['s'] = 'comment';
							$i        += 4;
							continue 2;
						}
						if ( ctype_alpha( $next ) ) {
							$html['s']   = 'tagname';
							$html['tag'] = '';
						} elseif ( '/' === $next ) {
							$html['s'] = 'endtag';
							++$i;
						}
					}
					break;
				case 'tagname':
					if ( ctype_space( $c ) || '/' === $c ) {
						$html['s'] = 'intag';
					} elseif ( '>' === $c ) {
						self::enter( $html );
					} else {
						$html['tag'] .= $c;
					}
					break;
				case 'endtag':
					if ( '>' === $c ) {
						$html['s'] = 'text';
					}
					break;
				case 'intag':
				case 'afterattr':
					if ( '>' === $c ) {
						self::enter( $html );
					} elseif ( '=' === $c && 'afterattr' === $s ) {
						$html['s'] = 'beforevalue';
					} elseif ( ! ctype_space( $c ) && '/' !== $c ) {
						$html['s']    = 'attrname';
						$html['attr'] = $c;
					}
					break;
				case 'attrname':
					if ( '=' === $c ) {
						$html['s'] = 'beforevalue';
					} elseif ( '>' === $c ) {
						self::enter( $html );
					} elseif ( ctype_space( $c ) ) {
						$html['s'] = 'afterattr';
					} elseif ( '/' === $c ) {
						$html['s'] = 'intag';
					} else {
						$html['attr'] .= $c;
					}
					break;
				case 'beforevalue':
					if ( '"' === $c ) {
						$html['s'] = 'dq';
					} elseif ( "'" === $c ) {
						$html['s'] = 'sq';
					} elseif ( '>' === $c ) {
						self::enter( $html );
					} elseif ( ! ctype_space( $c ) ) {
						$html['s'] = 'uq';
					}
					break;
				case 'dq':
					if ( '"' === $c ) {
						$html['s'] = 'intag';
					}
					break;
				case 'sq':
					if ( "'" === $c ) {
						$html['s'] = 'intag';
					}
					break;
				case 'uq':
					if ( ctype_space( $c ) ) {
						$html['s'] = 'intag';
					} elseif ( '>' === $c ) {
						self::enter( $html );
					}
					break;
			}
			++$i;
		}
	}

	/**
	 * Ende eines Start-Tags: Inhalt ist Text oder (script, style …) Rohtext.
	 *
	 * @param array $html HTML-Zustand.
	 */
	private static function enter( array &$html ): void {
		$tag = strtolower( $html['tag'] );
		if ( in_array( $tag, self::RAW_TEXT, true ) ) {
			$html['s']   = 'rawtext';
			$html['raw'] = $tag;
			return;
		}
		$html['s'] = 'text';
	}

	// ─── Ausgeben ───────────────────────────────────────────────────────────────

	/** Marke dieser Ausgabe (ungeescapte Teile, Link-Attribute). */
	private string $nonce;

	/** @var array<int, string> Ungeescapte Teile. */
	private array $slots = array();

	/** @var array<int, array<string, mixed>> Link-Attribute. */
	private array $links = array();

	/** @var array<string, true> Ausgegebene ungeescapte Teile (Name des Werts). */
	private array $used = array();

	private int $loops = 0;

	private int $size = 0;

	private bool $stopped = false;

	/** @var \SplObjectStorage<\Closure, mixed> Ergebnisse verzögert berechneter Werte. */
	private \SplObjectStorage $lazy;

	private function __construct( string $nonce ) {
		$this->nonce = $nonce;
		$this->lazy  = new \SplObjectStorage();
	}

	/**
	 * Übersetzte Vorlage mit Daten ausgeben.
	 *
	 * Ergebnis: html mit Marken für ungeescapte Teile und Link-Attribute (erst fill() setzt sie ein), used = Namen der
	 * ausgegebenen ungeescapten Teile (z. B. disclaimer), truncated = Grenze erreicht.
	 *
	 * @param array                $tree Baum aus compile().
	 * @param array<string, mixed> $data Daten.
	 * @return array{html: string, slots: array<int, string>, links: array<int, array>, used: array<string, true>, nonce: string, truncated: bool}
	 */
	public static function render( array $tree, array $data, ?string $nonce = null ): array {
		$run  = new self( $nonce ?? bin2hex( random_bytes( 6 ) ) );
		$html = $run->walk(
			$tree,
			array(
				array(
					'v' => $data,
					'i' => null,
					'n' => null,
				),
			)
		);
		return array(
			'html'      => $html,
			'slots'     => $run->slots,
			'links'     => $run->links,
			'used'      => $run->used,
			'nonce'     => $run->nonce,
			'truncated' => $run->stopped,
		);
	}

	/**
	 * @param array $nodes Knoten.
	 * @param array $stack Kontext (oberster zuletzt).
	 */
	private function walk( array $nodes, array $stack ): string {
		$out = '';
		foreach ( $nodes as $node ) {
			if ( $this->stopped ) {
				break;
			}
			switch ( $node[0] ) {
				case 't':
					$piece = $node[1];
					break;
				case 'v':
					$piece = $this->escaped( $this->resolve( $node[1], $stack ), $node[2] );
					break;
				case 'r':
					$piece = $this->raw( $node[1], $node[2], $stack );
					break;
				default:
					$piece = $this->block( $node, $stack );
			}
			$this->size += strlen( $piece );
			if ( $this->size > self::MAX_OUTPUT ) {
				$this->stopped = true;
				break;
			}
			$out .= $piece;
		}
		return $out;
	}

	/**
	 * Abschnitt, Bedingung oder Schleife.
	 *
	 * @param array $node  Knoten b.
	 * @param array $stack Kontext.
	 */
	private function block( array $node, array $stack ): string {
		[ , $kind, $path, $children, $else ] = $node;
		$value  = $this->resolve( $path, $stack );
		$truthy = self::truthy( $value );
		if ( 'if' === $kind || 'unless' === $kind ) {
			return $this->walk( ( 'if' === $kind ) === $truthy ? $children : $else, $stack );
		}
		if ( 'inv' === $kind ) {
			return $this->walk( $truthy ? $else : $children, $stack );
		}
		if ( ! $truthy ) {
			return $this->walk( $else, $stack );
		}
		$list = is_array( $value ) && ( array_is_list( $value ) || 'each' === $kind );
		if ( ! $list ) {
			$stack[] = array(
				'v' => $value,
				'i' => null,
				'n' => null,
			);
			return $this->walk( $children, $stack );
		}
		$out   = '';
		$items = array_values( $value );
		$count = count( $items );
		foreach ( $items as $i => $item ) {
			if ( ++$this->loops > self::MAX_LOOPS ) {
				$this->stopped = true;
				break;
			}
			$frame   = array(
				'v' => $item,
				'i' => $i,
				'n' => $count,
			);
			$out    .= $this->walk( $children, array_merge( $stack, array( $frame ) ) );
			if ( $this->stopped ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Wert eines Pfads: erster Teil von innen nach außen gesucht, weitere Teile im gefundenen Array.
	 *
	 * @param array<int, string>|string $path  Pfad.
	 * @param array                     $stack Kontext.
	 * @return mixed
	 */
	private function resolve( $path, array $stack ) {
		$top = $stack[ count( $stack ) - 1 ];
		if ( is_string( $path ) ) {
			// @index, @number, @first, @last: aus der innersten Schleife
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				if ( null !== $stack[ $i ]['i'] ) {
					$index = (int) $stack[ $i ]['i'];
					$count = (int) $stack[ $i ]['n'];
					return match ( $path ) {
						'@index'  => $index,
						'@number' => $index + 1,
						'@first'  => 0 === $index,
						default   => $index === $count - 1,
					};
				}
			}
			return null;
		}
		if ( ! $path ) {
			return $this->value( $top['v'] );
		}
		$value = null;
		$found = false;
		for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
			$frame = $this->value( $stack[ $i ]['v'] );
			if ( is_array( $frame ) && array_key_exists( $path[0], $frame ) ) {
				$value = $this->value( $frame[ $path[0] ] );
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return null;
		}
		$count = count( $path );
		for ( $i = 1; $i < $count; $i++ ) {
			if ( ! is_array( $value ) || ! array_key_exists( $path[ $i ], $value ) ) {
				return null;
			}
			$value = $this->value( $value[ $path[ $i ] ] );
		}
		return $value;
	}

	/**
	 * Verzögert berechnete Werte auflösen (einmal je Ausgabe); fremde Objekte gelten als leer.
	 *
	 * @param mixed $value Wert.
	 * @return mixed
	 */
	private function value( $value ) {
		if ( $value instanceof \Closure ) {
			if ( ! $this->lazy->contains( $value ) ) {
				$this->lazy[ $value ] = $value();
			}
			$value = $this->lazy[ $value ];
		}
		if ( is_object( $value ) && ! $value instanceof TemplateHtml ) {
			return null;
		}
		return $value;
	}

	/**
	 * „Wahr“ für Bedingungen: nicht null, false, '', '0', 0, leeres Array oder leeres HTML.
	 *
	 * @param mixed $value Wert.
	 */
	public static function truthy( $value ): bool {
		if ( $value instanceof TemplateHtml ) {
			return ! $value->is_empty();
		}
		if ( is_array( $value ) ) {
			return (bool) $value;
		}
		if ( is_string( $value ) ) {
			return '' !== trim( $value ) && '0' !== $value;
		}
		return (bool) $value;
	}

	/**
	 * Wert als Text (für {{…}}).
	 *
	 * @param mixed $value Wert.
	 */
	private static function plain( $value ): string {
		if ( $value instanceof TemplateHtml ) {
			return $value->is_attrs() ? '' : trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( $value->html ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure function, also used without WordPress; wp_strip_all_tags() would change the result.
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( is_int( $value ) || is_float( $value ) || is_string( $value ) ) {
			return (string) $value;
		}
		return '';
	}

	/**
	 * {{…}}: escaped – als URL in href/src, sonst als Text bzw. Attributwert.
	 *
	 * @param mixed $value Wert.
	 */
	private function escaped( $value, bool $url ): string {
		$text = self::plain( $value );
		if ( '' === $text ) {
			return '';
		}
		if ( $url ) {
			return View::url( $text );
		}
		return function_exists( 'esc_attr' ) ? esc_attr( $text ) : htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * {{{…}}}: Marke für fertiges HTML bzw. Link-Attribute; andere Werte escaped.
	 *
	 * @param array<int, string> $path  Pfad.
	 * @param array              $stack Kontext.
	 */
	private function raw( array $path, string $mode, array $stack ): string {
		$value = $this->resolve( $path, $stack );
		if ( 'attrs' === $mode ) {
			if ( ! $value instanceof TemplateHtml || ! $value->is_attrs() ) {
				return '';
			}
			$n                 = count( $this->links );
			$this->links[ $n ] = (array) $value->attrs;
			$this->used[ $path[ count( $path ) - 1 ] ] = true;
			return ' data-acp-la="' . $this->nonce . '-' . $n . '"';
		}
		if ( ! $value instanceof TemplateHtml ) {
			return $this->escaped( $value, false );
		}
		if ( $value->is_attrs() || '' === $value->html ) {
			return '';
		}
		$n                 = count( $this->slots );
		$this->slots[ $n ] = $value->html;
		$this->used[ $path[ count( $path ) - 1 ] ] = true;
		return '<acp-slot data-acp-slot="' . $this->nonce . '-' . $n . '"></acp-slot>';
	}

	// ─── Nach der Bereinigung ───────────────────────────────────────────────────

	/**
	 * Marken einsetzen (nach wp_kses): Link-Attribute in <a {{{link_attrs}}}> (eigene href, rel, target und Tracking-
	 * Attribute der Vorlage fallen weg), rel="sponsored nofollow" an jedem anderen Link der Vorlage, dann die
	 * ungeescapten Teile. Unbekannte Marken entfallen.
	 *
	 * @param string $html   Bereinigte Ausgabe von render().
	 * @param array  $result Ergebnis von render().
	 */
	public static function fill( string $html, array $result ): string {
		$nonce = (string) $result['nonce'];
		$links = (array) $result['links'];
		$html  = (string) preg_replace_callback(
			'/<a(?=[\s>\/])((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i',
			static function ( array $m ) use ( $nonce, $links ): string {
				$attrs = self::split_attrs( $m[1] );
				$mark  = null;
				foreach ( $attrs as $attr ) {
					if ( 'data-acp-la' === $attr['name'] ) {
						$mark = $attr['value'];
					}
				}
				if ( null !== $mark ) {
					$link = preg_match( '/^' . preg_quote( $nonce, '/' ) . '-(\d+)$/', (string) $mark, $mm ) ? ( $links[ (int) $mm[1] ] ?? null ) : null;
					$kept = '';
					foreach ( $attrs as $attr ) {
						if ( ! in_array( $attr['name'], self::LINK_OWNED, true ) && ! str_starts_with( $attr['name'], 'data-acp-' ) ) {
							$kept .= ' ' . $attr['raw'];
						}
					}
					return '<a' . $kept . ( is_array( $link ) ? View::attrs_html( $link ) : '' ) . '>';
				}
				return '<a' . self::with_rel( $attrs ) . '>';
			},
			$html
		);
		// Link-Marken an anderen Tags als <a> entfallen
		$html  = (string) preg_replace( '/\sdata-acp-la\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $html );
		$slots = (array) $result['slots'];
		$html  = (string) preg_replace_callback(
			'#<acp-slot\s+data-acp-slot\s*=\s*"([^"]*)"\s*/?>\s*(?:</acp-slot>)?#i',
			static function ( array $m ) use ( $nonce, $slots ): string {
				return preg_match( '/^' . preg_quote( $nonce, '/' ) . '-(\d+)$/', $m[1], $mm ) ? (string) ( $slots[ (int) $mm[1] ] ?? '' ) : '';
			},
			$html
		);
		return (string) preg_replace( '#</?acp-slot\b[^>]*>#i', '', $html );
	}

	/**
	 * Zusätzliche Bereinigung eigener Vorlagen (für alle Benutzer), nach wp_kses und vor fill() (Audit Niedrig 6):
	 *
	 *  - data:-Adressen nur als Bild (img src mit data:image/…;base64) – wp_kses erlaubt das Protokoll für die
	 *    Demo-Bilder in allen URL-Attributen;
	 *  - keine data-acp-*-Attribute außer den eigenen Marken (data-acp-slot, data-acp-la): Die Skripte des Plugins
	 *    lesen daraus ihre Konfiguration;
	 *  - keine id/name, die globale Namen der Skripte überdecken (window.affilinode…, acpLoader).
	 */
	public static function untrusted_attrs( string $html ): string {
		return (string) preg_replace_callback(
			'/<([a-z][a-z0-9-]*)(?=[\s>\/])((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i',
			static function ( array $m ): string {
				$tag  = strtolower( $m[1] );
				$out  = '';
				$drop = false;
				foreach ( self::split_attrs( $m[2] ) as $attr ) {
					$name  = $attr['name'];
					$value = trim( html_entity_decode( (string) $attr['value'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					$plain = strtolower( (string) preg_replace( '/[\x00-\x20]+/', '', $value ) );
					if ( str_starts_with( $plain, 'data:' ) && ! ( 'img' === $tag && 'src' === $name && preg_match( '#^data:image/(png|jpe?g|gif|webp|avif|svg\+xml);base64,[a-z0-9+/=]+$#i', $value ) ) ) {
						$drop = true;
					} elseif ( str_starts_with( $name, 'data-acp-' ) && ! in_array( $name, array( 'data-acp-slot', 'data-acp-la' ), true ) ) {
						$drop = true;
					} elseif ( in_array( $name, array( 'id', 'name' ), true ) && preg_match( '/^(?:affilinode|acploader)/i', $value ) ) {
						$drop = true;
					} else {
						$out .= ' ' . $attr['raw'];
						continue;
					}
				}
				return $drop ? '<' . $m[1] . $out . ( str_ends_with( rtrim( $m[2] ), '/' ) ? ' /' : '' ) . '>' : $m[0];
			},
			$html
		);
	}

	/**
	 * Attribute eines Tags (Text zwischen Name und „>“) mit ihrem Originaltext.
	 *
	 * @return array<int, array{name: string, value: ?string, raw: string}>
	 */
	private static function split_attrs( string $inner ): array {
		preg_match_all( '/([^\s"\'>\/=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/', $inner, $all, PREG_SET_ORDER );
		$out = array();
		foreach ( $all as $m ) {
			$value = $m[2] ?? null;
			if ( null !== $value && '' !== $value && ( '"' === $value[0] || "'" === $value[0] ) ) {
				$value = substr( $value, 1, -1 );
			}
			$out[] = array(
				'name'  => strtolower( $m[1] ),
				'value' => $value,
				'raw'   => $m[0],
			);
		}
		return $out;
	}

	/**
	 * Attribute eines Links, rel um sponsored und nofollow ergänzt (mit target zusätzlich noopener).
	 *
	 * @param array<int, array{name: string, value: ?string, raw: string}> $attrs Attribute.
	 */
	private static function with_rel( array $attrs ): string {
		$tokens = array();
		$target = false;
		$out    = '';
		foreach ( $attrs as $attr ) {
			if ( 'rel' === $attr['name'] ) {
				$tokens = array_merge( $tokens, preg_split( '/\s+/', strtolower( html_entity_decode( (string) $attr['value'], ENT_QUOTES, 'UTF-8' ) ), -1, PREG_SPLIT_NO_EMPTY ) );
				continue;
			}
			if ( 'target' === $attr['name'] ) {
				$target = true;
			}
			$out .= ' ' . $attr['raw'];
		}
		$add    = $target ? array( 'sponsored', 'nofollow', 'noopener' ) : array( 'sponsored', 'nofollow' );
		$tokens = array_values( array_unique( array_merge( array_filter( $tokens, static fn( string $t ): bool => (bool) preg_match( '/^[a-z0-9_-]+$/', $t ) ), $add ) ) );
		return $out . ' rel="' . implode( ' ', $tokens ) . '"';
	}
}
