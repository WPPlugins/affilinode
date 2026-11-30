<?php
/**
 * Umzug von Lasso (lasso.io, Pro) und Lasso Lite (wordpress.org „Simple URLs“): reine Umwandlungsfunktionen ohne
 * WordPress, geprüft von bin/lasso-migration-test.php. Genutzt von Lasso.php (Kompatibilität), PostRewrite.php
 * (Umschreiben) und MigrationPage.php (Umzug).
 *
 * Formate (nur nachgebildet, kein Code übernommen), Stand 10/2026:
 *   BELEGT – Doku support.getlasso.co („Using the shortcode reference guide to customize displays“) und Code von
 *   Lasso Lite (simple-urls, Version 159), der die Daten von Lasso Pro für den Import liest:
 *     [lasso ref="slug" id="49834" link_id="…"]            Einzelbox (ohne type); id = Post-ID des Links
 *     [lasso type="button|image" ref="…" id="…"]           Button bzw. Bild
 *     [lasso type="grid|list|gallery" category="slug"]     Gruppe („Groups“)
 *     [lasso type="table" id="19"]                         Vergleichstabelle (id = Tabellen-ID)
 *     rel="…" statt ref="…" kommt ebenfalls vor; Anpassungen u. a. title, primary_text, columns, limit.
 *     Block „affiliate-plugin/lasso“ (Lite): Attribut short_code mit dem ganzen Shortcode, gespeichert wird
 *     <div …>[lasso …]</div> – der Shortcode steht also auch im Beitragstext.
 *     Links: Post-Type lasso-urls (Pro) bzw. surl (Lite); Ziel-URL in {prefix}lasso_url_details.redirect_url (Pro,
 *     Schlüssel lasso_id = Post-ID) bzw. Meta _surl_redirect und {prefix}lasso_lite_url_details (Lite, mit
 *     product_id/product_type = 'amazon'); Meta amazon_product_id; Button-Text buy_btn_text bzw. _buy_btn_text;
 *     eigenes Bild lasso_custom_thumbnail bzw. _lasso_lite_custom_thumbnail. Gruppen: Taxonomie lasso-cat (Pro) bzw.
 *     lasso-lite-cat (Lite). Lasso Pro setzt in Beitragslinks data-lasso-id="<Post-ID>".
 *   ANGENOMMEN:
 *     - category="…" ist der Slug eines Begriffs der Gruppen-Taxonomie.
 *     - Pro hat in lasso_url_details ebenfalls product_id/product_type; sonst gilt die ASIN aus der Ziel-URL.
 *     - Lasso Pro nutzt denselben Blocknamen wie Lite.
 *     - Darstellung: Einzelbox → Box, grid/gallery → Karten (columns, Standard 3), list → Liste untereinander.
 *     - Vergleichstabellen (type="table"): Speicherung nicht dokumentiert → Hinweis für Redakteure.
 *
 * Grundsatz: Zeigt ein Lasso-Link auf Amazon (ASIN bekannt), zeigt affilinode das Produkt; die Tracking-ID aus dem
 * Lasso-Link bleibt als tracking="…" erhalten (nichts wird still umgestellt). Zeigt er auf einen anderen Shop, ist
 * er ein fremder Affiliate-Link des Nutzers: Er bleibt ein Link mit genau diesem Ziel (Aktion „link“), affilinode
 * hängt nichts an und ersetzt nichts.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class LassoMigration {

	public const TAG = 'lasso';

	/** Textstellen für die Suche in Beiträgen (SQL LIKE). */
	public const NEEDLES = array( '[lasso ', '<!-- wp:affiliate-plugin/lasso', 'data-lasso-id' );

	/** Blockname (Lite, BELEGT; Pro ANGENOMMEN). */
	public const BLOCK_PREFIX = 'affiliate-plugin/lasso';

	/** Post-Types der Links: Pro, Lite. */
	public const POST_TYPES = array( 'lasso-urls', 'surl' );

	/** Gruppen-Taxonomien: Pro, Lite. */
	public const TAXONOMIES = array( 'lasso-cat', 'lasso-lite-cat' );

	/** Arten (type=…); '' = Einzelbox. */
	public const TYPES = array( '', 'button', 'image', 'grid', 'list', 'gallery', 'table' );

	/** Höchstens so viele Produkte aus einer Gruppe. */
	public const GROUP_MAX = 20;

	/**
	 * Alle [lasso …]-Shortcodes eines Inhalts mit exaktem Text. [[lasso …]] (maskiert) bleibt außen vor.
	 *
	 * @return array<int, array{html: string, atts: array<int|string, string>}>
	 */
	public static function shortcodes( string $content ): array {
		$out = array();
		if ( ! str_contains( $content, '[lasso' ) ) {
			return $out;
		}
		if ( preg_match_all( '/(?<!\[)\[lasso(\s[^\]]*)?\]/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$out[] = array(
					'html' => (string) $m[0],
					'atts' => AawpMigration::parse_atts( rtrim( (string) ( $m[1] ?? '' ), '/ ' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Attribute eines Lasso-Blocks: der gespeicherte Shortcode (short_code), sonst id/type/category direkt.
	 *
	 * @param array<string, mixed> $attrs Block-Attribute.
	 * @return array<int|string, string>
	 */
	public static function block_atts( array $attrs ): array {
		$code = (string) ( is_scalar( $attrs['short_code'] ?? null ) ? $attrs['short_code'] : '' );
		if ( str_contains( $code, '[lasso' ) ) {
			$codes = self::shortcodes( $code );
			if ( $codes ) {
				return $codes[0]['atts'];
			}
		}
		$out = array();
		foreach ( array( 'id', 'type', 'category', 'ref', 'title', 'primary_text', 'columns', 'limit' ) as $key ) {
			if ( isset( $attrs[ $key ] ) && is_scalar( $attrs[ $key ] ) && '' !== trim( (string) $attrs[ $key ] ) ) {
				$out[ $key ] = trim( (string) $attrs[ $key ] );
			}
		}
		return isset( $out['id'] ) || isset( $out['category'] ) ? $out : array();
	}

	/** Art eines Shortcodes ('' = Einzelbox; Unbekanntes ebenfalls). */
	public static function type( array $atts ): string {
		$type = strtolower( trim( (string) ( $atts['type'] ?? '' ) ) );
		return in_array( $type, self::TYPES, true ) ? $type : '';
	}

	/**
	 * Lasso-Link aus Rohdaten vereinheitlichen.
	 *
	 * @param array<string, mixed> $raw id, title, url (Ziel), product_id + product_type (url_details), amazon_product_id
	 *                                  (Meta), image (eigenes Bild), button (Button-Text).
	 * @return array{id: int, title: string, url: string, asin: string, tag: string, image: string, button: string}
	 */
	public static function record( array $raw ): array {
		$url    = trim( (string) ( $raw['url'] ?? '' ) );
		$parsed = '' !== $url ? AmazonLinks::parse_url( $url ) : null;
		$asin   = '';
		foreach ( array( 'amazon' === strtolower( (string) ( $raw['product_type'] ?? '' ) ) ? (string) ( $raw['product_id'] ?? '' ) : '', (string) ( $raw['amazon_product_id'] ?? '' ), (string) ( $parsed['asin'] ?? '' ) ) as $candidate ) {
			$candidate = strtoupper( trim( $candidate ) );
			if ( MigrationRequests::is_asin( $candidate ) ) {
				$asin = $candidate;
				break;
			}
		}
		$image = trim( (string) ( $raw['image'] ?? '' ) );
		return array(
			'id'     => (int) ( $raw['id'] ?? 0 ),
			'title'  => trim( (string) ( $raw['title'] ?? '' ) ),
			'url'    => $url,
			'asin'   => $asin,
			'tag'    => null !== $parsed && 'product' === $parsed['type'] ? $parsed['tag'] : '',
			'image'  => preg_match( '#^https?://#i', $image ) ? $image : '',
			'button' => trim( (string) ( $raw['button'] ?? '' ) ),
		);
	}

	/**
	 * Lasso-Shortcode → affilinode-Ausgabe.
	 *
	 * @param array<int|string, mixed>                       $atts   Attribute.
	 * @param array<string, mixed>|null                      $record Link zu id (record()), null = unbekannt.
	 * @param array<int, array<string, mixed>>               $group  Links der Gruppe (category), in Reihenfolge.
	 * @return array{0: string, 1: array<string, string>} [Aktion, Attribute]: affilinode_product, affilinode_products,
	 *         affilinode_button, field, link (fremder Link: url, text, image) oder note (kind, value).
	 */
	public static function map( array $atts, ?array $record = null, array $group = array() ): array {
		$atts = array_change_key_case( array_map( static fn( $v ) => trim( (string) $v ), array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
		$type = self::type( $atts );

		if ( in_array( $type, array( 'grid', 'list', 'gallery' ), true ) || ( '' !== ( $atts['category'] ?? '' ) && '' === ( $atts['id'] ?? '' ) ) ) {
			$ids  = array();
			$tags = array();
			foreach ( $group as $item ) {
				if ( '' !== (string) ( $item['asin'] ?? '' ) ) {
					$ids[ 'asin:' . $item['asin'] ] = true;
					$tags[ (string) ( $item['tag'] ?? '' ) ] = true;
				}
			}
			$limit = (int) ( $atts['limit'] ?? 0 );
			$ids   = array_slice( array_keys( $ids ), 0, $limit > 0 ? min( self::GROUP_MAX, $limit ) : self::GROUP_MAX );
			if ( ! $ids ) {
				return array(
					'note',
					array(
						'kind'  => 'group',
						'value' => (string) ( $atts['category'] ?? '' ),
					),
				);
			}
			$out = array(
				'ids'      => implode( ',', $ids ),
				'template' => 'list' === $type ? 'box' : 'card',
			);
			if ( 'list' !== $type ) {
				$out['columns'] = (string) max( 2, min( 4, (int) ( $atts['columns'] ?? 0 ) ?: 3 ) );
			}
			// Eine gemeinsame Tracking-ID der Gruppe bleibt erhalten; verschiedene → die der Website
			unset( $tags[''] );
			if ( 1 === count( $tags ) ) {
				$out['tracking'] = (string) array_key_first( $tags );
			}
			return array( 'affilinode_products', $out );
		}

		if ( 'table' === $type ) {
			return array(
				'note',
				array(
					'kind'  => 'table',
					'value' => (string) ( $atts['id'] ?? '' ),
				),
			);
		}

		if ( null === $record || ( '' === (string) ( $record['asin'] ?? '' ) && '' === (string) ( $record['url'] ?? '' ) ) ) {
			return array(
				'note',
				array(
					'kind'  => 'link',
					'value' => (string) ( $atts['id'] ?? $atts['ref'] ?? $atts['rel'] ?? '' ),
				),
			);
		}

		$title  = '' !== ( $atts['title'] ?? '' ) && 'hide' !== strtolower( $atts['title'] ) ? $atts['title'] : '';
		$button = '' !== ( $atts['primary_text'] ?? '' ) ? $atts['primary_text'] : (string) ( $record['button'] ?? '' );

		// Fremder Shop: derselbe Link, unverändert
		if ( '' === (string) ( $record['asin'] ?? '' ) ) {
			return array(
				'link',
				array(
					'url'   => (string) $record['url'],
					'text'  => 'button' === $type && '' !== $button ? $button : ( '' !== $title ? $title : (string) ( $record['title'] ?? '' ) ),
					'image' => 'image' === $type ? (string) ( $record['image'] ?? '' ) : '',
				),
			);
		}

		$id  = 'asin:' . $record['asin'];
		$out = match ( $type ) {
			'button' => array( 'affilinode_button', array( 'id' => $id ) + ( '' !== $button ? array( 'label' => $button ) : array() ) ),
			'image'  => array(
				'field',
				array(
					'id'    => $id,
					'field' => 'thumb',
					'text'  => '',
				),
			),
			default  => array(
				'affilinode_product',
				array(
					'id'       => $id,
					'template' => 'box',
				) + ( '' !== $title ? array( 'title' => $title ) : array() ),
			),
		};
		$tag = (string) ( $record['tag'] ?? '' );
		if ( '' !== $tag ) {
			$out[1]['tracking'] = $tag;
		}
		return $out;
	}

	/**
	 * Links mit data-lasso-id im Beitragstext (Lasso Pro markiert so seine Links).
	 *
	 * @return array<int, array{html: string, id: int, href: string, text: string}>
	 */
	public static function anchors( string $content ): array {
		$out = array();
		if ( ! str_contains( $content, 'data-lasso-id' ) ) {
			return $out;
		}
		if ( preg_match_all( '#<a\b([^>]*?\bdata-lasso-id\s*=\s*(["\'])(\d+)\2[^>]*)>(.*?)</a>#is', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$href  = preg_match( '#\bhref\s*=\s*(["\'])([^"\']*)\1#i', (string) $m[1], $h ) ? html_entity_decode( $h[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				$out[] = array(
					'html' => (string) $m[0],
					'id'   => (int) $m[3],
					'href' => $href,
					'text' => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( (string) $m[4] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure function.
				);
			}
		}
		return $out;
	}

	/**
	 * Link im Text (data-lasso-id) → Ersatz: Amazon → Textlink, fremder Shop → derselbe Link direkt aufs Ziel
	 * (die Lasso-Adresse der Website leitet ohne Lasso nicht mehr weiter).
	 *
	 * @param array{text: string}       $anchor anchors().
	 * @param array<string, mixed>|null $record record().
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function map_anchor( array $anchor, ?array $record ): array {
		if ( null === $record ) {
			return array(
				'note',
				array(
					'kind'  => 'link',
					'value' => '',
				),
			);
		}
		if ( '' !== (string) ( $record['asin'] ?? '' ) ) {
			$out = array(
				'id'    => 'asin:' . $record['asin'],
				'field' => 'link',
				'text'  => (string) $anchor['text'],
			);
			if ( '' !== (string) ( $record['tag'] ?? '' ) ) {
				$out['tracking'] = (string) $record['tag'];
			}
			return array( 'field', $out );
		}
		return array(
			'link',
			array(
				'url'  => (string) ( $record['url'] ?? '' ),
				'text' => '' !== (string) $anchor['text'] ? (string) $anchor['text'] : (string) ( $record['title'] ?? '' ),
			),
		);
	}

	/**
	 * Kennzahlen eines Inhalts: Shortcodes je Art, Blöcke, Links im Text, verwendete Link-IDs und Gruppen.
	 *
	 * @return array{codes: array<string, int>, ids: int[], groups: string[]}
	 */
	public static function scan( string $content ): array {
		$codes  = array();
		$ids    = array();
		$groups = array();
		$sets   = array();
		$blocks = MigrationRewrite::blocks( $content, self::BLOCK_PREFIX );
		// Im Block steht der Shortcode noch einmal im HTML – je Block nur einmal zählen
		$rest = $content;
		foreach ( $blocks as $block ) {
			$codes['block'] = ( $codes['block'] ?? 0 ) + 1;
			$atts           = self::block_atts( $block['attrs'] );
			if ( $atts ) {
				$sets[] = $atts;
			}
			$rest = str_replace( $block['html'], '', $rest );
		}
		foreach ( self::shortcodes( $rest ) as $code ) {
			$sets[] = $code['atts'];
		}
		foreach ( $sets as $atts ) {
			$atts = array_change_key_case( array_filter( $atts, 'is_scalar' ), CASE_LOWER );
			$type = self::type( $atts );
			$key  = '[lasso' . ( '' !== $type ? ' type=' . $type : '' ) . ']';
			$codes[ $key ] = ( $codes[ $key ] ?? 0 ) + 1;
			if ( ctype_digit( (string) ( $atts['id'] ?? '' ) ) && 'table' !== $type ) {
				$ids[ (int) $atts['id'] ] = true;
			}
			if ( '' !== trim( (string) ( $atts['category'] ?? '' ) ) ) {
				$groups[ trim( (string) $atts['category'] ) ] = true;
			}
		}
		foreach ( self::anchors( $content ) as $anchor ) {
			$codes['data-lasso-id'] = ( $codes['data-lasso-id'] ?? 0 ) + 1;
			$ids[ $anchor['id'] ]   = true;
		}
		return array(
			'codes'  => $codes,
			'ids'    => array_keys( $ids ),
			'groups' => array_map( 'strval', array_keys( $groups ) ),
		);
	}
}
