<?php
/**
 * „Shop my Look“ – [affilinode_look id="…"] (#172).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/looks-test.php): Code aus dem Attribut lesen
 * (auch aus der kopierten Adresse …/look/<code>), Anzeige-Modell aus GET /v1/looks/:code bauen (Bilder mit Punkten,
 * Einträge mit Preis und Knopf), Link-Attribute samt Tracking setzen.
 *
 * Ein Look sind Bilder eines Creators mit Punkten (Position in % – passt sich jeder Breite an), je Punkt ein Produkt
 * oder Kurzlink. Ohne JavaScript bedienbar: Die Punkte sind Anker auf den Eintrag der Liste unter dem Bild, dort stehen
 * Preis, Shop und Knopf. Amazon-Knöpfe führen direkt zu Amazon („Bei Amazon ansehen“); Amazon-Preise nur aus der API
 * und höchstens 24 Stunden alt (auch aus dem Cache). Alle anderen Ziele laufen über den Klickzähler des Looks (Zählung
 * je Punkt im Dashboard, Herkunft „WordPress-Plugin“). Auf AMP-Seiten nur Bilder und Liste – ohne Punkte und ohne
 * eigenes CSS (Amp::NOT_AMP), damit das CSS-Limit hält.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Looks {

	/** Box-Art für Tracking, Awin clickref4 (#131) und Klickstatistik. */
	public const KIND = 'look';

	/** Code eines Looks wie LOOK_CODE_PATTERN in @ac/shared. */
	public const CODE_PATTERN = '/^[a-z0-9]{10}$/';

	/**
	 * Code aus dem Attribut id: der Code selbst oder die kopierte Adresse (…/look/<code>); sonst ''.
	 */
	public static function code( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		if ( preg_match( self::CODE_PATTERN, $raw ) ) {
			return $raw;
		}
		return preg_match( '#/look/([a-z0-9]{10})(?:[/?\#]|$)#', $raw, $m ) ? $m[1] : '';
	}

	/** Position eines Punkts in % (0–100, zwei Nachkommastellen) als CSS-Wert. */
	public static function position( $value ): string {
		$n = is_numeric( $value ) ? (float) $value : 0.0;
		$n = max( 0.0, min( 100.0, $n ) );
		return rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' ) . '%';
	}

	/**
	 * Darf der Preis eines Eintrags erscheinen? Amazon nur höchstens 24 Stunden nach der Prüfung (die API liefert ältere
	 * gar nicht, der Cache darf sie nicht verlängern), andere Shops immer.
	 *
	 * @param array $item publicLookItem.
	 */
	public static function price_visible( array $item, int $now ): bool {
		if ( null === ( $item['price'] ?? null ) || '' === (string) $item['price'] ) {
			return false;
		}
		if ( empty( $item['amazon'] ) && 'amazon' !== (string) ( $item['shop']['type'] ?? '' ) ) {
			return true;
		}
		$checked = strtotime( (string) ( $item['priceCheckedAt'] ?? '' ) );
		return false !== $checked && $now - $checked <= Presenter::AMAZON_MAX_AGE && $checked <= $now + 300;
	}

	/**
	 * Text des Knopfs: Amazon ausdrücklich, Suche als Suche, sonst „Zum Angebot bei …“ bzw. „Zum Shop“.
	 *
	 * @param array $item publicLookItem.
	 */
	public static function button( array $item ): string {
		$shop   = (string) ( $item['shop']['name'] ?? '' );
		$amazon = ! empty( $item['amazon'] );
		if ( 'search' === ( $item['target'] ?? '' ) ) {
			/* translators: %s: shop name */
			return $amazon ? __( 'Search on Amazon', 'affilinode' ) : ( '' !== $shop ? sprintf( __( 'Search on %s', 'affilinode' ), $shop ) : __( 'Go to shop', 'affilinode' ) );
		}
		if ( $amazon ) {
			return __( 'View on Amazon', 'affilinode' );
		}
		/* translators: %s: shop name */
		return '' !== $shop ? sprintf( __( 'View offer at %s', 'affilinode' ), $shop ) : __( 'Go to shop', 'affilinode' );
	}

	/**
	 * Anzeige-Modell: Bilder mit Punkten, Einträge (nur mit Ziel oder Hinweis), Angebote für den Hinweis (Preisstand,
	 * Amazon-Partnerhinweis). Bilder ohne gültige Adresse fallen weg; Punkte ohne Eintrag ebenso.
	 *
	 * @param array $data publicLook.
	 */
	public static function model( array $data, int $now ): array {
		$items  = array();
		$offers = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || '' === (string) ( $item['hotspotId'] ?? '' ) ) {
				continue;
			}
			$show    = self::price_visible( $item, $now );
			$amazon  = ! empty( $item['amazon'] );
			$items[] = array(
				'id'         => (string) $item['hotspotId'],
				'number'     => (int) ( $item['number'] ?? 0 ),
				'label'      => (string) ( $item['label'] ?? '' ),
				'title'      => (string) ( $item['title'] ?? '' ),
				'image'      => is_array( $item['image'] ?? null ) ? $item['image'] : null,
				'price'      => $show ? (string) $item['price'] : '',
				'old_price'  => $show ? (string) ( $item['oldPrice'] ?? '' ) : '',
				'price_note' => ! $show && $amazon && null !== ( $item['url'] ?? null ),
				'url'        => (string) ( $item['url'] ?? '' ),
				'amazon'     => $amazon,
				'shop'       => is_array( $item['shop'] ?? null ) ? $item['shop'] : array(),
				'button'     => self::button( $item ),
			);
			if ( '' !== (string) ( $item['url'] ?? '' ) ) {
				$offers[] = array(
					'shop'     => array(
						'type' => $amazon ? 'amazon' : (string) ( $item['shop']['type'] ?? '' ),
						'name' => (string) ( $item['shop']['name'] ?? '' ),
					),
					'url'      => (string) $item['url'],
					'_checked' => $show ? (int) strtotime( (string) $item['priceCheckedAt'] ) : 0,
				);
			}
		}
		$ids    = array_column( $items, 'id' );
		$images = array();
		foreach ( (array) ( $data['images'] ?? array() ) as $image ) {
			// Nur http(s) bzw. Bild-Data-URIs (Demo) – nie javascript: o. Ä.
			if ( ! is_array( $image ) || ! preg_match( '#^(https?://|data:image/)#i', (string) ( $image['url'] ?? '' ) ) || '' === View::url( (string) $image['url'] ) ) {
				continue;
			}
			$spots = array();
			foreach ( (array) ( $image['hotspots'] ?? array() ) as $spot ) {
				if ( is_array( $spot ) && in_array( (string) ( $spot['id'] ?? '' ), $ids, true ) ) {
					$spots[] = array(
						'id'        => (string) $spot['id'],
						'number'    => (int) ( $spot['number'] ?? 0 ),
						'left'      => self::position( $spot['x'] ?? 0 ),
						'top'       => self::position( $spot['y'] ?? 0 ),
						'label'     => (string) ( $spot['label'] ?? '' ),
						'available' => ! empty( $spot['available'] ),
					);
				}
			}
			$images[] = array(
				'url'     => (string) $image['url'],
				'width'   => (int) ( $image['width'] ?? 0 ),
				'height'  => (int) ( $image['height'] ?? 0 ),
				'alt'     => (string) ( $image['alt'] ?? '' ),
				'caption' => (string) ( $image['caption'] ?? '' ),
				'spots'   => $spots,
			);
		}
		return array(
			'code'        => (string) ( $data['code'] ?? '' ),
			'title'       => (string) ( $data['title'] ?? '' ),
			'description' => (string) ( $data['description'] ?? '' ),
			'images'      => $images,
			'items'       => $items,
			'offers'      => $offers,
		);
	}

	/**
	 * Attribute des Knopfs: rel sponsored, Tracking-ID des Beitrags für Amazon (View::offer_url), neuer Tab nach
	 * Einstellung, Klickzählung bzw. AMP-Analytics wie die übrigen Boxen.
	 *
	 * @param array $item Eintrag aus model().
	 * @param array $ctx  Darstellungskontext.
	 */
	public static function link_attrs( array $item, array $ctx ): array {
		$offer = array(
			'url'  => (string) $item['url'],
			'shop' => (array) $item['shop'] + ( $item['amazon'] ? array( 'type' => 'amazon' ) : array() ),
		);
		$attrs = array(
			'href' => View::offer_url( $offer, array( 'kind' => self::KIND ) + $ctx ),
			'rel'  => 'sponsored nofollow noopener',
		);
		if ( ! empty( $ctx['new_tab'] ) ) {
			$attrs['target'] = '_blank';
		}
		if ( Amp::is_request() ) {
			$attrs['data-vars-affilinode-shop'] = (string) ( $item['shop']['name'] ?? '' );
			$attrs['data-vars-affilinode-kind'] = self::KIND;
		} elseif ( ! empty( $ctx['track']['on'] ) ) {
			$attrs['data-acp-shop']  = (string) ( $item['shop']['name'] ?? '' );
			$attrs['data-acp-track'] = (string) wp_json_encode(
				array(
					'productId' => '',
					'product'   => (string) $item['title'],
					'shop'      => (string) ( $item['shop']['name'] ?? '' ),
					'shopType'  => $item['amazon'] ? 'amazon' : (string) ( $item['shop']['type'] ?? '' ),
					'template'  => self::KIND,
					'country'   => (string) ( $ctx['country'] ?? '' ),
					'postId'    => ! empty( $ctx['post'] ) ? (int) $ctx['post'] : null,
				)
			);
		}
		if ( ! empty( $ctx['box_stats'] ) ) {
			$attrs['data-acp-kind']  = self::KIND;
			$attrs['data-acp-title'] = 'short';
		}
		return $attrs;
	}
}
