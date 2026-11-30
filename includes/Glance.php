<?php
/**
 * „Auf einen Blick“ – [affilinode_glance id="…" count="6"] (#110).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/glance-test.php): Attribute lesen, die
 * Anfrage an GET /v1/products/:id/highlights bauen, die Antwort in Kacheln für templates/glance.php übersetzen
 * (Symbol je Feldgruppe, Wert, Stufen 1–5 für das Perzentil, Text-Alternative) und die Symbole zeichnen.
 *
 * Die API ordnet jeden Kernwert gegenüber den zentralen Werten derselben Produktart ein („besser als 80 % der
 * Smartphones“); Felder ohne Richtung (Displaygröße, Betriebssystem) und Felder mit zu kleiner Stichprobe zeigt die
 * Box nur an. Ohne Affiliate-Links – außer dem optionalen Button zum besten Angebot (button="1").
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Glance {

	/** Anzahl der Kernwerte (PRODUCT_GLANCE.count in @ac/shared). */
	public const COUNT = array(
		'default' => 6,
		'min'     => 1,
		'max'     => 12,
	);

	/** Höchstens so viele Felder im Attribut fields (PRODUCT_GLANCE.fields). */
	public const FIELDS_MAX = 12;

	/** Stufen der Einordnung (tier 1–5). */
	public const TIERS = 5;

	/** Symbole wie GLANCE_ICONS in @ac/shared: 20 × 20, Linien in currentColor. */
	private const ICONS = array(
		'display'  => '<rect x="2.5" y="3.5" width="15" height="10" rx="1.5"/><path d="M7 17h6M10 13.5V17"/>',
		'chip'     => '<rect x="5" y="5" width="10" height="10" rx="1.5"/><path d="M8 2.5V5M12 2.5V5M8 15v2.5M12 15v2.5M2.5 8H5M2.5 12H5M15 8h2.5M15 12h2.5"/>',
		'storage'  => '<rect x="3" y="3.5" width="14" height="5.5" rx="1.5"/><rect x="3" y="11" width="14" height="5.5" rx="1.5"/><path d="M13.5 6.25h.5M13.5 13.75h.5"/>',
		'camera'   => '<path d="M2.5 7h3.2l1.6-2.2h5.4L14.3 7h3.2v9h-15z"/><circle cx="10" cy="11.4" r="2.9"/>',
		'battery'  => '<rect x="2" y="6" width="13.5" height="8" rx="1.5"/><path d="M17.8 8.8v2.4"/><path d="M4.6 8.6v2.8M7.2 8.6v2.8M9.8 8.6v2.8"/>',
		'power'    => '<path d="M11.2 2L4.5 11.2h5L8.8 18l6.7-9.2h-5z"/>',
		'wireless' => '<path d="M2.8 8.2a10.2 10.2 0 0 1 14.4 0M5.4 11a6.4 6.4 0 0 1 9.2 0M8 13.8a2.8 2.8 0 0 1 4 0"/><circle cx="10" cy="16.4" r=".6"/>',
		'sound'    => '<path d="M2.8 7.8h3l4-3.3v11l-4-3.3h-3z"/><path d="M13 7.5a3.6 3.6 0 0 1 0 5M15.4 5.2a7 7 0 0 1 0 9.6"/>',
		'size'     => '<path d="M3 7.5V3h4.5M12.5 3H17v4.5M17 12.5V17h-4.5M7.5 17H3v-4.5"/>',
		'shield'   => '<path d="M10 2.3l6.2 2.5v4.6c0 4-2.7 6.7-6.2 8.3-3.5-1.6-6.2-4.3-6.2-8.3V4.8z"/>',
		'climate'  => '<path d="M8.4 11.6V4.1a1.6 1.6 0 0 1 3.2 0v7.5a3.2 3.2 0 1 1-3.2 0z"/><path d="M10 9v4.2"/>',
		'light'    => '<path d="M7.4 14.2h5.2M8.2 17h3.6M10 2.5a5 5 0 0 0-2.8 9.1v2.6h5.6v-2.6A5 5 0 0 0 10 2.5z"/>',
		'spec'     => '<path d="M4 5.5h12M4 10h12M4 14.5h8"/>',
	);

	/** Anzahl der Kernwerte aus dem Attribut count (1–12, sonst Standard). */
	public static function count( string $raw ): int {
		$n = (int) trim( $raw );
		return $n >= self::COUNT['min'] ? min( self::COUNT['max'], $n ) : self::COUNT['default'];
	}

	/**
	 * Gewünschte Felder aus dem Attribut fields: Feld-Keys mit Komma, ohne Doppelte, in der angegebenen Reihenfolge.
	 *
	 * @return string[]
	 */
	public static function fields( string $raw ): array {
		$out = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $key ) {
			$key = trim( $key );
			if ( preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return array_slice( $out, 0, self::FIELDS_MAX );
	}

	/**
	 * Anfrage an GET /v1/products/:id/highlights: count und ggf. fields.
	 *
	 * @param string[] $fields fields().
	 * @return array<string, string>
	 */
	public static function query( int $count, array $fields ): array {
		$query = array( 'count' => (string) $count );
		if ( $fields ) {
			$query['fields'] = implode( ',', $fields );
		}
		return $query;
	}

	/** Überschrift: eigener Text, sonst „Auf einen Blick“. */
	public static function heading( string $custom ): string {
		$custom = trim( $custom );
		return '' !== $custom && '0' !== $custom && '1' !== $custom ? $custom : __( 'At a glance', 'affilinode' );
	}

	/** „Auf einen Blick“ in der Produktbox? Attribut glance (1/0) vor der Einstellung. */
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

	/**
	 * Kacheln aus der Antwort der API: nur Einträge mit Bezeichnung und Wert; Einordnung nur mit gültiger Stufe.
	 *
	 * @param array $data productGlanceResponse.
	 * @return array<int, array{key: string, label: string, value: string, icon: string, rating: ?array, sr: string}>
	 */
	public static function tiles( array $data ): array {
		$plural = trim( (string) ( $data['productType']['labelPlural'] ?? '' ) );
		$tiles  = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$label = trim( (string) ( $item['label'] ?? '' ) );
			$value = trim( (string) ( $item['value'] ?? '' ) );
			if ( '' === $label || '' === $value ) {
				continue;
			}
			$icon   = (string) ( $item['icon'] ?? '' );
			$rating = null;
			$raw    = $item['rating'] ?? null;
			if ( is_array( $raw ) && (int) ( $raw['tier'] ?? 0 ) >= 1 && '' !== trim( (string) ( $raw['summary'] ?? '' ) ) ) {
				$rating = array(
					'tier'       => min( self::TIERS, (int) $raw['tier'] ),
					'percentile' => max( 0, min( 100, (int) ( $raw['percentile'] ?? 0 ) ) ),
					'summary'    => trim( (string) $raw['summary'] ),
					'sample'     => max( 0, (int) ( $item['sample'] ?? 0 ) ),
				);
			}
			$tiles[] = array(
				'key'    => (string) ( $item['key'] ?? '' ),
				'label'  => $label,
				'value'  => $value,
				'icon'   => isset( self::ICONS[ $icon ] ) ? $icon : 'spec',
				'rating' => $rating,
				'sr'     => self::sr_text( $label, $value, $rating, $plural ),
			);
		}
		return $tiles;
	}

	/**
	 * Text-Alternative einer Kachel für Screenreader: Wert, Einordnung und Stufe in einem Satz
	 * („Akkukapazität: 5.000 mAh – besser als 80 % der Smartphones (Stufe 5 von 5, verglichen mit 30 Produkten)“).
	 *
	 * @param array|null $rating Einordnung aus tiles().
	 */
	public static function sr_text( string $label, string $value, ?array $rating, string $plural = '' ): string {
		$text = $label . ': ' . $value;
		if ( null === $rating ) {
			return $text;
		}
		/* translators: 1: level (1–5), 2: number of levels, 3: number of compared products */
		$level = sprintf( _n( 'level %1$d of %2$d, compared with %3$d product', 'level %1$d of %2$d, compared with %3$d products', (int) $rating['sample'], 'affilinode' ), (int) $rating['tier'], self::TIERS, (int) $rating['sample'] );
		return $text . ' – ' . $rating['summary'] . ' (' . $level . ')';
	}

	/** Symbol einer Feldgruppe als dekoratives Inline-SVG (aria-hidden). */
	public static function icon( string $name ): string {
		$paths = self::ICONS[ $name ] ?? self::ICONS['spec'];
		return '<svg class="acp-glance__svg" viewBox="0 0 20 20" width="20" height="20" fill="none" aria-hidden="true" focusable="false"><g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</g></svg>';
	}

	/** Bekannte Symbole (Tests, Demo). @return string[] */
	public static function icons(): array {
		return array_keys( self::ICONS );
	}
}
