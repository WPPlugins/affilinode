<?php
/**
 * Eigene Box-Vorlagen aus dem Backend (#79): speichern, auswählen, ausgeben.
 *
 * Vorlagen stehen in der Option affilinode_templates (je Site): Name, Art (box, card, row), Quelltext in der Platzhalter-
 * Sprache (TemplateLanguage). Es gibt weder eigenes CSS noch HTML ohne Filter: Die Ausgabe läuft immer durch wp_kses mit
 * fester Allowlist (kein Skript, keine Ereignis-Attribute, kein style-Attribut, kein <style>); Gestaltung über die Klassen der
 * Boxen, das Theme bzw. „Zusätzliches CSS“ im Customizer.
 * Ausgewählt werden sie im Shortcode bzw. Block mit template="custom:<slug>" – bei [affilinode_product],
 * [affilinode_products], [affilinode_list], [affilinode_amazon_list], [affilinode_deals] und [affilinode_context].
 * Die Mini-Karte an Textlinks (#80) baut link-preview.js im Browser aus Daten-Attributen; eine Vorlage aus HTML
 * passt dort nicht hinein – sie bleibt fest.
 *
 * Ausgabe (render_for(), aufgerufen vom Renderer an Stelle von product-box/-card/-horizontal/-compact):
 * 1. Daten des Produkts (data()): Texte escaped, Helfer (Button, Bild, Sterne, Preis, Hinweis …) als TemplateHtml,
 *    Affiliate-Links nur über {{{button}}} bzw. <a {{{link_attrs}}}> – es gibt keine Variable mit der rohen
 *    Affiliate-URL. So greifen Tracking-ID, Sub-IDs, /go/-Weiterleitung, Amazon-Warenkorb und Klickzählung immer.
 * 2. Vorlage ausgeben (TemplateLanguage::render()), dann wp_kses mit erweiterter Allowlist (allowed_html()), immer.
 *    Danach Link-Attribute und Helfer einsetzen, rel="sponsored nofollow" an jeden Link der Vorlage
 *    (TemplateLanguage::fill()).
 * 3. Pflichtangaben: Steht eine Einzelbox ohne {{{disclaimer}}} bzw. {{{sources}}} da, hängt das Plugin Werbe-
 *    kennzeichnung, Affiliate-Hinweis, Preisstand, Amazon-Hinweis bzw. die Datenquellen unten an. In Listen steht der
 *    Hinweis wie bisher einmal unter der Liste.
 * Fehlerhafte oder fehlende Vorlagen fallen auf die eingebaute Darstellung zurück (Redakteure sehen einen Hinweis).
 *
 * AMP (#78): Eine Vorlage, die selbst <script>, <style>, Formularelemente, <img>, style- oder on…-Attribute enthält,
 * fällt auf AMP-Seiten still auf die eingebaute Darstellung zurück.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class CustomTemplates {

	/** Option mit allen Vorlagen der Site. */
	public const OPTION = 'affilinode_templates';

	/** Arten: Produktbox, Karte (Raster), Listeneintrag (untereinander). */
	public const TYPES = array( 'box', 'card', 'row' );

	/** Höchstzahl der Vorlagen je Site. */
	public const MAX_TEMPLATES = 50;

	/** Höchstlänge des Namens. */
	public const NAME_MAX = 80;

	/** Höchstlänge des Slugs. */
	public const SLUG_MAX = 40;

	/** Präfix im Attribut template. */
	public const PREFIX = 'custom:';

	/** Slug der ungespeicherten Vorlage in der Live-Vorschau. */
	public const PREVIEW = '__preview';

	/** Format einer Vorlagen-Datei (Export einzelner Vorlagen). */
	public const FORMAT = 'affilinode-templates';

	/** Shortcodes mit einem Produkt bzw. mehreren Produkten nebeneinander oder untereinander. */
	public const PRODUCT_TAGS = array( 'affilinode_product', 'affilinode_products' );

	/** Shortcodes mit Listen-Darstellung (grid bzw. list). */
	public const LIST_TAGS = array( 'affilinode_list', 'affilinode_amazon_list', 'affilinode_deals', 'affilinode_context' );

	/** Eingebaute Templates, an deren Stelle eine eigene Vorlage tritt. */
	public const REPLACES = array( 'product-box', 'product-card', 'product-horizontal', 'product-compact' );

	/** Im Quelltext auf AMP-Seiten nicht erlaubt (dann eingebaute Darstellung). */
	private const AMP_BLOCKERS = '/<\s*(?:script|style|iframe|form|object|embed|video|audio|input|button|select|textarea|img|picture|svg)\b|\sstyle\s*=|\son[a-z]+\s*=/i';

	/**
	 * Ungespeicherte Vorlagen (Live-Vorschau): Slug => Vorlage.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public static array $override = array();

	// ─── Speicher ───────────────────────────────────────────────────────────────

	/**
	 * Arten mit Beschriftung.
	 *
	 * @return array<string, string>
	 */
	public static function types(): array {
		return array(
			'box'  => __( 'Product box', 'affilinode' ),
			'card' => __( 'Card (grid)', 'affilinode' ),
			'row'  => __( 'List entry (stacked)', 'affilinode' ),
		);
	}

	/**
	 * Alle gespeicherten Vorlagen, nach Name sortiert.
	 *
	 * @return array<string, {name: string, type: string, source: string, modified: int}>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $slug => $tpl ) {
			$slug = self::slug( (string) $slug );
			if ( '' === $slug || ! is_array( $tpl ) ) {
				continue;
			}
			$out[ $slug ] = self::normalize( $tpl );
		}
		uasort( $out, static fn( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/**
	 * Eine Vorlage (auch die ungespeicherte der Vorschau) oder null.
	 *
	 * @return {name: string, type: string, source: string, modified: int}|null
	 */
	public static function get( string $slug ): ?array {
		if ( isset( self::$override[ $slug ] ) ) {
			return self::normalize( self::$override[ $slug ] );
		}
		$slug = self::slug( $slug );
		return '' !== $slug ? ( self::all()[ $slug ] ?? null ) : null;
	}

	/**
	 * Gespeicherten Wert in die feste Form bringen (ohne Prüfung der Rechte).
	 *
	 * @param array<string, mixed> $tpl Vorlage.
	 * @return {name: string, type: string, source: string, modified: int}
	 */
	private static function normalize( array $tpl ): array {
		$type = (string) ( $tpl['type'] ?? 'box' );
		return array(
			'name'     => (string) ( $tpl['name'] ?? '' ),
			'type'     => in_array( $type, self::TYPES, true ) ? $type : 'box',
			'source'   => (string) ( $tpl['source'] ?? '' ),
			'modified' => (int) ( $tpl['modified'] ?? 0 ),
		);
	}

	/** Slug: Kleinbuchstaben, Ziffern, Bindestriche, höchstens SLUG_MAX Zeichen; '' wenn nichts übrig bleibt. */
	public static function slug( string $raw ): string {
		$raw  = function_exists( 'remove_accents' ) ? remove_accents( $raw ) : $raw;
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $raw ) ), '-' );
		return trim( substr( $slug, 0, self::SLUG_MAX ), '-' );
	}

	/**
	 * Freier Slug zu einem Namen (name, name-2, name-3 …).
	 *
	 * @param array<string, mixed> $taken Vorhandene Vorlagen.
	 */
	public static function unique_slug( string $name, array $taken ): string {
		$base = self::slug( $name );
		$base = '' !== $base ? $base : 'template';
		$slug = $base;
		for ( $i = 2; isset( $taken[ $slug ] ); $i++ ) {
			$slug = substr( $base, 0, self::SLUG_MAX - 4 ) . '-' . $i;
		}
		return $slug;
	}

	/**
	 * Vorlage aus Eingaben bereinigen.
	 *
	 * Name als Text, Art aus TYPES, Quelltext höchstens TemplateLanguage::MAX_SOURCE Bytes (ohne Nullbytes). Weitere
	 * Felder (auch ein altes „css“) werden verworfen.
	 *
	 * @param array<string, mixed>      $raw Eingaben (name, type, source).
	 * @param array<string, mixed>|null $old Bisherige Vorlage (Art bleibt, wenn keine angegeben ist).
	 * @return {name: string, type: string, source: string, modified: int}
	 */
	public static function clean( array $raw, ?array $old ): array {
		$name   = trim( sanitize_text_field( (string) ( $raw['name'] ?? '' ) ) );
		$name   = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::NAME_MAX ) : substr( $name, 0, self::NAME_MAX );
		$type   = (string) ( $raw['type'] ?? ( $old['type'] ?? 'box' ) );
		$source = str_replace( array( "\0", "\r\n" ), array( '', "\n" ), (string) ( $raw['source'] ?? '' ) );
		if ( strlen( $source ) > TemplateLanguage::MAX_SOURCE ) {
			$source = function_exists( 'mb_strcut' ) ? mb_strcut( $source, 0, TemplateLanguage::MAX_SOURCE, 'UTF-8' ) : substr( $source, 0, TemplateLanguage::MAX_SOURCE );
		}
		return array(
			'name'     => '' !== $name ? $name : __( 'Untitled template', 'affilinode' ),
			'type'     => in_array( $type, self::TYPES, true ) ? $type : 'box',
			'source'   => $source,
			'modified' => time(),
		);
	}

	/**
	 * Vorlagen speichern (vollständiger Bestand).
	 *
	 * @param array<string, array<string, mixed>> $templates Slug => Vorlage.
	 */
	public static function replace_all( array $templates ): void {
		$out = array();
		foreach ( $templates as $slug => $tpl ) {
			$slug = self::slug( (string) $slug );
			if ( '' !== $slug && is_array( $tpl ) && count( $out ) < self::MAX_TEMPLATES ) {
				$out[ $slug ] = self::normalize( $tpl );
			}
		}
		update_option( self::OPTION, $out, true );
	}

	/**
	 * Eine Vorlage speichern.
	 *
	 * @param array<string, mixed> $tpl Bereinigte Vorlage (clean()).
	 */
	public static function save( string $slug, array $tpl ): bool {
		$all  = self::all();
		$slug = self::slug( $slug );
		if ( '' === $slug || ( ! isset( $all[ $slug ] ) && count( $all ) >= self::MAX_TEMPLATES ) ) {
			return false;
		}
		$all[ $slug ] = $tpl;
		self::replace_all( $all );
		return true;
	}

	public static function delete( string $slug ): void {
		$all = self::all();
		unset( $all[ self::slug( $slug ) ] );
		self::replace_all( $all );
	}

	/**
	 * Startpunkt aus einer eingebauten Vorlage: templates/custom/<art>.html (box, card, row, blank).
	 */
	public static function starter( string $kind ): string {
		$kind = in_array( $kind, array( 'box', 'card', 'row', 'blank' ), true ) ? $kind : 'blank';
		$file = dirname( FILE ) . '/templates/custom/' . $kind . '.html';
		return is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Datei des Plugins.
	}

	// ─── Auswahl im Shortcode ───────────────────────────────────────────────────

	/** Slug aus template="custom:<slug>"; '' bei eingebauten Darstellungen. */
	public static function requested( string $template ): string {
		$template = trim( $template );
		if ( 0 !== stripos( $template, self::PREFIX ) ) {
			return '';
		}
		$slug = trim( substr( $template, strlen( self::PREFIX ) ) );
		return self::PREVIEW === $slug ? $slug : self::slug( $slug );
	}

	/** Kann der Shortcode eine eigene Vorlage zeigen? */
	public static function supports( string $tag ): bool {
		return in_array( $tag, self::PRODUCT_TAGS, true ) || in_array( $tag, self::LIST_TAGS, true );
	}

	/**
	 * Eingebaute Darstellung, an deren Stelle die Vorlage tritt (bzw. die als Rückfall dient).
	 */
	public static function builtin( string $tag, string $type ): string {
		if ( in_array( $tag, self::LIST_TAGS, true ) ) {
			return 'card' === $type ? 'grid' : 'list';
		}
		return array(
			'box'  => 'box',
			'card' => 'card',
			'row'  => 'horizontal',
		)[ $type ] ?? 'box';
	}

	/**
	 * template="custom:<slug>" auflösen: eingebaute Darstellung (Layout der Liste, Rückfall), Slug der Vorlage
	 * ('' = eingebaute Darstellung) und ggf. ein Hinweis für Redakteure.
	 *
	 * @return array{template: string, slug: string, note: string}
	 */
	public static function pick( string $tag, string $template ): array {
		$slug = self::requested( $template );
		$tpl  = '' !== $slug ? self::get( $slug ) : null;
		$out  = array(
			'template' => self::builtin( $tag, (string) ( $tpl['type'] ?? 'box' ) ),
			'slug'     => '',
			'note'     => '',
		);
		if ( null === $tpl ) {
			/* translators: %s: template slug */
			$out['note'] = sprintf( __( 'affilinode: there is no custom template “%s” – the built-in layout is shown.', 'affilinode' ), $slug );
			return $out;
		}
		if ( TemplateLanguage::compile( $tpl['source'] )['errors'] ) {
			/* translators: %s: template name */
			$out['note'] = sprintf( __( 'affilinode: the custom template “%s” contains errors – the built-in layout is shown. Check it under affilinode → Templates.', 'affilinode' ), $tpl['name'] );
			return $out;
		}
		if ( Amp::is_request() && ! self::amp_ok( $tpl ) ) {
			return $out; // AMP (#78): still die eingebaute Darstellung
		}
		$out['slug'] = $slug;
		return $out;
	}

	/**
	 * Auf AMP-Seiten erlaubt? Kein <script>/<style>, keine Formularelemente, kein eigenes <img> (Maße), keine style-
	 * und on…-Attribute im Quelltext. Das CSS der Vorlage geht durch Amp::compact().
	 *
	 * @param array<string, mixed> $tpl Vorlage.
	 */
	public static function amp_ok( array $tpl ): bool {
		return ! preg_match( self::AMP_BLOCKERS, (string) ( $tpl['source'] ?? '' ) );
	}

	/**
	 * Auswahl für Blöcke: template-Werte custom:<slug> mit Namen.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function choices(): array {
		$out = array();
		foreach ( self::all() as $slug => $tpl ) {
			/* translators: %s: template name */
			$out[] = array( self::PREFIX . $slug, sprintf( __( 'Custom template: %s', 'affilinode' ), $tpl['name'] ) );
		}
		return $out;
	}

	// ─── Ausgabe ────────────────────────────────────────────────────────────────

	/**
	 * Darstellung mit eigener Vorlage an Stelle eines eingebauten Templates (Renderer::capture()/part()).
	 * null = eingebaute Darstellung (Vorlage fehlt, fehlerhaft, kein Produkt).
	 *
	 * @param array<string, mixed> $vars Template-Variablen (item, ctx, entry, in_list).
	 */
	public static function render_for( string $slug, array $vars, Renderer $renderer ): ?string {
		$tpl  = self::get( $slug );
		$item = $vars['item'] ?? null;
		if ( null === $tpl || ! is_array( $item ) || ! is_array( $item['product'] ?? null ) ) {
			return null;
		}
		$compiled = TemplateLanguage::compile( $tpl['source'] );
		if ( $compiled['errors'] ) {
			return null;
		}
		$ctx     = (array) ( $vars['ctx'] ?? array() );
		$entry   = is_array( $vars['entry'] ?? null ) ? $vars['entry'] : array();
		$in_list = ! empty( $vars['in_list'] );
		$result  = TemplateLanguage::render( $compiled['tree'], self::data( $item, $ctx, $entry, $in_list, $tpl['type'], $renderer ) );
		// Immer (auch für Benutzer mit unfiltered_html): wp_kses mit fester Allowlist, dann data:-Adressen nur als Bild und
		// keine Konfiguration für die Skripte (data-acp-*, id/name globaler Namen) – sonst ein Weg an den Absicherungen der
		// Skripte vorbei (Audit Niedrig 6)
		$html    = TemplateLanguage::untrusted_attrs( wp_kses( $result['html'], self::allowed_html(), View::protocols() ) );
		$html    = TemplateLanguage::fill( $html, $result );

		// Pflichtangaben einer Einzelbox: Datenquellen, Werbekennzeichnung, Hinweis, Preisstand, Amazon-Hinweis
		$foot = '';
		if ( ! $in_list ) {
			if ( empty( $result['used']['sources'] ) ) {
				$foot .= $renderer->capture( 'partials/sources', array( 'sources' => $item['sources'] ?? array() ) );
			}
			if ( empty( $result['used']['disclaimer'] ) ) {
				$foot .= $renderer->capture(
					'partials/disclaimer',
					array(
						'offers' => array( $item['best'] ?? null ),
						'ctx'    => $ctx,
					)
				);
			}
		}
		$classes = 'acp-tpl acp-tpl--' . $slug . ' acp-tpl--' . $tpl['type'] . ( empty( $item['purchasable'] ) ? ' is-unavailable' : '' );
		return '<div class="' . esc_attr( $classes ) . '"' . View::content_attrs( $item, $ctx ) . '>' . $html
			. ( '' !== trim( $foot ) ? '<div class="acp-foot">' . $foot . '</div>' : '' ) . '</div>';
	}

	/**
	 * Erlaubtes HTML eigener Vorlagen: alles, was die eingebauten Templates erzeugen (View::allowed_html()), ohne das
	 * style-Attribut, dazu übliche Textauszeichnungen und die Marke der Helfer (acp-slot).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$allowed = View::allowed_html();
		$global  = $allowed['span'];
		foreach ( array( 'h5', 'h6', 'blockquote', 'mark', 'u', 'q', 'cite', 'hr', 'ins', 'kbd', 'dfn', 'var', 'wbr', 'nav' ) as $tag ) {
			$allowed[ $tag ] = $global;
		}
		foreach ( $allowed as $tag => $attrs ) {
			unset( $allowed[ $tag ]['style'] );
		}
		$allowed['blockquote']['cite'] = true;
		$allowed['q']['cite']          = true;
		$allowed['acp-slot']           = array( 'data-acp-slot' => true );
		return $allowed;
	}

	/**
	 * Daten eines Produkts für die Vorlage (Liste der Variablen: variables()). Helfer als TemplateHtml, teure Teile
	 * (Galerie, Hinweis, Button) als Closure – berechnet nur, wenn die Vorlage sie nutzt.
	 *
	 * @param array  $item    Anzeige-Modell (Presenter::item()).
	 * @param array  $ctx     Darstellungskontext.
	 * @param array  $entry   Listeneintrag (position, badge, note, ranking).
	 * @param bool   $in_list Teil einer Liste.
	 * @param string $type    Art der Vorlage.
	 * @return array<string, mixed>
	 */
	public static function data( array $item, array $ctx, array $entry, bool $in_list, string $type, Renderer $renderer ): array {
		$p       = (array) $item['product'];
		$best    = is_array( $item['best'] ?? null ) ? $item['best'] : null;
		$buy     = ! empty( $item['purchasable'] ) && null !== $best;
		$part    = static fn( string $name, array $args ): \Closure => static fn(): TemplateHtml => new TemplateHtml( $renderer->capture( $name, $args ) );
		$html    = static fn( string $value ): TemplateHtml => new TemplateHtml( $value );
		$rating  = is_array( $p['rating'] ?? null ) && isset( $p['rating']['value'] ) ? $p['rating'] : null;
		$badge   = ! empty( $entry['badge'] ) ? (string) $entry['badge'] : (string) ( $p['badge'] ?? '' );
		$sizes   = array(
			'box'  => '(max-width: 640px) 90vw, 260px',
			'card' => (string) ( $ctx['sizes'] ?? '(max-width: 640px) 90vw, 360px' ),
			'row'  => '120px',
		)[ $type ] ?? '260px';
		$button  = array(
			'box'  => 'acp-btn--block acp-btn--lg',
			'card' => 'acp-btn--block',
			'row'  => 'acp-btn--sm',
		)[ $type ] ?? '';
		$pros    = (array) ( $p['prosCons']['pros'] ?? array() );
		$cons    = (array) ( $p['prosCons']['cons'] ?? array() );
		$texts   = (array) ( $ctx['texts'] ?? array() );
		$image   = is_array( $p['images'][0] ?? null ) ? $p['images'][0] : null;
		$position = (int) ( $ctx['position'] ?? $entry['position'] ?? 0 );
		$rows    = static fn( array $list ): array => array_values( array_map( static fn( $text ): array => array( 'text' => (string) $text ), array_filter( $list, 'is_string' ) ) );

		$offers = array();
		foreach ( (array) ( $item['offers'] ?? array() ) as $offer ) {
			if ( ! is_array( $offer ) || empty( $offer['_available'] ) ) {
				continue;
			}
			$offers[] = self::offer_data( $offer, $item, $ctx, $renderer ) + array(
				'is_best' => null !== $best && ( $offer['id'] ?? null ) === ( $best['id'] ?? null ),
			);
		}

		$data = array(
			// Produkt
			'id'                => (string) ( $p['id'] ?? '' ),
			'title'             => (string) ( $p['title'] ?? '' ),
			'brand'             => (string) ( $p['brand'] ?? '' ),
			'badge'             => $badge,
			'badge_type'        => '' !== $badge ? View::badge_type( $badge ) : '',
			'description'       => (string) ( $p['texts']['short'] ?? '' ),
			'image_url'         => (string) ( $image['url'] ?? '' ),
			'rating'            => $rating ? number_format_i18n( max( 0.0, min( 5.0, (float) $rating['value'] ) ), 1 ) : '',
			'rating_count'      => $rating ? (int) ( $rating['count'] ?? 0 ) : 0,
			'highlights'        => $rows( (array) ( $p['highlights'] ?? array() ) ),
			'pros'              => $rows( $pros ),
			'cons'              => $rows( $cons ),
			'marker'            => (string) ( $item['marker'] ?? '' ),
			// Fertige Teile
			'image'             => $html( View::img( $image, array( 'sizes' => $sizes, 'alt' => (string) ( $p['title'] ?? '' ) ) ) ),
			'gallery'           => $part(
				'partials/gallery',
				array(
					'product' => $p,
					'thumbs'  => $ctx['thumbs'] ?? true,
					'sizes'   => '(max-width: 640px) 90vw, 260px',
				)
			),
			'stars'             => $html( View::stars( $rating ) ),
			'review_badge'      => $part( 'partials/review-badge', array( 'review' => $item['review'] ?? null ) ),
			'badge_html'        => $html( '' !== $badge ? '<span class="' . esc_attr( View::badge_class( $badge ) ) . '">' . esc_html( $badge ) . '</span>' : '' ),
			'highlights_html'   => $part(
				'partials/highlights',
				array(
					'product' => $p,
					'limit'   => 'card' === $type ? 3 : 0,
				)
			),
			'proscons_html'     => $part( 'partials/proscons', array( 'pros_cons' => $p['prosCons'] ?? null ) ),
			'description_long'  => static fn(): TemplateHtml => new TemplateHtml( function_exists( 'wp_kses_post' ) ? wp_kses_post( (string) ( $p['texts']['long'] ?? '' ) ) : '' ),
			'notice'            => $part( 'partials/notice', array( 'item' => $item ) ),
			'status_html'       => $buy ? $html( '' ) : $part(
				'partials/status',
				array(
					'item'    => $item,
					'compact' => 'box' !== $type,
				)
			),
			'ebay'              => $part(
				'partials/ebay',
				array(
					'item' => $item,
					'ctx'  => $ctx,
				)
			),
			// Preis und bestes Angebot
			'purchasable'       => $buy,
			'status'            => $buy ? '' : (string) ( $item['status_label'] ?? '' ),
			'others_count'      => (int) ( $item['others_count'] ?? 0 ),
			'others_from'       => (string) ( $item['others_from'] ?? '' ),
			'offers'            => $offers,
			// Listen
			'in_list'           => $in_list,
			'position'          => $position > 0 ? $position : '',
			'rank'              => ! empty( $entry['ranking'] ) && $position > 0 ? $position : '',
			'note'              => (string) ( $entry['note'] ?? '' ),
			// Pflichtangaben
			'disclaimer'        => $part(
				'partials/disclaimer',
				array(
					'offers' => array( $best ),
					'ctx'    => $ctx,
				)
			),
			'sources'           => $part( 'partials/sources', array( 'sources' => $item['sources'] ?? array() ) ),
			'ad_label'          => (string) ( $texts['ad_label'] ?? '' ),
			'price_note'        => $best ? View::price_note( array( $best ), (string) ( $texts['price_note'] ?? '' ) ) : '',
		);
		// Felder des besten Angebots oben (price, shop, button, link_attrs …); ohne Angebot leer
		$offer = $buy ? self::offer_data( $best, $item, $ctx, $renderer, $button ) : self::offer_data( null, $item, $ctx, $renderer );
		$data += $offer;
		$data['sales_rank'] = $buy && ! empty( $ctx['sales_rank'] ) ? View::sales_rank( $best ) : '';
		return $data;
	}

	/**
	 * Felder eines Angebots (bzw. leere Felder ohne Angebot).
	 *
	 * @param array|null $offer  Angebot (Presenter).
	 * @param array      $item   Anzeige-Modell.
	 * @param array      $ctx    Darstellungskontext.
	 * @param string     $button Klassen des Buttons.
	 * @return array<string, mixed>
	 */
	private static function offer_data( ?array $offer, array $item, array $ctx, Renderer $renderer, string $button = 'acp-btn--sm' ): array {
		if ( null === $offer ) {
			$empty = new TemplateHtml( '' );
			return array_fill_keys( array( 'shop', 'price', 'old_price', 'shipping', 'availability', 'delivery', 'condition', 'price_checked' ), '' ) + array(
				'savings'           => 0,
				'stale'             => false,
				'button'            => $empty,
				'link_attrs'        => null,
				'price_html'        => $empty,
				'availability_html' => $empty,
				'delivery_html'     => $empty,
				'shop_html'         => $empty,
				'ship_line_html'    => $empty,
				'savings_html'      => $empty,
			);
		}
		$stale = ! empty( $offer['_stale'] );
		$plain = static fn( string $html ): string => trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
		return array(
			'shop'              => View::shop_name( $offer ),
			'price'             => $stale ? '' : (string) ( $offer['price']['formatted'] ?? '' ),
			'old_price'         => ! $stale && ! empty( $offer['_savings'] ) ? (string) ( $offer['oldPrice']['formatted'] ?? '' ) : '',
			'savings'           => $stale ? 0 : (int) ( $offer['_savings'] ?? 0 ),
			'shipping'          => $stale ? '' : View::shipping( $offer ),
			'availability'      => $plain( View::availability( $offer ) ),
			'delivery'          => ! empty( $offer['delivery'] ) ? $plain( View::delivery( $offer ) ) : '',
			'condition'         => View::condition( $offer ),
			'price_checked'     => ! $stale && ! empty( $offer['_checked'] ) ? View::datetime( (int) $offer['_checked'] ) : '',
			'stale'             => $stale,
			// Affiliate-Links nur über die Helfer (Tracking-ID, Sub-IDs, /go/, Amazon-Warenkorb, Klickzählung)
			'button'            => static fn(): TemplateHtml => new TemplateHtml(
				$renderer->capture(
					'partials/cta',
					array(
						'offer' => $offer,
						'item'  => $item,
						'ctx'   => $ctx,
						'class' => $button,
					)
				)
			),
			'link_attrs'        => TemplateHtml::attrs( View::link_attr_list( $offer, $ctx, $item ) ),
			'price_html'        => static fn(): TemplateHtml => new TemplateHtml(
				$renderer->capture(
					'partials/price',
					array(
						'offer' => $offer,
						'ctx'   => $ctx,
					)
				)
			),
			'availability_html' => new TemplateHtml( View::availability( $offer ) ),
			'delivery_html'     => new TemplateHtml( View::delivery( $offer ) ),
			'shop_html'         => new TemplateHtml( View::shop( $offer ) ),
			'ship_line_html'    => new TemplateHtml( View::ship_line( $offer ) ),
			'savings_html'      => new TemplateHtml( $stale ? '' : View::savings( $offer ) ),
		);
	}

	// ─── Variablen (Editor, Hilfe) ──────────────────────────────────────────────

	/**
	 * Variablen der Vorlagen in Gruppen: Gruppe => [Titel, [Name => [Beschreibung, Art]]]. Arten: text ({{name}}),
	 * html ({{{name}}}), flag ({{#if name}}), list ({{#name}}…{{/name}}), attrs (<a {{{name}}}>).
	 *
	 * @return array<string, array{0: string, 1: array<string, array{0: string, 1: string}>}>
	 */
	public static function variables(): array {
		return array(
			'product' => array(
				__( 'Product', 'affilinode' ),
				array(
					'title'        => array( __( 'Product title (short or detailed, as set)', 'affilinode' ), 'text' ),
					'brand'        => array( __( 'Brand', 'affilinode' ), 'text' ),
					'badge'        => array( __( 'Badge, e.g. “Test winner” (the list entry’s badge first)', 'affilinode' ), 'text' ),
					'badge_type'   => array( __( 'Kind of badge for CSS classes: winner, value or empty', 'affilinode' ), 'text' ),
					'description'  => array( __( 'Short description', 'affilinode' ), 'text' ),
					'rating'       => array( __( 'Rating with one decimal, e.g. 4.5 (empty without rating)', 'affilinode' ), 'text' ),
					'rating_count' => array( __( 'Number of ratings', 'affilinode' ), 'text' ),
					'image_url'    => array( __( 'Address of the main image (better: {{{image}}})', 'affilinode' ), 'text' ),
					'id'           => array( __( 'affilinode product ID', 'affilinode' ), 'text' ),
					'marker'       => array( __( 'Note on a replacement product (“Alternative to …”)', 'affilinode' ), 'text' ),
					'highlights'   => array( __( 'Highlights – inside: {{text}}', 'affilinode' ), 'list' ),
					'pros'         => array( __( 'Pros – inside: {{text}}', 'affilinode' ), 'list' ),
					'cons'         => array( __( 'Cons – inside: {{text}}', 'affilinode' ), 'list' ),
				),
			),
			'parts'   => array(
				__( 'Ready-made parts (HTML)', 'affilinode' ),
				array(
					'image'            => array( __( 'Main image with sizes and lazy loading', 'affilinode' ), 'html' ),
					'gallery'          => array( __( 'Image gallery with thumbnails', 'affilinode' ), 'html' ),
					'stars'            => array( __( 'Star rating with number of ratings', 'affilinode' ), 'html' ),
					'badge_html'       => array( __( 'Badge in its colour', 'affilinode' ), 'html' ),
					'review_badge'     => array( __( 'Test rating (with rating="1" in the shortcode)', 'affilinode' ), 'html' ),
					'highlights_html'  => array( __( 'Highlights as a check list', 'affilinode' ), 'html' ),
					'proscons_html'    => array( __( 'Pros and cons', 'affilinode' ), 'html' ),
					'description_long' => array( __( 'Long description (formatted)', 'affilinode' ), 'html' ),
					'notice'           => array( __( 'Note when a replacement product is shown', 'affilinode' ), 'html' ),
					'status_html'      => array( __( 'Note when the product is unavailable', 'affilinode' ), 'html' ),
					'ebay'             => array( __( 'eBay offers (own block, never in the price comparison)', 'affilinode' ), 'html' ),
				),
			),
			'price'   => array(
				__( 'Price and best offer', 'affilinode' ),
				array(
					'purchasable'       => array( __( 'Can be bought (available, with an offer)', 'affilinode' ), 'flag' ),
					'stale'             => array( __( 'Price too old to show (then the price fields are empty)', 'affilinode' ), 'flag' ),
					'price'             => array( __( 'Price, e.g. 49,99 €', 'affilinode' ), 'text' ),
					'old_price'         => array( __( 'Former price (only with a real saving)', 'affilinode' ), 'text' ),
					'savings'           => array( __( 'Saving in percent (0 = none)', 'affilinode' ), 'text' ),
					'shipping'          => array( __( 'Shipping costs as text', 'affilinode' ), 'text' ),
					'availability'      => array( __( 'Availability as text', 'affilinode' ), 'text' ),
					'delivery'          => array( __( 'Delivery time as text', 'affilinode' ), 'text' ),
					'shop'              => array( __( 'Shop name', 'affilinode' ), 'text' ),
					'condition'         => array( __( 'Condition: new, used, refurbished', 'affilinode' ), 'text' ),
					'price_checked'     => array( __( 'Date and time of the price check', 'affilinode' ), 'text' ),
					'sales_rank'        => array( __( 'Amazon Best Sellers Rank (if switched on, at most 24 hours old)', 'affilinode' ), 'text' ),
					'status'            => array( __( 'Reason when the product cannot be bought', 'affilinode' ), 'text' ),
					'others_count'      => array( __( 'Number of further offers', 'affilinode' ), 'text' ),
					'others_from'       => array( __( 'Lowest price of the further offers', 'affilinode' ), 'text' ),
					'price_html'        => array( __( 'Price with former price, saving and price signal', 'affilinode' ), 'html' ),
					'availability_html' => array( __( 'Availability with coloured dot', 'affilinode' ), 'html' ),
					'delivery_html'     => array( __( 'Delivery time with “Fast” badge', 'affilinode' ), 'html' ),
					'shop_html'         => array( __( 'Shop logo or name', 'affilinode' ), 'html' ),
					'ship_line_html'    => array( __( 'Shipping and delivery in one line', 'affilinode' ), 'html' ),
					'savings_html'      => array( __( 'Saving as a pill with minus and percent sign', 'affilinode' ), 'html' ),
				),
			),
			'links'   => array(
				__( 'Links', 'affilinode' ),
				array(
					'button'     => array( __( 'Button to the best offer – with tracking ID, sub-IDs, /go/ redirect and click tracking', 'affilinode' ), 'html' ),
					'link_attrs' => array( __( 'Your own link to the best offer: <a class="…" {{{link_attrs}}}>…</a> (sets href, rel and tracking)', 'affilinode' ), 'attrs' ),
					'offers'     => array( __( 'All available offers – inside: shop, price, old_price, savings, shipping, availability, delivery, condition, price_checked, stale, is_best and the parts button, link_attrs, price_html, shop_html, availability_html', 'affilinode' ), 'list' ),
				),
			),
			'list'    => array(
				__( 'In lists', 'affilinode' ),
				array(
					'in_list'  => array( __( 'Shown as part of a list or grid', 'affilinode' ), 'flag' ),
					'position' => array( __( 'Position in the list', 'affilinode' ), 'text' ),
					'rank'     => array( __( 'Rank number (only when rankings are shown)', 'affilinode' ), 'text' ),
					'note'     => array( __( 'Note of the list entry', 'affilinode' ), 'text' ),
				),
			),
			'legal'   => array(
				__( 'Required information', 'affilinode' ),
				array(
					'disclaimer' => array( __( 'Ad label, affiliate disclosure, price date and Amazon notice – added below single boxes automatically if missing', 'affilinode' ), 'html' ),
					'sources'    => array( __( 'Sources of the specifications – added below single boxes automatically if missing', 'affilinode' ), 'html' ),
					'ad_label'   => array( __( '“Ad” label as text', 'affilinode' ), 'text' ),
					'price_note' => array( __( 'Price note with date as text', 'affilinode' ), 'text' ),
				),
			),
		);
	}

	/**
	 * Schnipsel zum Einfügen einer Variablen.
	 */
	public static function snippet( string $name, string $kind ): string {
		switch ( $kind ) {
			case 'html':
				return '{{{' . $name . '}}}';
			case 'flag':
				return '{{#if ' . $name . '}}…{{/if}}';
			case 'list':
				return '{{#' . $name . '}}{{text}}{{/' . $name . '}}';
			case 'attrs':
				return '<a {{{' . $name . '}}}>…</a>';
			default:
				return '{{' . $name . '}}';
		}
	}

	// ─── Export und Import ──────────────────────────────────────────────────────

	/**
	 * Vorlagen für eine Exportdatei (ohne Datum – das gilt nur für diese Installation).
	 *
	 * @param string[]|null $slugs Nur diese; null = alle.
	 * @return array<string, array{name: string, type: string, source: string}>
	 */
	public static function export_rows( ?array $slugs = null ): array {
		$out = array();
		foreach ( self::all() as $slug => $tpl ) {
			if ( null === $slugs || in_array( $slug, $slugs, true ) ) {
				$out[ $slug ] = array(
					'name'   => $tpl['name'],
					'type'   => $tpl['type'],
					'source' => $tpl['source'],
				);
			}
		}
		return $out;
	}

	/**
	 * Eigene Vorlagen-Datei (Export auf der Seite „Vorlagen“).
	 *
	 * @param string[]|null $slugs Nur diese; null = alle.
	 * @return array<string, mixed>
	 */
	public static function export_file( ?array $slugs = null ): array {
		return array(
			'format'    => self::FORMAT,
			'schema'    => 1,
			'plugin'    => VERSION,
			'exported'  => gmdate( 'c' ),
			'templates' => self::export_rows( $slugs ),
		);
	}

	/**
	 * Vorlagen aus einer Datei lesen: eigene Vorlagen-Datei oder Einstellungsdatei (#80) mit „templates“.
	 *
	 * @return array{ok: bool, error: string, rows: array<string, mixed>}
	 */
	public static function parse_file( string $json ): array {
		$fail = static fn( string $error ): array => array(
			'ok'    => false,
			'error' => $error,
			'rows'  => array(),
		);
		if ( strlen( $json ) > SettingsTransfer::MAX_BYTES ) {
			return $fail( __( 'The file is too large.', 'affilinode' ) );
		}
		$data = json_decode( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $json ), true );
		if ( ! is_array( $data ) || ! in_array( $data['format'] ?? '', array( self::FORMAT, SettingsTransfer::FORMAT ), true ) || ! is_array( $data['templates'] ?? null ) ) {
			return $fail( __( 'The file contains no affilinode templates.', 'affilinode' ) );
		}
		return array(
			'ok'    => true,
			'error' => '',
			'rows'  => $data['templates'],
		);
	}

	/**
	 * Was ein Import ändern würde: neuer Bestand (vorhandene bleiben, gleichnamige werden ersetzt), Änderungen und
	 * Hinweise. Jede Vorlage läuft durch clean(); ein „css“ in der Datei wird nie übernommen.
	 *
	 * @param array<mixed> $rows Vorlagen aus der Datei (Slug => Vorlage).
	 * @return array{templates: ?array, changes: array<int, array{key: string, label: string, old: string, new: string}>, notes: string[]}
	 */
	public static function import_plan( array $rows ): array {
		$current = self::all();
		$new     = $current;
		$changes = array();
		$notes   = array();
		$css_off = false;
		foreach ( $rows as $slug => $row ) {
			$slug = self::slug( (string) $slug );
			if ( '' === $slug || ! is_array( $row ) ) {
				continue;
			}
			$old   = $current[ $slug ] ?? null;
			$clean = self::clean( $row, $old );
			if ( '' !== trim( (string) ( $row['css'] ?? '' ) ) ) {
				$css_off = true;
			}
			if ( $old && $old['name'] === $clean['name'] && $old['type'] === $clean['type'] && $old['source'] === $clean['source'] ) {
				continue;
			}
			if ( ! $old && count( $new ) >= self::MAX_TEMPLATES ) {
				/* translators: %s: maximum number of templates */
				$notes[] = sprintf( __( 'At most %s templates per site – the rest of the file is not imported.', 'affilinode' ), number_format_i18n( self::MAX_TEMPLATES ) );
				break;
			}
			$new[ $slug ] = $clean;
			$changes[]    = array(
				'key'   => 'templates.' . $slug,
				/* translators: %s: template name */
				'label' => sprintf( __( 'Template: %s', 'affilinode' ), $clean['name'] ),
				'old'   => $old ? __( 'present', 'affilinode' ) : __( 'not present', 'affilinode' ),
				'new'   => $old ? __( 'replaced from the file', 'affilinode' ) : __( 'new from the file', 'affilinode' ),
			);
		}
		if ( $css_off ) {
			$notes[] = __( 'The CSS in the file is not imported. Add styles under Appearance → Customize → Additional CSS instead.', 'affilinode' );
		}
		if ( $changes ) {
			$notes[] = __( 'Imported templates are cleaned on output: HTML outside the allowed list (scripts, event attributes, style) is removed.', 'affilinode' );
		}
		return array(
			'templates' => $changes ? $new : null,
			'changes'   => $changes,
			'notes'     => $notes,
		);
	}
}
