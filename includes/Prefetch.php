<?php
/**
 * Batch-Prefetch: sammelt vor dem Rendern alle Kennungen aus den Shortcodes und Blöcken der Hauptabfrage – auch
 * aus den übernommenen von Affiliate Toolkit, AAWP und AffiliateTheme (PostCheck::placements()) – und lädt sie
 * gebündelt je Locale/Land (bei Polylang: Sprache und Land des jeweiligen Beitrags). Listen und Vergleiche einzeln.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Prefetch {

	public function __construct( private Shortcodes $shortcodes ) {}

	/** Transient: Texte der Block-Vorlagen und Vorlagenteile aus der Datenbank, in denen Shortcodes oder Blöcke stehen. */
	public const TEMPLATES_TRANSIENT = 'affilinode_sitewide_templates';

	/** Höchstzahl der gelesenen Vorlagen (Website-Editor). */
	private const MAX_TEMPLATES = 100;

	public function register(): void {
		add_action( 'wp', array( $this, 'run' ) );
		// Vorlage im Website-Editor gespeichert: Vorlagen-Transient verwerfen
		add_action( 'save_post_wp_template', array( self::class, 'forget_templates' ) );
		add_action( 'save_post_wp_template_part', array( self::class, 'forget_templates' ) );
	}

	public static function forget_templates(): void {
		delete_transient( self::TEMPLATES_TRANSIENT );
	}

	public function run(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() ) {
			return;
		}
		global $wp_query;
		$posts = $wp_query instanceof \WP_Query ? (array) $wp_query->posts : array();
		// Auch Shortcodes außerhalb der Beiträge der Hauptabfrage (Widgets, Block-Vorlagen) in denselben Stapel
		$this->collect( array_merge( $posts, $this->sitewide() ) );
	}

	/**
	 * Texte außerhalb der Beiträge der Hauptabfrage, die auf jeder Seite ausgegeben werden können, als Beitrags-
	 * Attrappen (ID 0): Text-, Block- und HTML-Widgets in aktiven Seitenleisten sowie die Block-Vorlagen und
	 * Vorlagenteile aus der Datenbank (im Website-Editor angepasst; Vorlagen aus Theme-Dateien nicht). Ohne sie
	 * riefe jeder Shortcode dort nach einer Cache-Leerung seine Produkte einzeln und nacheinander von der API ab.
	 *
	 * @return array<int, object>
	 */
	public function sitewide(): array {
		$texts = array_merge( self::widget_texts(), self::template_texts() );
		$out   = array();
		foreach ( $texts as $text ) {
			if ( PostCheck::may_contain( $text ) ) {
				$out[] = (object) array(
					'ID'           => 0,
					'post_content' => $text,
				);
			}
		}
		return $out;
	}

	/**
	 * Texte der Widgets in aktiven Seitenleisten (Text, Block, Eigenes HTML). Nur Optionen, die WordPress im
	 * Autoload hat: keine zusätzliche Abfrage.
	 *
	 * @return string[]
	 */
	private static function widget_texts(): array {
		$active = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $widgets ) ) {
				continue;
			}
			foreach ( $widgets as $widget ) {
				$active[ (string) $widget ] = true;
			}
		}
		if ( ! $active ) {
			return array();
		}
		$texts = array();
		foreach ( array( 'text' => 'text', 'block' => 'content', 'custom_html' => 'content' ) as $base => $field ) {
			foreach ( (array) get_option( 'widget_' . $base, array() ) as $number => $instance ) {
				if ( is_array( $instance ) && isset( $active[ $base . '-' . $number ] ) && is_string( $instance[ $field ] ?? null ) ) {
					$texts[] = $instance[ $field ];
				}
			}
		}
		return $texts;
	}

	/**
	 * Texte der Block-Vorlagen und Vorlagenteile aus der Datenbank, in denen etwas von affilinode stehen kann; eine
	 * Stunde im Transient (eine einfache Abfrage nach Beitragsart, kein Textscan).
	 *
	 * @return string[]
	 */
	private static function template_texts(): array {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$cached = get_transient( self::TEMPLATES_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$texts = array();
		if ( wp_is_block_theme() ) {
			foreach ( (array) get_posts(
				array(
					'post_type'        => array( 'wp_template', 'wp_template_part' ),
					'post_status'      => 'publish',
					'numberposts'      => self::MAX_TEMPLATES,
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Block templates of the active theme (bounded by MAX_TEMPLATES), read once and cached; no per-language filtering wanted.
					'no_found_rows'    => true,
				)
			) as $template ) {
				$content = (string) ( $template->post_content ?? '' );
				if ( PostCheck::may_contain( $content ) ) {
					$texts[] = $content;
				}
			}
		}
		set_transient( self::TEMPLATES_TRANSIENT, $texts, HOUR_IN_SECONDS );
		return $texts;
	}

	/**
	 * @param array<int, \WP_Post|object> $posts Beiträge.
	 * @return array{batches: array, lists: array, compares: array, histories: array, tariffs: array} Für Tests.
	 */
	public function collect( array $posts ): array {
		$batches   = array();
		$lists     = array();
		$compares  = array();
		$histories = array();
		$tariffs   = array();
		$owners    = array();

		foreach ( $posts as $post ) {
			$content = (string) ( $post->post_content ?? '' );
			if ( ! PostCheck::may_contain( $content ) ) {
				continue;
			}
			// Dieselbe Zerlegung wie der Beitrags-Check: eigene Shortcodes und Blöcke sowie die übernommenen von
			// Affiliate Toolkit, AAWP und AffiliateTheme (Escapte wie [[affilinode_product]] bleiben außen vor).
			foreach ( PostCheck::placements( $content, (int) $post->ID ) as [ $tag, $atts ] ) {
				$field = ! empty( $atts['_field'] );
				$a     = shortcode_atts( Shortcodes::defaults( $tag ), $atts, $tag );
				// Einzelfeld bzw. Textlink: immer serverseitig (Shortcodes::inline() lädt dieselben Teile wie ein Button),
				// ebenso [affilinode_link|field], Wähler, Preisalarm, Rechner und Produktdetails (Shortcodes::server_only()).
				$mode = $field || Shortcodes::server_only( $tag ) ? 'server' : $this->shortcodes->render_mode( $a );
				foreach ( Assets::parts( $tag, $a, $mode ) as $part ) {
					Assets::$found[ $part ] = true;
				}
				if ( 'ajax' === $mode ) {
					continue; // Daten werden erst beim Nachladen gebraucht.
				}

				$req   = Shortcodes::data_requests( $tag, $a, (int) $post->ID );
				$scope = $req['scope'];
				if ( $req['ids'] ) {
					$key             = $scope['locale'] . '|' . $scope['country'];
					$batches[ $key ] = array_merge( $batches[ $key ] ?? array(), $req['ids'] );
					// Welcher Beitrag welche Kennungen anfragt – für den Fundstellen-Index der Seiten-Caches (#134);
					// Widgets und Vorlagen (ID 0) gehören keinem Beitrag
					if ( (int) $post->ID > 0 ) {
						$owners[ $key ][ (int) $post->ID ] = array_merge( $owners[ $key ][ (int) $post->ID ] ?? array(), $req['ids'] );
					}
				}
				if ( $req['list'] && '' !== $req['list'][0] ) {
					$lists[] = array_merge( $req['list'], array( $scope['locale'], $scope['country'] ) );
				}
				if ( $req['compare'] && $req['compare'][0] ) {
					$compares[] = array_merge( $req['compare'], array( $scope['locale'], $scope['country'] ) );
				}
				if ( $req['history'] && '' !== $req['history'][0] ) {
					$histories[] = array_merge( $req['history'], array( $scope['locale'], $scope['country'] ) );
				}
				if ( ! empty( $req['tariffs'] ) && '' !== $req['tariffs'][0] ) {
					$tariffs[] = array_merge( $req['tariffs'], array( $scope['locale'], $scope['country'] ) );
				}
			}
		}

		$repository = $this->shortcodes->repository();
		foreach ( $batches as $key => $ids ) {
			[ $locale, $country ] = explode( '|', $key, 2 );
			$result               = $repository->products( array_values( array_unique( $ids ) ), $locale, $country );
			Assets::note_images( $result['products'] );
			// Zentrale IDs hinter asin:/gtin: lernen; fehlende Produkte → Seite kurzlebig, Beitrag wartet (#134)
			PageCache::observed( $owners[ $key ] ?? array(), $result );
		}
		foreach ( $lists as [ $id, $limit, $replace, $locale, $country ] ) {
			$repository->list( $id, $locale, $country, $limit, $replace );
		}
		foreach ( $compares as [ $ids, $replace, $locale, $country ] ) {
			$repository->compare( $ids, $locale, $country, $replace );
		}
		// Kein Batch-Endpunkt für Preisverläufe: je Produkt und Zeitraum ein (gecachter) Aufruf, doppelte nur einmal.
		foreach ( array_unique( $histories, SORT_REGULAR ) as [ $id, $days, $locale, $country ] ) {
			$repository->price_history( $id, $locale, $country, $days );
		}
		// Gerät + Tarife: ein (gecachter) Aufruf je Gerät, Anzahl und Sortierung – er liefert das Gerät gleich mit.
		foreach ( array_unique( $tariffs, SORT_REGULAR ) as [ $id, $limit, $sort, $provider, $network, $locale, $country ] ) {
			$result = $repository->tariffs( $id, $locale, $country, $limit, $sort, $provider, $network );
			if ( is_array( $result['data']['product'] ?? null ) ) {
				Assets::note_images( array( $result['data']['product'] ) );
			}
		}

		return array(
			'batches'   => $batches,
			'lists'     => $lists,
			'compares'  => $compares,
			'histories' => $histories,
			'tariffs'   => $tariffs,
		);
	}
}
