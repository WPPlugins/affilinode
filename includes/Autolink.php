<?php
/**
 * Automatische Verlinkung von Schlagwörtern (Issue #103: „Optional: Automatische Verlinkung von Schlagwörtern
 * (Produktnamen oder Kategorienamen z. B. Smartphone). Auswählbar, welche Shops verlinkt werden sollen.“).
 *
 * Standard aus. Eingeschaltet setzt ein `the_content`-Filter (Priorität 30: nach Blöcken und Shortcodes, vor dem
 * Affiliate-Hinweis am Ende bei 99) in Beiträgen der gewählten Beitragstypen Links auf
 * - Produkte des eigenen Katalogs (Titel, Kurztitel bis zum Komma, Marke + Modell, eindeutiges Modell) – zum
 *   besten Angebot oder zum ersten Angebot der gewählten Shops in Reihenfolge („erst Amazon, sonst Awin“),
 * - Kategorien, in denen der Mandant Produkte hat (Bezeichnung, Mehrzahl, Synonyme) – zur Amazon-Suche mit dem Tag
 *   der Site, zu einer eigenen Seite mit diesem Namen (Kategorie, Schlagwort oder Seite) oder gar nicht,
 * - eigene Schlagwörter (Begriff → Produkt, Kategorie oder Adresse).
 * Die Begriffe kommen aus GET /v1/autolink/terms (täglich per WP-Cron und auf Knopfdruck), werden vorab zu einem
 * Wort-Trie kompiliert (AutolinkMatcher) und im HTML nur in erlaubten Textstellen gesucht (AutolinkHtml).
 *
 * Regeln: höchstens N Links je Beitrag (Standard 3), je Ziel nur der erste Treffer, nur ganze Wörter. Produktlinks
 * tragen dieselben Attribute wie Textlinks (View::link_attr_list: rel="sponsored nofollow noopener", Ziel, Analytics,
 * Klickstatistik mit Box-Art „autolink“, Awin clickref4 bzw. eBay „~bautolink“, Amazon-Tracking-ID des Beitrags) –
 * nie mit Preis. Der Affiliate-Hinweis steht wie beim Textlink im title und bei „Hinweis am Ende des Beitrags“
 * (samt Amazon-Hinweis) dort. Nicht im Feed, nicht in REST-Antworten, nicht im Admin, nur im Hauptinhalt einer
 * Einzelansicht; ausgeschlossen je Beitrag (Seitenleiste bzw. Metabox), per Liste von Beiträgen und Kategorien.
 *
 * Cache: Ergebnis je Beitrag in einem Transient, gültig für genau diesen Inhalt (Prüfsumme), diese Regeln (Zähler
 * VERSION_OPTION, steigt bei jeder Änderung der Einstellungen und Begriffe) und den Cache-Stand des Plugins. Beim
 * Speichern des Beitrags fällt er weg.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Autolink {

	public const OPTION         = 'affilinode_autolink';
	public const TERMS_OPTION   = 'affilinode_autolink_terms';
	public const VERSION_OPTION = 'affilinode_autolink_version';
	public const INDEX          = 'affilinode_autolink_index';
	public const CRON_HOOK      = 'affilinode_autolink_terms';
	public const META           = '_affilinode_autolink_off';
	public const NONCE          = 'affilinode_autolink_meta';
	public const HANDLE         = 'affilinode-autolink';

	/** Box-Art für Klickstatistik, Awin clickref4 und eBay „~b…“. */
	public const KIND = 'autolink';

	/** Priorität am Filter the_content: nach do_blocks (9) und do_shortcode (11), vor Disclaimer::append (99). */
	public const PRIORITY = 30;

	/** Höchstzahl eigener Schlagwörter und der Shops in der Reihenfolge. */
	public const MAX_KEYWORDS = 500;
	public const MAX_SHOPS    = 3;

	/** Je Beitrag höchstens so viele verschiedene Ziele prüfen (je Ziel ein Angebot), bezogen auf max_links. */
	private const CANDIDATES = 4;

	/** @var array<int, array<string, mixed>> Aufgelöste Einstellungen je Blog. */
	private static array $settings = array();

	/** @var array<string, array>|null Kompilierter Index dieses Aufrufs. */
	private static ?array $index = null;

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_meta' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::CRON_HOOK, array( self::class, 'cron' ) );
		add_filter( 'the_content', array( self::class, 'filter' ), self::PRIORITY );
		add_action( 'save_post', array( self::class, 'forget' ) );
		if ( is_admin() ) {
			add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_assets' ) );
			add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
			add_action( 'save_post', array( self::class, 'save_meta' ), 10, 2 );
		}
	}

	// ─── Einstellungen ───────────────────────────────────────────────────────────

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'         => false,
			'products'        => true,
			'categories'      => true,
			'custom'          => true,
			// best = bestes Angebot; shops = erstes Angebot der Shops in `shops` (Reihenfolge)
			'product_target'  => 'best',
			// „type:amazon“ (alle Shops dieser Art) oder „id:<Shop-ID>“
			'shops'           => array(),
			'shop_fallback'   => false,
			// none | page (eigene Seite gleichen Namens) | amazon (Amazon-Suche mit Tag)
			'category_target' => 'amazon',
			'max_links'       => 3,
			'min_length'      => 4,
			'case_sensitive'  => false,
			'post_types'      => array( 'post' ),
			'exclude_posts'   => array(),
			'exclude_terms'   => array(),
			// array{term: string, type: product|category|url, target: string}[]
			'keywords'        => array(),
		);
	}

	/** @return array<string, mixed> */
	public static function settings(): array {
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( ! isset( self::$settings[ $blog ] ) ) {
			$raw                     = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
			self::$settings[ $blog ] = array_merge( self::defaults(), array_intersect_key( is_array( $raw ) ? $raw : array(), self::defaults() ) );
		}
		return self::$settings[ $blog ];
	}

	public static function enabled(): bool {
		return (bool) self::settings()['enabled'];
	}

	/** Nach dem Speichern (und in Tests). */
	public static function flush(): void {
		self::$settings = array();
		self::$index    = null;
	}

	/**
	 * Formularwerte bereinigen (reine Funktion bis auf sanitize_text_field/esc_url_raw).
	 *
	 * @param array $raw Eingabe.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $raw ): array {
		$d    = self::defaults();
		$bool = static fn( string $key ): bool => ! empty( $raw[ $key ] ) && '0' !== (string) $raw[ $key ];
		$int  = static fn( string $key, int $min, int $max ): int => max( $min, min( $max, (int) ( $raw[ $key ] ?? $d[ $key ] ) ) );
		$out  = array(
			'enabled'         => $bool( 'enabled' ),
			'products'        => $bool( 'products' ),
			'categories'      => $bool( 'categories' ),
			'custom'          => $bool( 'custom' ),
			'product_target'  => in_array( $raw['product_target'] ?? '', array( 'best', 'shops' ), true ) ? (string) $raw['product_target'] : 'best',
			'shops'           => array(),
			'shop_fallback'   => $bool( 'shop_fallback' ),
			'category_target' => in_array( $raw['category_target'] ?? '', array( 'none', 'page', 'amazon' ), true ) ? (string) $raw['category_target'] : $d['category_target'],
			'max_links'       => $int( 'max_links', 1, 50 ),
			'min_length'      => $int( 'min_length', 2, 50 ),
			'case_sensitive'  => $bool( 'case_sensitive' ),
			'post_types'      => array(),
			'exclude_posts'   => self::ids( $raw['exclude_posts'] ?? array() ),
			'exclude_terms'   => self::ids( $raw['exclude_terms'] ?? array() ),
			'keywords'        => self::keywords( is_array( $raw['keywords'] ?? null ) ? $raw['keywords'] : array() ),
		);
		foreach ( (array) ( $raw['shops'] ?? array() ) as $shop ) {
			$shop = trim( (string) $shop );
			if ( preg_match( '/^(type|id):[A-Za-z0-9_-]{1,64}$/', $shop ) && ! in_array( $shop, $out['shops'], true ) ) {
				$out['shops'][] = $shop;
			}
		}
		$out['shops'] = array_slice( $out['shops'], 0, self::MAX_SHOPS );
		foreach ( (array) ( $raw['post_types'] ?? array() ) as $type ) {
			$type = strtolower( (string) preg_replace( '/[^a-z0-9_-]/i', '', (string) $type ) );
			if ( '' !== $type && 'attachment' !== $type && ! in_array( $type, $out['post_types'], true ) ) {
				$out['post_types'][] = $type;
			}
		}
		return $out;
	}

	/**
	 * Eigene Schlagwörter aus dem Formular: Zeilen ohne Begriff, mit „entfernen“ oder ohne gültiges Ziel fallen weg,
	 * doppelte Begriffe (ohne Groß-/Kleinschreibung) zählen einmal – der erste gewinnt.
	 *
	 * @param array $rows Zeilen mit term, type, target, remove.
	 * @return array<int, array{term: string, type: string, target: string}>
	 */
	public static function keywords( array $rows ): array {
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
				continue;
			}
			$term = trim( preg_replace( '/\s+/u', ' ', self::text( (string) ( $row['term'] ?? '' ) ) ) ?? '' );
			$term = function_exists( 'mb_substr' ) ? mb_substr( $term, 0, 100 ) : substr( $term, 0, 100 );
			$type = (string) ( $row['type'] ?? '' );
			$raw  = trim( (string) ( $row['target'] ?? '' ) );
			$key  = AutolinkMatcher::fold( $term );
			if ( '' === $term || isset( $seen[ $key ] ) ) {
				continue;
			}
			$target = match ( $type ) {
				'product'  => preg_match( '/^[A-Za-z0-9:_-]{1,100}$/', $raw ) ? $raw : '',
				'category' => preg_match( '/^[a-z0-9_]{1,64}$/', $raw ) ? $raw : '',
				'url'      => self::url( $raw ),
				default    => '',
			};
			if ( '' === $target ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'term'   => $term,
				'type'   => $type,
				'target' => $target,
			);
			if ( count( $out ) >= self::MAX_KEYWORDS ) {
				break;
			}
		}
		return $out;
	}

	public static function save( array $settings ): void {
		update_option( self::OPTION, self::sanitize( $settings ), true );
		self::flush();
		self::bump();
		self::schedule();
	}

	/** Regel-Stand: steigt bei jeder Änderung von Einstellungen oder Begriffen (macht Caches ungültig). */
	public static function version(): int {
		return function_exists( 'get_option' ) ? max( 1, (int) get_option( self::VERSION_OPTION, 1 ) ) : 1;
	}

	public static function bump(): void {
		update_option( self::VERSION_OPTION, self::version() + 1, true );
		self::$index = null;
	}

	// ─── Begriffe aus der API ────────────────────────────────────────────────────

	/**
	 * Gespeicherte Begriffe (Antwort von /v1/autolink/terms) mit Stand.
	 *
	 * @return array{products: array, categories: array, shops: array, amazonSearch: array, truncated: bool, fetched: int, tried: int, error: string, locale: string}
	 */
	public static function terms(): array {
		$raw = function_exists( 'get_option' ) ? get_option( self::TERMS_OPTION, array() ) : array();
		return self::normalize_terms( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * @param array $raw Antwort bzw. gespeicherter Stand.
	 */
	public static function normalize_terms( array $raw ): array {
		$list = static fn( string $key ): array => array_values( array_filter( (array) ( $raw[ $key ] ?? array() ), 'is_array' ) );
		return array(
			'products'     => $list( 'products' ),
			'categories'   => $list( 'categories' ),
			'shops'        => $list( 'shops' ),
			'amazonSearch' => $list( 'amazonSearch' ),
			'truncated'    => ! empty( $raw['truncated'] ),
			'fetched'      => (int) ( $raw['fetched'] ?? 0 ),
			'tried'        => (int) ( $raw['tried'] ?? 0 ),
			'error'        => (string) ( $raw['error'] ?? '' ),
			'locale'       => (string) ( $raw['locale'] ?? '' ),
		);
	}

	/**
	 * Begriffe neu abrufen (Cron, Knopf, Einschalten). Bei einem Fehler bleibt der letzte Stand.
	 *
	 * @return array{ok: bool, error: string}
	 */
	public static function refresh(): array {
		$settings = Settings::all();
		$locale   = I18n::scope( null, '', '' )['locale'];
		$old      = self::terms();
		if ( ! empty( $settings['demo_mode'] ) ) {
			$data = ( new DemoSource( dirname( FILE ) . '/demo' ) )->autolink_terms( $locale );
		} else {
			$result = ( new Client( Settings::api_key( $settings ) ) )->autolink_terms( $locale );
			if ( ! $result['ok'] || ! is_array( $result['data'] ) ) {
				$error = 404 === (int) $result['code']
					? __( 'The affilinode API does not offer automatic links yet. Please try again later.', 'affilinode' )
					: (string) ( $result['error'] ?? __( 'The affilinode API could not be reached.', 'affilinode' ) );
				update_option( self::TERMS_OPTION, array( 'tried' => time(), 'error' => $error ) + $old, false );
				return array(
					'ok'    => false,
					'error' => $error,
				);
			}
			$data = $result['data'];
		}
		$terms = self::normalize_terms( $data );
		update_option(
			self::TERMS_OPTION,
			array(
				'fetched' => time(),
				'tried'   => time(),
				'error'   => '',
				'locale'  => $locale,
			) + $terms,
			false
		);
		self::bump();
		return array(
			'ok'    => true,
			'error' => '',
		);
	}

	/** Täglich, solange die automatische Verlinkung an ist. */
	public static function schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + 300, 'daily', self::CRON_HOOK );
		}
		if ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	public static function cron(): void {
		if ( self::enabled() ) {
			self::refresh();
		}
	}

	// ─── Begriffe kompilieren ────────────────────────────────────────────────────

	/**
	 * Begriffe eines Produkts: Titel, Kurztitel (bis zum Komma), Marke + Modell und das Modell allein, wenn es
	 * unterscheidbar ist (Buchstaben und Ziffern, mindestens 4 Zeichen – „Galaxy A55“, nicht „Pro“).
	 *
	 * @param array $product id, title, brand, model.
	 * @return string[]
	 */
	public static function product_terms( array $product ): array {
		$title = trim( (string) ( $product['title'] ?? '' ) );
		$brand = trim( (string) ( $product['brand'] ?? '' ) );
		$model = trim( (string) ( $product['model'] ?? '' ) );
		$terms = array( $title );
		$cut   = strpos( $title, ',' );
		if ( false !== $cut ) {
			$terms[] = trim( substr( $title, 0, $cut ) );
		}
		if ( '' !== $model ) {
			if ( '' !== $brand && ! str_starts_with( AutolinkMatcher::fold( $model ), AutolinkMatcher::fold( $brand ) ) ) {
				$terms[] = $brand . ' ' . $model;
			}
			if ( preg_match( '/\p{L}/u', $model ) && preg_match( '/\p{N}/u', $model ) && AutolinkMatcher::length( $model ) >= 4 ) {
				$terms[] = $model;
			}
		}
		return array_values( array_unique( array_filter( $terms, static fn( string $t ): bool => '' !== $t ) ) );
	}

	/**
	 * Alle Begriffe nach den Einstellungen – eigene Schlagwörter zuerst.
	 *
	 * @param array $settings settings().
	 * @param array $terms    terms().
	 * @return array<int, array{term: string, source: string, target: string}>
	 */
	public static function entries( array $settings, array $terms ): array {
		$out = array();
		if ( ! empty( $settings['custom'] ) ) {
			foreach ( (array) $settings['keywords'] as $row ) {
				$prefix = array(
					'product'  => 'p:',
					'category' => 'c:',
					'url'      => 'u:',
				)[ $row['type'] ?? '' ] ?? '';
				if ( '' !== $prefix ) {
					$out[] = array(
						'term'   => (string) $row['term'],
						'source' => 'custom',
						'target' => $prefix . $row['target'],
					);
				}
			}
		}
		if ( ! empty( $settings['products'] ) ) {
			foreach ( $terms['products'] as $product ) {
				$id = (string) ( $product['id'] ?? '' );
				if ( '' === $id ) {
					continue;
				}
				foreach ( self::product_terms( $product ) as $term ) {
					$out[] = array(
						'term'   => $term,
						'source' => 'product',
						'target' => 'p:' . $id,
					);
				}
			}
		}
		if ( ! empty( $settings['categories'] ) && 'none' !== $settings['category_target'] ) {
			foreach ( $terms['categories'] as $category ) {
				$key = (string) ( $category['key'] ?? '' );
				if ( '' === $key || (int) ( $category['productCount'] ?? 1 ) < 1 ) {
					continue;
				}
				$names = array_merge( array( (string) ( $category['label'] ?? '' ), (string) ( $category['labelPlural'] ?? '' ) ), array_map( 'strval', (array) ( $category['synonyms'] ?? array() ) ) );
				foreach ( array_unique( array_filter( array_map( 'trim', $names ) ) ) as $name ) {
					$out[] = array(
						'term'   => $name,
						'source' => 'category',
						'target' => 'c:' . $key,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Kompilierter Index der aktuellen Regeln – im Objekt-Cache bzw. Transient, bis sich Regeln oder Begriffe ändern.
	 */
	public static function index(): array {
		if ( null !== self::$index ) {
			return self::$index;
		}
		$settings = self::settings();
		// Zähler plus alles, was die Begriffsliste bestimmt – so passt der Index auch, wenn jemand die Option direkt ändert
		$sig = self::version() . '|' . md5(
			(string) wp_json_encode(
				array_intersect_key( $settings, array_flip( array( 'products', 'categories', 'custom', 'category_target', 'case_sensitive', 'min_length', 'keywords' ) ) )
			) . '|' . self::terms()['fetched']
		);
		$cached   = get_transient( self::INDEX );
		if ( is_array( $cached ) && ( $cached['sig'] ?? '' ) === $sig && is_array( $cached['index'] ?? null ) ) {
			return self::$index = $cached['index'];
		}
		self::$index = AutolinkMatcher::compile(
			self::entries( $settings, self::terms() ),
			array(
				'case_sensitive' => (bool) $settings['case_sensitive'],
				'min_length'     => (int) $settings['min_length'],
			)
		);
		set_transient(
			self::INDEX,
			array(
				'sig'   => $sig,
				'index' => self::$index,
			),
			DAY_IN_SECONDS
		);
		return self::$index;
	}

	// ─── Verlinken ───────────────────────────────────────────────────────────────

	/**
	 * Links in HTML setzen (Kern, ohne WordPress-Abfragen – testbar).
	 *
	 * Erst alle Treffer sammeln (je Ziel der erste, höchstens max_links × 4 Ziele), dann alle Ziele auf einmal
	 * auflösen ($resolve – Produkte in einem API-Aufruf), dann in Dokumentreihenfolge bis max_links verlinken.
	 * In der Vorschau ($preview) werden Treffer als <mark> markiert, auch solche ohne Link (Klasse …--none).
	 *
	 * @param array    $index    AutolinkMatcher::compile().
	 * @param array    $settings settings().
	 * @param callable $resolve  array<Ziel, Text> → array<Ziel, array{attrs: array, affiliate?: bool, shop?: string, describe?: string, none?: bool}|null>.
	 * @return array{html: string, links: array<int, array>}
	 */
	public static function apply( string $html, array $index, array $settings, callable $resolve, bool $preview = false ): array {
		$max = max( 1, (int) ( $settings['max_links'] ?? 3 ) );
		if ( '' === trim( $html ) || empty( $index['trie'] ) ) {
			return array(
				'html'  => $html,
				'links' => array(),
			);
		}
		$doc   = new AutolinkHtml( $html );
		$first = array();
		foreach ( $doc->texts() as $segment => $text ) {
			foreach ( AutolinkMatcher::scan( $text, $index, ! empty( $settings['case_sensitive'] ) ) as $hit ) {
				if ( isset( $first[ $hit['target'] ] ) ) {
					continue;
				}
				$first[ $hit['target'] ] = array( $segment, $hit['offset'], $hit['length'], trim( (string) preg_replace( '/\s+/u', ' ', substr( $text, $hit['offset'], $hit['length'] ) ) ) );
				if ( count( $first ) >= $max * self::CANDIDATES ) {
					break 2;
				}
			}
		}
		if ( ! $first ) {
			return array(
				'html'  => $html,
				'links' => array(),
			);
		}
		$specs = (array) $resolve( array_map( static fn( array $f ): string => $f[3], $first ) );
		$links = array();
		foreach ( $first as $target => [ $segment, $offset, $length, $text ] ) {
			$spec = $specs[ $target ] ?? null;
			if ( ! is_array( $spec ) || ( count( $links ) >= $max && empty( $spec['none'] ) ) ) {
				continue;
			}
			if ( ! empty( $spec['none'] ) ) {
				if ( $preview ) {
					$doc->wrap( $segment, $offset, $length, (array) $spec['attrs'], 'mark' );
				}
				continue;
			}
			$doc->wrap( $segment, $offset, $length, (array) $spec['attrs'], $preview ? 'mark' : 'a' );
			$links[] = array(
				'target' => $target,
				'text'   => $text,
			) + $spec;
		}
		return array(
			'html'  => $doc->html(),
			'links' => $links,
		);
	}

	/**
	 * Wahl des Angebots für einen Produktlink (reine Funktion): bestes Angebot, oder das erste kaufbare der Shops in
	 * Reihenfolge („type:amazon“ = jeder Amazon-Shop, „id:…“ = genau dieser Shop), sonst – mit shop_fallback – das
	 * beste. eBay-Angebote aus der eBay-API zählen nur mit „type:ebay“ bzw. ihrer Shop-ID (wie shop="ebay"). Anders als
	 * beim Textlink nie das Angebot eines Ersatzprodukts.
	 *
	 * @param array $item     Presenter::item().
	 * @param array $settings settings().
	 */
	public static function pick_offer( array $item, array $settings ): ?array {
		// Ersatzprodukt (Nachfolger, Alternative): Das Wort im Text nennt genau dieses Produkt – kein Link
		if ( ! empty( $item['replaced'] ) ) {
			return null;
		}
		if ( 'shops' !== ( $settings['product_target'] ?? 'best' ) || empty( $settings['shops'] ) ) {
			return Presenter::offer_for( $item, 'best' );
		}
		foreach ( (array) $settings['shops'] as $key ) {
			[ $kind, $value ] = array_pad( explode( ':', (string) $key, 2 ), 2, '' );
			if ( 'type' === $kind ) {
				$offer = Presenter::offer_for( $item, $value );
				if ( $offer ) {
					return $offer;
				}
				continue;
			}
			foreach ( array_merge( ! empty( $item['purchasable'] ) ? (array) ( $item['offers'] ?? array() ) : array(), (array) ( $item['ebay'] ?? array() ) ) as $offer ) {
				if ( is_array( $offer ) && ! empty( $offer['_available'] ) && (string) ( $offer['shop']['id'] ?? '' ) === $value ) {
					return $offer;
				}
			}
		}
		return ! empty( $settings['shop_fallback'] ) ? Presenter::offer_for( $item, 'best' ) : null;
	}

	/**
	 * Amazon-Suchlink für ein Wort (reine Funktion): Eintrag des Landes (sonst der erste), `k=` angehängt, eigene
	 * Tracking-ID des Beitrags statt der der Website. '' = keine Amazon-Suche mit Tag.
	 *
	 * @param array<int, array> $search   terms()['amazonSearch'].
	 * @param string            $tracking Eigene Tracking-ID ('' = die der Website).
	 */
	public static function amazon_search_url( array $search, string $country, string $word, string $tracking = '' ): string {
		$pick = null;
		foreach ( $search as $entry ) {
			if ( ! is_array( $entry ) || ! preg_match( '#^https://(www\.)?amazon\.[a-z.]{2,10}/s\?#i', (string) ( $entry['url'] ?? '' ) ) ) {
				continue;
			}
			$countries = array_map( 'strtoupper', array_filter( (array) ( $entry['countries'] ?? array() ), 'is_string' ) );
			// Nur ein Marktplatz, der für das Land freigegeben ist (#183) – nie ausweichen auf den eines anderen Landes
			// (ein nur für Österreich aktiver Shop erschiene sonst in Links für deutsche Besucher). Ohne Länderliste
			// ist der Shop nicht beschränkt.
			if ( ! $countries || in_array( strtoupper( $country ), $countries, true ) ) {
				$pick ??= $entry;
				if ( $countries ) {
					$pick = $entry;
					break;
				}
			}
		}
		$word = trim( $word );
		if ( null === $pick || '' === $word ) {
			return '';
		}
		$url = (string) $pick['url'] . '&k=' . rawurlencode( $word );
		return '' !== $tracking ? View::amazon_tag( $url, $tracking ) : $url;
	}

	/**
	 * Der Filter am Inhalt.
	 *
	 * @param string $content Beitragsinhalt (nach Blöcken und Shortcodes).
	 */
	public static function filter( $content ) {
		if ( ! is_string( $content ) || '' === $content || ! self::active_here() ) {
			return $content;
		}
		$post_id = (int) get_the_ID();
		if ( $post_id < 1 || ! self::allowed( $post_id ) ) {
			return $content;
		}
		$settings = self::settings();
		$scope    = I18n::scope( $post_id, '', '' );
		$tracking = TrackingId::resolve( '', TrackingId::for_post( $post_id ) )['tag'];
		$sig      = md5( $content . '|' . self::version() . '|' . Settings::cache_generation( Settings::all() ) . '|' . $scope['locale'] . '|' . $scope['country'] . '|' . $tracking . '|' . (string) Settings::get( 'disclaimer_position' ) . '|' . ( LinkPreview::enabled() ? 'lp' : '' ) . ( Amp::is_request() ? '|amp' : '' ) ); // AMP (#78): andere Link-Attribute
		$key      = 'affilinode_al_' . $post_id;
		$cached   = get_transient( $key );
		if ( is_array( $cached ) && ( $cached['sig'] ?? '' ) === $sig && isset( $cached['html'] ) ) {
			self::after( (array) ( $cached['shops'] ?? array() ), $scope );
			return (string) $cached['html'];
		}
		$result = self::apply( $content, self::index(), $settings, self::resolver( $post_id, $scope, $tracking, false ) );
		$shops  = array();
		foreach ( $result['links'] as $link ) {
			if ( ! empty( $link['affiliate'] ) ) {
				$shops[] = (string) ( $link['shop'] ?? '' );
			}
		}
		$shops = array_values( array_unique( $shops ) );
		set_transient(
			$key,
			array(
				'sig'   => $sig,
				'html'  => $result['html'],
				'shops' => $shops,
			),
			max( 5 * MINUTE_IN_SECONDS, (int) Settings::get( 'cache_ttl' ) * MINUTE_IN_SECONDS )
		);
		self::after( $shops, $scope );
		return $result['html'];
	}

	/**
	 * Nach dem Verlinken: Affiliate-Hinweis am Ende vormerken (Modus „end“, inkl. Amazon) und die Skripte für
	 * Analytics und Klickstatistik laden – nur bei Affiliate-Links.
	 *
	 * @param string[] $shops Shop-Arten der gesetzten Affiliate-Links.
	 * @param array    $scope I18n::scope().
	 */
	private static function after( array $shops, array $scope ): void {
		if ( ! $shops ) {
			return;
		}
		Disclaimer::context( I18n::texts( $scope ), array_map( static fn( string $type ): array => array( 'shop' => array( 'type' => $type ) ), $shops ) );
		$parts = array();
		if ( Settings::track_clicks() ) {
			$parts[] = 'track';
		}
		if ( BoxStats::enabled() ) {
			$parts[] = 'box-stats';
		}
		if ( LinkPreview::enabled() ) {
			$parts[] = 'link-preview';
		}
		Assets::enqueue_parts( $parts );
	}

	/**
	 * Läuft der Filter hier? Nur im Hauptinhalt einer Einzelansicht im Frontend – nicht im Feed (dort bleibt der Text
	 * ohne Links), nicht in REST-Antworten, nicht im Admin. Abschaltbar mit dem Filter affilinode_autolink_active.
	 */
	private static function active_here(): bool {
		if ( ! self::enabled() ) {
			return false;
		}
		$on = ! is_admin()
			&& ! is_feed()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& is_singular()
			&& in_the_loop()
			&& is_main_query();
		/**
		 * Automatische Verlinkung für diesen Aufruf an- oder abschalten.
		 *
		 * @param bool $on Läuft sie (Einzelansicht, Hauptinhalt, kein Feed)?
		 */
		return (bool) Hooks::filter( 'autolink_active', $on );
	}

	/**
	 * Darf dieser Beitrag verlinkt werden? Beitragstyp gewählt, nicht ausgeschlossen (Feld am Beitrag, Liste der
	 * Beiträge, Kategorien), nicht passwortgeschützt.
	 */
	public static function allowed( int $post_id ): bool {
		$settings = self::settings();
		$type     = (string) get_post_type( $post_id );
		if ( ! in_array( $type, (array) $settings['post_types'], true ) ) {
			return false;
		}
		if ( in_array( $post_id, (array) $settings['exclude_posts'], true ) || self::excluded( $post_id ) || post_password_required( $post_id ) ) {
			return false;
		}
		if ( $settings['exclude_terms'] && is_object_in_taxonomy( $type, 'category' ) && has_category( (array) $settings['exclude_terms'], $post_id ) ) {
			return false;
		}
		return true;
	}

	/** Am Beitrag ausgeschaltet (Seitenleiste bzw. Metabox)? */
	public static function excluded( int $post_id ): bool {
		return $post_id > 0 && function_exists( 'get_post_meta' ) && (bool) get_post_meta( $post_id, self::META, true );
	}

	/**
	 * Ziele auflösen: Produkte (alle in einem Aufruf von /v1/products), Kategorien, Adressen.
	 *
	 * @param array  $scope    I18n::scope().
	 * @param string $tracking Eigene Amazon-Tracking-ID des Beitrags.
	 */
	private static function resolver( int $post_id, array $scope, string $tracking, bool $preview ): callable {
		return static function ( array $targets ) use ( $post_id, $scope, $tracking, $preview ): array {
			$settings   = self::settings();
			$terms      = self::terms();
			$shortcodes = Plugin::instance()->shortcodes();
			$ctx        = $shortcodes->link_context( $scope, self::KIND, $post_id, $tracking );
			$hint       = trim( wp_strip_all_tags( (string) ( $ctx['texts']['disclaimer'] ?? '' ) ) );
			$ids        = array();
			foreach ( array_keys( $targets ) as $target ) {
				if ( str_starts_with( (string) $target, 'p:' ) ) {
					$ids[] = substr( (string) $target, 2 );
				}
			}
			$products = $ids ? (array) ( $shortcodes->repository()->products( array_slice( $ids, 0, 50 ), $scope['locale'], $scope['country'] )['products'] ?? array() ) : array();
			$labels   = array();
			foreach ( $terms['categories'] as $category ) {
				$labels[ (string) ( $category['key'] ?? '' ) ] = $category;
			}
			$out = array();
			foreach ( $targets as $target => $text ) {
				$target = (string) $target;
				$value  = substr( $target, 2 );
				$spec   = match ( substr( $target, 0, 2 ) ) {
					'p:'    => self::product_spec( $products[ $value ] ?? null, $settings, $ctx, $hint, $shortcodes ),
					'c:'    => self::category_spec( $value, (string) $text, $labels[ $value ] ?? array(), $settings, $terms, $ctx, $hint, $scope, $post_id ),
					'u:'    => self::url_spec( $value, $ctx, $hint ),
					default => null,
				};
				$out[ $target ] = $preview ? self::preview_spec( $spec, $target, (string) $text ) : $spec;
			}
			return $out;
		};
	}

	/**
	 * @param array|null $product Rohdaten aus /v1/products.
	 */
	private static function product_spec( ?array $product, array $settings, array $ctx, string $hint, Shortcodes $shortcodes ): ?array {
		if ( null === $product ) {
			return null;
		}
		$item  = $shortcodes->present( $product );
		$offer = self::pick_offer( $item, $settings );
		if ( null === $offer ) {
			return null;
		}
		return array(
			'attrs'     => array( 'class' => 'acp-textlink acp-autolink' ) + View::link_attr_list( $offer, $ctx, $item ) + ( '' !== $hint ? array( 'title' => $hint ) : array() )
				// Mini-Karte bei Zeiger/Fokus (#80), nur an Produkt-Links
				+ ( LinkPreview::enabled() ? LinkPreview::attrs( $item, $offer, (array) ( $ctx['texts'] ?? array() ) ) : array() ),
			'affiliate' => true,
			'shop'      => (string) ( $offer['shop']['type'] ?? '' ),
			'describe'  => trim( (string) ( $item['product']['title'] ?? '' ) . ' → ' . View::shop_name( $offer ) ),
		);
	}

	/**
	 * @param array $category Eintrag aus terms()['categories'] (leer bei unbekanntem Schlüssel).
	 */
	private static function category_spec( string $key, string $text, array $category, array $settings, array $terms, array $ctx, string $hint, array $scope, int $post_id ): ?array {
		$label = trim( (string) ( $category['label'] ?? '' ) );
		$label = '' !== $label ? $label : $text;
		if ( 'amazon' === $settings['category_target'] ) {
			$url = self::amazon_search_url( $terms['amazonSearch'], (string) $scope['country'], $label, (string) ( $ctx['tracking'] ?? '' ) );
			if ( '' === $url ) {
				return null;
			}
			return array(
				'attrs'     => self::external_attrs( $url, $ctx, $hint ),
				'affiliate' => true,
				'shop'      => 'amazon',
				/* translators: %s: search term */
				'describe'  => sprintf( __( 'Amazon search for “%s”', 'affilinode' ), $label ),
			);
		}
		if ( 'page' === $settings['category_target'] ) {
			$url = self::own_page( $key, array_filter( array( $label, (string) ( $category['labelPlural'] ?? '' ), $text ) ), $post_id );
			if ( '' === $url ) {
				return null;
			}
			return array(
				'attrs'     => array(
					'class' => 'acp-autolink acp-autolink--internal',
					'href'  => $url,
				),
				'affiliate' => false,
				'describe'  => $url,
			);
		}
		return null;
	}

	/** Eigenes Schlagwort mit Adresse: eigene Site = interner Link, sonst wie ein Affiliate-Link (rel="sponsored"). */
	private static function url_spec( string $url, array $ctx, string $hint ): ?array {
		$url = self::url( $url );
		if ( '' === $url ) {
			return null;
		}
		if ( self::internal( $url ) ) {
			return array(
				'attrs'     => array(
					'class' => 'acp-autolink acp-autolink--internal',
					'href'  => $url,
				),
				'affiliate' => false,
				'describe'  => $url,
			);
		}
		$amazon = (bool) preg_match( '#^https?://(?:[a-z0-9-]+\.)*amazon\.[a-z.]{2,10}/#i', $url );
		$url    = $amazon && '' !== (string) ( $ctx['tracking'] ?? '' ) ? View::amazon_tag( $url, (string) $ctx['tracking'] ) : $url;
		return array(
			'attrs'     => self::external_attrs( $url, $ctx, $hint ),
			'affiliate' => true,
			'shop'      => $amazon ? 'amazon' : 'other',
			'describe'  => $url,
		);
	}

	/**
	 * Attribute eines Affiliate-Links ohne Angebot (Amazon-Suche, eigene Adresse) – wie View::link_attr_list().
	 *
	 * @return array<string, string>
	 */
	private static function external_attrs( string $url, array $ctx, string $hint ): array {
		$attrs = array(
			'class' => 'acp-textlink acp-autolink',
			'href'  => $url,
			'rel'   => 'sponsored nofollow noopener',
		);
		if ( ! empty( $ctx['new_tab'] ) ) {
			$attrs['target'] = '_blank';
		}
		if ( ! empty( $ctx['box_stats'] ) ) {
			$attrs['data-acp-kind']  = self::KIND;
			$attrs['data-acp-title'] = 'short';
		}
		if ( '' !== $hint ) {
			$attrs['title'] = $hint;
		}
		return $attrs;
	}

	/** Vorschau: <mark> mit dem Ziel im title; ohne Ziel (z. B. kein Angebot) als …--none markiert. */
	private static function preview_spec( ?array $spec, string $target, string $text ): array {
		if ( null === $spec ) {
			return array(
				'none'  => true,
				'attrs' => array(
					'class' => 'acp-autolink-preview acp-autolink-preview--none',
					/* translators: %s: found term */
					'title' => sprintf( __( '“%s” recognised – no link (no offer of the chosen shops, no search or page)', 'affilinode' ), $text ),
				),
			);
		}
		return array(
			'attrs' => array(
				'class' => 'acp-autolink-preview acp-autolink-preview--' . substr( $target, 0, 1 ),
				'title' => (string) ( $spec['describe'] ?? '' ),
			),
		) + $spec;
	}

	/**
	 * Eigene Seite zu einer Kategorie: Kategorie- oder Schlagwort-Archiv bzw. veröffentlichte Seite mit diesem Namen
	 * (Bezeichnung, Mehrzahl, gefundenes Wort). Nie der Beitrag selbst. Filter affilinode_autolink_category_url.
	 *
	 * @param string[] $names Namen in dieser Reihenfolge.
	 */
	private static function own_page( string $key, array $names, int $post_id ): string {
		static $memo = array();
		if ( ! array_key_exists( $key, $memo ) ) {
			$url = '';
			foreach ( $names as $name ) {
				foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
					$term = get_term_by( 'name', $name, $taxonomy );
					if ( $term instanceof \WP_Term ) {
						$link = get_term_link( $term );
						$url  = is_string( $link ) ? $link : '';
						break 2;
					}
				}
				$pages = get_posts(
					array(
						'post_type'      => 'page',
						'post_status'    => 'publish',
						'title'          => $name,
						'posts_per_page' => 1,
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				);
				if ( $pages ) {
					$url = (string) get_permalink( (int) $pages[0] );
					break;
				}
			}
			/**
			 * Adresse der eigenen Seite zu einer Kategorie (automatische Verlinkung, Ziel „eigene Seite“).
			 *
			 * @param string   $url   Gefundene Adresse ('' = keine, dann kein Link).
			 * @param string   $key   Kategorie-Schlüssel von affilinode, z. B. „smartphone“.
			 * @param string[] $names Gesuchte Namen.
			 */
			$memo[ $key ] = (string) Hooks::filter( 'autolink_category_url', $url, $key, $names );
		}
		$url = $memo[ $key ];
		return '' !== $url && untrailingslashit( $url ) !== untrailingslashit( (string) get_permalink( $post_id ) ) ? $url : '';
	}

	private static function internal( string $url ): bool {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return '' !== $home && strtolower( $home ) === strtolower( $host );
	}

	/** Nur http(s)-Adressen. */
	public static function url( string $raw ): string {
		$raw = trim( $raw );
		if ( ! preg_match( '#^https?://[^\s<>"\']+$#i', $raw ) ) {
			return '';
		}
		return function_exists( 'esc_url_raw' ) ? (string) esc_url_raw( $raw, array( 'http', 'https' ) ) : $raw;
	}

	private static function text( string $raw ): string {
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $raw ) : trim( strip_tags( $raw ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback for the self-test without WordPress.
	}

	/**
	 * Beitrags-IDs aus „12, 34“ oder einer Liste.
	 *
	 * @param mixed $raw Eingabe.
	 * @return int[]
	 */
	private static function ids( $raw ): array {
		$parts = is_array( $raw ) ? $raw : preg_split( '/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
		$ids   = array_values( array_unique( array_filter( array_map( 'intval', (array) $parts ), static fn( int $id ): bool => $id > 0 ) ) );
		return array_slice( $ids, 0, 1000 );
	}

	/**
	 * Vorschau für die Einstellungsseite: Beispieltext mit markierten Treffern (ohne Beitrag, ohne Hinweis am Ende).
	 *
	 * @return array{html: string, links: array<int, array>}
	 */
	public static function preview( string $html ): array {
		$scope = I18n::scope( null, '', '' );
		return self::apply( $html, self::index(), self::settings(), self::resolver( 0, $scope, '', true ), true );
	}

	/** Beim Speichern eines Beitrags dessen Cache verwerfen. */
	public static function forget( $post_id ): void {
		if ( (int) $post_id > 0 ) {
			delete_transient( 'affilinode_al_' . (int) $post_id );
		}
	}

	// ─── Ausschluss am Beitrag ───────────────────────────────────────────────────

	public static function register_meta(): void {
		if ( ! function_exists( 'register_post_meta' ) ) {
			return;
		}
		register_post_meta(
			'',
			self::META,
			array(
				'type'          => 'boolean',
				'single'        => true,
				'default'       => false,
				'show_in_rest'  => true,
				'auth_callback' => static fn( $allowed, $meta_key = '', $post_id = 0 ): bool => current_user_can( 'edit_post', (int) $post_id ),
			)
		);
	}

	/** Beitragstyp mit automatischer Verlinkung? */
	private static function covers( string $post_type ): bool {
		return self::enabled() && '' !== $post_type && in_array( $post_type, (array) self::settings()['post_types'], true );
	}

	/** Seitenleiste im Block-Editor (wie TrackingId: über die REST-Meta, braucht „custom-fields“). */
	public static function editor_assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! self::covers( (string) $screen->post_type ) || ! post_type_supports( (string) $screen->post_type, 'custom-fields' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/autolink-editor.js', FILE ),
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-editor', 'wp-edit-post' ),
			VERSION,
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.affilinodeAutolink=' . wp_json_encode(
				array(
					'meta'  => self::META,
					'texts' => self::strings(),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Metabox im klassischen Editor (im Block-Editor übernimmt die Seitenleiste).
	 *
	 * @param string $post_type Beitragstyp.
	 */
	public static function meta_box( $post_type = '' ): void {
		$post_type = (string) $post_type;
		if ( ! self::covers( $post_type ) ) {
			return;
		}
		add_meta_box(
			'acp-autolink',
			self::strings()['title'],
			array( self::class, 'render_meta_box' ),
			$post_type,
			'side',
			'default',
			array( '__back_compat_meta_box' => post_type_supports( $post_type, 'custom-fields' ) )
		);
	}

	/**
	 * @param \WP_Post $post Beitrag.
	 */
	public static function render_meta_box( $post ): void {
		$texts = self::strings();
		wp_nonce_field( self::NONCE, self::NONCE );
		?>
		<p>
			<label>
				<input type="checkbox" name="acp_autolink_off" value="1" <?php checked( self::excluded( (int) $post->ID ) ); ?>>
				<?php echo esc_html( $texts['label'] ); ?>
			</label>
		</p>
		<p class="description"><?php echo esc_html( $texts['help'] ); ?></p>
		<?php
	}

	/**
	 * @param int      $post_id Beitrag.
	 * @param \WP_Post $post    Beitrag.
	 */
	public static function save_meta( $post_id, $post ): void {
		unset( $post );
		// Erst das Recht, dann das Nonce, erst danach wird irgendein weiterer Wert gelesen.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		if ( empty( $_POST['acp_autolink_off'] ) ) {
			delete_post_meta( $post_id, self::META );
			return;
		}
		update_post_meta( $post_id, self::META, true );
	}

	/** Texte für Seitenleiste und Metabox – über PHP übersetzt. */
	private static function strings(): array {
		return array(
			'title' => __( 'affilinode: automatic links', 'affilinode' ),
			'label' => __( 'No automatic links in this post', 'affilinode' ),
			'help'  => __( 'Product and category names in this post are not linked automatically. Text links and boxes you inserted yourself stay as they are.', 'affilinode' ),
		);
	}
}
