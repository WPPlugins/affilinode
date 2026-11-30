<?php
/**
 * Shortcodes: [affilinode_product], [affilinode_products], [affilinode_offers], [affilinode_compare], [affilinode_button], [affilinode_list], [affilinode_price_history],
 * [affilinode_spare_parts], [affilinode_accessories], [affilinode_tariffs], [affilinode_compare_picker], [affilinode_price_alert],
 * [affilinode_calculator], [affilinode_deals], [affilinode_details], [affilinode_amazon_list], [affilinode_context],
 * [affilinode_rating], [affilinode_link], [affilinode_field], [affilinode_search], [affilinode_advisor],
 * [affilinode_compat], [affilinode_alternatives], [affilinode_top], [affilinode_glance], [affilinode_scatter], [affilinode_energy],
 * [affilinode_coupons], [affilinode_packs], [affilinode_stock_alert], [affilinode_versus], [affilinode_banner],
 * [affilinode_look], [affilinode_software], [affilinode_support], [affilinode_buytime], [affilinode_seals],
 * [affilinode_packing], [affilinode_trip_plan].
 *
 * Bis 0.29 hießen sie [ac_product], [ac_list] … – siehe LEGACY. [affilinode_details] (0.33),
 * [affilinode_amazon_list], [affilinode_context] (0.34), [affilinode_rating] (Testbewertung, #68), Textlink,
 * Einzelfeld, die Produktsuche (#74), der Produktberater (#106), der Kompatibilitäts-Check (#107), die Alternativen
 * (#108), „Bester in der Kategorie“ (#109), „Auf einen Blick“ (#110), das Preis-Leistungs-Diagramm (#111), die
 * Folgekosten (#112), die Gutschein-Box (#115), „A vs B“ (#132), die Bannerbox (#170) und „Shop my Look“ (#172) kamen
 * später und haben deshalb keinen alten Namen.
 *
 * Zentrale Render-API, genutzt von Shortcodes, Block, REST (Ajax/Vorschau) und der Affiliate-Toolkit-Kompatibilität.
 * Hier stehen Registrierung, Attribute (defaults()), Verteilung (render()), Feed-Fassung, Prefetch-Anfragen und die
 * gemeinsamen Hilfen; die Darstellung jeder Box-Art steht in includes/Boxes/ (#140). Die öffentlichen Instanz-Hilfen
 * items(), ctx(), with_disclaimer(), missing(), box() usw. sind für diese Boxen da (Boxes\Box), keine Erweiterungs-API.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Shortcodes {

	public const TAGS = array( 'affilinode_product', 'affilinode_products', 'affilinode_offers', 'affilinode_compare', 'affilinode_button', 'affilinode_list', 'affilinode_price_history', 'affilinode_spare_parts', 'affilinode_accessories', 'affilinode_tariffs', 'affilinode_compare_picker', 'affilinode_price_alert', 'affilinode_calculator', 'affilinode_deals', 'affilinode_details', 'affilinode_amazon_list', 'affilinode_context', 'affilinode_rating', 'affilinode_link', 'affilinode_field', 'affilinode_search', 'affilinode_advisor', 'affilinode_compat', 'affilinode_alternatives', 'affilinode_complements', 'affilinode_top', 'affilinode_glance', 'affilinode_scatter', 'affilinode_energy', 'affilinode_coupons', 'affilinode_packs', 'affilinode_stock_alert', 'affilinode_versus', 'affilinode_banner', 'affilinode_look', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals', 'affilinode_packing', 'affilinode_trip_plan' );

	/**
	 * Darstellungen im Fließtext: Textlink und Einzelfeld. Immer serverseitig, ohne Box-Wrapper und ohne
	 * Ajax-Platzhalter (der wäre ein Block mitten im Absatz).
	 */
	public const INLINE = array( 'affilinode_link', 'affilinode_field' );

	/**
	 * Felder von [affilinode_field] (und affilinode_field() für Themes). Die AAWP-Felder (AawpMigration::FIELDS)
	 * sind alle dabei; stars ist die Sternebewertung wie in den Boxen, star_rating die schlichte aus AAWP. sales_rank:
	 * Amazon-Bestseller-Rang (#70). Prime gibt es nicht – die Amazon Creators API liefert keine Prime-Angabe (siehe
	 * prime_note()).
	 */
	public const FIELDS = array( 'price', 'title', 'link', 'url', 'button', 'shop', 'availability', 'stars', 'rating', 'reviews', 'image', 'thumb', 'brand', 'description', 'list_price', 'amount_saved', 'percentage_saved', 'last_update', 'asin', 'star_rating', 'sales_rank' );

	/** Dynamische Amazon-Listen ([affilinode_amazon_list]): Arten und höchstens so viele Einträge (wie die API). */
	public const AMAZON_LIST = array(
		'sorts' => array( 'bestseller', 'new' ),
		'max'   => 10,
	);

	/**
	 * Sortierungen mehrerer Produkte (#69, Attribut sort bzw. order bei [affilinode_amazon_list], dort ist sort die
	 * Listenart): position = Reihenfolge der Liste bzw. von ids, price/-price = aktueller Bestpreis auf-/absteigend,
	 * rating = Kundenbewertung, discount = Ersparnis gegenüber dem Streichpreis des Shops, title = alphabetisch.
	 */
	public const SORTS = array( 'position', 'price', '-price', 'rating', 'discount', 'title' );

	/** Darstellungen eines Produkts, die sich bei Nichtverfügbarkeit ausblenden lassen (hide_unavailable, #69). */
	public const HIDEABLE = array( 'affilinode_product', 'affilinode_button', 'affilinode_link', 'affilinode_field' );

	/** Abschnitte von [affilinode_details] in fester Reihenfolge (Attribut show). */
	public const DETAILS = array( 'description', 'proscons', 'specs' );

	/**
	 * Standardzeilen der Vergleichstabelle (Attribut rows, wie COMPARE_TABLE_STANDARD_ROWS in @ac/shared). Bild und
	 * Titel stehen im Spaltenkopf; Datenblattfelder kommen als field:<Feldschlüssel> dazu.
	 */
	public const COMPARE_ROWS = array( 'image', 'title', 'rating', 'review', 'price', 'button', 'pros', 'cons', 'highlights' );

	/** Höchstzahl der Zeilen einer Vergleichstabelle und Länge des Badges (wie COMPARE_TABLE_LIMITS). */
	public const COMPARE_TABLE = array(
		'rows'  => 60,
		'badge' => 40,
	);

	/**
	 * Alte Namen (bis 0.29) => neue.
	 *
	 * Bestehende Beiträge enthalten noch [ac_product …], [ac_list …] usw. Diese Inhalte sollen ohne Bearbeitung
	 * weiter funktionieren, deshalb bleiben die alten Namen als Alias registriert – solange die Einstellung
	 * „Alte Shortcodes [ac_…] weiter unterstützen“ an ist (Standard) und kein anderes Plugin den Namen belegt.
	 * Generator, Blöcke und Umzug schreiben nur noch die neuen Namen.
	 */
	public const LEGACY = array(
		'ac_product'        => 'affilinode_product',
		'ac_products'       => 'affilinode_products',
		'ac_offers'         => 'affilinode_offers',
		'ac_compare'        => 'affilinode_compare',
		'ac_button'         => 'affilinode_button',
		'ac_list'           => 'affilinode_list',
		'ac_price_history'  => 'affilinode_price_history',
		'ac_spare_parts'    => 'affilinode_spare_parts',
		'ac_tariffs'        => 'affilinode_tariffs',
		'ac_compare_picker' => 'affilinode_compare_picker',
		'ac_price_alert'    => 'affilinode_price_alert',
		'ac_calculator'     => 'affilinode_calculator',
		'ac_deals'          => 'affilinode_deals',
	);

	/** Vertragsangebote in [affilinode_tariffs]: Anzahl und Sortierungen der API. */
	public const TARIFFS = array(
		'limit' => 6,
		'max'   => 20,
		'sorts' => array( 'effective', 'monthly', 'upfront' ),
		'views' => array( 'full', 'compact', 'details' ),
		'networks' => array( 'telekom', 'vodafone', 'o2', '1und1' ),
	);

	/** Zeitraum des Preisverlaufs in Tagen (wie PRICE_HISTORY_DAYS in @ac/shared). */
	public const HISTORY_DAYS = array(
		'min'     => 7,
		'max'     => 365,
		'default' => 90,
	);

	/**
	 * Darstellung je Shortcode (includes/Boxes/, #140); ohne Eintrag die Produktbox. Textlink und Einzelfeld
	 * (Boxes\InlineBox) und der Rechner (Calculators) laufen in render_tag() eigens.
	 */
	private const BOXES = array(
		'affilinode_product'        => Boxes\ProductBox::class,
		'affilinode_products'       => Boxes\ProductsBox::class,
		'affilinode_offers'         => Boxes\OffersBox::class,
		'affilinode_compare'        => Boxes\CompareBox::class,
		'affilinode_versus'         => Boxes\VersusBox::class,
		'affilinode_button'         => Boxes\ButtonBox::class,
		'affilinode_list'           => Boxes\ListBox::class,
		'affilinode_amazon_list'    => Boxes\AmazonListBox::class,
		'affilinode_deals'          => Boxes\DealsBox::class,
		'affilinode_context'        => Boxes\ContextBox::class,
		'affilinode_price_history'  => Boxes\PriceHistoryBox::class,
		'affilinode_spare_parts'    => Boxes\SparePartsBox::class,
		'affilinode_accessories'   => Boxes\AccessoriesBox::class,
		'affilinode_alternatives'   => Boxes\AlternativesBox::class,
		'affilinode_complements'    => Boxes\ComplementsBox::class,
		'affilinode_tariffs'        => Boxes\TariffsBox::class,
		'affilinode_compare_picker' => Boxes\ComparePickerBox::class,
		'affilinode_search'         => Boxes\SearchBox::class,
		'affilinode_compat'         => Boxes\CompatBox::class,
		'affilinode_advisor'        => Boxes\AdvisorBox::class,
		'affilinode_top'            => Boxes\RankingBox::class,
		'affilinode_glance'         => Boxes\GlanceBox::class,
		'affilinode_scatter'        => Boxes\ScatterBox::class,
		'affilinode_energy'         => Boxes\EnergyBox::class,
		'affilinode_coupons'        => Boxes\CouponsBox::class,
		'affilinode_banner'         => Boxes\BannerBox::class,
		'affilinode_look'           => Boxes\LookBox::class,
		'affilinode_packs'          => Boxes\PacksBox::class,
		'affilinode_price_alert'    => Boxes\PriceAlertBox::class,
		'affilinode_stock_alert'    => Boxes\StockAlertBox::class,
		'affilinode_details'        => Boxes\DetailsBox::class,
		'affilinode_rating'         => Boxes\RatingBox::class,
		'affilinode_software'       => Boxes\SoftwareBox::class,
		'affilinode_support'        => Boxes\SupportBox::class,
		'affilinode_buytime'        => Boxes\BuytimeBox::class,
		'affilinode_seals'          => Boxes\SealsBox::class,
		'affilinode_packing'        => Boxes\PackingBox::class,
		'affilinode_trip_plan'      => Boxes\TripPlanBox::class,
	);

	/** Erzwingt Server-Rendering (REST-Vorschau, Ajax-Route). */
	public static bool $force_server = false;

	/** Ziel des Links „Made with affilinode“ unter den Boxen (#168). */
	public const POWERED_BY_URL = 'https://affilinode.com/?utm_source=box&utm_medium=referral';

	/**
	 * Ohne Link „Made with affilinode“ ausgeben – für Teile, die in eine schon gezeigte Box eingesetzt werden
	 * (Vergleichstabelle im Vergleichswähler, PublicRoutes::compare): Dort steht der Link bereits unter dem Wähler.
	 */
	public static bool $powered_by_off = false;

	/**
	 * Suchzustand für [affilinode_search] aus der REST-Route (PublicRoutes::search): Search::state() plus uid.
	 * null = aus der Adresse der Seite ($_GET) lesen.
	 *
	 * @var array<string, mixed>|null
	 */
	public static ?array $search_state = null;

	/**
	 * Zustand für [affilinode_advisor] aus der REST-Route (PublicRoutes::advisor): Parameter (aca_*) und uid.
	 * null = aus der Adresse der Seite ($_GET) lesen.
	 *
	 * @var array{params: array<string, mixed>, uid: string}|null
	 */
	public static ?array $advisor_state = null;

	/** @var array<string, Renderer> */
	private array $renderers = array();

	/** @var array<string, Boxes\Box> Darstellungen dieses Objekts, je Klasse einmal (box()). */
	private array $boxes = array();

	/** Aktueller Darstellungsmodus (für Länderumschalter). */
	private string $mode = 'server';

	/** Letzte Ausgabe scheiterte an der API (nicht: Produkt unbekannt) – dann auf Ajax ausweichen. */
	private bool $failed = false;

	/** Beitrag der aktuellen Ausgabe (Awin-Zuordnung je Artikel, auch im Ajax-Rendering). */
	private int $post_id = 0;

	/** Box-Art der aktuellen Ausgabe für die Auswertung je Box-Art (Shortcode ohne „affilinode_“, View::box_kind). */
	private string $kind = '';

	/** Beitrag der Ausgabe über call() statt get_the_ID() (Sidebar-Widget); null = get_the_ID(). */
	public static ?int $post_override = null;

	/** Ausgabe steht im Fließtext (INLINE): Hinweise für Redakteure als <span> statt <p>. */
	private bool $inline = false;

	/** Eigene Amazon-Tracking-ID der aktuellen Ausgabe ('' = die der Website, siehe TrackingId.php). */
	private string $tracking = '';

	/** Eigene Vorlage der aktuellen Ausgabe (#79, template="custom:<slug>"); '' = eingebaute Darstellung. */
	private string $custom = '';

	/** Länder des Umschalters dieser Ausgabe (#123, Attribut `countries`); '' = Einstellung der Website. */
	private string $countries = '';

	/** @var array<int, bool> Beiträge, zu deren ungültiger Tracking-ID der Hinweis schon kam (einmal je Seitenaufruf). */
	private array $tracking_noted = array();

	/** Maximales Preisalter dieser Ausgabe in Sekunden (#125: Attribut max_age in Stunden, sonst Einstellung). */
	private int $max_age = 0;

	/** „Preis aktualisiert vor …“ dieser Ausgabe (#125: Attribut price_age, sonst Einstellung): relative|datetime|off. */
	private string $price_age = '';

	/** „In den Amazon-Warenkorb“ dieser Ausgabe (#50: Attribut cart): '1' an, '0' aus, leer = Einstellung. */
	private string $cart = '';

	/** @var array{country: string, checked: ?int, max?: int} Meta der letzten Ausgabe (für Hybrid; max = Preisalter in s). */
	public array $last = array(
		'country' => '',
		'checked' => null,
	);

	public function __construct( private Repository $repository ) {}

	public function register(): void {
		foreach ( self::TAGS as $tag ) {
			add_shortcode( $tag, array( $this, 'shortcode' ) );
		}
		if ( ! self::legacy_enabled() ) {
			return;
		}
		foreach ( array_keys( self::LEGACY ) as $tag ) {
			// Alias nur, wenn der Name frei ist – ein anderes Plugin mit [ac_…] behält seinen Shortcode.
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( $this, 'shortcode' ) );
			}
		}
	}

	/** Werden die alten Namen [ac_…] noch unterstützt (Einstellung, Standard an)? */
	public static function legacy_enabled(): bool {
		return (bool) Settings::get( 'legacy_shortcodes' );
	}

	/**
	 * Alle Namen, unter denen die Shortcodes in Beiträgen stehen können: die neuen und – falls eingeschaltet – die alten.
	 *
	 * @return string[]
	 */
	public static function tags(): array {
		return self::legacy_enabled() ? array_merge( self::TAGS, array_keys( self::LEGACY ) ) : self::TAGS;
	}

	/**
	 * Neuer Name zu einem Shortcode-Namen; alte Namen werden übersetzt, unbekannte ergeben ''.
	 */
	public static function canonical( string $tag ): string {
		if ( in_array( $tag, self::TAGS, true ) ) {
			return $tag;
		}
		return self::LEGACY[ $tag ] ?? '';
	}

	public function repository(): Repository {
		return $this->repository;
	}

	/**
	 * Scheiterte die letzte Ausgabe an der API (nicht: Produkt unbekannt)?
	 *
	 * Für Besucher sehen beide Fälle gleich aus – eine leere Stelle. Der Nachlader braucht den Unterschied:
	 * Ein Fehler ist ein Grund, es später erneut zu versuchen; ein unbekanntes Produkt nicht.
	 */
	public function last_failed(): bool {
		return $this->failed;
	}

	/**
	 * Gültige Attribute je Shortcode mit Standardwerten.
	 *
	 * @return array<string, string>
	 */
	public static function defaults( string $tag ): array {
		/*
		 * Geolocation (#123): shops = berücksichtigte Shops, prefer = bevorzugter Partner (Shop-Typ oder -ID, Komma),
		 * countries = Länder dieser Box für Besucherland und Umschalter – je leer = Einstellung der Website.
		 */
		$common = array(
			'locale'    => '',
			'country'   => '',
			'render'    => '',
			'shops'     => '',
			'prefer'    => '',
			'countries' => '',
			// Preisaktualität (#125): max_age = Preise älter als so viele Stunden ausblenden (leer = Einstellung, Amazon
			// höchstens 24), price_age = „Preis aktualisiert vor …“ relative|datetime|off (leer = Einstellung)
			'max_age'   => '',
			'price_age' => '',
			// „In den Amazon-Warenkorb“ (#50): '' = Einstellung, 1 = Amazon-Buttons dieser Box zum Warenkorb, 0 = normal
			'cart'      => '',
		);
		$ident  = array(
			'asin' => '',
			'ean'  => '',
		);
		// Eigene Amazon-Tracking-ID (TrackingId.php) – nur bei Darstellungen mit Affiliate-Links; dazu box_kind =
		// eigene Box-Art für die Auswertung (View::BOX_KINDS, z. B. „widget“ aus dem Sidebar-Widget), sonst der Shortcode
		$tracking = array(
			'tracking' => '',
			'box_kind' => '',
		);
		/*
		 * Sortieren und Filtern mehrerer Produkte (#69, arrangement()): sort (SORTS, leer = Reihenfolge der Quelle),
		 * only_available = 1 nur verfügbare, min_discount = Mindestersparnis in % gegenüber dem Streichpreis des Shops,
		 * brand = Marken mit Komma.
		 */
		$arrange = array(
			'sort'           => '',
			'only_available' => '',
			'min_discount'   => '',
			'brand'          => '',
		);
		// Nicht verfügbare Einzeldarstellung ausblenden (#69): '' = Einstellung, 1 = ausblenden, 0 = nie ausblenden
		$hide = array( 'hide_unavailable' => '' );
		// Karussell (#80): view = carousel (gleichwertig template = carousel), autoplay = Sekunden je Wechsel (leer = aus)
		$carousel = array(
			'view'     => '',
			'autoplay' => '',
		);
		return match ( $tag ) {
			'affilinode_product'  => array(
				'id'       => '',
				'template' => 'box',
				'thumbs'   => '1',
				'variants' => '',
				'spare_parts' => '',
				// Alternativen unter der Box (#108): '' = Einstellung, 1 = zeigen, 0 = nie
				'alternatives' => '',
				// „Auf einen Blick“ unter der Box (#110): '' = Einstellung, 1 = zeigen, 0 = nie
				'glance'       => '',
				// Gutscheine der Händler unter der Box (#115): '' = Einstellung, 1 = zeigen, 0 = nie
				'coupons'      => '',
				// Packungsgrößen (#121): packs = Hinweis auf den günstigeren Stückpreis in der Box ('' = Einstellung, off,
				// hint), packs_box = Box „Packungsgrößen“ unter der Box ('' = Einstellung, 1 = zeigen, 0 = nie)
				'packs'        => '',
				'packs_box'    => '',
				// Preisvergleich im Dialog („Alle Preise vergleichen“): 1 = Knopf in der Box, '' = aus
				'popup'        => '',
				// „Wieder verfügbar“ unter der Box (#129): 1 = Formular, solange nicht lieferbar (ohne Amazon) und an
				'stock_alert'  => '',
				// Downloads unter der Box (Datenblatt, Anleitung, Energielabel; nur Links zur Quelle): 1 = zeigen
				'docs'         => '',
				// Eigener Titel für diese Box; leer = Titel aus affilinode (title_style)
				'title'       => '',
				'title_style' => '',
				// 0 = ohne „Mehr erfahren“ (Produktseite: Beschreibung steht dort als eigener Abschnitt)
				'more'        => '1',
				// 1 = Testnote und Urteil im Kopf der Box (Testbewertung aus Beitrag bzw. Dashboard, Rating.php)
				'rating'      => '',
			) + $hide + $tracking + $ident + $common,
			// Testbewertung (#68): Note, Testdatum, Fazit, Kriterien, Pro/Contra, Badge, Button zum besten Angebot.
			// title = eigene Überschrift; button, proscons, criteria = 0 blenden den Teil aus.
			'affilinode_rating'   => array(
				'id'          => '',
				'title'       => '',
				'title_style' => '',
				'criteria'    => '1',
				'proscons'    => '1',
				'button'      => '1',
			) + $tracking + $ident + $common,
			// Beschreibung, Vor- und Nachteile, Datenblatt; heading = Ebene der Überschriften (2 oder 3)
			'affilinode_details' => array(
				'id'      => '',
				'show'    => implode( ',', self::DETAILS ),
				'heading' => '2',
			) + $ident + $common,
			'affilinode_products' => array(
				'ids'      => '',
				'template' => 'card',
				'columns'  => '3',
				'title_style' => '',
				'rating'   => '',
				// Höchstzahl nach Sortieren und Filtern (0 = alle)
				'limit'    => '0',
				// Eigene Überschrift über den Produkten; leer = keine
				'title'       => '',
			) + $carousel + $arrange + $tracking + $ident + $common,
			// only_available = 1 lässt nicht lieferbare Angebote weg; packs (#121) = off, hint (Hinweis auf den günstigeren
			// Stückpreis) oder tabs (Reiter je Packungsgröße und Hinweis), '' = Einstellung
			'affilinode_offers'   => array(
				'id'     => '',
				'limit'  => '5',
				'header' => '1',
				'only_available' => '',
				'packs'  => '',
				// Eigener Titel für diese Box; leer = Titel aus affilinode (title_style)
				'title'       => '',
				'title_style' => '',
			) + $tracking + $ident + $common,
			// Packungsgrößen (#121, Packs.php): je Größe das günstigste Angebot mit Stückpreis und Ersparnis je Stück; sort =
			// quantity oder unit, only_available = 1 ohne Größen ohne Angebot, title = eigene Überschrift (leer =
			// „Packungsgrößen“, 0 = keine), heading = Ebene der Überschrift (2 oder 3)
			'affilinode_packs'    => array(
				'id'             => '',
				'sort'           => 'quantity',
				'only_available' => '',
				'title'          => '',
				'heading'        => '2',
			) + $tracking + $ident + $common,
			// table = gespeicherte Vergleichstabelle aus dem Dashboard (statt ids). Für Ad-hoc-Tabellen: rows = Zeilen
			// und Reihenfolge (COMPARE_ROWS, field:<Feld>), highlight = hervorgehobenes Produkt (Kennung oder Position),
			// badge = Text dazu („Testsieger“). Bei table überschreiben highlight und badge die gespeicherte Hervorhebung.
			'affilinode_compare'  => array(
				'ids'         => '',
				'table'       => '',
				'rows'        => '',
				'highlight'   => '',
				'badge'       => '',
				'title_style' => '',
				// Eigene Überschrift über der Tabelle; leer = keine
				'title'       => '',
			) + $tracking + $ident + $common,
			'affilinode_button'   => array(
				'id'    => '',
				'shop'  => 'best',
				'label' => '',
				// Titel für Auswertung und Screenreader; leer = Titel aus affilinode (title_style)
				'title'       => '',
				'title_style' => '',
			) + $hide + $tracking + $ident + $common,
			// „A vs B“ (#132, Versus.php): a, b, c = die Produkte (oder ids mit Komma, 2–3), title = eigene Überschrift
			// (leer = „A vs. B“, 0 = keine), heading = Ebene der Überschrift (2 oder 3), faq = häufige Fragen (leer bzw. 1 =
			// Standard, 0 = keine, 2–10 = so viele), schema = FAQPage-Markup ('' = Einstellung, 0, 1)
			'affilinode_versus'   => array(
				'a'           => '',
				'b'           => '',
				'c'           => '',
				'ids'         => '',
				'title'       => '',
				'heading'     => '2',
				'faq'         => '',
				'schema'      => '',
				'title_style' => '',
			) + $tracking + $common,
			// Textlink im Fließtext: text = Linktext (leer = Produkttitel, auch als eingeschlossener Inhalt),
			// price = 1 hängt den Preis an („… für 19,99 €“). Immer serverseitig (render wird ignoriert).
			'affilinode_link'     => array(
				'id'          => '',
				'text'        => '',
				'shop'        => 'best',
				'price'       => '',
				'title_style' => '',
				// Mini-Karte bei Zeiger/Fokus (#80, LinkPreview.php): '' = Einstellung, 1 = an, 0 = aus
				'preview'     => '',
			) + $hide + $tracking + $ident + $common,
			// Einzelfeld (FIELDS); text ersetzt den Titel (title, link, thumb, button), image = Bildnummer ab 1.
			'affilinode_field'    => array(
				'id'          => '',
				'field'       => 'price',
				'text'        => '',
				'shop'        => 'best',
				'image'       => '1',
				'title_style' => '',
				// Mini-Karte (#80), nur bei field="link"
				'preview'     => '',
				// 1 = der Feldwert ist selbst der Affiliate-Link (Umzug vom Affiliate Toolkit: field="…" link="yes")
				'link'        => '',
			) + $hide + $tracking + $ident + $common,
			'affilinode_list'     => array(
				'id'       => '',
				'view'     => '',
				'template' => 'grid',
				'columns'  => '3',
				'limit'    => '0',
				'title'    => '1',
				'ranking'  => '',
				'replace'  => '',
				'title_style' => '',
			) + array( 'autoplay' => '' ) + $arrange + $tracking + $common,
			// Dynamische Amazon-Liste: Bestseller bzw. Neuerscheinungen zum Stichwort (wie AAWP [amazon bestseller="…"]),
			// node = Amazon-BrowseNode zur Eingrenzung. affilinode legt die Liste beim ersten Abruf an.
			'affilinode_amazon_list' => array(
				'keyword'     => '',
				'sort'        => 'bestseller',
				'limit'       => (string) self::AMAZON_LIST['max'],
				'node'        => '',
				'template'    => 'grid',
				'columns'     => '3',
				'title'       => '1',
				'ranking'     => '',
				'replace'     => '',
				'title_style' => '',
				// Sortierung (#69) heißt hier order – sort ist die Listenart
				'order'       => '',
			) + $carousel + array_diff_key( $arrange, array( 'sort' => '' ) ) + $tracking + $common,
			// Deal-Box: type = Produktarten (Komma), min = Mindestersparnis in % (Preissturz laut Preisverlauf,
			// deshalb kein min_discount; nur verfügbare zeigt sie ohnehin), filter = Merkmalsfilter (deal_filter())
			'affilinode_deals'    => array(
				'type'        => '',
				'min'         => '10',
				'filter'      => '',
				'best'        => '',
				'min_offers'  => '',
				'limit'       => '8',
				'template'    => 'list',
				'columns'     => '3',
				'title'       => '',
				'title_style' => '',
				'sort'        => '',
				'brand'       => '',
			) + $carousel + $tracking + $common,
			// Passend zum Inhalt: Produkte zum übermittelten Beitrag (ContentSync.php), Begründung je Produkt
			'affilinode_context'  => array(
				'limit'       => '3',
				'template'    => 'grid',
				'columns'     => '3',
				'title'       => '',
				'title_style' => '',
			) + $carousel + $tracking + $common,
			'affilinode_price_history' => array(
				'id'     => '',
				'days'   => (string) self::HISTORY_DAYS['default'],
				'height' => '',
				// Eigener Titel für diese Box; leer = Titel aus affilinode (title_style)
				'title'       => '',
				'title_style' => '',
			) + $ident + $common,
			'affilinode_spare_parts'   => array(
				'id'       => '',
				'template' => 'grid',
				'columns'  => '3',
				'limit'    => '0',
				'title'    => '1',
				'title_style' => '',
			) + $tracking + $ident + $common,
			// Zubehör: wie die Ersatzteile (Layout, Spalten, Anzahl je Art, Überschrift)
			'affilinode_accessories'   => array(
				'id'       => '',
				'template' => 'grid',
				'columns'  => '3',
				'limit'    => '0',
				'title'    => '1',
				'title_style' => '',
			) + $tracking + $ident + $common,
			// Alternativen (#108): kinds = cheaper, better, successor (Reihenfolge = Reihenfolge der Karten), limit = Treffer
			// je Art (1–6), view = grid oder list, scope = site nur Produkte dieser Website, title = eigene Überschrift
			// (leer = „Alternativen zu …“, 0 = keine)
			'affilinode_alternatives' => array(
				'id'          => '',
				'kinds'       => implode( ',', Alternatives::KINDS ),
				'limit'       => (string) Alternatives::LIMIT['default'],
				'view'        => 'grid',
				'columns'     => '3',
				'scope'       => '',
				'title'       => '',
				'title_style' => '',
			) + $tracking + $ident + $common,
			// „Dazu passt auch“ (Issue #231): bestätigte Geräte „Passt dazu“; limit = Anzahl (1–6), view = grid oder list,
			// scope = site nur Produkte dieser Website, title = eigene Überschrift (leer = „Dazu passt auch“, 0 = keine)
			'affilinode_complements' => array(
				'id'          => '',
				'limit'       => (string) Complements::LIMIT['default'],
				'view'        => 'grid',
				'columns'     => '3',
				'scope'       => '',
				'title'       => '',
				'title_style' => '',
			) + $tracking + $ident + $common,
			// „Auf einen Blick“ (#110, Glance.php): count = Anzahl der Kernwerte (1–12), fields = Feld-Keys mit Komma
			// (leer = die wichtigsten), button = 1 Button zum besten Angebot, title = eigene Überschrift (leer = „Auf
			// einen Blick“, 0 = keine), heading = Ebene der Überschrift (2 oder 3)
			'affilinode_glance'   => array(
				'id'      => '',
				'count'   => (string) Glance::COUNT['default'],
				'fields'  => '',
				'button'  => '',
				'title'   => '',
				'heading' => '2',
			) + $tracking + $ident + $common,
			// Folgekosten (#112, Energy.php): compare = zweites Produkt zum Vergleich, years = Zeitraum (1–20), price =
			// Strompreis in ct/kWh, water = Wasserpreis in €/m³ (leer = Einstellung), cycles = Zyklen pro Woche, hours =
			// Stunden pro Tag (leer = Standard der Produktart), button = 1 Button zum besten Angebot, title = eigene
			// Überschrift (leer = „Folgekosten“, 0 = keine), heading = Ebene der Überschrift (2 oder 3)
			'affilinode_energy'   => array(
				'id'      => '',
				'compare' => '',
				'years'   => '5', // Energy::YEARS['default']
				'price'   => '',
				'water'   => '',
				'cycles'  => '',
				'hours'   => '',
				'button'  => '',
				'title'   => '',
				'heading' => '2',
			) + $tracking + $ident + $common,
			// Gutscheine (#115, Coupons.php): shop = Shop-ID des Kontos, merchant = Händler (Name oder Kennung im Netzwerk),
			// product = Produkt-Kennung (Händler mit Angebot dieses Produkts), kind = code, offer, free_shipping mit Komma,
			// limit = Anzahl (1–50), title = eigene Überschrift (leer = „Gutscheine und Aktionen“, 0 = keine), heading =
			// Ebene der Überschrift (2 oder 3)
			'affilinode_coupons'  => array(
				'shop'     => '',
				'merchant' => '',
				'product'  => '',
				'kind'     => '',
				'limit'    => (string) Coupons::LIMIT['default'],
				'title'    => '',
				'heading'  => '2',
			) + $tracking + $common,
			// Werbebanner (#170, Banners.php): id = Banner-ID(s) mit Komma (das erste ausspielbare), shop = Shop-ID des
			// Kontos, program = Programm-ID oder -Name, network = Netzwerk (Banners::NETWORKS), format = „300x250“,
			// horizontal, vertical, square (leer = automatisch), max_width = größte Breite in px, label = eigene
			// Kennzeichnung (leer = Anzeige-Kennzeichnung der Website), consent = Laden des Originals bei Auslieferung
			// „network“: '' bzw. click = nach Klick, direct = sofort (Consent-Tool der Seite regelt das)
			'affilinode_banner'   => array(
				'id'        => '',
				'shop'      => '',
				'program'   => '',
				'network'   => '',
				'format'    => '',
				'max_width' => '',
				'label'     => '',
				'consent'   => '',
			) + $tracking + $common,
			// „Shop my Look“ (#172, Looks.php): id = Code des Looks bzw. seine kopierte Adresse (…/look/<code>), title =
			// eigene Überschrift (leer = Name des Looks, 0 = keine), heading = Ebene (2/3)
			'affilinode_look'     => array(
				'id'      => '',
				'title'   => '',
				'heading' => '2',
			) + $tracking + $common,
			// Fakten-Boxen (Boxes\FactsBox, Facts.php): id = Produkt; title = eigene Überschrift (leer = Standard der Box, 0 =
			// keine), heading = Ebene der Überschrift (2 oder 3). Software-Steckbrief, „Bis wann gibt es Updates?“, „Jetzt kaufen
			// oder warten?“ und Siegel – ohne Angebote und Affiliate-Links, deshalb ohne tracking.
			'affilinode_software' => array(
				'id'      => '',
				'title'   => '',
				'heading' => '2',
			) + $ident + $common,
			'affilinode_support'  => array(
				'id'      => '',
				'title'   => '',
				'heading' => '2',
			) + $ident + $common,
			'affilinode_buytime'  => array(
				'id'      => '',
				'title'   => '',
				'heading' => '2',
			) + $ident + $common,
			'affilinode_seals'    => array(
				'id'      => '',
				'title'   => '',
				'heading' => '2',
			) + $ident + $common,
			// Packliste (Reise, Travel.php): id = Kürzel der Liste (Dashboard → Reise), climate = hot|warm|mild|cold|freezing|
			// rainy und season = spring|summer|autumn|winter wählen vor (leer = Voreinstellung der Liste; Besucher wählen in der
			// Adresse), controls = 0 blendet die Auswahl aus, title = eigene Überschrift (leer = „Packliste für <Ziel>“, 0 =
			// keine), heading = Ebene der Überschrift (2 oder 3)
			'affilinode_packing'  => array(
				'id'       => '',
				'climate'  => '',
				'season'   => '',
				'controls' => '1',
				'title'    => '',
				'heading'  => '2',
			) + $tracking + $common,
			// Reiseplan (Reise, Travel.php): id = Kürzel des Plans, title = eigene Überschrift (leer = Name des Plans, 0 =
			// keine), heading = Ebene der Überschrift (2 oder 3); Partnerlinks ohne Amazon-Tracking-ID
			'affilinode_trip_plan' => array(
				'id'      => '',
				'title'   => '',
				'heading' => '2',
			) + $common,
			// Gerät + Tarife: oben das Gerät ohne Vertrag (offers = Anzahl Shop-Angebote, 0 = keine), darunter Verträge
			'affilinode_tariffs'       => array(
				'id'     => '',
				'limit'  => (string) self::TARIFFS['limit'],
				'sort'   => 'effective',
				'offers' => '3',
				'title'  => '',
				// Ansicht: full | compact („Handy + Tarif“) | details („Tarifdetails“); Filter nach Anbieter und Netz
				'view'     => 'full',
				'provider' => '',
				'network'  => '',
				'title_style' => '',
			) + $tracking + $ident + $common,
			'affilinode_compare_picker' => array(
				'type'  => '',
				'max'   => '5',
				'ids'   => '',
				'title' => '',
				'title_style' => '',
			) + $tracking + $common,
			// Produktsuche mit Facetten (#74): type = Produktart (leer = alle), facets = brand, price, availability und
			// Datenblattfelder (field:<feld>), leer = Standard der API; per_page = Treffer je Seite (1–48),
			// view = grid oder list, scope = site nur Produkte dieser Website (leer = alle des Kontos)
			'affilinode_search'   => array(
				'type'        => '',
				'facets'      => '',
				'per_page'    => (string) Search::LIMITS['per_page'],
				'view'        => 'grid',
				'columns'     => '3',
				'scope'       => '',
				'title'       => '',
				'title_style' => '',
			) + $tracking + $common,
			// Kompatibilitäts-Check (#107, CompatCheck.php): system = vorgewähltes System (<art>:<wert>), choose = 0 ohne
			// Auswahl für Besucher, kind = nur diese Arten von Systemen wählbar, type = Produktart der Trefferliste,
			// product = Produkt prüfen (ja/nein/unbekannt statt Liste), per_page, sort, view, columns wie bei der Suche
			'affilinode_compat'   => array(
				'system'      => '',
				'choose'      => '1',
				'kind'        => '',
				'type'        => '',
				'product'     => '',
				'per_page'    => (string) CompatCheck::LIMITS['per_page'],
				'sort'        => '',
				'view'        => 'grid',
				'columns'     => '3',
				'title'       => '',
				'title_style' => '',
			) + $tracking + $ident + $common,
			// Bester in der Kategorie (#109, TopBox.php): type = Produktart (samt Unterarten), by = rating, value,
			// value:<feld> oder field:<feld> (bzw. by = field/value mit field = <feld>), limit = Plätze (1–10), view =
			// podium, grid oder list, scope = site nur Produkte dieser Website, available = 0 auch ohne aktuellen Preis,
			// badge = eigener Text des Badges von Platz 1, reasons = 0 ohne Begründungen, title = eigene Überschrift
			// (leer = Vorschlag der API)
			'affilinode_top'      => array(
				'type'        => '',
				'by'          => 'rating',
				'field'       => '',
				'limit'       => (string) TopBox::LIMITS['limit'],
				'view'        => 'podium',
				'columns'     => '3',
				'scope'       => '',
				'available'   => '',
				'badge'       => '',
				'reasons'     => '1',
				'title'       => '',
				'title_style' => '',
			) + $tracking + $common,
			// Preis-Leistungs-Diagramm (#111, ScatterChart.php): type = Produktart (samt Unterarten), field = Zahlenfeld
			// der y-Achse, highlight = hervorgehobenes Produkt (ID oder Kennung), limit = Punkte (1–100), scope = site
			// nur Produkte dieser Website, height = Höhe in px (240, 320, 400; leer = automatisch), table = 1 Tabelle
			// aufgeklappt, title = eigene Überschrift (leer = Vorschlag der API)
			'affilinode_scatter'  => array(
				'type'      => '',
				'field'     => '',
				'highlight' => '',
				'limit'     => (string) ScatterChart::LIMITS['limit'],
				'scope'     => '',
				'height'    => '',
				'table'     => '0',
				'title'     => '',
			) + $tracking + $common,
			// Produktberater (#106): id = Berater aus dem Dashboard („Produktberater“), view = grid oder list,
			// scope = site nur Produkte dieser Website, title = eigene Überschrift (leer = Name des Beraters)
			'affilinode_advisor'  => array(
				'id'          => '',
				'view'        => 'grid',
				'columns'     => '3',
				'scope'       => '',
				'title'       => '',
				'title_style' => '',
			) + $tracking + $common,
			// Tarifrechner eines Partnerprogramms (Calculators.php); consent: '' = wie hinterlegt, click, direct
			'affilinode_calculator'    => array(
				'key'     => '',
				'consent' => '',
			) + $common,
			'affilinode_price_alert'   => array(
				'id'     => '',
				'title'  => '',
				/** Vorschlag im Feld „Wunschpreis“: Zahl, oder leer für „5 % unter dem aktuellen Preis“. */
				'target' => '',
			) + $ident + $common,
			// „Wieder verfügbar“ (#129, PriceAlerts Typ stock): Formular nur, solange das Produkt bei keinem Shop außer
			// Amazon lieferbar ist; title = eigene Überschrift
			'affilinode_stock_alert'   => array(
				'id'    => '',
				'title' => '',
			) + $ident + $common,
			default       => $common,
		};
	}

	/**
	 * Shortcode-Callback.
	 *
	 * @param array|string $atts    Attribute.
	 * @param string|null  $content Inhalt (ungenutzt).
	 * @param string       $tag     Shortcode-Name.
	 */
	public function shortcode( $atts, $content = null, $tag = '' ): string {
		if ( isset( self::LEGACY[ (string) $tag ] ) ) {
			// Alter Name [ac_…]: als veraltet melden (nur mit WP_DEBUG sichtbar), entfällt mit 1.0 (#147)
			Legacy::deprecated_shortcode( (string) $tag );
		}
		$tag = self::canonical( (string) $tag );
		$tag = '' !== $tag ? $tag : 'affilinode_product';
		$a   = shortcode_atts( self::defaults( $tag ), is_array( $atts ) ? $atts : array(), $tag );
		// [affilinode_link id="…"]Linktext[/affilinode_link] – wie AAWPs [amazon link]
		if ( in_array( $tag, self::INLINE, true ) && '' === trim( (string) $a['text'] ) && is_string( $content ) && '' !== trim( $content ) ) {
			$a['text'] = wp_strip_all_tags( $content );
		}

		$post_id = self::$post_override ?? ( function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0 );
		$mode    = self::server_only( $tag ) ? 'server' : $this->render_mode( $a );
		Assets::enqueue( $tag, $a, $mode );

		if ( 'ajax' === $mode ) {
			// Der Nachlader rendert ohne Anmeldung – den Hinweis zu einer ungültigen Tracking-ID deshalb schon hier.
			$this->inline = false;
			return $this->tracking_for( $tag, $a, $post_id ) . Ajax::placeholder( $tag, $a, $post_id, $this->renderer() );
		}
		$html = $this->render( $tag, $a, $post_id, null, $mode );
		/*
		 * Konnte die API nicht erreicht werden und steht deshalb nichts da, wird der Ajax-Platzhalter
		 * ausgegeben: So brennt sich keine leere Stelle in einen Seiten-Cache, der Inhalt kommt nach.
		 * Nicht im Fließtext – der Platzhalter ist ein Block; dort bleibt die Stelle leer. Auf AMP-Seiten gibt es
		 * keinen Nachlader (#78): Die Stelle bleibt leer, der nächste Aufruf versucht es erneut.
		 */
		if ( $this->failed && ! self::$force_server && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( function_exists( 'is_admin' ) && is_admin() && ! wp_doing_ajax() ) && ! in_array( $tag, self::INLINE, true ) && ! Amp::is_request() && '' === trim( (string) preg_replace( '#<p class="acp-missing".*?</p>#s', '', $html ) ) ) {
			// Der Platzhalter braucht den Nachlader – auch bei Darstellungen, die sonst serverseitig laufen.
			Assets::enqueue( $tag, $a, 'ajax' );
			return Ajax::placeholder( $tag, $a, $post_id, $this->renderer() ) . $html;
		}
		if ( 'hybrid' === $mode && '' !== $html ) {
			return Ajax::wrap( $html, $tag, $a, $post_id, $this->last );
		}
		return $html;
	}

	/**
	 * Einen Shortcode aus PHP ausgeben – für affilinode_field() und affilinode_link() (includes/functions.php).
	 * Nur skalare Attribute; vor `init` (Einstellungen und Übersetzungen noch nicht geladen) bleibt es leer.
	 *
	 * @param array    $atts    Attribute wie im Shortcode.
	 * @param int|null $post_id Beitrag der Ausgabe (Zuordnung je Artikel); null = der aktuelle (get_the_ID()). Das
	 *                          Sidebar-Widget gibt den Beitrag der Seite bzw. 0 an – außerhalb der Schleife wäre
	 *                          get_the_ID() auf Archiven der letzte Beitrag der Liste.
	 */
	public static function call( string $tag, array $atts, ?int $post_id = null ): string {
		if ( '' === self::canonical( $tag ) || ( function_exists( 'did_action' ) && ! did_action( 'init' ) ) ) {
			return '';
		}
		$atts     = array_map( 'strval', array_filter( $atts, 'is_scalar' ) );
		$previous = self::$post_override;
		if ( null !== $post_id ) {
			self::$post_override = max( 0, $post_id );
		}
		try {
			return Plugin::instance()->shortcodes()->shortcode( $atts, null, self::canonical( $tag ) );
		} finally {
			self::$post_override = $previous;
		}
	}

	/**
	 * Box-Art einer Ausgabe für die Auswertung: das Attribut box_kind, wenn es ein erlaubter Wert ist (View::BOX_KINDS),
	 * sonst der Shortcode-Name (View::box_kind).
	 *
	 * @param array $a Attribute.
	 */
	public static function kind_of( string $tag, array $a ): string {
		$own = strtolower( trim( (string) ( $a['box_kind'] ?? '' ) ) );
		return in_array( $own, View::BOX_KINDS, true ) ? $own : View::box_kind( $tag );
	}

	/**
	 * Darstellungen, die immer serverseitig ausgegeben werden: Wähler und Preisalarm laden selbst nach bzw. sind ein
	 * Formular, der Rechner ebenso. Die Produktdetails haben keine Preise, die veralten könnten – und ihr Text soll
	 * im HTML stehen, damit Suchmaschinen ihn sehen – ebenso die Testbewertung (samt Review im JSON-LD, das nur
	 * serverseitig entsteht). Textlink und Einzelfeld stehen im Fließtext, wo kein
	 * Platzhalter-Block hinpasst. Produktsuche und Produktberater lesen ihren Zustand aus der Adresse und laden selbst nach,
	 * der Kompatibilitäts-Check ist ein Formular mit Zustand in der Adresse. „Auf einen Blick“ (#110) zeigt Fakten
	 * ohne Preise (der optionale Button nennt keinen) – wie die Produktdetails gehört der Text ins HTML. Die Folgekosten
	 * (#112) rechnen mit Labelwerten statt Angebotspreisen und haben ein Formular, das energy.js belebt.
	 */
	public static function server_only( string $tag ): bool {
		return in_array( $tag, array_merge( array( 'affilinode_compare_picker', 'affilinode_price_alert', 'affilinode_stock_alert', 'affilinode_calculator', 'affilinode_details', 'affilinode_rating', 'affilinode_search', 'affilinode_advisor', 'affilinode_compat', 'affilinode_glance', 'affilinode_energy', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals', 'affilinode_packing', 'affilinode_trip_plan' ), self::INLINE ), true );
	}

	/**
	 * server|ajax|hybrid – Attribut vor Einstellung; REST, Feeds und Admin immer server.
	 *
	 * @param array $a Attribute.
	 */
	public function render_mode( array $a ): string {
		// AMP-Seiten (#78): kein Nachlade-Skript – alles serverseitig, auch bei render="ajax" bzw. "hybrid"
		if ( self::$force_server || Amp::is_request() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_feed' ) && is_feed() ) || ( function_exists( 'is_admin' ) && is_admin() && ! wp_doing_ajax() ) ) {
			return 'server';
		}
		$mode = (string) ( $a['render'] ?? '' );
		return in_array( $mode, array( 'server', 'ajax', 'hybrid' ), true ) ? $mode : (string) Settings::get( 'render_mode' );
	}

	/**
	 * Darstellung serverseitig rendern.
	 *
	 * @param array       $a       Attribute (bereits mit shortcode_atts normalisiert).
	 * @param string|null $country Land überschreiben (Geolocation).
	 * @param string      $mode    Darstellungsmodus (für Länderumschalter).
	 */
	public function render( string $tag, array $a, int $post_id = 0, ?string $country = null, string $mode = 'server' ): string {
		$a             = $a + self::defaults( $tag );
		$scope         = I18n::scope( $post_id ?: null, (string) $a['locale'], $country ?? (string) $a['country'] );
		$this->mode    = $mode;
		$this->failed  = false;
		$this->post_id = max( 0, $post_id );
		$this->kind    = self::kind_of( $tag, $a );
		$this->inline  = in_array( $tag, self::INLINE, true );
		$this->last    = array(
			'country' => $scope['country'],
			'checked' => null,
		);
		// Preisalter und „Preis aktualisiert vor …“ je Box (#125)
		$this->max_age   = self::max_age_of( (string) ( $a['max_age'] ?? '' ) );
		$this->price_age = View::price_age_format( (string) ( $a['price_age'] ?? '' ) );
		$cart            = strtolower( trim( (string) ( $a['cart'] ?? '' ) ) );
		$this->cart      = in_array( $cart, array( '1', 'true', 'yes', 'ja' ), true ) ? '1' : ( in_array( $cart, array( '0', 'false', 'no', 'nein' ), true ) ? '0' : '' );
		$notice = $this->tracking_for( $tag, $a, $this->post_id );
		// Eigene Vorlage (#79): template="custom:<slug>" → eingebaute Darstellung als Layout bzw. Rückfall, Slug für ctx()
		$this->custom = '';
		if ( '' !== CustomTemplates::requested( (string) ( $a['template'] ?? '' ) ) && CustomTemplates::supports( $tag ) ) {
			$pick          = CustomTemplates::pick( $tag, (string) $a['template'] );
			$a['template'] = $pick['template'];
			$this->custom  = $pick['slug'];
			$notice       .= '' !== $pick['note'] ? $this->editor_note( $pick['note'] ) : '';
		}
		// Regeln je Box (#123): berücksichtigte Shops, bevorzugter Partner, Länder des Umschalters
		$this->countries = (string) ( $a['countries'] ?? '' );
		$this->repository->set_offer_rule( GeoRules::from_atts( $a ) );
		try {
			$html = $this->render_tag( $tag, $a, $scope );
		} finally {
			$this->repository->set_offer_rule( null );
			$this->countries = '';
		}
		return '' !== $notice ? $notice . $html : $html;
	}

	/**
	 * Eigene Amazon-Tracking-ID der Ausgabe bestimmen (TrackingId::resolve(): Attribut vor Beitrag) und für ctx()
	 * merken. Liefert den Hinweis für Redakteure zu ungültigen Werten – zum Beitragsfeld nur einmal je Seitenaufruf.
	 *
	 * @param array $a Attribute.
	 */
	private function tracking_for( string $tag, array $a, int $post_id ): string {
		$this->tracking = '';
		if ( ! array_key_exists( 'tracking', self::defaults( $tag ) ) ) {
			return ''; // Darstellung ohne Affiliate-Links (Preisverlauf, Details, Preisalarm, Rechner)
		}
		$resolved       = TrackingId::resolve( (string) ( $a['tracking'] ?? '' ), TrackingId::for_post( $post_id ) );
		$this->tracking = $resolved['tag'];
		$notice         = '';
		foreach ( $resolved['invalid'] as $source => $value ) {
			if ( 'post' === $source ) {
				if ( isset( $this->tracking_noted[ $post_id ] ) ) {
					continue;
				}
				$this->tracking_noted[ $post_id ] = true;
			}
			$notice .= $this->editor_note( TrackingId::notice( $source, $value ) );
		}
		return $notice;
	}

	/**
	 * Darstellung ausgeben (nach der Vorbereitung in render()).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	private function render_tag( string $tag, array $a, array $scope ): string {
		// Textlink und Einzelfeld: ein Link bzw. Wert im Fließtext – auch im Feed passend, deshalb vor der Feed-Fassung.
		if ( $this->inline ) {
			return I18n::with_locale(
				$scope['wp_locale'],
				fn(): string => $this->box( Boxes\InlineBox::class )->render( $tag, $a, $scope )
			);
		}

		// Im RSS-Feed der Beiträge (und damit in Newslettern aus dem Feed): schlichte, mailtaugliche Fassung
		if ( function_exists( 'is_feed' ) && is_feed() ) {
			return $this->render_feed( $tag, $a, $scope );
		}

		// Amazon-Richtlinie 6(y): keine Preisverfolgung, keine Preisalarme, keine Deal-Listen (Policy.php).
		// [affilinode_tariffs] bleibt erlaubt: Tarife sind keine Amazon-Preise, die Shop-Angebote zeigt sie wie [affilinode_offers].
		if ( in_array( $tag, array( 'affilinode_price_history', 'affilinode_price_alert', 'affilinode_deals' ), true ) && Policy::amazon_restricted() ) {
			return Policy::editor_notice();
		}

		// Tarif-Fähigkeit high_ticket (GET /v1/me → planFeatures): Gerät + Tarife und Vergleichsrechner. Die API sperrt
		// die Tarifbox ohnehin (402) – so sieht die Redaktion den Grund statt einer leeren Stelle.
		if ( in_array( $tag, array( 'affilinode_tariffs', 'affilinode_calculator' ), true ) && ! Policy::plan_allows( 'high_ticket' ) ) {
			return Policy::plan_notice( 'high_ticket' );
		}
		// Passend zum Inhalt: Tarif-Fähigkeit contextual_ads (die API antwortet sonst mit 402)
		if ( 'affilinode_context' === $tag && ! Policy::plan_allows( 'contextual_ads' ) ) {
			return Policy::plan_notice( 'contextual_ads' );
		}
		// Werbebanner (#170): Tarif-Fähigkeit banners (die API antwortet sonst mit 402)
		if ( 'affilinode_banner' === $tag && ! Policy::plan_allows( 'banners' ) ) {
			return Policy::plan_notice( 'banners' );
		}
		// „Shop my Look“ (#172): Tarif-Fähigkeit bio_pages wie im Dashboard (die API antwortet sonst mit 402)
		if ( 'affilinode_look' === $tag && ! Policy::plan_allows( 'bio_pages' ) ) {
			return Policy::plan_notice( 'bio_pages' );
		}

		return I18n::with_locale(
			$scope['wp_locale'],
			function () use ( $tag, $a, $scope ): string {
				if ( 'affilinode_calculator' === $tag ) {
					$html = Calculators::render( (string) $a['key'], (string) $a['consent'], I18n::texts( $scope ), $this->renderer() );
				} else {
					$html = $this->box( self::BOXES[ $tag ] ?? Boxes\ProductBox::class )->render( $a, $scope );
				}
				// In der Sprache der Box, deshalb hier innerhalb von with_locale()
				return self::$powered_by_off ? $html : self::with_powered_by( $html, Policy::powered_by() );
			}
		);
	}

	/**
	 * Link „Made with affilinode“ unter einer Darstellung (#168): ob, entscheidet Policy::powered_by() – in der
	 * Forgejo-Version der Server (kostenloser Tarif immer, bezahlte nach der Einstellung der Site im Dashboard, Standard
	 * aus), in der WordPress.org-Version nur das Opt-in des Betreibers (auch im kostenlosen Tarif). Nur hinter einer
	 * echten Box (Wrapper `.acp acp--…`), nicht hinter reinen Hinweisen für Redakteure und nicht hinter Buttons im
	 * Fließtext (`.acp--inline` – ein Block sprengte den Absatz); Farbschema wie die Box. Reine Funktion (testbar).
	 */
	public static function with_powered_by( string $html, bool $on ): string {
		if ( ! $on || ! preg_match( '/class="acp acp--(light|dark|auto)((?: [^"]*)?)"/', $html, $m ) || str_contains( $m[2], 'acp--inline' ) ) {
			return $html;
		}
		return $html . self::powered_by_html( $m[1] );
	}

	/** Die Zeile selbst: klein, rechts, eine Zeile, öffnet in neuem Tab (Hinweis für Screenreader). */
	public static function powered_by_html( string $scheme ): string {
		return '<div class="acp acp--' . esc_attr( $scheme ) . ' acp-powered"><a href="' . esc_url( self::POWERED_BY_URL ) . '" target="_blank" rel="nofollow noopener">'
			. esc_html__( 'Made with affilinode', 'affilinode' )
			. '<span class="acp-sr"> ' . esc_html__( '(opens in a new tab)', 'affilinode' ) . '</span></a></div>';
	}

	/**
	 * Boxen im RSS-Feed: Feed-Leser und Newsletter-Werkzeuge kennen weder unser CSS
	 * noch JavaScript – bisher kam dort Rohtext oder nichts an. Stattdessen je Produkt Bild, Titel, Preis und Link,
	 * nur mit Inline-Styles, als Anzeige gekennzeichnet. Rechner, Vergleichswähler, Preisalarm und Preisverlauf
	 * brauchen die Seite – dafür ein Link zum Beitrag.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	private function render_feed( string $tag, array $a, array $scope ): string {
		if ( in_array( $tag, array( 'affilinode_details', 'affilinode_glance', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals' ), true ) ) {
			return ''; // Beschreibung, Datenblatt und Kernwerte ergänzen eine Box – im Feed steht die Box selbst.
		}
		if ( 'affilinode_banner' === $tag ) {
			return ''; // Werbebanner (#170) gehören auf die Seite (Kennzeichnung, Statistik, Einwilligung) – nicht in Newsletter.
		}
		// Gutscheine (#115): Codes und Laufzeiten gehören auf die Seite (aktuell, mit Bedingungen) – im Feed nur der Link;
		// ebenso die Packungsgrößen (#121, Stückpreise mehrerer Angebote)
		// „A vs B“ (#132): Urteile, Tabelle und FAQ gehören auf die Seite – im Feed nur der Link
		// „Shop my Look“ (#172): Bilder mit Punkten und Preise gehören auf die Seite – im Feed nur der Link
		if ( in_array( $tag, array( 'affilinode_calculator', 'affilinode_compare_picker', 'affilinode_price_alert', 'affilinode_stock_alert', 'affilinode_price_history', 'affilinode_search', 'affilinode_advisor', 'affilinode_compat', 'affilinode_top', 'affilinode_scatter', 'affilinode_energy', 'affilinode_coupons', 'affilinode_packs', 'affilinode_versus', 'affilinode_look', 'affilinode_packing', 'affilinode_trip_plan' ), true ) ) {
			$link = $this->post_id > 0 ? (string) get_permalink( $this->post_id ) : '';
			return '' === $link ? '' : '<p><a href="' . esc_url( $link ) . '">' . esc_html__( 'View in the post', 'affilinode' ) . '</a></p>';
		}
		if ( 'affilinode_deals' === $tag ) {
			$types  = array_values( array_filter( array_map( static fn( $t ) => preg_replace( '/[^a-z0-9_]/', '', strtolower( trim( $t ) ) ), explode( ',', (string) $a['type'] ) ) ) );
			$limit   = max( 1, min( 24, (int) $a['limit'] ) );
			$arrange = self::arrangement( $a );
			$result  = $this->repository->deals( $types, max( 3, min( 80, (int) $a['min'] ) ), self::fetch_limit( $limit, 24, $arrange ), $scope['locale'], $scope['country'], '', self::deal_filter( $a ), self::deal_best( $a ), self::deal_min_offers( $a ) );
			$entries = array();
			foreach ( (array) ( $result['data']['items'] ?? array() ) as $entry ) {
				if ( is_array( $entry['product'] ?? null ) ) {
					$entries[] = array( 'item' => $this->presenter( $a )->item( $entry['product'] ) );
				}
			}
			$items = array_column( self::arrange( $entries, $arrange, $limit ), 'item' );
		} else {
			$items = PostCheck::items_of_placements( array( array( $tag, $a ) ), $this->post_id );
		}
		// Eigene Amazon-Tracking-ID auch im Feed (Newsletter), die übrigen Zuordnungen bleiben der Seite vorbehalten
		foreach ( $items as $i => $item ) {
			if ( '' !== $this->tracking && is_array( $item['best'] ?? null ) ) {
				$items[ $i ]['best']['url'] = View::amazon_tag( (string) ( $item['best']['url'] ?? '' ), $this->tracking );
			}
		}
		return self::feed_html( $items, I18n::texts( $scope ) );
	}

	/**
	 * HTML der Feed-Fassung. Reine Funktion (testbar).
	 *
	 * @param array<int, array> $items Presenter-Items.
	 * @param array             $texts I18n::texts().
	 */
	public static function feed_html( array $items, array $texts ): string {
		$out  = '';
		$seen = array();
		foreach ( $items as $item ) {
			$best = is_array( $item['best'] ?? null ) ? $item['best'] : null;
			$id   = (string) ( $item['product']['id'] ?? '' );
			if ( ! $best || '' === (string) ( $best['url'] ?? '' ) || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$title       = (string) ( $item['product']['title'] ?? '' );
			$image       = '';
			foreach ( (array) ( $item['product']['images'] ?? array() ) as $img ) {
				if ( is_array( $img ) && ! empty( $img['url'] ) ) {
					$image = (string) $img['url'];
					break;
				}
			}
			$url  = esc_url( (string) $best['url'] );
			$out .= '<div style="border:1px solid #e3e6eb;border-radius:8px;padding:12px;margin:12px 0">';
			if ( '' !== $image ) {
				$out .= '<a href="' . $url . '" rel="sponsored nofollow"><img src="' . esc_url( $image ) . '" alt="' . esc_attr( $title ) . '" width="120" style="max-width:120px;height:auto;float:right;margin:0 0 8px 12px"></a>';
			}
			$out .= '<p style="margin:0 0 4px"><strong><a href="' . $url . '" rel="sponsored nofollow">' . esc_html( $title ) . '</a></strong></p>';
			$price = (string) ( $best['price']['formatted'] ?? '' );
			$shop  = (string) ( $best['shop']['name'] ?? '' );
			if ( '' !== $price ) {
				$out .= '<p style="margin:0 0 4px">' . esc_html( $price . ( '' !== $shop ? ' · ' . $shop : '' ) ) . '</p>';
			}
			$out .= '<p style="margin:0;font-size:12px;color:#5b6271">' . esc_html( (string) ( $texts['ad_label'] ?? __( 'Ad', 'affilinode' ) ) ) . '</p>';
			$out .= '<div style="clear:both"></div></div>';
		}
		return $out;
	}

	/**
	 * Datenanfragen eines Shortcodes (für den Batch-Prefetch).
	 *
	 * @param array $atts Rohe Attribute.
	 * @return array{scope: array, ids: string[], list: ?array, compare: ?array, history: ?array, tariffs: ?array}
	 */
	public static function data_requests( string $tag, array $atts, int $post_id ): array {
		$a     = array_intersect_key( $atts, self::defaults( $tag ) ) + self::defaults( $tag );
		$scope = I18n::scope( $post_id ?: null, (string) $a['locale'], (string) $a['country'] );
		$out   = array(
			'scope'   => $scope,
			'ids'     => array(),
			'list'    => null,
			'compare' => null,
			'history' => null,
			'tariffs' => null,
		);
		if ( 'affilinode_tariffs' === $tag ) {
			// Ein gecachter Aufruf liefert Gerät und Tarife – das Gerät nicht zusätzlich über /v1/products laden.
			$out['tariffs'] = array( self::ids_from( $a, 'id' )[0] ?? '', self::tariff_limit( $a ), self::tariff_sort( $a ), self::tariff_provider( $a ), self::tariff_network( $a ) );
			return $out;
		}
		if ( 'affilinode_deals' === $tag || 'affilinode_amazon_list' === $tag ) {
			return $out; // Deals und Amazon-Listen laden Boxes\DealsBox bzw. Boxes\AmazonListBox selbst (ein gecachter Aufruf).
		}
		if ( 'affilinode_spare_parts' === $tag || 'affilinode_accessories' === $tag || 'affilinode_alternatives' === $tag || 'affilinode_complements' === $tag || 'affilinode_glance' === $tag || in_array( $tag, array( 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals', 'affilinode_packing', 'affilinode_trip_plan' ), true ) ) {
			return $out; // Zuordnung und Teile, Alternativen bzw. Kernwerte laden die Darstellungen selbst (gecachte Aufrufe).
		}
		if ( 'affilinode_top' === $tag ) {
			return $out; // Rangfolge und Produkte lädt Boxes\RankingBox selbst (gecachte Rangfolge, dann die Produkte).
		}
		if ( 'affilinode_scatter' === $tag ) {
			return $out; // Punkte und Produkte lädt Boxes\ScatterBox selbst (gecachte Punkte, dann die Produkte).
		}
		if ( 'affilinode_coupons' === $tag ) {
			return $out; // Gutscheine lädt Boxes\CouponsBox selbst (ein gecachter Aufruf, keine Produkte).
		}
		if ( 'affilinode_banner' === $tag ) {
			return $out; // Werbebanner (#170) lädt Boxes\BannerBox selbst – id ist eine Banner-ID, keine Produktkennung.
		}
		if ( 'affilinode_look' === $tag ) {
			return $out; // „Shop my Look“ (#172) lädt Boxes\LookBox selbst – id ist der Code des Looks.
		}
		if ( 'affilinode_versus' === $tag ) {
			return $out; // „A vs B“ (#132): Produkte und Urteile lädt Boxes\VersusBox in einem gecachten Aufruf.
		}
		if ( 'affilinode_energy' === $tag ) {
			// Folgekosten (#112): Hauptprodukt und Vergleichsprodukt in einem Aufruf
			$out['ids'] = array_values( array_unique( array_merge( array_slice( self::ids_from( $a, 'id' ), 0, 1 ), array_slice( self::ids( (string) $a['compare'] ), 0, 1 ) ) ) );
			return $out;
		}
		if ( 'affilinode_price_history' === $tag ) {
			$out['history'] = array( self::ids_from( $a, 'id' )[0] ?? '', self::history_days( $a ) );
		} elseif ( 'affilinode_list' === $tag ) {
			$out['list'] = array( self::list_id( (string) $a['id'] ), self::list_fetch_limit( $a ), 'off' !== self::replace_mode( $a ) );
		} elseif ( 'affilinode_compare' === $tag ) {
			if ( '' !== self::table_id( (string) $a['table'] ) ) {
				return $out; // Gespeicherte Tabelle: lädt Boxes\CompareBox selbst (ein gecachter Aufruf).
			}
			$out['compare'] = array( self::ids_from( $a, 'ids' ), 'off' !== self::replace_mode( $a ) );
		} else {
			$ids        = self::ids_from( $a, isset( self::defaults( $tag )['ids'] ) ? 'ids' : 'id' );
			$out['ids'] = 'affilinode_products' === $tag ? $ids : array_slice( $ids, 0, 1 );
		}
		return $out;
	}

	// ─── Darstellungen: je Box-Art eine Klasse in Boxes/ (BOXES), hier nur Gemeinsames ────

	/**
	 * Testbewertung eines Anzeige-Modells (Rating::model()): die des Beitrags, wenn sie für das Produkt gilt, sonst
	 * die aus dem Dashboard. Ohne eingetragenes Produkt gilt die des Beitrags nur in Einzeldarstellungen ($single) –
	 * in einem Raster stünde sonst dieselbe Note an jedem Produkt. Ein Ersatzprodukt bekommt nie die Note des Beitrags.
	 *
	 * @param array    $item Anzeige-Modell (Presenter::item()).
	 * @param string[] $ids  Kennungen aus dem Shortcode.
	 * @return array<string, mixed>|null
	 */
	public function review_for( array $item, array $ids, bool $single ): ?array {
		$override = empty( $item['replaced'] ) ? Rating::for_post( $this->post_id ) : null;
		if ( $override && ( ( ! $single && '' === $override['product'] ) || ! Rating::applies( $override, $ids, $item['product'] ) ) ) {
			$override = null;
		}
		return Rating::model( $item['product'], $override );
	}

	/** Schalter-Attribut an (1, true, yes, ja)? */
	public static function flag( string $raw ): bool {
		return in_array( strtolower( trim( $raw ) ), array( '1', 'true', 'yes', 'ja' ), true );
	}

	// ─── Sortieren, Filtern, Ausblenden (#69) ────────────────────────────────────

	/**
	 * Sortierung und Filter mehrerer Produkte aus den Attributen (reine Funktion, testbar).
	 *
	 * Preissignale – Sortierung nach Ersparnis und min_discount – entfallen, wenn die Amazon-Richtlinie sie auf der
	 * Website verbietet ($restricted = Policy::amazon_restricted(), wie Deals und Preissignale); `ignored` nennt dann
	 * die verworfenen Attribute für den Hinweis an Redakteure. `active` = die Auswahl hängt von mehr Produkten ab als
	 * gezeigt werden (dann wird mehr geladen, siehe fetch_limit()).
	 *
	 * @param array  $a          Attribute.
	 * @param string $key        Name des Sortier-Attributs (sort, bei [affilinode_amazon_list] order).
	 * @param bool   $restricted Amazon verbietet Preissignale.
	 * @return array{sort: string, only_available: bool, min_discount: int, brands: string[], ignored: string[], active: bool}
	 */
	public static function arrangement( array $a, string $key = 'sort', bool $restricted = false ): array {
		$sort     = strtolower( trim( (string) ( $a[ $key ] ?? '' ) ) );
		$sort     = in_array( $sort, self::SORTS, true ) && 'position' !== $sort ? $sort : '';
		$discount = max( 0, min( 95, (int) ( $a['min_discount'] ?? 0 ) ) );
		$ignored  = array();
		if ( $restricted && 'discount' === $sort ) {
			$ignored[] = $key . '="discount"';
			$sort      = '';
		}
		if ( $restricted && $discount > 0 ) {
			$ignored[] = 'min_discount';
			$discount  = 0;
		}
		$brands = array_values( array_unique( array_filter( array_map( array( self::class, 'fold' ), explode( ',', (string) ( $a['brand'] ?? '' ) ) ) ) ) );
		$only   = self::flag( (string) ( $a['only_available'] ?? '' ) );
		return array(
			'sort'           => $sort,
			'only_available' => $only,
			'min_discount'   => $discount,
			'brands'         => $brands,
			'ignored'        => $ignored,
			'active'         => '' !== $sort || $only || $discount > 0 || (bool) $brands,
		);
	}

	/**
	 * Merkmalsfilter der Deal-Box (filter="matter=native;matter_version=1.3,1.4"): nur die erlaubten Zeichen
	 * (Buchstaben, Ziffern, Leerzeichen, _ . + / ( ) - sowie , ; =), höchstens 400 Zeichen. Ob Merkmal und Werte
	 * existieren, prüft der Server; bei einem Fehler zeigt die Box nichts.
	 *
	 * @param array $a Attribute.
	 */
	public static function deal_filter( array $a ): string {
		$raw = is_string( $a['filter'] ?? null ) ? $a['filter'] : '';
		$raw = (string) preg_replace( '/[^\p{L}\p{N}_ .+\/()\-,;=]/u', '', $raw );
		return preg_match( '/^.{0,400}/us', trim( $raw ), $cut ) ? $cut[0] : '';
	}

	/**
	 * Deal-Box best="90": nur Deals, deren Preis in den letzten N Tagen (7–365) der niedrigste war; 0 = aus.
	 *
	 * @param array $a Attribute.
	 */
	public static function deal_best( array $a ): int {
		$days = is_numeric( $a['best'] ?? null ) ? (int) $a['best'] : 0;
		return $days > 0 ? max( 7, min( 365, $days ) ) : 0;
	}

	/**
	 * Deal-Box min_offers="2": Mindestzahl Shops mit aktuellem Preis (1–10); 0 = aus.
	 *
	 * @param array $a Attribute.
	 */
	public static function deal_min_offers( array $a ): int {
		$n = is_numeric( $a['min_offers'] ?? null ) ? (int) $a['min_offers'] : 0;
		return $n > 0 ? max( 1, min( 10, $n ) ) : 0;
	}

	/**
	 * Hinweis je Deal aus den Angaben der API (deal.lowestDays, deal.belowAverage); null, wenn die Datenlage keinen trägt.
	 *
	 * @param array $deal Eintrag `deal` der Antwort von /v1/deals.
	 */
	public static function deal_note( array $deal ): ?string {
		$days = (int) ( $deal['lowestDays'] ?? 0 );
		if ( $days > 0 ) {
			/* translators: %d: number of days, e.g. 90 */
			return sprintf( __( 'Lowest price in the last %d days', 'affilinode' ), $days );
		}
		$formatted = is_array( $deal['belowAverage'] ?? null ) && is_array( $deal['belowAverage']['amount'] ?? null ) ? (string) ( $deal['belowAverage']['amount']['formatted'] ?? '' ) : '';
		if ( '' !== $formatted ) {
			/* translators: %s: amount with currency, e.g. 12,50 € */
			return sprintf( __( '%s below the average of other shops', 'affilinode' ), $formatted );
		}
		return null;
	}

	/**
	 * Wie viele Einträge laden: ohne Sortieren/Filtern die gewünschte Anzahl, sonst so viele wie die Quelle hergibt –
	 * „die 5 günstigsten“ einer Liste stehen nicht unbedingt unter ihren ersten 5.
	 *
	 * @param array $arrangement arrangement().
	 */
	public static function fetch_limit( int $limit, int $max, array $arrangement ): int {
		return ! empty( $arrangement['active'] ) ? $max : $limit;
	}

	/**
	 * Einträge filtern, sortieren und kürzen (reine Funktion, testbar). Ohne Sortierung bleibt die Reihenfolge der
	 * Quelle samt Platznummern (gefilterte Plätze fehlen dann); mit Sortierung zählen die Plätze neu.
	 *
	 * Preise zählen nur, wenn sie gezeigt würden: Bestpreis eines Shops, nicht veraltet. eBay-Angebote aus der
	 * Browse API stehen im eigenen Block (Presenter::ebay_offers()) und zählen weder für den Preis noch für die
	 * Ersparnis. Produkte ohne Wert (kein aktueller Preis, keine Bewertung) stehen hinten, untereinander wie bisher.
	 *
	 * @param array<int, array> $entries     Einträge (item, position, badge, note).
	 * @param array             $arrangement arrangement().
	 * @param int               $limit       Höchstzahl, 0 = alle.
	 * @return array<int, array>
	 */
	public static function arrange( array $entries, array $arrangement, int $limit = 0 ): array {
		$sort  = (string) ( $arrangement['sort'] ?? '' );
		$min   = (int) ( $arrangement['min_discount'] ?? 0 );
		$brand = (array) ( $arrangement['brands'] ?? array() );
		$keyed = array();
		foreach ( array_values( $entries ) as $index => $entry ) {
			$item = (array) ( $entry['item'] ?? array() );
			if ( ! empty( $arrangement['only_available'] ) && ! self::available( $item ) ) {
				continue;
			}
			if ( $min > 0 && (int) self::sort_value( $item, 'discount' ) < $min ) {
				continue;
			}
			if ( $brand && ! in_array( self::fold( (string) ( $item['product']['brand'] ?? '' ) ), $brand, true ) ) {
				continue;
			}
			$keyed[] = array( '' !== $sort ? self::sort_value( $item, $sort ) : null, $index, $entry );
		}
		if ( '' !== $sort ) {
			$desc = in_array( $sort, array( '-price', 'rating', 'discount' ), true );
			usort(
				$keyed,
				static function ( array $x, array $y ) use ( $sort, $desc ): int {
					if ( null === $x[0] || null === $y[0] ) {
						return array( null === $x[0], $x[1] ) <=> array( null === $y[0], $y[1] );
					}
					$cmp = 'title' === $sort ? self::compare_titles( (string) $x[0], (string) $y[0] ) : $x[0] <=> $y[0];
					$cmp = $desc ? -$cmp : $cmp;
					return 0 !== $cmp ? $cmp : $x[1] <=> $y[1];
				}
			);
		}
		$out = array();
		foreach ( $keyed as $row ) {
			$entry = $row[2];
			if ( '' !== $sort && array_key_exists( 'position', $entry ) ) {
				$entry['position'] = count( $out ) + 1;
			}
			$out[] = $entry;
		}
		return $limit > 0 ? array_slice( $out, 0, $limit ) : $out;
	}

	/**
	 * Sortierwert eines Anzeige-Modells; null = keiner (steht hinten).
	 *
	 * @param array $item Presenter::item().
	 * @return float|int|string|null
	 */
	private static function sort_value( array $item, string $sort ) {
		$best  = is_array( $item['best'] ?? null ) && empty( $item['best']['_stale'] ) ? $item['best'] : null;
		$value = null;
		switch ( $sort ) {
			case 'price':
			case '-price':
				$amount = $best ? (float) ( $best['price']['amount'] ?? 0 ) : 0.0;
				$value  = $amount > 0 ? $amount : null;
				break;
			case 'discount':
				$value = $best && ! empty( $best['_savings'] ) ? (int) $best['_savings'] : null;
				break;
			case 'rating':
				$rating = $item['product']['rating']['value'] ?? null;
				$value  = is_numeric( $rating ) ? (float) $rating : null;
				break;
			case 'title':
				$title = trim( (string) ( $item['product']['title'] ?? '' ) );
				$value = '' !== $title ? $title : null;
				break;
		}
		return $value;
	}

	/** Titel alphabetisch, Umlaute wie ihr Grundbuchstabe (intl, sonst natürliche Sortierung ohne Groß/klein). */
	private static function compare_titles( string $a, string $b ): int {
		static $collator = null;
		if ( null === $collator && class_exists( '\Collator' ) ) {
			$collator = new \Collator( 'root' );
		}
		return $collator ? (int) $collator->compare( $a, $b ) : strnatcasecmp( $a, $b );
	}

	/** Markenname zum Vergleichen: ohne Leerraum am Rand, klein geschrieben. */
	private static function fold( string $raw ): string {
		$raw = trim( $raw );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw, 'UTF-8' ) : strtolower( $raw );
	}

	/**
	 * Ist das Produkt bei einem Shop kaufbar (nach Ersatz, Presenter::item())? Mit $ebay zählen auch eBay-Angebote
	 * aus dem eigenen Block – für Darstellungen, die ihn zeigen (Produktbox, Button mit shop="ebay").
	 *
	 * @param array $item Presenter::item().
	 */
	public static function available( array $item, bool $ebay = false ): bool {
		return ! empty( $item['purchasable'] ) || ( $ebay && ! empty( $item['ebay'] ) );
	}

	/**
	 * Nicht verfügbare Einzeldarstellung ausblenden? Attribut hide_unavailable vor der Einstellung „Nicht verfügbare
	 * Einzelboxen ausblenden“; die Einstellung gilt nur für Box und Button – Textlink und Einzelfeld stehen im
	 * Fließtext, wo eine Lücke den Satz zerrisse, sie blenden nur mit hide_unavailable="1" aus.
	 *
	 * @param array $a Attribute.
	 */
	public static function hide_unavailable( string $tag, array $a, bool $setting ): bool {
		if ( ! in_array( $tag, self::HIDEABLE, true ) ) {
			return false;
		}
		$raw = strtolower( trim( (string) ( $a['hide_unavailable'] ?? '' ) ) );
		if ( '' === $raw ) {
			return $setting && ! in_array( $tag, self::INLINE, true );
		}
		return self::flag( $raw );
	}

	/**
	 * Ausgeblendete Einzeldarstellung: Besucher sehen nichts, Redakteure einen Hinweis.
	 *
	 * @param array $item Presenter::item().
	 */
	public function hidden_note( array $item ): string {
		return $this->editor_note(
			/* translators: %s: product title */
			sprintf( __( 'affilinode: “%s” is currently not available and there is no available replacement – visitors do not see this box (hide_unavailable).', 'affilinode' ), (string) ( $item['original']['title'] ?? $item['product']['title'] ?? '' ) )
		);
	}

	/**
	 * Hinweis an Redakteure: Preissignale ignoriert (Amazon-Richtlinie 6(y)).
	 *
	 * @param string[] $ignored Verworfene Attribute (arrangement()).
	 */
	public function ignored_note( array $ignored ): string {
		if ( ! $ignored ) {
			return '';
		}
		return $this->editor_note(
			/* translators: %s: attributes, e.g. min_discount */
			sprintf( __( 'affilinode: %s is ignored – sorting and filtering by discount count as price signals, which the Amazon Associates Program does not allow on websites with Amazon links (policy 6(y)).', 'affilinode' ), implode( ', ', $ignored ) )
		);
	}

	/**
	 * Gewünschte Abschnitte von [affilinode_details] in fester Reihenfolge; unbekannte fallen weg, leer = alle.
	 *
	 * @return string[]
	 */
	public static function details_show( string $raw ): array {
		$wanted = array_map( static fn( $part ) => strtolower( trim( $part ) ), explode( ',', $raw ) );
		$show   = array_values( array_intersect( self::DETAILS, $wanted ) );
		return $show ? $show : self::DETAILS;
	}

	/** Stichwort einer Amazon-Liste: ohne Tags, Leerraum zusammengefasst, 2–100 Zeichen; sonst ''. */
	public static function amazon_keyword( string $raw ): string {
		$keyword = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw ) ) );
		$length  = function_exists( 'mb_strlen' ) ? mb_strlen( $keyword ) : strlen( $keyword );
		return $length >= 2 && $length <= 100 ? $keyword : '';
	}

	/** ID einer gespeicherten Vergleichstabelle (UUID, klein geschrieben) oder ''. */
	public static function table_id( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $raw ) ? $raw : '';
	}

	/**
	 * Zeilen einer Ad-hoc-Vergleichstabelle aus dem Attribut rows: Standardzeilen (COMPARE_ROWS, „proscons“ = Pro und
	 * Contra) und Datenblattfelder als field:<Feldschlüssel> – ein bekannter Feldschlüssel geht auch ohne „field:“.
	 * Reihenfolge wie angegeben, Doppeltes und Ungültiges fällt weg.
	 *
	 * @return array<int, array{0: string, 1: string}> Je Zeile array( standard|field, Schlüssel ).
	 */
	public static function compare_rows( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', strtolower( $raw ), -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
			$tokens = 'proscons' === $token || 'pros_cons' === $token ? array( 'pros', 'cons' ) : array( $token );
			foreach ( $tokens as $one ) {
				if ( str_starts_with( $one, 'field:' ) ) {
					$row = array( 'field', substr( $one, 6 ) );
				} else {
					$row = array( in_array( $one, self::COMPARE_ROWS, true ) ? 'standard' : 'field', $one );
				}
				if ( preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $row[1] ) ) {
					$out[ $row[0] . ':' . $row[1] ] = $row;
				}
			}
		}
		return array_slice( array_values( $out ), 0, self::COMPARE_TABLE['rows'] );
	}

	/**
	 * Spalte des hervorgehobenen Produkts: Position (1, 2, …) oder Kennung wie in ids (zentrale ID, asin:…), auch die
	 * des ersetzten Originals. -1 = keine.
	 *
	 * @param array<int, array> $columns  Anzeige-Modelle der Spalten.
	 * @param array|null        $response Antwort mit `resolved` (Kennung → zentrale ID), falls vorhanden.
	 */
	public static function highlight_column( string $raw, array $columns, ?array $response ): int {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return -1;
		}
		if ( preg_match( '/^\d{1,2}$/', $raw ) ) {
			$index = (int) $raw - 1;
			return isset( $columns[ $index ] ) ? $index : -1;
		}
		$wanted = array_filter( array( $raw, strtolower( $raw ), (string) ( $response['resolved'][ $raw ] ?? '' ) ) );
		foreach ( array_values( $columns ) as $index => $column ) {
			$ids = array( (string) ( $column['product']['id'] ?? '' ), (string) ( $column['original']['id'] ?? '' ) );
			if ( array_intersect( $wanted, array_filter( $ids ) ) ) {
				return $index;
			}
		}
		return -1;
	}

	/** Badge des hervorgehobenen Produkts: reiner Text, höchstens COMPARE_TABLE['badge'] Zeichen. */
	public static function compare_badge( string $raw ): string {
		$text = trim( sanitize_text_field( $raw ) );
		// Zeichen statt Bytes zählen – ohne mbstring
		return preg_match( '/^.{0,' . self::COMPARE_TABLE['badge'] . '}/us', $text, $m ) ? trim( $m[0] ) : '';
	}

	/**
	 * Einzelnes Feld eines Produkts für die Kompatibilität mit AAWP ([amazon fields|link]) und AffiliateTheme
	 * ([price]) – dieselbe Ausgabe wie [affilinode_link] (Feld link) bzw. [affilinode_field] (alle anderen).
	 *
	 * @param array $a Zusätzliche Attribute (locale, country; image = Bildnummer ab 1 für image/thumb).
	 */
	public function inline( string $id, string $field, string $text = '', array $a = array() ): string {
		$tag  = 'link' === $field ? 'affilinode_link' : 'affilinode_field';
		$atts = array(
			'id'   => $id,
			'text' => $text,
		) + ( 'link' === $field ? array() : array( 'field' => $field ) ) + array_intersect_key( $a, self::defaults( $tag ) );
		Assets::enqueue( $tag, $atts, 'server' );
		return $this->render( $tag, $atts, function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0 );
	}

	/**
	 * Darstellungskontext für Links außerhalb eines Shortcodes – die automatische Verlinkung (Autolink.php) setzt
	 * damit dieselben Link-Attribute wie der Textlink (rel, Ziel, Tracking, Klickstatistik, Awin clickref4 bzw.
	 * eBay „~b…“ mit der Box-Art).
	 *
	 * @param array  $scope    I18n::scope().
	 * @param string $template Box-Art, z. B. „autolink“.
	 * @param string $tracking Eigene Amazon-Tracking-ID (TrackingId::resolve()), '' = die der Website.
	 */
	public function link_context( array $scope, string $template, int $post_id, string $tracking = '' ): array {
		$this->post_id  = max( 0, $post_id );
		$this->kind     = View::box_kind( $template );
		$this->tracking = $tracking;
		return $this->ctx( $scope, $template );
	}

	/** Anzeige-Modell wie in den Boxen (Ersatzprodukt, Preisalter, Titel) – für die automatische Verlinkung. */
	public function present( array $product ): array {
		return $this->presenter()->item( $product );
	}

	/**
	 * HTML von Textlink und Einzelfeld (reine Funktion, testbar). '' = nichts anzuzeigen.
	 *
	 * @param array      $item  Presenter-Item.
	 * @param array|null $offer Gewähltes Angebot (null = nicht kaufbar).
	 * @param string     $field Feld (FIELDS ohne asin und button – die erledigt Boxes\InlineBox::render()).
	 * @param array      $opt   text (eigener Titel), price (Preis im Linktext), image (Bildnummer ab 0), attrs
	 *                          (View::link_attrs), url (View::offer_url), hint (Affiliate-Hinweis ohne HTML),
	 *                          note (Preisangabe mit Stand), scheme (Farbschema für Sterne und Verfügbarkeit),
	 *                          preview (data-Attribute der Mini-Karte, LinkPreview::attrs(), nur am Textlink).
	 */
	public static function inline_html( array $item, ?array $offer, string $field, array $opt = array() ): string {
		$opt   += array(
			'text'   => '',
			'price'  => false,
			'image'  => 0,
			'attrs'  => '',
			'url'    => '',
			'hint'   => '',
			'note'    => '',
			'scheme'  => 'light',
			'preview' => array(),
		);
		$title  = '' !== trim( (string) $opt['text'] ) ? trim( (string) $opt['text'] ) : (string) ( $item['product']['title'] ?? '' );
		$hint   = (string) $opt['hint'];
		$note   = (string) $opt['note'];
		$fresh  = $offer && empty( $offer['_stale'] ) && '' !== (string) ( $offer['price']['formatted'] ?? '' );
		$price  = $fresh ? (string) $offer['price']['formatted'] : '';
		$ast    = '' !== $hint ? '<span class="acp-ast" aria-hidden="true">*</span>' : '';
		// Sterne und Verfügbarkeit brauchen die Farben der Boxen (Variablen auf .acp) – schlank im Fließtext
		$styled = static fn( string $html ): string => '' === $html ? '' : '<span class="' . esc_attr( 'acp acp--' . $opt['scheme'] . ' acp-field' ) . '">' . $html . '</span>';

		switch ( $field ) {
			case 'title':
				return esc_html( $title );
			case 'price':
				// Veraltete Preise werden nirgends gezeigt (wie in den Boxen); der Preisstand steht im title
				if ( '' === $price ) {
					return '';
				}
				$tip = trim( $note . ( '' !== $hint ? ' ' . $hint : '' ) );
				return '<span class="acp-inline-price"' . ( '' !== $tip ? ' title="' . esc_attr( $tip ) . '"' : '' ) . '>' . esc_html( $price ) . $ast . '</span>';
			case 'url':
				return $offer ? esc_url( (string) $opt['url'] ) : '';
			case 'link':
				if ( ! $offer || '' === (string) $opt['attrs'] ) {
					return esc_html( $title );
				}
				$with  = ! empty( $opt['price'] ) && '' !== $price;
				/* translators: 1: link text (product title), 2: price */
				$label = $with ? sprintf( __( '%1$s for %2$s', 'affilinode' ), $title, $price ) : $title;
				$tip   = trim( $hint . ( $with && '' !== $note ? ' ' . $note : '' ) );
				return '<a class="acp-textlink" ' . $opt['attrs'] . ( '' !== $tip ? ' title="' . esc_attr( $tip ) . '"' : '' ) . LinkPreview::html( (array) $opt['preview'] ) . '>' . esc_html( $label ) . ( $with ? $ast : '' ) . '</a>';
			case 'shop':
				return $offer ? esc_html( View::shop_name( $offer ) ) : '';
			case 'availability':
				if ( $offer ) {
					return $styled( View::availability( $offer ) );
				}
				$status = (string) ( $item['status_label'] ?? '' );
				return '' !== $status ? $styled( '<span class="acp-avail acp-tone-bad">' . esc_html( $status ) . '</span>' ) : '';
			case 'stars':
				return $styled( View::stars( is_array( $item['product']['rating'] ?? null ) ? $item['product']['rating'] : null ) );
			case 'brand':
				return esc_html( trim( (string) ( $item['product']['brand'] ?? '' ) ) );
			case 'sales_rank':
				// Immer vom Amazon-Angebot (auch wenn ein anderer Shop günstiger ist), höchstens 24 h alt
				$ranked = View::sales_rank_offer( $item );
				return $ranked ? esc_html( View::sales_rank( $ranked, false ) ) : '';
		}
		return self::field_value( array( 'best' => $offer ) + $item, $field, $title, (int) $opt['image'], $offer ? (string) $opt['attrs'] : '' );
	}

	/**
	 * Weitere AAWP-Felder aus dem Anzeige-Modell (reine Funktion, testbar). '' = nichts anzuzeigen.
	 *
	 * @param array  $item        Presenter-Item.
	 * @param string $field       Feldname (siehe AawpMigration::FIELDS).
	 * @param string $title       Titel (ggf. eigener Text).
	 * @param int    $image_index Bildnummer ab 0.
	 * @param string $link_attrs  Attribute des Affiliate-Links (View::link_attrs) für thumb, '' ohne Angebot.
	 */
	public static function field_value( array $item, string $field, string $title, int $image_index = 0, string $link_attrs = '' ): string {
		$product = (array) ( $item['product'] ?? array() );
		$offer   = is_array( $item['best'] ?? null ) && empty( $item['best']['_stale'] ) ? $item['best'] : null;
		$images  = array_values( (array) ( $product['images'] ?? array() ) );
		$image   = (string) ( $images[ $image_index ]['url'] ?? ( $images[0]['url'] ?? '' ) );
		$rating  = is_array( $product['rating'] ?? null ) && is_numeric( $product['rating']['value'] ?? null ) ? $product['rating'] : null;
		switch ( $field ) {
			case 'image':
				return '' !== $image ? esc_url( $image ) : '';
			case 'thumb':
				if ( '' === $image ) {
					return '';
				}
				// AMP (#78): Maße für <amp-img> – die des Bildes, sonst quadratisch in der Größe des Vorschaubilds
				$size = '';
				if ( Amp::is_request() ) {
					$meta = (array) ( $images[ $image_index ] ?? $images[0] ?? array() );
					$w    = (int) ( $meta['width'] ?? 0 );
					$h    = (int) ( $meta['height'] ?? 0 );
					$size = $w > 0 && $h > 0 ? ' width="' . $w . '" height="' . $h . '"' : ' width="160" height="160"';
				}
				$img = '<img class="acp-thumb" src="' . esc_url( $image ) . '" alt="' . esc_attr( $title ) . '"' . $size . ' loading="lazy" decoding="async" style="max-width:160px;height:auto">';
				return '' !== $link_attrs ? '<a ' . $link_attrs . '>' . $img . '</a>' : $img;
			case 'description':
				$points = array_slice( array_filter( array_map( 'strval', (array) ( $product['highlights'] ?? array() ) ) ), 0, 5 );
				if ( ! $points ) {
					return '';
				}
				return '<ul class="acp-highlights">' . implode( '', array_map( static fn( $p ) => '<li>' . esc_html( $p ) . '</li>', $points ) ) . '</ul>';
			case 'rating':
				return $rating ? esc_html( number_format_i18n( (float) $rating['value'], 1 ) ) : '';
			case 'star_rating':
				if ( ! $rating ) {
					return '';
				}
				$value = max( 0.0, min( 5.0, (float) $rating['value'] ) );
				$full  = (int) round( $value );
				/* translators: %s: rating, e.g. 4.5 */
				$label = sprintf( __( '%s out of 5 stars', 'affilinode' ), number_format_i18n( $value, 1 ) );
				return '<span class="acp-stars" role="img" aria-label="' . esc_attr( $label ) . '">' . str_repeat( '★', $full ) . str_repeat( '☆', 5 - $full ) . '</span>';
			case 'reviews':
				return $rating && is_numeric( $rating['count'] ?? null ) ? esc_html( number_format_i18n( (int) $rating['count'] ) ) : '';
			case 'list_price':
				return $offer && is_array( $offer['oldPrice'] ?? null ) ? esc_html( (string) ( $offer['oldPrice']['formatted'] ?? '' ) ) : '';
			case 'amount_saved':
				return $offer && is_array( $offer['savings']['amount'] ?? null ) ? esc_html( (string) ( $offer['savings']['amount']['formatted'] ?? '' ) ) : '';
			case 'percentage_saved':
				return $offer && ! empty( $offer['_savings'] ) ? esc_html( (int) $offer['_savings'] . ' %' ) : '';
			case 'last_update':
				$checked = (int) ( $offer['_checked'] ?? 0 );
				return $checked > 0 ? esc_html( wp_date( (string) get_option( 'date_format', 'd.m.Y' ) . ' ' . (string) get_option( 'time_format', 'H:i' ), $checked ) ) : '';
		}
		return '';
	}

	/** Hinweis nur für Redakteure (Kompatibilitäts-Shortcodes, die affilinode nicht nachbildet). */
	public function note( string $message ): string {
		return $this->editor_note( $message );
	}

	/**
	 * Hinweis für Redakteure zu Prime ([affilinode_field field="prime"], AAWP value="prime"): Die Amazon Creators API
	 * liefert keine Prime-Berechtigung mehr (OffersV2: DeliveryInfo.IsPrimeEligible „Not Available“, #70) – affilinode
	 * zeigt deshalb nie „Prime“ an, statt es zu raten.
	 */
	public static function prime_note(): string {
		return __( 'affilinode: Amazon no longer provides Prime eligibility through its API, so “prime” stays empty for visitors. Please remove the field from the post.', 'affilinode' );
	}

	// ─── Helfer ──────────────────────────────────────────────────────────────────

	/**
	 * Kennungen aus id/ids sowie asin/ean.
	 *
	 * @param array $a Attribute.
	 * @return string[]
	 */
	public static function ids_from( array $a, string $key ): array {
		$ids = self::ids( (string) ( $a[ $key ] ?? '' ) );
		foreach ( array(
			'asin' => 'asin',
			'ean'  => 'gtin',
		) as $attr => $prefix ) {
			foreach ( preg_split( '/[\s,]+/', (string) ( $a[ $attr ] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $value ) {
				$ids = array_merge( $ids, self::ids( $prefix . ':' . $value ) );
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Kennungen aus einem Attributwert: zentrale ID oder asin:/gtin:/mpn:/atkp:.
	 *
	 * @return string[]
	 */
	public static function ids( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $id ) {
			if ( preg_match( '/^atkp:(\d{1,12}:\d{1,12})$/i', $id, $m ) ) {
				$out[] = 'atkp:' . $m[1]; // Multisite: atkp:<Blog-ID>:<Post-ID> (siehe Atkp::identifier()).
			} elseif ( preg_match( '/^(asin|gtin|mpn|atkp):([A-Za-z0-9._\/-]{1,100})$/i', $id, $m ) ) {
				$prefix = strtolower( $m[1] );
				$value  = 'asin' === $prefix ? strtoupper( $m[2] ) : $m[2];
				$out[]  = $prefix . ':' . $value;
			} elseif ( preg_match( '/^[A-Za-z0-9._-]{1,100}$/', $id ) ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function list_id( string $raw ): string {
		$raw = trim( $raw );
		return preg_match( '/^(?:atkp:(?:\d{1,12}:)?)?[A-Za-z0-9._-]{1,100}$/', $raw ) ? $raw : '';
	}

	/**
	 * @param array $a Attribute.
	 */
	public static function list_limit( array $a ): int {
		return max( 0, min( 100, (int) ( $a['limit'] ?? 0 ) ) );
	}

	/**
	 * Abrufgröße einer Liste: limit, beim Sortieren bzw. Filtern die ganze Liste (höchstens 100, #69). Gleich für
	 * Darstellung und Prefetch (data_requests()), damit beide denselben Cache-Eintrag treffen.
	 *
	 * @param array $a Attribute.
	 */
	public static function list_fetch_limit( array $a ): int {
		return self::fetch_limit( self::list_limit( $a ), 100, self::arrangement( $a ) );
	}

	/**
	 * Ersatzprodukt-Modus: Attribut replace (nur ac_list) vor Einstellung.
	 *
	 * @param array $a Attribute.
	 */
	public static function replace_mode( array $a ): string {
		$mode = (string) ( $a['replace'] ?? '' );
		return in_array( $mode, array( 'notice', 'silent', 'off' ), true ) ? $mode : (string) Settings::get( 'replacement' );
	}

	/**
	 * Zeitraum des Preisverlaufs (7–365 Tage).
	 *
	 * @param array $a Attribute.
	 */
	public static function history_days( array $a ): int {
		$days = (int) ( $a['days'] ?? 0 );
		return $days > 0 ? max( self::HISTORY_DAYS['min'], min( self::HISTORY_DAYS['max'], $days ) ) : self::HISTORY_DAYS['default'];
	}

	/**
	 * Anzahl Vertragsangebote in [affilinode_tariffs] (1–20, Standard 6).
	 *
	 * @param array $a Attribute.
	 */
	public static function tariff_limit( array $a ): int {
		$limit = (int) ( $a['limit'] ?? 0 );
		return $limit > 0 ? min( self::TARIFFS['max'], $limit ) : self::TARIFFS['limit'];
	}

	/**
	 * Sortierung der Vertragsangebote: effective (effektiver Monatspreis, Standard), monthly oder upfront.
	 *
	 * @param array $a Attribute.
	 */
	public static function tariff_sort( array $a ): string {
		$sort = strtolower( trim( (string) ( $a['sort'] ?? '' ) ) );
		return in_array( $sort, self::TARIFFS['sorts'], true ) ? $sort : self::TARIFFS['sorts'][0];
	}

	/**
	 * Ansicht von [affilinode_tariffs]: full (Gerät bei den Shops + Tarifliste, Standard), compact („Handy + Tarif“,
	 * nur das Gerät und wenige Tarife in schlanken Zeilen) oder details („Tarifdetails“: alle bekannten Werte als Datenblatt).
	 *
	 * @param array $a Attribute.
	 */
	public static function tariff_view( array $a ): string {
		$view = strtolower( trim( (string) ( $a['view'] ?? '' ) ) );
		return in_array( $view, self::TARIFFS['views'], true ) ? $view : self::TARIFFS['views'][0];
	}

	/**
	 * Nur Tarife dieses Anbieters (Name oder Kurzname wie „telekom“); leer = alle.
	 *
	 * @param array $a Attribute.
	 */
	public static function tariff_provider( array $a ): string {
		return substr( trim( sanitize_text_field( (string) ( $a['provider'] ?? '' ) ) ), 0, 60 );
	}

	/**
	 * Nur Tarife in diesem Netz (telekom, vodafone, o2, 1und1); leer = alle.
	 *
	 * @param array $a Attribute.
	 */
	public static function tariff_network( array $a ): string {
		$network = strtolower( trim( (string) ( $a['network'] ?? '' ) ) );
		return in_array( $network, self::TARIFFS['networks'], true ) ? $network : '';
	}

	public static function columns( $raw ): int {
		return max( 2, min( 4, (int) $raw ) );
	}

	/** Grenzen des automatischen Wechsels im Karussell (Sekunden). */
	public const AUTOPLAY = array(
		'min' => 3,
		'max' => 30,
	);

	/**
	 * Karussell gewünscht (#80)? view="carousel" oder template="carousel".
	 *
	 * @param array $a Attribute.
	 */
	public static function carousel( array $a ): bool {
		return 'carousel' === strtolower( trim( (string) ( $a['view'] ?? '' ) ) ) || 'carousel' === strtolower( trim( (string) ( $a['template'] ?? '' ) ) );
	}

	/**
	 * Darstellung einer Liste: Karussell statt Raster bzw. Zeilen, wenn gewünscht.
	 *
	 * @param array  $a      Attribute.
	 * @param string $layout grid|rows ohne Karussell.
	 */
	public static function list_layout( array $a, string $layout ): string {
		return self::carousel( $a ) ? 'carousel' : $layout;
	}

	/**
	 * Automatischer Wechsel im Karussell in Sekunden: 0 = aus (Standard), sonst 3–30.
	 *
	 * @param mixed $raw Attribut autoplay („1“ = 5 Sekunden).
	 */
	public static function autoplay( $raw ): int {
		$raw = strtolower( trim( (string) $raw ) );
		if ( in_array( $raw, array( '', '0', 'false', 'no', 'nein', 'off' ), true ) ) {
			return 0;
		}
		$seconds = in_array( $raw, array( '1', 'true', 'yes', 'ja', 'on' ), true ) ? 5 : (int) $raw;
		return $seconds <= 0 ? 0 : max( self::AUTOPLAY['min'], min( self::AUTOPLAY['max'], $seconds ) );
	}

	/**
	 * Einträge ohne doppelte Anzeige-Produkte (z. B. Original und Ersatz in derselben Liste).
	 *
	 * @param array<int, array> $entries Einträge.
	 * @return array<int, array>
	 */
	public static function dedupe( array $entries ): array {
		$seen = array();
		$out  = array();
		foreach ( $entries as $entry ) {
			$id = $entry['item']['product']['id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = $entry;
		}
		return $out;
	}

	/**
	 * Anzeige-Modelle laden.
	 *
	 * @param string[] $ids    Kennungen.
	 * @param array    $scope  I18n::scope().
	 * @param bool     $schema Produkte gleich für die strukturierten Daten anmelden. false = erst nach dem Filtern
	 *                         bzw. Ausblenden (#69) über schema() – ausgeblendete Produkte gehören nicht ins JSON-LD.
	 * @return array{0: array<int, array{item: array, position: ?int, badge: ?string, note: ?string, raw: array}>, 1: string[], 2: bool}
	 */
	public function items( array $ids, array $scope, Presenter $presenter, bool $schema = true ): array {
		if ( ! $ids ) {
			return array( array(), array( '' ), false );
		}
		$result  = $this->repository->products( $ids, $scope['locale'], $scope['country'] );
		$entries = array();
		foreach ( $ids as $id ) {
			if ( isset( $result['products'][ $id ] ) ) {
				if ( $schema ) {
					StructuredData::add( $result['products'][ $id ] );
				}
				$entries[] = array(
					'item'     => $presenter->item( $result['products'][ $id ] ),
					'position' => null,
					'badge'    => null,
					'note'     => null,
					'raw'      => $result['products'][ $id ],
				);
			}
		}
		$missing = $result['missing'];
		if ( $result['error'] ) {
			// Scheiterte der Abruf, steht die Kennung weder bei den Produkten noch bei den fehlenden – die Box blieb dann
			// ohne Hinweis leer (missing() nennt nur Kennungen, die es kennt) und der Nachlader-Platzhalter entfiel.
			$missing = array_values( array_unique( array_merge( $missing, array_diff( $ids, array_keys( $result['products'] ), $missing ) ) ) );
		}
		return array( $entries, $missing, $result['error'] );
	}

	/**
	 * Gezeigte Einträge für die strukturierten Daten anmelden (nach arrange() bzw. der Prüfung auf Ausblenden).
	 *
	 * @param array<int, array> $entries Einträge mit raw (Rohdaten der API).
	 */
	public static function schema( array $entries ): void {
		foreach ( $entries as $entry ) {
			if ( is_array( $entry['raw'] ?? null ) ) {
				StructuredData::add( $entry['raw'] );
			}
		}
	}

	/**
	 * Darstellungskontext.
	 *
	 * @param array $scope I18n::scope().
	 * @param array $extra Zusätzliche Werte.
	 */
	public function ctx( array $scope, string $template, array $extra = array() ): array {
		$settings = Settings::all();
		$track    = Settings::track_clicks();
		return $extra + array(
			'new_tab'  => (bool) $settings['new_tab'],
			'texts'    => I18n::texts( $scope ),
			'template' => $template,
			'country'  => $scope['country'],
			'locale'   => $scope['locale'],
			'list'     => null,
			'position' => null,
			'post'     => $this->post_id,
			// Box-Art für Awin clickref4 / eBay „~b…“ (View::offer_url) – nicht verwechseln mit 'template'
			'kind'     => $this->kind,
			// Eigene Amazon-Tracking-ID (Shortcode bzw. Beitrag) für den Parameter tag (View::offer_url)
			'tracking' => $this->tracking,
			// Eigene Vorlage (#79): Renderer::custom() setzt sie an Stelle von product-box/-card/-horizontal/-compact
			'custom'   => $this->custom,
			'track'    => array(
				'on'      => $track,
				// Content-Tracking gibt es nur bei Matomo
				'content' => $track && (bool) $settings['tracking_enabled'] && (bool) $settings['tracking_content'],
			),
			'button_disclaimer' => (bool) $settings['button_disclaimer'],
			// „Preis aktualisiert vor …“ (#125, View::price_age): Format dieser Box und Position laut Einstellung
			'price_age' => array(
				'format'   => '' !== $this->price_age ? $this->price_age : View::price_age_format( '' ),
				'position' => 'note' === ( $settings['price_age_position'] ?? '' ) ? 'note' : 'price',
				// Ab diesem Alter blendet price-age.js den Preis im Browser aus (Seiten-Cache ohne Nachlader)
				'max'      => $this->max_age(),
			),
			// Die Klickstatistik zählt per box-stats.js – auf AMP-Seiten nicht (#78, Amp.php)
			'box_stats' => (bool) $settings['box_stats'] && ! Amp::is_request(),
			// Amazon-Bestseller-Rang in Produktbox und Preisvergleich (#70, View::sales_rank())
			'sales_rank' => (bool) $settings['amazon_sales_rank'],
			// Amazon-Buttons direkt in den Warenkorb (#80, View::cart_button(); nur Buttons, Templates setzen cart_button)
			// Seit #50 je Box: Attribut cart überschreibt die Einstellung
			'amazon_cart' => '' !== $this->cart ? '1' === $this->cart : (bool) ( $settings['amazon_cart'] ?? false ),
			'signals'  => array(
				'on'     => (bool) $settings['price_signals'] && ! Policy::amazon_restricted(),
				// Im A/B-Test ohne Preissignale in Variante B: CSS blendet sie dort aus (AbTest.php)
				'hide_b' => (bool) $settings['ab_enabled'] && (bool) $settings['ab_hide_signals'],
			),
		);
	}

	/**
	 * Hinweis-Modus bestimmen und Preisstand für Hybrid merken.
	 *
	 * @param array                  $ctx    Kontext.
	 * @param array<int, array|null> $offers Gezeigte Angebote.
	 */
	public function with_disclaimer( array $ctx, array $offers ): array {
		$offers                = array_values( array_filter( $offers ) );
		$this->last['checked'] = View::oldest_check( $offers );
		// Höchstalter der gezeigten Preise für den Nachlader (loader.js): mit Amazon-Angebot höchstens 24 Stunden
		$max = $this->max_age();
		foreach ( $offers as $offer ) {
			$max = is_array( $offer ) ? min( $max, Presenter::max_age_for( $offer, $max ) ) : $max;
		}
		$this->last['max'] = $max;
		$ctx['disc']           = Disclaimer::context( $ctx['texts'], $offers );
		return $ctx;
	}

	/**
	 * Länder für den Umschalter (nur Hybrid/Ajax, mind. zwei erlaubte Länder).
	 *
	 * @return array{current: string, countries: string[]}|null
	 */
	public function switcher( string $current ): ?array {
		if ( 'server' === $this->mode || ! Settings::get( 'country_switcher' ) ) {
			return null;
		}
		$countries = Geo::allowed( $current, $this->countries );
		return count( $countries ) > 1 ? array(
			'current'   => $current,
			'countries' => $countries,
		) : null;
	}

	/**
	 * Hinweis nur für Redakteure; Besucher sehen nichts.
	 *
	 * @param string[] $ids IDs ohne Daten.
	 */
	public function missing( array $ids, bool $error ): string {
		if ( ! $ids ) {
			return '';
		}
		$this->failed = $this->failed || $error;
		// Für Besucher bleibt die Stelle leer: Seiten-Caches sollen das nicht dauerhaft speichern (#134).
		if ( ! $error && ! self::$force_server ) {
			PageCache::missing( $this->post_id, $ids );
		}
		$list = implode( ', ', array_filter( $ids ) );
		if ( '' === $list ) {
			$message = __( 'affilinode: the shortcode is missing a product or list ID.', 'affilinode' );
		} elseif ( $error ) {
			$message = self::failure_message( $this->repository->failure(), $list );
		} else {
			/* translators: %s: product IDs */
			$message = sprintf( __( 'affilinode: “%s” was not found. It may belong to another account or may no longer be active.', 'affilinode' ), $list );
		}
		return $this->editor_note( $message );
	}

	/**
	 * Hinweis für Redakteure, warum keine Daten geladen wurden (Repository::failure()). Ohne Interna: weder Adressen noch Schlüssel.
	 *
	 * @param string $failure Grund aus Repository::failure().
	 * @param string $list    Kennungen ohne Daten, kommagetrennt.
	 */
	public static function failure_message( string $failure, string $list ): string {
		switch ( $failure ) {
			case 'key_missing':
				return __( 'affilinode: The API key is missing, so no product data can be loaded. Please enter it in the affilinode settings.', 'affilinode' );
			case 'key_unreadable':
				return __( 'affilinode: The saved API key can no longer be read. Please enter it again in the affilinode settings.', 'affilinode' );
			case 'rejected':
				return __( 'affilinode: The API key was not accepted, so no product data can be loaded. Please check it in the affilinode settings.', 'affilinode' );
			default:
				/* translators: %s: product IDs */
				return sprintf( __( 'affilinode: data for “%s” could not be loaded (API unreachable or not configured).', 'affilinode' ), $list );
		}
	}

	private function editor_note( string $message ): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		// Im Fließtext (Textlink, Einzelfeld) als <span> – ein <p> würde den Absatz des Beitrags sprengen.
		$el = $this->inline ? 'span' : 'p';
		return '<' . $el . ' class="acp-missing" role="note">' . esc_html( $message ) . ' <small>' . esc_html__( 'Only visible to logged-in editors.', 'affilinode' ) . '</small></' . $el . '>';
	}

	public function renderer(): Renderer {
		$scheme = (string) Settings::get( 'color_scheme' );
		return $this->renderers[ $scheme ] ??= new Renderer( dirname( FILE ) . '/templates/', $scheme );
	}

	/**
	 * Maximales Preisalter in Sekunden aus dem Attribut max_age (Stunden, 1–168) bzw. der Einstellung price_max_age.
	 * Amazon-Preise begrenzt der Presenter zusätzlich auf 24 Stunden (Presenter::max_age_for).
	 */
	public static function max_age_of( string $raw ): int {
		$raw = trim( $raw );
		if ( '' !== $raw && is_numeric( $raw ) && (float) $raw > 0 ) {
			return (int) round( min( 168.0, max( 1.0, (float) $raw ) ) * 3600 );
		}
		return max( 1, (int) Settings::get( 'price_max_age' ) ) * 3600;
	}

	/** Preisalter der aktuellen Ausgabe (#125); außerhalb von render() die Einstellung. */
	public function max_age(): int {
		return $this->max_age > 0 ? $this->max_age : self::max_age_of( '' );
	}

	/**
	 * @param array $a Attribute (title_style überschreibt die Einstellung).
	 */
	public function presenter( array $a = array() ): Presenter {
		$style = (string) ( $a['title_style'] ?? '' );
		$style = in_array( $style, array( 'short', 'detailed' ), true ) ? $style : (string) Settings::get( 'box_title' );
		return ( new Presenter( (string) Settings::get( 'replacement' ), $this->max_age() ) )->with_title_style( $style );
	}

	// ─── Für die Darstellungen (Boxes/) ──────────────────────────────────────────

	/**
	 * Darstellung einer Box-Art, je Shortcodes-Objekt einmal angelegt.
	 *
	 * @template T of Boxes\Box
	 * @param class-string<T> $class Box-Klasse.
	 * @return T
	 */
	public function box( string $class ): Boxes\Box {
		return $this->boxes[ $class ] ??= new $class( $this );
	}

	/** Beitrag der aktuellen Ausgabe. */
	public function post_id(): int {
		return $this->post_id;
	}

	/** Eigene Amazon-Tracking-ID der aktuellen Ausgabe ('' = die der Website). */
	public function tracking(): string {
		return $this->tracking;
	}

	/** Die Ausgabe scheiterte (auch) an der API – wie missing() mit $error, nur ohne Hinweis. */
	public function mark_failed( bool $error ): void {
		$this->failed = $this->failed || $error;
	}

	/**
	 * Darstellung mit eigener Box-Art (Awin clickref4, eBay, Klickstatistik) ausgeben, etwa Packungsgrößen, Gutscheine
	 * oder „Auf einen Blick“ unter der Produktbox; danach gilt wieder die Box-Art davor.
	 *
	 * @param callable(): string $render   Ausgabe.
	 * @param bool               $separate Eigenständige Darstellung (Alternativen unter der Box): immer eingebaut, auch
	 *                                     unter einer eigenen Vorlage (#79), und ohne Einfluss auf den Preisstand der
	 *                                     Box für Hybrid ($last).
	 */
	public function in_kind( string $kind, callable $render, bool $separate = false ): string {
		$previous   = array( $this->kind, $this->last, $this->custom );
		$this->kind = $kind;
		if ( $separate ) {
			$this->custom = '';
		}
		try {
			return $render();
		} finally {
			$this->kind = $previous[0];
			if ( $separate ) {
				$this->last   = $previous[1];
				$this->custom = $previous[2];
			}
		}
	}
}
