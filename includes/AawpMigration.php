<?php
/**
 * Umzug von AAWP (Amazon Affiliate WordPress Plugin): reine Umwandlungsfunktionen ohne WordPress-Aufrufe, damit
 * bin/aawp-migration-test.php sie prüfen kann. Genutzt von Aawp.php (Kompatibilität) und MigrationPage.php (Umzug).
 *
 * Formate (nur nachgebildet, kein Code von AAWP übernommen):
 *   Belegt – offizielle Doku aawp.de/getaawp.com („Shortcodes“, „fields – einzelne Produktdaten“), Stand 10/2026:
 *     [amazon box="ASIN[,ASIN…]"]           Produktbox(en)
 *     [amazon link="ASIN"]                    Textlink
 *     [amazon fields="ASIN" value="…"]        einzelnes Feld: u. a. asin, ean, isbn, title, url, link, image, thumb,
 *                                             description, price, button, rating (übernommen: siehe FIELDS)
 *     [amazon bestseller="Suchbegriff"]       Bestsellerliste (items="1–25") → [affilinode_amazon_list sort="bestseller"]
 *     [amazon new="Suchbegriff/Node"]         Neuerscheinungen (items="1–25") → [affilinode_amazon_list sort="new"]
 *     orderby/order, filterby/filter/filter_type (mehrere Boxen, Listen; Doku „How-to sort/filter products“)
 *                                             → sort (Listen: order), only_available, min_discount (arrangement())
 *   Angenommen: weitere Feldwerte star_rating, reviews, list_price, amount_saved, percentage_saved, last_update
 *   (gängige AAWP-Werte, die öffentliche Seite war beim Schreiben nicht abrufbar), image="2" = zweites Bild,
 *   tracking_id="…" = eigene Amazon-Tracking-ID für genau diesen Shortcode (laut Issue #65; die Doku war auch
 *   dafür nicht abrufbar) → `tracking` im affilinode-Shortcode (tracking_id()).
 *     Attribute title, title_length, link_title, template, grid, button_text, description, image
 *     Vergleichstabellen: im Backend „AAWP → Tabellen“, eingebunden per Shortcode oder Gutenberg-Block.
 *   Angenommen (nicht öffentlich dokumentiert, deshalb defensiv):
 *     [amazon table="<Post-ID>"]              Tabelle als eigener Post-Type (aawp_table); die ASINs stehen in den
 *                                             Post-Meta der Tabelle – table_asins() durchsucht alle Meta-Werte.
 *     Template-Namen horizontal/vertical/list/table/widget*  → TEMPLATE_MAP
 *     Gutenberg-Block: Name beginnt mit "aawp/", Attribute im Kommentar – block_atts() versucht mehrere Schreibweisen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AawpMigration {

	/** Shortcode-Arten in der Reihenfolge, in der sie erkannt werden (das erste vorhandene Attribut gewinnt). */
	public const KINDS = array( 'box', 'link', 'fields', 'table', 'bestseller', 'new' );

	/** Post-Type der AAWP-Tabellen (Annahme, siehe Kopf). */
	public const TABLE_TYPE = 'aawp_table';

	/**
	 * AAWP-Template → affilinode-Template (Annahme: Namen der mitgelieferten AAWP-Templates).
	 * box|horizontal → Produktbox, vertical/widget → Karte, list/table/widget-small → kompakt.
	 */
	public const TEMPLATE_MAP = array(
		''                => 'box',
		'box'             => 'box',
		'horizontal'      => 'box',
		'default'         => 'box',
		'vertical'        => 'card',
		'widget'          => 'card',
		'widget-vertical' => 'card',
		'grid'            => 'card',
		'list'            => 'compact',
		'table'           => 'compact',
		'widget-small'    => 'compact',
		'small'           => 'compact',
	);

	/**
	 * fields-Werte, die affilinode ausgeben kann (Rest → Hinweis für Redakteure, z. B. ean, isbn, image_count).
	 * image/thumb verlinken nur die Bild-Adresse der API (Amazon-Bilder werden nie gespeichert), rating/star_rating/
	 * reviews nur, wenn die API eine Bewertung liefert; Preisfelder wie in den Boxen nur mit aktuellem Preis.
	 * prime bekommt einen eigenen Hinweis (Art „prime“): Die Amazon Creators API liefert keine Prime-Berechtigung
	 * (offersV2, Feldtabelle „OffersV1 to OffersV2“: DeliveryInfo.IsPrimeEligible „Not Available“, Stand 06.10.2026).
	 */
	public const FIELDS = array(
		'title',
		'price',
		'button',
		'link',
		'url',
		'asin',
		'image',
		'thumb',
		'description',
		'rating',
		'star_rating',
		'reviews',
		'list_price',
		'amount_saved',
		'percentage_saved',
		'last_update',
	);

	/** Höchstens so viele Einträge hat eine dynamische Amazon-Liste (wie die Amazon-Suche je Seite). */
	public const LIST_MAX = 10;

	/**
	 * Sortierung (#69): AAWP orderby → affilinode sort je Richtung [aufsteigend, absteigend]; '' = gibt es nicht
	 * (dann bleibt die Reihenfolge der Quelle). BELEGT (AAWP-Doku „How-to sort products“, getaawp.com, abgerufen
	 * 07.10.2026): orderby title|price|percentage_saved|amount_saved|rating, order asc|desc, für mehrere Boxen,
	 * Bestseller- und Neuerscheinungs-Listen.
	 * ANNAHMEN: Ohne order gilt die übliche Richtung (Preis und Titel aufsteigend, Ersparnis und Bewertung
	 * absteigend) – die Doku nennt keinen Standard und gibt order in jedem Beispiel an. amount_saved (Ersparnis als
	 * Betrag) wird zu discount (Ersparnis in Prozent): affilinode sortiert nur nach Prozent.
	 */
	public const ORDERBY = array(
		'price'            => array( 'price', '-price' ),
		'title'            => array( 'title', '' ),
		'percentage_saved' => array( '', 'discount' ),
		'amount_saved'     => array( '', 'discount' ),
		'rating'           => array( '', 'rating' ),
	);

	/**
	 * Attribute eines Shortcodes lesen (wie shortcode_parse_atts, aber ohne WordPress): key="v", key='v', key=v,
	 * typografische Anführungszeichen, positionale Werte. Schlüssel klein geschrieben.
	 *
	 * @return array<int|string, string>
	 */
	public static function parse_atts( string $text ): array {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = strtr( $text, array( "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2033}" => '"', "\u{2018}" => "'", "\u{2019}" => "'", "\u{2032}" => "'", "\u{00A0}" => ' ' ) );
		$atts = array();
		if ( preg_match_all( '/([\w-]+)\s*=\s*"([^"]*)"|([\w-]+)\s*=\s*\'([^\']*)\'|([\w-]+)\s*=\s*([^\s\'"]+)|"([^"]*)"|\'([^\']*)\'|(\S+)/u', $text, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				if ( '' !== ( $m[1] ?? '' ) ) {
					$atts[ strtolower( $m[1] ) ] = trim( $m[2] );
				} elseif ( '' !== ( $m[3] ?? '' ) ) {
					$atts[ strtolower( $m[3] ) ] = trim( $m[4] );
				} elseif ( '' !== ( $m[5] ?? '' ) ) {
					$atts[ strtolower( $m[5] ) ] = trim( $m[6] );
				} else {
					$value = trim( (string) ( $m[9] ?? $m[8] ?? $m[7] ?? '' ) );
					$value = '' !== $value ? $value : trim( (string) ( ( $m[8] ?? '' ) . ( $m[7] ?? '' ) ) );
					if ( '' !== $value && '/' !== $value ) {
						$atts[] = $value;
					}
				}
			}
		}
		return $atts;
	}

	/**
	 * Alle [amazon …]-Shortcodes eines Beitrags. Eingeschlossener Inhalt ([amazon link="…"]Text[/amazon]) wird
	 * nur ohne verschachtelte Shortcodes erkannt.
	 *
	 * @return array<int, array{atts: array<int|string, string>, content: string}>
	 */
	public static function shortcodes( string $content ): array {
		$out = array();
		if ( ! str_contains( $content, '[amazon' ) ) {
			return $out;
		}
		if ( preg_match_all( '/(?<!\[)\[amazon(\s[^\]]*)?\](?:([^\[]*)\[\/amazon\])?/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$out[] = array(
					'atts'    => self::parse_atts( rtrim( (string) ( $m[1] ?? '' ), '/ ' ) ),
					'content' => trim( (string) ( $m[2] ?? '' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Art eines Shortcodes (box, link, fields, table, bestseller, new) oder '' (unbekannt).
	 *
	 * @param array<int|string, string> $atts Attribute.
	 */
	public static function kind( array $atts ): string {
		foreach ( self::KINDS as $kind ) {
			if ( isset( $atts[ $kind ] ) && '' !== trim( (string) $atts[ $kind ] ) ) {
				return $kind;
			}
		}
		return '';
	}

	/**
	 * AAWP-Shortcode → affilinode-Ausgabe.
	 *
	 * Ergebnis [Aktion, Attribute]:
	 *   affilinode_product|_products|_button  eigener Shortcode mit diesen Attributen
	 *   affilinode_amazon_list            dynamische Amazon-Liste (bestseller/new): keyword, sort, limit, node, template
	 *   field                             Einzelfeld: id, field (siehe FIELDS), text, image (Bildnummer)
	 *   table                             Vergleich aus einer AAWP-Tabelle: table (Post-ID)
	 *   note                              nur Hinweis für Redakteure: kind (u. a. fields, prime), value
	 *
	 * Eine eigene Tracking-ID (tracking_id="…") steht – außer bei Hinweisen – zusätzlich als `tracking` in den
	 * Attributen (siehe tracking_id()).
	 *
	 * @param array<int|string, mixed> $atts    Attribute (roh).
	 * @param string                   $content Eingeschlossener Inhalt.
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function map( array $atts, string $content = '' ): array {
		$atts                = array_change_key_case( array_map( static fn( $v ) => trim( (string) $v ), array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
		[ $action, $mapped ] = self::map_kind( $atts, $content );
		$tracking            = self::tracking_id( $atts );
		if ( '' !== $tracking && 'note' !== $action ) {
			$mapped['tracking'] = $tracking;
		}
		return array( $action, $mapped );
	}

	/**
	 * Eigene Tracking-ID eines AAWP-Shortcodes (tracking_id="meinblog-21", siehe Kopf; trackingid und tracking werden
	 * vorsichtshalber ebenfalls gelesen). Übernommen wird der Wert, wie er dasteht – nur ohne Zeichen, die einen
	 * Shortcode beenden könnten, höchstens 100 Zeichen. Geprüft wird beim Rendern (View::tracking_tag()): Ein
	 * ungültiger Wert zählt dort nicht, Redakteure sehen an der Box einen Hinweis.
	 *
	 * @param array<string, string> $atts Attribute (klein, getrimmt).
	 */
	public static function tracking_id( array $atts ): string {
		foreach ( array( 'tracking_id', 'trackingid', 'tracking' ) as $key ) {
			$value = trim( (string) preg_replace( '/["\'\[\]<>\x00-\x1F]+/', '', (string) ( $atts[ $key ] ?? '' ) ) );
			if ( '' !== $value ) {
				return substr( $value, 0, 100 );
			}
		}
		return '';
	}

	/**
	 * Sortieren und Filtern mehrerer Produkte (#69) aus den AAWP-Attributen orderby/order (siehe ORDERBY) und
	 * filterby/filter/filter_type. Ergebnis: sort, only_available, min_discount – nur gesetzte Werte.
	 *
	 * Filter, BELEGT (AAWP-Doku „How-to filter products“, getaawp.com, abgerufen 07.10.2026): filterby
	 * asin|title|price, filter = Text, ganze Zahl, „offer“ oder „available“, filter_type include (Standard)|exclude,
	 * filter_compare equal|less|more|range für Preise. Übernommen wird, was affilinode genauso kann:
	 *   filterby="price" filter="available"  → only_available="1"
	 *   filterby="price" filter="offer"      → min_discount="1" (ANNAHME: „on sale“ bei AAWP = Amazon zeigt eine
	 *                                           Ersparnis gegenüber dem Streichpreis – affilinode: mindestens 1 %)
	 * Nicht übernommen (die Box zeigt dann ungefiltert): filter_type="exclude", Preisgrenzen (filter_compare),
	 * Filter nach ASIN und nach Titel. Ein Titel-Filter wird bewusst NICHT zu brand: AAWP sucht den Text im Titel
	 * („iphone“), brand vergleicht die ganze Marke – die Liste bliebe sonst oft leer. Eine Marke kennt AAWP nicht.
	 *
	 * @param array<string, string> $atts Attribute (klein, getrimmt).
	 * @return array<string, string>
	 */
	public static function arrangement( array $atts ): array {
		$out     = array();
		$orderby = strtolower( trim( (string) ( $atts['orderby'] ?? '' ) ) );
		if ( isset( self::ORDERBY[ $orderby ] ) ) {
			$order = strtolower( trim( (string) ( $atts['order'] ?? '' ) ) );
			$pair  = self::ORDERBY[ $orderby ];
			$sort  = match ( $order ) {
				'asc'   => $pair[0],
				'desc'  => $pair[1],
				default => '' !== $pair[0] ? $pair[0] : $pair[1],
			};
			if ( '' !== $sort ) {
				$out['sort'] = $sort;
			}
		}
		$exclude = 'exclude' === strtolower( trim( (string) ( $atts['filter_type'] ?? '' ) ) );
		if ( ! $exclude && 'price' === strtolower( trim( (string) ( $atts['filterby'] ?? '' ) ) ) ) {
			$filter = strtolower( trim( (string) ( $atts['filter'] ?? '' ) ) );
			if ( 'available' === $filter ) {
				$out['only_available'] = '1';
			} elseif ( 'offer' === $filter ) {
				$out['min_discount'] = '1';
			}
		}
		return $out;
	}

	/**
	 * Zuordnung je Art (ohne Tracking-ID, siehe map()).
	 *
	 * @param array<string, string> $atts    Attribute (klein, getrimmt).
	 * @param string                $content Eingeschlossener Inhalt.
	 * @return array{0: string, 1: array<string, string>}
	 */
	private static function map_kind( array $atts, string $content ): array {
		$kind = self::kind( $atts );
		$text = trim( (string) ( $atts['title'] ?? '' ) );

		switch ( $kind ) {
			case 'box':
				$asins = MigrationRequests::asin_list( $atts['box'] );
				if ( ! $asins ) {
					return array( 'note', array( 'kind' => 'box', 'value' => $atts['box'] ) );
				}
				$template = self::TEMPLATE_MAP[ strtolower( $atts['template'] ?? '' ) ] ?? 'box';
				$grid     = (int) ( $atts['grid'] ?? 0 );
				$ids      = array_map( static fn( $a ) => 'asin:' . $a, $asins );
				if ( 1 === count( $ids ) && $grid < 2 ) {
					$out = array(
						'id'       => $ids[0],
						'template' => $template,
					);
					if ( '' !== $text ) {
						$out['title'] = $text;
					}
					return array( 'affilinode_product', $out );
				}
				$out = array(
					'ids'      => implode( ',', $ids ),
					'template' => $grid >= 2 ? 'card' : $template,
				);
				if ( $grid >= 2 || 'card' === $out['template'] ) {
					$out['columns'] = (string) max( 2, min( 4, $grid >= 2 ? $grid : 3 ) );
				}
				return array( 'affilinode_products', $out + self::arrangement( $atts ) );

			case 'link':
				$asin = MigrationRequests::asin_list( $atts['link'], 1 )[0] ?? '';
				if ( '' === $asin ) {
					return array( 'note', array( 'kind' => 'link', 'value' => $atts['link'] ) );
				}
				return array(
					'field',
					array(
						'id'    => 'asin:' . $asin,
						'field' => 'link',
						'text'  => '' !== trim( $content ) ? trim( $content ) : $text,
					),
				);

			case 'fields':
				$asin  = MigrationRequests::asin_list( $atts['fields'], 1 )[0] ?? '';
				$value = strtolower( $atts['value'] ?? '' );
				if ( '' === $asin ) {
					return array( 'note', array( 'kind' => 'fields', 'value' => $atts['fields'] ) );
				}
				if ( 'button' === $value ) {
					$out = array( 'id' => 'asin:' . $asin );
					if ( '' !== ( $atts['button_text'] ?? '' ) ) {
						$out['label'] = $atts['button_text'];
					}
					return array( 'affilinode_button', $out );
				}
				// Prime: eigener Hinweis – die Amazon Creators API liefert keine Prime-Angabe mehr (#70)
				if ( 'prime' === $value ) {
					return array( 'note', array( 'kind' => 'prime', 'value' => 'prime' ) );
				}
				if ( ! in_array( $value, self::FIELDS, true ) ) {
					return array( 'note', array( 'kind' => 'fields', 'value' => '' !== $value ? $value : '?' ) );
				}
				$out = array(
					'id'    => 'asin:' . $asin,
					'field' => $value,
					'text'  => '' !== trim( $content ) ? trim( $content ) : $text,
				);
				// image="2": zweites Bild (Annahme: 1-basiert wie in der AAWP-Doku zu image/thumb)
				if ( in_array( $value, array( 'image', 'thumb' ), true ) && ctype_digit( $atts['image'] ?? '' ) && (int) $atts['image'] > 1 ) {
					$out['image'] = (string) min( 10, (int) $atts['image'] );
				}
				return array( 'field', $out );

			case 'table':
				$table = ctype_digit( $atts['table'] ) ? ltrim( $atts['table'], '0' ) : '';
				return '' === $table
					? array( 'note', array( 'kind' => 'table', 'value' => $atts['table'] ) )
					: array( 'table', array( 'table' => $table ) );

			case 'bestseller':
			case 'new':
				return self::map_list( $kind, $atts );
		}
		return array( 'note', array( 'kind' => '', 'value' => '' ) );
	}

	/**
	 * [amazon bestseller="…"] / [amazon new="…"] → [affilinode_amazon_list]: dynamische Amazon-Liste, die affilinode
	 * höchstens alle 24 h über den Amazon-Zugang des Kontos aktualisiert (GET /v1/lists/amazon).
	 *
	 * Wert = Stichwort; eine reine Zahl ist laut AAWP-Doku („Suchbegriff/Node“) ein BrowseNode. Die Amazon-Suche
	 * braucht aber immer ein Stichwort – dann muss eines in keywords="…" stehen, sonst bleibt es beim Hinweis.
	 * items (AAWP 1–25) wird auf 10 begrenzt. Darstellung: grid="2–4" bzw. vertikale Templates → Karten-Grid,
	 * sonst untereinander (wie die waagerechten AAWP-Boxen).
	 *
	 * @param array<string, string> $atts Attribute (klein, getrimmt).
	 * @return array{0: string, 1: array<string, string>}
	 */
	private static function map_list( string $kind, array $atts ): array {
		$value   = trim( $atts[ $kind ] );
		$node    = '';
		$keyword = $value;
		foreach ( array( 'browse_node', 'browsenode', 'node' ) as $key ) {
			if ( ctype_digit( $atts[ $key ] ?? '' ) ) {
				$node = $atts[ $key ];
				break;
			}
		}
		if ( ctype_digit( $value ) ) {
			$node    = '' !== $node ? $node : $value;
			$keyword = trim( (string) ( $atts['keywords'] ?? $atts['keyword'] ?? '' ) );
		}
		$keyword = trim( (string) preg_replace( '/\s+/u', ' ', $keyword ) );
		if ( strlen( $keyword ) < 2 ) {
			return array(
				'note',
				array(
					'kind'  => 'list_node',
					'value' => $value,
				),
			);
		}
		$items = (int) ( $atts['items'] ?? 0 );
		$out   = array(
			'keyword' => function_exists( 'mb_substr' ) ? mb_substr( $keyword, 0, 100 ) : substr( $keyword, 0, 100 ),
			'sort'    => $kind,
			'limit'   => (string) ( $items > 0 ? min( self::LIST_MAX, $items ) : self::LIST_MAX ),
		);
		if ( '' !== $node ) {
			$out['node'] = ltrim( $node, '0' ) ?: $node;
		}
		$grid     = (int) ( $atts['grid'] ?? 0 );
		$template = self::TEMPLATE_MAP[ strtolower( $atts['template'] ?? '' ) ] ?? 'box';
		if ( $grid >= 2 || 'card' === $template ) {
			$out['template'] = 'grid';
			$out['columns']  = (string) max( 2, min( 4, $grid >= 2 ? $grid : 3 ) );
		} else {
			$out['template'] = 'list';
		}
		// Sortierung heißt bei [affilinode_amazon_list] order – sort ist dort die Listenart (bestseller/new)
		$arrangement = self::arrangement( $atts );
		if ( isset( $arrangement['sort'] ) ) {
			$arrangement = array( 'order' => $arrangement['sort'] ) + $arrangement;
			unset( $arrangement['sort'] );
		}
		return array( 'affilinode_amazon_list', $out + $arrangement );
	}

	/**
	 * ASINs einer AAWP-Tabelle aus ihren Post-Meta (Annahme: Produkte als serialisiertes Array/JSON oder Liste in
	 * einem oder mehreren Meta-Werten). Gesucht wird defensiv nach ASIN-förmigen Werten (B0… bzw. ISBN-10 unter einem
	 * Schlüssel „asin“) in Meta-Schlüsseln, die nach Produkten/Zeilen klingen; Reihenfolge bleibt erhalten.
	 *
	 * @param array<string, mixed> $meta Meta-Schlüssel → Wert(e) (wie get_post_meta( $id )).
	 * @return string[]
	 */
	public static function table_asins( array $meta, int $max = 20 ): array {
		$asins = array();
		$walk  = static function ( $value, int $depth, bool $asin_key ) use ( &$walk, &$asins ): void {
			if ( $depth > 6 || count( $asins ) > 200 ) {
				return;
			}
			if ( is_string( $value ) ) {
				$text = trim( $value );
				if ( preg_match( '/^(a|O|s|i):\d*[:;]/', $text ) ) {
					$decoded = @unserialize( $text, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
					if ( false !== $decoded ) {
						$walk( $decoded, $depth + 1, $asin_key );
						return;
					}
				} elseif ( '' !== $text && ( '[' === $text[0] || '{' === $text[0] ) ) {
					$decoded = json_decode( $text, true );
					if ( is_array( $decoded ) ) {
						$walk( $decoded, $depth + 1, $asin_key );
						return;
					}
				}
				foreach ( preg_split( '/[\s,;|]+/', strtoupper( $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token ) {
					if ( preg_match( '/^B0[0-9A-Z]{8}$/', $token ) || ( $asin_key && MigrationRequests::is_asin( $token ) ) ) {
						$asins[ $token ] = true;
					}
				}
				return;
			}
			if ( is_object( $value ) ) {
				$value = (array) $value;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $item ) {
					$walk( $item, $depth + 1, is_string( $key ) && str_contains( strtolower( $key ), 'asin' ) );
				}
			}
		};
		foreach ( $meta as $key => $values ) {
			$key = strtolower( (string) $key );
			if ( ! preg_match( '/product|asin|item|row|data/', $key ) || preg_match( '/setting|option|style|config|_edit_/', $key ) ) {
				continue;
			}
			$walk( $values, 0, str_contains( $key, 'asin' ) );
		}
		// Numerische Schlüssel (ISBN-10) werden in PHP zu int – zurück in Zeichenketten
		return array_slice( array_map( 'strval', array_keys( $asins ) ), 0, $max );
	}

	/**
	 * Attribute eines AAWP-Gutenberg-Blocks → Shortcode-Attribute (Annahme, siehe Kopf):
	 * 1. Shortcode-Schreibweise direkt im Block (box, link, fields, table, …),
	 * 2. ein gespeicherter Shortcode-Text (shortcode/content),
	 * 3. Art in look/type/display/mode + Wert in asin/asins/value/id/table/keyword(s).
	 *
	 * @param array<string, mixed> $attrs Block-Attribute.
	 * @return array<int|string, string>
	 */
	public static function block_atts( array $attrs ): array {
		$flat = array();
		foreach ( $attrs as $key => $value ) {
			if ( is_array( $value ) && array_is_list( $value ) && array_filter( $value, 'is_scalar' ) === $value ) {
				$value = implode( ',', $value );
			}
			if ( is_scalar( $value ) && ! is_bool( $value ) ) {
				$flat[ strtolower( (string) $key ) ] = trim( (string) $value );
			}
		}
		if ( '' !== self::kind( $flat ) ) {
			return $flat;
		}
		foreach ( array( 'shortcode', 'content' ) as $key ) {
			if ( isset( $flat[ $key ] ) && str_contains( $flat[ $key ], '[amazon' ) ) {
				$codes = self::shortcodes( $flat[ $key ] );
				if ( $codes ) {
					return $codes[0]['atts'];
				}
			}
		}
		$kind = '';
		foreach ( array( 'look', 'type', 'display', 'mode', 'kind' ) as $key ) {
			$candidate = strtolower( $flat[ $key ] ?? '' );
			if ( in_array( $candidate, self::KINDS, true ) ) {
				$kind = $candidate;
				break;
			}
		}
		$value = '';
		foreach ( array( 'asin', 'asins', 'value', 'id', 'tableid', 'table_id', 'table', 'keyword', 'keywords' ) as $key ) {
			if ( '' !== ( $flat[ $key ] ?? '' ) ) {
				$value = $flat[ $key ];
				break;
			}
		}
		if ( '' === $kind && '' !== $value ) {
			// Tabellen-ID ohne Art → Tabelle, ASINs ohne Art → Box
			$kind = isset( $flat['tableid'] ) || isset( $flat['table_id'] ) ? 'table' : ( MigrationRequests::asin_list( $value ) ? 'box' : '' );
		}
		if ( '' === $kind || '' === $value ) {
			return array();
		}
		$out = array( $kind => $value ) + array_intersect_key( $flat, array_flip( array( 'value', 'template', 'grid', 'title', 'button_text', 'items', 'image', 'keywords', 'browse_node', 'browsenode', 'tracking_id', 'trackingid', 'tracking', 'orderby', 'order', 'filterby', 'filter', 'filter_type' ) ) );
		if ( 'fields' === $kind && ( $out['value'] ?? '' ) === $value ) {
			unset( $out['value'] );
		}
		return $out;
	}

	/**
	 * Kennzahlen und Kennungen eines Beitragsinhalts: ASINs (box/link/fields), Tabellen-IDs, Shortcodes je Art,
	 * dynamische Listen (bestseller/new, als „Art:Stichwort“) und AAWP-Blöcke.
	 *
	 * @param array<int, array<string, mixed>> $blocks AAWP-Blöcke als [blockName, attrs] (optional, aus parse_blocks).
	 * @return array{asins: string[], tables: int[], codes: array<string, int>, blocks: int, lists: string[]}
	 */
	public static function scan( string $content, array $blocks = array() ): array {
		$asins  = array();
		$tables = array();
		$lists  = array();
		$codes  = array_fill_keys( self::KINDS, 0 );
		$sets   = array_map( static fn( $c ) => $c['atts'], self::shortcodes( $content ) );
		foreach ( $blocks as $block ) {
			$atts = self::block_atts( (array) ( $block['attrs'] ?? array() ) );
			if ( $atts ) {
				$sets[] = $atts;
			}
		}
		foreach ( $sets as $atts ) {
			$atts = array_change_key_case( array_map( static fn( $v ) => trim( (string) $v ), array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
			$kind = self::kind( $atts );
			if ( '' === $kind ) {
				continue;
			}
			++$codes[ $kind ];
			if ( in_array( $kind, array( 'box', 'link', 'fields' ), true ) ) {
				foreach ( MigrationRequests::asin_list( $atts[ $kind ], 'box' === $kind ? 100 : 1 ) as $asin ) {
					$asins[ $asin ] = true;
				}
			} elseif ( 'table' === $kind && ctype_digit( $atts['table'] ) && (int) $atts['table'] > 0 ) {
				$tables[ (int) $atts['table'] ] = true;
			} elseif ( 'bestseller' === $kind || 'new' === $kind ) {
				[ $action, $mapped ] = self::map_list( $kind, $atts );
				if ( 'affilinode_amazon_list' === $action ) {
					$lists[ $kind . ':' . strtolower( $mapped['keyword'] ) ] = true;
				}
			}
		}
		return array(
			'asins'  => array_map( 'strval', array_keys( $asins ) ),
			'tables' => array_keys( $tables ),
			'codes'  => $codes,
			'blocks' => count( $blocks ),
			'lists'  => array_map( 'strval', array_keys( $lists ) ),
		);
	}
}
