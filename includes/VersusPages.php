<?php
/**
 * Vergleichsseiten „A vs B“ (#132): je eingetragenem Paar eine eigene Seite /vergleich/<a>-vs-<b>/ mit der Box
 * [affilinode_versus], Canonical, Breadcrumbs entlang der Kategorie-Hubs und Eintrag in den Sitemaps.
 *
 * Einrichtung: unter Einstellungen → Produktseiten eine WordPress-Seite als „Seite der Vergleiche“ wählen (z. B.
 * „Vergleich“ unter /vergleich/) und unter „Vergleichspaare“ je Zeile zwei oder drei Produkte eintragen
 * („<ID>, <ID>“ oder „<ID> vs <ID>“, optional „| eigene-adresse“). Darunter stehen Vorschläge der API (gleiche
 * Kategorie, ähnlicher Preis, gemeinsam verglichen) zum Übernehmen. Nur eingetragene Paare bekommen eine Seite –
 * keine automatisch erzeugten dünnen Seiten für jede denkbare Kombination.
 *
 * Adressen: Die Adresse eines Paares entsteht aus den Produkttiteln („galaxy-a55-vs-pixel-8a“) bzw. dem eigenen Teil
 * hinter „|“. Unbekannte Adressen ergeben 404. Der Canonical ist immer die saubere Adresse, für WordPress, Yoast SEO
 * und Rank Math. Die Seite selbst zeigt ihren Inhalt und darunter alle Vergleiche nach Kategorie.
 *
 * Breadcrumbs (Breadcrumbs.php): mit Kategorie-Hubs Startseite › Kategorien › … › Smartphones › A vs B, sonst
 * Startseite › Vergleich › A vs B. Sitemaps: über die Anbieter der Kategorie-Hubs (CategoryHubs::sitemap_urls()).
 * Kategorie-Hubs listen die Vergleiche ihrer Kategorie.
 *
 * Titel und Kategorie je Paar kommen aus den Produktdaten (Repository, gecacht); das Verzeichnis der Adressen liegt
 * zusätzlich einen halben Tag als Transient vor (Schlüssel aus Einträgen und Sprache).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class VersusPages {

	/** Abfragevariable mit der Adresse eines Paares. */
	public const VAR = 'affilinode_vs';

	/** Stand der Rewrite-Regel (Seite und Adresse). */
	public const RULES_OPTION = 'affilinode_vs_rules';

	/** Höchstens so viele Paare. */
	public const MAX_PAIRS = 200;

	/** Verzeichnis der Adressen (Transient-Präfix) und seine Lebensdauer. */
	public const INDEX_TRANSIENT = 'affilinode_vs_index_';
	public const INDEX_TTL       = 12 * 3600;

	/** @var array{slug: string, pair: ?array}|null Paar der aktuellen Anfrage. */
	private static ?array $current = null;

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 21 );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'template_redirect', array( self::class, 'template_redirect' ), 5 );
		add_filter( 'redirect_canonical', array( self::class, 'redirect_canonical' ) );
		add_filter( 'the_content', array( self::class, 'content' ), 9 );
		add_filter( 'the_title', array( self::class, 'title' ), 10, 2 );
		add_filter( 'document_title_parts', array( self::class, 'document_title' ) );
		add_filter( 'get_canonical_url', array( self::class, 'canonical' ) );
		add_filter( 'wpseo_canonical', array( self::class, 'canonical' ) );
		add_filter( 'wpseo_opengraph_url', array( self::class, 'canonical' ) );
		add_filter( 'wpseo_title', array( self::class, 'seo_title' ) );
		add_filter( 'wpseo_opengraph_title', array( self::class, 'seo_title' ) );
		add_filter( 'rank_math/frontend/canonical', array( self::class, 'canonical' ) );
		add_filter( 'rank_math/opengraph/url', array( self::class, 'canonical' ) );
		add_filter( 'rank_math/frontend/title', array( self::class, 'seo_title' ) );
	}

	// ─── Einträge (rein, testbar) ───────────────────────────────────────────────

	/**
	 * Paare aus den Einträgen: je Zeile zwei oder drei Kennungen (Komma, Leerzeichen oder „vs“ dazwischen), optional
	 * „| eigene-adresse“. Ungültige Zeilen und doppelte Paare fallen weg; höchstens MAX_PAIRS.
	 *
	 * @return array<int, array{ids: string[], slug: string}>
	 */
	public static function pairs( string $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			$parts = explode( '|', $line, 2 );
			$list  = (string) preg_replace( '/\s+vs\.?\s+|[\s;]+/i', ',', trim( $parts[0] ) );
			$ids   = array_slice( array_values( array_unique( Shortcodes::ids( $list ) ) ), 0, Versus::PRODUCTS['max'] + 1 );
			if ( count( $ids ) < Versus::PRODUCTS['min'] || count( $ids ) > Versus::PRODUCTS['max'] ) {
				continue;
			}
			$key = implode( ',', $ids );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'ids'  => $ids,
				'slug' => self::slugify( (string) ( $parts[1] ?? '' ) ),
			);
			if ( count( $out ) >= self::MAX_PAIRS ) {
				break;
			}
		}
		return $out;
	}

	/** Einträge zum Speichern: je gültigem Paar eine Zeile „a, b | adresse“. */
	public static function clean( string $raw ): string {
		$lines = array();
		foreach ( self::pairs( $raw ) as $pair ) {
			$lines[] = implode( ', ', $pair['ids'] ) . ( '' !== $pair['slug'] ? ' | ' . $pair['slug'] : '' );
		}
		return implode( "\n", $lines );
	}

	/** Teil einer Adresse: Kleinbuchstaben, Ziffern und Bindestriche (Umlaute umschrieben), höchstens 190 Zeichen. */
	public static function slugify( string $text ): string {
		$text = strtolower( trim( $text ) );
		$text = strtr(
			$text,
			array(
				'ä' => 'ae',
				'ö' => 'oe',
				'ü' => 'ue',
				'Ä' => 'ae',
				'Ö' => 'oe',
				'Ü' => 'ue',
				'ß' => 'ss',
			)
		);
		if ( function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		}
		$text = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $text ), '-' );
		return trim( substr( $text, 0, 190 ), '-' );
	}

	/**
	 * Adresse eines Paares aus den Titeln: „Galaxy A55“ und „Pixel 8a“ → galaxy-a55-vs-pixel-8a.
	 *
	 * @param string[] $titles Titel in der Reihenfolge des Paares.
	 */
	public static function slug_of( array $titles ): string {
		return self::slugify( implode( ' vs ', array_map( 'strval', $titles ) ) );
	}

	/**
	 * Verzeichnis der Adressen aus Paaren und Produkten (rein): Adresse => Paar mit Titel, Kennungen, Produktart und
	 * Pfad. Paare mit unbekanntem Produkt fallen weg; doppelte Adressen bekommen -2, -3 …
	 *
	 * @param array<int, array{ids: string[], slug: string}> $pairs    pairs().
	 * @param array<string, array>                            $products Produkte je Kennung (Repository::products()).
	 * @return array<string, array{ids: string[], title: string, titles: string[], type: string, path: string[]}>
	 */
	public static function build_index( array $pairs, array $products ): array {
		$out = array();
		foreach ( $pairs as $pair ) {
			$titles = array();
			$types  = array();
			$path   = array();
			foreach ( $pair['ids'] as $id ) {
				$product = $products[ $id ] ?? null;
				$title   = is_array( $product ) ? trim( (string) ( $product['title'] ?? '' ) ) : '';
				if ( '' === $title ) {
					continue 2;
				}
				$titles[] = $title;
				$types[]  = (string) ( $product['productType']['key'] ?? '' );
				$path     = $path ? $path : array_map( 'strval', (array) ( $product['productType']['path'] ?? array() ) );
			}
			$slug = '' !== $pair['slug'] ? $pair['slug'] : self::slug_of( $titles );
			if ( '' === $slug ) {
				continue;
			}
			$base = $slug;
			for ( $n = 2; isset( $out[ $slug ] ); $n++ ) {
				$slug = $base . '-' . $n;
			}
			$out[ $slug ] = array(
				'ids'    => $pair['ids'],
				'title'  => implode( ' vs. ', $titles ),
				'titles' => $titles,
				// Gemeinsame Produktart: bei gleicher Art diese, sonst die erste (die Breadcrumbs folgen dem Pfad)
				'type'   => count( array_unique( $types ) ) === 1 ? $types[0] : ( $types[0] ?? '' ),
				'path'   => $path,
			);
		}
		return $out;
	}

	/**
	 * Vergleiche nach Kategorie gruppiert (für die Übersicht und die Hubs).
	 *
	 * @param array<string, array> $index build_index().
	 * @param string[]             $types Nur diese Produktarten (leer = alle).
	 * @return array<string, array<int, array{slug: string, title: string}>> Produktart => Einträge (alphabetisch).
	 */
	public static function grouped( array $index, array $types = array() ): array {
		$out = array();
		foreach ( $index as $slug => $entry ) {
			$type = (string) $entry['type'];
			if ( $types && ! in_array( $type, $types, true ) ) {
				continue;
			}
			$out[ $type ][] = array(
				'slug'  => (string) $slug,
				'title' => (string) $entry['title'],
			);
		}
		foreach ( $out as $type => $list ) {
			usort( $list, static fn( array $a, array $b ): int => strnatcasecmp( $a['title'], $b['title'] ) );
			$out[ $type ] = $list;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Vorschläge der API für die Einstellungen und den Generator bereinigen: nur Paare mit Titeln, als Zeile zum
	 * Übernehmen.
	 *
	 * @param array $list versusSuggestion-Einträge.
	 * @return array<int, array{products: array<int, array{id: string, title: string}>, line: string, reasons: string[]}>
	 */
	public static function clean_suggestions( array $list ): array {
		$out = array();
		foreach ( $list as $s ) {
			$products = array();
			foreach ( (array) ( is_array( $s ) ? ( $s['products'] ?? array() ) : array() ) as $p ) {
				$id    = is_array( $p ) ? (string) ( $p['id'] ?? '' ) : '';
				$title = is_array( $p ) ? trim( wp_strip_all_tags( (string) ( $p['title'] ?? '' ) ) ) : '';
				if ( preg_match( '/^[A-Za-z0-9:_.-]{1,80}$/', $id ) && '' !== $title ) {
					$products[] = array(
						'id'    => $id,
						'title' => $title,
					);
				}
			}
			if ( count( $products ) < Versus::PRODUCTS['min'] ) {
				continue;
			}
			$out[] = array(
				'products' => $products,
				'line'     => implode( ', ', array_column( $products, 'id' ) ),
				'reasons'  => array_values( array_filter( array_map( 'strval', (array) ( $s['reasons'] ?? array() ) ), static fn( string $r ): bool => (bool) preg_match( '/^[a-z_]{1,32}$/', $r ) ) ),
			);
		}
		return $out;
	}

	/** Lesbarer Grund eines Vorschlags. */
	public static function reason_label( string $reason ): string {
		return match ( $reason ) {
			'same_type' => __( 'same category', 'affilinode' ),
			'similar_price' => __( 'similar price', 'affilinode' ),
			'similar_specs' => __( 'similar technical data', 'affilinode' ),
			'same_series' => __( 'same series', 'affilinode' ),
			'same_brand' => __( 'same brand', 'affilinode' ),
			'compared_together' => __( 'compared together', 'affilinode' ),
			'popular' => __( 'popular', 'affilinode' ),
			'successor' => __( 'successor', 'affilinode' ),
			'alternative' => __( 'alternative', 'affilinode' ),
			default => '',
		};
	}

	// ─── Seite und Adressen ─────────────────────────────────────────────────────

	/** Gewählte Seite der Vergleiche (0 = keine; nie dieselbe wie die der Kategorie-Hubs). */
	public static function page_id(): int {
		$id = (int) Settings::get( 'versus_page' );
		if ( $id < 1 || ! function_exists( 'get_post' ) || CategoryHubs::page_id() === $id ) {
			return 0;
		}
		$post = get_post( $id );
		return $post && 'page' === $post->post_type && 'publish' === $post->post_status ? $id : 0;
	}

	public static function enabled(): bool {
		return self::page_id() > 0;
	}

	/** Adresse eines Vergleichs ('' = keine Seite gewählt). */
	public static function url( string $slug ): string {
		$page = self::page_id();
		if ( $page < 1 || '' === $slug ) {
			return '';
		}
		$base = (string) get_permalink( $page );
		if ( '' === $base ) {
			return '';
		}
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return add_query_arg( self::VAR, $slug, $base );
		}
		return trailingslashit( $base ) . $slug . '/';
	}

	/** Adresse der Übersicht (die gewählte Seite selbst). */
	public static function overview_url(): string {
		$page = self::page_id();
		return $page > 0 ? (string) get_permalink( $page ) : '';
	}

	/** Rewrite-Regel <seite>/<adresse>/ → Seite mit Abfragevariable (wie CategoryHubs::register()). */
	public static function register(): void {
		$page = self::page_id();
		$uri  = $page > 0 ? (string) get_page_uri( $page ) : '';
		if ( '' !== $uri ) {
			add_rewrite_rule( '^' . preg_quote( $uri, '#' ) . '/([a-z0-9-]{1,190})/?$', 'index.php?page_id=' . $page . '&' . self::VAR . '=$matches[1]', 'top' );
		}
		$signature = '' !== $uri ? $page . '|' . $uri : '';
		if ( (string) get_option( self::RULES_OPTION, '' ) !== $signature ) {
			update_option( self::RULES_OPTION, $signature, true );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * @param string[] $vars Öffentliche Abfragevariablen.
	 * @return string[]
	 */
	public static function query_vars( $vars ): array {
		$vars   = (array) $vars;
		$vars[] = self::VAR;
		return $vars;
	}

	/**
	 * Verzeichnis der Adressen in einer Sprache (gecacht).
	 *
	 * @return array<string, array> build_index().
	 */
	public static function index( string $locale ): array {
		$raw = (string) Settings::get( 'versus_pairs' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$key    = self::INDEX_TRANSIENT . md5( $raw . '|' . $locale );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$pairs = self::pairs( $raw );
		$ids   = array_values( array_unique( array_merge( array(), ...array_column( $pairs, 'ids' ) ) ) );
		$scope = I18n::scope( self::page_id() ?: null );
		$found = $ids ? Plugin::instance()->repository()->products( $ids, $locale, $scope['country'] ) : array(
			'products' => array(),
			'error'    => false,
		);
		$index = self::build_index( $pairs, (array) $found['products'] );
		// Bei einem Fehler der API nicht cachen – der nächste Aufruf versucht es erneut
		if ( empty( $found['error'] ) ) {
			set_transient( $key, $index, self::INDEX_TTL );
		}
		return $index;
	}

	/** Sprache der Seite der Vergleiche. */
	private static function locale(): string {
		return I18n::scope( self::page_id() ?: null )['locale'];
	}

	/**
	 * Vergleich der aktuellen Anfrage: Adresse und Paar (null = unbekannt). Leere Adresse = kein Vergleich (andere
	 * Seite oder die Übersicht).
	 *
	 * @return array{slug: string, pair: ?array}
	 */
	public static function current(): array {
		if ( null !== self::$current ) {
			return self::$current;
		}
		$none = array(
			'slug' => '',
			'pair' => null,
		);
		if ( is_admin() || ! function_exists( 'get_query_var' ) || ! did_action( 'wp' ) ) {
			return $none;
		}
		$page = self::page_id();
		$slug = self::slugify( (string) get_query_var( self::VAR ) );
		if ( $page < 1 || '' === $slug || ! is_page( $page ) ) {
			self::$current = $none;
			return $none;
		}
		$index         = self::index( self::locale() );
		self::$current = array(
			'slug' => $slug,
			'pair' => $index[ $slug ] ?? null,
		);
		return self::$current;
	}

	/** Nur für Tests: ermittelten Vergleich vergessen. */
	public static function reset(): void {
		self::$current = null;
	}

	/** Unbekannte Adresse: 404 statt einer leeren Seite. */
	public static function template_redirect(): void {
		$current = self::current();
		if ( '' === $current['slug'] || null !== $current['pair'] ) {
			return;
		}
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Keine Weiterleitung von /vergleich/a-vs-b/ auf /vergleich/.
	 *
	 * @param string|false $url Ziel der Weiterleitung.
	 * @return string|false
	 */
	public static function redirect_canonical( $url ) {
		return '' !== self::current()['slug'] ? false : $url;
	}

	/**
	 * Inhalt der Seite: beim Vergleich die Box statt des Seitentexts, in der Übersicht der Seitentext und darunter alle
	 * Vergleiche nach Kategorie.
	 *
	 * @param string $content Inhalt.
	 */
	public static function content( $content ): string {
		$content = (string) $content;
		$page    = self::page_id();
		if ( $page < 1 || ! is_page( $page ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$current = self::current();
		if ( null !== $current['pair'] ) {
			return '[' . Versus::TAG . ' ids="' . esc_attr( implode( ',', $current['pair']['ids'] ) ) . '" title="0"]';
		}
		if ( '' !== $current['slug'] ) {
			return $content;
		}
		return $content . "\n\n" . self::overview_html( self::index( self::locale() ), array(), 2 );
	}

	/**
	 * Liste der Vergleiche nach Kategorie (Übersicht der Seite bzw. Abschnitt im Kategorie-Hub).
	 *
	 * @param array<string, array> $index   build_index().
	 * @param string[]             $types   Nur diese Produktarten (leer = alle).
	 * @param int                  $heading Ebene der Überschriften (2 Übersicht, Hub 2).
	 */
	public static function overview_html( array $index, array $types, int $heading ): string {
		$groups = self::grouped( $index, $types );
		if ( ! $groups ) {
			return '';
		}
		$labels = array();
		foreach ( Seo::index( Seo::categories( self::locale() ) ) as $key => $node ) {
			$labels[ (string) $key ] = Seo::label( $node );
		}
		$level = 3 === $heading ? 'h3' : 'h2';
		$html  = '';
		foreach ( $groups as $type => $entries ) {
			$items = '';
			foreach ( $entries as $entry ) {
				$url    = self::url( (string) $entry['slug'] );
				$items .= '<li>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $entry['title'] ) . '</a>' : esc_html( $entry['title'] ) ) . '</li>';
			}
			$label = $labels[ $type ] ?? '';
			/* translators: %s: category in plural, e.g. Smartphones */
			$title = '' !== $label ? sprintf( __( '%s compared', 'affilinode' ), $label ) : __( 'Comparisons', 'affilinode' );
			$html .= '<section class="acp-hub__pages acp-vs-list"><' . $level . ' class="acp-page-heading">' . esc_html( $title ) . '</' . $level . '><ul class="acp-linklist">' . $items . '</ul></section>';
		}
		Seo::enqueue();
		return $html;
	}

	/**
	 * Überschrift der Seite beim Vergleich: „A vs. B“.
	 *
	 * @param string $title   Titel.
	 * @param int    $post_id Beitrag.
	 */
	public static function title( $title, $post_id = 0 ): string {
		$pair = self::current()['pair'];
		if ( null === $pair || (int) $post_id !== self::page_id() ) {
			return (string) $title;
		}
		return esc_html( (string) $pair['title'] );
	}

	/**
	 * @param array $parts Teile des Dokumenttitels.
	 * @return array
	 */
	public static function document_title( $parts ): array {
		$parts = (array) $parts;
		$pair  = self::current()['pair'];
		if ( null !== $pair ) {
			$parts['title'] = (string) $pair['title'];
		}
		return $parts;
	}

	/**
	 * Titel aus Yoast SEO bzw. Rank Math: Name der Seite durch den Vergleich ersetzen (sonst davorsetzen).
	 *
	 * @param string $title Titel des SEO-Plugins.
	 */
	public static function seo_title( $title ): string {
		$title = (string) $title;
		$pair  = self::current()['pair'];
		if ( null === $pair ) {
			return $title;
		}
		$own  = (string) $pair['title'];
		$page = (string) get_post_field( 'post_title', self::page_id(), 'raw' );
		if ( '' !== $page && str_contains( $title, $page ) ) {
			return str_replace( $page, $own, $title );
		}
		return '' !== $title ? $own . ' – ' . $title : $own;
	}

	/**
	 * Canonical eines Vergleichs: immer die saubere Adresse.
	 *
	 * @param string $url Canonical von WordPress bzw. SEO-Plugin.
	 */
	public static function canonical( $url ): string {
		$current = self::current();
		if ( null === $current['pair'] ) {
			return (string) $url;
		}
		$own = self::url( $current['slug'] );
		return '' !== $own ? $own : (string) $url;
	}

	/**
	 * Adressen aller Vergleiche (für die Sitemaps).
	 *
	 * @return string[]
	 */
	public static function sitemap_urls(): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$urls = array();
		foreach ( array_keys( self::index( self::locale() ) ) as $slug ) {
			$url = self::url( (string) $slug );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Abschnitt „Vergleiche“ im Kategorie-Hub: Vergleiche der Kategorie samt Unterkategorien.
	 *
	 * @param string[] $types Schlüssel des Teilbaums.
	 */
	public static function hub_section( array $types ): string {
		if ( ! self::enabled() || ! $types ) {
			return '';
		}
		return self::overview_html( self::index( self::locale() ), $types, 2 );
	}

	/**
	 * Vorschläge unter dem Feld „Vergleichspaare“ (Einstellungen): die besten Paare aus den Produkten dieser Website,
	 * je Zeile zum Kopieren, mit Begründung. Ohne API-Schlüssel nichts.
	 */
	public static function suggestions_html(): string {
		if ( '' === Settings::api_key() && ! Settings::get( 'demo_mode' ) ) {
			return '';
		}
		$scope = I18n::scope( null );
		$list  = self::clean_suggestions(
			Plugin::instance()->repository()->versus_suggestions(
				array(
					'limit' => '10',
					'scope' => 'site',
				),
				$scope['locale'],
				$scope['country']
			)
		);
		if ( ! $list ) {
			return '<p class="description">' . esc_html__( 'No suggestions yet – they appear once this website shows products of the same category.', 'affilinode' ) . '</p>';
		}
		$items = '';
		foreach ( $list as $s ) {
			$why    = array_filter( array_map( array( self::class, 'reason_label' ), $s['reasons'] ) );
			$items .= '<li><code>' . esc_html( $s['line'] ) . '</code> – ' . esc_html( implode( ' vs. ', array_column( $s['products'], 'title' ) ) ) . ( $why ? ' <span class="description">(' . esc_html( implode( ', ', $why ) ) . ')</span>' : '' ) . '</li>';
		}
		return '<p class="description">' . esc_html__( 'Suggestions from the products of this website (copy a line into the field):', 'affilinode' ) . '</p><ul class="acp-vs-suggestions">' . $items . '</ul>';
	}
}
