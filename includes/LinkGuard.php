<?php
/**
 * Link-Wächter (Issue #122): nicht mehr erhältliche Produkte und tote Angebote in Beiträgen finden, Ersatz mit
 * einem Klick.
 *
 * 1. Abgleich: Der Beitrags-Check (PostCheck.php) meldet nach jedem Schwung die Produktkennungen der geprüften
 *    Beiträge an POST /v1/link-guard/report (Einstellung „Link-Wächter“, Standard an; Titel, Adresse, Kennungen,
 *    Klicks der letzten 30 Tage). affilinode bewertet (eingestellt, nirgends lieferbar, tote Händlerseite, nur bei
 *    Shops ohne Zugang, aus dem Feed verschwunden, Nachfolger erschienen) und schlägt Ersatz vor (Nachfolger,
 *    bestätigte Alternativen, Alternativen-Logik aus #108). Die Funde stehen je Beitrag in einer Option.
 * 2. Ersetzen: replace_product() schreibt die Produktkennung in den eigenen Shortcodes und Blöcken eines Beitrags
 *    um (id, ids, compare, asin, ean) – nie in fremden Shortcodes (AAWP, Lasso …). Vorher wird der Stand als
 *    Revision gesichert; das Protokoll (LOG_OPTION) erlaubt das Rückgängigmachen, solange der Beitrag seitdem nicht
 *    geändert wurde. Dieselbe Funktion nutzen später andere Hinweise (Nachfolger-Hinweis, #127).
 * 3. Nie ungefragt: ersetzt wird auf Klick (WP-Admin unter Beitrags-Check, REST-Route) oder auf Anforderung im
 *    affilinode-Dashboard (beim nächsten Abgleich) – automatisch nur mit der Option „Automatisch ersetzen, wenn der
 *    Nachfolger eindeutig ist“ (Standard aus), nur bei nicht mehr kaufbaren Produkten und nie erneut nach einem
 *    Rückgängigmachen.
 *
 * 4. Nachfolger-Hinweis (#127): Funde mit belegtem Nachfolger bringen den Vergleich alt/neu mit (Kernwerte, Preis,
 *    Markteinführung, Beleg). Der Abschnitt „Nachfolger verfügbar“ gruppiert sie nach Produkt („In 4 Beiträgen ist
 *    der Nachfolger verfügbar“) und bietet neben Ersetzen auch Ergänzen: replace_product() mit $mode add (zweite
 *    Box bzw. in Mehrfach-Boxen hinter das alte Produkt) oder hint (Hinweis „Nachfolger: …“ mit Textlink unter der
 *    Box) – das alte Produkt bleibt. Der Editor zeigt beim Öffnen eines betroffenen Beitrags einen Hinweis
 *    (EditorCheck::successors()), der Wochenbericht nennt neue Fälle (digest()).
 *
 * REST (nur wer den Beitrag bearbeiten darf, mit wp_rest-Nonce):
 *   POST affilinode/v1/link-guard/replace { post, from, to, mode? }
 *   POST affilinode/v1/link-guard/undo    { entry }
 *   POST affilinode/v1/link-guard/ignore  { post, ref, ignored }
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class LinkGuard {

	/** Funde je Beitrag, Warteschlangen für die nächste Meldung, Stand. Ohne Autoload. */
	public const STATE_OPTION = 'affilinode_link_guard';
	/** Protokoll der Ersetzungen (neueste zuerst). Ohne Autoload. */
	public const LOG_OPTION = 'affilinode_link_guard_log';
	public const LOG_MAX    = 100;

	/** Attribute mit Produktkennungen (Kommaliste erlaubt). */
	private const ID_ATTS = array( 'id', 'ids', 'compare' );

	/** Shortcodes, deren id keine Produktkennung ist – dort wird nie ersetzt. */
	private const NO_PRODUCT_ID = array( 'affilinode_list', 'affilinode_advisor', 'affilinode_deals', 'affilinode_amazon_list', 'affilinode_search', 'affilinode_top', 'affilinode_scatter', 'affilinode_coupons', 'affilinode_context', 'affilinode_banner', 'affilinode_look', 'affilinode_packing', 'affilinode_trip_plan' );

	/** Produkte, die selbst laden (data_requests liefert keine Kennung), aber eine im Attribut id tragen. */
	private const OWN_ID_TAGS = array( 'affilinode_alternatives', 'affilinode_complements', 'affilinode_glance', 'affilinode_spare_parts', 'affilinode_accessories', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals' );

	/** Arten (#127): ersetzen bzw. Nachfolger ergänzen (zweite Box, Hinweis mit Textlink). */
	public const MODES = array( 'replace', 'add', 'hint' );

	/** @var object|null Gegenstelle mit link_guard_report() wie Client – nur Tests setzen sie. */
	public static ?object $client = null;

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Meldung an affilinode: eingeschaltet, Beitrags-Check an, echter Zugang (nicht Demo). */
	public static function enabled(): bool {
		return (bool) Settings::get( 'link_guard' ) && PostCheck::enabled() && '' !== Settings::api_key() && ! Settings::get( 'demo_mode' );
	}

	// ─── Umschreiben (rein, testbar in bin/link-guard-test.php) ────────────────────

	/** Kennung in der Form, wie das Plugin sie meldet (Shortcodes::ids): asin:/gtin:/mpn:/atkp: oder ID. */
	public static function normalize( string $token ): string {
		return Shortcodes::ids( $token )[0] ?? '';
	}

	/**
	 * In einer Kennungsliste („a, b,c“) `$from` durch `$to` ersetzen. Steht `$to` schon in der Liste, fällt `$from`
	 * weg (keine doppelte Box).
	 *
	 * @return array{0: string, 1: int} Neuer Wert, Anzahl der Ersetzungen.
	 */
	public static function replace_in_list( string $value, string $from, string $to ): array {
		$parts = preg_split( '/([\s,]+)/', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$parts = is_array( $parts ) ? $parts : array();
		$found = 0;
		$known = array();
		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^[\s,]+$/', $part ) ) {
				$known[] = self::normalize( $part );
			}
		}
		if ( ! in_array( $from, $known, true ) ) {
			return array( $value, 0 );
		}
		$has_to = in_array( $to, $known, true );
		$tokens = array();
		foreach ( $parts as $part ) {
			if ( preg_match( '/^[\s,]+$/', $part ) ) {
				continue;
			}
			if ( self::normalize( $part ) === $from ) {
				++$found;
				if ( ! $has_to ) {
					$tokens[] = $to;
					$has_to   = true;
				}
				continue;
			}
			$tokens[] = $part;
		}
		// Nur ein Wert und ohne Trennzeichen: Form unverändert lassen
		if ( 1 === count( $parts ) ) {
			return array( $tokens[0] ?? '', $found );
		}
		$sep = str_contains( $value, ', ' ) ? ', ' : ',';
		return array( implode( $sep, $tokens ), $found );
	}

	/**
	 * Attribut im Rohtext eines Shortcodes finden.
	 *
	 * @return array{0: string, 1: string, 2: string}|null [ganzer Treffer, Wert, Anführungszeichen] oder null.
	 */
	private static function find_attr( string $atts, string $name ): ?array {
		if ( ! preg_match( '/(?<=^|\s)' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/i', $atts, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		if ( null !== $m[1] ) {
			return array( $m[0], $m[1], '"' );
		}
		if ( null !== $m[2] ) {
			return array( $m[0], $m[2], "'" );
		}
		return array( $m[0], (string) $m[3], '' );
	}

	/** Attribut als Text (Anführungszeichen wie vorher, mindestens doppelte). */
	private static function attr_text( string $name, string $value, string $quote ): string {
		if ( '' === $quote && ! preg_match( '/^[^\s"\'\]\/,]+$/', $value ) ) {
			$quote = '"';
		}
		return $name . '=' . $quote . $value . $quote;
	}

	/**
	 * Attribut-Text eines eigenen Shortcodes umschreiben: Kennung in id/ids/compare ersetzen bzw. aus asin/ean
	 * nehmen und in id (ids) setzen. Der übrige Text bleibt Zeichen für Zeichen erhalten.
	 *
	 * @return array{0: string, 1: int}
	 */
	public static function rewrite_shortcode_atts( string $tag, string $atts, string $from, string $to ): array {
		if ( in_array( $tag, self::NO_PRODUCT_ID, true ) ) {
			return array( $atts, 0 );
		}
		$count = 0;
		foreach ( self::ID_ATTS as $name ) {
			$attr = self::find_attr( $atts, $name );
			if ( ! $attr ) {
				continue;
			}
			[ $value, $n ] = self::replace_in_list( $attr[1], $from, $to );
			if ( $n > 0 ) {
				$atts   = str_replace( $attr[0], self::attr_text( $name, $value, $attr[2] ), $atts );
				$count += $n;
			}
		}
		// asin="…" bzw. ean="…": Wert entfernen, neue ID in id bzw. ids
		foreach ( array(
			'asin' => 'asin:',
			'ean'  => 'gtin:',
		) as $name => $prefix ) {
			if ( ! str_starts_with( $from, $prefix ) ) {
				continue;
			}
			$attr = self::find_attr( $atts, $name );
			if ( ! $attr ) {
				continue;
			}
			$rest  = array();
			$found = false;
			foreach ( preg_split( '/[\s,]+/', $attr[1], -1, PREG_SPLIT_NO_EMPTY ) as $value ) {
				if ( self::normalize( $prefix . $value ) === $from ) {
					$found = true;
				} else {
					$rest[] = $value;
				}
			}
			if ( ! $found ) {
				continue;
			}
			++$count;
			$key     = self::list_key( $tag );
			$replace = $rest ? self::attr_text( $name, implode( ',', $rest ), $attr[2] ) : '';
			$target  = self::find_attr( $atts, $key );
			if ( $target && '' !== trim( $target[1] ) ) {
				// Mehrfach-Box: neue ID anhängen. Einzelprodukt mit id und asin: die id gilt – asin nur entfernen.
				$listed = array_map( array( self::class, 'normalize' ), preg_split( '/[\s,]+/', $target[1], -1, PREG_SPLIT_NO_EMPTY ) );
				if ( 'ids' === $key && ! in_array( $to, $listed, true ) ) {
					$atts = str_replace( $target[0], self::attr_text( $key, $target[1] . ',' . $to, $target[2] ), $atts );
				}
			} elseif ( $target ) {
				$atts = str_replace( $target[0], self::attr_text( $key, $to, $target[2] ), $atts );
			} else {
				$replace = self::attr_text( $key, $to, '"' ) . ( '' !== $replace ? ' ' . $replace : '' );
			}
			$atts = '' === $replace
				? (string) preg_replace( '/\s*' . preg_quote( $attr[0], '/' ) . '/', '', $atts, 1 )
				: str_replace( $attr[0], $replace, $atts );
		}
		return array( $atts, $count );
	}

	/** Attribut mit der Kennungsliste: ids für Mehrfach-Boxen, sonst id. */
	private static function list_key( string $tag ): string {
		return in_array( $tag, array( 'affilinode_products', 'affilinode_compare' ), true ) ? 'ids' : 'id';
	}

	/**
	 * Block-Attribute eines eigenen Blocks umschreiben (dieselben Regeln wie Shortcodes).
	 *
	 * @param array<string, mixed> $attrs Attribute.
	 * @return array{0: array, 1: int}
	 */
	public static function rewrite_block_attrs( string $tag, array $attrs, string $from, string $to ): array {
		if ( in_array( $tag, self::NO_PRODUCT_ID, true ) ) {
			return array( $attrs, 0 );
		}
		$count = 0;
		foreach ( self::ID_ATTS as $name ) {
			if ( isset( $attrs[ $name ] ) && is_string( $attrs[ $name ] ) ) {
				[ $value, $n ] = self::replace_in_list( $attrs[ $name ], $from, $to );
				if ( $n > 0 ) {
					$attrs[ $name ] = $value;
					$count         += $n;
				}
			}
		}
		foreach ( array(
			'asin' => 'asin:',
			'ean'  => 'gtin:',
		) as $name => $prefix ) {
			if ( ! str_starts_with( $from, $prefix ) || ! isset( $attrs[ $name ] ) || ! is_string( $attrs[ $name ] ) ) {
				continue;
			}
			$values = preg_split( '/[\s,]+/', $attrs[ $name ], -1, PREG_SPLIT_NO_EMPTY );
			$rest   = array_values( array_filter( $values, static fn( $v ) => self::normalize( $prefix . $v ) !== $from ) );
			if ( count( $rest ) === count( $values ) ) {
				continue;
			}
			++$count;
			if ( $rest ) {
				$attrs[ $name ] = implode( ',', $rest );
			} else {
				unset( $attrs[ $name ] );
			}
			$key     = self::list_key( $tag );
			$current = trim( (string) ( $attrs[ $key ] ?? '' ) );
			if ( '' === $current ) {
				$attrs[ $key ] = $to;
			} elseif ( 'ids' === $key ) {
				$attrs[ $key ] = $current . ',' . $to;
			}
		}
		return array( $attrs, $count );
	}

	/** Block-Attribute wie serialize_block_attributes() (WordPress) als JSON. */
	public static function block_json( array $attrs ): string {
		if ( function_exists( 'serialize_block_attributes' ) ) {
			return serialize_block_attributes( $attrs );
		}
		$json = (string) json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$json = str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
		return $json;
	}

	/**
	 * Produktkennung in allen eigenen Shortcodes und Blöcken eines Inhalts ersetzen.
	 *
	 * @param string $from Kennung wie gemeldet (normalize()).
	 * @param string $to   Neue Produkt-ID.
	 * @return array{0: string, 1: int} Neuer Inhalt, Anzahl der Ersetzungen.
	 */
	public static function rewrite( string $content, string $from, string $to ): array {
		$from = self::normalize( $from );
		// Genau eine gültige Kennung als Ersatz
		if ( Shortcodes::ids( $to ) !== array( $to ) ) {
			return array( $content, 0 );
		}
		if ( '' === $from || $from === $to ) {
			return array( $content, 0 );
		}
		$count = 0;
		$tags  = array_merge( Shortcodes::TAGS, array_keys( Shortcodes::LEGACY ) );
		usort( $tags, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		$names = implode( '|', array_map( static fn( $t ) => preg_quote( $t, '/' ), $tags ) );
		// [tag atts] bzw. [tag atts /]; [[tag]] ist maskiert und bleibt
		$content = (string) preg_replace_callback(
			'/(\[?)\[(' . $names . ')(?![\w-])([^\]]*?)(\/?)\]/',
			static function ( array $m ) use ( $from, $to, &$count ): string {
				if ( '[' === $m[1] ) {
					return $m[0];
				}
				$tag             = Shortcodes::canonical( $m[2] );
				[ $atts, $n ]    = self::rewrite_shortcode_atts( $tag, $m[3], $from, $to );
				$count          += $n;
				return $n > 0 ? '[' . $m[2] . $atts . $m[4] . ']' : $m[0];
			},
			$content
		);
		// <!-- wp:affilinode/product {"id":"…"} /-->
		$prefixes = preg_quote( Blocks::PREFIX, '/' ) . '|' . preg_quote( Blocks::LEGACY_PREFIX, '/' );
		$content  = (string) preg_replace_callback(
			'/<!--\s+wp:((?:' . $prefixes . ')[a-z0-9-]+)\s+(\{.*?\})\s+(\/?)-->/s',
			static function ( array $m ) use ( $from, $to, &$count ): string {
				$attrs = json_decode( $m[2], true );
				if ( ! is_array( $attrs ) ) {
					return $m[0];
				}
				$key = Blocks::key( $m[1] );
				$tag = 'affilinode_' . str_replace( '-', '_', $key );
				[ $attrs, $n ] = self::rewrite_block_attrs( $tag, $attrs, $from, $to );
				if ( 0 === $n ) {
					return $m[0];
				}
				$count += $n;
				return '<!-- wp:' . $m[1] . ' ' . self::block_json( $attrs ) . ' ' . ( '' !== $m[3] ? '/' : '' ) . '-->';
			},
			$content
		);
		return array( $content, $count );
	}

	/** Hinweis „Nachfolger: …“ mit Textlink auf das neue Produkt (#127). */
	public static function hint_text( string $to ): string {
		/* translators: %s: text link shortcode of the successor product */
		return sprintf( __( 'Successor: %s', 'affilinode' ), '[affilinode_link id="' . $to . '"]' );
	}

	/** `$to` in einer Kennungsliste hinter `$from` einfügen (sonst ans Ende). */
	private static function add_in_list( string $value, string $from, string $to ): string {
		$tokens = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		$out    = array();
		$placed = false;
		foreach ( $tokens as $token ) {
			$out[] = $token;
			if ( ! $placed && self::normalize( $token ) === $from ) {
				$out[]  = $to;
				$placed = true;
			}
		}
		if ( ! $placed ) {
			$out[] = $to;
		}
		return implode( str_contains( $value, ', ' ) ? ', ' : ',', $out );
	}

	/**
	 * Nachfolger ergänzen statt ersetzen (#127): Hinter jeder eigenen Box mit `$from` erscheint der Nachfolger – bei
	 * add in Mehrfach-Boxen (ids) hinter dem alten Produkt in der Liste, sonst als zweite gleiche Box mit `$to`; bei
	 * hint als Hinweis „Nachfolger: …“ mit Textlink unter der Box. Das alte Produkt bleibt. Textlinks und Einzelfelder
	 * im Fließtext (Shortcodes::INLINE) und Blöcke mit Inhalt bleiben unberührt. Steht `$to` schon im Inhalt, ändert
	 * sich nichts.
	 *
	 * @return array{0: string, 1: int} Neuer Inhalt, Anzahl der ergänzten Boxen.
	 */
	public static function rewrite_add( string $content, string $from, string $to, string $mode = 'add' ): array {
		$from = self::normalize( $from );
		if ( Shortcodes::ids( $to ) !== array( $to ) || '' === $from || $from === $to || ! in_array( $mode, array( 'add', 'hint' ), true ) ) {
			return array( $content, 0 );
		}
		if ( str_contains( $content, $to ) ) {
			return array( $content, 0 );
		}
		$count = 0;
		$tags  = array_merge( Shortcodes::TAGS, array_keys( Shortcodes::LEGACY ) );
		usort( $tags, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		$names   = implode( '|', array_map( static fn( $t ) => preg_quote( $t, '/' ), $tags ) );
		$content = (string) preg_replace_callback(
			'/(\[?)\[(' . $names . ')(?![\w-])([^\]]*?)(\/?)\]/',
			static function ( array $m ) use ( $from, $to, $mode, &$count ): string {
				if ( '[' === $m[1] ) {
					return $m[0];
				}
				$tag = Shortcodes::canonical( $m[2] );
				if ( in_array( $tag, Shortcodes::INLINE, true ) ) {
					return $m[0];
				}
				[ $atts, $n ] = self::rewrite_shortcode_atts( $tag, $m[3], $from, $to );
				if ( 0 === $n ) {
					return $m[0];
				}
				++$count;
				if ( 'hint' === $mode ) {
					return $m[0] . "\n" . self::hint_text( $to );
				}
				if ( 'ids' === self::list_key( $tag ) ) {
					$list = self::find_attr( $m[3], 'ids' );
					$new  = $list
						? str_replace( $list[0], self::attr_text( 'ids', self::add_in_list( $list[1], $from, $to ), $list[2] ), $m[3] )
						: $m[3] . ' ids="' . $to . '"';
					return '[' . $m[2] . $new . $m[4] . ']';
				}
				return $m[0] . "\n" . '[' . $m[2] . $atts . $m[4] . ']';
			},
			$content
		);
		$prefixes = preg_quote( Blocks::PREFIX, '/' ) . '|' . preg_quote( Blocks::LEGACY_PREFIX, '/' );
		$content  = (string) preg_replace_callback(
			'/<!--\s+wp:((?:' . $prefixes . ')[a-z0-9-]+)\s+(\{.*?\})\s+(\/?)-->/s',
			static function ( array $m ) use ( $from, $to, $mode, &$count ): string {
				$attrs = json_decode( $m[2], true );
				if ( ! is_array( $attrs ) || '' === $m[3] ) {
					return $m[0];
				}
				$tag           = 'affilinode_' . str_replace( '-', '_', Blocks::key( $m[1] ) );
				[ $new, $n ]   = self::rewrite_block_attrs( $tag, $attrs, $from, $to );
				if ( 0 === $n ) {
					return $m[0];
				}
				++$count;
				if ( 'hint' === $mode ) {
					return $m[0] . "\n\n<!-- wp:paragraph -->\n<p>" . self::hint_text( $to ) . "</p>\n<!-- /wp:paragraph -->";
				}
				if ( 'ids' === self::list_key( $tag ) ) {
					$attrs['ids'] = self::add_in_list( (string) ( $attrs['ids'] ?? '' ), $from, $to );
					return '<!-- wp:' . $m[1] . ' ' . self::block_json( $attrs ) . ' /-->';
				}
				return $m[0] . "\n\n" . '<!-- wp:' . $m[1] . ' ' . self::block_json( $new ) . ' /-->';
			},
			$content
		);
		return array( $content, $count );
	}

	// ─── Im Beitrag ersetzen ─────────────────────────────────────────────────────

	/**
	 * Produkt in einem Beitrag ersetzen – mit Revision und Protokoll (rückgängig machbar). Für den Link-Wächter und
	 * andere Hinweise (Nachfolger-Hinweis, #127). Prüft keine Berechtigung: Das tun die Aufrufer (REST-Route) bzw.
	 * es ist im Dashboard angefordert oder per Option erlaubt.
	 *
	 * @param string $source manual (WP-Admin/REST), dashboard (affilinode-Dashboard), auto (Option) oder eigener Name.
	 * @param string $mode   replace (Standard) oder – Nachfolger-Hinweis, #127 – add (zweite Box) bzw. hint (Hinweis
	 *                       „Nachfolger: …“); dann bleibt das alte Produkt stehen (rewrite_add()).
	 * @return array|\WP_Error Protokolleintrag (mit mode).
	 */
	public static function replace_product( int $post_id, string $from, string $to, string $source = 'manual', string $to_title = '', string $mode = 'replace' ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'acp_not_found', __( 'The post does not exist.', 'affilinode' ), array( 'status' => 404 ) );
		}
		if ( Shortcodes::ids( $to ) !== array( $to ) || ! in_array( $mode, self::MODES, true ) ) {
			return new \WP_Error( 'acp_invalid', __( 'Invalid replacement product.', 'affilinode' ), array( 'status' => 400 ) );
		}
		$before = (string) $post->post_content;
		if ( 'replace' !== $mode && str_contains( $before, $to ) ) {
			return new \WP_Error( 'acp_already_shown', __( 'The successor is already shown in this post.', 'affilinode' ), array( 'status' => 409 ) );
		}
		[ $after, $n ] = 'replace' === $mode ? self::rewrite( $before, $from, $to ) : self::rewrite_add( $before, $from, $to, $mode );
		if ( 0 === $n ) {
			return new \WP_Error( 'acp_not_in_post', __( 'The product was not found in a replaceable affilinode box of this post.', 'affilinode' ), array( 'status' => 409 ) );
		}
		$revision = self::save_revision( $post );
		$result   = self::update_content( $post_id, $after );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$entry = array(
			'id'         => md5( $post_id . '|' . $from . '|' . $to . '|' . microtime() ),
			'post'       => $post_id,
			'from'       => self::normalize( $from ),
			'to'         => self::normalize( $to ),
			'to_title'   => $to_title,
			'count'      => $n,
			'mode'       => $mode,
			'revision'   => $revision,
			// Ergänzt: ohne Revision nicht sicher rückgängig zu machen (zurückschreiben träfe auch das alte Produkt)
			'to_present' => 'replace' !== $mode || str_contains( $before, self::normalize( $to ) ),
			'hash'       => md5( $after ),
			'source'     => $source,
			'user'       => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'at'         => time(),
		);
		$log = self::log();
		array_unshift( $log, $entry );
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_MAX ), false );
		self::forget_finding( $post_id, $entry['from'] );
		self::queue(
			'applied',
			array(
				'externalId' => View::article_key( $post_id ),
				'ref'        => $entry['from'],
				'to'         => $entry['to'],
				'ok'         => true,
				'mode'       => $mode,
			)
		);
		do_action( 'affilinode_link_replaced', $entry );
		return $entry;
	}

	/**
	 * Ersetzung rückgängig machen: Inhalt der Revision vor dem Ersetzen zurückholen – nur, wenn der Beitrag seitdem
	 * nicht geändert wurde. Danach ersetzt die Option „automatisch“ dieses Produkt in diesem Beitrag nicht erneut.
	 *
	 * @return array|\WP_Error Protokolleintrag.
	 */
	public static function undo( string $id ) {
		$log = self::log();
		foreach ( $log as $i => $entry ) {
			if ( ( $entry['id'] ?? '' ) !== $id ) {
				continue;
			}
			if ( ! empty( $entry['undone'] ) ) {
				return new \WP_Error( 'acp_done', __( 'This replacement has already been undone.', 'affilinode' ), array( 'status' => 409 ) );
			}
			$post = get_post( (int) $entry['post'] );
			if ( ! $post ) {
				return new \WP_Error( 'acp_not_found', __( 'The post does not exist.', 'affilinode' ), array( 'status' => 404 ) );
			}
			$current = (string) $post->post_content;
			if ( md5( $current ) !== $entry['hash'] ) {
				return new \WP_Error( 'acp_changed', __( 'The post has been edited since. Restore an earlier version under Revisions in the editor.', 'affilinode' ), array( 'status' => 409 ) );
			}
			$revision = (int) ( $entry['revision'] ?? 0 ) > 0 && function_exists( 'wp_get_post_revision' ) ? wp_get_post_revision( (int) $entry['revision'] ) : null;
			if ( $revision ) {
				$content = (string) $revision->post_content;
			} elseif ( empty( $entry['to_present'] ) ) {
				// Ohne Revisionen: zurück umschreiben – sicher, weil das neue Produkt vorher nicht im Beitrag stand
				$content = self::rewrite( $current, (string) $entry['to'], (string) $entry['from'] )[0];
			} else {
				return new \WP_Error( 'acp_no_revision', __( 'No revision is available to undo this replacement.', 'affilinode' ), array( 'status' => 409 ) );
			}
			self::save_revision( $post );
			$result = self::update_content( (int) $entry['post'], $content );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$log[ $i ]['undone'] = time();
			update_option( self::LOG_OPTION, $log, false );
			$state                 = self::state();
			$state['no_auto'][ (int) $entry['post'] . '|' . $entry['from'] ] = 1;
			self::save( $state );
			do_action( 'affilinode_link_replacement_undone', $log[ $i ] );
			return $log[ $i ];
		}
		return new \WP_Error( 'acp_not_found', __( 'Unknown replacement.', 'affilinode' ), array( 'status' => 404 ) );
	}

	/** Aktuellen Stand als Revision sichern; ID der Revision mit diesem Stand (0 ohne Revisionen). */
	private static function save_revision( $post ): int {
		if ( ! function_exists( 'wp_save_post_revision' ) || ! function_exists( 'wp_revisions_enabled' ) || ! wp_revisions_enabled( $post ) ) {
			return 0;
		}
		$id = wp_save_post_revision( (int) $post->ID );
		if ( $id && ! is_wp_error( $id ) ) {
			return (int) $id;
		}
		// Keine Änderung seit der letzten Revision: die gilt
		$latest = wp_get_post_revisions(
			(int) $post->ID,
			array(
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		return $latest ? (int) reset( $latest ) : 0;
	}

	/**
	 * Inhalt speichern. Geändert wurden nur Attribute eigener Shortcodes; ohne kses nur, wenn Benutzer oder Autor
	 * unfiltered_html haben – im Cron (ohne Benutzer) zählt der Autor, damit eingebettete Inhalte eines Admins bleiben.
	 * Sonst bereinigt wp_kses_post den Inhalt (Audit H2, PostRewrite::save_content()).
	 *
	 * @return int|\WP_Error
	 */
	private static function update_content( int $post_id, string $content ) {
		return PostRewrite::save_content( $post_id, $content );
	}

	/** @return array<int, array> */
	public static function log(): array {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? array_values( $log ) : array();
	}

	// ─── Zustand ─────────────────────────────────────────────────────────────────

	/** @return array{posts: array, applied: array, ignored: array, no_auto: array, reported_at: int, error: string, digest_seen: array} */
	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return $state + array(
			'posts'       => array(),
			'applied'     => array(),
			'ignored'     => array(),
			'no_auto'     => array(),
			'reported_at' => 0,
			'error'       => '',
			'digest_seen' => array(),
		);
	}

	private static function save( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	/** Für die nächste Meldung vormerken (applied, ignored). */
	private static function queue( string $kind, array $item ): void {
		$state           = self::state();
		$state[ $kind ][] = $item;
		$state[ $kind ]  = array_slice( $state[ $kind ], -200 );
		self::save( $state );
	}

	private static function forget_finding( int $post_id, string $ref ): void {
		$state = self::state();
		if ( isset( $state['posts'][ $post_id ] ) ) {
			$state['posts'][ $post_id ] = array_values( array_filter( (array) $state['posts'][ $post_id ], static fn( $f ) => ( $f['ref'] ?? '' ) !== $ref ) );
			if ( ! $state['posts'][ $post_id ] ) {
				unset( $state['posts'][ $post_id ] );
			}
			self::save( $state );
		}
	}

	/** Beitrags-ID aus der Kennung bei affilinode (Multisite: `<Blog>:<Beitrag>`, nur die eigene Site). */
	public static function post_of( string $external_id ): int {
		if ( preg_match( '/^(\d+):(\d+)$/', $external_id, $m ) ) {
			$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
			return (int) $m[1] === $blog ? (int) $m[2] : 0;
		}
		return ctype_digit( $external_id ) ? (int) $external_id : 0;
	}

	// ─── Abgleich mit affilinode ─────────────────────────────────────────────────

	/**
	 * Produktkennungen eines Beitrags aus seinen Platzierungen (PostCheck::placements): Kennung => box | foreign.
	 *
	 * @param array<int, array{0: string, 1: array}> $placements Platzierungen.
	 * @return array<string, string>
	 */
	public static function refs_of( array $placements, int $post_id ): array {
		$out = array();
		foreach ( $placements as [ $tag, $atts ] ) {
			if ( in_array( $tag, self::NO_PRODUCT_ID, true ) || ! in_array( $tag, Shortcodes::TAGS, true ) ) {
				continue;
			}
			$a   = shortcode_atts( Shortcodes::defaults( $tag ), $atts, $tag );
			$req = Shortcodes::data_requests( $tag, $a, $post_id );
			$ids = (array) $req['ids'];
			foreach ( array( $req['compare'][0] ?? array(), array( $req['history'][0] ?? '' ), array( $req['tariffs'][0] ?? '' ) ) as $more ) {
				$ids = array_merge( $ids, (array) $more );
			}
			if ( ! $ids && in_array( $tag, self::OWN_ID_TAGS, true ) ) {
				$ids = Shortcodes::ids_from( $a, 'id' );
			}
			$kind = empty( $atts['_foreign'] ) ? 'box' : 'foreign';
			foreach ( $ids as $id ) {
				$id = (string) $id;
				if ( '' !== $id && ( ! isset( $out[ $id ] ) || 'box' === $kind ) ) {
					$out[ $id ] = $kind;
				}
			}
		}
		return array_slice( $out, 0, 100, true );
	}

	/**
	 * Geprüfte Beiträge melden, Funde übernehmen, angeforderte Ersetzungen ausführen (PostCheck::run_batch).
	 *
	 * @param array<int, array<string, string>> $checked Beitrags-ID => refs_of().
	 */
	public static function sync( array $checked ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$state  = self::state();
		$clicks = $checked ? PostCheck::clicks() : array();
		$posts  = array();
		foreach ( array_slice( $checked, 0, 100, true ) as $post_id => $refs ) {
			$key      = View::article_key( (int) $post_id );
			$products = array();
			foreach ( $refs as $ref => $placement ) {
				$products[] = array(
					'ref'       => (string) $ref,
					'placement' => $placement,
				);
			}
			$posts[] = array(
				'externalId' => $key,
				'title'      => mb_substr( wp_strip_all_tags( (string) get_the_title( (int) $post_id ) ), 0, 500 ),
				'url'        => (string) get_permalink( (int) $post_id ),
				'clicks30d'  => (int) ( $clicks[ $key ] ?? 0 ),
				'products'   => $products,
			);
		}
		$applied  = array_slice( (array) $state['applied'], 0, 200 );
		$ignored  = array_slice( (array) $state['ignored'], 0, 200 );
		$client   = self::$client ?? new Client( Settings::api_key(), 20 );
		$response = $client->link_guard_report(
			array(
				'posts'   => $posts,
				'applied' => $applied,
				'ignored' => $ignored,
			)
		);
		$state = self::state();
		if ( empty( $response['ok'] ) || ! is_array( $response['data'] ?? null ) ) {
			$state['error'] = '' !== (string) ( $response['error'] ?? '' ) ? (string) $response['error'] : __( 'The request failed.', 'affilinode' );
			self::save( $state );
			return;
		}
		// Gesendetes aus den Warteschlangen nehmen – was inzwischen dazukam, bleibt
		$state['applied'] = array_slice( (array) $state['applied'], count( $applied ) );
		$state['ignored'] = array_slice( (array) $state['ignored'], count( $ignored ) );
		foreach ( array_keys( $checked ) as $post_id ) {
			unset( $state['posts'][ $post_id ] );
		}
		foreach ( (array) ( $response['data']['findings'] ?? array() ) as $f ) {
			$post_id = self::post_of( (string) ( $f['externalId'] ?? '' ) );
			if ( $post_id > 0 ) {
				$state['posts'][ $post_id ][] = self::compact( (array) $f );
			}
		}
		$state['reported_at'] = time();
		$state['error']       = '';
		self::save( $state );

		// Im Dashboard angefordert: jetzt ersetzen
		foreach ( (array) ( $response['data']['pending'] ?? array() ) as $p ) {
			$mode = in_array( $p['mode'] ?? '', self::MODES, true ) ? (string) $p['mode'] : 'replace';
			self::apply( self::post_of( (string) ( $p['externalId'] ?? '' ) ), (string) ( $p['ref'] ?? '' ), (string) ( $p['to'] ?? '' ), 'dashboard', (string) ( $p['toTitle'] ?? '' ), $mode );
		}
		// Option „automatisch ersetzen, wenn der Nachfolger eindeutig ist“ (Standard aus)
		if ( Settings::get( 'link_guard_auto' ) ) {
			foreach ( self::auto_candidates( self::state() ) as [ $post_id, $finding ] ) {
				$title = '';
				foreach ( (array) $finding['suggestions'] as $s ) {
					if ( ( $s['productId'] ?? '' ) === $finding['uniqueSuccessor'] ) {
						$title = (string) ( $s['title'] ?? '' );
					}
				}
				self::apply( $post_id, (string) $finding['ref'], (string) $finding['uniqueSuccessor'], 'auto', $title );
			}
		}
	}

	/**
	 * Funde, die die Option „automatisch“ ersetzen darf: offen, eigene Box, nicht mehr kaufbar (nicht nur
	 * „Nachfolger erschienen“), genau ein Nachfolger, nicht schon einmal rückgängig gemacht. Rein (testbar).
	 *
	 * @return array<int, array{0: int, 1: array}>
	 */
	public static function auto_candidates( array $state ): array {
		$out = array();
		foreach ( (array) $state['posts'] as $post_id => $findings ) {
			foreach ( (array) $findings as $f ) {
				if ( 'open' === ( $f['status'] ?? '' ) && 'box' === ( $f['placement'] ?? '' ) && 'low' !== ( $f['severity'] ?? '' )
					&& '' !== (string) ( $f['uniqueSuccessor'] ?? '' ) && empty( $state['no_auto'][ (int) $post_id . '|' . ( $f['ref'] ?? '' ) ] ) ) {
					$out[] = array( (int) $post_id, $f );
				}
			}
		}
		return $out;
	}

	/** Ersetzen und das Ergebnis für die nächste Meldung vormerken (Fehler auch). */
	private static function apply( int $post_id, string $ref, string $to, string $source, string $title, string $mode = 'replace' ): void {
		if ( $post_id < 1 || '' === $ref || '' === $to ) {
			return;
		}
		$result = self::replace_product( $post_id, $ref, $to, $source, $title, $mode );
		if ( is_wp_error( $result ) ) {
			self::queue(
				'applied',
				array(
					'externalId' => View::article_key( $post_id ),
					'ref'        => $ref,
					'to'         => $to,
					'ok'         => false,
					'error'      => mb_substr( $result->get_error_message(), 0, 300 ),
					'mode'       => $mode,
				)
			);
		}
	}

	/** Fund knapp speichern (Option). */
	private static function compact( array $f ): array {
		return array(
			'ref'             => (string) ( $f['ref'] ?? '' ),
			'productId'       => (string) ( $f['productId'] ?? '' ),
			'title'           => (string) ( $f['productTitle'] ?? '' ),
			'placement'       => (string) ( $f['placement'] ?? 'box' ),
			'reason'          => (string) ( $f['reason'] ?? '' ),
			'severity'        => (string) ( $f['severity'] ?? '' ),
			'since'           => (string) ( $f['since'] ?? '' ),
			'status'          => (string) ( $f['status'] ?? 'open' ),
			'replaceTo'       => (string) ( $f['replaceTo'] ?? '' ),
			'uniqueSuccessor' => (string) ( $f['uniqueSuccessor'] ?? '' ),
			'replaceMode'     => (string) ( $f['replaceMode'] ?? 'replace' ),
			'successor'       => self::compact_successor( $f['successor'] ?? null ),
			'suggestions'     => array_slice(
				array_map(
					static fn( $s ) => array(
						'productId' => (string) ( $s['productId'] ?? '' ),
						'title'     => (string) ( $s['title'] ?? '' ),
						'kind'      => (string) ( $s['kind'] ?? '' ),
						'reason'    => (string) ( $s['reason'] ?? '' ),
					),
					(array) ( $f['suggestions'] ?? array() )
				),
				0,
				4
			),
		);
	}

	/**
	 * Belegten Nachfolger mit Vergleich knapp speichern (#127); null ohne Nachfolger.
	 *
	 * @param mixed $s successor aus der Antwort.
	 */
	public static function compact_successor( $s ): ?array {
		if ( ! is_array( $s ) || '' === (string) ( $s['productId'] ?? '' ) ) {
			return null;
		}
		$num = static fn( $v ) => is_numeric( $v ) ? (float) $v : null;
		return array(
			'productId'           => (string) $s['productId'],
			'title'               => mb_substr( (string) ( $s['title'] ?? '' ), 0, 300 ),
			'releaseDate'         => (string) ( $s['releaseDate'] ?? '' ),
			'previousReleaseDate' => (string) ( $s['previousReleaseDate'] ?? '' ),
			'evidence'            => mb_substr( (string) ( $s['evidence'] ?? '' ), 0, 200 ),
			'evidenceDetail'      => mb_substr( (string) ( $s['evidenceDetail'] ?? '' ), 0, 300 ),
			'price'               => array(
				'old'      => $num( $s['price']['old'] ?? null ),
				'new'      => $num( $s['price']['new'] ?? null ),
				'currency' => (string) ( $s['price']['currency'] ?? '' ),
			),
			'specs'               => array_slice(
				array_map(
					static fn( $r ) => array(
						'label'  => (string) ( $r['label'] ?? '' ),
						'old'    => (string) ( $r['old'] ?? '' ),
						'new'    => (string) ( $r['new'] ?? '' ),
						'better' => (string) ( $r['better'] ?? '' ),
					),
					array_filter( (array) ( $s['specs'] ?? array() ), 'is_array' )
				),
				0,
				6
			),
		);
	}

	/**
	 * Funde mit belegtem Nachfolger nach Produkt gruppiert (#127) – für WP-Admin und Editor. Rein (testbar).
	 *
	 * @param array $posts       Beitrags-ID => Funde (state()['posts']).
	 * @param bool  $with_hidden Ausgeblendete mitzählen (als eigene Zeilen).
	 * @return array<int, array{product: string, title: string, successor: array, posts: array<int, array{post: int, ref: string, status: string, placement: string}>, open: int}>
	 */
	public static function successor_groups( array $posts, bool $with_hidden = true ): array {
		$groups = array();
		foreach ( $posts as $post_id => $findings ) {
			foreach ( (array) $findings as $f ) {
				$s      = $f['successor'] ?? null;
				$status = (string) ( $f['status'] ?? '' );
				if ( ! is_array( $s ) || '' === (string) ( $s['productId'] ?? '' ) || ! in_array( $status, $with_hidden ? array( 'open', 'replace_requested', 'ignored' ) : array( 'open', 'replace_requested' ), true ) ) {
					continue;
				}
				$key = ( '' !== (string) ( $f['productId'] ?? '' ) ? $f['productId'] : $f['ref'] ) . '|' . $s['productId'];
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array(
						'product'   => (string) ( $f['productId'] ?? '' ),
						'title'     => (string) ( $f['title'] ?? '' ),
						'successor' => $s,
						'posts'     => array(),
						'open'      => 0,
					);
				}
				$groups[ $key ]['posts'][] = array(
					'post'      => (int) $post_id,
					'ref'       => (string) ( $f['ref'] ?? '' ),
					'status'    => $status,
					'placement' => (string) ( $f['placement'] ?? 'box' ),
				);
				if ( 'open' === $status ) {
					++$groups[ $key ]['open'];
				}
			}
		}
		$groups = array_values( $groups );
		usort( $groups, static fn( $a, $b ) => $b['open'] <=> $a['open'] ?: count( $b['posts'] ) <=> count( $a['posts'] ) );
		return $groups;
	}

	/** Preis für den Vergleich (#127). */
	private static function price_text( ?float $value, string $currency ): string {
		if ( null === $value ) {
			return __( 'no offer', 'affilinode' );
		}
		return number_format_i18n( $value, 2 ) . ( '' !== $currency ? ' ' . $currency : '' );
	}

	/** Monat JJJJ-MM lesbar (#127). */
	private static function month_text( string $month ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})$/', $month, $m ) ) {
			return '–';
		}
		return wp_date( 'F Y', (int) gmmktime( 12, 0, 0, (int) $m[2], 1, (int) $m[1] ) );
	}

	/** Beschriftung eines Grundes. */
	public static function reason_label( string $reason ): string {
		$labels = array(
			'unknown_product' => __( 'Product no longer in the catalogue', 'affilinode' ),
			'discontinued'    => __( 'Discontinued', 'affilinode' ),
			'unavailable'     => __( 'Not in stock anywhere', 'affilinode' ),
			'dead_links'      => __( 'Shop page is dead', 'affilinode' ),
			'no_access'       => __( 'Only at shops without access', 'affilinode' ),
			'feed_gone'       => __( 'Gone from the shop feed', 'affilinode' ),
			'superseded'      => __( 'Successor available', 'affilinode' ),
		);
		return $labels[ $reason ] ?? $reason;
	}

	/**
	 * Für den Wochenbericht: Funde ohne kaufbares Angebot, die beim letzten Bericht noch nicht bekannt waren. Rein.
	 *
	 * @param array $posts Beitrags-ID => Funde (state()['posts']).
	 * @param array $seen  Schlüssel „Beitrag|Kennung“ des letzten Berichts.
	 * Dazu (#127) neue „Nachfolger verfügbar“-Fälle (Produkt noch lieferbar, belegter Nachfolger), gruppiert wie der
	 * Abschnitt „Successors released“ des Berichts; ihre Schlüssel stehen mit „s|“ in successor_keys.
	 *
	 * @return array{new: array<int, array{post: int, title: string, reason: string}>, keys: string[], successors: array<int, array{title: string, successor: string, posts: int[]}>, successor_keys: string[]}
	 */
	public static function digest( array $posts, array $seen ): array {
		$new        = array();
		$keys       = array();
		$successors = array();
		$succ_keys  = array();
		foreach ( $posts as $post_id => $findings ) {
			foreach ( (array) $findings as $f ) {
				if ( 'open' === ( $f['status'] ?? '' ) && 'superseded' === ( $f['reason'] ?? '' ) && is_array( $f['successor'] ?? null ) ) {
					$key         = 's|' . (int) $post_id . '|' . ( $f['ref'] ?? '' );
					$succ_keys[] = $key;
					if ( ! isset( $seen[ $key ] ) ) {
						$group = ( $f['productId'] ?? $f['ref'] ?? '' ) . '|' . ( $f['successor']['productId'] ?? '' );
						if ( ! isset( $successors[ $group ] ) ) {
							$successors[ $group ] = array(
								'title'     => (string) ( $f['title'] ?? '' ),
								'successor' => (string) ( $f['successor']['title'] ?? '' ),
								'posts'     => array(),
							);
						}
						$successors[ $group ]['posts'][] = (int) $post_id;
					}
				}
				if ( 'open' !== ( $f['status'] ?? '' ) || 'low' === ( $f['severity'] ?? '' ) ) {
					continue;
				}
				$key    = (int) $post_id . '|' . ( $f['ref'] ?? '' );
				$keys[] = $key;
				if ( ! isset( $seen[ $key ] ) ) {
					$new[] = array(
						'post'   => (int) $post_id,
						'title'  => (string) ( $f['title'] ?? '' ),
						'reason' => (string) ( $f['reason'] ?? '' ),
					);
				}
			}
		}
		return array(
			'new'            => $new,
			'keys'           => $keys,
			'successors'     => array_values( $successors ),
			'successor_keys' => $succ_keys,
		);
	}

	// ─── REST ────────────────────────────────────────────────────────────────────

	public static function routes(): void {
		$post = array(
			'type'     => 'integer',
			'required' => true,
			'minimum'  => 1,
		);
		$ref  = array(
			'type'      => 'string',
			'required'  => true,
			'maxLength' => 120,
		);
		Rest::route(
			'/link-guard/replace',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_replace' ),
				'permission_callback' => array( self::class, 'can_edit_post' ),
				'args'                => array(
					'post'  => $post,
					'from'  => $ref,
					'to'    => $ref,
					'title' => array(
						'type'    => 'string',
						'default' => '',
					),
					// Nachfolger-Hinweis (#127): ersetzen oder ergänzen
					'mode'  => array(
						'type'    => 'string',
						'enum'    => self::MODES,
						'default' => 'replace',
					),
				),
			)
		);
		Rest::route(
			'/link-guard/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_undo' ),
				'permission_callback' => array( self::class, 'can_undo' ),
				'args'                => array(
					'entry' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{32}$',
					),
				),
			)
		);
		Rest::route(
			'/link-guard/ignore',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_ignore' ),
				'permission_callback' => array( self::class, 'can_edit_post' ),
				'args'                => array(
					'post'    => $post,
					'ref'     => $ref,
					'ignored' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function can_edit_post( $request ): bool {
		return Rest::can_edit( $request ) && current_user_can( 'edit_post', (int) $request['post'] );
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function can_undo( $request ): bool {
		foreach ( self::log() as $entry ) {
			if ( ( $entry['id'] ?? '' ) === (string) $request['entry'] ) {
				return Rest::can_edit( $request ) && current_user_can( 'edit_post', (int) $entry['post'] );
			}
		}
		return Rest::can_edit( $request );
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function rest_replace( $request ) {
		$result = self::replace_product( (int) $request['post'], (string) $request['from'], (string) $request['to'], 'manual', sanitize_text_field( (string) $request['title'] ), (string) $request['mode'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'entry' => $result ) );
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function rest_undo( $request ) {
		$result = self::undo( (string) $request['entry'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'entry' => $result ) );
	}

	/**
	 * Fund aus- bzw. wieder einblenden (hier und im Dashboard, mit der nächsten Meldung).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function rest_ignore( $request ) {
		$post_id = (int) $request['post'];
		$ref     = (string) $request['ref'];
		$ignored = (bool) $request['ignored'];
		$state   = self::state();
		foreach ( (array) ( $state['posts'][ $post_id ] ?? array() ) as $i => $f ) {
			if ( ( $f['ref'] ?? '' ) === $ref ) {
				$state['posts'][ $post_id ][ $i ]['status'] = $ignored ? 'ignored' : 'open';
			}
		}
		$state['ignored'][] = array(
			'externalId' => View::article_key( $post_id ),
			'ref'        => $ref,
			'ignored'    => $ignored,
		);
		$state['ignored']   = array_slice( $state['ignored'], -200 );
		self::save( $state );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	// ─── WP-Admin (Abschnitt der Seite „Beitrags-Check“) ─────────────────────────

	public static function render_section( array $clicks ): void {
		$state  = self::state();
		$rows   = array();
		$groups = self::successor_groups( (array) $state['posts'] );
		foreach ( (array) $state['posts'] as $post_id => $findings ) {
			foreach ( (array) $findings as $f ) {
				// „Nachfolger erschienen“ mit belegtem Nachfolger steht im eigenen Abschnitt (#127)
				if ( 'superseded' === ( $f['reason'] ?? '' ) && is_array( $f['successor'] ?? null ) ) {
					continue;
				}
				if ( in_array( $f['status'] ?? '', array( 'open', 'ignored', 'replace_requested' ), true ) ) {
					$rows[] = array(
						'post'   => (int) $post_id,
						'clicks' => (int) ( $clicks[ View::article_key( (int) $post_id ) ] ?? 0 ),
						'f'      => $f,
					);
				}
			}
		}
		$rank = array(
			'high'   => 0,
			'medium' => 1,
			'low'    => 2,
		);
		usort( $rows, static fn( $a, $b ) => ( 'ignored' === $a['f']['status'] ) <=> ( 'ignored' === $b['f']['status'] ) ?: ( $rank[ $a['f']['severity'] ] ?? 3 ) <=> ( $rank[ $b['f']['severity'] ] ?? 3 ) ?: $b['clicks'] <=> $a['clicks'] );
		$log = array_slice( self::log(), 0, 20 );
		?>
		<h2 style="margin-top:2rem"><?php esc_html_e( 'Link guard', 'affilinode' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Products in posts that are no longer available – with the reason and replacement suggestions from affilinode. “Replace” rewrites the product in the affilinode shortcodes and blocks of the post; the previous version is kept as a revision and can be restored below. Posts are never changed without a click unless automatic replacement is switched on in the settings.', 'affilinode' ); ?>
		</p>
		<?php if ( ! self::enabled() ) : ?>
			<div class="notice is-dismissible notice-info inline"><p><?php esc_html_e( 'The link guard is switched off or no API key is configured (Settings → Post check & weekly report).', 'affilinode' ); ?></p></div>
		<?php elseif ( '' !== (string) $state['error'] ) : ?>
			<div class="notice is-dismissible notice-warning inline"><p><?php echo esc_html( sprintf( /* translators: %s: error message */ __( 'Last report to affilinode failed: %s', 'affilinode' ), (string) $state['error'] ) ); ?></p></div>
		<?php endif; ?>
		<?php self::render_successors( $groups ); ?>
		<?php if ( ! $rows ) : ?>
			<p><strong><?php esc_html_e( 'No unavailable products found in the posts checked so far.', 'affilinode' ); ?></strong></p>
		<?php else : ?>
			<p>
				<button type="button" class="button button-primary" data-acp-lg-bulk><?php esc_html_e( 'Replace selected', 'affilinode' ); ?></button>
			</p>
			<table class="widefat striped acp-stats__table">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" data-acp-lg-all aria-label="<?php esc_attr_e( 'Select all', 'affilinode' ); ?>"></td>
						<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Product', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Reason', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Clicks (30 days)', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Replacement', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $acp_row ) : ?>
						<?php
						$acp_f       = $acp_row['f'];
						$acp_replace = 'box' === $acp_f['placement'] && $acp_f['suggestions'] && 'ignored' !== $acp_f['status'];
						?>
						<tr data-acp-lg-row data-post="<?php echo esc_attr( (string) $acp_row['post'] ); ?>" data-ref="<?php echo esc_attr( $acp_f['ref'] ); ?>">
							<th scope="row" class="check-column"><?php if ( $acp_replace ) : ?><input type="checkbox" data-acp-lg-pick><?php endif; ?></th>
							<td><a href="<?php echo esc_url( (string) get_edit_post_link( $acp_row['post'] ) ); ?>"><?php echo esc_html( get_the_title( $acp_row['post'] ) ?: '#' . $acp_row['post'] ); ?></a></td>
							<td>
								<?php echo esc_html( $acp_f['title'] ?: $acp_f['ref'] ); ?>
								<?php if ( 'foreign' === $acp_f['placement'] ) : ?>
									<br><small><?php esc_html_e( 'Shortcode of another plugin – please change by hand.', 'affilinode' ); ?></small>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( self::reason_label( $acp_f['reason'] ) ); ?>
								<?php if ( '' !== $acp_f['since'] ) : ?>
									<br><small><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'since %s', 'affilinode' ), wp_date( (string) get_option( 'date_format' ), (int) strtotime( $acp_f['since'] ) ) ) ); ?></small>
								<?php endif; ?>
								<?php if ( 'ignored' === $acp_f['status'] ) : ?>
									<br><small><?php esc_html_e( 'Hidden', 'affilinode' ); ?></small>
								<?php elseif ( 'replace_requested' === $acp_f['status'] ) : ?>
									<br><small><?php esc_html_e( 'Replacement requested in the affilinode dashboard', 'affilinode' ); ?></small>
								<?php endif; ?>
							</td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['clicks'] ) ); ?></td>
							<td>
								<?php if ( $acp_f['suggestions'] ) : ?>
									<select data-acp-lg-to>
										<?php foreach ( $acp_f['suggestions'] as $acp_s ) : ?>
											<option value="<?php echo esc_attr( $acp_s['productId'] ); ?>" title="<?php echo esc_attr( $acp_s['reason'] ); ?>"><?php echo esc_html( $acp_s['title'] ); ?></option>
										<?php endforeach; ?>
									</select>
									<br><small><?php echo esc_html( $acp_f['suggestions'][0]['reason'] ); ?></small>
								<?php else : ?>
									–
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $acp_replace ) : ?>
									<button type="button" class="button button-small" data-acp-lg-replace><?php esc_html_e( 'Replace', 'affilinode' ); ?></button>
								<?php endif; ?>
								<button type="button" class="button-link" data-acp-lg-ignore="<?php echo 'ignored' === $acp_f['status'] ? '0' : '1'; ?>"><?php echo esc_html( 'ignored' === $acp_f['status'] ? __( 'Show again', 'affilinode' ) : __( 'Hide', 'affilinode' ) ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php if ( $log ) : ?>
			<h3><?php esc_html_e( 'Recent replacements', 'affilinode' ); ?></h3>
			<table class="widefat striped acp-stats__table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Replaced', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'When', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $log as $acp_e ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( (string) get_edit_post_link( (int) $acp_e['post'] ) ); ?>"><?php echo esc_html( get_the_title( (int) $acp_e['post'] ) ?: '#' . $acp_e['post'] ); ?></a></td>
							<td>
								<code><?php echo esc_html( $acp_e['from'] ); ?></code> <?php echo 'replace' === ( $acp_e['mode'] ?? 'replace' ) ? '→' : '+'; ?> <?php echo esc_html( $acp_e['to_title'] ?: $acp_e['to'] ); ?>
								<?php if ( 'replace' !== ( $acp_e['mode'] ?? 'replace' ) ) : ?>
									<br><small><?php echo esc_html( 'hint' === $acp_e['mode'] ? __( 'successor added as a note', 'affilinode' ) : __( 'successor added as a second box', 'affilinode' ) ); ?></small>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $acp_e['at'] ) ); ?>
								<br><small><?php echo esc_html( 'auto' === $acp_e['source'] ? __( 'automatically', 'affilinode' ) : ( 'dashboard' === $acp_e['source'] ? __( 'requested in the dashboard', 'affilinode' ) : __( 'by click', 'affilinode' ) ) ); ?></small>
							</td>
							<td>
								<?php if ( empty( $acp_e['undone'] ) ) : ?>
									<button type="button" class="button button-small" data-acp-lg-undo="<?php echo esc_attr( $acp_e['id'] ); ?>"><?php esc_html_e( 'Undo', 'affilinode' ); ?></button>
								<?php else : ?>
									<?php esc_html_e( 'Undone', 'affilinode' ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php self::admin_script(); ?>
		<?php
	}

	/** Skript der Knöpfe (assets/js/link-guard-admin.js) mit Adresse der REST-Routen und Nonce. */
	private static function admin_script(): void {
		$handle = 'affilinode-link-guard-admin';
		wp_enqueue_script( $handle, plugins_url( 'assets/js/link-guard-admin.js', FILE ), array(), VERSION, true );
		wp_add_inline_script(
			$handle,
			'window.affilinodeLinkGuard=' . wp_json_encode(
				array(
					'base'  => esc_url_raw( rest_url( Rest::NS . '/link-guard/' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Abschnitt „Nachfolger verfügbar“ (#127): je Produkt „In 4 Beiträgen ist der Nachfolger verfügbar“, Vergleich
	 * alt/neu, Aktionen ersetzen, ergänzen (zweite Box), Hinweis, ausblenden. Die Knöpfe bedient das Skript von
	 * render_section().
	 *
	 * @param array $groups successor_groups().
	 */
	private static function render_successors( array $groups ): void {
		if ( ! $groups ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Successor available', 'affilinode' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Products in your posts for which a confirmed successor is available – only successors with evidence (your own choice or a source such as Wikidata, manufacturer data or the same model series), never guesses. Replace the old product or add the successor (second box or a note “Successor: …”); every change is saved as a revision and can be undone below.', 'affilinode' ); ?></p>
		<?php foreach ( $groups as $acp_g ) : ?>
			<?php
			$acp_s    = $acp_g['successor'];
			$acp_rows = array(
				array( __( 'Release date', 'affilinode' ), self::month_text( (string) $acp_s['previousReleaseDate'] ), self::month_text( (string) $acp_s['releaseDate'] ), '' ),
				array( __( 'Best price', 'affilinode' ), self::price_text( $acp_s['price']['old'], (string) $acp_s['price']['currency'] ), self::price_text( $acp_s['price']['new'], (string) $acp_s['price']['currency'] ), '' ),
			);
			foreach ( (array) $acp_s['specs'] as $acp_spec ) {
				$acp_rows[] = array( $acp_spec['label'], '' !== $acp_spec['old'] ? $acp_spec['old'] : '–', '' !== $acp_spec['new'] ? $acp_spec['new'] : '–', $acp_spec['better'] );
			}
			?>
			<div class="acp-lg-successor" data-acp-lg-group style="margin:1rem 0 1.5rem">
				<h4 style="margin-bottom:.25rem">
					<?php
					echo esc_html(
						$acp_g['open'] > 0
							/* translators: %d: number of posts */
							? sprintf( _n( 'The successor is available in %d post', 'The successor is available in %d posts', $acp_g['open'], 'affilinode' ), $acp_g['open'] )
							: __( 'Successor available – nothing left to do', 'affilinode' )
					);
					?>
				</h4>
				<p style="margin-top:0">
					<?php echo esc_html( $acp_g['title'] ); ?> → <strong><?php echo esc_html( $acp_s['title'] ); ?></strong>
					<br><small>
						<?php
						/* translators: %s: evidence, e.g. "Wikidata" */
						echo esc_html( sprintf( __( 'Evidence: %s', 'affilinode' ), $acp_s['evidence'] . ( '' !== $acp_s['evidenceDetail'] ? ' – ' . $acp_s['evidenceDetail'] : '' ) ) );
						?>
					</small>
				</p>
				<table class="widefat striped acp-stats__table" style="max-width:640px;margin-bottom:.75rem">
					<thead><tr><td></td><th><?php esc_html_e( 'In the post', 'affilinode' ); ?></th><th><?php esc_html_e( 'Successor', 'affilinode' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $acp_rows as [ $acp_label, $acp_old, $acp_new, $acp_better ] ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $acp_label ); ?></th>
								<td<?php echo 'old' === $acp_better ? ' style="font-weight:600"' : ''; ?>><?php echo esc_html( $acp_old ); ?></td>
								<td<?php echo 'new' === $acp_better ? ' style="font-weight:600"' : ''; ?>><?php echo esc_html( $acp_new ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $acp_g['open'] > 0 ) : ?>
					<p>
						<button type="button" class="button button-primary" data-acp-lg-succ-all="replace"><?php esc_html_e( 'Replace everywhere', 'affilinode' ); ?></button>
						<button type="button" class="button" data-acp-lg-succ-all="add"><?php esc_html_e( 'Add everywhere (second box)', 'affilinode' ); ?></button>
						<button type="button" class="button" data-acp-lg-succ-all="hint"><?php esc_html_e( 'Add note everywhere', 'affilinode' ); ?></button>
					</p>
				<?php endif; ?>
				<table class="widefat striped acp-stats__table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $acp_g['posts'] as $acp_p ) : ?>
							<?php $acp_own = 'box' === $acp_p['placement'] && 'open' === $acp_p['status']; ?>
							<tr data-post="<?php echo esc_attr( (string) $acp_p['post'] ); ?>" data-ref="<?php echo esc_attr( $acp_p['ref'] ); ?>" data-to="<?php echo esc_attr( $acp_s['productId'] ); ?>" data-to-title="<?php echo esc_attr( $acp_s['title'] ); ?>"<?php echo $acp_own ? ' data-acp-lg-open' : ''; ?>>
								<td>
									<a href="<?php echo esc_url( (string) get_edit_post_link( $acp_p['post'] ) ); ?>"><?php echo esc_html( get_the_title( $acp_p['post'] ) ?: '#' . $acp_p['post'] ); ?></a>
									<?php if ( 'ignored' === $acp_p['status'] ) : ?>
										<br><small><?php esc_html_e( 'Hidden', 'affilinode' ); ?></small>
									<?php elseif ( 'replace_requested' === $acp_p['status'] ) : ?>
										<br><small><?php esc_html_e( 'Requested in the affilinode dashboard', 'affilinode' ); ?></small>
									<?php elseif ( 'foreign' === $acp_p['placement'] ) : ?>
										<br><small><?php esc_html_e( 'Shortcode of another plugin – please change by hand.', 'affilinode' ); ?></small>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $acp_own ) : ?>
										<button type="button" class="button button-small" data-acp-lg-succ="replace"><?php esc_html_e( 'Replace', 'affilinode' ); ?></button>
										<button type="button" class="button button-small" data-acp-lg-succ="add"><?php esc_html_e( 'Add second box', 'affilinode' ); ?></button>
										<button type="button" class="button button-small" data-acp-lg-succ="hint"><?php esc_html_e( 'Add note', 'affilinode' ); ?></button>
									<?php endif; ?>
									<button type="button" class="button-link" data-acp-lg-ignore="<?php echo 'ignored' === $acp_p['status'] ? '0' : '1'; ?>"><?php echo esc_html( 'ignored' === $acp_p['status'] ? __( 'Show again', 'affilinode' ) : __( 'Ignore', 'affilinode' ) ); ?></button>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endforeach; ?>
		<?php
	}
}
