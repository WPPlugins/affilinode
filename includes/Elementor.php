<?php
/**
 * Elementor-Widgets für die affilinode-Boxen.
 *
 * Wie die Blöcke (Blocks.php) sind die Widgets nur eine andere Eingabe für dieselben Shortcodes: Felder,
 * Beschriftungen und Standardwerte kommen aus Blocks::spec() und Shortcodes::defaults(), die Ausgabe aus
 * Blocks::render() → Shortcodes::shortcode(). Klickstatistik, Tracking, A/B-Test, Cache und Ajax-Nachladen
 * gelten damit genauso wie beim Shortcode.
 *
 * Ein Widget „affilinode box“ kann jede Darstellung (Auswahl + passende Felder per Elementor-`condition`), dazu
 * Produktbox, Produktliste und Preisvergleich als eigene Widgets, weil sie am häufigsten gebraucht werden.
 *
 * Diese Klasse referenziert keine Elementor-Klassen außerhalb der Hook-Callbacks; die Widget-Klassen
 * (includes/Elementor/*.php erweitern \Elementor\Widget_Base) werden erst geladen, wenn Elementor seine Widgets
 * registriert. Ohne Elementor hängt sich das Plugin nur an `elementor/loaded` – sonst passiert nichts.
 *
 * Alle Texte stehen hier (bin/i18n.php liest nur includes/*.php), die Widget-Klassen sind reine Hüllen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Elementor {

	/** Kategorie im Elementor-Panel. */
	public const CATEGORY = 'affilinode';

	/** Präfix der Widget-Namen (affilinode-box, affilinode-product …). */
	public const PREFIX = 'affilinode-';

	/** Handle von Skript und Stil der Suche im Elementor-Panel. */
	public const HANDLE = 'affilinode-elementor';

	/** Name des Widgets mit Darstellungsauswahl. */
	public const GENERIC = 'box';

	/** Darstellungen mit eigenem Widget (Schlüssel aus Blocks::spec()) => Klasse. */
	public const SINGLE = array(
		'product' => Elementor\ProductWidget::class,
		'list'    => Elementor\ListWidget::class,
		'offers'  => Elementor\OffersWidget::class,
	);

	/** Symbole aus Elementors eigenem Icon-Font (keine fremden Dateien). */
	private const ICONS = array(
		''        => 'eicon-products',
		'product' => 'eicon-single-product',
		'list'    => 'eicon-bullet-list',
		'offers'  => 'eicon-price-list',
	);

	/** Feldtypen aus Blocks::spec(), die eine Auswahlhilfe (Suche/Liste) unter dem Textfeld bekommen. */
	private const PICKERS = array(
		'product'    => 'search',
		'products'   => 'search',
		'list'       => 'lists',
		'view'       => 'views',
		'categories' => 'categories',
		// Eine Produktart (Produktsuche): dieselbe Auswahlliste, ersetzt statt anzuhängen
		'category'   => 'categories',
		// Kompatibilitäts-Check (#107): ein System
		'system'     => 'systems',
	);

	public static function register_hooks(): void {
		if ( did_action( 'elementor/loaded' ) ) {
			self::boot();
			return;
		}
		add_action( 'elementor/loaded', array( self::class, 'boot' ) );
	}

	/** Erst wenn Elementor geladen ist: Kategorie, Widgets, Panel-Suche und Stile der Vorschau. */
	public static function boot(): void {
		add_action( 'elementor/elements/categories_registered', array( self::class, 'register_category' ) );
		add_action( 'elementor/widgets/register', array( self::class, 'register_widgets' ) );
		add_action( 'elementor/editor/after_enqueue_scripts', array( self::class, 'editor_assets' ) );
		add_action( 'elementor/preview/enqueue_styles', array( self::class, 'preview_styles' ) );
	}

	/**
	 * @param object $manager \Elementor\Elements_Manager.
	 */
	public static function register_category( $manager ): void {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'add_category' ) ) {
			return;
		}
		$manager->add_category(
			self::CATEGORY,
			array(
				'title' => __( 'affilinode', 'affilinode' ),
				'icon'  => 'eicon-products',
			)
		);
	}

	/**
	 * @param object $manager \Elementor\Widgets_Manager.
	 */
	public static function register_widgets( $manager ): void {
		if ( ! is_object( $manager ) || ! class_exists( 'Elementor\Widget_Base' ) ) {
			return;
		}
		$classes = array_merge( array( Elementor\BoxWidget::class ), array_values( self::SINGLE ) );
		foreach ( $classes as $class ) {
			$widget = new $class();
			if ( method_exists( $manager, 'register' ) ) {
				$manager->register( $widget );
			} elseif ( method_exists( $manager, 'register_widget_type' ) ) {
				$manager->register_widget_type( $widget );
			}
		}
	}

	// ─── Beschreibung der Widgets ─────────────────────────────────────────────

	/** Elementor-Name eines Widgets; '' = das Widget mit Darstellungsauswahl. */
	public static function widget_name( string $display ): string {
		return self::PREFIX . ( '' === $display ? self::GENERIC : $display );
	}

	public static function widget_title( string $display ): string {
		if ( '' === $display ) {
			return __( 'affilinode box', 'affilinode' );
		}
		return (string) ( Blocks::spec()[ $display ]['title'] ?? $display );
	}

	public static function widget_icon( string $display ): string {
		return self::ICONS[ $display ] ?? self::ICONS[''];
	}

	/** @return string[] */
	public static function keywords( string $display ): array {
		$words = array( 'affilinode', 'affiliate', 'amazon', 'product', 'price' );
		if ( '' !== $display ) {
			$words[] = str_replace( '-', ' ', $display );
		}
		return $words;
	}

	/** Darstellung eines Widgets: fest oder aus der Einstellung „display“ des Widgets mit Auswahl. */
	public static function display( string $fixed, array $settings ): string {
		$spec    = Blocks::spec();
		$display = '' !== $fixed ? $fixed : (string) ( $settings['display'] ?? 'product' );
		return isset( $spec[ $display ] ) ? $display : 'product';
	}

	/** Name des Elementor-Steuerelements zu einem Shortcode-Attribut; '' = gemeinsames Feld (Sprache, Land, Laden). */
	public static function control_name( string $display, string $attr ): string {
		return ( '' === $display ? 'common' : str_replace( '-', '_', $display ) ) . '_' . $attr;
	}

	/**
	 * Abschnitte und Steuerelemente eines Widgets. Typen sind die Namen der Konstanten von
	 * \Elementor\Controls_Manager (TEXT, SELECT …); die Widget-Klasse setzt sie ein.
	 *
	 * @param string $fixed Darstellung des Widgets; '' = Widget mit Darstellungsauswahl.
	 * @return array<int, array{id: string, label: string, controls: array<string, array>}>
	 */
	public static function sections( string $fixed ): array {
		$spec     = Blocks::spec();
		$displays = '' !== $fixed && isset( $spec[ $fixed ] ) ? array( $fixed ) : array_keys( $spec );
		$controls = array();

		if ( '' === $fixed ) {
			$options = array();
			foreach ( $spec as $name => $block ) {
				$options[ $name ] = $block['title'];
			}
			$controls['display'] = array(
				'type'    => 'SELECT',
				'label'   => __( 'Box type', 'affilinode' ),
				'options' => $options,
				'default' => 'product',
			);
		}
		foreach ( $displays as $display ) {
			$condition = '' === $fixed ? array( 'display' => $display ) : null;
			$defaults  = Shortcodes::defaults( $spec[ $display ]['tag'] );
			foreach ( $spec[ $display ]['fields'] as $field ) {
				$controls += self::field_controls( $display, $field, (string) ( $defaults[ $field[0] ] ?? '' ), $condition );
			}
		}

		$common = array();
		foreach ( Blocks::common_fields() as $field ) {
			$common += self::field_controls( '', $field, '', null );
		}

		return array(
			array(
				'id'       => 'affilinode_selection',
				'label'    => __( 'Selection', 'affilinode' ),
				'controls' => $controls,
			),
			array(
				'id'       => 'affilinode_language',
				'label'    => __( 'Language and country', 'affilinode' ),
				'controls' => $common,
			),
		);
	}

	/**
	 * Steuerelement(e) zu einem Feld aus Blocks::spec().
	 *
	 * @param array      $field     array( Attribut, Typ, Beschriftung, Zusatz ).
	 * @param array|null $condition Elementor-Bedingung (nur im Widget mit Auswahl).
	 * @return array<string, array>
	 */
	private static function field_controls( string $display, array $field, string $default, ?array $condition ): array {
		[ $attr, $type, $label ] = $field;
		$extra                   = $field[3] ?? null;
		$name                    = self::control_name( $display, $attr );
		$control                 = array(
			'label'   => $label,
			'default' => $default,
		);

		switch ( $type ) {
			case 'select':
				$options = array();
				foreach ( (array) $extra as $pair ) {
					$options[ (string) $pair[0] ] = (string) $pair[1];
				}
				$control += array(
					'type'    => 'SELECT',
					'options' => $options,
				);
				break;
			case 'toggle':
				$control = array(
					'label'        => $label,
					'type'         => 'SWITCHER',
					'return_value' => (string) $extra['on'],
					'default'      => (string) $extra['on'] === $default ? (string) $extra['on'] : '',
				);
				break;
			case 'number':
				$control += array(
					'type' => 'NUMBER',
					'min'  => (int) ( $extra['min'] ?? 0 ),
					'max'  => (int) ( $extra['max'] ?? 1000 ),
					'step' => 1,
				);
				break;
			default:
				$control += array(
					'type'        => 'TEXT',
					'label_block' => true,
				);
				$help = self::help( $type );
				if ( '' !== $help ) {
					$control['description'] = $help;
				}
		}

		// Tarifrechner: die eingerichteten Rechner zur Auswahl statt eines freien Schlüssels.
		if ( 'calculator' === $display && 'key' === $attr ) {
			$calculators = Calculators::all();
			if ( $calculators ) {
				$options = array( '' => __( 'Nothing chosen yet', 'affilinode' ) );
				foreach ( $calculators as $calculator ) {
					$options[ $calculator['key'] ] = '' !== $calculator['label'] ? $calculator['label'] : $calculator['key'];
				}
				$control = array(
					'label'   => $label,
					'type'    => 'SELECT',
					'options' => $options,
					'default' => '',
				);
			}
		}

		$out = array( $name => $control );
		if ( isset( self::PICKERS[ $type ] ) ) {
			$out[ $name . '_pick' ] = array(
				'type'            => 'RAW_HTML',
				'raw'             => self::picker( self::PICKERS[ $type ], $name, in_array( $type, array( 'products', 'categories' ), true ), (int) ( $extra['max'] ?? 0 ) ),
				'content_classes' => 'affilinode-el-pick-wrap',
			);
		}
		if ( null !== $condition ) {
			foreach ( $out as $key => $value ) {
				$out[ $key ]['condition'] = $condition;
			}
		}
		return $out;
	}

	/** Hilfetext unter Textfeldern, in die eine ID gehört (auch WPBakery, Builders.php – dort mit derselben Suche). */
	public static function help( string $type ): string {
		return match ( $type ) {
			'product'    => __( 'Product ID – paste it, or search below.', 'affilinode' ),
			'products'   => __( 'Product IDs separated by commas, in this order – paste them, or search below.', 'affilinode' ),
			'list'       => __( 'List ID – paste it, or choose below.', 'affilinode' ),
			'view'       => __( 'Key of the category view – or choose below.', 'affilinode' ),
			'categories' => __( 'Category keys separated by commas – or choose below. Empty = all categories.', 'affilinode' ),
			'category'   => __( 'Category key – or choose below. Empty = all products.', 'affilinode' ),
			'system'     => __( 'System such as hub:zigbee2mqtt – or choose below. Empty = visitors choose.', 'affilinode' ),
			default      => '',
		};
	}

	/**
	 * Auswahlhilfe im Panel: Suchfeld + Trefferliste; assets/js/elementor.js füllt damit das Textfeld $target.
	 *
	 * @param string $source   search|lists|views|categories|systems (REST-Routen affilinode/v1/…, systems = compat-systems).
	 * @param string $target   Name des Steuerelements, das den Wert bekommt.
	 * @param bool   $multiple Werte mit Komma anhängen statt ersetzen.
	 * @param int    $max      Höchstzahl bei mehreren Werten (0 = ohne Grenze).
	 * @param string $input    HTML-ID des Textfelds außerhalb von Elementor (Sidebar-Widget, Widget.php); '' = das
	 *                         Steuerelement $target im Elementor-Panel.
	 */
	public static function picker( string $source, string $target, bool $multiple, int $max, string $input = '' ): string {
		$placeholder = match ( $source ) {
			'lists'      => __( 'Choose a list', 'affilinode' ),
			'views'      => __( 'Choose a category view', 'affilinode' ),
			'categories' => __( 'Choose categories', 'affilinode' ),
			'systems'    => __( 'Choose a system', 'affilinode' ),
			default      => __( 'Search product', 'affilinode' ),
		};
		return sprintf(
			'<div class="affilinode-el-pick" data-source="%1$s" data-target="%2$s" data-multiple="%3$s" data-max="%4$d"%6$s><input type="search" class="affilinode-el-pick__q" placeholder="%5$s" aria-label="%5$s" autocomplete="off"><p class="affilinode-el-pick__msg" aria-live="polite"></p><ul class="affilinode-el-pick__hits"></ul></div>',
			esc_attr( $source ),
			esc_attr( $target ),
			$multiple ? '1' : '0',
			max( 0, $max ),
			esc_attr( $placeholder ),
			'' !== $input ? ' data-input="' . esc_attr( $input ) . '"' : ''
		);
	}

	// ─── Ausgabe ──────────────────────────────────────────────────────────────

	/**
	 * Shortcode-Name und Attribute aus den Einstellungen eines Widgets.
	 *
	 * @param string $fixed    Darstellung des Widgets; '' = aus der Einstellung „display“.
	 * @param array  $settings Einstellungen des Widgets (get_settings_for_display()).
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function attributes( string $fixed, array $settings ): array {
		$display = self::display( $fixed, $settings );
		$block   = Blocks::spec()[ $display ];
		$atts    = array();
		foreach ( array( $display => $block['fields'], '' => Blocks::common_fields() ) as $owner => $fields ) {
			foreach ( $fields as $field ) {
				$value = $settings[ self::control_name( (string) $owner, $field[0] ) ] ?? null;
				if ( is_array( $value ) ) {
					$value = implode( ',', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
				}
				if ( null === $value || ! is_scalar( $value ) ) {
					continue;
				}
				$value = trim( (string) $value );
				if ( 'toggle' === $field[1] ) {
					// SWITCHER liefert return_value oder '' – '' ist der Aus-Wert des Shortcodes.
					$value = (string) $field[3]['on'] === $value ? (string) $field[3]['on'] : (string) $field[3]['off'];
				}
				$atts[ $field[0] ] = $value;
			}
		}
		return array( $block['tag'], $atts );
	}

	/**
	 * HTML eines Widgets: dieselbe Ausgabe wie der Shortcode. Im Elementor-Editor immer serverseitig gerendert
	 * (die Vorschau lädt nichts nach) und mit Hinweisen, solange nichts gewählt oder nichts verbunden ist.
	 *
	 * @param string $fixed    Darstellung des Widgets; '' = aus der Einstellung „display“.
	 * @param array  $settings Einstellungen des Widgets.
	 * @param bool   $editing  Ausgabe im Elementor-Editor bzw. in dessen Vorschau.
	 */
	public static function render( string $fixed, array $settings, bool $editing ): string {
		[ $tag, $atts ] = self::attributes( $fixed, $settings );
		if ( ! $editing ) {
			return Blocks::render( $tag, $atts );
		}
		if ( ! self::chosen( self::display( $fixed, $settings ), $atts ) ) {
			return self::notice( __( 'affilinode: please choose a product, a list or a calculator in the widget settings first.', 'affilinode' ) );
		}
		if ( ! self::connected() ) {
			return self::notice( __( 'affilinode is not connected yet: enter your API key under affilinode → Settings, or switch on demo mode there to try the boxes with sample products.', 'affilinode' ) );
		}
		$previous                 = Shortcodes::$force_server;
		Shortcodes::$force_server = true;
		try {
			$html = Blocks::render( $tag, $atts );
		} finally {
			Shortcodes::$force_server = $previous;
		}
		if ( '' === trim( $html ) ) {
			return self::notice( __( 'affilinode: there is nothing to show here right now – visitors see an empty space.', 'affilinode' ) );
		}
		return $html;
	}

	/**
	 * Der Shortcode zu einem Widget – Elementor schreibt ihn als „Klartext“ in post_content.
	 *
	 * So finden Beitrags-Check, Vorladen (Prefetch) und das frühe Laden der Stylesheets die Boxen auch
	 * in Elementor-Seiten, und ohne Elementor zeigt der Beitrag weiterhin die Boxen. Nur Attribute, die vom
	 * Standard abweichen; Zeichen, die einen Shortcode oder HTML beenden könnten, fallen weg.
	 *
	 * @param string $fixed    Darstellung des Widgets; '' = aus der Einstellung „display“.
	 * @param array  $settings Einstellungen des Widgets.
	 */
	public static function shortcode( string $fixed, array $settings ): string {
		[ $tag, $atts ] = self::attributes( $fixed, $settings );
		$defaults       = Shortcodes::defaults( $tag );
		$out            = '[' . $tag;
		foreach ( $atts as $key => $value ) {
			$value = trim( (string) preg_replace( '/["\[\]<>\x00-\x1F]+/', '', $value ) );
			if ( $value === (string) ( $defaults[ $key ] ?? '' ) ) {
				continue;
			}
			$out .= ' ' . $key . '="' . $value . '"';
		}
		return $out . ']';
	}

	/**
	 * Ist gewählt, was die Darstellung braucht (Produkt, Produkte, Liste/Sicht, Rechner, Produktart)?
	 *
	 * @param array<string, string> $atts Attribute.
	 */
	public static function chosen( string $display, array $atts ): bool {
		$fields   = Blocks::spec()[ $display ]['fields'] ?? array();
		$required = array();
		foreach ( $fields as $index => $field ) {
			if ( in_array( $field[1], array( 'product', 'products', 'list', 'view' ), true ) || ( 0 === $index && 'text' === $field[1] ) ) {
				$required[] = $field[0];
			}
		}
		if ( ! $required ) {
			return true;
		}
		// [affilinode_compare_picker]: Produktart ODER Produkte – „ids“ gehört zur Auswahl.
		if ( 'compare-picker' === $display ) {
			$required[] = 'ids';
		}
		// [affilinode_compare]: Produkte ODER gespeicherte Vergleichstabelle
		if ( 'compare' === $display ) {
			$required[] = 'table';
		}
		foreach ( $required as $attr ) {
			if ( '' !== trim( (string) ( $atts[ $attr ] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** API-Schlüssel hinterlegt oder Demo-Modus an? */
	public static function connected(): bool {
		return '' !== Settings::api_key() || (bool) Settings::get( 'demo_mode' );
	}

	/** Hinweis im Editor (Besucher sehen ihn nie – render() zeigt ihn nur beim Bearbeiten). */
	private static function notice( string $message ): string {
		return '<p class="acp-missing" role="note">' . esc_html( $message ) . '</p>';
	}

	/** Läuft die Ausgabe im Elementor-Editor oder in dessen Vorschau? */
	public static function editing(): bool {
		if ( ! class_exists( 'Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance ) ) {
			return false;
		}
		$elementor = \Elementor\Plugin::$instance;
		$editor    = $elementor->editor ?? null;
		$preview   = $elementor->preview ?? null;
		return ( is_object( $editor ) && method_exists( $editor, 'is_edit_mode' ) && $editor->is_edit_mode() )
			|| ( is_object( $preview ) && method_exists( $preview, 'is_preview_mode' ) && $preview->is_preview_mode() );
	}

	// ─── Assets ───────────────────────────────────────────────────────────────

	/** Suche im Elementor-Panel (eigenes Skript, spricht nur mit der REST-API dieser Site). */
	public static function editor_assets(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		self::enqueue_picker();
	}

	/**
	 * Skript und Stil der Auswahlhilfe samt Konfiguration – auch für das Sidebar-Widget (Widget.php), das dieselbe
	 * Suche in seinem Formular nutzt.
	 */
	public static function enqueue_picker(): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/elementor.css', FILE ), array(), VERSION );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/elementor.js', FILE ), array(), VERSION, true );
		wp_add_inline_script(
			self::HANDLE,
			'window.affilinodeElementor=' . wp_json_encode(
				array(
					'rest'  => esc_url_raw( rest_url( Rest::NS . '/' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
					'i18n'  => array(
						'searching' => __( 'Searching …', 'affilinode' ),
						'loading'   => __( 'Loading …', 'affilinode' ),
						'noHits'    => __( 'No results', 'affilinode' ),
						'failed'    => __( 'Search failed', 'affilinode' ),
						'max'       => __( 'That is the maximum.', 'affilinode' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/** Stylesheets der Boxen in der Vorschau des Editors – dort rendert Elementor per Ajax, ohne Footer. */
	public static function preview_styles(): void {
		Assets::register();
		foreach ( array( '', '-cards', '-offers', '-compare', '-price-history', '-price-alert', '-tariffs' ) as $suffix ) {
			wp_enqueue_style( Assets::STYLE . $suffix );
		}
	}
}
