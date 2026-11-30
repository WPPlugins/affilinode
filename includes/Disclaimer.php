<?php
/**
 * Affiliate-Hinweis: unter jeder Darstellung oder einmal pro Beitrag am Ende des Inhalts.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Disclaimer {

	/** @var array<int, array{texts: array, amazon: bool}> Zurückgestellte Hinweise je Beitrag. */
	private static array $deferred = array();

	public static function register_hooks(): void {
		add_filter( 'the_content', array( self::class, 'append' ), 99 );
	}

	/**
	 * Modus für eine Darstellung.
	 *
	 * full   Hinweis, Preisangabe und ggf. Amazon-Hinweis direkt unter der Darstellung
	 * price  nur „Anzeige“ + Preisangabe (Hinweis ist ausgeschaltet oder folgt am Ende des Beitrags)
	 * none   keine Angebote gezeigt
	 *
	 * @param array<string, string>  $texts  I18n::texts().
	 * @param array<int, array>      $offers Gezeigte Angebote.
	 * @return array{mode: string, amazon: bool}
	 */
	public static function context( array $texts, array $offers ): array {
		$amazon = false;
		foreach ( $offers as $offer ) {
			// Partnerhinweis nur bei Angeboten über die Amazon-Associates, nicht bei Links von Seller-Netzwerken
			$amazon = $amazon || View::is_associates_offer( (array) $offer );
		}
		if ( ! $offers ) {
			return array(
				'mode'   => 'none',
				'amazon' => false,
			);
		}
		if ( '' === $texts['disclaimer'] ) {
			return array(
				'mode'   => 'price',
				'amazon' => $amazon,
			);
		}
		if ( 'end' === Settings::get( 'disclaimer_position' ) && function_exists( 'doing_filter' ) && doing_filter( 'the_content' ) ) {
			$post_id = (int) get_the_ID();
			if ( $post_id ) {
				self::$deferred[ $post_id ] = array(
					'texts'  => $texts,
					'amazon' => $amazon || ! empty( self::$deferred[ $post_id ]['amazon'] ),
				);
				return array(
					'mode'   => 'price',
					'amazon' => $amazon,
				);
			}
		}
		return array(
			'mode'   => 'full',
			'amazon' => $amazon,
		);
	}

	/**
	 * Zurückgestellten Hinweis einmal ans Ende des Inhalts hängen.
	 *
	 * @param string $content Beitragsinhalt.
	 */
	public static function append( $content ) {
		$post_id = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		if ( ! $post_id || ! isset( self::$deferred[ $post_id ] ) ) {
			return $content;
		}
		$data = self::$deferred[ $post_id ];
		unset( self::$deferred[ $post_id ] );

		$html = Plugin::instance()->shortcodes()->renderer()->render(
			'partials/disclaimer',
			array(
				'offers' => array(),
				'ctx'    => array(
					'texts' => $data['texts'],
					'disc'  => array(
						'mode'   => 'end',
						'amazon' => $data['amazon'],
					),
				),
			)
		);
		return $content . $html;
	}
}
