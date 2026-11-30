<?php
/**
 * Kompatibilität mit AmaLinks Pro: übernimmt [amalinkspro …] und [amalinkspro_autoshowcase …], solange AmaLinks Pro
 * selbst NICHT aktiv ist und kein anderes Plugin die Namen belegt.
 *
 * Zuordnung in AmaLinksMigration::map() (Quellen der Formate dort):
 *   type=showcase, autoshowcase  → [affilinode_product]
 *   type=cta-btn-css|cta-btn-img → [affilinode_button] mit dem Button-Text
 *   type=text-link               → Textlink, type=image-link → verlinktes Produktbild
 *   Tabellen                     → Hinweis für Redakteure
 *   associate-id bzw. tag im apilink → tracking="…" (die Tracking-ID des Shortcodes bleibt)
 * Filter:
 *   affilinode_amalinks_shortcode  Ergebnis der Zuordnung [Aktion, Attribute] anpassen
 *   affilinode_amalinks_active     Erkennung „AmaLinks Pro läuft“ überschreiben
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AmaLinks {

	private const DETECTED = 'affilinode_amalinks_detected';

	private static ?bool $active = null;

	/** @var string[] Von diesem Plugin registrierte Shortcodes. */
	private static array $tags = array();

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 99 );
	}

	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
		foreach ( AmaLinksMigration::TAGS as $tag ) {
			if ( shortcode_exists( $tag ) ) {
				continue;
			}
			add_shortcode(
				$tag,
				static function ( $atts, $content = null, $shortcode = '' ) {
					$resolved = self::resolve( (string) $shortcode, is_array( $atts ) ? $atts : array(), is_string( $content ) ? wp_strip_all_tags( $content ) : '' );
					return Compat::render( $resolved, self::note_text( $resolved ) );
				}
			);
			self::$tags[] = $tag;
		}
	}

	/**
	 * Die AmaLinks-Shortcodes, die affilinode gerade übernimmt (für Prefetch und Beitrags-Check).
	 *
	 * @return string[]
	 */
	public static function tags(): array {
		return self::active() ? self::$tags : array();
	}

	public static function active(): bool {
		if ( null !== self::$active ) {
			return self::$active;
		}
		return self::$active = Compat::enabled( 'amalinks_compat', array( self::class, 'has_data' ), array( self::class, 'plugin_active' ) );
	}

	public static function reset(): void {
		self::$active = null;
	}

	/** Läuft AmaLinks Pro? BELEGT: Hauptdatei amalinkspro/amalinkspro.php (Klassen und Konstanten nicht belegt). */
	public static function plugin_active(): bool {
		return (bool) Hooks::filter( 'amalinks_active', Compat::plugin_listed( array( 'amalinkspro/' ) ) );
	}

	/** Gibt es [amalinkspro …] in Beiträgen? Letzter bekannter Wert, Erneuerung per Cron (Compat::detect()). */
	public static function has_data(): bool {
		return Compat::detect( self::DETECTED, array( self::class, 'scan' ) );
	}

	/** Durchsucht die Datenbank: nur über Compat::detect() aufrufen. */
	public static function scan(): bool {
		return Compat::scan_posts( AmaLinksMigration::NEEDLES );
	}

	/**
	 * AmaLinks-Attribute in eine eigene Darstellung übersetzen (Ausgabe, Prefetch, Beitrags-Check, Umschreiben).
	 *
	 * @param array<int|string, mixed> $atts    Attribute.
	 * @param string                   $content Eingeschlossener Inhalt.
	 * @return array{0: string, 1: array}
	 */
	public static function resolve( string $tag, array $atts, string $content = '' ): array {
		[ $action, $mapped ] = AmaLinksMigration::map( '' !== $tag ? $tag : 'amalinkspro', $atts, $content );
		[ $action, $mapped ] = (array) Hooks::filter( 'amalinks_shortcode', array( $action, $mapped ), $atts ) + array( 'note', array() );
		return array( (string) $action, (array) $mapped );
	}

	/**
	 * Hinweistext (nur für Redakteure sichtbar).
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 */
	private static function note_text( array $resolved ): string {
		return match ( (string) ( $resolved[1]['kind'] ?? '' ) ) {
			'table' => __( 'affilinode: AmaLinks Pro comparison tables are not taken over. Build the table under Comparison tables in the affilinode dashboard and use [affilinode_compare table="…"].', 'affilinode' ),
			/* translators: %s: value of asin="…" */
			'asin'  => sprintf( __( 'affilinode: “%s” is not a valid ASIN.', 'affilinode' ), (string) ( $resolved[1]['value'] ?? '' ) ),
			default => __( 'affilinode: this AmaLinks Pro shortcode is not taken over.', 'affilinode' ),
		};
	}
}
