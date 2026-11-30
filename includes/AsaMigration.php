<?php
/**
 * Umzug von ASA1 (AmazonSimpleAdmin bzw. „Affiliate Simple Assistent“) und ASA2 („Amazon Simple Affiliate“): reine
 * Umwandlungsfunktionen ohne WordPress, geprüft von bin/asa-migration-test.php. Genutzt von Asa.php
 * (Kompatibilität), PostRewrite.php (Umschreiben) und MigrationPage.php (Umzug).
 *
 * Formate (nur nachgebildet, kein Code übernommen):
 *   ASA1 – BELEGT im Plugin-Code 1.10.3 (wordpress.org, Slug amazonsimpleadmin, Stand 10/2026):
 *     add_shortcode( 'asa' ) und add_shortcode( 'asa_collection' ); bis 1.0.0 dieselbe Syntax per Regex auf
 *     the_content. ASIN = eingeschlossener Inhalt: [asa]ASIN[/asa], [asa book]ASIN[/asa], [asa tpl="…"]ASIN[/asa],
 *     alte Komma-Schreibweise [asa book, comment="x"]ASIN[/asa] (das Plugin entfernt Kommas aus allen Werten).
 *     Template: erster Wert ohne Namen, sonst tpl=. Mitgelieferte Templates: book, book_de, default, default_de,
 *     default_responsive, demo, dvd, mp3, flat_box_horizontal(_de), flat_box_vertical(_de), sidebar_item,
 *     collection_sidebar_default, collection_sidebar_fav_games, error, error_admin.
 *     [asa_collection tpl, items=2, type=random]Label[/asa_collection]: Sammlung aus den Tabellen
 *     {prefix}asa_collection (collection_id, collection_label) und {prefix}asa_collection_item (collection_id,
 *     collection_item_asin). Keine Tracking-ID je Shortcode; Standard in der Option _asa_amazon_tracking_id.
 *   ASA2 – BELEGT in der Doku docs.getasa2.com („Shortcodes“, „Managed templates“, Stand 10/2026):
 *     [asa2]ASIN[/asa2], [asa2 id="42" /], [asa2 ids="slug,225,226" /], Attribute u. a. tpl, tplid, tracking_id,
 *     country_code, title, custom_rating; [asa2_img img="5"]ASIN[/asa2_img]; [asa2_textlink asin="…"]Text[/asa2_textlink]
 *     bzw. id="…"; [asa2_collection]Name[/asa2_collection]; [asa2_smart_collection … /]; [asa2_keywords …].
 *     Mitgelieferte Templates: Book, Carousel, Columns_layout, Flat_box_horizontal, Flat_box_vertical, Flex_1,
 *     Horizontal_box, Image_Layout_1, Image_Layout_Polaroid, Movie, Music, Nova25, Robust, Sortable_table(_2),
 *     Vertical_box. Produkte als Post-Type asa2_repo (Changelog).
 *   ANGENOMMEN:
 *     - Box-Art je Template-Name (TEMPLATE_MAP): waagerechte und Medien-Templates → Box, senkrechte, Bild- und
 *       Spalten-Templates → Karte, Tabellen → Vergleich, Sammlungs-Sidebar → kompakt.
 *     - ASA2-Produkt (asa2_repo): die ASIN steht in einem Post-Meta (Name nicht dokumentiert) – Asa::repo_asin()
 *       sucht defensiv nach einem ASIN-förmigen Wert unter einem Schlüssel mit „asin“.
 *     - ASA2-Sammlungen: Speicherung nicht dokumentiert → Hinweis für Redakteure; smart_collection und keywords
 *       (Abfragen über Filter bzw. die Amazon-Suche) bildet affilinode nicht nach → Hinweis.
 *     - Gutenberg-Block von ASA2 (seit 1.23.0): Name nicht dokumentiert; laut Changelog rendert er einen
 *       gespeicherten Shortcode per do_shortcode – der steht dann als [asa2 …] im Inhalt und wird so erkannt.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AsaMigration {

	/** Erkannte Shortcodes (ASA1 und ASA2). */
	public const TAGS = array( 'asa', 'asa_collection', 'asa2', 'asa2_img', 'asa2_textlink', 'asa2_collection', 'asa2_smart_collection', 'asa2_keywords' );

	/** Shortcodes von ASA1 (ASA2 kann sie mit „ASA 1 support“ ebenfalls ausgeben). */
	public const ASA1_TAGS = array( 'asa', 'asa_collection' );

	/** Textstellen für die Suche in Beiträgen (SQL LIKE). */
	public const NEEDLES = array( '[asa' );

	/** Tabellen der ASA1-Sammlungen (ohne Präfix). */
	public const COLLECTION_TABLE      = 'asa_collection';
	public const COLLECTION_ITEM_TABLE = 'asa_collection_item';

	/** Post-Type der ASA2-Produkte. */
	public const REPO_TYPE = 'asa2_repo';

	/** Höchstens so viele Produkte aus einer Sammlung bzw. ids-Liste. */
	public const LIST_MAX = 20;

	/** Template-Name (klein, ohne _de) → affilinode-Darstellung (ANGENOMMEN, siehe Kopf). */
	public const TEMPLATE_MAP = array(
		''                             => 'box',
		'default'                      => 'box',
		'default_responsive'           => 'box',
		'demo'                         => 'box',
		'book'                         => 'box',
		'dvd'                          => 'box',
		'mp3'                          => 'box',
		'movie'                        => 'box',
		'music'                        => 'box',
		'flat_box_horizontal'          => 'box',
		'horizontal_box'               => 'box',
		'robust'                       => 'box',
		'nova25'                       => 'box',
		'flex_1'                       => 'box',
		'flat_box_vertical'            => 'card',
		'vertical_box'                 => 'card',
		'sidebar_item'                 => 'card',
		'image_layout_1'               => 'card',
		'image_layout_polaroid'        => 'card',
		'columns_layout'               => 'card',
		'carousel'                     => 'card',
		'sortable_table'               => 'table',
		'sortable_table_2'             => 'table',
		'collection_sidebar_default'   => 'compact',
		'collection_sidebar_fav_games' => 'compact',
	);

	/**
	 * Alle ASA-Shortcodes eines Inhalts mit exaktem Text (für das Umschreiben). Eingeschlossener Inhalt nur ohne
	 * verschachtelte Shortcodes; [[asa]] (maskiert) bleibt außen vor.
	 *
	 * @return array<int, array{html: string, tag: string, atts: array<int|string, string>, content: string}>
	 */
	public static function shortcodes( string $content ): array {
		$out = array();
		if ( ! str_contains( $content, '[asa' ) ) {
			return $out;
		}
		$tags = implode( '|', array_map( static fn( $t ) => preg_quote( $t, '/' ), self::TAGS ) );
		if ( preg_match_all( '/(?<!\[)\[(' . $tags . ')(?![\w-])([^\]]*?)(\/)?\](?(3)|(?:([^\[]*)\[\/\1\])?)/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$out[] = array(
					'html'    => (string) $m[0],
					'tag'     => strtolower( (string) $m[1] ),
					'atts'    => self::parse_atts( (string) $m[2], in_array( strtolower( (string) $m[1] ), self::ASA1_TAGS, true ) ),
					'content' => trim( (string) ( $m[4] ?? '' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Attribute wie ASA: WordPress-Schreibweise, Schlüssel klein. ASA1 entfernt Kommas aus allen Werten (alte
	 * Komma-Syntax „[asa book, comment="x"]“); ASA2 nicht – dort trennen Kommas die Einträge von ids="…".
	 *
	 * @return array<int|string, string>
	 */
	public static function parse_atts( string $text, bool $asa1 = true ): array {
		$atts = array();
		foreach ( AawpMigration::parse_atts( rtrim( $text, '/ ' ) ) as $key => $value ) {
			$value = trim( $asa1 ? str_replace( ',', '', (string) $value ) : (string) $value, " \t," );
			if ( is_int( $key ) ) {
				if ( '' !== $value ) {
					$atts[] = $value;
				}
			} else {
				$atts[ $key ] = $value;
			}
		}
		return $atts;
	}

	/**
	 * Template-Name: erster Wert ohne Namen, sonst tpl (wie asa_get_tpl_name_from_options), klein und ohne „_de“.
	 *
	 * @param array<int|string, string> $atts Attribute.
	 */
	public static function template( array $atts ): string {
		$tpl = (string) ( $atts[0] ?? $atts['tpl'] ?? $atts['img_tpl'] ?? '' );
		$tpl = strtolower( trim( $tpl ) );
		return (string) preg_replace( '/_de$/', '', $tpl );
	}

	/** Darstellung eines Templates (TEMPLATE_MAP; Unbekanntes → Box). */
	public static function display( string $template ): string {
		return self::TEMPLATE_MAP[ $template ] ?? 'box';
	}

	/**
	 * ASA-Shortcode → affilinode-Ausgabe (ohne Datenbank).
	 *
	 * Ergebnis [Aktion, Attribute] wie AawpMigration::map(); dazu zwei Aktionen, die Asa::resolve() mit der
	 * Datenbank auflöst:
	 *   collection  ASA1-Sammlung: label, display (box|card|compact|table), limit
	 *   repo        ASA2-Produkt(e) nach Post-ID bzw. Slug: ids (Liste), display, tracking, text, field
	 *
	 * @param array<int|string, string> $atts    Attribute (parse_atts()).
	 * @param string                    $content Eingeschlossener Inhalt (ASIN, Sammlungsname, Linktext).
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function map( string $tag, array $atts, string $content = '' ): array {
		$tag      = strtolower( $tag );
		$tracking = AawpMigration::tracking_id( array_change_key_case( array_filter( $atts, 'is_string', ARRAY_FILTER_USE_KEY ), CASE_LOWER ) );
		$display  = self::display( self::template( $atts ) );
		$content  = trim( $content );
		$with     = static function ( array $out ) use ( $tracking ): array {
			if ( '' !== $tracking ) {
				$out['tracking'] = $tracking;
			}
			return $out;
		};

		switch ( $tag ) {
			case 'asa':
			case 'asa2':
			case 'asa2_img':
			case 'asa2_textlink':
				$asin = MigrationRequests::asin_list( $content . ' ' . (string) ( $atts['asin'] ?? '' ), 1 )[0] ?? '';
				if ( '' === $asin ) {
					$ids = trim( (string) ( $atts['ids'] ?? $atts['id'] ?? '' ) );
					if ( '' !== $ids && 'asa' !== $tag ) {
						return array(
							'repo',
							$with(
								array(
									'ids'     => $ids,
									'display' => $display,
									'field'   => 'asa2_img' === $tag ? 'thumb' : ( 'asa2_textlink' === $tag ? 'link' : '' ),
									'text'    => 'asa2_textlink' === $tag ? $content : '',
									'title'   => (string) ( $atts['title'] ?? '' ),
								)
							),
						);
					}
					return array(
						'note',
						array(
							'kind'  => 'asin',
							'value' => '' !== $content ? $content : $ids,
						),
					);
				}
				return self::product( $tag, 'asin:' . $asin, $atts, $content, $display, $with );

			case 'asa_collection':
			case 'asa2_collection':
				if ( '' === $content ) {
					return array(
						'note',
						array(
							'kind'  => 'collection',
							'value' => '',
						),
					);
				}
				$limit = (int) ( $atts['items'] ?? $atts['limit'] ?? 0 );
				return array(
					'asa_collection' === $tag ? 'collection' : 'note',
					'asa_collection' === $tag
						? $with(
							array(
								'label'   => $content,
								'display' => self::display( self::template( $atts ) ?: 'collection_sidebar_default' ),
								'limit'   => (string) ( $limit > 0 ? min( self::LIST_MAX, $limit ) : self::LIST_MAX ),
								'random'  => 'random' === strtolower( (string) ( $atts['type'] ?? '' ) ) ? '1' : '',
							)
						)
						: array(
							'kind'  => 'asa2_collection',
							'value' => $content,
						),
				);
		}
		// asa2_smart_collection, asa2_keywords: Abfragen, die affilinode nicht nachbildet
		return array(
			'note',
			array(
				'kind'  => $tag,
				'value' => '',
			),
		);
	}

	/**
	 * Ein Produkt nach Art des Shortcodes: Bild ([asa2_img]) → Bildlink, Textlink ([asa2_textlink]) → Textlink, sonst
	 * Box bzw. Karte (Tabellen-Templates bei einem Produkt: Box).
	 *
	 * @param array<int|string, string> $atts Attribute.
	 * @param callable(array): array    $with Hängt die Tracking-ID an.
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function product( string $tag, string $id, array $atts, string $content, string $display, callable $with ): array {
		if ( 'asa2_img' === $tag ) {
			return array(
				'field',
				$with(
					array(
						'id'    => $id,
						'field' => 'thumb',
						'text'  => '',
					)
				),
			);
		}
		if ( 'asa2_textlink' === $tag ) {
			$text = MigrationRequests::is_asin( strtoupper( $content ) ) ? '' : $content;
			return array(
				'field',
				$with(
					array(
						'id'    => $id,
						'field' => 'link',
						'text'  => '' !== $text ? $text : (string) ( $atts['title'] ?? '' ),
					)
				),
			);
		}
		$out = array(
			'id'       => $id,
			'template' => in_array( $display, array( 'card', 'compact' ), true ) ? $display : 'box',
		);
		if ( '' !== trim( (string) ( $atts['title'] ?? '' ) ) ) {
			$out['title'] = trim( (string) $atts['title'] );
		}
		return array( 'affilinode_product', $with( $out ) );
	}

	/**
	 * Mehrere Produkte (Sammlung, ids-Liste) → [affilinode_products] bzw. Vergleich (Tabellen-Template) bzw. eine Box.
	 *
	 * @param string[] $ids     Kennungen (asin:…).
	 * @param string   $display Darstellung (TEMPLATE_MAP).
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function products( array $ids, string $display, string $tracking = '' ): array {
		$ids = array_values( array_unique( array_slice( $ids, 0, self::LIST_MAX ) ) );
		if ( ! $ids ) {
			return array(
				'note',
				array(
					'kind'  => 'empty',
					'value' => '',
				),
			);
		}
		if ( 1 === count( $ids ) ) {
			$out = array(
				'id'       => $ids[0],
				'template' => in_array( $display, array( 'card', 'compact' ), true ) ? $display : 'box',
			);
		} elseif ( 'table' === $display ) {
			$out = array( 'ids' => implode( ',', $ids ) );
			if ( '' !== $tracking ) {
				$out['tracking'] = $tracking;
			}
			return array( 'affilinode_compare', $out );
		} else {
			$out = array(
				'ids'      => implode( ',', $ids ),
				'template' => in_array( $display, array( 'card', 'compact' ), true ) ? $display : 'box',
			);
			if ( 'card' === $display ) {
				$out['columns'] = '3';
			}
		}
		if ( '' !== $tracking ) {
			$out['tracking'] = $tracking;
		}
		return array( 1 === count( $ids ) ? 'affilinode_product' : 'affilinode_products', $out );
	}

	/**
	 * ASIN eines ASA2-Produkts aus seinen Post-Meta (ANGENOMMEN, siehe Kopf): erster ASIN-förmiger Wert unter einem
	 * Schlüssel mit „asin“, auch in serialisierten Werten.
	 *
	 * @param array<string, mixed> $meta Meta-Schlüssel → Wert(e) (wie get_post_meta( $id )).
	 */
	public static function repo_asin( array $meta ): string {
		$asin_meta = array_filter( $meta, static fn( $key ) => str_contains( strtolower( (string) $key ), 'asin' ), ARRAY_FILTER_USE_KEY );
		return AawpMigration::table_asins( $asin_meta, 1 )[0] ?? '';
	}

	/**
	 * Kennzahlen eines Inhalts: Shortcodes je Name, ASINs (direkt im Shortcode), Sammlungen und Tracking-IDs.
	 *
	 * @return array{codes: array<string, int>, asins: string[], collections: string[], repo: string[], tags: string[]}
	 */
	public static function scan( string $content ): array {
		$codes       = array();
		$asins       = array();
		$collections = array();
		$repo        = array();
		$tags        = array();
		foreach ( self::shortcodes( $content ) as $code ) {
			$codes[ '[' . $code['tag'] . ']' ] = ( $codes[ '[' . $code['tag'] . ']' ] ?? 0 ) + 1;
			[ $action, $mapped ]               = self::map( $code['tag'], $code['atts'], $code['content'] );
			$id                                = (string) ( $mapped['id'] ?? '' );
			if ( str_starts_with( $id, 'asin:' ) ) {
				$asins[ substr( $id, 5 ) ] = true;
			} elseif ( 'collection' === $action ) {
				$collections[ $mapped['label'] ] = true;
			} elseif ( 'repo' === $action ) {
				foreach ( preg_split( '/[\s,]+/', $mapped['ids'], -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $ref ) {
					$repo[ $ref ] = true;
				}
			}
			if ( '' !== (string) ( $mapped['tracking'] ?? '' ) ) {
				$tags[ $mapped['tracking'] ] = true;
			}
		}
		return array(
			'codes'       => $codes,
			'asins'       => array_map( 'strval', array_keys( $asins ) ),
			'collections' => array_map( 'strval', array_keys( $collections ) ),
			'repo'        => array_map( 'strval', array_keys( $repo ) ),
			'tags'        => array_map( 'strval', array_keys( $tags ) ),
		);
	}
}
