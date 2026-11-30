<?php
/**
 * Migration vom Affiliate Toolkit: Vorschau auf die Beiträge. Zählt die Shortcodes ([atkp_product], [atkp_list],
 * [atkp ids]) und Blöcke (atkp/product, atkp/list) eines Inhalts und ordnet jede Verwendung ein (Atkp::report()):
 * übernommen, nur Gestaltung ohne Entsprechung (ignored), Funktion ohne Entsprechung (lost), unbekannte Vorlage, nicht
 * abbildbares Feld. Reine Funktionen ohne WordPress-Aufrufe (bin/atkp-usage-test.php); das Lesen der Beiträge liegt in
 * AtkpAnalysis.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AtkpUsage {

	/** Höchstens so viele verschiedene Namen (Vorlagen, Felder) je Zähler, damit die Antwort klein bleibt. */
	public const MAX_NAMES = 30;

	/**
	 * Leere Summe.
	 *
	 * @return array{shortcodes: array<string, int>, blocks: array<string, int>, ignored: array<string, int>, lost: array<string, int>, templates: array<string, int>, fields: array<string, int>, posts: int, postsWithLost: int}
	 */
	public static function blank(): array {
		return array(
			'posts'         => 0,
			'postsWithLost' => 0,
			'shortcodes'    => array(
				'atkp_product' => 0,
				'atkp_list'    => 0,
				'atkp'         => 0,
			),
			'blocks'        => array(
				'atkp/product' => 0,
				'atkp/list'    => 0,
			),
			'ignored'       => array(),
			'lost'          => array(),
			'templates'     => array(),
			'fields'        => array(),
		);
	}

	/**
	 * Verwendungen im Inhalt eines Beitrags zur Summe addieren.
	 *
	 * @param array<string, mixed> $total   Bisherige Summe (blank()).
	 * @param string               $content Inhalt des Beitrags.
	 * @return array<string, mixed>
	 */
	public static function add( array $total, string $content ): array {
		$uses = self::uses( $content );
		if ( ! $uses ) {
			return $total;
		}
		++$total['posts'];
		$lost = false;
		foreach ( $uses as [ $tag, $atts ] ) {
			$is_block = isset( Atkp::BLOCKS[ $tag ] );
			if ( $is_block ) {
				++$total['blocks'][ $tag ];
				[ $tag, $atts ] = Atkp::block_atts( $tag, $atts );
			} else {
				++$total['shortcodes'][ $tag ];
			}
			$report = Atkp::report( $tag, $atts );
			foreach ( array( 'ignored', 'lost', 'templates', 'fields' ) as $group ) {
				foreach ( $report[ $group ] as $name ) {
					$total[ $group ][ $name ] = ( $total[ $group ][ $name ] ?? 0 ) + 1;
				}
			}
			$lost = $lost || $report['lost'] || $report['fields'];
		}
		if ( $lost ) {
			++$total['postsWithLost'];
		}
		// Namen begrenzen: die häufigsten bleiben
		foreach ( array( 'templates', 'fields' ) as $group ) {
			if ( count( $total[ $group ] ) > self::MAX_NAMES ) {
				arsort( $total[ $group ] );
				$total[ $group ] = array_slice( $total[ $group ], 0, self::MAX_NAMES, true );
			}
		}
		return $total;
	}

	/**
	 * Shortcodes und Blöcke des Affiliate Toolkit in einem Inhalt: [Tag bzw. Blockname, Attribute].
	 *
	 * @return array<int, array{0: string, 1: array<int|string, mixed>}>
	 */
	public static function uses( string $content ): array {
		$out = array();
		if ( str_contains( $content, '[atkp' ) && preg_match_all( '/(?<!\[)\[(atkp_product|atkp_list|atkp)(\s[^\]]*)?\]/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$out[] = array( strtolower( $m[1] ), AawpMigration::parse_atts( rtrim( (string) ( $m[2] ?? '' ), '/ ' ) ) );
			}
		}
		if ( str_contains( $content, 'wp:atkp/' ) && preg_match_all( '/<!--\s*wp:(atkp\/(?:product|list))(?:\s+(\{.*?\}))?\s*\/?-->/s', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$attrs = isset( $m[2] ) && '' !== $m[2] ? json_decode( $m[2], true ) : array();
				$out[] = array( $m[1], is_array( $attrs ) ? $attrs : array() );
			}
		}
		return $out;
	}

	/**
	 * Summe für die Anzeige: nur Zahlen und Namen (keine Inhalte der Beiträge).
	 *
	 * @param array<string, mixed> $total Summe (blank()).
	 * @return array<string, mixed>
	 */
	public static function summary( array $total ): array {
		arsort( $total['ignored'] );
		arsort( $total['lost'] );
		arsort( $total['templates'] );
		arsort( $total['fields'] );
		return $total;
	}
}
