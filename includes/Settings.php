<?php
/**
 * Einstellungen mit Vererbung: Site-Wert → Netzwerk-Wert → Standard.
 *
 * Felder mit 'scope' => 'network' (MaxMind) gelten in Multisite nur netzwerkweit.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Settings {

	/** Name der Option (Site: get_option, Netzwerk: get_site_option). */
	public const OPTION = 'affilinode_settings';

	/** Zähler zum Invalidieren des Caches („Cache leeren“). */
	public const CACHE_GEN = 'affilinode_cache_gen';

	/** Einstellungstexte, die über Polylang/WPML übersetzt werden. */
	public const TRANSLATABLE = array( 'ad_label', 'cta_label', 'ab_cta_label', 'disclaimer_text', 'amazon_text', 'tracking_category', 'tracking_action', 'tracking_name' );

	/**
	 * Analytics-Ziele für Affiliate-Klicks (track.js): Ziel => Schalter in den Einstellungen. Matomo nutzt den
	 * Schalter von früher (tracking_enabled), die übrigen haben je einen eigenen Ereignisnamen (tracking_<ziel>_event).
	 */
	public const ANALYTICS = array(
		'matomo' => 'tracking_enabled',
		'ga4'    => 'tracking_ga4',
		'gtm'    => 'tracking_gtm',
		'umami'  => 'tracking_umami',
	);

	/** Standard-Ereignisname für GA4, GTM und Umami (gültig für alle drei). */
	public const ANALYTICS_EVENT = 'affiliate_click';

	/** Erlaubte HTML-Tags in Hinweistexten. */
	public const KSES = array(
		'a'      => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'em'     => array(),
	);

	/** Standard-Eckenradius der Boxen in px (frontend.css: --acp-radius). */
	public const RADIUS = 16;

	/**
	 * „Häufig“ benutzte Einstellungen (#218). Alle übrigen gelten auf der Einstellungsseite als „erweitert“ und sind
	 * erst nach „Erweiterte Einstellungen anzeigen“ (und in der Suche) sichtbar. Nur die Anzeige ändert sich: Kein Feld
	 * entfällt, kein Optionsname ändert sich, ausgeblendete Felder werden beim Speichern wie immer mitgeschickt.
	 * Jeder Abschnitt braucht mindestens ein häufiges Feld (bin/settings-search-test.php).
	 */
	public const COMMON = array(
		'api_key',
		'demo_mode',
		'country',
		'cache_ttl',
		'price_max_age',
		'color_scheme',
		'accent_color',
		'cta_color',
		'button_size',
		'corner_radius',
		'cta_label',
		'hide_unavailable',
		'new_tab',
		'structured_data',
		'post_check',
		'digest_enabled',
		'digest_email',
		'link_guard',
		'alert_mail',
		'stock_alerts',
		'ab_enabled',
		'ab_cta_label',
		'disclaimer_enabled',
		'ad_label',
		'disclaimer_text',
		'disclaimer_position',
		'price_age',
		'privacy_url',
		'amazon_notice',
		'amazon_text',
		'country_map',
		'render_mode',
		'geo_countries',
		'country_switcher',
		'maxmind_account',
		'maxmind_key',
		'tracking_enabled',
		'tracking_target',
		'tracking_ga4',
		'tracking_gtm',
		'tracking_umami',
		'go_links',
		'go_slug',
		'product_pages',
		'product_pages_auto',
		'product_slug',
		'product_archive_slug',
		'category_hub_page',
		'content_push',
		'atkp_compat',
		'aawp_compat',
		'affiliatetheme_compat',
		'lasso_compat',
		'amalinks_compat',
		'asa_compat',
	);

	/** @var array<int, array<string, mixed>> Pro Blog aufgelöste Werte. */
	private static array $resolved = array();

	/**
	 * Ist das Feld auf der Einstellungsseite ein „erweitertes“ (nicht in COMMON)?
	 *
	 * @param string $key Optionsname.
	 */
	public static function is_advanced( string $key ): bool {
		return ! in_array( $key, self::COMMON, true );
	}

	/**
	 * Standardwerte (ohne Übersetzungen, darf früh aufgerufen werden).
	 * Leere Texte bedeuten: übersetzbarer Standardtext des Plugins.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'api_key'             => '',
			'webhook_secret'      => '',
			'demo_mode'           => false,
			'country'             => 'DE',
			'cache_ttl'           => 30,
			'price_max_age'       => 24,
			// Seit #125: „Preis aktualisiert vor …“ je Angebot – relative|datetime|off; Position price (am Preis) | note
			// (nur im Preishinweis unter der Box)
			'price_age'           => 'relative',
			'price_age_position'  => 'price',
			// Seit #134: Seiten-Caches bei Produktänderungen leeren; optional eigener Cloudflare-Token (verschlüsselt)
			'page_cache_purge'    => true,
			'cloudflare_token'    => '',
			'replacement'         => 'notice',
			// Seit #69: nicht verfügbare Einzelboxen und Buttons ohne verfügbaren Ersatz ausblenden (Attribut hide_unavailable)
			'hide_unavailable'    => false,
			'color_scheme'        => 'light',
			'accent_color'        => '#2f5bd3',
			'cta_color'           => '#16794a',
			// Seit #71: Darstellung über CSS-Variablen (Assets::inline_css()); '' = automatisch
			'cta_hover_color'     => '',
			'button_size'         => 'm',
			'corner_radius'       => self::RADIUS,
			'badge_winner_color'  => '',
			'badge_value_color'   => '',
			'badge_color'         => '',
			'new_tab'             => true,
			'cta_label'           => '',
			'price_signals'       => true,
			// Seit #70: Amazon-Bestseller-Rang in Produktbox und Preisvergleich – Opt-in, ändert bestehende Boxen nicht
			'amazon_sales_rank'   => false,
			// Seit #80: Amazon-Buttons über Amazons „Add to Cart“-Formular direkt in den Warenkorb – Opt-in
			'amazon_cart'         => false,
			// Seit #108: Alternativen (günstiger, besser ausgestattet, Nachfolger) unter Produktboxen – Opt-in
			'box_alternatives'    => false,
			// Seit #110: „Auf einen Blick“ (Kernwerte mit Einordnung) unter Produktboxen – Opt-in
			'box_glance'          => false,
			// Seit #115: Gutscheine des Händlers unter Produktboxen – Opt-in
			'box_coupons'         => false,
			// Seit #121: Packungsgrößen – Reiter/Hinweis im Preisvergleich (off|hint|tabs), Schwelle des Hinweises in %,
			// Box „Packungsgrößen“ unter Produktboxen – alles Opt-in
			'offers_packs'        => 'off',
			'packs_hint_min'      => 3,
			'box_packs'           => false,
			// Seit #80: Mini-Karte bei Zeiger/Fokus über Textlinks ([affilinode_link], Autolinks) – Opt-in
			'link_preview'        => false,
			// Seit #112: Annahmen der Folgekosten-Box [affilinode_energy] – Strompreis in ct/kWh, Wasser in €/m³ (wie
			// Energy::PRICE/WATER; ohne Verweis, damit Settings ohne Energy.php lädt)
			'energy_price'        => 35.0,
			'water_price'         => 4.5,
			'amazon_exception'    => false,
			// Seit #168: Link „Umgesetzt mit affilinode“ – '' nicht gewählt (Dashboard-Schalter, sonst aus) | '1' an | '0' aus;
			// ältere Versionen speicherten einen Bool (true bleibt an, siehe Policy::powered_by_choice())
			'powered_by'          => '',
			// Seit #119: Versand der Preisalarm-Mails – wordpress (wp_mail, wie bisher) | affilinode (AlertMail.php)
			'alert_mail'          => 'wordpress',
			'alert_mail_fallback' => true,
			// Seit #129: „Wieder verfügbar“-Benachrichtigung für Leser (PriceAlerts.php, Typ stock) – Opt-in
			'stock_alerts'        => false,
			// Seit 0.22.0: schema.org-Daten der gezeigten Produkte im Footer (StructuredData.php)
			'structured_data'     => true,
			// Testbewertung (#68): eigene Tests als schema.org/Review im Product-JSON-LD – Opt-in (Google-Richtlinien)
			'review_schema'       => false,
			'review_author'       => 'author',
			// Seit 0.22.0: Klickstatistik je Box-Art und Titel, ohne Cookie (BoxStats.php)
			'box_stats'           => true,
			// Seit 0.25.0: Deals als RSS-Feed (DealFeed.php)
			'deals_feed'          => true,
			// Seit 0.23.0: Beitrags-Check (tote Boxen) und Wochenbericht per Mail (PostCheck.php)
			'post_check'          => true,
			'digest_enabled'      => false,
			'digest_email'        => '',
			'digest_drop'         => 20,
			// Link-Wächter (#122): Funde an affilinode melden (Dashboard, Vorschläge) und automatisch ersetzen (aus)
			'link_guard'          => true,
			'link_guard_auto'     => false,
			// Neuer Schlüssel seit 0.21.0 (vorher title_style, Standard kurz): der
			// ausführliche Titel ist Standard in Produktboxen, auch auf bestehenden Installationen.
			'box_title'           => 'detailed',
			'ab_enabled'          => false,
			'ab_cta_label'        => '',
			'ab_hide_signals'     => false,
			'list_ranking'        => false,
			'ad_label'            => '',
			'disclaimer_enabled'  => true,
			'disclaimer_text'     => '',
			'disclaimer_position' => 'box',
			'privacy_url'         => '',
			'amazon_notice'       => true,
			'amazon_text'         => '',
			'button_disclaimer'   => false,
			// Kennzeichnungs-Check (#133): beim Veröffentlichen warnen, weitere eigene Affiliate-Domains
			'disclosure_warn'     => true,
			'disclosure_hosts'    => '',
			'country_map'         => array(),
			'render_mode'         => 'hybrid',
			'lazy_margin'         => 300,
			'country_switcher'    => false,
			'geo_countries'       => '',
			'geo_header'          => '',
			'geo_header_custom'   => '',
			'geo_maxmind'         => false,
			'maxmind_account'     => '',
			'maxmind_key'         => '',
			'product_pages'       => false,
			// Seit 0.33.0: für jedes Produkt automatisch eine Produktseite (ProductPagesSync.php)
			'product_pages_auto'  => false,
			'product_pages_status' => 'draft',
			'product_slug'        => 'produkt',
			'product_archive_slug' => '',
			// Seit 0.33.0: Beschreibung und Datenblatt als eigene Abschnitte der Produktseite
			'product_description' => true,
			'product_specs'       => true,
			'product_offers'      => true,
			'product_history'     => false,
			'product_spare_parts' => true,
			'product_variants'    => false,
			// SEO-Bausteine (#116): FAQ aus dem Datenblatt, FAQPage-Markup, Breadcrumbs, verwandte Produktseiten,
			// Seite der Kategorie-Hubs (0 = keine Hubs)
			'product_faq'         => true,
			'faq_schema'          => true,
			'seo_breadcrumbs'     => true,
			'product_related'     => true,
			'category_hub_page'   => 0,
			// Vergleichsseiten „A vs B“ (#132): Seite der Vergleiche (0 = keine) und die Paare (je Zeile 2–3 Kennungen)
			'versus_page'         => 0,
			'versus_pairs'        => '',
			// Seit 0.34.0: Beiträge für „Passend zum Inhalt“ an affilinode übermitteln (ContentSync.php) – Opt-in
			'content_push'        => false,
			'atkp_compat'         => 'auto',
			'aawp_compat'         => 'auto',
			'affiliatetheme_compat' => 'auto',
			// Issue #77: Lasso, AmaLinks Pro, ASA1/ASA2 (Compat.php)
			'lasso_compat'        => 'auto',
			'amalinks_compat'     => 'auto',
			'asa_compat'          => 'auto',
			// Seit 0.30.0: alte Shortcode-Namen [ac_…] als Alias der neuen [affilinode_…] (Bestandsinhalte)
			'legacy_shortcodes'   => true,
			// Opt-in (wordpress.org Guideline 7): Klicks gehen erst an Matomo, wenn der Admin es einschaltet
			'tracking_enabled'    => false,
			'tracking_target'     => 'paq',
			'tracking_category'   => '',
			'tracking_action'     => '',
			'tracking_name'       => '',
			'tracking_value'      => 'price',
			'tracking_content'    => false,
			// Seit 0.39.0 (Issue #67): Klicks auch an GA4, GTM und Umami – je einzeln, Opt-in wie Matomo
			'tracking_ga4'        => false,
			'tracking_ga4_event'  => '',
			'tracking_gtm'        => false,
			'tracking_gtm_event'  => '',
			'tracking_umami'      => false,
			'tracking_umami_event' => '',
			// Issue #73: Affiliate-Links über die eigene Website (/go/…) mit Klickzählung – Opt-in (GoLinks.php)
			'go_links'            => false,
			'go_slug'             => 'readable',
		);
	}

	/**
	 * Felddefinitionen für die Einstellungsseiten.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields(): array {
		// Geheimnisse: nie wieder angezeigt; im Einstellungs-Export nur auf ausdrücklichen Wunsch (SettingsTransfer)
		$export = ' ' . __( 'The settings export only contains it if you tick “Include secret keys”.', 'affilinode' );
		return array(
			'api_key'             => array(
				'section' => 'api',
				'type'    => 'secret',
				// Verschlüsselt seit #149 – lesen nur über Settings::api_key()
				'encrypt' => true,
				'label'   => __( 'API key', 'affilinode' ),
				'help'    => __( 'Site API key. A separate key per site means separate tracking IDs.', 'affilinode' ) . ' ' . __( 'Stored encrypted and never shown again.', 'affilinode' ) . $export,
			),
			'webhook_secret'      => array(
				'section' => 'api',
				'type'    => 'secret',
				'encrypt' => true,
				'label'   => __( 'Webhook secret', 'affilinode' ),
				'help'    => sprintf(
					/* translators: %s: webhook URL of this site */
					__( 'Secret from affilinode (Site → Generate webhook secret). Enter %s there as the webhook URL. Changed prices and products are then refreshed in the cache immediately.', 'affilinode' ),
					Webhook::url()
				) . $export,
			),
			'demo_mode'           => array(
				'section' => 'api',
				'type'    => 'bool',
				'label'   => __( 'Demo mode', 'affilinode' ),
				'help'    => __( 'Use local sample data instead of the API (e.g. product nw-x5, list smartphones-bestenliste).', 'affilinode' ),
			),
			'country'             => array(
				'section' => 'api',
				'type'    => 'country',
				'label'   => __( 'Default country', 'affilinode' ),
				'help'    => __( 'ISO country code for offers and prices, e.g. DE, AT, CH.', 'affilinode' ),
			),
			'cache_ttl'           => array(
				'section' => 'cache',
				'type'    => 'int',
				'min'     => 1,
				'max'     => 1440,
				'label'   => __( 'Cache duration (minutes)', 'affilinode' ),
				'help'    => __( 'After that, data is still served and refreshed in the background.', 'affilinode' ),
			),
			'price_max_age'       => array(
				'section' => 'cache',
				'type'    => 'int',
				'min'     => 1,
				'max'     => 168,
				'label'   => __( 'Maximum price age (hours)', 'affilinode' ),
				'help'    => __( 'Older prices are hidden; “Check current price” appears instead. Amazon prices are never shown when older than 24 hours. Per box: attribute max_age (hours).', 'affilinode' ),
			),
			// Seiten-Caches leeren (#134, PageCache.php)
			'page_cache_purge'    => array(
				'section' => 'cache',
				'type'    => 'bool',
				'label'   => __( 'Clear page caches after product changes', 'affilinode' ),
				'help'    => __( 'When affilinode reports changed products, lists or comparison tables (webhook) or a product that was missing appears, the posts with these boxes are cleared in LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Optimizer, Breeze, Nginx Helper and Cloudflare – in the background, price changes at most once an hour per post. Pages with boxes of products not found yet are kept in page caches for 5 minutes only.', 'affilinode' ),
			),
			'cloudflare_token'    => array(
				'section' => 'cache',
				'type'    => 'secret',
				'encrypt' => true,
				'label'   => __( 'Cloudflare API token (optional)', 'affilinode' ),
				'help'    => __( 'Only needed if Cloudflare caches your HTML pages and the Cloudflare plugin is not installed. Create a token with the permissions “Zone → Zone → Read” and “Zone → Cache Purge → Purge”; the zone is found automatically from the domain. Stored encrypted and never shown again.', 'affilinode' ) . $export,
			),
			'replacement'         => array(
				'section' => 'display',
				'type'    => 'select',
				'label'   => __( 'Show replacement product', 'affilinode' ),
				'choices' => array(
					'notice' => __( 'Show replacement with a note', 'affilinode' ),
					'silent' => __( 'Show replacement without a note', 'affilinode' ),
					'off'    => __( 'Off – show the original as unavailable', 'affilinode' ),
				),
			),
			'hide_unavailable'    => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Hide unavailable single boxes', 'affilinode' ),
				'help'    => __( 'Product boxes and buttons of a product that is not available anywhere are left out – unless an available replacement is shown (setting above). Logged-in editors see a note instead. Per box: hide_unavailable="1" or "0"; text links and fields in the running text only hide with hide_unavailable="1".', 'affilinode' ),
			),
			'color_scheme'        => array(
				'section' => 'display',
				'type'    => 'select',
				'label'   => __( 'Colour scheme', 'affilinode' ),
				'choices' => array(
					'light' => __( 'Light', 'affilinode' ),
					'dark'  => __( 'Dark', 'affilinode' ),
					'auto'  => __( 'Automatic (system setting)', 'affilinode' ),
				),
			),
			'accent_color'        => array(
				'section' => 'display',
				'type'    => 'color',
				'label'   => __( 'Accent colour', 'affilinode' ),
			),
			'cta_color'           => array(
				'section' => 'display',
				'type'    => 'color',
				'label'   => __( 'Button colour', 'affilinode' ),
				'help'    => __( 'The text colour is chosen automatically for sufficient contrast.', 'affilinode' ),
			),
			'cta_hover_color'     => array(
				'section'   => 'display',
				'type'      => 'color_auto',
				'auto_from' => 'cta_color',
				'label'     => __( 'Button colour on hover', 'affilinode' ),
				'help'      => __( 'Automatic = the button colour, slightly darker (very dark colours slightly lighter). The text colour is chosen automatically for sufficient contrast.', 'affilinode' ),
			),
			'button_size'         => array(
				'section' => 'display',
				'type'    => 'select',
				'label'   => __( 'Button size', 'affilinode' ),
				'choices' => array(
					's' => __( 'Small', 'affilinode' ),
					'm' => __( 'Medium (default)', 'affilinode' ),
					'l' => __( 'Large', 'affilinode' ),
				),
				'help'    => __( 'Height, text size and padding of all buttons. Buttons in the price comparison stay a little smaller, the main button of a product box a little larger. Small buttons are at least 40 px high (touch target).', 'affilinode' ),
			),
			'corner_radius'       => array(
				'section' => 'display',
				'type'    => 'int',
				'min'     => 0,
				'max'     => 32,
				'label'   => __( 'Corner radius (px)', 'affilinode' ),
				'help'    => __( 'Rounding of the boxes; buttons and inner areas follow proportionally. 0 = square corners, default 16. Badges stay round.', 'affilinode' ),
			),
			'badge_winner_color'  => array(
				'section'   => 'display',
				'type'      => 'color_auto',
				'auto_from' => 'accent_color',
				'label'     => __( 'Badge colour “Test winner”', 'affilinode' ),
				'help'      => __( 'For badges such as “Testsieger”, “Test winner” or “Sieger”. Automatic = like the other badges.', 'affilinode' ),
			),
			'badge_value_color'   => array(
				'section'   => 'display',
				'type'      => 'color_auto',
				'auto_from' => 'accent_color',
				'label'     => __( 'Badge colour “Value for money”', 'affilinode' ),
				'help'      => __( 'For badges such as “Preis-Leistung”, “Preistipp” or “Best value”. Automatic = like the other badges.', 'affilinode' ),
			),
			'badge_color'         => array(
				'section'   => 'display',
				'type'      => 'color_auto',
				'auto_from' => 'accent_color',
				'label'     => __( 'Colour of other badges', 'affilinode' ),
				'help'      => __( 'All other badge texts (e.g. “Best camera”) and the highlighted column of comparison tables without one of the words above. Automatic = accent colour. The text colour of every badge is chosen automatically for sufficient contrast.', 'affilinode' ),
			),
			'cta_label'           => array(
				'section' => 'display',
				'type'    => 'text',
				'label'   => __( 'Custom button text', 'affilinode' ),
				'help'    => __( 'Empty = “View now at {shop}”. The placeholder {shop} is replaced with the shop name. Translatable with Polylang.', 'affilinode' ),
			),
			'box_title'           => array(
				'section' => 'display',
				'type'    => 'select',
				'label'   => __( 'Product title in boxes', 'affilinode' ),
				'choices' => array(
					'detailed' => __( 'Detailed (brand, model, product type and key features) – default', 'affilinode' ),
					'short'    => __( 'Short (e.g. “SMLIGHT SLZB-06M Zigbee coordinator (PoE)”)', 'affilinode' ),
				),
				'help'    => __( 'Can be changed per box with title_style="short|detailed"; title="…" in [affilinode_product] sets a custom title. Without a detailed title, the short one is shown. Comparison tables always show the short one unless title_style says otherwise.', 'affilinode' ),
			),
			'post_check'          => array(
				'section' => 'checks',
				'type'    => 'bool',
				'label'   => __( 'Check posts for dead boxes', 'affilinode' ),
				'help'    => __( 'A batch of posts every hour: which boxes currently show no offer in stock or only the replacement? Results under affilinode → Post check, sorted by clicks.', 'affilinode' ),
			),
			'digest_enabled'      => array(
				'section' => 'checks',
				'type'    => 'bool',
				'label'   => __( 'Weekly report by email', 'affilinode' ),
				'help'    => __( 'On Mondays: successors released for products in posts, and prices that dropped noticeably – reasons for new articles or updates. Requires the post check.', 'affilinode' ),
			),
			'digest_email'        => array(
				'section' => 'checks',
				'type'    => 'text',
				'label'   => __( 'Recipient', 'affilinode' ),
				'help'    => __( 'Empty = the site’s admin address.', 'affilinode' ),
			),
			'digest_drop'         => array(
				'section' => 'checks',
				'type'    => 'int',
				'min'     => 5,
				'max'     => 80,
				'label'   => __( 'Price drop from (%)', 'affilinode' ),
				'help'    => __( 'Reported when the best price has dropped by at least this much since the last report.', 'affilinode' ),
			),
			'link_guard'          => array(
				'section' => 'checks',
				'type'    => 'bool',
				'label'   => __( 'Link guard: suggest replacements', 'affilinode' ),
				'help'    => __( 'The post check sends the title, address and product IDs of checked posts to affilinode. You get the reason (discontinued, nowhere in stock, dead shop page, only at shops without access) and replacement suggestions – here and in the affilinode dashboard. Requires the post check.', 'affilinode' ),
			),
			'link_guard_auto'     => array(
				'section' => 'checks',
				'type'    => 'bool',
				'label'   => __( 'Replace automatically if the successor is unambiguous', 'affilinode' ),
				'help'    => __( 'Off by default: posts are only changed when you click “Replace”. When on, the post check replaces a product that is no longer available with its successor if there is exactly one – with a revision, and it can be undone under Post check.', 'affilinode' ),
			),
			'deals_feed'          => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Deals as RSS feed', 'affilinode' ),
				'help'    => __( 'The deal box as a feed for newsletters, social media tools or Telegram: /feed/affilinode-deals/ (all categories) or ?type=smartphone,tablet&min=15. Every entry is marked as an ad.', 'affilinode' ),
			),
			'box_stats'           => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Count clicks per box type', 'affilinode' ),
				'help'    => __( 'Counts visible buttons and clicks separately by layout (box, card, comparison table …) and title (short/detailed) – daily totals only, without cookies and without IP. Results under Reporting.', 'affilinode' ),
			),
			'structured_data'     => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Output structured data (schema.org)', 'affilinode' ),
				'help'    => __( 'The products of a page are also included as JSON-LD in the source (name, brand, EAN, images, prices) – for search engines. Without ratings and without Amazon prices. Switch off if an SEO plugin already outputs product data for the same products.', 'affilinode' ),
			),
			'review_schema'       => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Test ratings as review in the structured data', 'affilinode' ),
				'help'    => __( 'Adds the test rating of [affilinode_rating] boxes to the product as schema.org review (score, author, date, pros and cons). Only switch on if the ratings are your own, real tests: Google does not allow reviews by the seller or manufacturer, reviews copied or aggregated from other sites, or ratings you did not award yourself – violations can lead to a manual action. Requires the structured data above.', 'affilinode' ),
			),
			'review_author'       => array(
				'section' => 'display',
				'type'    => 'select',
				'label'   => __( 'Author of the reviews', 'affilinode' ),
				'choices' => array(
					'author' => __( 'Author of the post (person)', 'affilinode' ),
					'site'   => __( 'Name of the website (organisation)', 'affilinode' ),
				),
				'help'    => __( 'Who is named as the author of the review in the structured data.', 'affilinode' ),
			),
			'price_signals'       => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Show price signals', 'affilinode' ),
				'help'    => __( '“Lowest price in 30 days” or “Price dropped −12 %” below the price – only when the price record proves it. Not for Amazon offers (their prices must not be recorded).', 'affilinode' ),
			),
			'amazon_sales_rank'   => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Show Amazon sales rank', 'affilinode' ),
				'help'    => __( 'In product boxes that show the Amazon offer and below the Amazon offer in the price comparison, e.g. “Amazon Best Sellers Rank: No. 197 in Electronics” – only when Amazon provides a rank and only while the price is current (at most 24 hours). In the running text independently of this: [affilinode_field field="sales_rank"]. Amazon no longer provides Prime eligibility through its API, so there is no Prime badge.', 'affilinode' ),
			),
			'amazon_cart'         => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Amazon buttons: add to the Amazon cart directly', 'affilinode' ),
				'help'    => __( 'Buttons to a current Amazon offer (product boxes, [affilinode_button]) then say “Add to the Amazon cart” and use Amazon’s add-to-cart form with your tracking ID: the visitor confirms on Amazon and the product is in the cart. Amazon credits products put in the cart during the visit if they are ordered within 89 days. Text links, images and the price comparison stay normal links. Only use this if it suits your readers – nobody likes an unexpected cart.', 'affilinode' ),
			),
			'box_alternatives'    => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Show alternatives below product boxes', 'affilinode' ),
				'help'    => __( 'Below each product box up to three small cards: a cheaper alternative with similar features, a better equipped one and the successor – only products of your affilinode account, with the reason (e.g. “Battery capacity: 5,000 instead of 4,000 mAh”). Per box: alternatives="1" or "0"; as a box of its own: [affilinode_alternatives id="…"].', 'affilinode' ),
			),
			'box_glance'          => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Show “At a glance” below product boxes', 'affilinode' ),
				'help'    => __( 'Below each product box the most important key values as tiles, each ranked against the product type (e.g. “Battery capacity: better than 80 % of smartphones”) – based on the central technical data of affilinode, from at least 20 products. Per box: glance="1" or "0"; as a box of its own: [affilinode_glance id="…"].', 'affilinode' ),
			),
			'box_coupons'         => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Show vouchers of the merchant below product boxes', 'affilinode' ),
				'help'    => __( 'Below each product box up to three current vouchers and deals of the shop with the best offer (or of the shops that sell the product) – from Awin, Tradedoubler, Webgains and CJ or created by you in the affilinode dashboard. Never from Amazon. Per box: coupons="1" or "0"; as a box of its own: [affilinode_coupons].', 'affilinode' ),
			),
			'offers_packs'        => array(
				'section' => 'display',
				'type'    => 'select',
				'label'   => __( 'Pack sizes in the price comparison', 'affilinode' ),
				'choices' => array(
					'off'  => __( 'Off – list as before', 'affilinode' ),
					'hint' => __( 'Only a note when a piece is cheaper in a pack', 'affilinode' ),
					'tabs' => __( 'Tabs per pack size and note', 'affilinode' ),
				),
				'help'    => __( 'For products with multipacks (2-pack, 3-pack …): the price comparison [affilinode_offers] gets tabs “Single”, “2-pack”, “3-pack” … (“Single” preselected; without JavaScript and on AMP pages as sections one below the other), and price comparison and product boxes show a note like “In a 3-pack, one piece costs 4.99 € – 1.20 € (19 %) less than buying singly” – only for a real saving and only from available offers. Per box: packs="off", "hint" or "tabs".', 'affilinode' ),
			),
			'packs_hint_min'      => array(
				'section' => 'display',
				'type'    => 'int',
				'min'     => 1,
				'max'     => 50,
				'label'   => __( 'Pack note from a saving of … % per piece', 'affilinode' ),
				'help'    => __( 'The note only appears if a piece in the pack is at least this much cheaper than the cheapest single item (default 3 %).', 'affilinode' ),
			),
			'box_packs'           => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Show pack sizes below product boxes', 'affilinode' ),
				'help'    => __( 'Below each product box with multipacks the box “Pack sizes”: per size the cheapest offer with total price, price per piece and saving per piece; the best price per piece is highlighted. Per box: packs_box="1" or "0"; as a box of its own: [affilinode_packs id="…"].', 'affilinode' ),
			),
			'link_preview'        => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Mini card when hovering over text links', 'affilinode' ),
				'help'    => __( 'Text links ([affilinode_link] and automatic links to products) show image, title and price with its date when the mouse pointer rests on them or they get keyboard focus. Prices only while they are current (Amazon at most 24 hours old). Nothing changes on touch screens – a tap opens the link. Per link: preview="1" or "0".', 'affilinode' ),
			),
			'energy_price'        => array(
				'section' => 'display',
				'type'    => 'decimal',
				'min'     => 1.0,
				'max'     => 200.0,
				'step'    => '0.1',
				'label'   => __( 'Electricity price for running costs (ct/kWh)', 'affilinode' ),
				'help'    => __( 'Assumption of the running costs box [affilinode_energy] (default 35 ct/kWh) – visitors can change it there, per box: price="…". Shown as an assumption.', 'affilinode' ),
			),
			'water_price'         => array(
				'section' => 'display',
				'type'    => 'decimal',
				'min'     => 0.0,
				'max'     => 20.0,
				'step'    => '0.01',
				'label'   => __( 'Water price for running costs (€/m³ incl. waste water)', 'affilinode' ),
				'help'    => __( 'For washing machines and dishwashers in [affilinode_energy] (default 4.50 €/m³). Per box: water="…".', 'affilinode' ),
			),
			'amazon_exception'    => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Amazon has granted a written exception', 'affilinode' ),
				'help'    => __( 'If your affilinode account uses Amazon, price history, price alerts, deals and price signals are switched off: the Amazon Associates Program prohibits price tracking and price alerts on websites with Amazon links (policy 6(y)). Only switch this on if Amazon has allowed it in writing.', 'affilinode' ),
			),
			// Link „Umgesetzt mit affilinode“ (#168): immer sichtbar und änderbar, auf jedem Tarif; nie erzwungen
			// (Guideline 10). Dreiwertig: '' = nicht gewählt (Dashboard-Schalter der Website, sonst aus), '1' an, '0' aus
			'powered_by'          => array(
				'section' => 'display',
				'type'    => 'select',
				'choices' => array(
					''  => __( 'Default (off, or as set for this site in the affilinode dashboard)', 'affilinode' ),
					'1' => __( 'On', 'affilinode' ),
					'0' => __( 'Off', 'affilinode' ),
				),
				'label'   => __( 'Show the “Made with affilinode” link', 'affilinode' ),
				'help'    => __( 'When on, a small link to affilinode.com appears below boxes, lists and comparisons – a way to support affilinode. Off by default and never required, on every plan. A choice made here overrides the switch of this site in the affilinode dashboard, in both directions. Every feature works without it.', 'affilinode' ),
			),
			'alert_mail'          => array(
				'section' => 'alerts',
				'type'    => 'select',
				'label'   => __( 'Sending of price alerts', 'affilinode' ),
				'choices' => array(
					'wordpress'  => __( 'WordPress (wp_mail of this site)', 'affilinode' ),
					'affilinode' => __( 'affilinode (route set up in the account)', 'affilinode' ),
				),
				'help'    => __( 'Confirmation, notification and unsubscribe emails of [affilinode_price_alert]. With affilinode, the email address is sent to affilinode for each email (processing on your behalf); the sending route, sender domain or your own SMTP server are set up in the affilinode dashboard under “Email sending”.', 'affilinode' ),
			),
			'alert_mail_fallback' => array(
				'section' => 'alerts',
				'type'    => 'bool',
				'label'   => __( 'Fall back to WordPress', 'affilinode' ),
				'help'    => __( 'If affilinode cannot send right now (not set up, paused, quota used up, no connection), the email goes out via wp_mail. Blocked addresses never fall back.', 'affilinode' ),
			),
			'stock_alerts'        => array(
				'section' => 'alerts',
				'type'    => 'bool',
				'label'   => __( 'Back-in-stock notification for readers', 'affilinode' ),
				'help'    => __( 'While a product is not available, readers can leave their email address and get a single email as soon as a shop other than Amazon has it again – [affilinode_stock_alert] or stock_alert="1" on the product box. Same double opt-in, unsubscribe link and sending route as the price alerts. Always off with an Amazon account without a written exception (policy 6(y)). Please add the suggested text to your privacy policy.', 'affilinode' ),
			),
			'ab_enabled'          => array(
				'section' => 'abtest',
				'type'    => 'bool',
				'label'   => __( 'A/B test active', 'affilinode' ),
				'help'    => __( 'Each page view randomly shows variant A (the normal settings) or B. Only visible buttons and clicks on them are counted – without cookies, without IP, as totals. Results under Reporting.', 'affilinode' ),
			),
			'ab_cta_label'        => array(
				'section' => 'abtest',
				'type'    => 'text',
				'label'   => __( 'Variant B: button text', 'affilinode' ),
				'help'    => __( 'Empty = same as variant A. Placeholder {shop}, e.g. “Check price at {shop}”.', 'affilinode' ),
			),
			'ab_hide_signals'     => array(
				'section' => 'abtest',
				'type'    => 'bool',
				'label'   => __( 'Variant B: without price signals', 'affilinode' ),
				'help'    => __( 'Measures whether “Lowest price”/“Price dropped” brings more clicks.', 'affilinode' ),
			),
			'new_tab'             => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Open links in a new tab', 'affilinode' ),
			),
			'list_ranking'        => array(
				'section' => 'display',
				'type'    => 'bool',
				'label'   => __( 'Rank numbers in list grids', 'affilinode' ),
				'help'    => __( 'Also shows the position in card grids of [affilinode_list]. In the list view, numbers are always visible.', 'affilinode' ),
			),
			'disclaimer_enabled'  => array(
				'section' => 'notice',
				'type'    => 'bool',
				'label'   => __( 'Show affiliate disclosure', 'affilinode' ),
			),
			'ad_label'            => array(
				'section' => 'notice',
				'type'    => 'text',
				'label'   => __( '“Ad” label', 'affilinode' ),
				'help'    => __( 'Empty = default (“Ad”). Translatable with Polylang.', 'affilinode' ),
			),
			'disclaimer_text'     => array(
				'section' => 'notice',
				'type'    => 'textarea',
				'label'   => __( 'Disclosure text', 'affilinode' ),
				'help'    => __( 'Empty = default text. Allowed: <a>, <strong>, <em>. Translatable with Polylang.', 'affilinode' ),
			),
			'disclaimer_position' => array(
				'section' => 'notice',
				'type'    => 'select',
				'label'   => __( 'Position', 'affilinode' ),
				'choices' => array(
					'box' => __( 'Below every box', 'affilinode' ),
					'end' => __( 'Once per post at the end of the content', 'affilinode' ),
				),
				'help'    => __( 'The price note with its date always stays directly below the box.', 'affilinode' ),
			),
			// „Preis aktualisiert vor …“ (#125): Alter rechnet der Browser aus dem Zeitstempel – auch aus Seiten-Caches richtig
			'price_age'           => array(
				'section' => 'notice',
				'type'    => 'select',
				'label'   => __( 'Price update time', 'affilinode' ),
				'choices' => array(
					'relative' => __( 'Relative (“Price updated 2 hr. ago”)', 'affilinode' ),
					'datetime' => __( 'Date and time', 'affilinode' ),
					'off'      => __( 'Off', 'affilinode' ),
				),
				'help'    => __( 'When the price of an offer was last confirmed (feed import or API query). The browser calculates the age from the time stamp, so it stays correct in page caches; without JavaScript and on AMP pages the date and time are shown. The price note with its date (required for Amazon) stays in any case. Per box: attribute price_age="relative|datetime|off".', 'affilinode' ),
			),
			'price_age_position'  => array(
				'section' => 'notice',
				'type'    => 'select',
				'label'   => __( 'Position of the update time', 'affilinode' ),
				'choices' => array(
					'price' => __( 'Below the price of every offer', 'affilinode' ),
					'note'  => __( 'Only in the price note below the box', 'affilinode' ),
				),
			),
			'privacy_url'         => array(
				'section' => 'notice',
				'type'    => 'url',
				'label'   => __( 'Link to the disclosure page', 'affilinode' ),
				'help'    => __( 'Optional; appended to the disclosure as “Learn more”.', 'affilinode' ),
			),
			'amazon_notice'       => array(
				'section' => 'notice',
				'type'    => 'bool',
				'label'   => __( 'Amazon Associates disclosure', 'affilinode' ),
				'help'    => __( 'Only shown when Amazon offers are included.', 'affilinode' ),
			),
			'amazon_text'         => array(
				'section' => 'notice',
				'type'    => 'textarea',
				'label'   => __( 'Amazon Associates disclosure text', 'affilinode' ),
				'help'    => __( 'Empty = “As an Amazon Associate I earn from qualifying purchases.”', 'affilinode' ),
			),
			'button_disclaimer'   => array(
				'section' => 'notice',
				'type'    => 'bool',
				'label'   => __( 'Disclosure for buttons too', 'affilinode' ),
				'help'    => __( 'Without this option, buttons only get an asterisk with the disclosure as a tooltip.', 'affilinode' ),
			),
			'disclosure_warn'     => array(
				'section' => 'notice',
				'type'    => 'bool',
				'label'   => __( 'Check the disclosure before publishing', 'affilinode' ),
				'help'    => __( 'Shows missing “Ad” labels, a missing Amazon Associates disclosure and affiliate links without rel="sponsored" when publishing (block editor) or above the classic editor – with one-click fixes. Publishing is never blocked. The overview under affilinode → Post check stays on.', 'affilinode' ),
			),
			'disclosure_hosts'    => array(
				'section' => 'notice',
				'type'    => 'text',
				'label'   => __( 'Further affiliate domains', 'affilinode' ),
				'help'    => __( 'Your own short or redirect domains whose links count as affiliate links in the disclosure check, separated by commas (e.g. go.example.com). Amazon, Awin, Tradedoubler, ADCELL, Webgains, CJ, eBay, AliExpress, affilinode short links and /go/ links of this site are recognised anyway.', 'affilinode' ),
			),
			'country_map'         => array(
				'section' => 'language',
				'type'    => 'countrymap',
				'label'   => __( 'Country per language', 'affilinode' ),
				'help'    => __( 'Only used without geolocation (the visitor country always wins). Empty = default country; the language only determines the texts.', 'affilinode' ),
			),
			'render_mode'         => array(
				'section' => 'render',
				'type'    => 'select',
				'label'   => __( 'Render mode', 'affilinode' ),
				'choices' => array(
					'hybrid' => __( 'Hybrid – rendered immediately, reloaded for another country or outdated prices (recommended)', 'affilinode' ),
					'server' => __( 'Server – directly in the HTML', 'affilinode' ),
					'ajax'   => __( 'Ajax – placeholder, content is loaded afterwards', 'affilinode' ),
				),
				'help'    => __( 'Can be overridden with the shortcode attribute render="server|ajax|hybrid".', 'affilinode' ),
			),
			'lazy_margin'         => array(
				'section' => 'render',
				'type'    => 'int',
				'min'     => 0,
				'max'     => 3000,
				'label'   => __( 'Load when this close to the viewport (px)', 'affilinode' ),
			),
			'geo_countries'       => array(
				'section' => 'render',
				'type'    => 'countries',
				'label'   => __( 'Allowed countries', 'affilinode' ),
				'help'    => __( 'Comma-separated, e.g. DE, AT, CH. Other countries fall back to the default country. Empty = default country only.', 'affilinode' ),
			),
			'country_switcher'    => array(
				'section' => 'render',
				'type'    => 'bool',
				'label'   => __( 'Country switcher in the price comparison', 'affilinode' ),
				'help'    => __( 'Only in hybrid/Ajax mode and with several allowed countries.', 'affilinode' ),
			),
			'geo_header'          => array(
				'section' => 'render',
				'type'    => 'select',
				'label'   => __( 'CDN country header', 'affilinode' ),
				'choices' => array(
					''                          => __( 'None', 'affilinode' ),
					'CF-IPCountry'              => 'Cloudflare (CF-IPCountry)',
					'CloudFront-Viewer-Country' => 'Amazon CloudFront (CloudFront-Viewer-Country)',
					'X-Country-Code'            => 'Bunny CDN (X-Country-Code)',
					'custom'                    => __( 'Custom header', 'affilinode' ),
				),
				'help'    => __( 'Only enable if the header is set exclusively by the CDN.', 'affilinode' ),
			),
			'geo_header_custom'   => array(
				'section' => 'render',
				'type'    => 'text',
				'label'   => __( 'Name of the custom header', 'affilinode' ),
			),
			'geo_maxmind'         => array(
				'section' => 'render',
				'type'    => 'bool',
				'label'   => __( 'Use the MaxMind database', 'affilinode' ),
				'help'    => __( 'The visitor IP is only looked up locally, not stored and not sent to the API.', 'affilinode' ),
			),
			'maxmind_account'     => array(
				'section' => 'maxmind',
				'scope'   => 'network',
				'type'    => 'text',
				'label'   => __( 'MaxMind account ID', 'affilinode' ),
			),
			'maxmind_key'         => array(
				'section' => 'maxmind',
				'scope'   => 'network',
				'type'    => 'secret',
				'encrypt' => true,
				'label'   => __( 'MaxMind license key', 'affilinode' ),
				'help'    => __( 'Stored encrypted and never shown again.', 'affilinode' ) . $export,
			),
			'tracking_enabled'    => array(
				'section' => 'tracking',
				'type'    => 'bool',
				'label'   => __( 'Report clicks on affiliate links to Matomo', 'affilinode' ),
				'help'    => __( 'Off by default. The plugin does not load Matomo itself, sets no cookies and sends nothing as long as there is no tracker (window._paq or window._mtm). All targets of this section can be switched off programmatically with the filter affilinode_track_clicks.', 'affilinode' ),
			),
			'tracking_target'     => array(
				'section' => 'tracking',
				'type'    => 'select',
				'label'   => __( 'Target', 'affilinode' ),
				'choices' => array(
					'paq'  => 'Matomo JS (_paq)',
					'mtm'  => 'Matomo Tag Manager (_mtm)',
					'both' => __( 'Both', 'affilinode' ),
				),
			),
			'tracking_category'   => array(
				'section' => 'tracking',
				'type'    => 'text',
				'label'   => __( 'Event category', 'affilinode' ),
				'help'    => __( 'Empty = “Affiliate”.', 'affilinode' ),
			),
			'tracking_action'     => array(
				'section' => 'tracking',
				'type'    => 'text',
				'label'   => __( 'Event action (pattern)', 'affilinode' ),
				'help'    => __( 'Empty = “Klick {shop}”. Placeholders: {shop}, {shopType}, {product}, {productId}, {template}, {position}, {list}, {country}.', 'affilinode' ),
			),
			'tracking_name'       => array(
				'section' => 'tracking',
				'type'    => 'text',
				'label'   => __( 'Event name (pattern)', 'affilinode' ),
				'help'    => __( 'Empty = “{product}”.', 'affilinode' ),
			),
			'tracking_value'      => array(
				'section' => 'tracking',
				'type'    => 'select',
				'label'   => __( 'Event value', 'affilinode' ),
				'choices' => array(
					'price' => __( 'Price', 'affilinode' ),
					'none'  => __( 'No value', 'affilinode' ),
				),
				'help'    => __( 'Price of the clicked offer – Matomo: event value; GA4, Google Tag Manager and Umami: value and currency. Not sent if the price is outdated.', 'affilinode' ),
			),
			'tracking_content'    => array(
				'section' => 'tracking',
				'type'    => 'bool',
				'label'   => __( 'Content tracking (impressions)', 'affilinode' ),
				'help'    => __( 'Matomo only. Sets data-track-content, data-content-name, data-content-piece and data-content-target on the boxes.', 'affilinode' ),
			),
			'tracking_ga4'        => array(
				'section' => 'tracking',
				'type'    => 'bool',
				'label'   => __( 'Report clicks to Google Analytics 4 (gtag.js)', 'affilinode' ),
				'help'    => __( 'Off by default. Sends gtag("event", …) with transport_type "beacon" – only if your site already loads gtag.js (window.gtag). Consent and Consent Mode stay with your consent tool. If GA4 runs inside Google Tag Manager, use the Google Tag Manager option instead.', 'affilinode' ),
			),
			'tracking_ga4_event'  => array(
				'section' => 'tracking',
				'type'    => 'text',
				'event'   => 'ga4',
				'label'   => __( 'GA4 event name', 'affilinode' ),
				'help'    => __( 'Empty = “affiliate_click”. Letters, digits and underscores, starting with a letter, at most 40 characters; names starting with google_, ga_ or firebase_ are reserved by Google.', 'affilinode' ),
			),
			'tracking_gtm'        => array(
				'section' => 'tracking',
				'type'    => 'bool',
				'label'   => __( 'Report clicks to Google Tag Manager (dataLayer)', 'affilinode' ),
				'help'    => __( 'Off by default. Pushes an event to window.dataLayer – only if your site already provides it. In Tag Manager, a trigger of type “Custom event” with this name and data layer variables for the parameters pass the click on to GA4 or other tags.', 'affilinode' ),
			),
			'tracking_gtm_event'  => array(
				'section' => 'tracking',
				'type'    => 'text',
				'event'   => 'gtm',
				'label'   => __( 'Tag Manager event name', 'affilinode' ),
				'help'    => __( 'Empty = “affiliate_click”. Letters, digits and _ . : -, at most 100 characters.', 'affilinode' ),
			),
			'tracking_umami'      => array(
				'section' => 'tracking',
				'type'    => 'bool',
				'label'   => __( 'Report clicks to Umami', 'affilinode' ),
				'help'    => __( 'Off by default. Calls umami.track(…) – only if your site already loads the Umami script (window.umami).', 'affilinode' ),
			),
			'tracking_umami_event' => array(
				'section' => 'tracking',
				'type'    => 'text',
				'event'   => 'umami',
				'label'   => __( 'Umami event name', 'affilinode' ),
				'help'    => __( 'Empty = “affiliate_click”. Letters, digits, spaces and _ . : -, at most 50 characters.', 'affilinode' ),
			),
			'go_links'            => array(
				'section' => 'golinks',
				'type'    => 'bool',
				'label'   => __( 'Route affiliate links through your own website', 'affilinode' ),
				'help'    => __( 'Boxes, buttons and text links then point to an address on your site such as /go/samsung-galaxy-s25-otto, which forwards to the affiliate link and counts the click (daily totals per link and post, without bots, link previews and prefetching, without IP or cookie). Results under Reporting → Redirects. Amazon links always stay direct: Amazon does not pay commission for purchases via redirecting links and requires that links visibly lead to Amazon. Some advertisers in other networks forbid redirects too – check their terms. The /go/ addresses are noindex, blocked in robots.txt and never cached. Clear your page cache after switching on.', 'affilinode' ),
			),
			'go_slug'             => array(
				'section' => 'golinks',
				'type'    => 'select',
				'label'   => __( 'Address of the redirects', 'affilinode' ),
				'choices' => array(
					'readable' => __( 'Readable – /go/samsung-galaxy-s25-otto', 'affilinode' ),
					'short'    => __( 'Short – /go/k3', 'affilinode' ),
				),
				'help'    => __( 'Both forms keep working when you switch, so existing links never break.', 'affilinode' ),
			),
			'product_pages'       => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Enable product pages', 'affilinode' ),
				'help'    => __( 'Creates the post type “Product pages”: one page per product with images, description and offers. After switching on or off, save the permalinks once.', 'affilinode' ),
			),
			'content_push'        => array(
				'section' => 'content',
				'type'    => 'bool',
				'label'   => __( 'Send posts to affilinode for “Related to this article”', 'affilinode' ),
				'help'    => __( 'When you publish or update a public post, its title, address and text (without HTML and shortcodes, shortened) are sent to affilinode – deleted, unpublished or password-protected posts are reported as removed. affilinode analyses each version once and suggests matching products in the context box and in [affilinode_context]. Privacy: the post texts are processed by affilinode (with Contextual Ads+ by affilinode’s own language model, no third parties); no visitor data is sent.', 'affilinode' ),
			),
			'product_pages_auto'  => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Create a product page for every product automatically', 'affilinode' ),
				'help'    => __( 'Every hour the plugin checks the affilinode catalogue and creates a page for each active product that has none yet – large catalogues are worked through over several runs. Title and excerpt come from affilinode; pages that exist are never changed. Pages you delete are not created again. If a product is deleted in affilinode, its published page is set to draft.', 'affilinode' ),
			),
			'product_pages_status' => array(
				'section' => 'products',
				'type'    => 'select',
				'label'   => __( 'Status of new product pages', 'affilinode' ),
				'choices' => array(
					'draft'   => __( 'Draft – you review and publish them', 'affilinode' ),
					'publish' => __( 'Published – online right away', 'affilinode' ),
				),
				'help'    => __( 'Only applies to pages created automatically. Published pages appear in search engines, sitemaps and feeds immediately, and plugins that react to new posts (newsletters, social media) see them too.', 'affilinode' ),
			),
			'product_slug'        => array(
				'section' => 'products',
				'type'    => 'text',
				'label'   => __( 'Address', 'affilinode' ),
				'help'    => __( 'Part of the URL before the product name, default “produkt” (i.e. /produkt/example/).', 'affilinode' ),
			),
			'product_archive_slug' => array(
				'section' => 'products',
				'type'    => 'text',
				'label'   => __( 'Overview page (optional)', 'affilinode' ),
				'help'    => __( 'Address of an overview of all product pages, e.g. “produkte”. Empty = no overview.', 'affilinode' ),
			),
			'product_description' => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show description', 'affilinode' ),
				'help'    => __( 'Description and pros and cons from affilinode as their own section below the box (the box then has no “Learn more”).', 'affilinode' ),
			),
			'product_offers'      => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show offers', 'affilinode' ),
				'help'    => __( 'Price comparison with up to ten offers below your own text, sorted by price.', 'affilinode' ),
			),
			'product_specs'       => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show technical data', 'affilinode' ),
				'help'    => __( 'The data sheet as a table per group below the price comparison.', 'affilinode' ),
			),
			'product_history'     => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show price history', 'affilinode' ),
				'help'    => __( 'Additionally the price chart of the last 90 days.', 'affilinode' ),
			),
			'product_spare_parts' => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show spare parts', 'affilinode' ),
				'help'    => __( 'Matching spare parts in the product box, grouped by type.', 'affilinode' ),
			),
			'product_variants'    => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show variant picker', 'affilinode' ),
				'help'    => __( 'Switch colour, storage and the like directly on the product page.', 'affilinode' ),
			),
			'product_faq'         => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Show FAQ', 'affilinode' ),
				'help'    => __( 'Frequently asked questions from the data sheet below the technical data (e.g. “Galaxy A55: NFC?” – “Yes, according to the data sheet.”). Every answer is a value from the data sheet; nothing is made up. Also available anywhere as [affilinode_faq id="…"].', 'affilinode' ),
			),
			'faq_schema'          => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'FAQ as structured data', 'affilinode' ),
				'help'    => __( 'Adds the questions as schema.org FAQPage (one per page). Requires the structured data under Layout. Per shortcode: schema="0" or schema="1".', 'affilinode' ),
			),
			'seo_breadcrumbs'     => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Breadcrumbs along the categories', 'affilinode' ),
				'help'    => __( 'Product pages and category hubs get breadcrumbs such as Home › Categories › Electronics › Smartphones. With Yoast SEO or Rank Math the categories are added to their breadcrumbs (no second markup); without an SEO plugin the plugin outputs its own BreadcrumbList. Visible with [affilinode_breadcrumbs]. Categories only appear when a page for the category hubs is selected.', 'affilinode' ),
			),
			'product_related'     => array(
				'section' => 'products',
				'type'    => 'bool',
				'label'   => __( 'Link related product pages', 'affilinode' ),
				'help'    => __( 'At the end of a product page: links to the product pages of alternatives, accessories and spare parts and of further products in the same category – only to published product pages of this website.', 'affilinode' ),
			),
			'category_hub_page'   => array(
				'section' => 'products',
				'type'    => 'page',
				'label'   => __( 'Page for the category hubs', 'affilinode' ),
				'help'    => __( 'A published page (e.g. “Categories”) shows an overview of all categories; below it each category gets its own hub with subcategories, best in category, search with filters and its product pages – e.g. /categories/smartphone/. Cross-links between categories always point to the main location. The hubs appear in the sitemap of WordPress, Yoast SEO or Rank Math.', 'affilinode' ),
			),
			'versus_page'         => array(
				'section' => 'products',
				'type'    => 'page',
				'label'   => __( 'Page for “A vs B” comparisons', 'affilinode' ),
				'help'    => __( 'A published page (e.g. “Comparison”, not the page of the category hubs): below it each pair from “Comparison pairs” gets its own page with the box “A vs B” – e.g. /comparison/galaxy-a55-vs-pixel-8a/ – with canonical, breadcrumbs along the category hubs and an entry in the sitemap. The page itself lists all comparisons by category; category hubs list the comparisons of their category.', 'affilinode' ),
			),
			'versus_pairs'        => array(
				'section' => 'products',
				'type'    => 'pairs',
				'label'   => __( 'Comparison pairs', 'affilinode' ),
				'help'    => __( 'One comparison per line: two or three product IDs (affilinode ID, asin:…, gtin:…) separated by commas or “vs”, optionally followed by “| own-address”. Only these pairs get a page. The address is made from the product titles. Verdicts only come from data sheet values.', 'affilinode' ),
			),
			'atkp_compat'         => array(
				'section' => 'compat',
				'type'    => 'select',
				'label'   => __( 'Affiliate Toolkit shortcodes', 'affilinode' ),
				'choices' => array(
					'auto' => __( 'Automatic (on if Affiliate Toolkit data is detected)', 'affilinode' ),
					'on'   => __( 'On', 'affilinode' ),
					'off'  => __( 'Off', 'affilinode' ),
				),
				'help'    => __( '[atkp_product], [atkp_list], [atkp], the blocks and the widget of the Affiliate Toolkit are only taken over when Affiliate Toolkit itself is not active.', 'affilinode' ),
			),
			'aawp_compat'         => array(
				'section' => 'compat',
				'type'    => 'select',
				'label'   => __( 'AAWP shortcodes', 'affilinode' ),
				'choices' => array(
					'auto' => __( 'Automatic (on if AAWP content is detected)', 'affilinode' ),
					'on'   => __( 'On', 'affilinode' ),
					'off'  => __( 'Off', 'affilinode' ),
				),
				'help'    => __( '[amazon box|link|fields|table] and AAWP blocks are only taken over when AAWP itself is not active.', 'affilinode' ),
			),
			'affiliatetheme_compat' => array(
				'section' => 'compat',
				'type'    => 'select',
				'label'   => __( 'AffiliateTheme shortcodes', 'affilinode' ),
				'choices' => array(
					'auto' => __( 'Automatic (on if AffiliateTheme products are detected)', 'affilinode' ),
					'on'   => __( 'On', 'affilinode' ),
					'off'  => __( 'Off', 'affilinode' ),
				),
				'help'    => __( '[produkte], [produktvergleich], [preisvergleich], [infobox] and [price] are only taken over when AffiliateTheme is not the active theme.', 'affilinode' ),
			),
			'lasso_compat'        => array(
				'section' => 'compat',
				'type'    => 'select',
				'label'   => __( 'Lasso shortcodes', 'affilinode' ),
				'choices' => array(
					'auto' => __( 'Automatic (on if Lasso content is detected)', 'affilinode' ),
					'on'   => __( 'On', 'affilinode' ),
					'off'  => __( 'Off', 'affilinode' ),
				),
				'help'    => __( '[lasso …] and Lasso blocks are only taken over when Lasso itself is not active. Amazon products become affilinode boxes; links to other shops stay links with the same target.', 'affilinode' ),
			),
			'amalinks_compat'     => array(
				'section' => 'compat',
				'type'    => 'select',
				'label'   => __( 'AmaLinks Pro shortcodes', 'affilinode' ),
				'choices' => array(
					'auto' => __( 'Automatic (on if AmaLinks Pro content is detected)', 'affilinode' ),
					'on'   => __( 'On', 'affilinode' ),
					'off'  => __( 'Off', 'affilinode' ),
				),
				'help'    => __( '[amalinkspro …] is only taken over when AmaLinks Pro itself is not active.', 'affilinode' ),
			),
			'asa_compat'          => array(
				'section' => 'compat',
				'type'    => 'select',
				'label'   => __( 'AmazonSimpleAdmin (ASA1/ASA2) shortcodes', 'affilinode' ),
				'choices' => array(
					'auto' => __( 'Automatic (on if ASA content is detected)', 'affilinode' ),
					'on'   => __( 'On', 'affilinode' ),
					'off'  => __( 'Off', 'affilinode' ),
				),
				'help'    => __( '[asa]ASIN[/asa] and [asa2]ASIN[/asa2] are only taken over when the respective plugin is not active.', 'affilinode' ),
			),
			'legacy_shortcodes'   => array(
				'section' => 'compat',
				'type'    => 'bool',
				'label'   => __( 'Keep supporting the old [ac_…] shortcodes', 'affilinode' ),
				'help'    => __( 'Up to version 0.29 the shortcodes were called [ac_product], [ac_list] and so on. Posts that still contain them keep working while this is on. New content uses [affilinode_product], [affilinode_list] and so on. Only switch this off when no post uses the old names any more, or when another plugin needs them.', 'affilinode' ),
			),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function sections(): array {
		return array(
			'api'      => __( 'API access', 'affilinode' ),
			'cache'    => __( 'Cache & performance', 'affilinode' ),
			'display'  => __( 'Layout', 'affilinode' ),
			'notice'   => __( 'Affiliate disclosure', 'affilinode' ),
			'language' => __( 'Languages & countries', 'affilinode' ),
			'render'   => __( 'Loading & geolocation', 'affilinode' ),
			'maxmind'  => __( 'MaxMind GeoLite2', 'affilinode' ),
			'tracking' => __( 'Analytics click tracking', 'affilinode' ),
			'abtest'   => __( 'A/B test', 'affilinode' ),
			'golinks'  => __( 'Own redirects', 'affilinode' ),
			'checks'   => __( 'Post check & weekly report', 'affilinode' ),
			'products' => __( 'Product pages', 'affilinode' ),
			'content'  => __( 'Related to this article', 'affilinode' ),
			'alerts'   => __( 'Price alerts', 'affilinode' ),
			'compat'   => __( 'Compatibility', 'affilinode' ),
		);
	}

	/**
	 * Effektive Einstellungen der aktuellen Site.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$blog = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
		if ( ! isset( self::$resolved[ $blog ] ) ) {
			$site = self::stored( get_option( self::OPTION, array() ) );
			if ( is_multisite() ) {
				$site = array_diff_key( $site, self::network_only() );
			}
			self::$resolved[ $blog ] = array_merge( self::network(), $site );
		}
		return self::$resolved[ $blog ];
	}

	public static function get( string $key ): mixed {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Werden Klicks auf Affiliate-Links an ein Analytics-Ziel gemeldet (Matomo, GA4, GTM, Umami)?
	 *
	 * Mindestens ein Ziel im Abschnitt „Klick-Tracking an Analytics“ ist an, programmatisch abschaltbar.
	 * Dann tragen die Links die Tracking-Daten (data-acp-track) und track.js wird geladen.
	 */
	public static function track_clicks(): bool {
		/**
		 * Meldung von Affiliate-Klicks an Analytics-Dienste (alle Ziele) an- oder abschalten.
		 *
		 * @param bool $on Mindestens ein Ziel ist eingeschaltet.
		 */
		return (bool) Hooks::filter( 'track_clicks', array() !== self::analytics_targets() );
	}

	/**
	 * Eingeschaltete Analytics-Ziele (Schlüssel aus ANALYTICS), ohne den Filter affilinode_track_clicks.
	 *
	 * @return string[]
	 */
	public static function analytics_targets(): array {
		return array_keys( array_filter( self::ANALYTICS, static fn( string $key ): bool => (bool) self::get( $key ) ) );
	}

	/**
	 * Ereignisname eines Ziels (ga4, gtm, umami): eigener Name aus den Einstellungen oder „affiliate_click“.
	 */
	public static function analytics_event( string $target ): string {
		$name = self::event_name( $target, (string) self::get( 'tracking_' . $target . '_event' ) );
		return '' !== $name ? $name : self::ANALYTICS_EVENT;
	}

	/**
	 * Ereignisname prüfen – '' wenn ungültig (dann gilt der Standard).
	 *
	 * GA4: Buchstaben, Ziffern, Unterstrich, vorn ein Buchstabe, höchstens 40 Zeichen, nicht google_/ga_/firebase_
	 * (von Google reserviert). GTM: höchstens 100 Zeichen aus A–Z, 0–9 und _ . : -. Umami: höchstens 50 Zeichen
	 * (Grenze von Umami), zusätzlich Leerzeichen. Dieselben Regeln gelten in embed.js (data-analytics-event).
	 */
	public static function event_name( string $target, string $value ): string {
		$value = trim( $value );
		$ok    = match ( $target ) {
			'ga4'   => (bool) preg_match( '/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $value ) && ! preg_match( '/^(google_|ga_|firebase_)/i', $value ),
			'gtm'   => (bool) preg_match( '/^[A-Za-z0-9_.:-]{1,100}$/', $value ),
			'umami' => (bool) preg_match( '/^[A-Za-z0-9_][A-Za-z0-9_ .:-]{0,49}$/', $value ),
			default => false,
		};
		return $ok ? $value : '';
	}

	/**
	 * Ist eine Matomo-Einbindung erkennbar? Bestimmt nur den Standard der Einstellung,
	 * eine einmal gespeicherte Einstellung gilt immer.
	 */
	public static function matomo_detected(): bool {
		// defaults() wird oft aufgerufen; die Suche nach der Klasse nur einmal (Autoloader).
		static $found = null;
		$found ??= defined( 'MATOMO_ANALYTICS_FILE' )   // Matomo for WordPress.
			|| defined( 'WP_MATOMO_VERSION' )
			|| class_exists( '\WP_Piwik' );            // WP-Matomo (WP-Piwik).

		/**
		 * Erkennung der Matomo-Einbindung überschreiben (z. B. Einbindung über das Theme oder einen Tag-Manager).
		 *
		 * @param bool $found Automatisch erkannt.
		 */
		return function_exists( 'apply_filters' ) ? (bool) Hooks::filter( 'matomo_detected', $found ) : $found;
	}

	/**
	 * Netzwerk-Werte inkl. Standards (ohne Multisite: nur Standards).
	 *
	 * @return array<string, mixed>
	 */
	public static function network(): array {
		$values = self::defaults();
		if ( is_multisite() ) {
			$values = array_merge( $values, self::stored( get_site_option( self::OPTION, array() ) ) );
		}
		return $values;
	}

	/**
	 * Schlüssel, die in Multisite nur netzwerkweit gelten.
	 *
	 * @return array<string, true>
	 */
	public static function network_only(): array {
		$keys = array();
		foreach ( self::fields() as $key => $field ) {
			if ( 'network' === ( $field['scope'] ?? '' ) ) {
				$keys[ $key ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Gespeicherte Rohwerte auf bekannte Schlüssel beschränken.
	 *
	 * @param mixed $raw Optionswert.
	 * @return array<string, mixed>
	 */
	public static function stored( $raw ): array {
		return is_array( $raw ) ? array_intersect_key( $raw, self::defaults() ) : array();
	}

	public static function flush(): void {
		self::$resolved = array();
	}

	/**
	 * Einzelwert bereinigen.
	 *
	 * @param string $key   Feldschlüssel.
	 * @param mixed  $value Rohwert aus dem Formular.
	 */
	public static function sanitize( string $key, $value ): mixed {
		$field   = self::fields()[ $key ] ?? array( 'type' => 'text' );
		$default = self::defaults()[ $key ] ?? '';

		if ( 'countrymap' === $field['type'] ) {
			$map = array();
			foreach ( (array) $value as $locale => $country ) {
				$locale  = preg_replace( '/[^A-Za-z_]/', '', (string) $locale );
				$country = strtoupper( trim( (string) $country ) );
				if ( '' !== $locale && preg_match( '/^[A-Z]{2}$/', $country ) ) {
					$map[ $locale ] = $country;
				}
			}
			return $map;
		}

		// Farbe mit „Automatisch“ (Formular: [auto] und [color]; gespeichert '' oder #hex)
		if ( 'color_auto' === $field['type'] ) {
			if ( is_array( $value ) ) {
				$value = ! empty( $value['auto'] ) ? '' : ( $value['color'] ?? '' );
			}
			return is_scalar( $value ) ? ( self::hex( trim( (string) $value ) ) ?? '' ) : '';
		}

		$value = is_scalar( $value ) ? trim( (string) $value ) : '';

		// Ereignisname eines Analytics-Ziels: Ungültiges fällt weg, dann gilt „affiliate_click“
		if ( ! empty( $field['event'] ) ) {
			return self::event_name( (string) $field['event'], $value );
		}

		switch ( $field['type'] ) {
			case 'url':
				return untrailingslashit( esc_url_raw( $value, array( 'https', 'http' ) ) );
			case 'secret':
				$value = sanitize_text_field( $value );
				return ! empty( $field['encrypt'] ) && '' !== $value ? self::encrypt( $value ) : $value;
			case 'bool':
				return '' !== $value && '0' !== $value;
			case 'int':
				return max( (int) $field['min'], min( (int) $field['max'], (int) $value ) );
			case 'page':
				// Eine Seite (Beitragstyp page) dieser Website; alles andere = keine (#116)
				$value = max( 0, (int) $value );
				return $value > 0 && function_exists( 'get_post_type' ) && 'page' === get_post_type( $value ) ? $value : 0;
			case 'decimal':
				// Komma oder Punkt; leer bzw. keine Zahl = Standard (#112)
				$value = str_replace( ',', '.', $value );
				return round( max( (float) $field['min'], min( (float) $field['max'], is_numeric( $value ) ? (float) $value : (float) $default ) ), 2 );
			case 'country':
				$value = strtoupper( $value );
				return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : $default;
			case 'countries':
				return implode( ', ', self::country_list( $value ) );
			case 'select':
				return array_key_exists( $value, $field['choices'] ) ? $value : $default;
			case 'color':
				return self::hex( $value ) ?? $default;
			case 'textarea':
				return trim( wp_kses( $value, self::KSES ) );
			case 'pairs':
				// Vergleichspaare (#132): je gültigem Paar eine Zeile, Ungültiges fällt weg
				return VersusPages::clean( $value );
		}
		return sanitize_text_field( $value );
	}

	/**
	 * Darf der angemeldete Nutzer dieses Feld ändern? Felder mit 'capability' brauchen alle genannten
	 * Rechte zusätzlich zum Zugriff auf die Einstellungen; ohne sie bleibt der gespeicherte Wert.
	 *
	 * @param array<string, mixed> $field Felddefinition.
	 */
	public static function may_edit( array $field ): bool {
		foreach ( (array) ( $field['capability'] ?? array() ) as $cap ) {
			if ( ! current_user_can( (string) $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * „DE, at ,CH“ → ['DE','AT','CH'].
	 *
	 * @return string[]
	 */
	public static function country_list( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', strtoupper( $raw ), -1, PREG_SPLIT_NO_EMPTY ) as $code ) {
			if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
				$out[ $code ] = $code;
			}
		}
		return array_values( $out );
	}

	/**
	 * Hex-Farbe validieren (#rgb oder #rrggbb), ohne WP-Abhängigkeit.
	 */
	public static function hex( string $value ): ?string {
		return preg_match( '/^#([0-9a-f]{3}){1,2}$/i', $value ) ? strtolower( $value ) : null;
	}

	/**
	 * Geheimnis verschlüsseln (libsodium, in WordPress immer verfügbar über sodium_compat).
	 */
	public static function encrypt( string $plain ): string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'wp_salt' ) ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'enc:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::secret_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function decrypt( string $stored ): string {
		if ( ! str_starts_with( $stored, 'enc:' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) || ! function_exists( 'wp_salt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::secret_key() );
		return false === $plain ? '' : $plain;
	}

	/**
	 * API-Schlüssel im Klartext (#149) – die einzige Stelle, an der er gelesen wird.
	 *
	 * Gespeichert ist er verschlüsselt („enc:…“). Ein Klartext von vor #149 gilt weiter, bis Upgrade ihn verschlüsselt
	 * (siehe encrypt_api_key()). Lässt er sich nicht entschlüsseln (Salt geändert), gilt er als nicht gesetzt –
	 * api_key_unreadable() meldet das, Admin zeigt dann einen Hinweis.
	 *
	 * @param array<string, mixed>|null $settings Einstellungen (Standard: die effektiven der aktuellen Site).
	 */
	public static function api_key( ?array $settings = null ): string {
		$settings ??= self::all();
		return self::plain_secret( 'api_key', is_scalar( $settings['api_key'] ?? '' ) ? (string) ( $settings['api_key'] ?? '' ) : '' );
	}

	/**
	 * Ist ein API-Schlüssel gespeichert, der sich nicht mehr entschlüsseln lässt (z. B. nach neuen Salts in wp-config.php)?
	 *
	 * @param array<string, mixed>|null $settings Einstellungen (Standard: die effektiven der aktuellen Site).
	 */
	public static function api_key_unreadable( ?array $settings = null ): bool {
		$settings ??= self::all();
		$stored     = is_scalar( $settings['api_key'] ?? '' ) ? (string) ( $settings['api_key'] ?? '' ) : '';
		if ( ! function_exists( 'wp_salt' ) ) {
			return false; // Zu früh (vor pluggable.php): nichts behaupten.
		}
		return str_starts_with( $stored, 'enc:' ) && '' === self::plain_secret( 'api_key', $stored );
	}

	/**
	 * Gespeichertes Geheimnis im Klartext: verschlüsselte Felder entschlüsselt (sonst ''), der API-Schlüssel auch noch
	 * als Klartext von vor #149.
	 */
	public static function plain_secret( string $key, string $stored ): string {
		if ( 'api_key' === $key ) {
			if ( ! str_starts_with( $stored, 'enc:' ) ) {
				return $stored;
			}
		} elseif ( empty( self::fields()[ $key ]['encrypt'] ) ) {
			return $stored;
		}
		// wp_salt() (pluggable.php) gibt es erst nach dem Laden aller Plugins: früher gilt das Geheimnis als noch nicht lesbar
		// (nicht gesetzt), ohne es zu merken – sonst endet jeder Aufruf beim Start des Plugins in einem Fatal Error (Multisite).
		if ( ! function_exists( 'wp_salt' ) ) {
			return '';
		}
		// Entschlüsselt wird oft (jeder Client, Cache-Generation) – einmal pro Wert und Schlüssel genügt.
		static $plain = array();
		$id           = self::secret_key() . $stored;
		if ( ! isset( $plain[ $id ] ) ) {
			if ( count( $plain ) > 20 ) {
				$plain = array();
			}
			$plain[ $id ] = self::decrypt( $stored );
		}
		return $plain[ $id ];
	}

	/**
	 * Klartext-API-Schlüssel in einem gespeicherten Optionswert verschlüsseln (Upgrade, #149).
	 *
	 * @param mixed $raw Optionswert (Site oder Netzwerk).
	 * @return array<string, mixed>|null Neuer Wert oder null, wenn nichts zu tun ist.
	 */
	public static function encrypt_api_key( $raw ): ?array {
		if ( ! is_array( $raw ) || ! isset( $raw['api_key'] ) || ! is_string( $raw['api_key'] ) ) {
			return null;
		}
		$plain = trim( $raw['api_key'] );
		if ( '' === $plain || str_starts_with( $plain, 'enc:' ) ) {
			return null;
		}
		$encrypted = self::encrypt( $plain );
		// Ohne libsodium bliebe nur '' – dann lieber Klartext als ein verlorener Schlüssel.
		if ( '' === $encrypted || $plain !== self::decrypt( $encrypted ) ) {
			return null;
		}
		$raw['api_key'] = $encrypted;
		return $raw;
	}

	/** Schlüssel für gespeicherte Geheimnisse. Der Zusatz „affiliate-central“ bleibt: sonst ließen sie sich nicht mehr entschlüsseln. */
	private static function secret_key(): string {
		return hash( 'sha256', wp_salt( 'secure_auth' ) . '|affiliate-central', true );
	}

	/**
	 * Cache-Generation: ändert sich bei neuem API-Zugang oder „Cache leeren“.
	 *
	 * @param array<string, mixed> $settings Effektive Einstellungen.
	 */
	public static function cache_generation( array $settings ): string {
		$gen = (int) get_option( self::CACHE_GEN, 0 ) . '.' . ( is_multisite() ? (int) get_site_option( self::CACHE_GEN, 0 ) : 0 );
		// Blog-ID mit in den Schlüssel: Unterseiten eines Netzwerks teilen sich den API-Schlüssel, bekommen
		// aber eigene Tracking-IDs (Header X-AC-Blog) – ihre Antworten dürfen sich nie vermischen.
		$blog = is_multisite() && function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		// Klartext-Schlüssel (#149): Die Verschlüsselung ändert so keine Cache-Schlüssel, ein neuer Nonce beim Speichern auch nicht.
		return substr( md5( Upstream::url() . '|' . self::api_key( $settings ) . '|' . ( $settings['demo_mode'] ? 'demo' : '' ) . '|' . $gen . '|' . $blog ), 0, 10 );
	}
}
