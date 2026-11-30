<?php
/**
 * Für jedes Produkt eine Produktseite: Abgleich mit dem Änderungs-Feed des Katalogs.
 *
 * Mit „Für jedes Produkt automatisch eine Produktseite anlegen“ liest das Plugin stündlich
 * `GET /v1/catalog/changes` und legt für jedes aktive Produkt, das noch keine Seite hat, eine an: Titel und
 * Auszug aus affilinode, die Kennung als Meta – alles Übrige zeigt die Produktseite zur Laufzeit
 * (ProductPost::content()). Der Knopf „Jetzt abgleichen“ startet denselben Lauf sofort.
 *
 * Regeln:
 * - Vorhandene Seiten gehören dem Redakteur und werden nie überschrieben – auch nicht Titel oder Text.
 * - Eine Seite im Papierkorb gilt als gelöscht: Für das Produkt entsteht keine neue. Ebenso nach dem endgültigen
 *   Löschen (die Kennung merkt sich REMOVED_OPTION).
 * - Seiten, die per ASIN oder EAN (asin:…, gtin:…) verknüpft sind, zählen für ihr Produkt; die Kennungen werden
 *   einmal über /v1/products aufgelöst und gemerkt.
 * - Wird ein Produkt in affilinode gelöscht, wird seine veröffentlichte Seite zum Entwurf – gelöscht wird nichts.
 *
 * Je Lauf höchstens MAX_CHANGES Änderungen; große Kataloge arbeitet der Abgleich über mehrere Läufe ab (Cursor
 * des Feeds, Folgelauf nach einer Minute). Ist der Feed durch, beginnt der nächste Lauf beim letzten `updatedAt`
 * (doppelte Einträge sind laut API möglich und hier unschädlich). Zustand in einer Option ohne Autoload, Sperre
 * gegen parallele Läufe per Transient. Im Multisite läuft alles je Site – wie die übrigen Cron-Jobs des Plugins.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class ProductPagesSync {

	public const OPTION         = 'affilinode_product_pages_sync';
	public const REMOVED_OPTION = 'affilinode_product_pages_removed';
	public const CRON_HOOK      = 'affilinode_product_pages_sync';
	/** Einmaliger Folgelauf, solange der Feed nicht durch ist (auch ohne Automatik nach dem Knopf). */
	public const CONTINUE_HOOK  = 'affilinode_product_pages_continue';
	public const LOCK           = 'affilinode_product_pages_lock';
	public const ACTION         = 'affilinode_product_pages_sync';

	/** Erster Lauf: der ganze Katalog. */
	public const START = '1970-01-01T00:00:00Z';

	/** Höchstens so viele Änderungen je Lauf … */
	public const MAX_CHANGES = 500;

	/** … abgerufen in Seiten dieser Größe (API: 1–1000). */
	public const PAGE = 250;

	/** Produkte je Aufruf von /v1/products (Titel und Kurztext der neuen Seiten, Auflösen von asin:/gtin:). */
	public const BATCH = 20;

	/** Sperre gegen parallele Läufe (Cron und Knopf); fällt nach dieser Zeit von selbst. */
	public const LOCK_TTL = 900;

	/** Gemerkte gelöschte Seiten: die jüngsten so viele. */
	private const REMOVED_MAX = 5000;

	/** @var object|null Datenquelle mit catalog_changes() und products() wie Repository – nur Tests setzen sie. */
	public static ?object $source = null;

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'cron' ) );
		add_action( self::CONTINUE_HOOK, array( self::class, 'continue_run' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( 'before_delete_post', array( self::class, 'forget' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_run' ) );
		}
	}

	/** Automatischer Abgleich an: Produktseiten und „für jedes Produkt“ eingeschaltet. */
	public static function auto(): bool {
		return ProductPost::enabled() && (bool) Settings::get( 'product_pages_auto' );
	}

	/** Stündlich, solange der automatische Abgleich an ist; sonst kein geplanter Lauf. */
	public static function schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( self::auto() && ! $next ) {
			wp_schedule_event( time() + 120, 'hourly', self::CRON_HOOK );
		}
		if ( ! self::auto() && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		if ( ! ProductPost::enabled() && wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_clear_scheduled_hook( self::CONTINUE_HOOK );
		}
	}

	public static function cron(): void {
		if ( self::auto() ) {
			self::follow_up( self::run() );
		}
	}

	/** Folgelauf: weiter, bis der Feed durch ist. */
	public static function continue_run(): void {
		self::follow_up( self::run() );
	}

	/**
	 * Ist der Feed nach einem Lauf noch nicht durch, kommt in einer Minute der nächste – so ist auch ein großer
	 * Katalog in Stunden statt Tagen abgearbeitet. Nach einem Fehler nicht: Dann versucht es erst der stündliche
	 * Lauf (bzw. der Knopf) wieder.
	 *
	 * @param array<string, mixed> $state Ergebnis von run().
	 */
	private static function follow_up( array $state ): void {
		if (
			ProductPost::enabled()
			&& empty( $state['complete'] )
			&& empty( $state['locked'] )
			&& '' === (string) $state['last_error']
			&& (int) $state['last_run'] > 0
			&& ! wp_next_scheduled( self::CONTINUE_HOOK )
		) {
			wp_schedule_single_event( time() + 60, self::CONTINUE_HOOK );
		}
	}

	// ─── Zustand ─────────────────────────────────────────────────────────────────

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			// Position im Feed: since gilt, solange kein Cursor da ist
			'since'      => self::START,
			'cursor'     => '',
			// Größter updatedAt des laufenden Durchgangs und die Produkte mit genau diesem Zeitpunkt
			'high'       => '',
			'high_ids'   => array(),
			// Produkte mit updatedAt = since aus dem vorigen Durchgang (kommen wegen „>= since“ noch einmal)
			'edge'       => array(),
			'complete'   => false,
			'created'    => 0,
			'skipped'    => 0,
			'drafted'    => 0,
			'last'       => array(
				'created' => 0,
				'skipped' => 0,
				'drafted' => 0,
			),
			'last_run'   => 0,
			'last_error' => '',
			// asin:…/gtin:… vorhandener Seiten → zentrale ID
			'aliases'    => array(),
			// Für welchen API-Zugang der Stand gilt (neuer Schlüssel = neuer Katalog = von vorn)
			'key'        => '',
		);
	}

	/** @return array<string, mixed> */
	public static function state(): array {
		$stored = get_option( self::OPTION, array() );
		$state  = array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
		if ( self::fingerprint() !== $state['key'] ) {
			$state        = self::defaults();
			$state['key'] = self::fingerprint();
		}
		return $state;
	}

	private static function save( array $state ): void {
		update_option( self::OPTION, array_intersect_key( $state, self::defaults() ), false );
	}

	private static function fingerprint(): string {
		return substr( md5( Settings::api_key() . '|' . ( Settings::get( 'demo_mode' ) ? 'demo' : '' ) ), 0, 10 );
	}

	/**
	 * Gelöschte Produktseiten: Kennung → Zeitpunkt. Eigene Option, damit Löschen während eines Laufs nichts
	 * überschreibt.
	 *
	 * @return array<string, int>
	 */
	public static function removed(): array {
		$removed = get_option( self::REMOVED_OPTION, array() );
		return is_array( $removed ) ? $removed : array();
	}

	/**
	 * Eine Produktseite wird endgültig gelöscht: ihr Produkt bekommt keine automatische Seite mehr.
	 *
	 * @param int $post_id Beitrag.
	 */
	public static function forget( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ProductPost::TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		$product = ProductPost::product_id( $post_id );
		if ( '' === $product ) {
			return;
		}
		$removed             = self::removed();
		$removed[ $product ] = time();
		if ( count( $removed ) > self::REMOVED_MAX ) {
			asort( $removed );
			$removed = array_slice( $removed, -self::REMOVED_MAX, null, true );
		}
		update_option( self::REMOVED_OPTION, $removed, false );
	}

	// ─── Abgleich ────────────────────────────────────────────────────────────────

	/**
	 * Einen Lauf ausführen (Cron oder Knopf). Nur mit eingeschalteten Produktseiten; läuft schon einer, passiert
	 * nichts (`locked` im Ergebnis).
	 *
	 * @return array<string, mixed> Zustand nach dem Lauf.
	 */
	public static function run(): array {
		$state = self::state();
		if ( ! ProductPost::enabled() ) {
			return $state;
		}
		if ( get_transient( self::LOCK ) ) {
			return array( 'locked' => true ) + $state;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );
		try {
			$state = self::work( $state );
			self::save( $state );
		} finally {
			delete_transient( self::LOCK );
		}
		return $state;
	}

	/**
	 * @param array<string, mixed> $state Zustand vor dem Lauf.
	 * @return array<string, mixed>
	 */
	private static function work( array $state ): array {
		$source              = self::$source ?? Plugin::instance()->repository();
		$scope               = self::scope();
		$run                 = array(
			'created' => 0,
			'skipped' => 0,
			'drafted' => 0,
		);
		$state['last_run']   = time();
		$state['last_error'] = '';

		// Vorhandene Seiten (auch Entwürfe und Papierkorb) und gelöschte, jeweils nach zentraler Produkt-ID.
		$pages   = self::pages();
		$removed = array_map( 'strval', array_keys( self::removed() ) );
		$aliases = self::aliases( array_merge( array_keys( $pages ), $removed ), (array) $state['aliases'], $source, $scope );
		if ( null === $aliases ) {
			$state['last_error'] = __( 'Product data could not be loaded (API unreachable or not configured).', 'affilinode' );
			$state['last']       = $run;
			return $state;
		}
		$state['aliases'] = $aliases;
		$by_product       = array();
		foreach ( $pages as $key => $list ) {
			$central = self::central( (string) $key, $aliases );
			if ( '' !== $central ) {
				$by_product[ $central ] = array_merge( $by_product[ $central ] ?? array(), $list );
			}
		}
		$gone = array();
		foreach ( $removed as $key ) {
			$central = self::central( $key, $aliases );
			if ( '' !== $central ) {
				$gone[ $central ] = true;
			}
		}

		$budget = self::MAX_CHANGES;
		while ( $budget > 0 ) {
			$response = $source->catalog_changes( (string) $state['since'], (string) $state['cursor'], min( self::PAGE, $budget ) );
			if ( empty( $response['ok'] ) ) {
				$state['last_error'] = '' !== (string) ( $response['error'] ?? '' ) ? (string) $response['error'] : __( 'The request failed.', 'affilinode' );
				break;
			}
			$items = array_values( array_filter( (array) ( $response['data']['items'] ?? array() ), 'is_array' ) );
			$next  = (string) ( $response['data']['nextCursor'] ?? '' );

			$error = self::apply( $items, $state, $by_product, $gone, $run, $source, $scope );
			if ( '' !== $error ) {
				// Cursor bleibt stehen: Der nächste Lauf holt dieselbe Seite noch einmal (schon Angelegtes wird übersprungen).
				$state['last_error'] = $error;
				break;
			}

			foreach ( $items as $item ) {
				$updated = (string) ( $item['updatedAt'] ?? '' );
				$id      = (string) ( $item['id'] ?? '' );
				if ( $updated > (string) $state['high'] ) {
					$state['high']     = $updated;
					$state['high_ids'] = array( $id );
				} elseif ( $updated === $state['high'] ) {
					$state['high_ids'][] = $id;
				}
			}
			$budget -= count( $items );

			if ( '' === $next ) {
				// Durchgang fertig: Der nächste beginnt beim letzten Zeitpunkt.
				if ( '' !== (string) $state['high'] ) {
					$state['since'] = $state['high'];
					$state['edge']  = array_values( array_unique( $state['high_ids'] ) );
				}
				$state['cursor']   = '';
				$state['high']     = '';
				$state['high_ids'] = array();
				$state['complete'] = true;
				break;
			}
			$state['cursor']   = $next;
			$state['complete'] = false;
			if ( ! $items ) {
				break;
			}
		}

		foreach ( $run as $key => $count ) {
			$state[ $key ] = (int) $state[ $key ] + $count;
		}
		$state['last'] = $run;
		return $state;
	}

	/**
	 * Eine Seite des Feeds anwenden: gelöschte Produkte → Entwurf, aktive ohne Seite → neue Seite.
	 *
	 * @param array<int, array>    $items      Änderungen.
	 * @param array<string, mixed> $state      Zustand (edge, since).
	 * @param array<string, array> $by_product Vorhandene Seiten nach Produkt – wird fortgeschrieben.
	 * @param array<string, true>  $gone       Produkte, deren Seite gelöscht wurde.
	 * @param array<string, int>   $run        Zähler dieses Laufs.
	 * @param object               $source     Datenquelle.
	 * @param array                $scope      Sprache und Land.
	 * @return string Fehler ('' = alles angewendet).
	 */
	private static function apply( array $items, array $state, array &$by_product, array $gone, array &$run, object $source, array $scope ): string {
		$create = array();
		$draft  = array();
		foreach ( $items as $item ) {
			$id = ProductPost::clean_id( (string) ( $item['id'] ?? '' ) );
			if ( '' === $id ) {
				continue;
			}
			// Schon im vorigen Durchgang verarbeitet (der Feed liefert updatedAt >= since).
			if ( (string) ( $item['updatedAt'] ?? '' ) === (string) $state['since'] && in_array( $id, (array) $state['edge'], true ) ) {
				continue;
			}
			// Spätere Einträge gewinnen: gelöscht und wieder da, oder umgekehrt.
			if ( ! empty( $item['deleted'] ) ) {
				unset( $create[ $id ] );
				$draft[ $id ] = true;
				continue;
			}
			unset( $draft[ $id ] );
			// Produktart vorhandener Seiten nachführen (Kategorie-Hubs, #116) – schreibt nur bei Änderung.
			$type = Seo::clean_key( (string) ( $item['productTypeKey'] ?? '' ) );
			if ( '' !== $type ) {
				foreach ( $by_product[ $id ] ?? array() as $page ) {
					if ( (string) get_post_meta( (int) $page['id'], ProductPost::TYPE_META, true ) !== $type ) {
						update_post_meta( (int) $page['id'], ProductPost::TYPE_META, $type );
					}
				}
			}
			if ( 'active' === ( $item['activityState'] ?? '' ) ) {
				$create[ $id ] = true;
			} else {
				unset( $create[ $id ] );
			}
		}

		// Gelöschte Produkte: veröffentlichte Seiten werden Entwürfe, nichts wird gelöscht.
		foreach ( array_keys( $draft ) as $id ) {
			foreach ( $by_product[ $id ] ?? array() as $index => $page ) {
				if ( 'publish' !== $page['status'] ) {
					continue;
				}
				$updated = wp_update_post(
					array(
						'ID'          => $page['id'],
						'post_status' => 'draft',
					),
					true
				);
				if ( ! is_wp_error( $updated ) && $updated ) {
					$by_product[ $id ][ $index ]['status'] = 'draft';
					++$run['drafted'];
				}
			}
		}

		/*
		 * Aktive Produkte ohne Seite. Eine Seite im Papierkorb oder eine gelöschte zählt als „nicht gewünscht“.
		 * Mehrsprachig (Polylang/WPML, #126): je Sprache eine Seite – Titel und Auszug in dieser Sprache, die Seiten
		 * als Übersetzungen verknüpft. Eine Seite ohne Sprache zählt für die Standardsprache.
		 */
		$languages = self::languages();
		$fallback  = Multilingual::default_slug();
		$new       = array();
		foreach ( array_keys( $create ) as $id ) {
			if ( isset( $gone[ $id ] ) ) {
				++$run['skipped'];
				continue;
			}
			$have = array();
			foreach ( $by_product[ $id ] ?? array() as $page ) {
				$have[ '' !== (string) ( $page['lang'] ?? '' ) ? (string) $page['lang'] : $fallback ] = true;
			}
			$missing = $languages ? array_values( array_diff( array_keys( $languages ), array_keys( $have ) ) ) : ( $have ? array() : array( '' ) );
			if ( ! $missing ) {
				++$run['skipped'];
				continue;
			}
			foreach ( $missing as $slug ) {
				$new[ $slug ][] = (string) $id;
			}
		}
		$status = 'publish' === Settings::get( 'product_pages_status' ) ? 'publish' : 'draft';
		foreach ( $new as $slug => $ids ) {
			$slug  = (string) $slug;
			$target = '' !== $slug ? $languages[ $slug ] : $scope;
			foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
				$result = $source->products( $chunk, $target['locale'], $target['country'] );
				if ( ! empty( $result['error'] ) ) {
					return __( 'Product data could not be loaded (API unreachable or not configured).', 'affilinode' );
				}
				foreach ( $chunk as $id ) {
					$product = $result['products'][ $id ] ?? null;
					if ( ! is_array( $product ) ) {
						continue; // Nicht (mehr) zu finden – nichts anzulegen.
					}
					$post_id = self::create( $id, $product, $status, $slug );
					if ( $post_id < 1 ) {
						return __( 'A product page could not be created.', 'affilinode' );
					}
					$by_product[ $id ][] = array(
						'id'     => $post_id,
						'status' => $status,
						'lang'   => $slug,
					);
					++$run['created'];
					if ( '' !== $slug ) {
						self::link( $by_product[ $id ], $fallback );
					}
				}
			}
		}
		return '';
	}

	/**
	 * Sprachen für die Produktseiten: Kürzel → Locale (BCP 47) und Standard-Land dieser Sprache. Leer ohne Polylang
	 * bzw. WPML oder mit nur einer Sprache – dann eine Seite je Produkt wie bisher.
	 *
	 * @return array<string, array{locale: string, country: string}>
	 */
	private static function languages(): array {
		if ( ! Multilingual::per_post() ) {
			return array();
		}
		$out = array();
		foreach ( Multilingual::languages() as $language ) {
			$scope                     = I18n::scope( null, $language['locale'] );
			$out[ $language['slug'] ] = array(
				'locale'  => (string) $scope['locale'],
				'country' => (string) $scope['country'],
			);
		}
		return count( $out ) > 1 ? $out : array();
	}

	/**
	 * Seiten eines Produkts als Übersetzungen verknüpfen: vorhandene Verknüpfungen der ersten Seite bleiben, neue
	 * Sprachen kommen dazu (je Sprache die erste Seite).
	 *
	 * @param array<int, array{id: int, status: string, lang?: string}> $pages Seiten des Produkts.
	 */
	private static function link( array $pages, string $fallback ): void {
		if ( count( $pages ) < 2 ) {
			return;
		}
		$map = Multilingual::translations( (int) $pages[0]['id'], ProductPost::TYPE );
		foreach ( $pages as $page ) {
			if ( 'trash' === $page['status'] ) {
				continue;
			}
			$slug = '' !== (string) ( $page['lang'] ?? '' ) ? (string) $page['lang'] : $fallback;
			if ( '' !== $slug && ! isset( $map[ $slug ] ) ) {
				$map[ $slug ] = (int) $page['id'];
				if ( '' === (string) ( $page['lang'] ?? '' ) ) {
					// Seite aus der Zeit vor der Mehrsprachigkeit: Polylang/WPML verknüpfen nur Beiträge mit Sprache
					Multilingual::set_language( (int) $page['id'], $slug, ProductPost::TYPE );
				}
			}
		}
		Multilingual::link( $map, ProductPost::TYPE );
	}

	/**
	 * Neue Produktseite: Titel und Auszug aus affilinode, die Kennung als Meta. Der Inhalt bleibt leer – dort
	 * schreibt der Redakteur, wenn er will; Box, Beschreibung und Angebote kommen zur Laufzeit dazu.
	 *
	 * @param array  $product Produkt der API (in der Sprache der Seite).
	 * @param string $lang    Sprachkürzel (Polylang/WPML, #126); '' = einsprachig.
	 * @return int Beitrag (0 = fehlgeschlagen).
	 */
	private static function create( string $id, array $product, string $status, string $lang = '' ): int {
		$title   = sanitize_text_field( (string) ( $product['title'] ?? '' ) );
		$excerpt = sanitize_textarea_field( wp_strip_all_tags( (string) ( $product['texts']['short'] ?? '' ) ) );
		$post_id = wp_insert_post(
			array(
				'post_type'    => ProductPost::TYPE,
				'post_status'  => $status,
				'post_title'   => '' !== $title ? $title : $id,
				'post_excerpt' => $excerpt,
				'post_content' => '',
				'meta_input'   => array_filter(
					array(
						ProductPost::META      => $id,
						// Produktart und zentrale ID für Kategorie-Hubs und Verweise zwischen Produktseiten (#116)
						ProductPost::TYPE_META => (string) ( $product['productType']['key'] ?? '' ),
						ProductPost::REF_META  => ProductPost::clean_id( (string) ( $product['id'] ?? '' ) ),
					),
					static fn( string $value ): bool => '' !== $value
				),
			),
			true
		);
		if ( is_wp_error( $post_id ) || (int) $post_id < 1 ) {
			return 0;
		}
		Multilingual::set_language( (int) $post_id, $lang, ProductPost::TYPE );
		return (int) $post_id;
	}

	/**
	 * Alle Produktseiten mit Kennung, gleich welcher Status (auch Papierkorb): Kennung → Seiten. Eine Abfrage statt
	 * einer je Produkt – bei tausenden Seiten der Unterschied zwischen Sekunden und Minuten.
	 *
	 * @return array<string, array<int, array{id: int, status: string}>>
	 */
	public static function pages(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One query for all product pages of the site (background job); WP_Query would need one meta query per product.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.ID AS id, p.post_status AS status, m.meta_value AS product FROM %i p INNER JOIN %i m ON m.post_id = p.ID WHERE p.post_type = %s AND m.meta_key = %s',
				$wpdb->posts,
				$wpdb->postmeta,
				ProductPost::TYPE,
				ProductPost::META
			),
			ARRAY_A
		);
		$rows = array_values(
			array_filter(
				(array) $rows,
				static fn( $row ): bool => '' !== ProductPost::clean_id( (string) ( $row['product'] ?? '' ) ) && 'auto-draft' !== ( $row['status'] ?? '' )
			)
		);
		// Mehrsprachig (#126): Sprache je Seite, für alle Seiten auf einmal
		$langs = Multilingual::per_post() ? Multilingual::post_languages( array_map( static fn( $row ): int => (int) $row['id'], $rows ), ProductPost::TYPE ) : array();
		$out   = array();
		foreach ( $rows as $row ) {
			$page = array(
				'id'     => (int) $row['id'],
				'status' => (string) $row['status'],
			);
			if ( $langs ) {
				$page['lang'] = (string) ( $langs[ (int) $row['id'] ] ?? '' );
			}
			$out[ ProductPost::clean_id( (string) $row['product'] ) ][] = $page;
		}
		return $out;
	}

	/**
	 * Kennungen mit Präfix (asin:…, gtin:…) auf zentrale IDs abbilden. Bekannte kommen aus dem Zustand, neue werden
	 * in Paketen über /v1/products aufgelöst; nicht gefundene bleiben außen vor (beim nächsten Lauf neuer Versuch).
	 *
	 * @param string[]              $keys   Kennungen vorhandener bzw. gelöschter Seiten.
	 * @param array<string, string> $known  Bisher aufgelöste.
	 * @param object                $source Datenquelle.
	 * @param array                 $scope  Sprache und Land.
	 * @return array<string, string>|null null = API nicht erreichbar.
	 */
	private static function aliases( array $keys, array $known, object $source, array $scope ): ?array {
		$aliases = array();
		$todo    = array();
		foreach ( array_unique( array_map( 'strval', $keys ) ) as $key ) {
			if ( ! str_contains( $key, ':' ) ) {
				continue;
			}
			if ( '' !== (string) ( $known[ $key ] ?? '' ) ) {
				$aliases[ $key ] = (string) $known[ $key ];
			} else {
				$todo[] = $key;
			}
		}
		foreach ( array_chunk( $todo, self::BATCH ) as $chunk ) {
			$result = $source->products( $chunk, $scope['locale'], $scope['country'] );
			if ( ! empty( $result['error'] ) ) {
				return null;
			}
			foreach ( $chunk as $key ) {
				$central = (string) ( $result['products'][ $key ]['id'] ?? '' );
				if ( '' !== $central ) {
					$aliases[ $key ] = $central;
				}
			}
		}
		return $aliases;
	}

	/**
	 * @param array<string, string> $aliases Kennung → zentrale ID.
	 */
	private static function central( string $key, array $aliases ): string {
		return str_contains( $key, ':' ) ? (string) ( $aliases[ $key ] ?? '' ) : $key;
	}

	/**
	 * Standardsprache und -land der Site – auch wenn ein Admin mit englischer Oberfläche den Knopf drückt.
	 *
	 * @return array{locale: string, country: string}
	 */
	private static function scope(): array {
		$scope = I18n::scope( null, str_replace( '_', '-', (string) get_locale() ) );
		return array(
			'locale'  => (string) $scope['locale'],
			'country' => (string) $scope['country'],
		);
	}

	// ─── Admin ───────────────────────────────────────────────────────────────────

	/** „Jetzt abgleichen“ bzw. „Produktseiten für alle Produkte anlegen“. */
	public static function handle_run(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$state = self::run();
		self::follow_up( $state );
		$back  = isset( $_POST['back'] ) && 'products' === sanitize_key( wp_unslash( $_POST['back'] ) )
			? admin_url( 'admin.php?page=' . Menu::SLUG )
			: admin_url( 'admin.php?page=' . Admin::SLUG ) . '#acp-sec-products';
		wp_safe_redirect( add_query_arg( 'acp_synced', empty( $state['locked'] ) ? '1' : 'locked', $back ) );
		exit;
	}

	/**
	 * Stand des Abgleichs für Einstellungen und Produktliste.
	 *
	 * @param string $form Formular des Knopfs (id): leer = eigenes Formular drumherum, sonst nur der Knopf mit
	 *                     form="…" (in den Einstellungen steckt er im Einstellungsformular).
	 * @param string $back Wohin danach: settings|products.
	 */
	public static function print_status( string $back, string $form = '' ): void {
		$state  = self::state();
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$synced = isset( $_GET['acp_synced'] ) ? sanitize_key( wp_unslash( $_GET['acp_synced'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects a notice.
		?>
		<div class="acp-sync">
			<?php if ( 'locked' === $synced ) : ?>
				<div class="notice is-dismissible notice-warning inline"><p><?php esc_html_e( 'A synchronisation is already running. Please try again in a few minutes.', 'affilinode' ); ?></p></div>
			<?php elseif ( '1' === $synced && '' === (string) $state['last_error'] ) : ?>
				<div class="notice is-dismissible notice-success inline"><p><?php echo esc_html( self::run_summary( (array) $state['last'] ) ); ?></p></div>
			<?php endif; ?>
			<p class="description">
				<?php
				if ( (int) $state['last_run'] > 0 ) {
					/* translators: 1: date and time, 2: summary of the run */
					echo esc_html( sprintf( __( 'Last synchronisation: %1$s – %2$s', 'affilinode' ), wp_date( $format, (int) $state['last_run'] ), self::run_summary( (array) $state['last'] ) ) );
					echo '<br>';
					/* translators: 1: number of pages created, 2: number of pages set to draft */
					echo esc_html( sprintf( __( 'So far %1$s product pages created, %2$s set to draft.', 'affilinode' ), number_format_i18n( (int) $state['created'] ), number_format_i18n( (int) $state['drafted'] ) ) );
					echo '<br>';
					echo esc_html(
						$state['complete']
							? __( 'All catalogue changes are processed; new products follow with the next run.', 'affilinode' )
							: __( 'Not all products are processed yet – the synchronisation continues in the background.', 'affilinode' )
					);
				} else {
					esc_html_e( 'Not synchronised yet.', 'affilinode' );
				}
				if ( '' !== (string) $state['last_error'] ) {
					/* translators: %s: error message */
					echo '<br><strong>' . esc_html( sprintf( __( 'Last error: %s', 'affilinode' ), (string) $state['last_error'] ) ) . '</strong>';
				}
				?>
			</p>
			<?php if ( '' === $form ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php self::hidden_fields( $back ); ?>
					<?php submit_button( __( 'Create product pages for all products', 'affilinode' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php else : ?>
				<p><button type="submit" class="button" form="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Synchronise now', 'affilinode' ); ?></button></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Eigenes Formular für den Knopf in den Einstellungen – außerhalb des Einstellungsformulars (Formulare lassen
	 * sich nicht verschachteln).
	 */
	public static function print_form( string $id ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $id ); ?>" hidden>
			<?php self::hidden_fields( 'settings' ); ?>
		</form>
		<?php
	}

	private static function hidden_fields( string $back ): void {
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<input type="hidden" name="back" value="<?php echo esc_attr( $back ); ?>">
		<?php
		wp_nonce_field( self::ACTION, '_wpnonce', true );
	}

	/**
	 * @param array<string, int> $run Zähler eines Laufs.
	 */
	public static function run_summary( array $run ): string {
		/* translators: 1: pages created, 2: products that already had a page, 3: pages set to draft */
		return sprintf( __( '%1$s created, %2$s already there, %3$s set to draft.', 'affilinode' ), number_format_i18n( (int) ( $run['created'] ?? 0 ) ), number_format_i18n( (int) ( $run['skipped'] ?? 0 ) ), number_format_i18n( (int) ( $run['drafted'] ?? 0 ) ) );
	}
}
