<?php
/**
 * Tracking-IDs der Website an affilinode melden, damit die Auswertung Umsätze der richtigen Site bzw. Unterseite
 * zuordnet (Wünsche des Users 06.10.2026: „Bei der Migration sollen vorhandene Tracking ids automatisch der richtigen
 * Seite zugeordnet werden.“, „Auch die awin click refs automatisch zuordnen.“, „Auch ebay Kampagnen ids automatisch
 * zuordnen.“, „Alle SUB IDs automatisch zuordnen.“).
 *
 * Gesammelt werden Amazon-Tracking-IDs, Awin-clickrefs, eBay-Kampagnen-IDs und Sub-IDs der Netzwerke (Tradedoubler
 * epi, ADCELL subId, CJ sid – aus Links; siehe LINK_SUB_IDS) aus
 *   - dem Umzug von AAWP: tracking_id="…" in [amazon …] und AAWP-Blöcken, dazu die Standard-Tracking-ID aus den
 *     AAWP-Einstellungen (als `primary`, siehe aawp_default_tags()),
 *   - dem Umzug vom Affiliate Toolkit: die Tracking-ID je ATKP-Shop (Amazon), clickref (Awin) bzw. Kampagnen-ID (eBay);
 *     der meistgenutzte Wert als `primary` (siehe atkp_values()) – NIE Zugangsschlüssel oder Secrets,
 *   - Beiträgen beim Speichern: Feld „Amazon-Tracking-ID“ (Meta _affilinode_tracking), tracking="…" in Shortcodes und
 *     Blöcken, das Tracking-Feld der Page-Builder-Module (Divi, WPBakery, Beaver Builder; builder_tracking()),
 *     Amazon-Links mit tag=…, Awin-Links mit clickref=… (nur clickref, nicht clickref2–4: die setzt das Plugin
 *     selbst je Artikel/Box), eBay-Links mit campid=… und Netzwerk-Links mit ihrer Sub-ID (epi, subId, sid),
 *   - dem Knopf „Tracking-IDs jetzt abgleichen“ (Einstellungen → Matomo-Tracking): alle Beiträge in Häppchen.
 *
 * Gemerkt wird je Unterseite in einer Option (ohne Autoload), gesendet gebündelt per WP-Cron an
 * POST /v1/site/tracking (Multisite: mit der Blog-ID der Unterseite im Header X-AC-Blog) bzw. direkt nach dem Umzug.
 * Idempotent: Gemeldetes wird nicht erneut gesendet. Fehler oder 409 (z. B. noch kein Amazon-Shop im Konto) → die
 * Werte bleiben vorgemerkt, neuer Versuch später. affilinode nutzt die Werte nur für die Zuordnung in der Auswertung;
 * nur ein Standardwert (`primary`) wird Tracking-ID der Links – und auch das nur, wenn dort noch keine steht.
 *
 * Die Site-Kennung vorn in einer eBay-`customid` wird NICHT gemeldet: Sie ist keine Kampagnen-ID, und ob sie als
 * Custom-ID der Site taugt, lässt sich aus einzelnen Links nicht eindeutig sagen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TrackingSync {

	/** Stand je Unterseite: vorgemerkt, gemeldet, abgelehnt, Konflikte, letzter Lauf, Abgleich. Ohne Autoload. */
	public const STATE     = 'affilinode_tracking_sync';
	public const CRON_HOOK = 'affilinode_tracking_push';
	public const SCAN_HOOK = 'affilinode_tracking_scan';
	public const ACTION    = 'affilinode_tracking_scan';
	public const LOCK      = 'affilinode_tracking_lock';

	/**
	 * Shop-Typen in affilinode mit Site-Kennung (POST /v1/site/tracking, Feld shop; Server: REPORTABLE_TRACKING):
	 * Amazon, Awin, eBay und die Netzwerke mit Sub-ID (Tradedoubler epi, ADCELL subId, CJ sid, eigener Feed subId).
	 */
	public const TYPES = array( 'amazon', 'awin', 'ebay', 'tradedoubler', 'adcell', 'cj', 'feed' );

	/**
	 * Sub-ID-Parameter bekannter Netzwerk-Hosts in Links (wie subIdParam in packages/shared/src/networks.ts). Der eigene
	 * Feed hat je Programm einen anderen Parameter – aus Links lässt er sich nicht sicher erkennen und bleibt weg.
	 */
	public const LINK_SUB_IDS = array(
		'tradedoubler' => array( '/(^|\.)tradedoubler\.com$/', 'epi' ),
		'adcell'       => array( '/(^|\.)adcell\.(de|com)$/', 'subid' ),
		'cj'           => array( '/(^|\.)(anrdoezrs\.net|jdoqocy\.com|tkqlhce\.com|dpbolvw\.net|kqzyfj\.com)$/', 'sid' ),
	);

	/** Herkunft (nur Protokoll beim Server). */
	public const SOURCES = array( 'aawp', 'atkp', 'post', 'shortcode', 'plugin' );

	/** Werte je Aufruf (API: höchstens 100). */
	public const BATCH = 100;
	/** Höchstens so viele vorgemerkte bzw. gemerkte Werte je Typ. */
	public const KEEP_MAX = 2000;
	/** Beiträge je Schritt des Abgleichs. */
	public const SCAN_CHUNK = 100;
	public const LOCK_TTL   = 300;
	/** Neuer Versuch nach einem Netz- oder Serverfehler. */
	public const RETRY_SHORT = 600;
	/** Neuer Versuch, wenn affilinode die Werte (noch) nicht annehmen kann (kein Shop, Tarif, Schlüssel). */
	public const RETRY_LONG = 21600;

	/**
	 * Post-Meta, in denen Beaver Builder Layouts speichert (#81): veröffentlichtes Layout bzw. Entwurf im Builder.
	 * Nach dem Quelltext von Beaver Builder Lite 2.x (FLBuilderModel::get_layout_data()) – nicht gegen eine
	 * Installation geprüft: Liste von Knoten (stdClass), settings->type = Modul-Slug. Unbekannte Formen ergeben
	 * einfach keine Werte.
	 */
	public const BEAVER_META = array( '_fl_builder_data', '_fl_builder_draft' );

	/** Post-Status, deren Inhalte zählen (wie beim Umzug). */
	private const CONTENT_STATUS = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * AAWP-Optionen, in denen die Standard-Tracking-ID stehen kann. ANNAHME (AAWP ist nicht quelloffen, die Doku
	 * nennt keine Optionsnamen): Die API-Einstellungen liegen in `aawp_api` (Felder u. a. associate_tag bzw.
	 * tracking_id), ältere bzw. andere Fassungen nutzen `aawp_settings` oder `aawp_general`. Gelesen werden nur
	 * Schlüssel, die nach Tracking-ID klingen (aawp_default_tags()) – nie API-Schlüssel oder Secrets.
	 */
	public const AAWP_OPTIONS = array( 'aawp_api', 'aawp_settings', 'aawp_general' );

	/**
	 * ATKP-Shop-Meta, die gelesen werden. Belegt (docs/atkp-datenmodell.md §1.3): atkp_shop_access_tracking_id,
	 * atkp_shop_programid, atkp_shop_shopid, atkp_shop_access_webservice (Art des Zugangs, kein Geheimnis).
	 * ANNAHME (Namen im Export nicht belegt, deshalb mehrere Kandidaten): clickref der Awin-Shops in
	 * atkp_shop_awin_clickref bzw. atkp_shop_clickref oder als clickref=… in atkp_shop_awin_modifyurl; Kampagnen-ID
	 * der eBay-Shops in atkp_shop_ebay_campaignid, atkp_shop_campaignid bzw. atkp_shop_campaign_id. Fehlt ein eigener
	 * Wert, gilt atkp_shop_access_tracking_id. Zugangsschlüssel, Secrets und die Feed-URL werden nie gelesen.
	 */
	public const ATKP_META = array(
		'atkp_shop_access_tracking_id',
		'atkp_shop_programid',
		'atkp_shop_shopid',
		'atkp_shop_access_webservice',
		'atkp_shop_awin_clickref',
		'atkp_shop_clickref',
		'atkp_shop_awin_modifyurl',
		'atkp_shop_ebay_campaignid',
		'atkp_shop_campaignid',
		'atkp_shop_campaign_id',
	);

	/** @var object|null Gegenstelle mit report_tracking() wie Client – nur Tests setzen sie. */
	public static ?object $client = null;

	public static function register_hooks(): void {
		add_action( 'save_post', array( self::class, 'saved' ), 20, 2 );
		add_action( 'added_post_meta', array( self::class, 'meta_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( self::class, 'meta_changed' ), 10, 4 );
		add_action( self::CRON_HOOK, array( self::class, 'push' ) );
		add_action( self::SCAN_HOOK, array( self::class, 'scan_step' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_scan' ) );
		}
	}

	/** Ein echter Zugang (nicht der Demo-Modus) ist hinterlegt. */
	public static function enabled(): bool {
		return '' !== Settings::api_key() && ! Settings::get( 'demo_mode' );
	}

	// ─── Werte erkennen (reine Funktionen) ────────────────────────────────────────

	/**
	 * Wert prüfen und vereinheitlichen (klein geschrieben); '' = ungültig. Formate wie in affilinode:
	 * Amazon wie View::tracking_tag(), Awin-clickref Buchstaben/Ziffern/-/_/. bis 64 Zeichen, eBay zehn Ziffern.
	 */
	public static function normalize( string $type, string $raw ): string {
		$value = strtolower( trim( $raw ) );
		switch ( $type ) {
			case 'amazon':
				return View::tracking_tag( $value );
			case 'awin':
			case 'tradedoubler':
			case 'adcell':
			case 'cj':
			case 'feed':
				// clickref bzw. Sub-ID: Buchstaben, Ziffern, Bindestrich, Unterstrich, Punkt, höchstens 64 Zeichen
				return preg_match( '/^[a-z0-9][a-z0-9_.-]{0,63}$/', $value ) ? $value : '';
			case 'ebay':
				return preg_match( '/^[0-9]{10}$/', $value ) ? $value : '';
		}
		return '';
	}

	/**
	 * Tracking-Werte in einem Beitragsinhalt.
	 *
	 * - tracking="…" in affilinode-Shortcodes ([affilinode_…], alte [ac_…]) und AAWP-Shortcodes ([amazon …],
	 *   tracking_id/trackingid/tracking), ASA2 ([asa2 … tracking_id="…"]) und AmaLinks Pro (associate-id bzw. tag im
	 *   apilink), ebenso in Blöcken von affilinode und AAWP → Amazon, Herkunft shortcode
	 * - Module von Divi und WPBakery: <darstellung>_tracking="…" (builder_tracking()) → Amazon, Herkunft shortcode;
	 *   Beaver Builder speichert im Post-Meta (beaver_values())
	 * - Links: amazon.<Land>/…?tag=…, awin1.com/…?clickref=… (nur clickref), ebay.<Land>/… bzw. rover.ebay.com mit
	 *   campid=… → Herkunft post
	 *
	 * @return array<int, array{type: string, value: string, source: string}>
	 */
	public static function scan_content( string $content ): array {
		$found = array();
		$add   = static function ( string $type, string $raw, string $source ) use ( &$found ): void {
			$value = self::normalize( $type, $raw );
			if ( '' !== $value && ! isset( $found[ $type . '|' . $value ] ) ) {
				$found[ $type . '|' . $value ] = array(
					'type'   => $type,
					'value'  => $value,
					'source' => $source,
				);
			}
		};

		if ( str_contains( $content, '[' ) && preg_match_all( '/(?<!\[)\[(affilinode_[a-z_]+|ac_[a-z_]+|amazon|asa2[a-z_]*)\b([^\]]*)\]/i', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$atts = array_change_key_case( array_filter( AawpMigration::parse_atts( (string) $match[2] ), 'is_string', ARRAY_FILTER_USE_KEY ), CASE_LOWER );
				// Module von Divi und WPBakery (#81): Felder je Darstellung, z. B. product_tracking
				$builder = in_array( strtolower( $match[1] ), array( Builders::DIVI_SLUG, Builders::WPBAKERY_TAG ), true );
				$add( 'amazon', $builder ? self::builder_tracking( $atts ) : AawpMigration::tracking_id( $atts ), 'shortcode' );
			}
		}
		// AmaLinks Pro (#77): associate-id="…" bzw. tag im apilink
		if ( str_contains( $content, '[amalinkspro' ) ) {
			foreach ( AmaLinksMigration::shortcodes( $content ) as $code ) {
				$add( 'amazon', AmaLinksMigration::identity( $code['atts'] )[1], 'shortcode' );
			}
		}
		if ( str_contains( $content, '<!-- wp:' ) && preg_match_all( '#<!--\s+wp:(?:affilinode|aawp)/[a-z0-9_-]+\s+(\{.*?\})\s+/?-->#s', $content, $matches ) ) {
			foreach ( $matches[1] as $json ) {
				$attrs = json_decode( (string) $json, true );
				if ( ! is_array( $attrs ) ) {
					continue;
				}
				$flat = array();
				foreach ( $attrs as $key => $value ) {
					if ( is_string( $key ) && is_scalar( $value ) ) {
						$flat[ strtolower( $key ) ] = trim( (string) $value );
					}
				}
				$add( 'amazon', AawpMigration::tracking_id( $flat ), 'shortcode' );
			}
		}
		foreach ( self::link_values( $content ) as [ $type, $value ] ) {
			$add( $type, $value, 'post' );
		}
		return array_values( $found );
	}

	/**
	 * Amazon-Tracking-ID eines Page-Builder-Moduls (#81). Divi und WPBakery ([affilinode_divi …],
	 * [affilinode_wpbakery …]) und Beaver Builder speichern die Felder je Darstellung unter
	 * `<darstellung>_tracking` (Elementor::control_name(), z. B. product_tracking, price_comparison_tracking). Es
	 * zählt nur das Feld der gewählten Darstellung – leer bzw. fehlend = Produktbox wie in Builders::display() (Divi
	 * lässt Standardwerte im Shortcode weg); Werte einer früher gewählten Darstellung nutzt die Ausgabe nicht.
	 *
	 * @param array<string, mixed> $settings Einstellungen bzw. Shortcode-Attribute des Moduls.
	 */
	public static function builder_tracking( array $settings ): string {
		$display = is_scalar( $settings['display'] ?? null ) ? strtolower( trim( (string) $settings['display'] ) ) : '';
		$value   = $settings[ Elementor::control_name( '' !== $display ? $display : 'product', 'tracking' ) ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Tracking-IDs der affilinode-Module in einem Beaver-Builder-Layout (#81). Beaver speichert Layouts nicht im
	 * Beitragsinhalt, sondern im Post-Meta (BEAVER_META): je Knoten ein Objekt, dessen settings->type der
	 * Modul-Slug ist (Builders::BEAVER_SLUG) und dessen übrige settings die Felder (siehe builder_tracking()).
	 *
	 * @param mixed $data Wert des Post-Meta (Liste von Knoten, Objekte oder Arrays).
	 * @return string[] Rohwerte (normalize() prüft sie).
	 */
	public static function beaver_values( $data ): array {
		$out = array();
		foreach ( is_array( $data ) ? $data : array() as $node ) {
			$settings = is_object( $node ) ? ( $node->settings ?? null ) : ( is_array( $node ) ? ( $node['settings'] ?? null ) : null );
			$settings = is_object( $settings ) ? get_object_vars( $settings ) : $settings;
			if ( is_array( $settings ) && Builders::BEAVER_SLUG === ( $settings['type'] ?? '' ) ) {
				$out[] = self::builder_tracking( $settings );
			}
		}
		return array_values( array_filter( $out, 'strlen' ) );
	}

	/**
	 * Tracking-Werte aus Links eines Textes: [Typ, Wert].
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function link_values( string $content ): array {
		$out = array();
		if ( ! preg_match( '/amazon\.|awin1\.com|ebay\.|tradedoubler\.com|adcell\.|anrdoezrs|jdoqocy|tkqlhce|dpbolvw|kqzyfj/i', $content ) ) {
			return $out;
		}
		if ( ! preg_match_all( '#https?://[^\s"\'<>\[\]]+#i', $content, $matches ) ) {
			return $out;
		}
		foreach ( $matches[0] as $url ) {
			$url   = html_entity_decode( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$host  = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure function, also used without WordPress.
			$query = (string) parse_url( $url, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- see above.
			if ( '' === $host || '' === $query ) {
				continue;
			}
			$params = array();
			foreach ( explode( '&', $query ) as $pair ) {
				$parts = explode( '=', $pair, 2 );
				$key   = strtolower( rawurldecode( $parts[0] ) );
				if ( '' !== $key && ! isset( $params[ $key ] ) ) {
					$params[ $key ] = rawurldecode( str_replace( '+', ' ', $parts[1] ?? '' ) );
				}
			}
			if ( preg_match( '/(^|\.)amazon\.(com?\.)?[a-z]{2,3}$/', $host ) && isset( $params['tag'] ) ) {
				$out[] = array( 'amazon', $params['tag'] );
			} elseif ( preg_match( '/(^|\.)awin1\.com$/', $host ) && isset( $params['clickref'] ) ) {
				$out[] = array( 'awin', $params['clickref'] );
			} elseif ( preg_match( '/(^|\.)ebay\.(com?\.)?[a-z]{2,3}$/', $host ) && isset( $params['campid'] ) ) {
				$out[] = array( 'ebay', $params['campid'] );
			} else {
				foreach ( self::LINK_SUB_IDS as $type => [ $pattern, $param ] ) {
					if ( preg_match( $pattern, $host ) && isset( $params[ $param ] ) ) {
						$out[] = array( $type, $params[ $param ] );
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Standard-Tracking-ID(s) aus den AAWP-Optionen (siehe AAWP_OPTIONS): Werte unter Schlüsseln wie associate_tag,
	 * tracking_id, partner_tag (auch als Liste, z. B. je Land), höchstens drei Ebenen tief. Die erste gültige ist der
	 * Standard (`primary`), weitere zählen nur für die Auswertung.
	 *
	 * @param array<string, mixed> $options Optionsname → Wert.
	 * @return string[] Gültige Tracking-IDs, klein geschrieben, ohne Dubletten.
	 */
	public static function aawp_default_tags( array $options ): array {
		$tags = array();
		$walk = static function ( $value, int $depth, bool $wanted ) use ( &$walk, &$tags ): void {
			if ( $depth > 3 ) {
				return;
			}
			if ( is_string( $value ) ) {
				if ( $wanted ) {
					$tag = self::normalize( 'amazon', $value );
					if ( '' !== $tag ) {
						$tags[ $tag ] = true;
					}
				}
				return;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $item ) {
					$walk( $item, $depth + 1, $wanted || ( is_string( $key ) && 1 === preg_match( '/(associate_?tag|tracking_?id|partner_?tag)s?$/i', $key ) ) );
				}
			}
		};
		foreach ( self::AAWP_OPTIONS as $name ) {
			if ( isset( $options[ $name ] ) ) {
				$walk( $options[ $name ], 0, false );
			}
		}
		return array_map( 'strval', array_keys( $tags ) );
	}

	/**
	 * Tracking-Werte der ATKP-Shops einer Unterseite. Art je Shop: Datenfeed (Feed oder programid) → Awin-clickref,
	 * Zugang „eBay“ (atkp_shop_access_webservice) → eBay-Kampagnen-ID, sonst Amazon-Tracking-ID. `primary` je Art
	 * ist der Wert mit den meisten Produkten (Shops im Papierkorb zählen nur für die Auswertung) – ANNAHME: Den
	 * Standardshop von ATKP selbst lesen wir nicht (Optionsname nicht belegt), der meistgenutzte steht dafür.
	 *
	 * @param array<int, array<string, mixed>> $shops Shop-ID → Meta-Werte aus ATKP_META, dazu has_feed und trashed.
	 * @param array<int, int>                  $usage Shop-ID → Anzahl Produkte (atkp_product_shopid).
	 * @return array<int, array{type: string, value: string, primary: bool}>
	 */
	public static function atkp_values( array $shops, array $usage ): array {
		$scores = array();
		$found  = array();
		foreach ( $shops as $id => $meta ) {
			$get       = static fn( string $key ): string => trim( (string) ( $meta[ $key ] ?? '' ) );
			$datafeed  = ! empty( $meta['has_feed'] ) || '' !== $get( 'atkp_shop_programid' );
			$ebay      = str_contains( strtolower( $get( 'atkp_shop_access_webservice' ) ), 'ebay' );
			$type      = $datafeed ? 'awin' : ( $ebay ? 'ebay' : 'amazon' );
			$modify    = $get( 'atkp_shop_awin_modifyurl' );
			$from_url  = preg_match( '/[?&]clickref=([^&#\s]+)/i', $modify, $m ) ? rawurldecode( $m[1] ) : '';
			$candidates = match ( $type ) {
				'awin'  => array( $get( 'atkp_shop_awin_clickref' ), $get( 'atkp_shop_clickref' ), $from_url, $get( 'atkp_shop_access_tracking_id' ) ),
				'ebay'  => array( $get( 'atkp_shop_ebay_campaignid' ), $get( 'atkp_shop_campaignid' ), $get( 'atkp_shop_campaign_id' ), $get( 'atkp_shop_access_tracking_id' ) ),
				default => array( $get( 'atkp_shop_access_tracking_id' ) ),
			};
			foreach ( $candidates as $raw ) {
				$value = self::normalize( $type, $raw );
				if ( '' === $value ) {
					continue;
				}
				$found[ $type ][ $value ] = true;
				if ( empty( $meta['trashed'] ) ) {
					$scores[ $type ][ $value ] = ( $scores[ $type ][ $value ] ?? 0 ) + 1 + (int) ( $usage[ (int) $id ] ?? 0 );
				}
				break;
			}
		}
		$out = array();
		foreach ( $found as $type => $values ) {
			$primary = '';
			if ( ! empty( $scores[ $type ] ) ) {
				arsort( $scores[ $type ] );
				$primary = (string) array_key_first( $scores[ $type ] );
			}
			foreach ( array_keys( $values ) as $value ) {
				$out[] = array(
					'type'    => (string) $type,
					'value'   => (string) $value,
					'primary' => (string) $value === $primary,
				);
			}
		}
		return $out;
	}

	// ─── Vormerken ────────────────────────────────────────────────────────────────

	/**
	 * Werte vormerken; gesendet wird gebündelt eine Minute später. Bereits gemeldete oder abgelehnte Werte bleiben weg.
	 *
	 * @param string[] $values Rohwerte.
	 * @return int Neu vorgemerkte Werte.
	 */
	public static function collect( string $type, array $values, string $source, bool $primary = false ): int {
		if ( ! in_array( $type, self::TYPES, true ) || ! self::enabled() ) {
			return 0;
		}
		$source = in_array( $source, self::SOURCES, true ) ? $source : 'plugin';
		$state  = self::state();
		$added  = 0;
		$dirty  = false;
		foreach ( $values as $raw ) {
			$value = self::normalize( $type, (string) $raw );
			if ( '' === $value || isset( $state['sent'][ $type ][ $value ] ) || isset( $state['rejected'][ $type ][ $value ] ) ) {
				continue;
			}
			$entry = $state['pending'][ $type ][ $value ] ?? null;
			if ( $entry ) {
				if ( $primary && empty( $entry['primary'] ) ) {
					$state['pending'][ $type ][ $value ]['primary'] = true;
					$dirty = true;
				}
				continue;
			}
			if ( count( $state['pending'][ $type ] ?? array() ) >= self::KEEP_MAX ) {
				break;
			}
			$state['pending'][ $type ][ $value ] = array(
				'source'  => $source,
				'primary' => $primary,
			);
			++$added;
		}
		if ( $added > 0 || $dirty ) {
			self::save( $state );
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 60, self::CRON_HOOK );
			}
		}
		return $added;
	}

	/**
	 * Ergebnis von scan_content() vormerken.
	 *
	 * @param array<int, array{type: string, value: string, source: string}> $found Werte.
	 * @param string                                                         $source Herkunft statt „shortcode“ (z. B. aawp beim Umzug).
	 */
	public static function collect_found( array $found, string $source = '' ): int {
		$added = 0;
		foreach ( $found as $item ) {
			$from   = '' !== $source && 'shortcode' === $item['source'] ? $source : $item['source'];
			$added += self::collect( $item['type'], array( $item['value'] ), $from );
		}
		return $added;
	}

	/** Werte aus einem Beitrag: Inhalt und Feld „Amazon-Tracking-ID“. */
	public static function collect_post( int $post_id, string $content ): int {
		$added  = self::collect_found( self::scan_content( $content ) );
		$added += self::collect( 'amazon', self::beaver_values( get_post_meta( $post_id, self::BEAVER_META[0], true ) ), 'shortcode' );
		return $added + self::collect( 'amazon', array( TrackingId::for_post( $post_id ) ), 'post' );
	}

	/**
	 * Beitrag gespeichert.
	 *
	 * @param int      $post_id Beitrag.
	 * @param \WP_Post $post    Beitrag.
	 */
	public static function saved( $post_id, $post ): void {
		if ( ! self::enabled() || ! is_object( $post ) || ! in_array( (string) $post->post_status, self::CONTENT_STATUS, true ) ) {
			return;
		}
		if ( ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( (int) $post_id ) ) || ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( (int) $post_id ) ) ) {
			return;
		}
		self::collect_post( (int) $post_id, (string) $post->post_content );
	}

	/**
	 * Feld „Amazon-Tracking-ID“ geändert (auch über REST aus dem Block-Editor, das nach save_post schreibt).
	 *
	 * @param int    $meta_id    Meta-ID.
	 * @param int    $object_id  Beitrag.
	 * @param string $meta_key   Schlüssel.
	 * @param mixed  $meta_value Wert.
	 */
	public static function meta_changed( $meta_id, $object_id, $meta_key, $meta_value ): void {
		unset( $meta_id, $object_id );
		if ( TrackingId::META === $meta_key && is_scalar( $meta_value ) ) {
			self::collect( 'amazon', array( (string) $meta_value ), 'post' );
		} elseif ( in_array( $meta_key, self::BEAVER_META, true ) ) {
			// Beaver Builder speichert sein Layout (#81)
			self::collect( 'amazon', self::beaver_values( $meta_value ), 'shortcode' );
		}
	}

	/** AAWP: Standard-Tracking-ID(s) aus den Einstellungen; die erste als primary. */
	public static function collect_aawp_defaults(): int {
		$options = array();
		foreach ( self::AAWP_OPTIONS as $name ) {
			$value = get_option( $name, null );
			if ( null !== $value && false !== $value ) {
				$options[ $name ] = $value;
			}
		}
		$tags = self::aawp_default_tags( $options );
		if ( ! $tags ) {
			return 0;
		}
		return self::collect( 'amazon', array( array_shift( $tags ) ), 'aawp', true ) + self::collect( 'amazon', $tags, 'aawp' );
	}

	/**
	 * Standard-Tracking-ID aus den Einstellungen von ASA1 bzw. AmaLinks Pro (#77), die erste als primary, Herkunft
	 * „plugin“. BELEGT: ASA1 speichert sie in der Option _asa_amazon_tracking_id (Plugin-Code 1.10.3), AmaLinks Pro
	 * je Land in amalinkspro-options_<Land>_amazon_associate_ids_<n>_associate_id (ACF-Optionen, gelesen im Code von
	 * Lasso Lite). Gelesen werden nur diese Werte – nie Zugangsschlüssel.
	 */
	public static function collect_plugin_defaults( string $source ): int {
		$tags = array();
		if ( 'asa' === $source ) {
			$tags = array( (string) get_option( '_asa_amazon_tracking_id', '' ) );
		} elseif ( 'amalinks' === $source ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off read of the AmaLinks Pro tracking IDs for the move; WordPress has no API to read options by pattern.
			$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s LIMIT 50', $wpdb->options, $wpdb->esc_like( 'amalinkspro-options_' ) . '%associate_id' ), ARRAY_A );
			$options = array_column( $rows, 'option_value', 'option_name' );
			$tags    = AmaLinksMigration::default_tags( $options );
		}
		$tags = array_values( array_filter( array_map( 'trim', $tags ) ) );
		if ( ! $tags ) {
			return 0;
		}
		return self::collect( 'amazon', array( array_shift( $tags ) ), 'plugin', true ) + self::collect( 'amazon', $tags, 'plugin' );
	}

	/** ATKP: Tracking-Werte der Shops der aktuellen Unterseite (nur die Meta aus ATKP_META). */
	public static function collect_atkp(): int {
		global $wpdb;
		$keys = self::ATKP_META;
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off read of the ATKP shops for the move; $in holds only placeholders (array_fill), all values go through prepare(). The feed URL is only checked for being set.
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_status, m.meta_key, m.meta_value FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key IN ($in) WHERE p.post_type = %s",
				array_merge( array( $wpdb->posts, $wpdb->postmeta ), $keys, array( AtkpMigration::SHOP_TYPE ) )
			),
			ARRAY_A
		);
		$feeds = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key = 'atkp_shop_feedurl' AND meta_value <> ''", $wpdb->postmeta ) );
		$usage = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS shop_id, COUNT(*) AS n FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = 'atkp_product_shopid' WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') GROUP BY m.meta_value",
				$wpdb->posts,
				$wpdb->postmeta,
				AtkpMigration::PRODUCT_TYPE
			),
			ARRAY_A
		);
		// phpcs:enable
		$shops = array();
		foreach ( $rows as $row ) {
			$id                                              = (int) $row['ID'];
			$shops[ $id ][ (string) $row['meta_key'] ]     ??= substr( (string) $row['meta_value'], 0, 500 );
			$shops[ $id ]['trashed']                         = 'trash' === $row['post_status'];
		}
		foreach ( array_map( 'intval', $feeds ) as $id ) {
			if ( isset( $shops[ $id ] ) ) {
				$shops[ $id ]['has_feed'] = true;
			}
		}
		$counts = array();
		foreach ( $usage as $row ) {
			$counts[ (int) $row['shop_id'] ] = (int) $row['n'];
		}
		$added = 0;
		foreach ( self::atkp_values( $shops, $counts ) as $item ) {
			$added += self::collect( $item['type'], array( $item['value'] ), 'atkp', $item['primary'] );
		}
		return $added;
	}

	// ─── Versand ──────────────────────────────────────────────────────────────────

	/** Cron: je Typ ein Bündel senden; Rest folgt 30 s später, nach einem Fehler später (siehe RETRY_*). */
	public static function push(): void {
		if ( ! self::enabled() ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_HOOK );
			return;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );
		try {
			$retry = 0;
			foreach ( self::TYPES as $type ) {
				$pending = self::state()['pending'][ $type ] ?? array();
				if ( ! $pending ) {
					continue;
				}
				// Standardwerte zuerst – sie entscheiden beim Server über die Tracking-ID der Links
				uasort( $pending, static fn( $a, $b ) => (int) ! empty( $b['primary'] ) - (int) ! empty( $a['primary'] ) );
				$retry = self::send( $type, array_slice( $pending, 0, self::BATCH, true ) );
				if ( $retry > 0 ) {
					break;
				}
			}
			$state             = self::state();
			$state['last_run'] = time();
			self::save( $state );
			if ( $retry > 0 ) {
				wp_schedule_single_event( time() + $retry, self::CRON_HOOK );
			} elseif ( self::count( $state['pending'] ) > 0 && ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 30, self::CRON_HOOK );
			}
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Ein Bündel eines Typs senden und das Ergebnis merken.
	 *
	 * @param array<string, array{source: string, primary: bool}> $batch Wert → Herkunft.
	 * @return int 0 = erledigt, sonst Sekunden bis zum nächsten Versuch.
	 */
	private static function send( string $type, array $batch ): int {
		$tags = array();
		foreach ( $batch as $value => $entry ) {
			$tag = array(
				'value'  => (string) $value,
				'source' => (string) $entry['source'],
			);
			if ( ! empty( $entry['primary'] ) ) {
				$tag['primary'] = true;
			}
			$tags[] = $tag;
		}
		$client   = self::$client ?? new Client( Settings::api_key(), 20 );
		$response = $client->report_tracking(
			array(
				'shop' => $type,
				'tags' => $tags,
			)
		);
		$state = self::state();
		$code  = (int) ( $response['code'] ?? 0 );
		if ( empty( $response['ok'] ) ) {
			$message = '' !== (string) ( $response['error'] ?? '' ) ? (string) $response['error'] : __( 'The request failed.', 'affilinode' );
			if ( 400 === $code || 422 === $code ) {
				// Vom Server abgelehnt: nicht endlos wiederholen
				foreach ( array_keys( $batch ) as $value ) {
					$state['rejected'][ $type ][ (string) $value ] = 'invalid';
					unset( $state['pending'][ $type ][ $value ] );
				}
				$state['last_error'] = $message;
				self::save( $state );
				return 0;
			}
			$state['last_error'] = $message;
			$state['last_code']  = $code;
			self::save( $state );
			return in_array( $code, array( 401, 402, 403, 409 ), true ) ? self::RETRY_LONG : self::RETRY_SHORT;
		}
		$data    = (array) ( $response['data'] ?? array() );
		$skipped = array();
		foreach ( (array) ( $data['skipped'] ?? array() ) as $skip ) {
			$skipped[ strtolower( trim( (string) ( $skip['value'] ?? '' ) ) ) ] = (string) ( $skip['reason'] ?? 'invalid' );
		}
		foreach ( array_keys( $batch ) as $value ) {
			$value = (string) $value;
			unset( $state['pending'][ $type ][ $value ] );
			if ( isset( $skipped[ $value ] ) ) {
				$state['rejected'][ $type ][ $value ] = $skipped[ $value ];
			} else {
				$state['sent'][ $type ][ $value ] = true;
			}
		}
		foreach ( (array) ( $data['conflicts'] ?? array() ) as $conflict ) {
			$value = (string) ( $conflict['value'] ?? '' );
			if ( '' !== $value ) {
				$state['conflicts'][ $type ][ $value ] = array_map( 'strval', (array) ( $conflict['sites'] ?? array() ) );
			}
		}
		if ( isset( $data['shop']['name'] ) ) {
			$state['shops'][ $type ] = (string) $data['shop']['name'];
		}
		$state['last_error'] = '';
		$state['last_code']  = $code;
		self::save( $state );
		return 0;
	}

	// ─── Stand ────────────────────────────────────────────────────────────────────

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'pending'    => array(),
			'sent'       => array(),
			'rejected'   => array(),
			'conflicts'  => array(),
			'shops'      => array(),
			'last_run'   => 0,
			'last_error' => '',
			'last_code'  => 0,
			'scan'       => array(
				'running' => false,
				'after'   => 0,
				'scanned' => 0,
				'total'   => 0,
				'started' => 0,
				'done'    => 0,
			),
		);
	}

	/** @return array<string, mixed> */
	public static function state(): array {
		$stored = get_option( self::STATE, array() );
		$state  = array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
		foreach ( array( 'pending', 'sent', 'rejected', 'conflicts', 'shops' ) as $key ) {
			$state[ $key ] = is_array( $state[ $key ] ) ? $state[ $key ] : array();
		}
		$state['scan'] = array_merge( self::defaults()['scan'], (array) $state['scan'] );
		return $state;
	}

	/** @param array<string, mixed> $state Stand. */
	private static function save( array $state ): void {
		// Gemerkte Werte begrenzen (die ältesten fallen weg – schlimmstenfalls werden sie erneut gemeldet)
		foreach ( array( 'sent', 'rejected', 'conflicts' ) as $key ) {
			foreach ( $state[ $key ] as $type => $values ) {
				if ( is_array( $values ) && count( $values ) > self::KEEP_MAX ) {
					$state[ $key ][ $type ] = array_slice( $values, -self::KEEP_MAX, null, true );
				}
			}
		}
		update_option( self::STATE, array_intersect_key( $state, self::defaults() ), false );
	}

	/** @param array<string, array> $by_type Werte je Typ. */
	private static function count( array $by_type ): int {
		return array_sum( array_map( static fn( $values ) => is_array( $values ) ? count( $values ) : 0, $by_type ) );
	}

	/**
	 * Zahlen für die Anzeige.
	 *
	 * @return array{sent: int, pending: int, rejected: int, conflicts: int, error: string, last_run: int, shops: array<string, string>}
	 */
	public static function summary(): array {
		$state = self::state();
		return array(
			'sent'      => self::count( $state['sent'] ),
			'pending'   => self::count( $state['pending'] ),
			'rejected'  => self::count( $state['rejected'] ),
			'conflicts' => self::count( $state['conflicts'] ),
			'error'     => (string) $state['last_error'],
			'last_run'  => (int) $state['last_run'],
			'shops'     => array_map( 'strval', $state['shops'] ),
		);
	}

	/**
	 * Ein Satz für Einstellungen und Umzugsseite: „x Tracking-IDs an affilinode gemeldet, y offen – Grund“.
	 */
	public static function summary_text( array $summary ): string {
		/* translators: 1: number of tracking IDs reported, 2: number still waiting */
		$text = sprintf( __( '%1$s tracking IDs reported to affilinode, %2$s waiting', 'affilinode' ), number_format_i18n( $summary['sent'] ), number_format_i18n( $summary['pending'] ) );
		if ( $summary['pending'] > 0 && '' !== $summary['error'] ) {
			$text .= ' – ' . $summary['error'];
		}
		return $text . '.';
	}

	// ─── Abgleich aller Beiträge ─────────────────────────────────────────────────

	/** Abgleich beginnen (Knopf): Einstellungen von AAWP und ATKP, Feld am Beitrag, dann alle Beiträge in Häppchen. */
	public static function start_scan(): array {
		global $wpdb;
		$state         = self::state();
		$state['scan'] = array(
			'running' => true,
			'after'   => 0,
			'scanned' => 0,
			'total'   => self::post_count(),
			'started' => time(),
			'done'    => 0,
		);
		self::save( $state );
		self::collect_aawp_defaults();
		if ( Atkp::has_data() ) {
			self::collect_atkp();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off scan (button): all values of the post field at once.
		$values = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM %i WHERE meta_key = %s AND meta_value <> '' LIMIT 5000", $wpdb->postmeta, TrackingId::META ) );
		self::collect( 'amazon', array_map( 'strval', $values ), 'post' );
		return self::scan_step();
	}

	/**
	 * Ein Häppchen des Abgleichs: die nächsten Beiträge durchsuchen. Weiter in 5 s, am Ende sofort senden.
	 *
	 * @return array<string, mixed> Stand danach.
	 */
	public static function scan_step(): array {
		$state = self::state();
		$run   = $state['scan'];
		if ( empty( $run['running'] ) || ! self::enabled() ) {
			return $state;
		}
		$rows = self::posts_after( (int) $run['after'], self::SCAN_CHUNK );
		foreach ( $rows as $row ) {
			self::collect_found( self::scan_content( (string) $row['post_content'] ) );
			$run['after'] = (int) $row['ID'];
			++$run['scanned'];
		}
		foreach ( self::beaver_layouts( array_map( 'intval', array_column( $rows, 'ID' ) ) ) as $layout ) {
			self::collect( 'amazon', self::beaver_values( $layout ), 'shortcode' );
		}
		$state            = self::state();
		$done             = count( $rows ) < self::SCAN_CHUNK;
		$run['running']   = ! $done;
		$run['done']      = $done ? time() : 0;
		$state['scan']    = $run;
		self::save( $state );
		if ( $done ) {
			self::push();
		} elseif ( ! wp_next_scheduled( self::SCAN_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::SCAN_HOOK );
		}
		return self::state();
	}

	/**
	 * Beiträge nach ID (ohne Revisionen, Menüs, Customizer).
	 *
	 * @return array<int, array{ID: string, post_content: string}>
	 */
	private static function posts_after( int $after, int $limit ): array {
		global $wpdb;
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scan in batches (keyset pagination by ID). $status holds only placeholders (array_fill), all values go through prepare().
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM %i WHERE ID > %d AND post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') ORDER BY ID ASC LIMIT %d",
				array_merge( array( $wpdb->posts, $after ), self::CONTENT_STATUS, array( $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable
	}

	/**
	 * Beaver-Builder-Layouts (BEAVER_META) einiger Beiträge – eine Abfrage je Häppchen. Nur stdClass wird
	 * entpackt (so speichert Beaver seine Knoten), andere Klassen bleiben unvollständige Objekte ohne Werte.
	 *
	 * @param int[] $ids Beiträge.
	 * @return array<int, mixed>
	 */
	private static function beaver_layouts( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$keys = implode( ',', array_fill( 0, count( self::BEAVER_META ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Scan in batches; $in and $keys hold only placeholders (array_fill), all values go through prepare().
		$values = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM %i WHERE post_id IN ($in) AND meta_key IN ($keys)",
				array_merge( array( $wpdb->postmeta ), $ids, self::BEAVER_META )
			)
		);
		// phpcs:enable
		$out = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) && str_starts_with( $value, 'a:' ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Beaver stores its layout serialized; only stdClass is allowed (no object injection).
				$out[] = unserialize( $value, array( 'allowed_classes' => array( 'stdClass' ) ) );
			}
		}
		return $out;
	}

	private static function post_count(): int {
		global $wpdb;
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Progress count of the scan. $status holds only placeholders (array_fill), all values go through prepare().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset')",
				array_merge( array( $wpdb->posts ), self::CONTENT_STATUS )
			)
		);
		// phpcs:enable
	}

	// ─── Admin ───────────────────────────────────────────────────────────────────

	public static function handle_scan(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( self::enabled() ) {
			self::start_scan();
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::SLUG ) . '#acp-sec-tracking' );
		exit;
	}

	/**
	 * Stand in den Einstellungen (Abschnitt „Matomo-Tracking“).
	 *
	 * @param string $form Formular des Knopfs (id), außerhalb des Einstellungsformulars.
	 */
	public static function print_status( string $form ): void {
		$summary = self::summary();
		$state   = self::state();
		$run     = $state['scan'];
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<h3><?php esc_html_e( 'Tracking IDs for the reports', 'affilinode' ); ?></h3>
		<div class="acp-sync">
			<p class="description"><?php esc_html_e( 'affilinode assigns revenue to this website by its tracking IDs. The plugin reports the Amazon tracking IDs, Awin clickrefs, eBay campaign IDs and network sub IDs it finds in posts, shortcodes and a move from AAWP or Affiliate Toolkit, so that sales with older IDs are assigned too. They count for the reports only – links keep the tracking ID from the affilinode dashboard. Only where none is set there yet, the standard tracking ID from AAWP or Affiliate Toolkit becomes the tracking ID of the links.', 'affilinode' ); ?></p>
			<p class="description">
				<?php
				if ( ! self::enabled() ) {
					esc_html_e( 'Enter the API key to use this.', 'affilinode' );
				} else {
					echo esc_html( self::summary_text( $summary ) );
					if ( $summary['rejected'] > 0 ) {
						echo '<br>';
						/* translators: %s: number of values */
						echo esc_html( sprintf( __( 'Not accepted (invalid or more than 50 per shop): %s', 'affilinode' ), number_format_i18n( $summary['rejected'] ) ) );
					}
					if ( $summary['conflicts'] > 0 ) {
						echo '<br>';
						/* translators: %s: number of values */
						echo esc_html( sprintf( __( 'Also used by another website in your affilinode account (sales with them stay unassigned): %s', 'affilinode' ), number_format_i18n( $summary['conflicts'] ) ) );
					}
					if ( ! empty( $run['running'] ) ) {
						echo '<br>';
						/* translators: 1: posts searched, 2: posts in total */
						echo esc_html( sprintf( __( 'Searching all posts: %1$s of %2$s – continues in the background.', 'affilinode' ), number_format_i18n( (int) $run['scanned'] ), number_format_i18n( (int) $run['total'] ) ) );
					} elseif ( (int) $run['done'] > 0 ) {
						echo '<br>';
						/* translators: 1: number of posts, 2: date and time */
						echo esc_html( sprintf( __( 'All %1$s posts searched on %2$s.', 'affilinode' ), number_format_i18n( (int) $run['scanned'] ), wp_date( $format, (int) $run['done'] ) ) );
					}
				}
				?>
			</p>
			<?php if ( self::enabled() ) : ?>
				<p><button type="submit" class="button" form="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Reconcile tracking IDs now', 'affilinode' ); ?></button></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Eigenes Formular für den Knopf – außerhalb des Einstellungsformulars. */
	public static function print_form( string $id ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $id ); ?>" hidden>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, '_wpnonce', true ); ?>
		</form>
		<?php
	}
}
