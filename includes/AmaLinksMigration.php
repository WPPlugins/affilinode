<?php
/**
 * Umzug von AmaLinks Pro (amalinkspro.com): reine Umwandlungsfunktionen ohne WordPress, geprüft von
 * bin/amalinks-migration-test.php. Genutzt von AmaLinks.php (Kompatibilität), PostRewrite.php (Umschreiben) und
 * MigrationPage.php (Umzug).
 *
 * Formate (nur nachgebildet, kein Code übernommen), Stand 10/2026 (amalinkspro.com war beim Schreiben nicht
 * erreichbar, Quellen: archivierte Doku im Internet Archive, veröffentlichte Beispiele, Code von Lasso Lite, der
 * AmaLinks-Shortcodes für seinen Import liest):
 *   BELEGT:
 *     [amalinkspro type="showcase" asin="B00005OU9D" associate-id="…-20" apilink="https://www.amazon.com/dp/…?tag=…"
 *       new-window="1" nofollow="1" sc-id="4" btn-text="View on Amazon" …]Produkttitel[/amalinkspro]
 *     [amalinkspro type="cta-btn-css" asin="…" apilink="…" associate-id="…"]Buy on Amazon[/amalinkspro]
 *     [amalinkspro_autoshowcase asin="B07D528W98" sc-id="4" product-title="…" button-text="…"/] (seit 3.0)
 *     Hauptdatei amalinkspro/amalinkspro.php; Einstellungen als ACF-Optionen „amalinkspro-options_…“, Tracking-IDs je
 *     Land in amalinkspro-options_<Land>_amazon_associate_ids_<n>_associate_id. Showcases stehen nur als Shortcode im
 *     Beitrag; Vergleichstabellen speichert AmaLinks in der Datenbank.
 *   ANGENOMMEN:
 *     - weitere type-Werte text-link, image-link, cta-btn-img und Tabellen-Typen (nicht belegt; Textlinks und
 *       Bildlinks speichern die Blöcke laut Blocknamen eher als HTML-Link mit data-alp-asin – die erkennt der
 *       Umzug „Amazon-Links in Beiträgen“, weil sie direkt auf Amazon zeigen),
 *     - Shortcode und Speicherung der Vergleichstabellen (nicht belegt) → Hinweis für Redakteure,
 *     - Blocknamen amalinkspro/… bzw. cgb/block-amalinkspro (aus CSS-Klassen geschlossen): Ein Block wird nur
 *       umgeschrieben, wenn sein HTML einen [amalinkspro …]-Shortcode enthält.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AmaLinksMigration {

	public const TAGS = array( 'amalinkspro', 'amalinkspro_autoshowcase' );

	/** Textstellen für die Suche in Beiträgen (SQL LIKE). */
	public const NEEDLES = array( '[amalinkspro' );

	/** Präfix der Blöcke (ANGENOMMEN, siehe Kopf); cgb/block-amalinkspro beginnt mit „cgb/block-amalinks“. */
	public const BLOCK_PREFIX = 'amalinkspro/';
	public const BLOCK_PREFIX_MAIN = 'cgb/block-amalinkspro';

	/**
	 * Alle AmaLinks-Shortcodes mit exaktem Text: [amalinkspro …]Inhalt[/amalinkspro], selbstschließend oder ohne
	 * Inhalt, und [amalinkspro_autoshowcase …/]. Maskierte ([[…]]) bleiben außen vor.
	 *
	 * @return array<int, array{html: string, tag: string, atts: array<int|string, string>, content: string}>
	 */
	public static function shortcodes( string $content ): array {
		$out = array();
		if ( ! str_contains( $content, '[amalinkspro' ) ) {
			return $out;
		}
		if ( preg_match_all( '/(?<!\[)\[(amalinkspro_autoshowcase|amalinkspro)(?![\w-])([^\]]*?)(\/)?\](?(3)|(?:([^\[]*)\[\/\1\])?)/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$out[] = array(
					'html'    => (string) $m[0],
					'tag'     => strtolower( (string) $m[1] ),
					'atts'    => AawpMigration::parse_atts( rtrim( (string) $m[2], '/ ' ) ),
					'content' => trim( html_entity_decode( (string) ( $m[4] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Attribute eines AmaLinks-Blocks: ein Shortcode in einem Text-Attribut, sonst asin/type direkt.
	 *
	 * @param array<string, mixed> $attrs Block-Attribute.
	 * @return array{tag: string, atts: array<int|string, string>, content: string}|null
	 */
	public static function block_atts( array $attrs, string $html = '' ): ?array {
		foreach ( $attrs as $value ) {
			if ( is_string( $value ) && str_contains( $value, '[amalinkspro' ) ) {
				$codes = self::shortcodes( $value );
				if ( $codes ) {
					return $codes[0];
				}
			}
		}
		$codes = '' !== $html ? self::shortcodes( $html ) : array();
		if ( $codes ) {
			return $codes[0];
		}
		$asin = strtoupper( trim( (string) ( is_scalar( $attrs['asin'] ?? null ) ? $attrs['asin'] : '' ) ) );
		if ( MigrationRequests::is_asin( $asin ) ) {
			return array(
				'tag'     => 'amalinkspro',
				'atts'    => array(
					'asin' => $asin,
					'type' => (string) ( is_scalar( $attrs['type'] ?? null ) ? $attrs['type'] : 'showcase' ),
				),
				'content' => '',
			);
		}
		return null;
	}

	/**
	 * ASIN und Tracking-ID: asin="…" (nicht „noapi“), sonst aus apilink; Tracking-ID aus associate-id, sonst aus apilink.
	 *
	 * @param array<int|string, string> $atts Attribute.
	 * @return array{0: string, 1: string}
	 */
	public static function identity( array $atts ): array {
		$parsed = AmazonLinks::parse_url( (string) ( $atts['apilink'] ?? '' ) );
		$asin   = strtoupper( trim( (string) ( $atts['asin'] ?? '' ) ) );
		if ( ! MigrationRequests::is_asin( $asin ) ) {
			$asin = (string) ( $parsed['asin'] ?? '' );
		}
		$tag = AawpMigration::tracking_id( array( 'tracking_id' => (string) ( $atts['associate-id'] ?? $atts['associate_id'] ?? '' ) ) );
		if ( '' === $tag || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]*[A-Za-z0-9]$/', $tag ) ) {
			$tag = null !== $parsed && 'product' === $parsed['type'] ? $parsed['tag'] : '';
		}
		return array( $asin, $tag );
	}

	/**
	 * AmaLinks-Shortcode → affilinode-Ausgabe [Aktion, Attribute] (wie AawpMigration::map()).
	 *
	 *   showcase, autoshowcase, unbekannter Typ  → [affilinode_product]
	 *   cta-btn-css, cta-btn-img                  → [affilinode_button] (Text = eingeschlossener Inhalt bzw. btn-text)
	 *   text-link                                 → Textlink (eingeschlossener Text)
	 *   image-link                                → verlinktes Produktbild
	 *   …table…                                   → Hinweis
	 *
	 * @param array<int|string, mixed> $atts    Attribute.
	 * @param string                   $content Eingeschlossener Inhalt.
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function map( string $tag, array $atts, string $content = '' ): array {
		$atts             = array_change_key_case( array_map( static fn( $v ) => trim( (string) $v ), array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
		$type             = strtolower( (string) ( $atts['type'] ?? '' ) );
		[ $asin, $tag_id ] = self::identity( $atts );
		if ( str_contains( $type, 'table' ) ) {
			return array(
				'note',
				array(
					'kind'  => 'table',
					'value' => $type,
				),
			);
		}
		if ( '' === $asin ) {
			return array(
				'note',
				array(
					'kind'  => 'asin',
					'value' => (string) ( $atts['asin'] ?? '' ),
				),
			);
		}
		$id    = 'asin:' . $asin;
		$label = '' !== $content ? $content : (string) ( $atts['btn-text'] ?? $atts['button-text'] ?? '' );
		$out   = match ( true ) {
			str_starts_with( $type, 'cta-btn' ) => array(
				'affilinode_button',
				array( 'id' => $id ) + ( '' !== $label ? array( 'label' => $label ) : array() ),
			),
			'text-link' === $type => array(
				'field',
				array(
					'id'    => $id,
					'field' => 'link',
					'text'  => $content,
				),
			),
			'image-link' === $type => array(
				'field',
				array(
					'id'    => $id,
					'field' => 'thumb',
					'text'  => '',
				),
			),
			default => array(
				'affilinode_product',
				array(
					'id'       => $id,
					'template' => 'box',
				),
			),
		};
		if ( '' !== $tag_id && 'amalinkspro_autoshowcase' !== $tag ) {
			// Auto-Showcases nutzen laut Doku immer die Standard-Tracking-ID – dort bleibt es bei der der Website
			$out[1]['tracking'] = $tag_id;
		}
		return $out;
	}

	/**
	 * Kennzahlen eines Inhalts: Shortcodes je Typ, ASINs und Tracking-IDs.
	 *
	 * @return array{codes: array<string, int>, asins: string[], tags: string[]}
	 */
	public static function scan( string $content ): array {
		$codes = array();
		$asins = array();
		$tags  = array();
		foreach ( self::shortcodes( $content ) as $code ) {
			$key           = 'amalinkspro_autoshowcase' === $code['tag'] ? 'autoshowcase' : ( '' !== (string) ( $code['atts']['type'] ?? '' ) ? strtolower( (string) $code['atts']['type'] ) : '?' );
			$codes[ $key ] = ( $codes[ $key ] ?? 0 ) + 1;
			[ $asin, $tag ] = self::identity( $code['atts'] );
			if ( '' !== $asin ) {
				$asins[ $asin ] = true;
			}
			if ( '' !== $tag ) {
				$tags[ $tag ] = true;
			}
		}
		return array(
			'codes' => $codes,
			'asins' => array_map( 'strval', array_keys( $asins ) ),
			'tags'  => array_map( 'strval', array_keys( $tags ) ),
		);
	}

	/**
	 * Standard-Tracking-IDs aus den AmaLinks-Optionen (Name → Wert, nur …associate_id-Schlüssel), erste zuerst.
	 *
	 * @param array<string, mixed> $options Optionsname → Wert.
	 * @return string[]
	 */
	public static function default_tags( array $options ): array {
		$out = array();
		ksort( $options );
		foreach ( $options as $name => $value ) {
			if ( is_string( $value ) && preg_match( '/^amalinkspro-options_.*associate_id$/', (string) $name ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,62}[A-Za-z0-9]$/', trim( $value ) ) ) {
				$out[ strtolower( trim( $value ) ) ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}
}
