<?php
/**
 * Kompatibilität mit dem Plugin „Affiliate Toolkit“: übernimmt [atkp_product], [atkp_list], [atkp ids="…"] und die
 * Blöcke atkp/product und atkp/list, solange das Affiliate Toolkit selbst NICHT aktiv ist.
 *
 * Die gesamte Zuordnung liegt in map() (ein Shortcode) bzw. map_ids() ([atkp ids]) und den Filtern
 *   affilinode_atkp_template_map  Template-Namen → eigene Templates
 *   affilinode_atkp_shortcode     Ergebnis der Zuordnung [tag, atts] anpassen
 *   affilinode_atkp_blog_scoped   Multisite: Kennung atkp:<Blog-ID>:<Post-ID> statt atkp:<Post-ID>
 *   affilinode_atkp_identifier    erzeugte Kennung anpassen
 * Template-Namen und Attribute stammen aus dem Quelltext des Affiliate Toolkit (Starter 3.9.3) und der Analyse
 * bestehender Installationen.
 *
 * Abbildung der Attribute (ATTRIBUTES; report() ordnet jede Verwendung ein, die Umzugsseite zeigt die Summe):
 *   id, asin, ean      Kennung (Post-ID, Name/Slug, ASIN, EAN); ohne Angabe die Zuordnung der Seite (Meta ATKP_product/ATKP_list)
 *   template           Vorlage (template_map)
 *   field, link        Einzelfeld ([affilinode_field]), Textlink ([affilinode_link]) bzw. beides (Feld im Link)
 *   tracking_id        eigene Amazon-Tracking-ID (Attribut tracking)
 *   limit, product_ids Listenlänge bzw. Produkte statt Liste ([affilinode_products])
 *   ids                [atkp ids="1,2,3"]: Produkte (und Listen) in einer Darstellung
 * Ohne Entsprechung (lost; Hinweis für Redakteure am Platz): randomsort, itemsperpage, filter, parseparams, keyword,
 * nicht abbildbare Felder. Reine Gestaltung ohne Wirkung auf den Inhalt (ignored): elementcss, containercss, buttontype,
 * hidedisclaimer, offerstemplate, imagetemplate, ajax_mode, shopid.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Atkp {

	/** ATKP-Shortcode → Art. */
	public const SHORTCODES = array(
		'atkp_product' => 'product',
		'atkp_list'    => 'list',
		'atkp'         => 'ids',
	);

	/** ATKP-Block → Shortcode, in den er übersetzt wird. */
	public const BLOCKS = array(
		'atkp/product' => 'atkp_product',
		'atkp/list'    => 'atkp_list',
	);

	/**
	 * Attribute je Art mit ihrer Behandlung: mapped (wird übernommen), ignored (reine Gestaltung, kein Gegenstück),
	 * lost (Funktion, die affilinode nicht bietet).
	 *
	 * @var array<string, array<string, string>>
	 */
	public const ATTRIBUTES = array(
		'product' => array(
			'id'             => 'mapped',
			'asin'           => 'mapped',
			'ean'            => 'mapped',
			'template'       => 'mapped',
			'field'          => 'mapped',
			'link'           => 'mapped',
			'tracking_id'    => 'mapped',
			'days'           => 'mapped',
			'months'         => 'mapped',
			'locale'         => 'mapped',
			'country'        => 'mapped',
			'render'         => 'mapped',
			'elementcss'     => 'ignored',
			'containercss'   => 'ignored',
			'buttontype'     => 'ignored',
			'hidedisclaimer' => 'ignored',
			'offerstemplate' => 'ignored',
			'imagetemplate'  => 'ignored',
			'ajax_mode'      => 'ignored',
			'shopid'         => 'ignored',
		),
		'list'    => array(
			'id'             => 'mapped',
			'template'       => 'mapped',
			'limit'          => 'mapped',
			'elementcount'   => 'mapped',
			'product_ids'    => 'mapped',
			'tracking_id'    => 'mapped',
			'locale'         => 'mapped',
			'country'        => 'mapped',
			'render'         => 'mapped',
			'randomsort'     => 'lost',
			'itemsperpage'   => 'lost',
			'filter'         => 'lost',
			'parseparams'    => 'lost',
			'keyword'        => 'lost',
			'elementcss'     => 'ignored',
			'containercss'   => 'ignored',
			'buttontype'     => 'ignored',
			'hidedisclaimer' => 'ignored',
			'offerstemplate' => 'ignored',
			'imagetemplate'  => 'ignored',
			'ajax_mode'      => 'ignored',
			'shopid'         => 'ignored',
		),
		'ids'     => array(
			'ids'            => 'mapped',
			'template'       => 'mapped',
			'limit'          => 'mapped',
			'field'          => 'mapped',
			'link'           => 'mapped',
			'tracking_id'    => 'mapped',
			'locale'         => 'mapped',
			'country'        => 'mapped',
			'render'         => 'mapped',
			'randomsort'     => 'lost',
			'elementcss'     => 'ignored',
			'containercss'   => 'ignored',
			'hidedisclaimer' => 'ignored',
			'ajax_mode'      => 'ignored',
		),
	);

	/**
	 * Feldname im Affiliate Toolkit (Platzhalter der Vorlagen, Attribut field="…") → Feld von [affilinode_field].
	 * Felder, die hier fehlen (ean, isbn, shipping, maxprice, pro, contra, testresult …), haben keine Entsprechung.
	 */
	public const FIELDS = array(
		'price'            => 'price',
		'price_text'       => 'price',
		'saleprice'        => 'price',
		'minprice'         => 'price',
		'listprice'        => 'list_price',
		'save_amount'      => 'amount_saved',
		'amountsaved'      => 'amount_saved',
		'save_percentage'  => 'percentage_saved',
		'percentagesaved'  => 'percentage_saved',
		'title'            => 'title',
		'short_title'      => 'title',
		'brand'            => 'brand',
		'asin'             => 'asin',
		'rating'           => 'rating',
		'star_rating'      => 'star_rating',
		'reviewcount'      => 'reviews',
		'smallimage'       => 'thumb',
		'mediumimage'      => 'thumb',
		'largeimage'       => 'thumb',
		'smallimageurl'    => 'image',
		'mediumimageurl'   => 'image',
		'largeimageurl'    => 'image',
		'productlink'      => 'url',
		'producturl'       => 'url',
		'availability'     => 'availability',
		'shoptitle'        => 'shop',
		'refresh_date'     => 'last_update',
		'refresh_time'     => 'last_update',
		'description_text' => 'description',
	);

	private const DETECTED = 'affilinode_atkp_detected';

	private static ?bool $active = null;

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 99 );
		add_action( 'widgets_init', array( self::class, 'register_widget' ) );
	}

	/**
	 * Shortcodes und Blöcke nur übernehmen, wenn Kompatibilität an ist und das Affiliate Toolkit selbst NICHT aktiv ist.
	 */
	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
		foreach ( array_keys( self::SHORTCODES ) as $tag ) {
			if ( shortcode_exists( $tag ) ) {
				continue;
			}
			add_shortcode(
				$tag,
				static function ( $atts, $content = null, $shortcode = '' ) {
					return self::render( (string) $shortcode, is_array( $atts ) ? $atts : array(), is_string( $content ) ? $content : '' );
				}
			);
		}
		add_filter( 'render_block', array( self::class, 'render_block' ), 10, 2 );
	}

	/** Kompatibilitätsmodus wirksam? */
	public static function active(): bool {
		if ( null !== self::$active ) {
			return self::$active;
		}
		$setting = (string) Settings::get( 'atkp_compat' );
		$on      = 'on' === $setting || ( 'auto' === $setting && self::has_data() );
		return self::$active = $on && ! self::toolkit_active();
	}

	public static function reset(): void {
		self::$active = null;
		self::$found  = array();
	}

	/** Läuft das Affiliate Toolkit selbst? Dann keine Übernahme, um Kollisionen zu vermeiden. */
	public static function toolkit_active(): bool {
		$active = defined( 'ATKP_PLUGIN_DIR' ) || defined( 'ATKP_PLUGIN_FILE' ) || defined( 'ATKP_VERSION' ) || class_exists( 'atkp_shortcodes' ) || class_exists( 'ATKP' );
		return (bool) Hooks::filter( 'atkp_toolkit_active', $active );
	}

	/** Gibt es ATKP-Daten in der Datenbank (Post-Types des Affiliate Toolkit)? Letzter bekannter Wert, Erneuerung per Cron (Compat::detect()). */
	public static function has_data(): bool {
		return Compat::detect( self::DETECTED, array( self::class, 'scan' ) );
	}

	/** Durchsucht die Datenbank: nur über Compat::detect() aufrufen. */
	public static function scan(): bool {
		global $wpdb;
		$types = (array) Hooks::filter( 'atkp_post_types', array( 'atkp_product', 'atkp_list' ) );
		$found = false;
		if ( $types && isset( $wpdb ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Existence check, cached in a transient right below; $placeholders holds only %s placeholders (array_fill).
			$found = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE post_type IN ($placeholders) LIMIT 1", $wpdb->posts, ...$types ) );
		}
		return $found;
	}

	// ─── Ausgabe ─────────────────────────────────────────────────────────────────

	/**
	 * Shortcode des Affiliate Toolkit ausgeben: zuordnen, mit dem eigenen Shortcode darstellen und für Redakteure
	 * anmerken, was keine Entsprechung hat.
	 *
	 * @param string               $tag     atkp_product, atkp_list oder atkp.
	 * @param array<string, mixed> $atts    ATKP-Attribute.
	 * @param string               $content Eingeschlossener Inhalt (Linktext).
	 */
	public static function render( string $tag, array $atts, string $content = '', array $extra = array() ): string {
		$shortcodes = Plugin::instance()->shortcodes();
		$html       = '';
		foreach ( self::placements( $tag, $atts ) as [ $target, $mapped ] ) {
			if ( 'note' === $target ) {
				$html .= $shortcodes->note( self::note_text( (string) ( $mapped['kind'] ?? '' ), (string) ( $mapped['value'] ?? '' ) ) );
				continue;
			}
			// Zusätze des Aufrufers (Box-Art „widget“), soweit die Darstellung sie kennt
			$mapped = array_intersect_key( $extra, Shortcodes::defaults( $target ) ) + $mapped;
			// Nur der Textlink nimmt den eingeschlossenen Inhalt als Linktext; bei field="…" zeigt das Affiliate Toolkit den Feldwert
			$html .= $shortcodes->shortcode( $mapped, 'affilinode_link' === $target ? $content : null, $target );
		}
		$report = self::report( $tag, $atts );
		foreach ( $report['lost'] as $attribute ) {
			// Ein Feld ohne Gegenstück hat seinen eigenen Hinweis (note aus placements())
			if ( 'field' !== $attribute ) {
				$html .= $shortcodes->note( self::note_text( 'lost', $attribute ) );
			}
		}
		return $html;
	}

	/**
	 * ATKP-Blöcke (Name „atkp/…“) ohne registrierten Block-Typ – also bei deaktiviertem Affiliate Toolkit – selbst ausgeben.
	 *
	 * @param string $html  Bisherige Ausgabe.
	 * @param array  $block Geparster Block.
	 */
	public static function render_block( $html, $block ): string {
		$name = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( ! isset( self::BLOCKS[ $name ] ) || ( class_exists( '\WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) ) {
			return (string) $html;
		}
		[ $tag, $atts, $content ] = self::block_atts( $name, (array) ( $block['attrs'] ?? array() ) );
		if ( '' === ( $atts['id'] ?? '' ) ) {
			return ''; // Block ohne Auswahl: das Affiliate Toolkit zeigt nur im Editor einen Hinweis
		}
		return self::render( $tag, $atts, $content );
	}

	// ─── Widget ──────────────────────────────────────────────────────────────────

	/** id_base des Widgets des Affiliate Toolkit (Option widget_atkp_widget); Präfix seiner gespeicherten Werte. */
	public const WIDGET_ID_BASE = 'atkp_widget';

	/**
	 * Das Sidebar-Widget des Affiliate Toolkit nach dem Umzug weiter anzeigen: Dieselbe id_base übernimmt die gespeicherten
	 * Widgets samt ihrer Platzierung in den Seitenleisten.
	 */
	public static function register_widget(): void {
		if ( self::active() && class_exists( '\WP_Widget' ) && ! class_exists( 'atkp_widget' ) ) {
			register_widget( Widget\AtkpSidebar::class );
		}
	}

	public static function widget_name(): string {
		return __( 'Affiliate Toolkit widget (affilinode)', 'affilinode' );
	}

	public static function widget_description(): string {
		return __( 'Shows a product or a list of the Affiliate Toolkit with the data from affilinode.', 'affilinode' );
	}

	/** Formular: Die Einstellungen bleiben, wie sie sind; geändert wird mit dem affilinode-Widget. */
	public static function widget_form(): string {
		return '<p>' . esc_html__( 'The settings of this widget were taken over from the Affiliate Toolkit. To change it, add the affilinode widget instead.', 'affilinode' ) . '</p>';
	}

	/**
	 * Widget ausgeben (Hülle: Widget\AtkpSidebar).
	 *
	 * @param array<string, mixed> $args     Rahmen des Themes (before_widget …).
	 * @param array<string, mixed> $instance Gespeicherte Werte.
	 */
	public static function print_widget( array $args, array $instance ): void {
		echo View::kses_widget( self::widget_output( $args, $instance ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered by View::kses_widget() (allowed tags and protocols only).
	}

	/**
	 * Ausgabe eines gespeicherten Widgets des Affiliate Toolkit. Werte: atkp_widget_title, _product, _list, _template, _limit,
	 * _random, _usemainproduct (Produkt der Seite statt des gewählten), _content (Linktext). Die Klassen
	 * (_containercssclass, _elementcssclass) gibt es nicht mehr.
	 *
	 * @param array<string, mixed> $args     Rahmen des Themes (before_widget …).
	 * @param array<string, mixed> $instance Gespeicherte Werte.
	 */
	public static function widget_output( array $args, array $instance ): string {
		$get     = static fn( string $key ): string => is_scalar( $instance[ self::WIDGET_ID_BASE . '_' . $key ] ?? null ) ? trim( (string) $instance[ self::WIDGET_ID_BASE . '_' . $key ] ) : '';
		$product = ctype_digit( $get( 'product' ) ) ? $get( 'product' ) : '';
		$list    = ctype_digit( $get( 'list' ) ) ? $get( 'list' ) : '';
		if ( '' !== $get( 'usemainproduct' ) && '0' !== $get( 'usemainproduct' ) && function_exists( 'is_singular' ) && is_singular() ) {
			$main    = self::context_post( 'ATKP_product' );
			$product = '' !== $main ? $main : $product;
		}
		$atts = array();
		if ( '' !== $get( 'template' ) ) {
			$atts['template'] = $get( 'template' );
		}
		if ( '' !== $product && '0' !== $product ) {
			$tag         = 'atkp_product';
			$atts['id'] = $product;
		} elseif ( '' !== $list && '0' !== $list ) {
			$tag         = 'atkp_list';
			$atts['id'] = $list;
			$atts['limit'] = ctype_digit( $get( 'limit' ) ) && (int) $get( 'limit' ) > 0 ? $get( 'limit' ) : '10';
			if ( '' !== $get( 'random' ) && '0' !== $get( 'random' ) ) {
				$atts['randomsort'] = 'yes';
			}
		} else {
			return '';
		}
		$title = '' !== $get( 'title' ) ? (string) apply_filters( 'widget_title', $get( 'title' ), $instance ) : '';
		$html  = self::render( $tag, $atts, $get( 'content' ), array( 'box_kind' => Widget::KIND ) );
		if ( '' === trim( $html ) ) {
			return '';
		}
		return wp_kses_post( (string) ( $args['before_widget'] ?? '' ) )
			. ( '' !== $title ? wp_kses_post( (string) ( $args['before_title'] ?? '' ) ) . esc_html( $title ) . wp_kses_post( (string) ( $args['after_title'] ?? '' ) ) : '' )
			. $html
			. wp_kses_post( (string) ( $args['after_widget'] ?? '' ) );
	}

	/**
	 * Attribute eines Blocks atkp/product bzw. atkp/list als Shortcode-Attribute (Namen und Typen aus dem Quelltext des
	 * Affiliate Toolkit: productId, listId, template, limit, randomSort, buttonType, elementCss, containerCss, align,
	 * hideDisclaimer, trackingId, field, link, content).
	 *
	 * @param array<string, mixed> $attrs Block-Attribute.
	 * @return array{0: string, 1: array<string, string>, 2: string} [Shortcode, Attribute, Linktext]
	 */
	public static function block_atts( string $name, array $attrs ): array {
		$tag   = self::BLOCKS[ $name ] ?? 'atkp_product';
		$flat  = array();
		foreach ( $attrs as $key => $value ) {
			if ( is_bool( $value ) ) {
				$flat[ strtolower( (string) $key ) ] = $value ? 'yes' : 'no';
			} elseif ( is_scalar( $value ) ) {
				$flat[ strtolower( (string) $key ) ] = trim( (string) $value );
			}
		}
		$rename = array(
			'productid'      => 'id',
			'listid'         => 'id',
			'trackingid'     => 'tracking_id',
			'randomsort'     => 'randomsort',
			'buttontype'     => 'buttontype',
			'elementcss'     => 'elementcss',
			'containercss'   => 'containercss',
			'hidedisclaimer' => 'hidedisclaimer',
		);
		$atts = array();
		foreach ( $flat as $key => $value ) {
			$name_out = $rename[ $key ] ?? $key;
			if ( in_array( $name_out, array( 'id', 'template', 'tracking_id', 'randomsort', 'buttontype', 'elementcss', 'containercss', 'hidedisclaimer', 'field', 'link', 'limit' ), true ) && '' !== $value && 'no' !== $value ) {
				$atts[ $name_out ] = $value;
			}
		}
		// Ein Listenblock ohne Limit (0) zeigt alles; ein Produktblock nimmt die Ausrichtung als Container-Klasse (ignoriert)
		if ( isset( $atts['limit'] ) && '0' === $atts['limit'] ) {
			unset( $atts['limit'] );
		}
		return array( $tag, $atts, $flat['content'] ?? '' );
	}

	// ─── Zuordnung ───────────────────────────────────────────────────────────────

	/**
	 * Zuordnungstabelle der ATKP-Template-Namen.
	 *
	 * Werte für Produkte: box|horizontal|compact|card (Produktbox), offers (→ [affilinode_offers]), button (→ [affilinode_button]),
	 * history (→ [affilinode_price_history]). Werte für Listen: grid|list. Bei Namen wie grid_3_columns wird die Spaltenzahl
	 * übernommen (siehe map()).
	 *
	 * Mitgelieferte Vorlagen des Affiliate Toolkit (templates/*.blade.php): box, wide, secondwide, productbox, bestseller,
	 * grid_2_columns, grid_3_columns, list_display, moreoffers, moreoffers2–4, detailoffers, datasheet, variationboxes,
	 * sitestripe, notavailable. In bestehenden Installationen belegt: secondwide (Produkt), grid_3_columns (Liste),
	 * pricehistory_lastxdays (Produkt). Preisverlauf: Zeitraum aus dem Template-Namen (lastxdays → 30 Tage, lastxmonths → 180
	 * Tage, sonst 90), überschreibbar mit days="…" bzw. months="…" im ATKP-Shortcode. Eigene Vorlagen (Zahl = Beitrags-ID
	 * der Vorlage) und unbekannte Namen ergeben die Standardbox bzw. das Standardgitter.
	 *
	 * @return array{product: array<string, string>, list: array<string, string>}
	 */
	public static function template_map(): array {
		$map = array(
			'product' => array(
				'box'                      => 'box',
				'productbox'               => 'box',
				'detailbox'                => 'box',
				'bestseller'               => 'box',
				'default'                  => 'box',
				'datasheet'                => 'box',
				'variationboxes'           => 'box',
				'sitestripe'               => 'box',
				'secondbox'                => 'horizontal',
				'wide'                     => 'horizontal',
				'secondwide'               => 'horizontal',
				'horizontal'               => 'horizontal',
				'list_display'             => 'horizontal',
				'compact'                  => 'compact',
				'small'                    => 'compact',
				'textlink'                 => 'compact',
				'widget'                   => 'compact',
				'widget_small'             => 'compact',
				'card'                     => 'card',
				'grid'                     => 'card',
				'grid_2_columns'           => 'card',
				'grid_3_columns'           => 'card',
				'grid_4_columns'           => 'card',
				'moreoffers'               => 'offers',
				'moreoffers2'              => 'offers',
				'moreoffers3'              => 'offers',
				'moreoffers4'              => 'offers',
				'detailoffers'             => 'offers',
				'offers'                   => 'offers',
				'offertable'               => 'offers',
				'pricecomparison'          => 'offers',
				'pricehistory'             => 'history',
				'pricehistory_lastxdays'   => 'history',
				'pricehistory_lastxmonths' => 'history',
				'button'                   => 'button',
				'buttons'                  => 'button',
			),
			'list'    => array(
				'box'            => 'list',
				'productbox'     => 'list',
				'detailbox'      => 'list',
				'bestseller'     => 'list',
				'wide'           => 'list',
				'secondwide'     => 'list',
				'widget'         => 'list',
				'list'           => 'list',
				'list_display'   => 'list',
				'grid'           => 'grid',
				'card'           => 'grid',
				'grid_2_columns' => 'grid',
				'grid_3_columns' => 'grid',
				'grid_4_columns' => 'grid',
			),
		);
		return (array) Hooks::filter( 'atkp_template_map', $map );
	}

	/**
	 * ATKP-Shortcode auf eigenen Shortcode abbilden. Unbekannte Attribute werden ignoriert. Für [atkp ids="…"] mit
	 * mehreren Teilen (Produkte und Listen gemischt) liefert placements() alle, map() nur den ersten.
	 *
	 * @param array $atts ATKP-Attribute.
	 * @return array{0: string, 1: array<string, string>} [Tag, Attribute]; Tag „note“: nur Hinweis für Redakteure (kind, value)
	 */
	public static function map( string $tag, array $atts ): array {
		return self::placements( $tag, $atts )[0] ?? array( 'note', array( 'kind' => '', 'value' => '' ) );
	}

	/**
	 * Alle Darstellungen eines ATKP-Shortcodes in Ausgabereihenfolge ([atkp ids] kann mehrere ergeben).
	 *
	 * @param array $atts ATKP-Attribute.
	 * @return array<int, array{0: string, 1: array<string, string>}>
	 */
	public static function placements( string $tag, array $atts ): array {
		$atts = self::normalize( $atts );
		$kind = self::SHORTCODES[ $tag ] ?? 'product';
		if ( 'ids' === $kind ) {
			$results = self::map_ids( $atts );
		} elseif ( 'list' === $kind ) {
			$results = array( self::map_list( $atts ) );
		} else {
			$results = array( self::map_product( $atts ) );
		}
		$out = array();
		foreach ( $results as $result ) {
			$result = (array) Hooks::filter( 'atkp_shortcode', $result, $tag, $atts );
			$out[]  = array( (string) $result[0], (array) $result[1] );
		}
		return $out;
	}

	/**
	 * Verwendung eines Shortcodes einordnen: welche Attribute übernommen werden, welche reine Gestaltung sind (ignored)
	 * und welche Funktion keine Entsprechung hat (lost). Ein Attribut zählt nur, wenn es wirkt (randomsort="no" und
	 * leere Werte nicht). Dazu unbekannte Templates (templates) und nicht abbildbare Felder (fields).
	 *
	 * @param array $atts ATKP-Attribute (roh).
	 * @return array{kind: string, ignored: string[], lost: string[], templates: string[], fields: string[]}
	 */
	public static function report( string $tag, array $atts ): array {
		$atts   = self::normalize( $atts );
		$kind   = self::SHORTCODES[ $tag ] ?? 'product';
		$known  = self::ATTRIBUTES[ $kind ] ?? array();
		$report = array(
			'kind'      => $kind,
			'ignored'   => array(),
			'lost'      => array(),
			'templates' => array(),
			'fields'    => array(),
		);
		foreach ( $atts as $key => $value ) {
			if ( is_int( $key ) || '' === $value || in_array( strtolower( $value ), array( 'no', '0', 'false', 'none', 'nein' ), true ) ) {
				continue;
			}
			$how = $known[ $key ] ?? 'ignored';
			if ( 'trackingid' === $key || 'tracking' === $key ) {
				continue; // Schreibweisen von tracking_id
			}
			if ( 'ajax_mode' === $key && 'none' === strtolower( $value ) ) {
				continue;
			}
			if ( 'itemsperpage' === $key && ! ( ctype_digit( $value ) && (int) $value > 0 ) ) {
				continue;
			}
			if ( 'ignored' === $how ) {
				$report['ignored'][] = $key;
			} elseif ( 'lost' === $how ) {
				$report['lost'][] = $key;
			}
		}
		// keyword ohne shopid legt im Affiliate Toolkit nichts an
		if ( 'list' === $kind && in_array( 'keyword', $report['lost'], true ) && '' === ( $atts['shopid'] ?? '' ) ) {
			$report['lost'] = array_values( array_diff( $report['lost'], array( 'keyword' ) ) );
		}
		$template = strtolower( $atts['template'] ?? '' );
		if ( '' !== $template ) {
			$map = self::template_map()['product' === $kind ? 'product' : 'list'] ?? array();
			if ( ! isset( $map[ $template ] ) ) {
				$report['templates'][] = $template;
			}
		}
		$field = strtolower( $atts['field'] ?? '' );
		if ( '' !== $field && ! isset( self::FIELDS[ $field ] ) ) {
			$report['fields'][] = $field;
			$report['lost'][]   = 'field';
		}
		$report['ignored'] = array_values( array_unique( $report['ignored'] ) );
		$report['lost']    = array_values( array_unique( $report['lost'] ) );
		return $report;
	}

	/** Attribute bereinigen: Schlüssel klein, nur skalare Werte, Anführungszeichen entfernt. */
	private static function normalize( array $atts ): array {
		return array_change_key_case( array_map( array( self::class, 'clean' ), array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
	}

	/**
	 * [atkp_product …] → Box, Angebote, Button, Preisverlauf, Textlink oder Einzelfeld.
	 *
	 * @param array<int|string, string> $atts Bereinigte Attribute.
	 * @return array{0: string, 1: array<string, string>}
	 */
	private static function map_product( array $atts ): array {
		$id       = self::product_id( $atts );
		$common   = self::common( $atts );
		$field    = strtolower( $atts['field'] ?? '' );
		$link     = self::yes( $atts['link'] ?? '' );
		$template = strtolower( $atts['template'] ?? '' );

		if ( '' !== $field ) {
			if ( ! isset( self::FIELDS[ $field ] ) ) {
				return array( 'note', array( 'kind' => 'field', 'value' => $field ) );
			}
			$mapped = self::FIELDS[ $field ];
			// field mit link="yes": der Feldwert ist der Linktext
			return array(
				'affilinode_field',
				array(
					'id'    => $id,
					'field' => $mapped,
				) + ( $link && ! in_array( $mapped, array( 'url', 'image', 'asin', 'description' ), true ) ? array( 'link' => '1' ) : array() ) + $common,
			);
		}
		if ( $link ) {
			return array( 'affilinode_link', array( 'id' => $id ) + $common );
		}
		$map    = self::template_map()['product'] ?? array();
		$target = $map[ $template ] ?? 'box';
		return match ( $target ) {
			'offers'  => array( 'affilinode_offers', array( 'id' => $id ) + $common ),
			'button'  => array( 'affilinode_button', array( 'id' => $id ) + $common ),
			'history' => array(
				'affilinode_price_history',
				array(
					'id'   => $id,
					'days' => (string) self::history_days( $template, $atts ),
				) + array_diff_key( $common, array( 'tracking' => '' ) ),
			),
			default  => array(
				'affilinode_product',
				array(
					'id'       => $id,
					'template' => in_array( $target, array( 'box', 'horizontal', 'compact', 'card' ), true ) ? $target : 'box',
				) + $common,
			),
		};
	}

	/**
	 * [atkp_list …] → Liste; mit product_ids="1,2,3" stattdessen die Produkte (das Affiliate Toolkit zeigt dann nicht die Liste).
	 *
	 * @param array<int|string, string> $atts Bereinigte Attribute.
	 * @return array{0: string, 1: array<string, string>}
	 */
	private static function map_list( array $atts ): array {
		$template = strtolower( $atts['template'] ?? '' );
		$common   = self::common( $atts );
		$map      = self::template_map()['list'] ?? array();
		$target   = $map[ $template ] ?? 'grid';
		$limit    = $atts['limit'] ?? $atts['elementcount'] ?? '';
		$ids      = self::product_ids( $atts['product_ids'] ?? '' );
		if ( $ids ) {
			$out = array(
				'ids'      => implode( ',', $ids ),
				'template' => 'list' === $target ? 'horizontal' : 'card',
			) + $common;
			if ( 'grid' === $target && preg_match( '/(?:^|_)(\d)_?columns?$/', $template, $m ) ) {
				$out['columns'] = $m[1];
			}
			if ( ctype_digit( $limit ) && (int) $limit > 0 ) {
				$out['limit'] = $limit;
			}
			return array( 'affilinode_products', $out );
		}
		$id  = self::identifier( $atts['id'] ?? $atts[0] ?? '', 'list' );
		$id  = '' !== $id ? $id : self::context_id( 'ATKP_list', 'list' );
		$out = array(
			'id'       => $id,
			'template' => 'list' === $target ? 'list' : 'grid',
		) + $common;
		if ( 'grid' === $out['template'] && preg_match( '/(?:^|_)(\d)_?columns?$/', $template, $m ) ) {
			$out['columns'] = $m[1];
		}
		if ( ctype_digit( $limit ) && (int) $limit > 0 ) {
			$out['limit'] = $limit;
		}
		return array( 'affilinode_list', $out );
	}

	/**
	 * [atkp ids="1,2,3" …]: Produkte (und Listen, deren Einträge das Affiliate Toolkit aufklappt) in einer Darstellung.
	 * Aufeinanderfolgende Produkte werden zu einem [affilinode_products], eine Liste zu einem [affilinode_list]. Mit
	 * field/link zeigt das Affiliate Toolkit nur das erste Produkt.
	 *
	 * @param array<int|string, string> $atts Bereinigte Attribute.
	 * @return array<int, array{0: string, 1: array<string, string>}>
	 */
	private static function map_ids( array $atts ): array {
		$common = self::common( $atts );
		$parts  = array();
		foreach ( preg_split( '/\s*,\s*/', (string) ( $atts['ids'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token ) {
			$kind = 'product';
			if ( ctype_digit( $token ) ) {
				$kind = 'list' === self::post_kind( (int) $token ) ? 'list' : 'product';
			} elseif ( ! preg_match( '/^(asin|gtin|mpn|atkp):/i', $token ) ) {
				// Name oder Slug: erst als Produkt, dann als Liste suchen
				$found = self::lookup( $token, 'product' );
				if ( $found <= 0 ) {
					$found = self::lookup( $token, 'list' );
					$kind  = $found > 0 ? 'list' : 'product';
				}
				if ( $found > 0 ) {
					$token = (string) $found;
				}
			}
			$id = self::identifier( $token, $kind );
			if ( '' !== $id ) {
				$parts[] = array( $kind, $id );
			}
		}
		if ( ! $parts ) {
			return array( array( 'note', array( 'kind' => '', 'value' => '' ) ) );
		}
		$field = strtolower( $atts['field'] ?? '' );
		$link  = self::yes( $atts['link'] ?? '' );
		if ( '' !== $field || $link ) {
			$first = array_values( array_filter( $parts, static fn( array $part ): bool => 'product' === $part[0] ) )[0] ?? null;
			if ( ! $first ) {
				return array( array( 'note', array( 'kind' => '', 'value' => '' ) ) );
			}
			return array( self::map_product( array( 'id' => $first[1], 'field' => $field, 'link' => $link ? 'yes' : '', 'tracking_id' => $atts['tracking_id'] ?? '' ) + $atts ) );
		}

		$template = strtolower( $atts['template'] ?? '' );
		$map      = self::template_map()['list'] ?? array();
		$target   = $map[ $template ] ?? 'list'; // Voreinstellung des Affiliate Toolkit für [atkp ids]: „wide“ (untereinander)
		$limit    = $atts['limit'] ?? '';
		$columns  = preg_match( '/(?:^|_)(\d)_?columns?$/', $template, $m ) ? $m[1] : '';
		$out      = array();
		$run      = array();
		$flush    = static function () use ( &$run, &$out, $common, $target, $columns ): void {
			if ( $run ) {
				$atts_out = array(
					'ids'      => implode( ',', $run ),
					'template' => 'list' === $target ? 'horizontal' : 'card',
				) + $common;
				if ( 'grid' === $target && '' !== $columns ) {
					$atts_out['columns'] = $columns;
				}
				$out[] = array( 'affilinode_products', $atts_out );
				$run   = array();
			}
		};
		foreach ( $parts as [ $kind, $id ] ) {
			if ( 'list' === $kind ) {
				$flush();
				$out[] = array(
					'affilinode_list',
					array(
						'id'       => $id,
						'template' => 'list' === $target ? 'list' : 'grid',
					) + ( 'grid' === $target && '' !== $columns ? array( 'columns' => $columns ) : array() ) + $common,
				);
			} else {
				$run[] = $id;
			}
		}
		$flush();
		if ( ctype_digit( $limit ) && (int) $limit > 0 ) {
			// limit gilt für die ganze Ausgabe; bei einer einzelnen Darstellung setzen wir es dort, sonst an der ersten
			$out[0][1]['limit'] = $limit;
		}
		return $out;
	}

	/**
	 * Gemeinsame Attribute: Land/Sprache (locale, country, render) und die eigene Tracking-ID.
	 *
	 * @param array<int|string, string> $atts Bereinigte Attribute.
	 * @return array<string, string>
	 */
	private static function common( array $atts ): array {
		$common   = array_intersect_key( $atts, array_flip( array( 'locale', 'country', 'render' ) ) );
		$tracking = AawpMigration::tracking_id( $atts );
		return '' !== $tracking ? $common + array( 'tracking' => $tracking ) : $common;
	}

	/**
	 * Kennung eines Produkts: id (Post-ID, Name/Slug, asin:… usw.), sonst asin, sonst ean, sonst die Zuordnung der Seite.
	 *
	 * @param array<int|string, string> $atts Bereinigte Attribute.
	 */
	private static function product_id( array $atts ): string {
		$id = self::identifier( $atts['id'] ?? $atts[0] ?? '', 'product' );
		if ( '' !== $id ) {
			return $id;
		}
		foreach ( array(
			'asin' => 'asin',
			'ean'  => 'gtin',
		) as $attr => $prefix ) {
			$value = preg_split( '/[\s,]+/', (string) ( $atts[ $attr ] ?? '' ), -1, PREG_SPLIT_NO_EMPTY )[0] ?? '';
			$ids   = '' !== $value ? Shortcodes::ids( $prefix . ':' . $value ) : array();
			if ( $ids ) {
				return $ids[0];
			}
		}
		return self::context_id( 'ATKP_product', 'product' );
	}

	/**
	 * Produkt-IDs aus product_ids="1,2,3" (Post-IDs, Namen) als Kennungen.
	 *
	 * @return string[]
	 */
	private static function product_ids( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/\s*,\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token ) {
			$id = self::identifier( $token, 'product' );
			if ( '' !== $id ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Zuordnung der aktuellen Seite: Das Affiliate Toolkit speichert an Beiträgen, die ein Produkt bzw. eine Liste
	 * „besitzen“, die Post-ID in den Meta-Feldern ATKP_product bzw. ATKP_list und nutzt sie, wenn der Shortcode keine id hat.
	 */
	private static function context_id( string $meta_key, string $kind ): string {
		$post = self::context_post( $meta_key );
		return '' !== $post ? self::identifier( $post, $kind ) : '';
	}

	/** Post-ID aus dem Meta-Feld ATKP_product bzw. ATKP_list der aktuellen Seite ('' = keine). */
	private static function context_post( string $meta_key ): string {
		if ( ! function_exists( 'get_queried_object_id' ) || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}
		$post_id = (int) get_queried_object_id();
		$value   = $post_id > 0 ? get_post_meta( $post_id, $meta_key, true ) : '';
		return is_scalar( $value ) && ctype_digit( (string) $value ) ? (string) $value : '';
	}

	/** Steht ein Schalter auf „yes“ (auch 1, true, ja)? */
	private static function yes( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), array( 'yes', '1', 'true', 'ja', 'on' ), true );
	}

	/**
	 * Art des Beitrags mit dieser ID: product (atkp_product), list (atkp_list) oder unknown (anderer oder gelöschter Beitrag).
	 * Post-IDs sind über alle Beitragsarten eindeutig – so erkennt [atkp ids] Listen unter den IDs.
	 */
	private static function post_kind( int $post_id ): string {
		$type = function_exists( 'get_post_type' ) ? get_post_type( $post_id ) : false;
		return match ( $type ) {
			'atkp_list'    => 'list',
			'atkp_product' => 'product',
			default        => 'unknown',
		};
	}

	/**
	 * Produkt bzw. Liste anhand des Namens (Slug oder exakter Titel) finden, wie das Affiliate Toolkit es bei einer
	 * nicht numerischen id macht. 0 = nicht gefunden. Die Beiträge bleiben nach dem Umzug in der Datenbank.
	 */
	private static function lookup( string $name, string $kind ): int {
		if ( ! function_exists( 'get_posts' ) || '' === trim( $name ) ) {
			return 0;
		}
		$key = $kind . '|' . ( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 ) . '|' . $name;
		return self::$found[ $key ] ??= self::find( $name, $kind );
	}

	/** Treffer von lookup() je Aufruf der Seite (ein Name wird oft mehrfach gebraucht). */
	private static array $found = array();

	private static function find( string $name, string $kind ): int {
		$base = array(
			'post_type'        => 'list' === $kind ? 'atkp_list' : 'atkp_product',
			'post_status'      => array( 'publish', 'draft' ),
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
		);
		$slug = function_exists( 'sanitize_title' ) ? sanitize_title( $name ) : '';
		$ids  = '' !== $slug ? (array) get_posts( $base + array( 'name' => $slug ) ) : array();
		if ( ! $ids ) {
			$ids = (array) get_posts( $base + array( 'title' => $name ) );
		}
		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * Zeitraum für Preisverlauf-Templates: days="…" bzw. months="…" im Shortcode, sonst aus dem Template-Namen
	 * (…_lastxdays → 30, …_lastxmonths → 180, sonst 90). Begrenzt auf 7–365 Tage.
	 *
	 * @param array<string, string> $atts Bereinigte ATKP-Attribute.
	 */
	private static function history_days( string $template, array $atts ): int {
		$days = match ( true ) {
			ctype_digit( $atts['days'] ?? '' )              => (int) $atts['days'],
			ctype_digit( $atts['months'] ?? '' )            => (int) $atts['months'] * 30,
			str_ends_with( $template, '_lastxdays' )   => 30,
			str_ends_with( $template, '_lastxmonths' ) => 180,
			default                                    => Shortcodes::HISTORY_DAYS['default'],
		};
		return Shortcodes::history_days( array( 'days' => $days ) );
	}

	/** Attributwert ohne Leerraum und ohne übrig gebliebene (auch typografische bzw. kodierte) Anführungszeichen. */
	private static function clean( $value ): string {
		$value   = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$quotes  = '[\s"\'`\x{201C}\x{201D}\x{201E}\x{2018}\x{2019}\x{201A}\x{2032}\x{2033}\x{00AB}\x{00BB}]+';
		$cleaned = preg_replace( '/^' . $quotes . '|' . $quotes . '$/u', '', $value );
		return null === $cleaned ? trim( $value ) : $cleaned;
	}

	/**
	 * ATKP-ID → atkp:<ID> bzw. im Multisite (falls aktiviert) atkp:<Blog-ID>:<ID>; Namen und Slugs werden über die noch
	 * vorhandenen ATKP-Beiträge zur Post-ID aufgelöst; bereits präfixierte Kennungen bleiben.
	 *
	 * ATKP-Post-IDs sind nur je Unterseite eindeutig. Solange jede Unterseite einen eigenen Site-API-Key hat,
	 * löst der Server atkp:<ID> über die anfragende Site eindeutig auf. Teilen sich Unterseiten einen Key,
	 * braucht es die Blog-ID in der Kennung – das unterstützt der Server noch nicht,
	 * daher standardmäßig aus.
	 */
	private static function identifier( string $raw, string $kind = 'product' ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( ! ctype_digit( $raw ) ) {
			if ( ! preg_match( '/^(asin|gtin|mpn|atkp):/i', $raw ) ) {
				$found = self::lookup( $raw, $kind );
				if ( $found > 0 ) {
					$raw = (string) $found;
				}
			}
			if ( ! ctype_digit( $raw ) ) {
				return 'list' === $kind ? Shortcodes::list_id( $raw ) : ( Shortcodes::ids( $raw )[0] ?? '' );
			}
		}
		$post_id = ltrim( $raw, '0' );
		if ( '' === $post_id || strlen( $post_id ) > 12 ) {
			return '';
		}
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$scoped  = function_exists( 'is_multisite' ) && is_multisite() && $blog_id > 0
			&& (bool) Hooks::filter( 'atkp_blog_scoped', true, $blog_id );
		$id      = $scoped ? 'atkp:' . $blog_id . ':' . $post_id : 'atkp:' . $post_id;
		return (string) Hooks::filter( 'atkp_identifier', $id, $post_id, $blog_id, $kind );
	}

	/** Hinweistext für Redakteure (nur sie sehen ihn). */
	private static function note_text( string $kind, string $value ): string {
		return match ( $kind ) {
			/* translators: %s: field name of the Affiliate Toolkit shortcode */
			'field' => sprintf( __( 'affilinode: the Affiliate Toolkit field “%s” is not taken over.', 'affilinode' ), $value ),
			/* translators: %s: attribute of the Affiliate Toolkit shortcode, e.g. randomsort */
			'lost'  => sprintf( __( 'affilinode: the Affiliate Toolkit option “%s” has no equivalent and is ignored.', 'affilinode' ), $value ),
			default => __( 'affilinode: this Affiliate Toolkit shortcode is not taken over.', 'affilinode' ),
		};
	}
}
