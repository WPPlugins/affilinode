<?php
/**
 * Klassisches Sidebar-Widget „affilinode“ (WP_Widget, Issue #72).
 *
 * Wie Blöcke und Elementor-Widgets nur eine andere Eingabe für dieselben Shortcodes: Die Ausgabe läuft über
 * Shortcodes::call() – Templates, Cache, Ladeart (Hybrid/Ajax), Tracking, Klickstatistik und Affiliate-Hinweis
 * gelten unverändert. Box-Art für die Auswertung ist „widget“ (Attribut box_kind, View::BOX_KINDS): Awin
 * clickref4, eBay „~bwidget“ und die Klickstatistik zählen Klicks aus Sidebars getrennt von denen im Beitrag.
 *
 * Darstellungen für schmale Spalten: Produktbox (kompakt oder Karte), Produktliste (untereinander oder Raster),
 * Preisvergleich und Deals. Die Boxen richten sich per Container-Query nach der Breite ihres Platzes, in einer
 * Sidebar also nach der Handy-Fassung. Vergleichstabelle, Preisverlauf, Tarife und Rechner brauchen Breite bzw.
 * Eingaben und bleiben dem Beitrag vorbehalten.
 *
 * Registriert wird das Widget immer (nicht nur mit dem Plugin „Classic Widgets“): Der Block-Widget-Editor seit
 * WordPress 5.8 bietet registrierte WP_Widget-Klassen als „Legacy Widget“ an und rendert ihr Formular, der
 * Customizer ebenso; Page-Builder (z. B. Elementor unter „WordPress“) listen sie auch. Block-Themes ohne
 * Widget-Bereiche zeigen es nirgends – dort gibt es den Block „affilinode“.
 *
 * Beitrag der Ausgabe: auf Einzelseiten die Seite selbst, sonst keiner (0) – get_the_ID() wäre außerhalb der
 * Schleife auf Archiven der letzte Beitrag der Liste und ordnete Klicks falsch zu.
 *
 * Diese Klasse enthält alle Texte (bin/i18n.php liest nur includes/*.php); includes/Widget/Sidebar.php ist die
 * Hülle um \WP_Widget und wird erst bei `widgets_init` geladen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Widget {

	/** id_base des Widgets (Option widget_affilinode). */
	public const ID_BASE = 'affilinode';

	/** Box-Art für die Auswertung (View::BOX_KINDS). */
	public const KIND = 'widget';

	/** Skript, das im Formular die Felder der gewählten Darstellung zeigt. */
	public const HANDLE = 'affilinode-widget';

	/** Darstellungen => Shortcode. */
	public const DISPLAYS = array(
		'product' => 'affilinode_product',
		'list'    => 'affilinode_list',
		'offers'  => 'affilinode_offers',
		'deals'   => 'affilinode_deals',
	);

	/** Layouts je Darstellung (erstes = Standard in der Sidebar). */
	public const LAYOUTS = array(
		'product' => array( 'compact', 'card' ),
		'list'    => array( 'list', 'grid' ),
	);

	/** Einträge je Darstellung, wenn „Anzahl“ leer ist – in einer Sidebar weniger als im Beitrag. */
	public const LIMITS = array(
		'list'   => 5,
		'offers' => 3,
		'deals'  => 5,
	);

	public const MAX_LIMIT = 20;

	/** Gespeicherte Werte eines Widgets mit Standard. */
	public const DEFAULTS = array(
		'title'            => '',
		'display'          => 'product',
		'id'               => '',
		'list'             => '',
		'type'             => '',
		'product_template' => 'compact',
		'list_template'    => 'list',
		'limit'            => '',
		'tracking'         => '',
	);

	public static function register_hooks(): void {
		add_action( 'widgets_init', array( self::class, 'register' ) );
		if ( is_admin() ) {
			add_action( 'admin_enqueue_scripts', array( self::class, 'admin_assets' ) );
		}
		add_action( 'customize_controls_enqueue_scripts', array( self::class, 'assets' ) );
	}

	public static function register(): void {
		if ( class_exists( '\WP_Widget' ) && function_exists( 'register_widget' ) ) {
			register_widget( Widget\Sidebar::class );
		}
	}

	/**
	 * Suche und Feldumschaltung auf der Widget-Seite (klassisch und Block-Widget-Editor).
	 *
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function admin_assets( $hook_suffix ): void {
		if ( 'widgets.php' === $hook_suffix ) {
			self::assets();
		}
	}

	/** Suche (dieselbe wie im Elementor-Panel) und das kleine Skript zum Umschalten der Felder. */
	public static function assets(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		Elementor::enqueue_picker();
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/widget.js', FILE ), array(), VERSION, true );
	}

	// ─── Beschreibung ─────────────────────────────────────────────────────────

	public static function name(): string {
		return __( 'affilinode', 'affilinode' );
	}

	public static function description(): string {
		return __( 'Product box, product list, price comparison or deals from affilinode – for sidebars and footers.', 'affilinode' );
	}

	/** @return array<string, string> Darstellung => Name. */
	public static function display_labels(): array {
		return array(
			'product' => __( 'Product box', 'affilinode' ),
			'list'    => __( 'Product list', 'affilinode' ),
			'offers'  => __( 'Price comparison', 'affilinode' ),
			'deals'   => __( 'Deals', 'affilinode' ),
		);
	}

	public static function layout_label( string $layout ): string {
		return match ( $layout ) {
			'compact' => __( 'Compact', 'affilinode' ),
			'card' => __( 'Card', 'affilinode' ),
			'grid' => __( 'Grid', 'affilinode' ),
			default => __( 'Stacked', 'affilinode' ),
		};
	}

	// ─── Werte ────────────────────────────────────────────────────────────────

	/**
	 * Eingaben bereinigen (WP_Widget::update) – unbekannte Schlüssel fallen weg.
	 *
	 * @param array $raw Formularwerte.
	 * @return array<string, string>
	 */
	public static function sanitize( array $raw ): array {
		$out = self::DEFAULTS;
		$str = static fn( string $key ): string => is_scalar( $raw[ $key ] ?? null ) ? trim( (string) $raw[ $key ] ) : '';

		$out['title']   = sanitize_text_field( $str( 'title' ) );
		$out['display'] = isset( self::DISPLAYS[ $str( 'display' ) ] ) ? $str( 'display' ) : 'product';
		// Produkt-ID (UUID, ASIN, EAN, Demo-Kennung) bzw. Listen-ID: nur Zeichen, die in Kennungen vorkommen
		$out['id']   = substr( (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', $str( 'id' ) ), 0, 64 );
		$out['list'] = substr( (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', $str( 'list' ) ), 0, 64 );
		// Kategorien der Deals: Schlüssel mit Komma
		$out['type'] = implode( ',', array_slice( array_filter( array_map( static fn( $k ) => (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( trim( $k ) ) ), explode( ',', $str( 'type' ) ) ) ), 0, 20 ) );
		foreach ( self::LAYOUTS as $display => $layouts ) {
			$value                            = $str( $display . '_template' );
			$out[ $display . '_template' ] = in_array( $value, $layouts, true ) ? $value : $layouts[0];
		}
		$limit        = $str( 'limit' );
		$out['limit'] = '' === $limit || ! is_numeric( $limit ) ? '' : (string) max( 1, min( self::MAX_LIMIT, (int) $limit ) );
		$out['tracking'] = TrackingId::clean( $str( 'tracking' ) );
		return $out;
	}

	/**
	 * Shortcode und Attribute eines Widgets.
	 *
	 * @param array $instance Gespeicherte Werte (werden bereinigt).
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function attributes( array $instance ): array {
		$i       = self::sanitize( $instance );
		$display = $i['display'];
		$limit   = '' !== $i['limit'] ? $i['limit'] : (string) ( self::LIMITS[ $display ] ?? '' );
		$atts    = match ( $display ) {
			'list' => array(
				'id'       => $i['list'],
				'template' => $i['list_template'],
				'columns'  => '2',
				'limit'    => $limit,
				// Der Widget-Titel ersetzt den Listentitel – sonst stünde die Überschrift doppelt da
				'title'    => '' !== $i['title'] ? '0' : '1',
			),
			'offers' => array(
				'id'    => $i['id'],
				'limit' => $limit,
			),
			// Deals haben immer eine eigene Überschrift: der Widget-Titel wird zu ihr (output() setzt ihn nicht doppelt)
			'deals' => array(
				'type'     => $i['type'],
				'limit'    => $limit,
				'template' => 'list',
				'title'    => $i['title'],
			),
			default => array(
				'id'       => $i['id'],
				'template' => $i['product_template'],
				// Keine Vorschaubilder unter dem Hauptbild – in der Sidebar zu klein
				'thumbs'   => '0',
			),
		};
		$atts['box_kind'] = self::KIND;
		if ( '' !== $i['tracking'] ) {
			$atts['tracking'] = $i['tracking'];
		}
		return array( self::DISPLAYS[ $display ], array_filter( $atts, static fn( $v ): bool => '' !== $v ) );
	}

	/**
	 * Ist gewählt, was die Darstellung braucht? Deals kommen ohne Auswahl aus (alle Kategorien).
	 *
	 * @param array $instance Gespeicherte Werte.
	 */
	public static function chosen( array $instance ): bool {
		$i = self::sanitize( $instance );
		return match ( $i['display'] ) {
			'list' => '' !== $i['list'],
			'deals' => true,
			default => '' !== $i['id'],
		};
	}

	// ─── Ausgabe ──────────────────────────────────────────────────────────────

	/**
	 * HTML des Widgets samt Rahmen des Themes. Leer, wenn nichts zu zeigen ist – dann bleibt auch kein leerer
	 * Rahmen stehen. Wer Widgets bearbeiten darf, sieht statt der Lücke einen Hinweis, solange nichts gewählt ist.
	 *
	 * @param array $args     before_widget, after_widget, before_title, after_title (vom Theme).
	 * @param array $instance Gespeicherte Werte.
	 */
	public static function output( array $args, array $instance ): string {
		$i = self::sanitize( $instance );
		if ( ! self::chosen( $i ) ) {
			if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_theme_options' ) ) {
				return '';
			}
			$html = '<p class="acp-missing" role="note">' . esc_html__( 'affilinode: please choose a product or a list in the widget settings first.', 'affilinode' ) . '</p>';
		} else {
			[ $tag, $atts ] = self::attributes( $i );
			$html           = Shortcodes::call( $tag, $atts, self::post_id() );
			if ( '' === trim( $html ) ) {
				return '';
			}
		}
		$title = 'deals' === $i['display'] ? '' : $i['title'];
		if ( '' !== $title && function_exists( 'apply_filters' ) ) {
			$title = (string) apply_filters( 'widget_title', $title, $i, self::ID_BASE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		}
		return (string) ( $args['before_widget'] ?? '' )
			. ( '' !== $title ? (string) ( $args['before_title'] ?? '' ) . esc_html( $title ) . (string) ( $args['after_title'] ?? '' ) : '' )
			. $html
			. (string) ( $args['after_widget'] ?? '' );
	}

	/** Beitrag der Ausgabe: die Seite selbst auf Einzelseiten, sonst 0. */
	public static function post_id(): int {
		if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return 0;
		}
		return function_exists( 'get_queried_object_id' ) ? max( 0, (int) get_queried_object_id() ) : 0;
	}

	// ─── Formular ─────────────────────────────────────────────────────────────

	/**
	 * Formular im Widget-Bereich. Ohne JavaScript stehen alle Felder da (mit Angabe, wofür sie gelten);
	 * assets/js/widget.js blendet die der anderen Darstellungen aus.
	 *
	 * @param array    $instance Gespeicherte Werte.
	 * @param callable $id       Feldname => HTML-ID (WP_Widget::get_field_id).
	 * @param callable $name     Feldname => name-Attribut (WP_Widget::get_field_name).
	 */
	public static function form( array $instance, callable $id, callable $name ): string {
		$i       = self::sanitize( $instance );
		$display = $i['display'];
		$html    = '<div class="acp-widget-form">';

		$html .= self::text_field( $id( 'title' ), $name( 'title' ), __( 'Title', 'affilinode' ), $i['title'], '', __( 'With deals, the title becomes the heading of the deals box.', 'affilinode' ) );

		$options = '';
		foreach ( self::display_labels() as $value => $label ) {
			$options .= '<option value="' . esc_attr( $value ) . '"' . ( $value === $display ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '<p><label for="' . esc_attr( $id( 'display' ) ) . '">' . esc_html__( 'Box type', 'affilinode' ) . '</label>'
			. '<select class="widefat acp-widget-display" id="' . esc_attr( $id( 'display' ) ) . '" name="' . esc_attr( $name( 'display' ) ) . '">' . $options . '</select></p>';

		$html .= self::text_field( $id( 'id' ), $name( 'id' ), __( 'Product', 'affilinode' ), $i['id'], 'product offers', __( 'Product ID – paste it, or search below.', 'affilinode' ), $display )
			. self::shown( 'product offers', $display, Elementor::picker( 'search', 'id', false, 0, $id( 'id' ) ) );
		$html .= self::text_field( $id( 'list' ), $name( 'list' ), __( 'List', 'affilinode' ), $i['list'], 'list', __( 'List ID – paste it, or choose below.', 'affilinode' ), $display )
			. self::shown( 'list', $display, Elementor::picker( 'lists', 'list', false, 0, $id( 'list' ) ) );
		$html .= self::text_field( $id( 'type' ), $name( 'type' ), __( 'Categories (none selected = all)', 'affilinode' ), $i['type'], 'deals', __( 'Category keys separated by commas – or choose below. Empty = all categories.', 'affilinode' ), $display )
			. self::shown( 'deals', $display, Elementor::picker( 'categories', 'type', true, 0, $id( 'type' ) ) );

		foreach ( self::LAYOUTS as $owner => $layouts ) {
			$key     = $owner . '_template';
			$options = '';
			foreach ( $layouts as $layout ) {
				$options .= '<option value="' . esc_attr( $layout ) . '"' . ( $layout === $i[ $key ] ? ' selected' : '' ) . '>' . esc_html( self::layout_label( $layout ) ) . '</option>';
			}
			$html .= self::shown(
				$owner,
				$display,
				'<p><label for="' . esc_attr( $id( $key ) ) . '">' . esc_html__( 'Appearance', 'affilinode' ) . '</label>'
				. '<select class="widefat" id="' . esc_attr( $id( $key ) ) . '" name="' . esc_attr( $name( $key ) ) . '">' . $options . '</select></p>'
			);
		}

		$html .= self::shown(
			'list offers deals',
			$display,
			'<p><label for="' . esc_attr( $id( 'limit' ) ) . '">' . esc_html__( 'Number of entries', 'affilinode' ) . '</label>'
			. '<input class="tiny-text" type="number" step="1" min="1" max="' . esc_attr( (string) self::MAX_LIMIT ) . '" id="' . esc_attr( $id( 'limit' ) ) . '" name="' . esc_attr( $name( 'limit' ) ) . '" value="' . esc_attr( $i['limit'] ) . '" placeholder="' . esc_attr( (string) ( self::LIMITS[ $display ] ?? 5 ) ) . '">'
			. '<br><small>' . esc_html__( 'Empty = 5 list entries or deals, 3 offers.', 'affilinode' ) . '</small></p>'
		);

		$html .= self::text_field( $id( 'tracking' ), $name( 'tracking' ), __( 'Amazon tracking ID (empty = post or website)', 'affilinode' ), $i['tracking'], '', '' );
		$html .= '<p class="description">' . esc_html__( 'Same boxes as the shortcodes, sized for narrow columns. Clicks count as box type “Sidebar widget” in the statistics.', 'affilinode' ) . '</p>';
		return $html . '</div>';
	}

	/**
	 * Abschnitt, der nur für bestimmte Darstellungen gilt (data-acp-show für widget.js; ohne JS sichtbar).
	 *
	 * @param string $for     Darstellungen mit Leerzeichen; '' = immer.
	 * @param string $display Gewählte Darstellung (bestimmt den Anfangszustand).
	 */
	private static function shown( string $for, string $display, string $inner ): string {
		if ( '' === $for ) {
			return $inner;
		}
		$hidden = ! in_array( $display, explode( ' ', $for ), true );
		return '<div class="acp-widget-field" data-acp-show="' . esc_attr( $for ) . '"' . ( $hidden ? ' hidden' : '' ) . '>' . $inner . '</div>';
	}

	private static function text_field( string $field_id, string $field_name, string $label, string $value, string $for, string $help, string $display = '' ): string {
		$html = '<p><label for="' . esc_attr( $field_id ) . '">' . esc_html( $label ) . '</label>'
			. '<input class="widefat" type="text" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( $value ) . '" autocomplete="off">'
			. ( '' !== $help ? '<br><small>' . esc_html( $help ) . '</small>' : '' ) . '</p>';
		return self::shown( $for, $display, $html );
	}
}
