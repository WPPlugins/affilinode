<?php
/**
 * Migration vom Affiliate Toolkit: reine Umwandlung der ATKP-Post-Meta in die Nutzlast für
 * POST /v1/migration/atkp (ohne WordPress-Aufrufe, damit bin/atkp-migration-test.php sie prüfen kann).
 *
 * Gelesen werden ausschließlich die Schlüssel aus PRODUCT_META, LIST_META und SHOP_META. Zugangsdaten der ATKP-Shops
 * (Access-Keys, Secrets, Creators-Zugang, Feed-URL mit API-Key, Tracking-IDs) werden weder gelesen noch übertragen –
 * von der Feed-URL wird nur per SQL geprüft, ob sie gesetzt ist.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AtkpMigration {

	/** Serverseitige Obergrenze je Aufruf (ATKP_MIGRATION_MAX_ITEMS) */
	public const MAX_ITEMS = 100;

	/** Standard-Häppchengröße (Filter affilinode_atkp_batch_size) */
	public const BATCH_SIZE = 50;

	/** Häppchengröße, wenn die Beschreibungen der Produkt-Beiträge mitgehen (Body-Limit des Servers 2 MiB) */
	public const CONTENT_BATCH_SIZE = 25;

	/** Zähler der übernommenen Beschreibungen in der Serverantwort */
	public const TEXT_COUNTERS = array( 'textsImported', 'textsSkipped', 'textsTooShort' );

	/** Zähler der übernommenen Bewertungen in der Serverantwort */
	public const REVIEW_COUNTERS = array( 'reviewsImported', 'reviewsSkipped', 'proConsImported', 'proConsSkipped' );

	public const PRODUCT_TYPE = 'atkp_product';
	public const LIST_TYPE    = 'atkp_list';
	public const SHOP_TYPE    = 'atkp_shop';

	/**
	 * Angebots-Slots eines Produkts. Das Affiliate Toolkit speichert bis zu zehn (ATKP_FILTER_COUNT = 10):
	 * atkp_product_asin, _asin_2 … _asin_10 mit je _asintype und _shopid.
	 */
	public const PRODUCT_SLOTS = 10;

	/** Einzige gelesene Produkt-Meta-Schlüssel. */
	public const PRODUCT_META = array(
		'atkp_product_asin',
		'atkp_product_asintype',
		'atkp_product_shopid',
		'atkp_product_asin_2',
		'atkp_product_asintype_2',
		'atkp_product_shopid_2',
		'atkp_product_asin_3',
		'atkp_product_asintype_3',
		'atkp_product_shopid_3',
		'atkp_product_asin_4',
		'atkp_product_asintype_4',
		'atkp_product_shopid_4',
		'atkp_product_asin_5',
		'atkp_product_asintype_5',
		'atkp_product_shopid_5',
		'atkp_product_asin_6',
		'atkp_product_asintype_6',
		'atkp_product_shopid_6',
		'atkp_product_asin_7',
		'atkp_product_asintype_7',
		'atkp_product_shopid_7',
		'atkp_product_asin_8',
		'atkp_product_asintype_8',
		'atkp_product_shopid_8',
		'atkp_product_asin_9',
		'atkp_product_asintype_9',
		'atkp_product_shopid_9',
		'atkp_product_asin_10',
		'atkp_product_asintype_10',
		'atkp_product_shopid_10',
		'atkp_product_ean',
		'atkp_product_gtin',
		'atkp_product_isbn',
		'atkp_product_title',
		'ATKP_current_imageurl',
		// Eigene Bewertung: Pro/Contra, Testnote, Testergebnis, Testdatum, Badge, Rezensionstext (AtkpReview)
		...AtkpReview::META,
	);

	/**
	 * Einzige gelesene Listen-Meta-Schlüssel. atkp_list_shopid entscheidet über die Art: leer = manuelle Liste
	 * (atkp_list_products), sonst dynamisch (Quelle atkp_list_source als Zahl; das Ergebnis steht in der Tabelle
	 * {Präfix}atkp_lists, siehe AtkpListTable).
	 */
	public const LIST_META = array(
		'atkp_list_source',
		'atkp_list_products',
		'atkp_list_search_keyword',
		'atkp_list_search_department',
		'atkp_list_search_limit',
		'atkp_list_count',
		'atkp_list_shopid',
		'atkp_list_node_id',
		'atkp_list_search_orderby',
		'atkp_list_extendedsearch_limit',
	);

	/** Quellen dynamischer Listen (atkp_list_source, models/atkp_list_source_type.php des Affiliate Toolkit). */
	public const SOURCE_BESTSELLER   = 10;
	public const SOURCE_NEWRELEASES  = 11;
	public const SOURCE_SEARCH       = 20;
	public const SOURCE_EXTENDEDSEARCH = 30;

	/** Zähler der Listen-Hinweise (Schlüssel von list_notes). */
	public const LIST_NOTES = array( 'listsDynamic', 'listsEmpty', 'listsCut', 'listsMissing' );

	/** Einzige gelesene Shop-Meta-Schlüssel (Werte). atkp_shop_feedurl nur als Ja/Nein per SQL. */
	public const SHOP_META = array( 'atkp_shop_programid', 'atkp_shop_shopid' );

	/** Kennung wie im Kompatibilitätsmodus: "<Blog-ID>:<Post-ID>" im Multisite, sonst "<Post-ID>". */
	public static function legacy_id( ?int $blog_id, int $post_id ): string {
		return $blog_id ? $blog_id . ':' . $post_id : (string) $post_id;
	}

	/**
	 * Shop-Typ: Datenfeed, wenn eine Feed-URL oder programid gesetzt ist, sonst Shop-API (Amazon).
	 *
	 * @param array{has_feed?: mixed, programid?: mixed} $shop Zeile aus der Shop-Abfrage.
	 */
	public static function shop_type( array $shop ): string {
		$programid = trim( (string) ( $shop['programid'] ?? '' ) );
		return ! empty( $shop['has_feed'] ) || '' !== $programid ? 'datafeed' : 'api';
	}

	/**
	 * Shops für die Zuordnung: Post-ID → Typ, programid (nur Datenfeed), Eltern-Shop.
	 *
	 * @param array<int, array{ID?: mixed, id?: mixed, has_feed?: mixed, programid?: mixed, parent?: mixed, post_title?: mixed, post_status?: mixed}> $rows Zeilen der Shop-Abfrage.
	 * @return array<int, array{type: string, programid: ?string, parent: int, title: string, trashed: bool, website: ?string}>
	 */
	public static function shops( array $rows ): array {
		$shops = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? $row['id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$type         = self::shop_type( $row );
			$programid    = trim( (string) ( $row['programid'] ?? '' ) );
			$shops[ $id ] = array(
				'type'      => $type,
				'programid' => 'datafeed' === $type && '' !== $programid ? substr( $programid, 0, 40 ) : null,
				'parent'    => (int) ( $row['parent'] ?? 0 ),
				'title'     => (string) ( $row['post_title'] ?? '' ),
				'trashed'   => 'trash' === ( $row['post_status'] ?? '' ),
				// Amazon-Marktplatz des Shops (atkp_shop_access_website, z. B. „de“ oder „com“) – damit der Server
				// ASINs anderer Marktplätze (amazon.com in Slot 2) als eigene Kennung übernehmen kann.
				'website'   => 'api' === $type && '' !== trim( (string) ( $row['website'] ?? '' ) ) ? substr( trim( (string) $row['website'] ), 0, 80 ) : null,
			);
		}
		// Unter-Shops ohne eigene Angabe erben den Marktplatz des Eltern-Shops
		foreach ( $shops as $id => $shop ) {
			if ( null === $shop['website'] && 'api' === $shop['type'] && isset( $shops[ $shop['parent'] ] ) ) {
				$shops[ $id ]['website'] = $shops[ $shop['parent'] ]['website'];
			}
		}
		return $shops;
	}

	/**
	 * EAN-Felder in einzelne Werte zerlegen (ATKP speichert oft kommagetrennte Listen). Prüfung der Prüfziffer und
	 * Konflikte zwischen ASINs übernimmt der Server.
	 *
	 * @return string[]
	 */
	public static function ean_list( string ...$raw ): array {
		$values = array();
		foreach ( $raw as $field ) {
			foreach ( preg_split( '/[\s,;|]+/', $field ) ?: array() as $token ) {
				$token = str_replace( '-', '', trim( $token ) );
				if ( '' !== $token && strlen( $token ) <= 40 ) {
					$values[ $token ] = true;
				}
			}
		}
		// Numerische Schlüssel werden in PHP zu int – zurück in Zeichenketten
		return array_slice( array_map( 'strval', array_keys( $values ) ), 0, 50 );
	}

	/**
	 * Produkt-Post → Eintrag der Nutzlast.
	 *
	 * @param array<string, mixed>                                 $meta    Meta-Schlüssel → Wert (nur PRODUCT_META).
	 * @param array<int, array{type: string, programid: ?string}> $shops   Ergebnis von shops().
	 * @param array{text: string, excerpt?: string}|null           $content Bereinigte Beschreibung (AtkpContent::prepare()), nur wenn die Beschreibungen mit übernommen werden.
	 * @param array<string, mixed>|null                            $review  Eigene Bewertung (AtkpReview::build()['review']).
	 * @return array<string, mixed>
	 */
	public static function product( int $post_id, string $post_title, array $meta, array $shops, ?array $content = null, ?array $review = null ): array {
		$meta  = array_intersect_key( $meta, array_flip( self::PRODUCT_META ) );
		$get   = static fn( string $key ): string => is_scalar( $meta[ $key ] ?? null ) ? trim( (string) $meta[ $key ] ) : '';
		$title = '' !== $get( 'atkp_product_title' ) ? $get( 'atkp_product_title' ) : trim( $post_title );

		$asins = array();
		for ( $slot = 1; $slot <= self::PRODUCT_SLOTS; $slot++ ) {
			$suffix = 1 === $slot ? '' : '_' . $slot;
			$value  = $get( 'atkp_product_asin' . $suffix );
			if ( '' === $value ) {
				continue;
			}
			$shop_id = (int) $get( 'atkp_product_shopid' . $suffix );
			$shop    = $shops[ $shop_id ] ?? null;
			$entry   = array(
				'slot'     => $slot,
				'value'    => substr( $value, 0, 64 ),
				'shopId'   => $shop_id > 0 ? $shop_id : null,
				'shopType' => $shop ? $shop['type'] : 'unknown',
			);
			$id_type = $get( 'atkp_product_asintype' . $suffix );
			if ( '' !== $id_type ) {
				$entry['idType'] = substr( $id_type, 0, 20 );
			}
			if ( $shop && ! empty( $shop['programid'] ) ) {
				$entry['programId'] = $shop['programid'];
			}
			if ( $shop && ! empty( $shop['website'] ) ) {
				$entry['marketplace'] = $shop['website'];
			}
			$asins[] = $entry;
		}

		$product = array(
			'postId' => $post_id,
			'title'  => self::truncate( $title, 2000 ),
			'asins'  => $asins,
			'eans'   => self::ean_list( $get( 'atkp_product_ean' ), $get( 'atkp_product_gtin' ) ),
		);
		if ( '' !== $get( 'atkp_product_isbn' ) ) {
			$product['isbn'] = substr( $get( 'atkp_product_isbn' ), 0, 40 );
		}
		$image = $get( 'ATKP_current_imageurl' );
		if ( preg_match( '#^https?://#i', $image ) && strlen( $image ) <= 2048 ) {
			$product['imageUrl'] = $image;
		}
		if ( $content && '' !== trim( (string) ( $content['text'] ?? '' ) ) ) {
			$product['content'] = array_filter(
				array(
					'text'    => (string) $content['text'],
					'excerpt' => (string) ( $content['excerpt'] ?? '' ),
				),
				'strlen'
			);
		}
		if ( $review ) {
			$product['review'] = $review;
		}
		return $product;
	}

	/**
	 * Eigene Bewertung eines Produkts: Eintrag review der Nutzlast und die Hinweise (AtkpReview::build()).
	 *
	 * @param array<string, mixed> $meta    Meta-Schlüssel → Wert.
	 * @param array<int, string>   $options Badge-Texte der ATKP-Einstellungen (Stufe → Text).
	 * @return array{review: ?array<string, mixed>, notes: array<string, int>}
	 */
	public static function review( array $meta, array $options, string $locale ): array {
		return AtkpReview::build( $meta, $options, $locale );
	}

	/**
	 * atkp_list_source → manual|search|bestseller|other.
	 *
	 * Im Affiliate Toolkit ist die Quelle eine Zahl (10 Bestseller, 11 Neuerscheinungen, 20 Suche, 30 erweiterte Suche; die
	 * Maske kennt außerdem 40, ohne dass der Starter etwas damit macht); ob eine Liste manuell oder dynamisch ist,
	 * entscheidet allein atkp_list_shopid (leer = manuell, die Quelle bleibt dann als Rest stehen). Neuerscheinungen und
	 * unbekannte Zahlen ergeben other, rawSource behält die Zahl.
	 *
	 * @param bool|null $dynamic Hat die Liste einen Shop (dynamisch)? null = unbekannt (nur die Quelle zählt, Wörter wie
	 *                           „search“ aus Exporten und älteren Fassungen werden ebenfalls erkannt).
	 */
	public static function list_source( string $raw, ?bool $dynamic = null ): string {
		$source = strtolower( trim( $raw ) );
		if ( false === $dynamic ) {
			return 'manual';
		}
		if ( '' !== $source && ctype_digit( $source ) ) {
			return match ( (int) $source ) {
				self::SOURCE_BESTSELLER                              => 'bestseller',
				self::SOURCE_SEARCH, self::SOURCE_EXTENDEDSEARCH     => 'search',
				default                                              => 'other',
			};
		}
		if ( in_array( $source, array( '', 'manual', 'productlist', 'products', 'product', 'custom', 'list', 'local' ), true ) ) {
			return true === $dynamic ? 'other' : 'manual';
		}
		if ( str_contains( $source, 'best' ) || str_contains( $source, 'top' ) ) {
			return 'bestseller';
		}
		return str_contains( $source, 'search' ) ? 'search' : 'other';
	}

	/** Hat die Liste einen Shop (atkp_list_shopid)? Dann ist sie dynamisch. */
	public static function list_is_dynamic( array $meta ): bool {
		$shop = isset( $meta['atkp_list_shopid'] ) && is_scalar( $meta['atkp_list_shopid'] ) ? trim( (string) $meta['atkp_list_shopid'] ) : '';
		return '' !== $shop && '0' !== $shop;
	}

	/**
	 * Einträge einer Liste aus den Zeilen der Tabelle {Präfix}atkp_lists (AtkpListTable::rows()), in Listenreihenfolge.
	 *
	 * Zeilen mit list_idx 0 sind zusätzliche Angebote eines Eintrags („weitere Angebote laden“), keine eigenen Einträge.
	 * Zeilen ohne Shop sind lokale Produkt-Beiträge (product_id), Zeilen mit Shop Treffer aus dem Shop (asin). Nur
	 * ASIN-förmige Kennungen (10 Zeichen) gehen weiter; Feed-Produkt-IDs und Ähnliches zählen als fehlend.
	 *
	 * @param array<int, array{idx: int, product_id: int, shop_id: int, asin: string}> $rows     Zeilen der Liste.
	 * @param array<int, true>|null                                                    $existing Vorhandene Produkt-Beiträge (AtkpListTable::existing_products()), null = nicht prüfen.
	 * @return array{postIds: int[], asins: string[], missing: int, cut: bool}
	 */
	public static function list_rows( array $rows, ?array $existing = null ): array {
		$post_ids = array();
		$asins    = array();
		$missing  = 0;
		// Listenreihenfolge (list_idx; PHP sortiert stabil, gleiche Positionen behalten ihre Reihenfolge)
		usort( $rows, static fn( array $a, array $b ): int => (int) ( $a['idx'] ?? 0 ) <=> (int) ( $b['idx'] ?? 0 ) );
		foreach ( $rows as $row ) {
			if ( (int) ( $row['idx'] ?? 0 ) < 1 ) {
				continue;
			}
			$product = (int) ( $row['product_id'] ?? 0 );
			$shop    = (int) ( $row['shop_id'] ?? 0 );
			$asin    = strtoupper( trim( (string) ( $row['asin'] ?? '' ) ) );
			if ( $shop <= 0 && $product > 0 ) {
				if ( null !== $existing && ! isset( $existing[ $product ] ) ) {
					++$missing;
				} else {
					$post_ids[ $product ] = true;
				}
			} elseif ( preg_match( '/^[A-Z0-9]{10}$/', $asin ) ) {
				// Schlüssel mit Präfix: reine Ziffern (ISBN-10) würden in PHP zu Zahlen und verlören führende Nullen
				$asins[ '~' . $asin ] = true;
			} elseif ( '' !== $asin || $product > 0 ) {
				++$missing;
			}
		}
		$post_ids = array_map( 'intval', array_keys( $post_ids ) );
		$asins    = array_map( static fn( $key ): string => substr( (string) $key, 1 ), array_keys( $asins ) );
		return array(
			'postIds' => array_slice( $post_ids, 0, 500 ),
			'asins'   => array_slice( $asins, 0, 100 ),
			'missing' => $missing,
			'cut'     => count( $post_ids ) > 500 || count( $asins ) > 100,
		);
	}

	/**
	 * Inhalt von atkp_list_products: Produkt-Post-IDs (manuelle Liste) bzw. zwischengespeichertes Ergebnis mit ASINs.
	 * Akzeptiert serialisierte Arrays (ohne Objekte), JSON und kommagetrennte Listen.
	 *
	 * @param mixed $raw Meta-Wert.
	 * @return array{postIds: int[], asins: string[]}
	 */
	public static function list_entries( $raw ): array {
		if ( is_string( $raw ) ) {
			$text = trim( $raw );
			if ( '' === $text ) {
				$raw = array();
			} elseif ( preg_match( '/^(a|O|s|i):\d*[:;]/', $text ) ) {
				$value = @unserialize( $text, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
				$raw   = false === $value ? array() : $value;
			} elseif ( '[' === $text[0] || '{' === $text[0] ) {
				$value = json_decode( $text, true );
				$raw   = is_array( $value ) ? $value : array();
			} else {
				$raw = preg_split( '/[\s,;]+/', $text ) ?: array();
			}
		}
		$post_ids = array();
		$asins    = array();
		$walk     = static function ( $value, int $depth ) use ( &$walk, &$post_ids, &$asins ): void {
			if ( $depth > 3 ) {
				return;
			}
			if ( is_object( $value ) ) {
				$value = (array) $value;
			}
			if ( is_array( $value ) ) {
				$lower = array_change_key_case( array_filter( $value, 'is_scalar' ), CASE_LOWER );
				foreach ( array( 'postid', 'post_id', 'productid', 'product_id', 'id' ) as $key ) {
					if ( isset( $lower[ $key ] ) && ctype_digit( (string) $lower[ $key ] ) ) {
						$post_ids[] = (int) $lower[ $key ];
						return;
					}
				}
				if ( isset( $lower['asin'] ) ) {
					$walk( (string) $lower['asin'], $depth + 1 );
					return;
				}
				foreach ( $value as $item ) {
					$walk( $item, $depth + 1 );
				}
				return;
			}
			if ( ! is_scalar( $value ) ) {
				return;
			}
			$value = trim( (string) $value );
			if ( ctype_digit( $value ) && strlen( $value ) <= 12 && (int) $value > 0 ) {
				$post_ids[] = (int) $value;
			} elseif ( preg_match( '/^(?=.*[A-Z])[A-Z0-9]{10}$/i', $value ) ) {
				$asins[] = strtoupper( $value );
			}
		};
		$walk( $raw, 0 );
		return array(
			'postIds' => array_slice( array_values( array_unique( $post_ids ) ), 0, 500 ),
			'asins'   => array_slice( array_values( array_unique( $asins ) ), 0, 100 ),
		);
	}

	/**
	 * Listen-Post → Eintrag der Nutzlast.
	 *
	 * Manuelle Listen (atkp_list_shopid leer) stehen in atkp_list_products (Produkt-Post-IDs, eine je Zeile). Bei dynamischen
	 * Listen (Shop gesetzt) liegt das Ergebnis in der Tabelle {Präfix}atkp_lists: $rows sind deren Zeilen. Ohne $rows
	 * (ältere Aufrufe, Tests) liest die Funktion den Meta-Wert wie bisher.
	 *
	 * @param array<string, mixed>                                                          $meta     Meta-Schlüssel → Wert (nur LIST_META).
	 * @param array<int, array{idx: int, product_id: int, shop_id: int, asin: string}>|null $rows     Zeilen der Tabelle atkp_lists dieser Liste.
	 * @param array<int, true>|null                                                         $existing Vorhandene Produkt-Beiträge (AtkpListTable::existing_products()), null = nicht prüfen.
	 * @return array<string, mixed>
	 */
	public static function list( int $post_id, string $post_title, array $meta, ?array $rows = null, ?array $existing = null ): array {
		$meta    = array_intersect_key( $meta, array_flip( self::LIST_META ) );
		$get     = static fn( string $key ): string => is_scalar( $meta[ $key ] ?? null ) ? trim( (string) $meta[ $key ] ) : '';
		$raw     = $get( 'atkp_list_source' );
		$dynamic = array_key_exists( 'atkp_list_shopid', $meta ) ? self::list_is_dynamic( $meta ) : null;
		$source  = self::list_source( $raw, $dynamic );
		$entries = self::list_parts( $meta, $source, $rows, $existing );
		$list    = array(
			'postId'         => $post_id,
			'title'          => self::truncate( trim( $post_title ), 500 ),
			'source'         => $source,
			'rawSource'      => '' !== $raw ? substr( $raw, 0, 60 ) : null,
			'productPostIds' => $entries['postIds'],
			'asins'          => 'manual' === $source ? array() : $entries['asins'],
		);
		if ( 'manual' !== $source ) {
			$limit    = $get( 'atkp_list_search_limit' ) ?: ( '' !== $get( 'atkp_list_extendedsearch_limit' ) && self::SOURCE_EXTENDEDSEARCH === (int) $raw ? $get( 'atkp_list_extendedsearch_limit' ) : $get( 'atkp_list_count' ) );
			$search   = array(
				'keyword'    => '' !== $get( 'atkp_list_search_keyword' ) ? self::truncate( $get( 'atkp_list_search_keyword' ), 200 ) : null,
				'department' => '' !== $get( 'atkp_list_search_department' ) ? self::truncate( $get( 'atkp_list_search_department' ), 100 ) : null,
				'limit'      => ctype_digit( $limit ) ? min( 1000, (int) $limit ) : null,
				'shopId'     => (int) $get( 'atkp_list_shopid' ) > 0 ? (int) $get( 'atkp_list_shopid' ) : null,
			);
			$node     = $get( 'atkp_list_node_id' );
			$order_by = $get( 'atkp_list_search_orderby' );
			if ( '' !== $node ) {
				$search['nodeId'] = self::truncate( $node, 60 );
			}
			if ( '' !== $order_by ) {
				$search['orderBy'] = self::truncate( $order_by, 40 );
			}
			$list['search'] = $search;
		}
		return $list;
	}

	/**
	 * Einträge einer Liste (Produkt-Post-IDs und ASINs) je nach Art und Quelle der Daten.
	 *
	 * @param array<string, mixed>                                                          $meta     LIST_META-Werte.
	 * @param array<int, array{idx: int, product_id: int, shop_id: int, asin: string}>|null $rows     Zeilen von atkp_lists.
	 * @param array<int, true>|null                                                         $existing Vorhandene Produkt-Beiträge.
	 * @return array{postIds: int[], asins: string[], missing: int, cut: bool}
	 */
	private static function list_parts( array $meta, string $source, ?array $rows, ?array $existing ): array {
		if ( 'manual' !== $source && null !== $rows ) {
			return self::list_rows( $rows, $existing );
		}
		$entries = self::list_entries( $meta['atkp_list_products'] ?? '' );
		$missing = 0;
		if ( 'manual' === $source && null !== $existing ) {
			// Beiträge im Papierkorb bzw. gelöschte Beiträge zeigt das Affiliate Toolkit nicht (und wir übertragen sie nicht)
			$kept    = array_values( array_filter( $entries['postIds'], static fn( int $id ): bool => isset( $existing[ $id ] ) ) );
			$missing = count( $entries['postIds'] ) - count( $kept );
			$entries['postIds'] = $kept;
		}
		return $entries + array(
			'missing' => $missing,
			'cut'     => false,
		);
	}

	/**
	 * Produkt-Beiträge, auf die eine Liste verweist (zum Prüfen, ob es sie noch gibt): bei manuellen Listen aus
	 * atkp_list_products, bei dynamischen aus den Zeilen von atkp_lists (ohne Shop).
	 *
	 * @param array<string, mixed>                                                          $meta LIST_META-Werte.
	 * @param array<int, array{idx: int, product_id: int, shop_id: int, asin: string}>|null $rows Zeilen von atkp_lists.
	 * @return int[]
	 */
	public static function list_post_ids( array $meta, ?array $rows ): array {
		$raw     = is_scalar( $meta['atkp_list_source'] ?? null ) ? trim( (string) $meta['atkp_list_source'] ) : '';
		$dynamic = array_key_exists( 'atkp_list_shopid', $meta ) ? self::list_is_dynamic( $meta ) : null;
		if ( 'manual' !== self::list_source( $raw, $dynamic ) && null !== $rows ) {
			$ids = array();
			foreach ( $rows as $row ) {
				if ( (int) ( $row['idx'] ?? 0 ) >= 1 && (int) ( $row['shop_id'] ?? 0 ) <= 0 && (int) ( $row['product_id'] ?? 0 ) > 0 ) {
					$ids[] = (int) $row['product_id'];
				}
			}
			return $ids;
		}
		return self::list_entries( $meta['atkp_list_products'] ?? '' )['postIds'];
	}

	/**
	 * Hinweiszähler einer Liste für die Umzugsseite: dynamisch (nur Momentaufnahme), leer, gekürzt (mehr Einträge als
	 * der Server je Liste annimmt), fehlend (Einträge ohne Produkt-Beitrag bzw. ohne ASIN).
	 *
	 * @param array<string, mixed>                                                          $meta     LIST_META-Werte.
	 * @param array<int, array{idx: int, product_id: int, shop_id: int, asin: string}>|null $rows     Zeilen von atkp_lists.
	 * @param array<int, true>|null                                                         $existing Vorhandene Produkt-Beiträge.
	 * @return array<string, int>
	 */
	public static function list_notes( array $meta, ?array $rows = null, ?array $existing = null ): array {
		$meta    = array_intersect_key( $meta, array_flip( self::LIST_META ) );
		$raw     = is_scalar( $meta['atkp_list_source'] ?? null ) ? trim( (string) $meta['atkp_list_source'] ) : '';
		$dynamic = array_key_exists( 'atkp_list_shopid', $meta ) ? self::list_is_dynamic( $meta ) : null;
		$source  = self::list_source( $raw, $dynamic );
		$parts   = self::list_parts( $meta, $source, $rows, $existing );
		$notes   = array_fill_keys( self::LIST_NOTES, 0 );
		if ( 'manual' !== $source ) {
			$notes['listsDynamic'] = 1;
			if ( ! $parts['postIds'] && ! $parts['asins'] ) {
				$notes['listsEmpty'] = 1;
			}
		}
		$notes['listsCut']     = $parts['cut'] ? 1 : 0;
		$notes['listsMissing'] = $parts['missing'] > 0 ? 1 : 0;
		return $notes;
	}

	/**
	 * Listen-Hinweise addieren.
	 *
	 * @param array<string, int> $total Bisherige Summe.
	 * @param array<string, int> $notes Hinweise einer Liste.
	 * @return array<string, int>
	 */
	public static function add_notes( array $total, array $notes ): array {
		foreach ( array_merge( self::LIST_NOTES, AtkpReview::NOTES ) as $key ) {
			$total[ $key ] = (int) ( $total[ $key ] ?? 0 ) + (int) ( $notes[ $key ] ?? 0 );
		}
		return $total;
	}

	/**
	 * Nutzlast für POST /v1/migration/atkp.
	 *
	 * @param array<int, array<string, mixed>> $products Ergebnis von product().
	 * @param array<int, array<string, mixed>> $lists    Ergebnis von list().
	 * @return array<string, mixed>
	 */
	public static function payload( ?int $blog_id, array $products, array $lists ): array {
		if ( count( $products ) + count( $lists ) > self::MAX_ITEMS ) {
			throw new \LengthException( esc_html( 'At most ' . self::MAX_ITEMS . ' entries per call.' ) );
		}
		return array(
			'blogId'   => $blog_id ?: null,
			'products' => array_values( $products ),
			'lists'    => array_values( $lists ),
		);
	}

	/**
	 * Häppchengröße innerhalb der Server-Grenze. Mit Beschreibungen sind es höchstens CONTENT_BATCH_SIZE Einträge,
	 * damit der Body (bis 8.400 Zeichen je Produkt) unter dem Server-Limit von 2 MiB bleibt.
	 */
	public static function batch_size( int $requested, bool $with_content = false ): int {
		return max( 1, min( $with_content ? self::CONTENT_BATCH_SIZE : self::MAX_ITEMS, $requested ) );
	}

	/**
	 * Zähler aus der Serverantwort addieren.
	 *
	 * @param array<string, int> $total   Bisherige Summe.
	 * @param array<string, mixed> $summary summary aus der Antwort.
	 * @return array<string, int>
	 */
	public static function add_summary( array $total, array $summary ): array {
		foreach ( array( 'pending', 'mapped', 'unmapped', 'conflict' ) as $status ) {
			$total[ $status ] = (int) ( $total[ $status ] ?? 0 ) + (int) ( $summary[ $status ] ?? 0 );
		}
		return $total;
	}

	/**
	 * Zähler der eigenen Bewertungen aus der Serverantwort addieren (reviewsImported, reviewsSkipped, proConsImported,
	 * proConsSkipped).
	 *
	 * @param array<string, int>   $total Bisherige Summe.
	 * @param array<string, mixed> $data  Antwort des Servers.
	 * @return array<string, int>
	 */
	public static function add_reviews( array $total, array $data ): array {
		foreach ( self::REVIEW_COUNTERS as $key ) {
			$total[ $key ] = (int) ( $total[ $key ] ?? 0 ) + (int) ( $data[ $key ] ?? 0 );
		}
		return $total;
	}

	/**
	 * Zähler der Beschreibungstexte aus der Serverantwort addieren (textsImported, textsSkipped, textsTooShort).
	 *
	 * @param array<string, int>   $total Bisherige Summe.
	 * @param array<string, mixed> $data  Antwort des Servers.
	 * @return array<string, int>
	 */
	public static function add_texts( array $total, array $data ): array {
		foreach ( self::TEXT_COUNTERS as $key ) {
			$total[ $key ] = (int) ( $total[ $key ] ?? 0 ) + (int) ( $data[ $key ] ?? 0 );
		}
		return $total;
	}

	private static function truncate( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}
}
