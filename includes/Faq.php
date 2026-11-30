<?php
/**
 * Häufige Fragen aus dem Datenblatt – [affilinode_faq id="…"] und Abschnitt der Produktseiten (#116).
 *
 * Jede Frage beruht auf genau einem Wert des Datenblatts (`specs` der API) – nichts wird erfunden, nichts von einer KI
 * formuliert. Ja/Nein-Merkmale ergeben „Galaxy A55: NFC?“ mit „Ja, laut Datenblatt.“, alle anderen Werte „Was gibt
 * das Datenblatt von Galaxy A55 für „Akkukapazität“ an?“ mit „Akkukapazität: 5.000 mAh.“. Die Satzmuster sind
 * absichtlich neutral: Die Bezeichnungen der Merkmale sind mal Hauptwort („NFC“), mal Eigenschaft
 * („Höhenverstellbar“) – ein „Hat … ?“ passte nicht auf alle. Wer eigene Fragen will, nutzt den Filter
 * `affilinode_faq_items`.
 *
 * Reihenfolge: zuerst die Kernwerte (importance = key), dann die üblichen (standard); Detailwerte bleiben außen vor.
 *
 * Abschaltbar: Abschnitt der Produktseiten über die Einstellung „FAQ zeigen“ (product_faq), das Markup
 * (schema.org/FAQPage) über „FAQ als strukturierte Daten“ (faq_schema) bzw. je Shortcode mit schema="0" oder
 * schema="1". Alle FAQs einer Seite landen in EINER FAQPage (StructuredData::faq()); ohne die Einstellung
 * „Strukturierte Daten“ gibt es gar kein Markup.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Faq {

	public const TAG = 'affilinode_faq';

	/** Anzahl der Fragen (Attribut limit). */
	public const LIMIT = array(
		'default' => 6,
		'max'     => 12,
	);

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		if ( function_exists( 'add_shortcode' ) ) {
			add_shortcode( self::TAG, array( self::class, 'shortcode' ) );
		}
	}

	/**
	 * Attribute mit Standardwerten: id (leer = Produkt der Produktseite), limit (1–12), title (leer = „Häufige
	 * Fragen“, 0 = keine Überschrift), heading (2 oder 3), schema ('' = Einstellung, 0 = kein Markup, 1 = Markup),
	 * locale und country wie bei den übrigen Shortcodes.
	 *
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		return array(
			'id'      => '',
			'limit'   => (string) self::LIMIT['default'],
			'title'   => '',
			'heading' => '2',
			'schema'  => '',
			'locale'  => '',
			'country' => '',
		);
	}

	/**
	 * Shortcode-Callback.
	 *
	 * @param array|string $atts Attribute.
	 */
	public static function shortcode( $atts ): string {
		$a       = shortcode_atts( self::defaults(), is_array( $atts ) ? $atts : array(), self::TAG );
		$post_id = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		$id      = ProductPost::clean_id( (string) $a['id'] );
		if ( '' === $id && $post_id > 0 ) {
			$id = ProductPost::product_id( $post_id );
		}
		if ( '' === $id ) {
			return '';
		}
		$scope   = I18n::scope( $post_id ?: null, (string) $a['locale'], (string) $a['country'] );
		$product = Plugin::instance()->repository()->products( array( $id ), $scope['locale'], $scope['country'] )['products'][ $id ] ?? null;
		if ( ! is_array( $product ) ) {
			return '';
		}
		return self::output( $product, self::limit( (string) $a['limit'] ), (string) $a['title'], (int) $a['heading'], self::schema_wanted( (string) $a['schema'] ) );
	}

	/**
	 * Fertiger Abschnitt samt Anmeldung des Markups – für Shortcode und Produktseite.
	 *
	 * @param array $product Produkt der API.
	 */
	public static function output( array $product, int $limit, string $title, int $heading, bool $schema ): string {
		$items = self::items( $product, $limit );
		if ( ! $items ) {
			return '';
		}
		if ( $schema ) {
			StructuredData::faq( $items );
		}
		Seo::enqueue();
		return self::render( $items, $title, $heading );
	}

	/** Anzahl der Fragen aus dem Attribut limit (1–12, sonst Standard). */
	public static function limit( string $raw ): int {
		$n = (int) trim( $raw );
		return $n >= 1 ? min( self::LIMIT['max'], $n ) : self::LIMIT['default'];
	}

	/**
	 * Markup gewünscht? Attribut schema vor Einstellung faq_schema; ohne „Strukturierte Daten“ nie.
	 */
	public static function schema_wanted( string $attr ): bool {
		if ( ! StructuredData::enabled() ) {
			return false;
		}
		$attr = trim( $attr );
		if ( '' === $attr ) {
			return (bool) Settings::get( 'faq_schema' );
		}
		return '0' !== $attr && 'no' !== strtolower( $attr ) && 'false' !== strtolower( $attr );
	}

	/**
	 * Fragen aus dem Datenblatt: je belegtem Wert eine Frage, Kernwerte zuerst, höchstens $limit.
	 *
	 * @param array $product Produkt der API (title, specs).
	 * @return array<int, array{key: string, question: string, answer: string}>
	 */
	public static function items( array $product, int $limit ): array {
		$name = trim( wp_strip_all_tags( (string) ( $product['title'] ?? '' ) ) );
		if ( '' === $name ) {
			return array();
		}
		$ranked = array(
			'key'      => array(),
			'standard' => array(),
		);
		$seen   = array();
		foreach ( (array) ( $product['specs'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $spec ) {
				$importance = (string) ( $spec['importance'] ?? 'standard' );
				$key        = (string) ( $spec['key'] ?? '' );
				$label      = trim( wp_strip_all_tags( (string) ( $spec['label'] ?? '' ) ) );
				$value      = trim( wp_strip_all_tags( (string) ( $spec['value'] ?? '' ) ) );
				if ( ! isset( $ranked[ $importance ] ) || '' === $key || isset( $seen[ $key ] ) || '' === $label ) {
					continue;
				}
				$raw = $spec['raw'] ?? null;
				// Nur belegte Werte: ohne Rohwert und ohne Anzeige gibt es nichts zu antworten.
				if ( null === $raw && '' === $value ) {
					continue;
				}
				$seen[ $key ] = true;
				if ( is_bool( $raw ) ) {
					$ranked[ $importance ][] = array(
						'key'      => $key,
						/* translators: 1: product name, 2: name of a yes/no feature from the data sheet, e.g. NFC */
						'question' => sprintf( __( '%1$s: %2$s?', 'affilinode' ), $name, $label ),
						'answer'   => $raw ? __( 'Yes, according to the data sheet.', 'affilinode' ) : __( 'No, according to the data sheet.', 'affilinode' ),
					);
					continue;
				}
				if ( '' === $value ) {
					continue;
				}
				$ranked[ $importance ][] = array(
					'key'      => $key,
					/* translators: 1: product name, 2: name of a value in the data sheet, e.g. battery capacity */
					'question' => sprintf( __( 'What does the data sheet of %1$s state for “%2$s”?', 'affilinode' ), $name, $label ),
					/* translators: 1: name of the value, 2: the value with unit, e.g. 5,000 mAh */
					'answer'   => sprintf( __( '%1$s: %2$s.', 'affilinode' ), $label, $value ),
				);
			}
		}
		$items = array_slice( array_merge( $ranked['key'], $ranked['standard'] ), 0, max( 1, $limit ) );
		/**
		 * Fragen der FAQ ändern, ergänzen oder entfernen. Bitte nur belegbare Antworten.
		 *
		 * @param array $items   Fragen (key, question, answer).
		 * @param array $product Produkt der API.
		 */
		$items = Hooks::filter( 'faq_items', $items, $product );
		return array_values( array_filter( (array) $items, static fn( $item ): bool => is_array( $item ) && '' !== trim( (string) ( $item['question'] ?? '' ) ) && '' !== trim( (string) ( $item['answer'] ?? '' ) ) ) );
	}

	/**
	 * HTML: Überschrift und je Frage ein aufklappbarer Eintrag (<details>) – die Antworten stehen im Quelltext und sind
	 * damit für Suchmaschinen sichtbar, wie es FAQPage verlangt.
	 *
	 * @param array<int, array{question: string, answer: string}> $items Fragen.
	 */
	public static function render( array $items, string $title, int $heading ): string {
		if ( ! $items ) {
			return '';
		}
		$level = 3 === $heading ? 'h3' : 'h2';
		$title = trim( $title );
		$html  = '<section class="acp-faq">';
		if ( '0' !== $title ) {
			$html .= '<' . $level . ' class="acp-faq__title acp-page-heading">' . esc_html( '' !== $title ? $title : __( 'Frequently asked questions', 'affilinode' ) ) . '</' . $level . '>';
		}
		foreach ( $items as $item ) {
			$html .= '<details class="acp-faq__item"><summary class="acp-faq__q">' . esc_html( (string) $item['question'] ) . '</summary>'
				. '<p class="acp-faq__a">' . esc_html( (string) $item['answer'] ) . '</p></details>';
		}
		return $html . '</section>';
	}
}
