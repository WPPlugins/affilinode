<?php
/**
 * Deals als RSS-Feed: dieselben Deals wie in der Deal-Box ([affilinode_deals]), als
 * RSS 2.0 – für Newsletter, Social-Media-Werkzeuge oder einen Telegram-Kanal, ohne eigene Programmierung.
 *
 *   /feed/affilinode-deals/                         alle Kategorien, ab 10 % Ersparnis
 *   /feed/affilinode-deals/?type=smartphone,tablet&min=15
 *   ?feed=affilinode-deals&…                        ohne schöne Permalinks
 *
 * Die Links sind die Affiliate-Links der Website (wie in den Boxen); jeder Eintrag sagt „Anzeige“. Die Daten
 * kommen aus dem Cache der Deal-Box. Abschaltbar unter Darstellung → „Deals als RSS-Feed“.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class DealFeed {

	public const FEED = 'affilinode-deals';

	private const RULES_OPTION = 'affilinode_deal_feed_rules';

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		if ( ! Settings::get( 'deals_feed' ) || Policy::amazon_restricted() ) {
			return;
		}
		add_feed( self::FEED, array( self::class, 'render' ) );
		// Schöne Adresse /feed/affilinode-deals/ braucht die Rewrite-Regel – einmal je Plugin-Version neu schreiben
		if ( get_option( self::RULES_OPTION ) !== VERSION ) {
			update_option( self::RULES_OPTION, VERSION, true );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Kategorien aus der Anfrage: Produktart-Schlüssel mit Komma, höchstens zehn.
	 *
	 * @return string[]
	 */
	public static function types( string $raw ): array {
		$types = array_filter( array_map( static fn( $t ) => preg_replace( '/[^a-z0-9_]/', '', strtolower( trim( $t ) ) ), explode( ',', $raw ) ) );
		return array_slice( array_values( array_unique( $types ) ), 0, 10 );
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- öffentlicher Feed, nur lesend.
		$types = self::types( isset( $_GET['type'] ) ? sanitize_text_field( wp_unslash( $_GET['type'] ) ) : '' );
		$min   = isset( $_GET['min'] ) ? max( 3, min( 80, (int) $_GET['min'] ) ) : 10;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$scope  = I18n::scope( null );
		// Parameter aus der Adresse: neue (nicht zwischengespeicherte) Abfragen sind je Besucher und je Site und Stunde
		// begrenzt (Abfrage-Budget „df“, Audit M3) – erfundene Kombinationen erzeugen sonst je eine API-Anfrage.
		$result = Plugin::instance()->repository()->deals( $types, $min, 20, $scope['locale'], $scope['country'], 'df' );
		$items  = array();
		if ( ! $result['error'] ) {
			$presenter = new Presenter( (string) Settings::get( 'replacement' ), (int) Settings::get( 'price_max_age' ) * 3600 );
			foreach ( (array) ( $result['data']['items'] ?? array() ) as $entry ) {
				if ( ! is_array( $entry['product'] ?? null ) ) {
					continue;
				}
				$item = $presenter->item( $entry['product'] );
				if ( empty( $item['best'] ) ) {
					continue;
				}
				$items[] = self::entry( $item, (array) ( $entry['deal'] ?? array() ) );
			}
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/rss+xml; charset=' . get_option( 'blog_charset' ), true );
			// Feed-Leser fragen oft – kurz zwischenspeichern lassen; einen leeren Feed nach einem Fehler (API gestört,
			// Abfrage-Budget aufgebraucht) nicht
			header( $result['error'] ? 'Cache-Control: no-store' : 'Cache-Control: public, max-age=900' );
		}
		self::print_xml( $items, $types );
	}

	/**
	 * Ein Eintrag aus einem Presenter-Item. Reine Funktion (testbar).
	 *
	 * @param array $item Presenter::item().
	 * @param array $deal { dropPercent, since }.
	 * @return array{title: string, link: string, guid: string, description: string, date: int, image: string}
	 */
	public static function entry( array $item, array $deal ): array {
		$best  = (array) $item['best'];
		$title = (string) ( $item['product']['title'] ?? '' );
		$drop  = (int) ( $deal['dropPercent'] ?? 0 );
		$price = (string) ( $best['price']['formatted'] ?? '' );
		$shop  = (string) ( $best['shop']['name'] ?? '' );
		$since = isset( $deal['since'] ) && is_string( $deal['since'] ) ? (int) strtotime( $deal['since'] . 'T00:00:00Z' ) : 0;
		$image = '';
		foreach ( (array) ( $item['product']['images'] ?? array() ) as $img ) {
			if ( is_array( $img ) && ! empty( $img['url'] ) ) {
				$image = (string) $img['url'];
				break;
			}
		}
		return array(
			'title'       => sprintf( '−%d %%: %s', $drop, $title ),
			'link'        => (string) ( $best['url'] ?? '' ),
			'guid'        => (string) ( $item['product']['id'] ?? '' ) . '@' . (string) ( $deal['since'] ?? '' ),
			'description' => sprintf(
				/* translators: 1: price, 2: shop, 3: saving in percent */
				__( 'Ad · %1$s at %2$s – %3$d %% cheaper than the lowest price in the previous 30 days.', 'affilinode' ),
				$price,
				$shop,
				$drop
			),
			'date'        => $since,
			'image'       => $image,
		);
	}

	/**
	 * RSS 2.0 aus den Einträgen. Reine Funktion bis auf Name und Adresse der Website.
	 *
	 * @param array<int, array> $items  entry().
	 * @param string[]          $types  Kategorien des Feeds.
	 */
	public static function xml( array $items, array $types ): string {
		ob_start();
		self::print_xml( $items, $types );
		return (string) ob_get_clean();
	}

	/**
	 * RSS 2.0 ausgeben; jeder Wert wird direkt beim echo escaped (Text mit esc_xml, Adressen mit esc_url).
	 *
	 * @param array<int, array> $items  entry().
	 * @param string[]          $types  Kategorien des Feeds.
	 */
	public static function print_xml( array $items, array $types ): void {
		$name = (string) get_bloginfo( 'name' );
		$home = (string) home_url( '/' );
		$self = add_query_arg( array( 'type' => $types ? implode( ',', $types ) : null ), (string) get_feed_link( self::FEED ) );
		/* translators: %s: site name */
		$title = sprintf( __( '%s – Deals', 'affilinode' ), $name );

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/"><channel>';
		echo '<title>' . esc_xml( $title ) . '</title>';
		echo '<link>' . esc_url( $home ) . '</link>';
		echo '<atom:link href="' . esc_url( $self ) . '" rel="self" type="application/rss+xml"/>';
		echo '<description>' . esc_xml( __( 'Products whose price has just dropped noticeably. Contains advertising links (ad).', 'affilinode' ) ) . '</description>';
		echo '<language>' . esc_xml( (string) get_bloginfo( 'language' ) ) . '</language>';
		echo '<ttl>15</ttl>';
		foreach ( $items as $item ) {
			echo '<item>';
			echo '<title>' . esc_xml( (string) $item['title'] ) . '</title>';
			echo '<link>' . esc_url( (string) $item['link'] ) . '</link>';
			echo '<guid isPermaLink="false">' . esc_xml( (string) $item['guid'] ) . '</guid>';
			echo '<description>' . esc_xml( (string) $item['description'] ) . '</description>';
			if ( $item['date'] > 0 ) {
				echo '<pubDate>' . esc_xml( gmdate( DATE_RSS, (int) $item['date'] ) ) . '</pubDate>';
			}
			if ( '' !== $item['image'] && '' !== esc_url( (string) $item['image'] ) ) {
				echo '<media:content url="' . esc_url( (string) $item['image'] ) . '" medium="image"/>';
			}
			echo '</item>';
		}
		echo '</channel></rss>';
	}
}
