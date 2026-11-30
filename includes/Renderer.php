<?php
/**
 * Findet und rendert Templates (im Theme überschreibbar unter {theme}/affilinode/{name}.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	/**
	 * @param string $dir    Verzeichnis der Plugin-Templates (mit abschließendem Slash).
	 * @param string $scheme Farbschema light|dark|auto.
	 */
	public function __construct( private string $dir, private string $scheme = 'light' ) {}

	/**
	 * Vollständige Darstellung inklusive Wrapper `.acp`.
	 *
	 * @param string $name Template-Name ohne .php, z. B. product-box.
	 * @param array  $vars Template-Variablen.
	 * @param bool   $inline Inline-Wrapper (span) für Buttons im Fließtext.
	 */
	public function render( string $name, array $vars, bool $inline = false ): string {
		$html = $this->capture( $name, $vars );
		if ( '' === trim( $html ) ) {
			return '';
		}
		$tag     = $inline ? 'span' : 'div';
		$classes = 'acp acp--' . $this->scheme . ' acp-t-' . str_replace( '/', '-', $name ) . ( $inline ? ' acp--inline' : '' );
		return '<' . $tag . ' class="' . esc_attr( $classes ) . '">' . $html . '</' . $tag . '>';
	}

	/** Farbschema light|dark|auto. */
	public function scheme(): string {
		return $this->scheme;
	}

	/**
	 * Template direkt ausgeben (für Partials innerhalb von Templates). Das Template schreibt selbst in die
	 * Ausgabe und escaped jeden Wert beim echo; hier wird nichts zwischengespeichert und erneut ausgegeben.
	 *
	 * @param string $name Template-Name, z. B. partials/rating.
	 * @param array  $vars Template-Variablen.
	 */
	public function part( string $name, array $vars = array() ): void {
		$custom = $this->custom( $name, $vars );
		if ( null !== $custom ) {
			echo wp_kses( $custom, CustomTemplates::allowed_html(), View::protocols() ); // Zweite Sicherung: dieselbe Allowlist wie in CustomTemplates::render_for().
			return;
		}
		$file = $this->locate( $name );
		if ( '' === $file ) {
			return;
		}
		$vars['renderer'] = $this;
		self::load( $file, $vars );
	}

	public function capture( string $name, array $vars ): string {
		$custom = $this->custom( $name, $vars );
		if ( null !== $custom ) {
			return $custom;
		}
		$file = $this->locate( $name );
		if ( '' === $file ) {
			return '';
		}
		$vars['renderer'] = $this;
		ob_start();
		self::load( $file, $vars );
		return (string) ob_get_clean();
	}

	/**
	 * Eigene Vorlage aus dem Backend (#79) an Stelle einer Produktdarstellung (Box, Karte, Zeile): Der Shortcode setzt
	 * ctx['custom'] (template="custom:<slug>"); Listen reichen den Kontext an ihre Einträge weiter. null = eingebautes
	 * Template (bzw. Überschreibung im Theme).
	 *
	 * @param array $vars Template-Variablen.
	 */
	private function custom( string $name, array $vars ): ?string {
		$slug = (string) ( $vars['ctx']['custom'] ?? '' );
		if ( '' === $slug || ! in_array( $name, CustomTemplates::REPLACES, true ) ) {
			return null;
		}
		return CustomTemplates::render_for( $slug, $vars, $this );
	}

	/**
	 * Template einbinden. Alle Werte stehen im Template als `$args` bereit (wie bei get_template_part()).
	 *
	 * Ohne extract(): Damit bestehende Templates und Überschreibungen im Theme ({theme}/affilinode/…)
	 * weiter funktionieren, werden die bekannten Template-Variablen zusätzlich einzeln gesetzt. Nicht
	 * übergebene Variablen sind null – `isset()`, `empty()` und `??` verhalten sich wie bisher.
	 *
	 * @param string $acp_template Pfad des Templates (aus locate()).
	 * @param array  $args         Template-Variablen.
	 */
	private static function load( string $acp_template, array $args ): void {
		// Gemeinsam.
		$renderer = $args['renderer'] ?? null;
		$ctx      = $args['ctx'] ?? null;
		$item     = $args['item'] ?? null;
		$offer    = $args['offer'] ?? null;
		$offers   = $args['offers'] ?? null;
		$product  = $args['product'] ?? null;
		$label    = $args['label'] ?? null;
		$class    = $args['class'] ?? null;
		$title    = $args['title'] ?? null;
		$columns  = $args['columns'] ?? null;
		// Listen, Ersatzteile, Vergleich, Tarife.
		$list       = $args['list'] ?? null;
		$entries    = $args['entries'] ?? null;
		$entry      = $args['entry'] ?? null;
		$layout     = $args['layout'] ?? null;
		$row        = $args['row'] ?? null;
		$rows       = $args['rows'] ?? null;
		$ranking    = $args['ranking'] ?? null;
		$show_title = $args['show_title'] ?? null;
		$in_list    = $args['in_list'] ?? null;
		$device     = $args['device'] ?? null;
		$sections   = $args['sections'] ?? null;
		$spares     = $args['spares'] ?? null;
		$groups     = $args['groups'] ?? null;
		$summary    = $args['summary'] ?? null;
		$sources    = $args['sources'] ?? null;
		$table      = $args['table'] ?? null;
		$tariffs    = $args['tariffs'] ?? null;
		$view       = $args['view'] ?? null; // Ansicht der Tarifbox: full | compact | details
		// Vergleichstabelle: hervorgehobene Spalte und ihr Badge (compare.php, compare-table.php).
		$highlight = $args['highlight'] ?? null;
		$badge     = $args['badge'] ?? null;
		// Partials.
		$inline    = $args['inline'] ?? null;
		$compact   = $args['compact'] ?? null;
		$limit     = $args['limit'] ?? null;
		$thumbs    = $args['thumbs'] ?? null;
		$sizes     = $args['sizes'] ?? null;
		$pros_cons = $args['pros_cons'] ?? null;
		$switcher  = $args['switcher'] ?? null;
		$kind      = $args['kind'] ?? null;
		$scheme    = $args['scheme'] ?? null;
		// Preisverlauf, Preisalarm, Vergleichswähler, Tarifrechner.
		$chart    = $args['chart'] ?? null;
		$config   = $args['config'] ?? null;
		$current  = $args['current'] ?? null;
		$suggest  = $args['suggest'] ?? null;
		$notice   = $args['notice'] ?? null;
		$privacy  = $args['privacy'] ?? null;
		// „Wieder verfügbar“ (#129): Produkt gerade lieferbar, unter der Produktbox
		$available = $args['available'] ?? null;
		$below     = $args['below'] ?? null;
		$calc     = $args['calc'] ?? null;
		$fields   = $args['fields'] ?? null;
		$provider = $args['provider'] ?? null;
		$category = $args['category'] ?? null;
		$texts    = $args['texts'] ?? null;
		// Testbewertung (rating.php, Rating::model()).
		$review = $args['review'] ?? null;
		// Produktsuche (search.php, Boxes\SearchBox::render()).
		$uid    = $args['uid'] ?? null;
		$state  = $args['state'] ?? null;
		$keep   = $args['keep'] ?? null;
		$reset  = $args['reset'] ?? null;
		$facets = $args['facets'] ?? null;
		$type   = $args['type'] ?? null;
		$total  = $args['total'] ?? null;
		$page   = $args['page'] ?? null;
		$pages  = $args['pages'] ?? null;
		$last   = $args['last'] ?? null;
		$sorts  = $args['sorts'] ?? null;
		$sort   = $args['sort'] ?? null;
		$failed = $args['failed'] ?? null;
		$active = $args['active'] ?? null;
		// Kompatibilitäts-Check (compat.php, Boxes\CompatBox::render()).
		$compat = $args['compat'] ?? null;
		// Produktberater (advisor.php, Boxes\AdvisorBox::render()).
		$advisor   = $args['advisor'] ?? null;
		$questions = $args['questions'] ?? null;
		$answers   = $args['answers'] ?? null;
		$share     = $args['share'] ?? null;
		$result    = $args['result'] ?? null;
		// Alternativen (alternatives.php, Boxes\AlternativesBox::render()): Ebene der Überschrift.
		$heading = $args['heading'] ?? null;
		// Bester in der Kategorie (top.php, Boxes\RankingBox::render()).
		$top = $args['top'] ?? null;
		// Auf einen Blick (glance.php, Boxes\GlanceBox::render()).
		$glance = $args['glance'] ?? null;
		// Preis-Leistungs-Diagramm (scatter.php, Boxes\ScatterBox::render()).
		$scatter = $args['scatter'] ?? null;
		// Karussell (list.php, partials list-carousel.php, #80): Sekunden je automatischem Wechsel, 0 = aus.
		$autoplay = $args['autoplay'] ?? null;
		// Folgekosten (energy.php, Boxes\EnergyBox::render()).
		$energy = $args['energy'] ?? null;
		// Gutscheine (coupons.php, Boxes\CouponsBox::render()).
		$coupons = $args['coupons'] ?? null;
		// Bannerbox (banner.php, Boxes\BannerBox::render(), #170).
		$banner = $args['banner'] ?? null;
		// „Shop my Look“ (look.php, Boxes\LookBox::render(), #172).
		$look = $args['look'] ?? null;
		// Packungsgrößen (packs.php, Boxes\PacksBox::render()).
		$packs = $args['packs'] ?? null;
		// „A vs B“ (versus.php, Boxes\VersusBox::render()): Versus::model() und fertige FAQ.
		$versus = $args['versus'] ?? null;
		$faq    = $args['faq'] ?? null;
		// Fakten-Boxen (software.php, support.php, buytime.php, seals.php; Boxes\FactsBox) und Reise-Boxen (packing.php,
		// trip-plan.php; Boxes\PackingBox, Boxes\TripPlanBox).
		$facts   = $args['facts'] ?? null;
		$packing = $args['packing'] ?? null;
		$trip    = $args['trip'] ?? null;

		include $acp_template;
	}

	/**
	 * Theme (Child vor Parent) → Plugin; Filter `affilinode_template_path`.
	 *
	 * Im Theme zuerst `affilinode/`, dann der Ordner bis 0.29 `affiliate-central/` (bestehende Überschreibungen).
	 */
	public function locate( string $name ): string {
		$name = preg_replace( '/[^a-z0-9\/_-]/', '', strtolower( $name ) );
		$file = locate_template( array( 'affilinode/' . $name . '.php', 'affiliate-central/' . $name . '.php' ) );
		if ( ! $file ) {
			$file = $this->dir . $name . '.php';
		}
		$file = (string) Hooks::filter( 'template_path', $file, $name );
		return is_readable( $file ) ? $file : '';
	}
}
