<?php
/**
 * Module für die Page-Builder Divi, WPBakery und Beaver Builder (Issue #81).
 *
 * Wie Blöcke und Elementor-Widgets nur eine andere Eingabe für dieselben Shortcodes: Je Builder gibt es ein Modul
 * „affilinode“, das jede Darstellung aus Blocks::spec() anbietet (Auswahl „Darstellung“ und nur die Felder dieser
 * Darstellung) und über Shortcodes::call() ausgibt – Templates, Cache, Ladeart, Tracking, Klickstatistik und A/B-Test
 * gelten unverändert. Beschriftungen und Standardwerte kommen aus Blocks::spec() und Shortcodes::defaults(), die
 * Feldnamen sind dieselben wie bei Elementor (Elementor::control_name(): product_id, list_limit, common_locale …).
 * Schalter speichern alle drei Builder als on/off; leere bzw. fehlende Werte bedeuten den Standard des Shortcodes.
 *
 * Geladen wird nur, wenn der Builder es anstößt:
 *   Divi           – `et_builder_ready` → Builders\DiviModule (ET_Builder_Module, Slug affilinode_divi). Der Visual
 *                    Builder rendert das Modul serverseitig (vb_support „partial“: Vorschau per Ajax über render()).
 *   WPBakery       – `vc_before_init`, nur wenn vc_map() existiert → Shortcode [affilinode_wpbakery] samt vc_map().
 *                    Der Frontend-Editor zeigt die Ausgabe des Shortcodes. Produkt-, Listen-, Sicht- und
 *                    Kategoriefelder haben dieselbe Suche wie das Elementor-Panel (Parametertyp affilinode_pick).
 *   Beaver Builder – `init`, nur wenn FLBuilder existiert → Builders\BeaverModule (FLBuilderModule), Ausgabe in
 *                    includes/Builders/beaver/includes/frontend.php.
 * Divi und Beaver Builder bekommen keine Suche – eigene Feldtypen bräuchten dort ein eigenes React- bzw.
 * Template-Bundle. Ihre ID-Felder sagen, wo die ID steht (Shortcode unter affilinode → Produkte).
 *
 * Im Builder wird immer serverseitig gerendert (die Vorschau lädt nichts nach), mit Hinweisen statt leerer Stellen,
 * solange nichts gewählt oder nichts verbunden ist – wie bei Elementor.
 *
 * Alle Texte stehen hier (bin/i18n.php liest includes/ samt Unterordnern); die Modulklassen sind reine Hüllen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Builders {

	/** Slug des Divi-Moduls (zugleich sein Shortcode im Beitrag). */
	public const DIVI_SLUG = 'affilinode_divi';

	/** Shortcode des WPBakery-Elements (vc_map „base“). */
	public const WPBAKERY_TAG = 'affilinode_wpbakery';

	/** Eigener WPBakery-Parametertyp: Textfeld mit Suche darunter. */
	public const WPBAKERY_PICK = 'affilinode_pick';

	/** Slug des Beaver-Builder-Moduls. */
	public const BEAVER_SLUG = 'affilinode';

	/** Abschnitte (Divi-Toggles, Beaver-Tabs/-Abschnitte): wie die Elementor-Abschnitte. */
	public const SECTIONS = array( 'affilinode_selection', 'affilinode_language' );

	/** Divi-Gestaltungsfelder, die für eine Box keinen Sinn ergeben (Schrift, Text, Button, Modul-Link). */
	public const DIVI_ADVANCED = array(
		'fonts'        => false,
		'text'         => false,
		'button'       => false,
		'link_options' => false,
	);

	/** Feldtypen aus Blocks::spec(), deren Wert eine ID bzw. ein Schlüssel ist (=> Quelle der Suche wie bei Elementor). */
	private const IDS = array(
		'product'    => 'search',
		'products'   => 'search',
		'list'       => 'lists',
		'view'       => 'views',
		'categories' => 'categories',
		'category'   => 'categories',
		'system'     => 'systems',
	);

	public static function register_hooks(): void {
		add_action( 'et_builder_ready', array( self::class, 'divi' ) );
		add_action( 'vc_before_init', array( self::class, 'wpbakery' ) );
		add_action( 'init', array( self::class, 'beaver' ) );
		// Stylesheets der Boxen in den Vorschauen – tut ohne Builder nichts (editing() prüft deren Funktionen).
		add_action( 'wp_enqueue_scripts', array( self::class, 'preview_styles' ) );
	}

	// ─── Laden je Builder ─────────────────────────────────────────────────────

	/** Divi: Modul anlegen – der Konstruktor von ET_Builder_Module registriert es. */
	public static function divi(): void {
		if ( ! class_exists( 'ET_Builder_Module' ) ) {
			return;
		}
		new Builders\DiviModule();
	}

	/** WPBakery: Shortcode, Parametertyp mit Suche, Element und Suche im Editor. */
	public static function wpbakery(): void {
		if ( ! function_exists( 'vc_map' ) ) {
			return;
		}
		add_shortcode( self::WPBAKERY_TAG, array( self::class, 'wpbakery_shortcode' ) );
		$picker = function_exists( 'vc_add_shortcode_param' );
		if ( $picker ) {
			vc_add_shortcode_param( self::WPBAKERY_PICK, array( self::class, 'wpbakery_pick' ) );
		}
		vc_map( self::wpbakery_map( $picker ) );
		add_action( 'vc_backend_editor_enqueue_js_css', array( Elementor::class, 'editor_assets' ) );
		add_action( 'vc_frontend_editor_enqueue_js_css', array( Elementor::class, 'editor_assets' ) );
	}

	/** Beaver Builder: Modul samt Einstellungsformular registrieren. */
	public static function beaver(): void {
		if ( ! class_exists( 'FLBuilder' ) || ! class_exists( 'FLBuilderModule' ) || ! method_exists( 'FLBuilder', 'register_module' ) ) {
			return;
		}
		\FLBuilder::register_module( Builders\BeaverModule::class, self::beaver_form() );
	}

	// ─── Beschreibung ─────────────────────────────────────────────────────────

	public static function title(): string {
		return __( 'affilinode', 'affilinode' );
	}

	public static function description(): string {
		return __( 'Any affilinode box: product box, list, price comparison, comparison table, deals and more.', 'affilinode' );
	}

	/**
	 * Alle Felder des Moduls, unabhängig vom Builder: zuerst die Darstellung, dann die Felder jeder Darstellung,
	 * zuletzt Sprache, Land und Ladeart.
	 *
	 * @param bool $picker Der Builder zeigt unter ID-Feldern eine Suche (bestimmt den Hinweistext).
	 * @return array<string, array{attr: string, display: string, kind: string, type: string, label: string, default: string, section: string, options?: array<string, string>, on?: string, off?: string, min?: int, max?: int, help?: string, pick?: string, multiple?: bool, max_items?: int}>
	 */
	public static function fields( bool $picker ): array {
		$spec    = Blocks::spec();
		$options = array();
		foreach ( $spec as $name => $block ) {
			$options[ $name ] = (string) $block['title'];
		}
		$out = array(
			'display' => array(
				'attr'    => '',
				'display' => '',
				'kind'    => 'select',
				'type'    => 'select',
				'label'   => __( 'Box type', 'affilinode' ),
				'default' => 'product',
				'section' => self::SECTIONS[0],
				'options' => $options,
			),
		);
		foreach ( $spec as $display => $block ) {
			$defaults = Shortcodes::defaults( $block['tag'] );
			foreach ( $block['fields'] as $field ) {
				$out[ Elementor::control_name( $display, $field[0] ) ] = self::field( $display, $field, (string) ( $defaults[ $field[0] ] ?? '' ), $picker, self::SECTIONS[0] );
			}
		}
		foreach ( Blocks::common_fields() as $field ) {
			$out[ Elementor::control_name( '', $field[0] ) ] = self::field( '', $field, '', $picker, self::SECTIONS[1] );
		}
		return $out;
	}

	/**
	 * Ein Feld aus Blocks::spec() in neutraler Form.
	 *
	 * @param array $field array( Attribut, Typ, Beschriftung, Zusatz ).
	 */
	private static function field( string $display, array $field, string $default, bool $picker, string $section ): array {
		[ $attr, $kind, $label ] = $field;
		$extra                   = $field[3] ?? null;
		$out                     = array(
			'attr'    => (string) $attr,
			'display' => $display,
			'kind'    => (string) $kind,
			'type'    => 'text',
			'label'   => (string) $label,
			'default' => $default,
			'section' => $section,
		);
		switch ( $kind ) {
			case 'select':
				$options = array();
				foreach ( (array) $extra as $pair ) {
					$options[ (string) $pair[0] ] = (string) $pair[1];
				}
				$out['type']    = 'select';
				$out['options'] = $options;
				break;
			case 'toggle':
				$out['type']    = 'toggle';
				$out['on']      = (string) $extra['on'];
				$out['off']     = (string) $extra['off'];
				$out['default'] = (string) $extra['on'] === $default ? 'on' : 'off';
				break;
			case 'number':
				$out['type'] = 'number';
				$out['min']  = (int) ( $extra['min'] ?? 0 );
				$out['max']  = (int) ( $extra['max'] ?? 1000 );
				break;
			default:
				if ( isset( self::IDS[ $kind ] ) ) {
					$out['help'] = $picker ? Elementor::help( $kind ) : self::hint( $kind );
					if ( $picker ) {
						$out['pick']      = self::IDS[ $kind ];
						$out['multiple']  = in_array( $kind, array( 'products', 'categories' ), true );
						$out['max_items'] = (int) ( $extra['max'] ?? 0 );
					}
				}
		}
		// Tarifrechner: die eingerichteten Rechner zur Auswahl statt eines freien Schlüssels (wie bei Elementor).
		if ( 'calculator' === $display && 'key' === $attr ) {
			$calculators = Calculators::all();
			if ( $calculators ) {
				$options = array( '' => __( 'Nothing chosen yet', 'affilinode' ) );
				foreach ( $calculators as $calculator ) {
					$options[ $calculator['key'] ] = '' !== $calculator['label'] ? $calculator['label'] : $calculator['key'];
				}
				$out['type']    = 'select';
				$out['options'] = $options;
				unset( $out['help'] );
			}
		}
		return $out;
	}

	/** Hinweis unter ID-Feldern in Buildern ohne Suche (Divi, Beaver Builder). */
	public static function hint( string $kind ): string {
		return match ( $kind ) {
			'product'    => __( 'Product ID – copy it from the shortcode under affilinode → Products.', 'affilinode' ),
			'products'   => __( 'Product IDs separated by commas, in this order – from the shortcodes under affilinode → Products.', 'affilinode' ),
			'list'       => __( 'List ID from the affilinode dashboard (Lists).', 'affilinode' ),
			'view'       => __( 'Key of the category view from the affilinode dashboard.', 'affilinode' ),
			'categories' => __( 'Category keys separated by commas, e.g. smartphone. Empty = all categories.', 'affilinode' ),
			'category'   => __( 'Category key, e.g. smartphone. Empty = all products.', 'affilinode' ),
			'system'     => __( 'System such as hub:zigbee2mqtt. Empty = visitors choose.', 'affilinode' ),
			default      => '',
		};
	}

	/** Beschriftungen der Abschnitte. */
	public static function section_label( string $section ): string {
		return self::SECTIONS[1] === $section ? __( 'Language and country', 'affilinode' ) : __( 'Selection', 'affilinode' );
	}

	// ─── Ausgabe ──────────────────────────────────────────────────────────────

	/** Darstellung aus den Einstellungen; unbekannt oder leer = Produktbox. */
	public static function display( array $settings ): string {
		$display = is_scalar( $settings['display'] ?? null ) ? trim( (string) $settings['display'] ) : '';
		return isset( Blocks::spec()[ $display ] ) ? $display : 'product';
	}

	/**
	 * Shortcode-Name und Attribute aus den Einstellungen eines Moduls. Nur Felder der gewählten Darstellung und die
	 * gemeinsamen; fehlende (null) Werte lässt der Shortcode auf seinem Standard.
	 *
	 * @param array $settings Einstellungen (Feldname => Wert).
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function attributes( array $settings ): array {
		$display = self::display( $settings );
		$block   = Blocks::spec()[ $display ];
		$atts    = array();
		foreach ( array( $display => $block['fields'], '' => Blocks::common_fields() ) as $owner => $fields ) {
			foreach ( $fields as $field ) {
				$value = $settings[ Elementor::control_name( (string) $owner, $field[0] ) ] ?? null;
				if ( is_array( $value ) ) {
					$value = implode( ',', array_filter( array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
				}
				if ( null === $value || ! is_scalar( $value ) ) {
					continue;
				}
				$value = trim( (string) $value );
				if ( 'toggle' === $field[1] ) {
					$on  = (string) $field[3]['on'];
					$off = (string) $field[3]['off'];
					if ( 'on' === $value || $on === $value ) {
						$value = $on;
					} elseif ( 'off' === $value || $off === $value ) {
						$value = $off;
					} else {
						continue;
					}
				} elseif ( 'number' === $field[1] ) {
					// Divi-Schieberegler hängen je nach Version eine Einheit an („5px“).
					$value = (string) preg_replace( '/[^0-9.\-]/', '', $value );
				}
				$atts[ $field[0] ] = $value;
			}
		}
		return array( $block['tag'], $atts );
	}

	/**
	 * HTML eines Moduls: dieselbe Ausgabe wie der Shortcode. Im Builder serverseitig gerendert und mit Hinweisen,
	 * solange nichts gewählt oder nichts verbunden ist bzw. nichts zu zeigen ist.
	 *
	 * @param array $settings Einstellungen des Moduls.
	 * @param bool  $editing  Ausgabe im Builder bzw. in dessen Vorschau.
	 */
	public static function render( array $settings, bool $editing ): string {
		[ $tag, $atts ] = self::attributes( $settings );
		if ( ! $editing ) {
			return self::wrap( $tag, Shortcodes::call( $tag, $atts ) );
		}
		if ( ! Elementor::chosen( self::display( $settings ), $atts ) ) {
			return self::notice( __( 'affilinode: please choose a product, a list or a calculator in the module settings first.', 'affilinode' ) );
		}
		if ( ! Elementor::connected() ) {
			return self::notice( __( 'affilinode is not connected yet: enter your API key under affilinode → Settings, or switch on demo mode there to try the boxes with sample products.', 'affilinode' ) );
		}
		$previous                 = Shortcodes::$force_server;
		Shortcodes::$force_server = true;
		try {
			$html = Shortcodes::call( $tag, $atts );
		} finally {
			Shortcodes::$force_server = $previous;
		}
		if ( '' === trim( $html ) ) {
			return self::notice( __( 'affilinode: there is nothing to show here right now – visitors see an empty space.', 'affilinode' ) );
		}
		return self::wrap( $tag, $html );
	}

	/** Textlink und Einzelfeld sind Inline-Elemente – als Modul stehen sie in einem eigenen Absatz (wie im Block). */
	private static function wrap( string $tag, string $html ): string {
		return '' !== $html && in_array( $tag, Shortcodes::INLINE, true ) ? '<div class="acp-inline-block">' . $html . '</div>' : $html;
	}

	/** Hinweis im Builder (Besucher sehen ihn nie – render() zeigt ihn nur beim Bearbeiten). */
	private static function notice( string $message ): string {
		return '<p class="acp-missing" role="note">' . esc_html( $message ) . '</p>';
	}

	/** Läuft die Ausgabe in einem der drei Builder bzw. in seiner Vorschau? */
	public static function editing(): bool {
		return self::divi_editing() || self::wpbakery_editing() || self::beaver_editing();
	}

	/** Stylesheets aller Boxen in den Vorschauen – dort kommen Module per Ajax dazu, nach dem Laden der Seite. */
	public static function preview_styles(): void {
		if ( self::editing() ) {
			Elementor::preview_styles();
		}
	}

	// ─── Divi ─────────────────────────────────────────────────────────────────

	/** Visual Builder, Vorschau des Backend-Builders oder deren Ajax-Rendering eines Moduls. */
	public static function divi_editing(): bool {
		if ( ( function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() ) || ( function_exists( 'is_et_pb_preview' ) && is_et_pb_preview() ) ) {
			return true;
		}
		if ( ! function_exists( 'et_core_is_fb_enabled' ) || ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) {
			return false;
		}
		// Nur Redakteure bearbeiten im Builder; Besucher kommen hier nie weiter.
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only decides whether to show editor notices, changes no data; Divi checks its own nonce for the request.
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		return 'et_fb_ajax_render_shortcode' === $action;
	}

	/** Abschnitte im Einstellungsfenster (settings_modal_toggles). */
	public static function divi_toggles(): array {
		$toggles = array();
		foreach ( self::SECTIONS as $section ) {
			$toggles[ $section ] = self::section_label( $section );
		}
		return array( 'general' => array( 'toggles' => $toggles ) );
	}

	/**
	 * Felder für ET_Builder_Module::get_fields(): Felder einer Darstellung nur bei dieser (show_if).
	 *
	 * @return array<string, array>
	 */
	public static function divi_fields(): array {
		$out = array();
		foreach ( self::fields( false ) as $name => $field ) {
			$divi = array(
				'label'           => $field['label'],
				'option_category' => 'text' === $field['type'] ? 'basic_option' : 'configuration',
				'toggle_slug'     => $field['section'],
				'default'         => $field['default'],
			);
			switch ( $field['type'] ) {
				case 'select':
					$divi['type']    = 'select';
					$divi['options'] = $field['options'];
					break;
				case 'toggle':
					$divi['type']    = 'yes_no_button';
					$divi['options'] = array(
						'off' => __( 'No', 'affilinode' ),
						'on'  => __( 'Yes', 'affilinode' ),
					);
					break;
				case 'number':
					$divi['type']           = 'range';
					$divi['range_settings'] = array(
						'min'  => (string) $field['min'],
						'max'  => (string) $field['max'],
						'step' => '1',
					);
					$divi['unitless']       = true;
					$divi['validate_unit']  = false;
					break;
				default:
					$divi['type'] = 'text';
					if ( '' !== ( $field['help'] ?? '' ) ) {
						$divi['description'] = $field['help'];
					}
			}
			if ( '' !== $field['display'] ) {
				$divi['show_if'] = array( 'display' => $field['display'] );
			}
			$out[ $name ] = $divi;
		}
		return $out;
	}

	// ─── WPBakery ─────────────────────────────────────────────────────────────

	/** Frontend-Editor (Seite im Bearbeitungs-Iframe) oder dessen Nachladen eines Elements. */
	public static function wpbakery_editing(): bool {
		return ( function_exists( 'vc_is_page_editable' ) && vc_is_page_editable() ) || ( function_exists( 'vc_is_inline' ) && vc_is_inline() );
	}

	/**
	 * Beschreibung für vc_map(): ein Element „affilinode“ mit Darstellungsauswahl; Felder einer Darstellung nur bei
	 * dieser (dependency). Schalter als Ja/Nein-Auswahl (on/off) – ein nicht angehakter Haken fehlte im Shortcode
	 * ganz und fiele auf einen eingeschalteten Standard zurück.
	 *
	 * @param bool $picker Parametertyp mit Suche registriert (vc_add_shortcode_param vorhanden).
	 */
	public static function wpbakery_map( bool $picker ): array {
		$params = array();
		foreach ( self::fields( $picker ) as $name => $field ) {
			$param = array(
				'param_name' => $name,
				'heading'    => $field['label'],
				'std'        => $field['default'],
			);
			switch ( $field['type'] ) {
				case 'select':
					$values = array();
					foreach ( $field['options'] as $value => $label ) {
						$values[ $label ] = (string) $value;
					}
					$param['type']  = 'dropdown';
					$param['value'] = $values;
					break;
				case 'toggle':
					$param['type']  = 'dropdown';
					$param['value'] = array(
						__( 'Yes', 'affilinode' ) => 'on',
						__( 'No', 'affilinode' )  => 'off',
					);
					break;
				case 'number':
					$param['type']        = 'textfield';
					$param['description'] = sprintf( '%d–%d', $field['min'], $field['max'] );
					break;
				default:
					$param['type'] = '' !== ( $field['pick'] ?? '' ) ? self::WPBAKERY_PICK : 'textfield';
					if ( '' !== ( $field['help'] ?? '' ) ) {
						$param['description'] = $field['help'];
					}
					if ( '' !== ( $field['pick'] ?? '' ) ) {
						$param['affilinode_source']   = $field['pick'];
						$param['affilinode_multiple'] = (bool) $field['multiple'];
						$param['affilinode_max']      = (int) $field['max_items'];
					}
			}
			if ( '' !== $field['display'] ) {
				$param['dependency'] = array(
					'element' => 'display',
					'value'   => array( $field['display'] ),
				);
			}
			// Im Backend-Editor steht die Auswahl auf der Kachel des Elements.
			if ( 'display' === $name || in_array( $field['kind'], array( 'product', 'products', 'list', 'view' ), true ) ) {
				$param['admin_label'] = true;
			}
			if ( 'display' === $name ) {
				$param['save_always'] = true;
			}
			if ( self::SECTIONS[1] === $field['section'] ) {
				$param['group'] = self::section_label( $field['section'] );
			}
			$params[] = $param;
		}
		return array(
			'name'        => self::title(),
			'base'        => self::WPBAKERY_TAG,
			'description' => self::description(),
			'category'    => __( 'affilinode', 'affilinode' ),
			'params'      => $params,
		);
	}

	/**
	 * Shortcode [affilinode_wpbakery] (nur mit WPBakery registriert).
	 *
	 * @param array|string $atts Attribute (WordPress übergibt '' ohne Attribute).
	 */
	public static function wpbakery_shortcode( $atts ): string {
		return self::render( is_array( $atts ) ? $atts : array(), self::wpbakery_editing() );
	}

	/**
	 * Parametertyp affilinode_pick: Textfeld (wird gespeichert) und darunter die Suche aus dem Elementor-Panel, die
	 * per data-input in dieses Feld schreibt.
	 *
	 * @param array $settings Parameter aus vc_map().
	 * @param mixed $value    Gespeicherter Wert.
	 */
	public static function wpbakery_pick( $settings, $value ): string {
		$settings = is_array( $settings ) ? $settings : array();
		$name     = sanitize_key( (string) ( $settings['param_name'] ?? '' ) );
		// Eindeutig über Aufrufe hinweg: das Bearbeitungsfenster wird je Element neu per Ajax geladen.
		$input = 'affilinode-vc-' . $name . '-' . substr( md5( uniqid( '', true ) ), 0, 8 );
		return '<input type="text" id="' . esc_attr( $input ) . '" name="' . esc_attr( $name ) . '" class="wpb_vc_param_value wpb-textinput ' . esc_attr( $name ) . ' textfield" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" autocomplete="off">'
			. Elementor::picker( (string) ( $settings['affilinode_source'] ?? 'search' ), $name, ! empty( $settings['affilinode_multiple'] ), (int) ( $settings['affilinode_max'] ?? 0 ), $input );
	}

	// ─── Beaver Builder ───────────────────────────────────────────────────────

	/** Builder aktiv (auch bei dessen Ajax-Rendering eines Moduls). */
	public static function beaver_editing(): bool {
		return class_exists( 'FLBuilderModel' ) && method_exists( 'FLBuilderModel', 'is_builder_active' ) && \FLBuilderModel::is_builder_active();
	}

	/** Ordner des Moduls (Beaver lädt daraus includes/frontend.php). */
	public static function beaver_dir(): string {
		return dirname( FILE ) . '/includes/Builders/beaver/';
	}

	public static function beaver_url(): string {
		return plugins_url( 'includes/Builders/beaver/', FILE );
	}

	/**
	 * Einstellungsformular für FLBuilder::register_module(): Tab „Auswahl“ (Darstellung + Felder, die die
	 * Darstellungsauswahl per toggle einblendet) und Tab „Sprache und Land“.
	 */
	public static function beaver_form(): array {
		$sections = array_fill_keys( self::SECTIONS, array() );
		$toggle   = array();
		foreach ( self::fields( false ) as $name => $field ) {
			$beaver = array(
				'label'   => $field['label'],
				'default' => $field['default'],
			);
			switch ( $field['type'] ) {
				case 'select':
					$beaver['type']    = 'select';
					$beaver['options'] = $field['options'];
					break;
				case 'toggle':
					$beaver['type']    = 'select';
					$beaver['options'] = array(
						'on'  => __( 'Yes', 'affilinode' ),
						'off' => __( 'No', 'affilinode' ),
					);
					break;
				case 'number':
					$beaver['type']   = 'unit';
					$beaver['slider'] = array(
						'min'  => $field['min'],
						'max'  => $field['max'],
						'step' => 1,
					);
					break;
				default:
					$beaver['type'] = 'text';
					if ( '' !== ( $field['help'] ?? '' ) ) {
						$beaver['help'] = $field['help'];
					}
			}
			if ( '' !== $field['display'] ) {
				$toggle[ $field['display'] ]['fields'][] = $name;
			}
			$sections[ $field['section'] ][ $name ] = $beaver;
		}
		$sections[ self::SECTIONS[0] ]['display']['toggle'] = $toggle;

		$form = array();
		foreach ( self::SECTIONS as $index => $section ) {
			$form[ 0 === $index ? 'general' : $section ] = array(
				'title'    => self::section_label( $section ),
				'sections' => array(
					$section => array(
						'title'  => '',
						'fields' => $sections[ $section ],
					),
				),
			);
		}
		return $form;
	}

	/**
	 * Einstellungen eines Beaver-Moduls (stdClass in frontend.php) als Array.
	 *
	 * @param mixed $settings $settings aus frontend.php.
	 */
	public static function beaver_settings( $settings ): array {
		if ( is_object( $settings ) ) {
			return get_object_vars( $settings );
		}
		return is_array( $settings ) ? $settings : array();
	}
}
