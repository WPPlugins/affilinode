<?php
/**
 * Umzug, optionaler Schritt „Beiträge umschreiben“: Shortcodes und Blöcke von Lasso, AmaLinks Pro und ASA1/ASA2 sowie
 * Amazon-Links (SiteStripe) in affilinode-Shortcodes umwandeln – mit Vorschau, einzeln oder gesammelt, und
 * rückgängig zu machen.
 *
 * - Vorschau: scan() listet je Beitrag jede Fundstelle mit altem Text, Ersatz, ASIN und Tracking-ID. Nichts wird
 *   gespeichert.
 * - Umschreiben: rewrite() sichert den Stand davor als Revision (wp_save_post_revision; ohne Revisionen für den
 *   Beitragstyp als Meta _affilinode_rewrite_backup) und speichert den neuen Inhalt mit wp_update_post (dabei
 *   entsteht wie beim Bearbeiten eine weitere Revision). In _affilinode_rewrite stehen Zeitpunkt, Quelle, Anzahl,
 *   Revision und die Prüfsumme des neuen Inhalts.
 * - Rückgängig: undo() setzt den Inhalt aus der gesicherten Revision zurück – nur, solange der Beitrag seit dem
 *   Umschreiben unverändert ist (sonst über „Revisionen“ im Editor).
 * - Kurzlinks (amzn.to, amzn.eu …): resolve_short() löst sie nur auf ausdrücklichen Knopfdruck auf – je Aufruf
 *   höchstens SHORT_BATCH Adressen, eine Sekunde Pause dazwischen, eine HEAD-Anfrage ohne Weiterleitung mit dem
 *   User-Agent aus user_agent(), ohne Cookies und ohne Adresse der Website. Der Weiterleitung selbst wird nicht
 *   gefolgt: Abgerufen wird nur der Kurzlink-Dienst, nie eine Amazon-Produktseite. Vorher wird die robots.txt des
 *   Kurzlink-Hosts gelesen (1 Tag gecacht); verbietet sie den Pfad, bleibt der Kurzlink unaufgelöst. Stand 10/2026:
 *   amzn.to läuft bei Bitly, robots.txt „User-Agent: * / Disallow:“ (alles erlaubt); amzn.eu (Amazons eigener
 *   Kurzlink-Dienst) hat keine robots.txt (404 → keine Regeln). Übernommen wird nur ein Ziel auf einem
 *   Amazon-Marktplatz. Amazons Program Policies verbieten Kurzlinks nicht, nur solche, die verschleiern, dass der
 *   Link zu Amazon führt – das Umwandeln in affilinode-Links (direkt auf amazon.<tld>) ändert daran nichts.
 *
 * Fremde Affiliate-Links (Lasso-Links auf andere Shops) werden nie ersetzt: Sie bleiben als normaler Link mit
 * demselben Ziel stehen (MigrationRewrite::link_html()).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class PostRewrite {

	/** Quellen, die sich umschreiben lassen. */
	public const SOURCES = array( 'lasso', 'amalinks', 'asa', 'sitestripe' );

	public const META        = '_affilinode_rewrite';
	public const BACKUP_META = '_affilinode_rewrite_backup';

	/** Aufgelöste Kurzlinks je Site (ohne Autoload): map, queue, cursor, done. */
	public const SHORT_OPTION = 'affilinode_short_links';

	/** Kurzlinks je Aufruf (eine Sekunde Pause dazwischen). */
	public const SHORT_BATCH = 5;

	/** Höchstens so viele gemerkte Kurzlinks je Site. */
	public const SHORT_MAX = 5000;

	/** Beiträge je Schritt der Vorschau. */
	public const SCAN_CHUNK = 25;

	/** Beiträge je Aufruf beim Umschreiben. */
	public const REWRITE_MAX = 10;

	/** Post-Status, deren Inhalte durchsucht werden (wie beim Umzug). */
	private const CONTENT_STATUS = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Meta-Felder, in denen Seitenbauer ihren Inhalt als JSON bzw. serialisierte Daten ablegen (Oxygen ct_builder_json
	 * und ct_builder_shortcodes, Elementor, Bricks, Beaver Builder, Page Builder by SiteOrigin). Der Umzug sucht dort mit nach
	 * Amazon-Links (SiteStripe) und überträgt Produkte und Tracking-IDs; umgeschrieben wird nur der Beitragstext. Eigene
	 * Felder (ACF …) ergänzt der Filter `affilinode_migration_meta_keys`.
	 */
	public const BUILDER_META_KEYS = array( 'ct_builder_json', 'ct_builder_shortcodes', '_elementor_data', '_bricks_page_content_2', '_fl_builder_data', 'panels_data' );

	/** Höchstlänge eines Meta-Werts, der durchsucht wird (Bytes) – größere werden übersprungen. */
	public const META_MAX_BYTES = 2000000;

	/**
	 * Meta-Felder, die der Umzug nach Amazon-Links durchsucht.
	 *
	 * @return string[]
	 */
	public static function meta_keys(): array {
		$keys = (array) Hooks::filter( 'migration_meta_keys', self::BUILDER_META_KEYS );
		return array_values( array_unique( array_filter( array_map( 'strval', $keys ), static fn( $k ) => '' !== $k && strlen( $k ) <= 191 ) ) );
	}

	/**
	 * Alle Zeichenketten eines Meta-Werts (JSON, serialisierte Daten oder Text) hintereinander, damit AmazonLinks::find()
	 * auch Links in den Elementen von Seitenbauern findet. JSON-Maskierungen (\/, &, \") sind dabei aufgelöst.
	 * Reine Funktion: ohne WordPress (unserialize nur für Werte ohne Objekte).
	 *
	 * @param mixed $value Wert aus wp_postmeta.
	 */
	public static function flatten_strings( $value ): string {
		if ( is_string( $value ) ) {
			$trim = ltrim( $value );
			if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) ) {
				$decoded = json_decode( $value, true );
				if ( is_array( $decoded ) ) {
					return self::flatten_strings( $decoded );
				}
			} elseif ( preg_match( '/^[aOs]:\d+:/', $trim ) ) {
				// Serialisierte Daten (PHP): Objekte werden nicht wiederhergestellt (Sicherheit), Arrays schon
				$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Value of postmeta, objects are not instantiated.
				if ( is_array( $data ) ) {
					return self::flatten_strings( $data );
				}
			}
			return $value;
		}
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				$text = self::flatten_strings( $item );
				if ( '' !== $text ) {
					$parts[] = $text;
				}
			}
			return implode( "\n", $parts );
		}
		return '';
	}

	/**
	 * Text der Meta-Felder eines Beitrags, die Amazon-Links enthalten können (meta_keys()). Nur Werte, die „amazon“ oder
	 * „amzn“ nennen; leer, wenn es nichts gibt.
	 */
	public static function meta_text( int $post_id ): string {
		$parts = array();
		foreach ( self::meta_keys() as $key ) {
			foreach ( (array) get_post_meta( $post_id, $key, false ) as $value ) {
				if ( is_string( $value ) && strlen( $value ) > self::META_MAX_BYTES ) {
					continue;
				}
				$text = self::flatten_strings( $value );
				if ( '' !== $text && preg_match( '/amazon|amzn/i', $text ) ) {
					$parts[] = $text;
				}
			}
		}
		return implode( "\n", $parts );
	}

	/**
	 * Inhalt, in dem der Umzug nach Links sucht: bei SiteStripe der Beitragstext und die Felder der Seitenbauer; sonst der
	 * Beitragstext. Umgeschrieben wird immer nur der Beitragstext.
	 *
	 * @param array{ID: string, post_content: string} $row Beitrag.
	 */
	public static function scan_content( string $source, array $row ): string {
		$content = (string) $row['post_content'];
		return 'sitestripe' === $source ? $content . "\n" . self::meta_text( (int) $row['ID'] ) : $content;
	}

	/**
	 * Textstellen, an denen Beiträge einer Quelle zu erkennen sind (SQL LIKE).
	 *
	 * @return string[]
	 */
	public static function needles( string $source ): array {
		return match ( $source ) {
			'lasso'      => LassoMigration::NEEDLES,
			'amalinks'   => AmaLinksMigration::NEEDLES,
			'asa'        => AsaMigration::NEEDLES,
			'sitestripe' => array( 'amazon.', 'amzn.to/', 'amzn.eu/', 'amzn.asia/', 'a.co/', 'amazon-adsystem.com' ),
			default      => array(),
		};
	}

	/**
	 * Ersetzungen eines Beitragsinhalts (reine Zuordnung über die Kompatibilitätsklassen, die Lasso-Links aus der
	 * Datenbank lesen). Fundstellen ohne Ersatz (Hinweise, Kurzlinks ohne Ziel) stehen mit to = '' dabei.
	 *
	 * @param array{mode?: string, keep_tag?: bool, resolved?: array<string, string>} $opt Optionen (SiteStripe).
	 * @return array<int, array{from: string, to: string, kind: string, asin: string, tag: string}>
	 */
	public static function changes( string $source, string $content, array $opt = array() ): array {
		$out = array();
		$add = static function ( string $from, string $to, string $kind, string $asin = '', string $tag = '' ) use ( &$out ): void {
			$out[] = array(
				'from' => $from,
				'to'   => $to,
				'kind' => $kind,
				'asin' => $asin,
				'tag'  => $tag,
			);
		};
		switch ( $source ) {
			case 'lasso':
				// Der Block speichert seinen Shortcode im HTML: ganzer Block wird ersetzt, der Shortcode darin nicht einzeln
				$rest = $content;
				foreach ( MigrationRewrite::blocks( $content, LassoMigration::BLOCK_PREFIX ) as $block ) {
					$atts     = LassoMigration::block_atts( $block['attrs'] );
					$resolved = $atts ? Lasso::resolve( $atts ) : array( 'note', array() );
					$add( $block['html'], MigrationRewrite::block_wrap( MigrationRewrite::from_mapped( $resolved ) ), 'block', self::asin_of( $resolved ), (string) ( $resolved[1]['tracking'] ?? '' ) );
					$rest = str_replace( $block['html'], '', $rest );
				}
				foreach ( LassoMigration::shortcodes( $rest ) as $code ) {
					$resolved = Lasso::resolve( $code['atts'] );
					$add( $code['html'], MigrationRewrite::from_mapped( $resolved ), 'shortcode', self::asin_of( $resolved ), (string) ( $resolved[1]['tracking'] ?? '' ) );
				}
				// Links im Text (data-lasso-id): Ohne Lasso leitet die Lasso-Adresse der Website nicht mehr weiter
				foreach ( LassoMigration::anchors( $rest ) as $anchor ) {
					$resolved = LassoMigration::map_anchor( $anchor, Lasso::record( $anchor['id'] ) );
					$add( $anchor['html'], MigrationRewrite::from_mapped( $resolved ), 'link', self::asin_of( $resolved ), (string) ( $resolved[1]['tracking'] ?? '' ) );
				}
				break;
			case 'amalinks':
				$rest   = $content;
				$blocks = array_merge( MigrationRewrite::blocks( $content, AmaLinksMigration::BLOCK_PREFIX ), MigrationRewrite::blocks( $content, AmaLinksMigration::BLOCK_PREFIX_MAIN ) );
				foreach ( $blocks as $block ) {
					$code = AmaLinksMigration::block_atts( $block['attrs'], $block['html'] );
					if ( null === $code ) {
						continue; // z. B. Textlink-Block mit HTML-Link: zeigt direkt auf Amazon (Quelle „Amazon-Links“)
					}
					$resolved = AmaLinks::resolve( $code['tag'], $code['atts'], $code['content'] );
					$add( $block['html'], MigrationRewrite::block_wrap( MigrationRewrite::from_mapped( $resolved ) ), 'block', self::asin_of( $resolved ), (string) ( $resolved[1]['tracking'] ?? '' ) );
					$rest = str_replace( $block['html'], '', $rest );
				}
				foreach ( AmaLinksMigration::shortcodes( $rest ) as $code ) {
					$resolved = AmaLinks::resolve( $code['tag'], $code['atts'], $code['content'] );
					$add( $code['html'], MigrationRewrite::from_mapped( $resolved ), 'shortcode', self::asin_of( $resolved ), (string) ( $resolved[1]['tracking'] ?? '' ) );
				}
				break;
			case 'asa':
				foreach ( AsaMigration::shortcodes( $content ) as $code ) {
					$resolved = Asa::resolve( $code['tag'], $code['atts'], $code['content'] );
					$add( $code['html'], MigrationRewrite::from_mapped( $resolved ), 'shortcode', self::asin_of( $resolved ), (string) ( $resolved[1]['tracking'] ?? '' ) );
				}
				break;
			case 'sitestripe':
				$mode = (string) ( $opt['mode'] ?? 'auto' );
				$keep = (bool) ( $opt['keep_tag'] ?? true );
				$replaced = array();
				foreach ( AmazonLinks::find( $content, (array) ( $opt['resolved'] ?? array() ) ) as $found ) {
					$to = MigrationRewrite::amazon_link( $found, $mode, $keep );
					$add( $found['html'], $to, $found['short'] ? 'short' : $found['kind'], $found['asin'], $found['tag'] );
					if ( '' !== $to && '' !== $found['asin'] ) {
						$replaced[ $found['asin'] ] = true;
					}
				}
				// Zählpixel der alten SiteStripe-Ausgabe (1×1-Bild) ohne Link davor: mit dem Link entfällt auch das Pixel
				foreach ( AmazonLinks::pixels( $content ) as $pixel ) {
					$covered = false;
					foreach ( $out as $change ) {
						$covered = $covered || str_contains( $change['from'], $pixel['html'] );
					}
					if ( ! $covered && isset( $replaced[ $pixel['asin'] ] ) ) {
						$add( $pixel['html'], MigrationRewrite::REMOVE, 'pixel', $pixel['asin'], $pixel['tag'] );
					}
				}
				break;
		}
		return $out;
	}

	/**
	 * Erste ASIN einer Zuordnung (für die Liste).
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 */
	private static function asin_of( array $resolved ): string {
		$atts = (array) ( $resolved[1] ?? array() );
		$ids  = (string) ( $atts['id'] ?? $atts['ids'] ?? '' );
		return preg_match( '/asin:([A-Z0-9]{10})/', $ids, $m ) ? $m[1] : '';
	}

	// ─── Vorschau ────────────────────────────────────────────────────────────

	/**
	 * Nächste Beiträge mit Fundstellen der Quelle (bzw. schon umgeschriebene) ab $after.
	 *
	 * @param array{mode?: string, keep_tag?: bool} $opt Optionen.
	 * @return array{posts: array<int, array<string, mixed>>, cursor: int, done: bool}
	 */
	public static function scan( string $source, int $after, array $opt = array() ): array {
		$opt['resolved'] = self::resolved_map();
		$rows            = self::posts( $source, $after, self::SCAN_CHUNK );
		$posts           = array();
		$cursor          = $after;
		foreach ( $rows as $row ) {
			$cursor = (int) $row['ID'];
			$entry  = self::row( $source, $row, $opt );
			if ( null !== $entry ) {
				$posts[] = $entry;
			}
		}
		return array(
			'posts'  => $posts,
			'cursor' => $cursor,
			'done'   => count( $rows ) < self::SCAN_CHUNK,
		);
	}

	/**
	 * Zeile der Vorschau für einen Beitrag (nach dem Umschreiben bzw. Rückgängig neu gelesen); null = nichts zu zeigen.
	 *
	 * @param array{mode?: string, keep_tag?: bool} $opt Optionen.
	 * @return array<string, mixed>|null
	 */
	public static function row_for( string $source, int $post_id, array $opt = array() ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$opt['resolved'] = self::resolved_map();
		return self::row(
			$source,
			array(
				'ID'           => (string) $post->ID,
				'post_title'   => (string) $post->post_title,
				'post_content' => (string) $post->post_content,
				'post_type'    => (string) $post->post_type,
				'post_status'  => (string) $post->post_status,
			),
			$opt
		);
	}

	/**
	 * @param array{ID: string, post_title: string, post_content: string, post_type: string, post_status: string} $row Beitrag.
	 * @param array<string, mixed>                                                                                 $opt Optionen samt resolved.
	 * @return array<string, mixed>|null
	 */
	private static function row( string $source, array $row, array $opt ): ?array {
		$id    = (int) $row['ID'];
		$items = self::changes( $source, (string) $row['post_content'], $opt );
		$meta  = get_post_meta( $id, self::META, true );
		$meta  = is_array( $meta ) && ( $meta['source'] ?? '' ) === $source ? $meta : null;
		if ( ! $items && ! $meta ) {
			return null;
		}
		return array(
			'id'        => $id,
			'title'     => '' !== (string) $row['post_title'] ? (string) $row['post_title'] : '#' . $id,
			'type'      => (string) $row['post_type'],
			'status'    => (string) $row['post_status'],
			'edit'      => (string) get_edit_post_link( $id, 'raw' ),
			'items'     => array_map(
				static fn( array $item ): array => array(
					'kind' => $item['kind'],
					'asin' => $item['asin'],
					'tag'  => $item['tag'],
					'from' => self::excerpt( $item['from'] ),
					'to'   => MigrationRewrite::REMOVE === $item['to'] ? __( '(removed)', 'affilinode' ) : $item['to'],
				),
				array_slice( $items, 0, 100 )
			),
			'open'      => count( array_filter( $items, static fn( $i ) => '' === $i['to'] ) ),
			'rewritten' => $meta ? array(
				'at'    => (int) ( $meta['at'] ?? 0 ),
				'count' => (int) ( $meta['count'] ?? 0 ),
				'undo'  => MigrationRewrite::hash( (string) $row['post_content'] ) === (string) ( $meta['hash'] ?? '' ),
			) : null,
		);
	}

	/** Alter Text für die Liste: höchstens 240 Zeichen, Leerraum zusammengefasst. */
	private static function excerpt( string $html ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $html ) );
		return function_exists( 'mb_strlen' ) && mb_strlen( $text ) > 240 ? mb_substr( $text, 0, 239 ) . '…' : $text;
	}

	/**
	 * Beiträge mit Fundstellen der Quelle oder mit Umschreib-Vermerk, nach ID (auch für Analyse und Umzug).
	 *
	 * @return array<int, array{ID: string, post_title: string, post_content: string, post_type: string, post_status: string}>
	 */
	public static function posts( string $source, int $after, int $limit ): array {
		global $wpdb;
		$needles = self::needles( $source );
		if ( ! $needles ) {
			return array();
		}
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		$where  = implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) );
		// Meta-Felder von Seitenbauern (nur SiteStripe); sonst ein Feld, das es nie gibt – über den Index auf meta_key
		$meta_keys  = self::meta_keys_for( $source );
		$meta_marks = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Admin preview in batches (keyset pagination by ID); WP_Query cannot filter post_content with LIKE. $status, $where and $meta_marks hold only placeholders (array_fill), all values go through prepare().
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_content, post_type, post_status FROM %i WHERE ID > %d AND post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset', 'wp_template', 'wp_template_part') AND (($where) OR ID IN (SELECT post_id FROM %i WHERE meta_key = %s) OR ID IN (SELECT post_id FROM %i WHERE meta_key IN ($meta_marks) AND (meta_value LIKE %s OR meta_value LIKE %s))) ORDER BY ID ASC LIMIT %d",
				array_merge(
					array( $wpdb->posts, $after ),
					self::CONTENT_STATUS,
					array_map( static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles ),
					array( $wpdb->postmeta, self::META, $wpdb->postmeta ),
					$meta_keys,
					array( '%amazon.%', '%amzn.%', $limit )
				)
			),
			ARRAY_A
		);
		// phpcs:enable
	}

	/**
	 * Meta-Felder, in denen der Umzug nach Links sucht: bei SiteStripe die der Seitenbauer (meta_keys()), sonst ein Feld,
	 * das es nie gibt (die Abfrage bleibt gleich gebaut).
	 *
	 * @return string[]
	 */
	private static function meta_keys_for( string $source ): array {
		$keys = 'sitestripe' === $source ? self::meta_keys() : array();
		return $keys ? $keys : array( '_affilinode_no_such_meta' );
	}

	/** Anzahl der Beiträge mit Fundstellen der Quelle (für den Fortschritt des Umzugs). */
	public static function count_posts( string $source ): int {
		global $wpdb;
		$needles = self::needles( $source );
		if ( ! $needles ) {
			return 0;
		}
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		$where  = implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) );
		$meta_keys  = self::meta_keys_for( $source );
		$meta_marks = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Progress count of the migration. $status, $where and $meta_marks hold only placeholders (array_fill), all values go through prepare().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset', 'wp_template', 'wp_template_part') AND (($where) OR ID IN (SELECT post_id FROM %i WHERE meta_key IN ($meta_marks) AND (meta_value LIKE %s OR meta_value LIKE %s)))",
				array_merge(
					array( $wpdb->posts ),
					self::CONTENT_STATUS,
					array_map( static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles ),
					array( $wpdb->postmeta ),
					$meta_keys,
					array( '%amazon.%', '%amzn.%' )
				)
			)
		);
		// phpcs:enable
	}

	// ─── Umschreiben und Rückgängig ──────────────────────────────────────────

	/**
	 * Einen Beitrag umschreiben (bzw. mit $dry nur zählen).
	 *
	 * @param array{mode?: string, keep_tag?: bool} $opt Optionen.
	 * @return array{ok: bool, id: int, count: int, open: int, message?: string}
	 */
	public static function rewrite( int $post_id, string $source, array $opt = array(), bool $dry = false ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
			return self::fail( $post_id, __( 'This post cannot be edited.', 'affilinode' ) );
		}
		$opt['resolved']       = self::resolved_map();
		$changes               = self::changes( $source, (string) $post->post_content, $opt );
		[ $content, $count ]   = MigrationRewrite::apply( (string) $post->post_content, $changes );
		$open                  = count( array_filter( $changes, static fn( $c ) => '' === $c['to'] ) );
		if ( $dry || 0 === $count ) {
			return array(
				'ok'    => true,
				'id'    => $post_id,
				'count' => $count,
				'open'  => $open,
			);
		}

		// Stand davor sichern: als Revision, sonst (Revisionen aus) als Meta
		$revision = self::save_revision( $post );
		if ( 0 === $revision ) {
			update_post_meta( $post_id, self::BACKUP_META, wp_slash( (string) $post->post_content ) );
		}

		$result = self::save_content( $post_id, $content );
		if ( is_wp_error( $result ) ) {
			return self::fail( $post_id, $result->get_error_message() );
		}
		$saved = get_post( $post_id );
		update_post_meta(
			$post_id,
			self::META,
			array(
				'at'       => time(),
				'source'   => $source,
				'count'    => $count,
				'revision' => $revision,
				'hash'     => MigrationRewrite::hash( $saved instanceof \WP_Post ? (string) $saved->post_content : $content ),
			)
		);
		// Tracking-IDs der umgewandelten Links bleiben für die Auswertung bekannt (TrackingSync, wie beim Speichern)
		$tags = array_values( array_unique( array_filter( array_column( $changes, 'tag' ) ) ) );
		if ( $tags ) {
			TrackingSync::collect( 'amazon', $tags, 'post' );
		}
		return array(
			'ok'    => true,
			'id'    => $post_id,
			'count' => $count,
			'open'  => $open,
		);
	}

	/**
	 * Stand vor dem Umschreiben als Revision sichern (auch für Legacy.php, #147). 0 = keine Revision (für den
	 * Beitragstyp aus) – dann sichert der Aufrufer den Inhalt selbst.
	 */
	public static function save_revision( \WP_Post $post ): int {
		if ( ! function_exists( 'wp_revisions_enabled' ) || ! wp_revisions_enabled( $post ) ) {
			return 0;
		}
		$saved = wp_save_post_revision( (int) $post->ID );
		if ( is_int( $saved ) && $saved > 0 ) {
			return $saved;
		}
		// Keine Änderung seit der letzten Revision: die letzte ist der Stand davor
		$latest = wp_get_post_revisions( (int) $post->ID, array( 'numberposts' => 1 ) );
		$latest = $latest ? reset( $latest ) : null;
		if ( $latest instanceof \WP_Post && MigrationRewrite::hash( (string) $latest->post_content ) === MigrationRewrite::hash( (string) $post->post_content ) ) {
			return (int) $latest->ID;
		}
		return 0;
	}

	/**
	 * Umschreiben rückgängig machen: Inhalt aus der gesicherten Revision (bzw. Meta) zurücksetzen.
	 *
	 * @return array{ok: bool, id: int, count: int, open: int, message?: string}
	 */
	public static function undo( int $post_id ): array {
		$post = get_post( $post_id );
		$meta = get_post_meta( $post_id, self::META, true );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) || ! is_array( $meta ) ) {
			return self::fail( $post_id, __( 'There is nothing to undo for this post.', 'affilinode' ) );
		}
		if ( MigrationRewrite::hash( (string) $post->post_content ) !== (string) ( $meta['hash'] ?? '' ) ) {
			return self::fail( $post_id, __( 'The post was edited after the conversion. Please restore an earlier version under “Revisions” in the editor.', 'affilinode' ) );
		}
		$before   = null;
		$revision = (int) ( $meta['revision'] ?? 0 );
		if ( $revision > 0 ) {
			$rev = wp_get_post_revision( $revision );
			if ( $rev instanceof \WP_Post && (int) $rev->post_parent === $post_id ) {
				$before = (string) $rev->post_content;
			}
		} else {
			$backup = get_post_meta( $post_id, self::BACKUP_META, true );
			$before = is_string( $backup ) && '' !== $backup ? $backup : null;
		}
		if ( null === $before ) {
			return self::fail( $post_id, __( 'The saved version before the conversion no longer exists. Please use “Revisions” in the editor.', 'affilinode' ) );
		}
		$result = self::save_content( $post_id, $before );
		if ( is_wp_error( $result ) ) {
			return self::fail( $post_id, $result->get_error_message() );
		}
		delete_post_meta( $post_id, self::META );
		delete_post_meta( $post_id, self::BACKUP_META );
		return array(
			'ok'    => true,
			'id'    => $post_id,
			'count' => (int) ( $meta['count'] ?? 0 ),
			'open'  => 0,
		);
	}

	/**
	 * Darf ein vom Plugin geänderter Inhalt ohne kses gespeichert werden (Audit H2)? Nur, wenn der handelnde Benutzer
	 * unfiltered_html hat oder der Autor des Beitrags – dann ist der übrige Inhalt ohnehin ungefiltert vertrauenswürdig
	 * (z. B. iframes eines Super-Admins, die ein Admin einer Multisite-Unterseite nicht verlieren soll; WP-Cron und
	 * WP-CLI ohne Benutzer). Sonst läuft der ganze Inhalt durch wp_kses_post – wie beim Speichern im Editor.
	 */
	public static function may_save_unfiltered( int $post_id ): bool {
		if ( function_exists( 'current_user_can' ) && current_user_can( 'unfiltered_html' ) ) {
			return true;
		}
		$author = function_exists( 'get_post_field' ) ? (int) get_post_field( 'post_author', $post_id ) : 0;
		return $author > 0 && function_exists( 'user_can' ) && user_can( $author, 'unfiltered_html' );
	}

	/**
	 * Inhalt speichern. Der übrige Inhalt ist der gespeicherte Text des Beitrags, ersetzt werden nur die
	 * Fundstellen – deshalb ohne den kses-Filter, sofern Benutzer oder Autor unfiltered_html haben
	 * (may_save_unfiltered()); sonst bereinigt wp_kses_post den ganzen Inhalt. Auch für Legacy.php (#147), die
	 * Kennzeichnungsprüfung (Disclosure.php) und den Link-Wächter (LinkGuard.php).
	 *
	 * @return int|\WP_Error
	 */
	public static function save_content( int $post_id, string $content ) {
		if ( ! self::may_save_unfiltered( $post_id ) ) {
			// kses bleibt an (content_save_pre); zusätzlich hier, falls ein anderes Plugin die Filter abgeschaltet hat
			return wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => function_exists( 'wp_kses_post' ) ? wp_kses_post( $content ) : $content,
					)
				),
				true
			);
		}
		$kses = function_exists( 'has_filter' ) && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			return wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
					)
				),
				true
			);
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * @return array{ok: bool, id: int, count: int, open: int, message: string}
	 */
	private static function fail( int $post_id, string $message ): array {
		return array(
			'ok'      => false,
			'id'      => $post_id,
			'count'   => 0,
			'open'    => 0,
			'message' => $message,
		);
	}

	// ─── Kurzlinks ───────────────────────────────────────────────────────────

	/**
	 * Aufgelöste Kurzlinks dieser Site: Schlüssel (AmazonLinks::short_key()) → Zieladresse.
	 *
	 * @return array<string, string>
	 */
	public static function resolved_map(): array {
		$state = self::short_state();
		$out   = array();
		foreach ( (array) $state['map'] as $key => $entry ) {
			if ( 'ok' === ( $entry['s'] ?? '' ) && '' !== (string) ( $entry['to'] ?? '' ) ) {
				$out[ (string) $key ] = (string) $entry['to'];
			}
		}
		return $out;
	}

	/**
	 * @return array{map: array<string, array{to: string, s: string, at: int}>, queue: string[], cursor: int, done: bool}
	 */
	private static function short_state(): array {
		$state = get_option( self::SHORT_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'map'    => (array) ( $state['map'] ?? array() ),
			'queue'  => array_values( (array) ( $state['queue'] ?? array() ) ),
			'cursor' => (int) ( $state['cursor'] ?? 0 ),
			'done'   => (bool) ( $state['done'] ?? false ),
		);
	}

	/**
	 * Nächste Kurzlinks auflösen (nur auf Knopfdruck, siehe Kopf). $retry: fehlgeschlagene erneut versuchen und
	 * die Beiträge noch einmal durchsuchen.
	 *
	 * @return array{resolved: int, failed: int, blocked: int, foreign: int, open: int, done: bool, total: int}
	 */
	public static function resolve_short( bool $retry = false ): array {
		$state = self::short_state();
		if ( $retry ) {
			$state['map']    = array_filter( $state['map'], static fn( $e ) => 'ok' === ( $e['s'] ?? '' ) || 'foreign' === ( $e['s'] ?? '' ) );
			$state['cursor'] = 0;
			$state['done']   = false;
		}
		// Warteschlange füllen: Beiträge mit Kurzlinks ab cursor
		$rounds = 0;
		while ( count( $state['queue'] ) < self::SHORT_BATCH && ! $state['done'] && $rounds++ < 10 ) {
			$rows = self::posts( 'sitestripe', $state['cursor'], 50 );
			foreach ( $rows as $row ) {
				$state['cursor'] = (int) $row['ID'];
				foreach ( AmazonLinks::short_links( (string) $row['post_content'] ) as $key ) {
					if ( ! isset( $state['map'][ $key ] ) && ! in_array( $key, $state['queue'], true ) ) {
						$state['queue'][] = $key;
					}
				}
			}
			if ( count( $rows ) < 50 ) {
				$state['done'] = true;
			}
		}

		$counts = array_fill_keys( array( 'ok', 'failed', 'blocked', 'foreign' ), 0 );
		$first  = true;
		while ( $state['queue'] && array_sum( $counts ) < self::SHORT_BATCH ) {
			$key = (string) array_shift( $state['queue'] );
			if ( ! $first ) {
				sleep( 1 );
			}
			$first                 = false;
			[ $status, $target ]   = self::resolve_one( $key );
			$state['map'][ $key ]  = array(
				'to' => $target,
				's'  => $status,
				'at' => time(),
			);
			$counts[ $status ]     = ( $counts[ $status ] ?? 0 ) + 1;
		}
		if ( count( $state['map'] ) > self::SHORT_MAX ) {
			$state['map'] = array_slice( $state['map'], -self::SHORT_MAX, null, true );
		}
		update_option( self::SHORT_OPTION, $state, false );

		$all = array_count_values( array_map( static fn( $e ) => (string) ( $e['s'] ?? '' ), $state['map'] ) );
		return array(
			'resolved' => (int) ( $all['ok'] ?? 0 ),
			'failed'   => (int) ( $all['failed'] ?? 0 ),
			'blocked'  => (int) ( $all['blocked'] ?? 0 ),
			'foreign'  => (int) ( $all['foreign'] ?? 0 ),
			'open'     => count( $state['queue'] ),
			'done'     => $state['done'] && ! $state['queue'],
			'total'    => count( $state['map'] ),
			'batch'    => $counts,
		);
	}

	/**
	 * Einen Kurzlink auflösen: robots.txt prüfen, HEAD ohne Weiterleitung, Location lesen (eine weitere Stufe nur,
	 * wenn sie wieder auf einen Kurzlink-Host zeigt).
	 *
	 * @return array{0: string, 1: string} [ok|failed|blocked|foreign, Zieladresse]
	 */
	private static function resolve_one( string $key ): array {
		$url = $key;
		for ( $hop = 0; $hop < 2; $hop++ ) {
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( ! AmazonLinks::robots_allows( self::robots( $host ), '' !== $path ? $path : '/', 'affilinode' ) ) {
				return array( 'blocked', '' );
			}
			$args     = array(
				'redirection' => 0,
				'timeout'     => 10,
				'user-agent'  => self::user_agent(),
				'headers'     => array( 'Accept' => 'text/html' ),
			);
			$response = wp_safe_remote_head( $url, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( 405 === $code || 403 === $code ) {
				// HEAD nicht erlaubt: GET ohne Weiterleitung, nur der Anfang der Antwort
				$response = wp_safe_remote_get( $url, $args + array( 'limit_response_size' => 2048 ) );
				$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			}
			$location = $code >= 300 && $code < 400 ? trim( (string) wp_remote_retrieve_header( $response, 'location' ) ) : '';
			if ( '' === $location ) {
				return array( 'failed', '' );
			}
			if ( str_starts_with( $location, '/' ) ) {
				$location = 'https://' . $host . $location;
			}
			$target = AmazonLinks::target( $location );
			if ( null !== $target ) {
				return array( 'ok', $target['url'] );
			}
			$next = AmazonLinks::parse_url( $location );
			if ( null === $next || 'short' !== $next['type'] ) {
				return array( 'foreign', '' );
			}
			$url = $next['url'];
		}
		return array( 'failed', '' );
	}

	/**
	 * User-Agent beim Auflösen: Produktname mit Version und Info-Adresse, dazu „Agent/affilinode“ – die Amazon
	 * Associates License (Abschnitt „Agent Terms“, Stand 10/2026) verlangt diese Kennung von Software, die
	 * (teil)automatisch auf Programminhalte zugreift. Ob das Auflösen eines Kurzlinks darunter fällt, ist nicht
	 * geklärt – die Kennung schadet nicht.
	 */
	public static function user_agent(): string {
		return 'affilinode-WordPress/' . VERSION . ' (+https://affilinode.com/crawler) Agent/affilinode';
	}

	/** robots.txt eines Kurzlink-Hosts (1 Tag gecacht; nicht erreichbar → leer = erlaubt wie üblich). */
	private static function robots( string $host ): string {
		$host = strtolower( $host );
		if ( ! AmazonLinks::is_short_host( $host ) ) {
			return "User-agent: *\nDisallow: /";
		}
		$key    = 'affilinode_robots_' . md5( $host );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$response = wp_safe_remote_get(
			'https://' . $host . '/robots.txt',
			array(
				'redirection'         => 2,
				'timeout'             => 10,
				'user-agent'          => self::user_agent(),
				'limit_response_size' => 65536,
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		// 4xx: keine Regeln; 5xx bzw. nicht erreichbar: vorsichtshalber alles gesperrt (kurz gecacht)
		$body = 200 === $code ? (string) wp_remote_retrieve_body( $response ) : ( $code >= 400 && $code < 500 ? '' : "User-agent: *\nDisallow: /" );
		set_transient( $key, $body, ( 200 === $code || ( $code >= 400 && $code < 500 ) ) ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $body;
	}
}
