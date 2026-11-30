<?php
/**
 * Strukturierte Daten (schema.org, JSON-LD) für die Produkte einer Seite.
 *
 * Das Plugin gibt die Produktdaten serverseitig als JSON-LD aus – das hilft der
 * Sichtbarkeit bei Google, was das JavaScript-Widget allein nicht kann. Jede Box meldet ihr Produkt hier an;
 * im Footer steht dann ein einziger <script type="application/ld+json"> mit allen Produkten der Seite.
 *
 * Bewusst weggelassen:
 * - Bewertungen der Shops (aggregateRating): Sie stammen von den Shops, nicht vom Betreiber der Seite. Google
 *   wertet fremde Bewertungen in eigenem Markup als irreführend.
 *   Ausnahme seit #68: die EIGENE Testbewertung einer Box [affilinode_rating] als `review` (Rating::schema()) – nur
 *   mit der Einstellung „Testbewertungen als Review ausgeben“ (Standard aus). Das ist ein redaktioneller Test des
 *   Seitenbetreibers, keine Selbstbewertung eines Händlers und keine Sammlung fremder Bewertungen; ein Produkt
 *   mit Review braucht nach Google kein Angebot mehr (Amazon-only-Produkte erscheinen dann ohne Preis).
 * - Amazon-Angebote: Amazon erlaubt Preise nur in der Anzeige mit Zeitstempel, nicht als Daten für Dritte.
 *   Hat ein Produkt nur Amazon-Angebote, entfällt es ganz (Google verlangt Angebote oder Bewertungen).
 * - Seiten im Ajax-Modus: Dort rendert der Server die Box nicht, also kennt er das Produkt nicht. Ausnahme sind die
 *   Produktseiten (ProductPost::content() meldet ihr Produkt immer an).
 *
 * Seit #116 im selben Block: eine FAQPage aus den FAQs der Seite (Faq.php) und – nur ohne SEO-Plugin mit eigener
 * BreadcrumbList – die Breadcrumbs (Breadcrumbs.php).
 *
 * Abschaltbar unter Einstellungen → Darstellung („Strukturierte Daten“).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class StructuredData {

	/** Höchstens so viele Produkte je Seite (lange Listen blähen sonst das HTML auf). */
	private const MAX_PRODUCTS = 30;

	/** @var array<string, array> Produkte der Seite, nach ID. */
	private static array $products = array();

	/** @var array<string, array> Eigene Testbewertungen (schema.org/Review) je Produkt-ID (#68). */
	private static array $reviews = array();

	/** Höchstens so viele Fragen in der FAQPage einer Seite. */
	private const MAX_QUESTIONS = 30;

	/** @var array<string, array{question: string, answer: string}> Fragen der FAQ dieser Seite (#116), nach Frage. */
	private static array $faq = array();

	/** @var array<int, array{name: string, url: string}> Breadcrumbs dieser Seite (#116), leer = keine. */
	private static array $breadcrumbs = array();

	private static bool $hooked = false;

	/** Schon ausgegeben (wp_footer bzw. amp_post_template_footer der alten AMP-Reader-Vorlagen, #78). */
	private static bool $printed = false;

	public static function enabled(): bool {
		return (bool) Settings::get( 'structured_data' );
	}

	/**
	 * Ein gezeigtes Produkt anmelden (Rohdaten der API, wie Repository::products() sie liefert).
	 *
	 * @param array $product Produkt der API.
	 */
	public static function add( array $product ): void {
		if ( ! self::collecting() ) {
			return;
		}
		$id = (string) ( $product['id'] ?? '' );
		if ( '' === $id || isset( self::$products[ $id ] ) || count( self::$products ) >= self::MAX_PRODUCTS ) {
			return;
		}
		self::$products[ $id ] = $product;
		self::hook();
	}

	/**
	 * Fragen und Antworten einer FAQ (Faq::items(), #116) anmelden. Alle FAQs einer Seite landen in EINER FAQPage
	 * (Google erwartet höchstens eine je Seite); dieselbe Frage zählt nur einmal.
	 *
	 * @param array<int, array{question: string, answer: string}> $items Fragen.
	 */
	public static function faq( array $items ): void {
		if ( ! self::collecting() ) {
			return;
		}
		foreach ( $items as $item ) {
			$question = trim( (string) ( $item['question'] ?? '' ) );
			$answer   = trim( (string) ( $item['answer'] ?? '' ) );
			if ( '' === $question || '' === $answer ) {
				continue;
			}
			$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $question ) : strtolower( $question );
			if ( ! isset( self::$faq[ $key ] ) && count( self::$faq ) < self::MAX_QUESTIONS ) {
				self::$faq[ $key ] = array(
					'question' => $question,
					'answer'   => $answer,
				);
			}
		}
		if ( self::$faq ) {
			self::hook();
		}
	}

	/**
	 * Breadcrumbs der Seite als BreadcrumbList (#116) – nur, wenn kein SEO-Plugin sie schon ausgibt (das prüft
	 * Breadcrumbs::own_schema()). Der erste Aufruf zählt.
	 *
	 * @param array<int, array{name: string, url: string}> $items Glieder von oben nach unten.
	 */
	public static function breadcrumbs( array $items ): void {
		if ( self::$breadcrumbs || ! self::collecting() ) {
			return;
		}
		$items = array_values(
			array_filter(
				$items,
				static fn( $item ): bool => is_array( $item ) && '' !== trim( (string) ( $item['name'] ?? '' ) )
			)
		);
		// Ein einzelnes Glied ist keine Navigation.
		if ( count( $items ) < 2 ) {
			return;
		}
		self::$breadcrumbs = $items;
		self::hook();
	}

	/** Werden gerade Daten gesammelt? Nicht im Backend, nicht in REST-Anfragen und nur mit der Einstellung. */
	private static function collecting(): bool {
		return self::enabled() && ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	private static function hook(): void {
		if ( ! self::$hooked && function_exists( 'add_action' ) ) {
			self::$hooked = true;
			add_action( 'wp_footer', array( self::class, 'print' ), 20 );
		}
	}

	/**
	 * Eigene Testbewertung zu einem angemeldeten Produkt (Rating::schema()) – die erste je Produkt zählt.
	 *
	 * @param array $review schema.org/Review.
	 */
	public static function review( string $product_id, array $review ): void {
		if ( '' === $product_id || isset( self::$reviews[ $product_id ] ) || ! self::collecting() ) {
			return;
		}
		self::$reviews[ $product_id ] = $review;
	}

	/** Nur für Tests: gesammelte Produkte verwerfen. */
	public static function reset(): void {
		self::$products    = array();
		self::$reviews     = array();
		self::$faq         = array();
		self::$breadcrumbs = array();
		self::$hooked      = false;
		self::$printed     = false;
	}

	public static function print(): void {
		$graph = self::$printed ? array() : array_merge( self::graph( array_values( self::$products ) ), self::extra() );
		if ( ! $graph ) {
			return;
		}
		self::$printed = true;
		$json = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $graph,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
		);
		if ( $json ) {
			wp_print_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
		}
	}

	/**
	 * FAQPage und BreadcrumbList der Seite (#116), sofern angemeldet.
	 *
	 * @return array[]
	 */
	public static function extra(): array {
		$out = array();
		if ( self::$faq ) {
			$out[] = self::faq_page( array_values( self::$faq ) );
		}
		if ( self::$breadcrumbs ) {
			$out[] = self::breadcrumb_list( self::$breadcrumbs );
		}
		return $out;
	}

	/**
	 * schema.org/FAQPage aus Fragen und Antworten (nur Text, ohne HTML).
	 *
	 * @param array<int, array{question: string, answer: string}> $items Fragen.
	 */
	public static function faq_page( array $items ): array {
		$entities = array();
		foreach ( $items as $item ) {
			$entities[] = array(
				'@type'          => 'Question',
				'name'           => wp_strip_all_tags( (string) $item['question'] ),
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => wp_strip_all_tags( (string) $item['answer'] ),
				),
			);
		}
		return array(
			'@type'      => 'FAQPage',
			'@id'        => self::page_url() . '#acp-faq',
			'mainEntity' => $entities,
		);
	}

	/**
	 * schema.org/BreadcrumbList; Glieder ohne Adresse (nur das letzte darf eine fehlen) bekommen keine `item`.
	 *
	 * @param array<int, array{name: string, url: string}> $items Glieder von oben nach unten.
	 */
	public static function breadcrumb_list( array $items ): array {
		$list = array();
		foreach ( array_values( $items ) as $index => $item ) {
			$entry = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => wp_strip_all_tags( (string) $item['name'] ),
			);
			if ( '' !== (string) ( $item['url'] ?? '' ) ) {
				$entry['item'] = (string) $item['url'];
			}
			$list[] = $entry;
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => self::page_url() . '#acp-breadcrumb',
			'itemListElement' => $list,
		);
	}

	/**
	 * @param array[] $products Produkte der API.
	 * @return array[] schema.org-Product-Knoten.
	 */
	public static function graph( array $products ): array {
		$out  = array();
		$seen = array();
		foreach ( $products as $product ) {
			$node = self::product( $product, self::$reviews[ (string) ( $product['id'] ?? '' ) ] ?? null );
			// Nicht erhältlich: Die Box zeigt den Ersatz – dann steht auch der Ersatz im Markup
			if ( ! $node && is_array( $product['replacement']['product'] ?? null ) ) {
				$node = self::product( $product['replacement']['product'] );
			}
			if ( $node && ! isset( $seen[ $node['@id'] ] ) ) {
				$seen[ $node['@id'] ] = true;
				$out[]                = $node;
			}
		}
		return $out;
	}

	/**
	 * Ein Produkt als schema.org/Product – oder null, wenn ohne verwertbares Angebot und ohne eigene Testbewertung.
	 *
	 * @param array      $p      Produkt der API.
	 * @param array|null $review Eigene Testbewertung (schema.org/Review, Rating::schema()) oder null.
	 */
	public static function product( array $p, ?array $review = null ): ?array {
		$offers = array();
		foreach ( (array) ( $p['offers'] ?? array() ) as $offer ) {
			if ( 'amazon' === ( $offer['shop']['type'] ?? '' ) ) {
				continue;
			}
			$amount   = $offer['price']['amount'] ?? null;
			$currency = $offer['price']['currency'] ?? null;
			if ( null === $amount || ! $currency || ! is_numeric( $amount ) ) {
				continue;
			}
			// Nicht lieferbare Angebote sind kein Angebot (die Box zeigt sie auch nicht als „kaufen“)
			if ( 'out_of_stock' === ( $offer['availability'] ?? '' ) ) {
				continue;
			}
			$offers[] = array(
				'price'        => (float) $amount,
				'currency'     => (string) $currency,
				'availability' => self::availability( (string) ( $offer['availability'] ?? '' ) ),
				'condition'    => (string) ( $offer['condition'] ?? 'new' ),
				'shop'         => (string) ( $offer['shop']['name'] ?? '' ),
				'url'          => (string) ( $offer['url'] ?? '' ),
			);
		}
		if ( ! $offers && ! $review ) {
			return null;
		}
		$node = array(
			'@type' => 'Product',
			'@id'   => self::page_url() . '#acp-product-' . sanitize_title( (string) $p['id'] ),
			'name'  => wp_strip_all_tags( (string) ( $p['title'] ?? '' ) ),
		);
		// Kurzbeschreibung aus affilinode (Produktseiten zeigen sie als „Beschreibung“), ohne HTML und gekürzt.
		$description = trim( wp_strip_all_tags( (string) ( $p['texts']['short'] ?? '' ) ) );
		if ( '' !== $description ) {
			$node['description'] = mb_substr( $description, 0, 500 );
		}
		if ( ! empty( $p['brand'] ) ) {
			$node['brand'] = array(
				'@type' => 'Brand',
				'name'  => (string) $p['brand'],
			);
		}
		if ( ! empty( $p['mpn'] ) ) {
			$node['mpn'] = (string) $p['mpn'];
		}
		foreach ( (array) ( $p['gtins'] ?? array() ) as $gtin ) {
			$gtin = preg_replace( '/\D/', '', (string) $gtin );
			$key  = array(
				8  => 'gtin8',
				12 => 'gtin12',
				13 => 'gtin13',
				14 => 'gtin14',
			)[ strlen( (string) $gtin ) ] ?? null;
			if ( $key && ! isset( $node[ $key ] ) ) {
				$node[ $key ] = $gtin;
			}
		}
		$images = array();
		foreach ( (array) ( $p['images'] ?? array() ) as $image ) {
			$url = (string) ( $image['url'] ?? '' );
			// Nur echte Adressen – keine eingebetteten Bilder (data:) im Markup
			if ( preg_match( '#^https?://#i', $url ) ) {
				$images[] = $url;
			}
			if ( count( $images ) >= 3 ) {
				break;
			}
		}
		if ( $images ) {
			$node['image'] = $images;
		}
		$category = $p['productType']['label'] ?? ( $p['category']['name'] ?? null );
		if ( $category ) {
			$node['category'] = (string) $category;
		}
		if ( $review ) {
			$node['review'] = $review;
		}
		if ( ! $offers ) {
			return $node;
		}

		$prices   = array_column( $offers, 'price' );
		$currency = $offers[0]['currency'];
		$same     = count( array_unique( array_column( $offers, 'currency' ) ) ) === 1;
		if ( 1 === count( $offers ) || ! $same ) {
			$o              = $offers[0];
			$node['offers'] = array_filter(
				array(
					'@type'         => 'Offer',
					'price'         => self::price( $o['price'] ),
					'priceCurrency' => $o['currency'],
					'availability'  => $o['availability'],
					'itemCondition' => self::condition( $o['condition'] ),
					'url'           => $o['url'] ?: null,
					'seller'        => $o['shop'] ? array(
						'@type' => 'Organization',
						'name'  => $o['shop'],
					) : null,
				)
			);
		} else {
			$states         = array_filter( array_column( $offers, 'availability' ) );
			$available      = array_intersect( $states, array( 'https://schema.org/InStock', 'https://schema.org/LimitedAvailability' ) );
			$node['offers'] = array_filter(
				array(
					'@type'         => 'AggregateOffer',
					'lowPrice'      => self::price( min( $prices ) ),
					'highPrice'     => self::price( max( $prices ) ),
					'priceCurrency' => $currency,
					'offerCount'    => count( $offers ),
					'availability'  => $available ? 'https://schema.org/InStock' : ( $states ? 'https://schema.org/OutOfStock' : null ),
				)
			);
		}
		return $node;
	}

	private static function price( float $value ): string {
		return number_format( $value, 2, '.', '' );
	}

	/** Verfügbarkeit der API → schema.org; „unknown“ bleibt ohne Angabe. */
	private static function availability( string $value ): ?string {
		return match ( $value ) {
			'in_stock' => 'https://schema.org/InStock',
			'limited' => 'https://schema.org/LimitedAvailability',
			'preorder' => 'https://schema.org/PreOrder',
			'out_of_stock' => 'https://schema.org/OutOfStock',
			default => null,
		};
	}

	private static function condition( string $value ): string {
		return match ( $value ) {
			'used' => 'https://schema.org/UsedCondition',
			'refurbished' => 'https://schema.org/RefurbishedCondition',
			default => 'https://schema.org/NewCondition',
		};
	}

	private static function page_url(): string {
		if ( function_exists( 'get_permalink' ) && function_exists( 'is_singular' ) && is_singular() ) {
			$url = get_permalink();
			if ( $url ) {
				return (string) $url;
			}
		}
		return function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
	}
}
