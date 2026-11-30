<?php
/**
 * Bootstrap: verdrahtet Einstellungen, Cache, Shortcodes, Assets, REST, Generator, Blöcke, Elementor und Admin.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	private ?Repository $repository = null;
	private ?Shortcodes $shortcodes = null;

	public static function instance(): Plugin {
		return self::$instance ??= new self();
	}

	/**
	 * Transients, die fast jeder Seitenaufruf liest (Erkennung der Fremd-Plugins für die Kompatibilität, Richtlinien und
	 * Tarif der API). Ohne persistenten Object Cache liegen sie nicht im Autoload der Options-Tabelle: Jeder Transient
	 * kostet zwei Abfragen je Seitenaufruf.
	 */
	private const HOT_TRANSIENTS = array(
		'affilinode_atkp_detected',
		'affilinode_aawp_detected',
		'affilinode_affiliatetheme_detected',
		'affilinode_lasso_detected',
		'affilinode_amalinks_detected',
		'affilinode_asa_detected',
		'affilinode_policies',
		'affilinode_plan_features',
		'affilinode_sitewide_templates',
	);

	/** Die Transients aus HOT_TRANSIENTS mit einer einzigen Abfrage in den Options-Cache laden (WordPress 6.4+). */
	public static function prime_options(): void {
		if ( wp_using_ext_object_cache() || ! function_exists( 'wp_prime_option_caches' ) ) {
			return;
		}
		$names = array();
		foreach ( self::HOT_TRANSIENTS as $transient ) {
			$names[] = '_transient_' . $transient;
			$names[] = '_transient_timeout_' . $transient;
		}
		wp_prime_option_caches( $names );
	}

	public function boot(): void {
		// Zuerst: Namen aus 0.29 (affiliate_central_…, ac_…) auf affilinode_… umstellen, bevor irgendetwas liest.
		Upgrade::register_hooks();
		self::prime_options();

		add_action( 'init', array( $this, 'init' ) );
		add_action( Repository::REFRESH_HOOK, array( $this, 'refresh' ), 10, 5 );

		I18n::register_hooks();
		Multilingual::register_hooks();
		Disclaimer::register_hooks();
		Geo::register_hooks();
		Compat::register_hooks();
		Policy::register_hooks();
		Atkp::register_hooks();
		Aawp::register_hooks();
		AffiliateTheme::register_hooks();
		// Issue #77: Lasso, AmaLinks Pro, ASA1/ASA2 (Kompatibilität; Umzug und Umschreiben auf der Umzugsseite)
		Lasso::register_hooks();
		AmaLinks::register_hooks();
		Asa::register_hooks();
		Rest::register_hooks();
		Menu::register_hooks();
		ProductsPage::register_hooks();
		ImportPage::register_hooks();
		Generator::register_hooks();
		Blocks::register_hooks();
		// Nur mit Elementor: hängt sich an `elementor/loaded`, sonst ohne Wirkung.
		Elementor::register_hooks();
		// Divi, WPBakery, Beaver Builder (#81): je ein Modul „affilinode“, geladen erst durch den jeweiligen Builder
		Builders::register_hooks();
		// Klassisches Sidebar-Widget (WP_Widget) – auch im Block-Widget-Editor als „Legacy Widget“
		Widget::register_hooks();
		// Eigene Weiterleitungen /go/… (Opt-in): Klick zählen und weiterleiten, robots.txt, Speculation Rules
		GoLinks::register_hooks();
		ProductPost::register_hooks();
		ProductPagesSync::register_hooks();
		// SEO-Bausteine (#116): [affilinode_faq], Breadcrumbs (auch in Yoast/Rank Math), Kategorie-Hubs mit Sitemaps
		Seo::register_hooks();
		ContentSync::register_hooks();
		// Seiten-Caches (LiteSpeed, WP Rocket, Cloudflare …) nach Produktänderungen leeren (#134)
		PageCache::register_hooks();
		PriceAlerts::register_hooks();
		AbTest::register_hooks();
		BoxStats::register_hooks();
		// „Code kopiert“ für eigene Rabattcodes (#175)
		Coupons::register_hooks();
		PostCheck::register_hooks();
		// Link-Wächter (#122): Ersatz im Beitrag mit Revision, rückgängig machbar
		LinkGuard::register_hooks();
		TopicIdeas::register_hooks();
		EditorCheck::register_hooks();
		// Kennzeichnungs-Check (#133): Anzeige, Amazon-Hinweis, rel="sponsored" – im Editor und im Beitrags-Check
		Disclosure::register_hooks();
		TrackingId::register_hooks();
		Autolink::register_hooks();
		AutolinkPage::register_hooks();
		// Eigene Box-Vorlagen im Backend (#79)
		TemplatesPage::register_hooks();
		// Vorschau-Seite der iframes im Backend (Darstellung, Vorlagen, Generator)
		Preview::register_hooks();
		// Altbestand an eigenem CSS: Hinweis zum Kopieren (entfernt in 0.71)
		LegacyCss::register_hooks();
		Rating::register_hooks();
		TrackingSync::register_hooks();
		DealFeed::register_hooks();
		Calculators::register_hooks();
		StatsPage::register_hooks();
		MigrationPage::register_hooks();
		// Alte Namen aus der affiliate-central-Zeit (#147): umschreiben auf Klick, Hinweis im Admin, Schübe per Cron
		Legacy::register_hooks();
		LegacyPage::register_hooks();
		// AMP-Seiten (#78): CSS und JSON-LD der alten Reader-Vorlagen, amp-form, Preisalarm per action-xhr
		Amp::register_hooks();

		if ( is_admin() ) {
			( new Admin() )->register();
		}
		// WP-CLI `wp affilinode …` (#80): Klassen nur laden, wenn WP-CLI läuft
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}
	}

	public function init(): void {
		// Mitgelieferte Übersetzungen nur im Direkt-Download-ZIP: Die Datei fehlt in der Variante für wordpress.org, dort
		// kommen die Übersetzungen von translate.wordpress.org (Sprachpakete)
		if ( is_readable( __DIR__ . '/Translations.php' ) ) {
			Translations::load();
		}

		$this->shortcodes()->register();
		( new Prefetch( $this->shortcodes() ) )->register();
		Assets::register_hooks();
	}

	public function repository(): Repository {
		return $this->repository ??= new Repository( Settings::all() );
	}

	public function shortcodes(): Shortcodes {
		return $this->shortcodes ??= new Shortcodes( $this->repository() );
	}

	/** Nach Einstellungsänderungen (und in Tests) neu aufbauen. */
	public function reset(): void {
		Settings::flush();
		Atkp::reset();
		Aawp::reset();
		AffiliateTheme::reset();
		Lasso::reset();
		AmaLinks::reset();
		Asa::reset();
		Autolink::flush();
		Amp::reset();
		$this->repository = null;
		$this->shortcodes = null;
	}

	/**
	 * Hintergrund-Aktualisierung (WP-Cron, angestoßen durch Stale-while-revalidate).
	 *
	 * @param string   $type    products|compare|list|history|spare|tariffs
	 * @param string[] $ids     Kennungen bzw. [Listen-ID] bzw. [Produkt-Kennung].
	 * @param string   $locale  BCP-47-Locale.
	 * @param string   $country ISO-Land.
	 * @param array    $extra   replace, limit, days, sort.
	 */
	public function refresh( $type, $ids, $locale, $country, $extra = array() ): void {
		// WP-Cron läuft: Merker für „geplant, aber nicht ausgeführt“ zurücksetzen (Repository::cron_healthy()).
		delete_option( Repository::CRON_PENDING_OPTION );
		$this->repository()->refresh( (string) $type, (array) $ids, (string) $locale, (string) $country, (array) $extra );
	}
}
