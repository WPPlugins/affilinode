<?php
/**
 * Beitrags-Check und Wochenbericht.
 *
 * 1. Tote Boxen finden: Stündlich prüft das Plugin einen Schwung veröffentlichter Beiträge mit Shortcodes oder
 *    Blöcken von affilinode – welche Produkte dort stehen und ob sie gerade ein lieferbares Angebot haben bzw.
 *    nur noch der Ersatz gezeigt wird. Die Seite „Beitrags-Check“ zeigt die Beiträge mit Problemen, sortiert nach
 *    Klicks der letzten 30 Tage (aus der Auswertung) – die Arbeitsliste für Redakteure.
 * 2. Wochenbericht per Mail (aus, bis eingeschaltet): „Nachfolger erschienen für X – steht in 4 Beiträgen“ und
 *    „Preis von Y um 20 % gefallen“. Verglichen wird mit dem Stand des letzten Berichts.
 *
 * Alles über dieselben gecachten API-Aufrufe wie beim Rendern (Repository), keine eigenen Endpunkte.
 * Ergebnisse stehen in zwei Optionen ohne Autoload; nichts davon erreicht das Frontend.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class PostCheck {

	public const SLUG          = 'affiliate-central-post-check';
	public const CRON_HOOK     = 'affilinode_post_check';
	public const DIGEST_HOOK   = 'affilinode_weekly_digest';
	public const RESULT_OPTION = 'affilinode_post_check';
	public const WATCH_OPTION  = 'affilinode_product_watch';

	/** Beiträge je Lauf (stündlich) – ein voller Durchgang über große Sites dauert so wenige Tage. */
	public const BATCH = 60;

	public static function enabled(): bool {
		return (bool) Settings::get( 'post_check' );
	}

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run_batch' ) );
		add_action( self::DIGEST_HOOK, array( self::class, 'send_digest' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
			add_action( 'admin_post_affilinode_post_check', array( self::class, 'handle_run' ) );
		}
	}

	public static function schedule(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		if ( self::enabled() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
		if ( ! self::enabled() && wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		$digest = (bool) Settings::get( 'digest_enabled' );
		if ( $digest && ! wp_next_scheduled( self::DIGEST_HOOK ) ) {
			// Montags 7 Uhr Ortszeit der Site
			$next = strtotime( 'next monday 07:00', current_time( 'timestamp' ) ) - (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
			wp_schedule_event( $next, 'weekly', self::DIGEST_HOOK );
		}
		if ( ! $digest && wp_next_scheduled( self::DIGEST_HOOK ) ) {
			wp_clear_scheduled_hook( self::DIGEST_HOOK );
		}
	}

	// ─── Prüfen ──────────────────────────────────────────────────────────────────

	/** Nächsten Schwung Beiträge prüfen (Cron). Am Ende der Liste beginnt der nächste Durchgang von vorn. */
	public static function run_batch(): void {
		if ( ! self::enabled() ) {
			return;
		}
		$state  = self::results();
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$ids    = self::post_ids( $cursor, self::BATCH );
		if ( ! $ids ) {
			$state['cursor']      = 0;
			$state['finished_at'] = time();
			// Verschwundene Beiträge (gelöscht, entwürfe) aus den Ergebnissen nehmen
			foreach ( array_keys( $state['posts'] ?? array() ) as $post_id ) {
				if ( 'publish' !== get_post_status( (int) $post_id ) ) {
					unset( $state['posts'][ $post_id ] );
				}
			}
			update_option( self::RESULT_OPTION, $state, false );
			return;
		}
		$guard = array();
		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				continue;
			}
			$placements = self::placements( (string) $post->post_content, (int) $post_id );
			$check      = self::summarize( self::items_of_placements( $placements, (int) $post_id ), (int) $post_id );
			if ( $check['dead'] || $check['replaced'] ) {
				$state['posts'][ $post_id ] = $check;
			} else {
				unset( $state['posts'][ $post_id ] );
			}
			$guard[ (int) $post_id ] = LinkGuard::refs_of( $placements, (int) $post_id );
		}
		$state['cursor']     = max( $ids );
		$state['checked_at'] = time();
		update_option( self::RESULT_OPTION, $state, false );
		// Link-Wächter (#122): dieselben Beiträge an affilinode melden, Funde und Anforderungen übernehmen
		LinkGuard::sync( $guard );
	}

	/**
	 * Veröffentlichte Beiträge mit affilinode-Inhalten nach `$after`, aufsteigend.
	 *
	 * @return int[]
	 */
	public static function post_ids( int $after, int $limit ): array {
		global $wpdb;
		$likes = array_map( static fn( string $needle ): string => '%' . $wpdb->esc_like( $needle ) . '%', self::needles() );
		$where = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Background check in batches (keyset pagination by ID); WP_Query cannot filter post_content with LIKE. $where holds only placeholders (array_fill).
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_status = 'publish' AND ID > %d AND post_type NOT IN ('revision', 'nav_menu_item', 'attachment') AND ($where) ORDER BY ID ASC LIMIT %d",
				array_merge( array( $wpdb->posts, $after ), $likes, array( $limit ) )
			)
		);
		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Textstellen, an denen Inhalte mit Produkten zu erkennen sind: eigene Shortcodes und Blöcke, dazu die
	 * Shortcodes und Blöcke von Affiliate Toolkit, AAWP und AffiliateTheme, solange affilinode sie übernimmt.
	 *
	 * @return string[]
	 */
	public static function needles(): array {
		$needles = array( '[affilinode_', '<!-- wp:' . Blocks::PREFIX );
		if ( Shortcodes::legacy_enabled() ) {
			$needles[] = '[ac_';
		}
		$needles[] = '<!-- wp:' . Blocks::LEGACY_PREFIX;
		if ( Atkp::active() ) {
			$needles[] = '[atkp_';
			$needles[] = '[atkp ';
			$needles[] = '<!-- wp:atkp/';
		}
		if ( Aawp::handles_shortcode() ) {
			$needles[] = '[' . Aawp::TAG;
		}
		if ( Aawp::active() ) {
			$needles[] = '<!-- wp:aawp/';
		}
		foreach ( AffiliateTheme::tags() as $tag ) {
			$needles[] = '[' . $tag;
		}
		// Lasso, AmaLinks Pro, ASA (#77): nur, solange affilinode ihre Shortcodes übernimmt
		if ( Lasso::handles_shortcode() ) {
			$needles[] = '[' . LassoMigration::TAG;
		}
		foreach ( array_merge( AmaLinks::tags(), Asa::tags() ) as $tag ) {
			$needles[] = '[' . $tag;
		}
		return $needles;
	}

	/** Kann der Inhalt Produkte enthalten? (Schneller Vortest vor dem Zerlegen.) */
	public static function may_contain( string $content ): bool {
		foreach ( self::needles() as $needle ) {
			if ( str_contains( $content, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shortcodes und Blöcke eines Beitrags als [Tag, Attribute] – eigene ebenso wie die übernommenen von
	 * Affiliate Toolkit, AAWP und AffiliateTheme (in die eigene Darstellung übersetzt). Einzelfelder und Textlinks
	 * (AAWP fields/link, AffiliateTheme [price]) erscheinen als ac_button mit `_field`, damit ihr Produkt geladen
	 * und geprüft wird; für die Ausgabe sind sie kein Button.
	 *
	 * @param int $post_id Beitrag (AffiliateTheme: [produkte] ohne include bezieht sich auf ihn).
	 * @return array<int, array{0: string, 1: array}>
	 */
	public static function placements( string $content, int $post_id = 0 ): array {
		$out  = array();
		$tags = array_merge(
			Shortcodes::tags(),
			Atkp::active() ? array_keys( Atkp::SHORTCODES ) : array(),
			Aawp::handles_shortcode() ? array( Aawp::TAG ) : array(),
			AffiliateTheme::tags(),
			Lasso::handles_shortcode() ? array( LassoMigration::TAG ) : array(),
			AmaLinks::tags(),
			Asa::tags()
		);
		if ( preg_match_all( '/' . get_shortcode_regex( $tags ) . '/', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				if ( '[' === $m[1] && ']' === $m[6] ) {
					continue;
				}
				$tag  = $m[2];
				$atts = shortcode_parse_atts( $m[3] );
				$atts = is_array( $atts ) ? $atts : array();
				if ( isset( Atkp::SHORTCODES[ $tag ] ) ) {
					// [atkp ids] kann mehrere Darstellungen ergeben (Produkte und Listen)
					foreach ( Atkp::placements( $tag, $atts ) as [ $mapped_tag, $mapped_atts ] ) {
						if ( 'note' !== $mapped_tag ) {
							$out[] = array( $mapped_tag, $mapped_atts + array( '_foreign' => '1' ) );
						}
					}
					continue;
				} elseif ( Aawp::TAG === $tag ) {
					$out = array_merge( $out, self::foreign( self::compat( Aawp::resolve( $atts, wp_strip_all_tags( (string) ( $m[5] ?? '' ) ) ) ) ) );
					continue;
				} elseif ( LassoMigration::TAG === $tag ) {
					$out = array_merge( $out, self::foreign( self::compat( Lasso::resolve( $atts ) ) ) );
					continue;
				} elseif ( in_array( $tag, AmaLinksMigration::TAGS, true ) ) {
					$out = array_merge( $out, self::foreign( self::compat( AmaLinks::resolve( $tag, $atts, wp_strip_all_tags( (string) ( $m[5] ?? '' ) ) ) ) ) );
					continue;
				} elseif ( in_array( $tag, AsaMigration::TAGS, true ) ) {
					$out = array_merge( $out, self::foreign( self::compat( Asa::resolve( $tag, Asa::wp_atts( $tag, $atts ), wp_strip_all_tags( (string) ( $m[5] ?? '' ) ) ) ) ) );
					continue;
				} elseif ( '' === Shortcodes::canonical( $tag ) ) {
					$out = array_merge( $out, self::foreign( self::compat( AffiliateTheme::resolve_shortcode( $tag, $atts, $post_id ) ) ) );
					continue;
				}
				$out[] = array( Shortcodes::canonical( $tag ), $atts );
			}
		}
		$aawp_blocks = Aawp::active() && str_contains( $content, '<!-- wp:aawp/' );
		$atkp_blocks = Atkp::active() && str_contains( $content, '<!-- wp:atkp/' );
		if ( function_exists( 'parse_blocks' ) && ( $aawp_blocks || $atkp_blocks || str_contains( $content, '<!-- wp:' . Blocks::PREFIX ) || str_contains( $content, '<!-- wp:' . Blocks::LEGACY_PREFIX ) ) ) {
			$spec  = Blocks::spec();
			$stack = parse_blocks( $content );
			while ( $stack ) {
				$block = array_shift( $stack );
				$name  = (string) ( $block['blockName'] ?? '' );
				$key   = Blocks::key( $name );
				if ( '' !== $key && isset( $spec[ $key ] ) ) {
					$tag   = $spec[ $key ]['tag'];
					$out[] = array( $tag, array_map( 'strval', array_filter( (array) ( $block['attrs'] ?? array() ), 'is_scalar' ) ) );
				} elseif ( $atkp_blocks && isset( Atkp::BLOCKS[ $name ] ) && ! self::block_registered( $name ) ) {
						// Wie Atkp::render_block(): ATKP-Blöcke ohne Auswahl zeigen nichts
						[ $atkp_tag, $atkp_atts ] = Atkp::block_atts( $name, (array) ( $block['attrs'] ?? array() ) );
						if ( '' !== ( $atkp_atts['id'] ?? '' ) ) {
							foreach ( Atkp::placements( $atkp_tag, $atkp_atts ) as [ $mapped_tag, $mapped_atts ] ) {
								if ( 'note' !== $mapped_tag ) {
									$out[] = array( $mapped_tag, $mapped_atts + array( '_foreign' => '1' ) );
								}
							}
						}
					} elseif ( $aawp_blocks && str_starts_with( $name, 'aawp/' ) && ! self::block_registered( $name ) ) {
					// Wie Aawp::render_block(): Blöcke ohne erkennbare Attribute tragen ihren Shortcode im HTML – der steht schon oben.
					$atts = AawpMigration::block_atts( (array) ( $block['attrs'] ?? array() ) );
					if ( $atts ) {
						$out = array_merge( $out, self::foreign( self::compat( Aawp::resolve( $atts ) ) ) );
					}
				}
				foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $inner ) {
					$stack[] = $inner;
				}
			}
		}
		return $out;
	}

	/**
	 * Ergebnis einer Übersetzung (Aawp::resolve, AffiliateTheme::resolve_shortcode) als Platzierungen.
	 * Hinweise für Redakteure und leere Tabellen laden keine Produkte und fallen weg.
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 * @return array<int, array{0: string, 1: array}>
	 */
	public static function compat( array $resolved ): array {
		$action = (string) ( $resolved[0] ?? '' );
		$atts   = (array) ( $resolved[1] ?? array() );
		if ( in_array( $action, array( 'affilinode_product', 'affilinode_products', 'affilinode_button', 'affilinode_compare', 'affilinode_offers' ), true ) ) {
			return array( array( $action, $atts ) );
		}
		if ( 'field' === $action && '' !== (string) ( $atts['id'] ?? '' ) ) {
			return array(
				array(
					'affilinode_button',
					array(
						'id'     => (string) $atts['id'],
						'_field' => '1',
					),
				),
			);
		}
		return array();
	}

	/**
	 * Platzierungen aus fremden Shortcodes und Blöcken kennzeichnen (`_foreign`): Der Link-Wächter ersetzt dort nie
	 * selbst (LinkGuard::refs_of). shortcode_atts() verwirft das Attribut wie `_field`.
	 *
	 * @param array<int, array{0: string, 1: array}> $placements Platzierungen.
	 * @return array<int, array{0: string, 1: array}>
	 */
	private static function foreign( array $placements ): array {
		foreach ( $placements as $i => $placement ) {
			$placements[ $i ][1]['_foreign'] = '1';
		}
		return $placements;
	}

	private static function block_registered( string $name ): bool {
		return class_exists( '\WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name );
	}

	/**
	 * Einen Beitrag prüfen: Produkte ohne lieferbares Angebot (dead) und solche, für die nur der Ersatz steht.
	 *
	 * @param \WP_Post|object $post Beitrag.
	 * @return array{dead: array, replaced: array, products: int, checked_at: int}
	 */
	public static function check_post( $post ): array {
		$items = self::items_of( (string) ( $post->post_content ?? '' ), (int) $post->ID );
		return self::summarize( $items, (int) $post->ID );
	}

	/**
	 * Produkte eines Inhalts, wie die Boxen sie zeigen (Presenter::item) – aus den gecachten API-Aufrufen.
	 * Gemeinsam für den stündlichen Check und die Prüfung im Editor (EditorCheck.php).
	 *
	 * @return array<int, array> Presenter-Items.
	 */
	public static function items_of( string $content, int $post_id ): array {
		return self::items_of_placements( self::placements( $content, $post_id ), $post_id );
	}

	/**
	 * Produkte zu einzelnen Platzierungen ([Tag, Attribute]) – auch für den Feed (Shortcodes::render_feed).
	 *
	 * @param array<int, array{0: string, 1: array}> $placements Platzierungen.
	 * @return array<int, array> Presenter-Items.
	 */
	public static function items_of_placements( array $placements, int $post_id ): array {
		$repository = Plugin::instance()->repository();
		$presenter  = new Presenter( (string) Settings::get( 'replacement' ), (int) Settings::get( 'price_max_age' ) * 3600 );
		$batches    = array();
		$items      = array();
		foreach ( $placements as [ $tag, $atts ] ) {
			// Produktdetails zeigen kein Angebot – ohne lieferbares Angebot ist dort nichts „tot“.
			if ( in_array( $tag, array( 'affilinode_calculator', 'affilinode_compare_picker', 'affilinode_details' ), true ) ) {
				continue;
			}
			$a     = shortcode_atts( Shortcodes::defaults( $tag ), $atts, $tag );
			$req   = Shortcodes::data_requests( $tag, $a, $post_id );
			$scope = $req['scope'];
			$key   = $scope['locale'] . '|' . $scope['country'];
			$ids   = $req['ids'];
			if ( $req['compare'] ) {
				$ids = array_merge( $ids, (array) $req['compare'][0] );
			}
			if ( $req['history'] && '' !== $req['history'][0] ) {
				$ids[] = $req['history'][0];
			}
			// Gerät + Tarife: das Gerät wie bei anderen Einzelprodukt-Boxen prüfen (lieferbar, ersetzt).
			if ( ! empty( $req['tariffs'] ) && '' !== $req['tariffs'][0] ) {
				$ids[] = $req['tariffs'][0];
			}
			if ( $ids ) {
				$batches[ $key ] = array_merge( $batches[ $key ] ?? array(), $ids );
			}
			if ( $req['list'] && '' !== $req['list'][0] ) {
				$list = $repository->list( $req['list'][0], $scope['locale'], $scope['country'], $req['list'][1], $req['list'][2] );
				foreach ( (array) ( $list['data']['items'] ?? array() ) as $entry ) {
					if ( is_array( $entry['product'] ?? null ) ) {
						$items[] = $presenter->item( $entry['product'] );
					}
				}
			}
		}
		foreach ( $batches as $key => $ids ) {
			[ $locale, $country ] = explode( '|', $key, 2 );
			$result               = $repository->products( array_values( array_unique( $ids ) ), $locale, $country );
			foreach ( (array) $result['products'] as $raw ) {
				$items[] = $presenter->item( $raw );
			}
		}
		return $items;
	}

	/**
	 * Tote und ersetzte Boxen eines Beitrags zählen; merkt sich nebenbei Produkt → Beiträge (Wochenbericht,
	 * Themenideen, Verlinkungsvorschläge).
	 *
	 * @param array<int, array> $items Presenter-Items.
	 * @return array{dead: array, replaced: array, products: int, checked_at: int}
	 */
	private static function summarize( array $items, int $post_id ): array {

		$dead     = array();
		$replaced = array();
		$seen     = array();
		foreach ( $items as $item ) {
			$id = (string) ( $item['original']['id'] ?? $item['product']['id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			self::watch( $item, $post_id );
			$title = (string) ( $item['original']['title'] ?? $item['product']['title'] ?? $id );
			if ( empty( $item['purchasable'] ) ) {
				$dead[] = array(
					'id'    => $id,
					'title' => $title,
				);
			} elseif ( ! empty( $item['replaced'] ) ) {
				$replaced[] = array(
					'id'    => $id,
					'title' => $title,
					'by'    => (string) ( $item['product']['title'] ?? '' ),
				);
			}
		}
		return array(
			'dead'       => array_slice( $dead, 0, 20 ),
			'replaced'   => array_slice( $replaced, 0, 20 ),
			'products'   => count( $seen ),
			'checked_at' => time(),
		);
	}

	// ─── Wochenbericht ──────────────────────────────────────────────────────────

	/** Stand je Produkt für den Wochenbericht festhalten (Preis, Nachfolger, Beiträge). */
	private static function watch( array $item, int $post_id ): void {
		static $watch = null;
		static $dirty = false;
		if ( null === $watch ) {
			$watch = (array) get_option( self::WATCH_OPTION, array() );
			register_shutdown_function(
				static function () use ( &$watch, &$dirty ): void {
					if ( $dirty ) {
						update_option( self::WATCH_OPTION, $watch, false );
					}
				}
			);
		}
		$original = $item['original'] ?? null;
		$product  = $original ?? $item['product'];
		$id       = (string) ( $product['id'] ?? '' );
		if ( '' === $id ) {
			return;
		}
		$best      = $item['best'] ?? null;
		$successor = ( $item['relation'] ?? null ) === 'successor' && $original ? (string) ( $item['product']['id'] ?? '' ) : '';
		$entry     = (array) ( $watch['products'][ $id ] ?? array() );
		$posts     = array_values( array_unique( array_merge( (array) ( $entry['posts'] ?? array() ), array( $post_id ) ) ) );
		$watch['products'][ $id ] = array(
			'title'           => (string) ( $product['title'] ?? $id ),
			'price'           => $best && ! $original ? (float) ( $best['price']['amount'] ?? 0 ) : null,
			'currency'        => $best ? (string) ( $best['price']['currency'] ?? '' ) : '',
			'successor'       => $successor,
			'successor_title' => $successor ? (string) ( $item['product']['title'] ?? '' ) : '',
			'posts'           => array_slice( $posts, -50 ),
			'seen_at'         => time(),
		);
		$dirty = true;
	}

	/**
	 * Was hat sich seit dem letzten Bericht getan? Reine Funktion (testbar).
	 *
	 * @param array $products Aktueller Stand je Produkt.
	 * @param array $previous Stand beim letzten Bericht je Produkt: [price, successor].
	 * @return array{successors: array, drops: array}
	 */
	public static function changes( array $products, array $previous, float $drop_share ): array {
		$successors = array();
		$drops      = array();
		foreach ( $products as $id => $p ) {
			$before = (array) ( $previous[ $id ] ?? array() );
			if ( '' !== (string) ( $p['successor'] ?? '' ) && (string) ( $before['successor'] ?? '' ) !== (string) $p['successor'] ) {
				$successors[] = array(
					'title'     => (string) $p['title'],
					'successor' => (string) $p['successor_title'],
					'posts'     => (array) $p['posts'],
				);
			}
			$old = isset( $before['price'] ) ? (float) $before['price'] : 0.0;
			$now = isset( $p['price'] ) ? (float) $p['price'] : 0.0;
			if ( $old > 0 && $now > 0 && $now <= $old * ( 1 - $drop_share ) ) {
				$drops[] = array(
					'title'    => (string) $p['title'],
					'old'      => $old,
					'new'      => $now,
					'currency' => (string) ( $p['currency'] ?? '' ),
					'percent'  => (int) round( ( 1 - $now / $old ) * 100 ),
					'posts'    => (array) $p['posts'],
				);
			}
		}
		usort( $drops, static fn( $a, $b ) => $b['percent'] <=> $a['percent'] );
		return array(
			'successors' => $successors,
			'drops'      => $drops,
		);
	}

	public static function send_digest(): void {
		if ( ! Settings::get( 'digest_enabled' ) ) {
			return;
		}
		$watch    = (array) get_option( self::WATCH_OPTION, array() );
		$products = (array) ( $watch['products'] ?? array() );
		$previous = (array) ( $watch['digest'] ?? array() );
		$drop     = max( 5, min( 80, (int) Settings::get( 'digest_drop' ) ) ) / 100;
		$changes  = self::changes( $products, $previous, $drop );

		// Neuer Vergleichsstand – auch wenn nichts zu melden war
		$watch['digest'] = array();
		foreach ( $products as $id => $p ) {
			$watch['digest'][ $id ] = array(
				'price'     => $p['price'] ?? null,
				'successor' => $p['successor'] ?? '',
			);
		}
		$watch['sent_at'] = time();
		update_option( self::WATCH_OPTION, $watch, false );

		// Link-Wächter (#122): neue Funde ohne kaufbares Angebot seit dem letzten Bericht
		$guard_state                = LinkGuard::state();
		$guard                      = LinkGuard::digest( (array) $guard_state['posts'], (array) $guard_state['digest_seen'] );
		$guard_state['digest_seen'] = array_fill_keys( array_merge( $guard['keys'], $guard['successor_keys'] ), 1 );
		update_option( LinkGuard::STATE_OPTION, $guard_state, false );
		$changes['guard'] = $guard['new'];

		if ( ! $previous ) {
			// Erster Lauf legt nur den Vergleichsstand an – Link-Wächter-Funde zählen trotzdem
			$changes['successors'] = array();
			$changes['drops']      = array();
		}
		// Nachfolger-Hinweis (#127): belegte Nachfolger noch lieferbarer Produkte aus dem Link-Wächter dazu
		$changes['successors'] = self::merge_successors( $changes['successors'], $guard['successors'] );
		if ( ! $changes['successors'] && ! $changes['drops'] && ! $changes['guard'] ) {
			return;
		}
		$to = trim( (string) Settings::get( 'digest_email' ) );
		$to = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		wp_mail( $to, self::digest_subject( $changes ), self::digest_body( $changes ) );
	}

	/**
	 * Nachfolger aus dem Link-Wächter (#127) zu den gemeldeten Nachfolgern nehmen – gleiche Paare zusammengefasst. Rein.
	 *
	 * @param array $own   changes()['successors'].
	 * @param array $guard LinkGuard::digest()['successors'].
	 */
	public static function merge_successors( array $own, array $guard ): array {
		foreach ( $guard as $g ) {
			foreach ( $own as $i => $s ) {
				if ( ( $s['title'] ?? '' ) === $g['title'] && ( $s['successor'] ?? '' ) === $g['successor'] ) {
					$own[ $i ]['posts'] = array_values( array_unique( array_merge( (array) $s['posts'], $g['posts'] ) ) );
					continue 2;
				}
			}
			$own[] = $g;
		}
		return $own;
	}

	private static function digest_subject( array $changes ): string {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		if ( ! empty( $changes['guard'] ) ) {
			/* translators: 1: site name, 2: number of successors, 3: number of price drops, 4: number of unavailable products */
			return sprintf( __( '[%1$s] affilinode: %2$d successors, %3$d price drops, %4$d unavailable products', 'affilinode' ), $site, count( $changes['successors'] ), count( $changes['drops'] ), count( $changes['guard'] ) );
		}
		/* translators: 1: site name, 2: number of successors, 3: number of price drops */
		return sprintf( __( '[%1$s] affilinode: %2$d successors, %3$d price drops', 'affilinode' ), $site, count( $changes['successors'] ), count( $changes['drops'] ) );
	}

	private static function posts_text( array $post_ids ): string {
		$lines = array();
		foreach ( array_slice( $post_ids, 0, 5 ) as $post_id ) {
			$lines[] = '   – ' . get_the_title( (int) $post_id ) . ' (' . get_edit_post_link( (int) $post_id, 'raw' ) . ')';
		}
		if ( count( $post_ids ) > 5 ) {
			/* translators: %d: number of further posts */
			$lines[] = '   ' . sprintf( __( '… and %d more', 'affilinode' ), count( $post_ids ) - 5 );
		}
		return implode( "\n", $lines );
	}

	public static function digest_body( array $changes ): string {
		$out = array( __( 'Reasons for new articles or updates from the past week:', 'affilinode' ), '' );
		if ( $changes['successors'] ) {
			$out[] = __( 'Successors released', 'affilinode' );
			foreach ( $changes['successors'] as $s ) {
				/* translators: 1: product, 2: successor, 3: number of posts */
				$out[] = '• ' . sprintf( _n( '%1$s → %2$s (used in %3$d post)', '%1$s → %2$s (used in %3$d posts)', count( $s['posts'] ), 'affilinode' ), $s['title'], $s['successor'], count( $s['posts'] ) );
				$out[] = self::posts_text( $s['posts'] );
			}
			$out[] = '';
		}
		if ( $changes['drops'] ) {
			$out[] = __( 'Price dropped noticeably', 'affilinode' );
			foreach ( $changes['drops'] as $d ) {
				/* translators: 1: product, 2: percent, 3: old price, 4: new price */
				$out[] = '• ' . sprintf( __( '%1$s: −%2$d %% (%3$s → %4$s)', 'affilinode' ), $d['title'], $d['percent'], number_format_i18n( $d['old'], 2 ) . ' ' . $d['currency'], number_format_i18n( $d['new'], 2 ) . ' ' . $d['currency'] );
				$out[] = self::posts_text( $d['posts'] );
			}
			$out[] = '';
		}
		if ( ! empty( $changes['guard'] ) ) {
			$out[] = __( 'Link guard: products no longer available', 'affilinode' );
			foreach ( array_slice( $changes['guard'], 0, 10 ) as $g ) {
				/* translators: 1: product, 2: reason */
				$out[] = '• ' . sprintf( __( '%1$s (%2$s)', 'affilinode' ), $g['title'], LinkGuard::reason_label( $g['reason'] ) );
				$out[] = self::posts_text( array( $g['post'] ) );
			}
			if ( count( $changes['guard'] ) > 10 ) {
				/* translators: %d: number of further findings */
				$out[] = '  ' . sprintf( __( '… and %d more', 'affilinode' ), count( $changes['guard'] ) - 10 );
			}
			$out[] = __( 'Replace with one click: affilinode → Post check.', 'affilinode' );
			$out[] = '';
		}
		$out[] = __( 'Unsubscribe: affilinode → Settings → Post check & weekly report.', 'affilinode' );
		return implode( "\n", $out );
	}

	// ─── Admin-Seite ─────────────────────────────────────────────────────────────

	public static function results(): array {
		$state = get_option( self::RESULT_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public static function menu(): void {
		Menu::submenu(
			self::SLUG,
			__( 'Post check', 'affilinode' ),
			__( 'Post check', 'affilinode' ),
			'edit_posts',
			array( self::class, 'page' ),
			Menu::ORDER['post_check']
		);
	}

	/** „Jetzt prüfen“: einen Schwung sofort. */
	public static function handle_run(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_post_check' );
		self::run_batch();
		Disclosure::run_batch();
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'acp_checked' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Klicks je Beitrag der letzten 30 Tage (Auswertung, gecacht).
	 *
	 * @return array<string, int> Artikel-Kennung → Klicks.
	 */
	public static function clicks(): array {
		$result = StatsPage::fetch(
			array(
				'from'    => gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ),
				'to'      => gmdate( 'Y-m-d' ),
				'groupBy' => 'article',
				'limit'   => 500,
			)
		);
		$out = array();
		foreach ( (array) ( $result['data']['rows'] ?? array() ) as $row ) {
			$out[ (string) ( $row['key'] ?? '' ) ] = (int) ( $row['clicks'] ?? 0 );
		}
		return $out;
	}

	public static function page(): void {
		$state  = self::results();
		$posts  = (array) ( $state['posts'] ?? array() );
		$clicks = self::clicks();
		$rows   = array();
		foreach ( $posts as $post_id => $check ) {
			$rows[] = array(
				'id'       => (int) $post_id,
				'clicks'   => $clicks[ View::article_key( (int) $post_id ) ] ?? 0,
				'dead'     => (array) $check['dead'],
				'replaced' => (array) $check['replaced'],
			);
		}
		usort( $rows, static fn( $a, $b ) => $b['clicks'] <=> $a['clicks'] ?: count( $b['dead'] ) <=> count( $a['dead'] ) );
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Post check', 'affilinode' ) ); ?>
			<p class="description">
				<?php esc_html_e( 'Posts whose boxes currently show no offer in stock or only the replacement – sorted by clicks in the last 30 days. A batch of posts is checked every hour; a full pass takes a few hours to days depending on the size of the site.', 'affilinode' ); ?>
			</p>
			<?php if ( isset( $_GET['acp_checked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige des Hinweises nach der Prüfung. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'A batch of posts has been checked.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! self::enabled() ) : ?>
				<div class="notice is-dismissible notice-warning"><p><?php esc_html_e( 'The post check is switched off in the settings.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<p>
				<?php
				echo esc_html(
					! empty( $state['finished_at'] )
						/* translators: %s: date */
						? sprintf( __( 'Last full pass: %s.', 'affilinode' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['finished_at'] ) )
						: __( 'The first pass is still running.', 'affilinode' )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="affilinode_post_check">
				<?php wp_nonce_field( 'affilinode_post_check' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Continue checking now', 'affilinode' ); ?></button>
			</form>
			<?php if ( ! $rows ) : ?>
				<p><strong><?php esc_html_e( 'No posts with dead boxes found.', 'affilinode' ); ?></strong></p>
			<?php else : ?>
				<table class="widefat striped acp-stats__table" style="margin-top:1rem">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
							<th class="num"><?php esc_html_e( 'Clicks (30 days)', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Without an offer in stock', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Replacement only', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $acp_row ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( (string) get_edit_post_link( $acp_row['id'] ) ); ?>"><?php echo esc_html( get_the_title( $acp_row['id'] ) ?: '#' . $acp_row['id'] ); ?></a>
									· <a href="<?php echo esc_url( (string) get_permalink( $acp_row['id'] ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'view', 'affilinode' ); ?></a>
								</td>
								<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['clicks'] ) ); ?></td>
								<td><?php echo esc_html( implode( ', ', array_column( $acp_row['dead'], 'title' ) ) ?: '–' ); ?></td>
								<td>
									<?php
									echo esc_html(
										implode(
											', ',
											array_map(
												static fn( $r ) => $r['by'] ? $r['title'] . ' → ' . $r['by'] : $r['title'],
												$acp_row['replaced']
											)
										) ?: '–'
									);
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php LinkGuard::render_section( $clicks ); ?>
			<?php Disclosure::render_section( $clicks ); ?>
		</div>
		<?php
	}
}
