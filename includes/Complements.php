<?php
/**
 * „Dazu passt auch“ – [affilinode_complements id="…"] (Issue #231).
 *
 * Andere Geräte, die man zu einem Produkt oft zusätzlich kauft (gleiche Marke oder gleiches System, andere Produktart –
 * weder Zubehör noch Alternative, z. B. ein Türsensor zum Wassersensor). Gezeigt werden nur Paare, die in affilinode als
 * „Passt dazu“ bestätigt sind; Vorschläge und Abgelehntes liefert die API nie.
 *
 * Reine Helfer (testbar in bin/complements-test.php): Attribute lesen und die Anfrage an GET /v1/products/:id/complements
 * bauen. Die Darstellung steht in Boxes\ComplementsBox::render() und templates/complements.php.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Complements {

	/** Anzahl Produkte (PRODUCT_COMPLEMENTS.limit in @ac/shared). */
	public const LIMIT = array(
		'default' => 4,
		'max'     => 6,
	);

	/** Anzahl aus dem Attribut limit (1–6, sonst Standard). */
	public static function limit( string $raw ): int {
		$n = (int) trim( $raw );
		return $n >= 1 ? min( self::LIMIT['max'], $n ) : self::LIMIT['default'];
	}

	/**
	 * Anfrage an GET /v1/products/:id/complements: limit und scope=site (nur Produkte dieser Website).
	 *
	 * @return array<string, string>
	 */
	public static function query( int $limit, string $scope ): array {
		$query = array( 'limit' => (string) $limit );
		if ( 'site' === $scope ) {
			$query['scope'] = 'site';
		}
		return $query;
	}

	/** Überschrift: eigener Text, sonst „Dazu passt auch“. */
	public static function heading( string $custom ): string {
		$custom = trim( $custom );
		if ( '' !== $custom && '0' !== $custom && '1' !== $custom ) {
			return $custom;
		}
		return __( 'Also goes well with', 'affilinode' );
	}
}
