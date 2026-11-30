<?php
/**
 * Alternativen zu einem Produkt – [affilinode_alternatives id="…" kinds="cheaper,better,successor"] (#108).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/alternatives-test.php): Attribute lesen,
 * die Anfrage an GET /v1/products/:id/alternatives bauen und das Etikett je Karte wählen. Die Darstellung steht in
 * Boxes\AlternativesBox::render() und templates/alternatives.php.
 *
 * Amazon-Regeln: Die API nennt nie Preise oder Ersparnisse in den Begründungen; „günstiger“ steht nur im Etikett.
 * Stammt ein beteiligter Bestpreis von Amazon (amazonPrice) und hat die Website keine schriftliche Ausnahme
 * (Policy::amazon_restricted()), zeigt die Karte statt „Günstigere Alternative“ nur „Alternative“ – keine
 * Preisvergleichsaussage zu Amazon-Preisen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Alternatives {

	/** Arten in der Reihenfolge des Standards (ALTERNATIVE_KINDS in @ac/shared). */
	public const KINDS = array( 'cheaper', 'better', 'successor' );

	/** Treffer je Art (PRODUCT_ALTERNATIVES.limit). */
	public const LIMIT = array(
		'default' => 1,
		'max'     => 6,
	);

	/**
	 * Arten aus dem Attribut kinds: bekannte, ohne Doppelte, in der angegebenen Reihenfolge; leer bzw. nur
	 * Unbekanntes = alle.
	 *
	 * @return string[]
	 */
	public static function kinds( string $raw ): array {
		$out = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $kind ) {
			$kind = trim( $kind );
			if ( in_array( $kind, self::KINDS, true ) && ! in_array( $kind, $out, true ) ) {
				$out[] = $kind;
			}
		}
		return $out ? $out : self::KINDS;
	}

	/** Treffer je Art aus dem Attribut limit (1–6, sonst Standard). */
	public static function limit( string $raw ): int {
		$n = (int) trim( $raw );
		return $n >= 1 ? min( self::LIMIT['max'], $n ) : self::LIMIT['default'];
	}

	/**
	 * Anfrage an GET /v1/products/:id/alternatives: kinds, limit und scope=site (nur Produkte dieser Website).
	 *
	 * @param string[] $kinds kinds().
	 * @return array<string, string>
	 */
	public static function query( array $kinds, int $limit, string $scope ): array {
		$query = array(
			'kinds' => implode( ',', $kinds ),
			'limit' => (string) $limit,
		);
		if ( 'site' === $scope ) {
			$query['scope'] = 'site';
		}
		return $query;
	}

	/**
	 * Etikett einer Karte. Übersetzt im Plugin (Sprache der Website); unbekannte Arten behalten das Etikett der API.
	 * Bei „günstiger“ mit Amazon-Bestpreis und Amazon-Einschränkung ($restricted) das neutrale „Alternative“.
	 *
	 * @param array $item Treffer der API (kind, label, neutralLabel, amazonPrice).
	 */
	public static function label( array $item, bool $restricted ): string {
		$kind = (string) ( $item['kind'] ?? '' );
		if ( 'cheaper' === $kind && $restricted && ! empty( $item['amazonPrice'] ) ) {
			return __( 'Alternative', 'affilinode' );
		}
		return match ( $kind ) {
			'cheaper'   => __( 'Cheaper alternative', 'affilinode' ),
			'better'    => __( 'Better equipped', 'affilinode' ),
			'successor' => __( 'Successor', 'affilinode' ),
			default     => (string) ( $item['label'] ?? '' ),
		};
	}

	/**
	 * Überschrift: eigener Text, sonst „Alternativen zu …“ mit dem Titel des Produkts (bzw. „Alternativen“).
	 */
	public static function heading( string $custom, string $product_title ): string {
		$custom = trim( $custom );
		if ( '' !== $custom && '0' !== $custom && '1' !== $custom ) {
			return $custom;
		}
		/* translators: %s: product title */
		return '' !== trim( $product_title ) ? sprintf( __( 'Alternatives to %s', 'affilinode' ), $product_title ) : __( 'Alternatives', 'affilinode' );
	}

	/** Alternativen unter der Produktbox? Attribut alternatives (1/0) vor der Einstellung. */
	public static function in_box( string $attr, bool $setting ): bool {
		$attr = strtolower( trim( $attr ) );
		if ( in_array( $attr, array( '1', 'true', 'yes', 'ja' ), true ) ) {
			return true;
		}
		if ( in_array( $attr, array( '0', 'false', 'no', 'nein' ), true ) ) {
			return false;
		}
		return $setting;
	}
}
