<?php
/**
 * „Shop my Look“ [affilinode_look] (#172).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Looks;

defined( 'ABSPATH' ) || exit;

final class LookBox extends Box {

	/**
	 * Look aus dem Dashboard (Looks.php) über GET /v1/looks/:code, kurz gecacht: Bilder mit Punkten, darunter die
	 * Produktliste. Ohne Treffer sehen nur Redakteure einen Hinweis; Besucher sehen nichts.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$code = Looks::code( (string) $a['id'] );
		if ( '' === $code ) {
			/* translators: %s: value of the attribute id */
			return $this->editor_note( sprintf( __( 'affilinode: id="%s" is not the code of a look (affilinode dashboard → Links → Shop my Look → Share).', 'affilinode' ), sanitize_text_field( (string) $a['id'] ) ) );
		}
		$result = $this->repository->look( $code, $scope['locale'], $scope['country'] );
		if ( null === $result['data'] ) {
			if ( '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the look could not be loaded (published?): %s', 'affilinode' ), $result['message'] ) );
			}
			$this->shortcodes->mark_failed( $result['error'] );
			return $result['error'] ? $this->editor_note( __( 'affilinode: the look could not be loaded (API unreachable or not configured).', 'affilinode' ) ) : '';
		}
		$look = Looks::model( $result['data'], time() );
		if ( ! $look['images'] ) {
			return $this->editor_note( __( 'affilinode: this look has no pictures yet (affilinode dashboard → Shop my Look).', 'affilinode' ) );
		}
		$title = trim( (string) $a['title'] );
		$ctx   = $this->with_disclaimer( $this->ctx( $scope, Looks::KIND ), $look['offers'] );
		return $this->renderer()->render(
			'look',
			array(
				'look'    => $look + array(
					'heading'    => '0' === $title ? '' : ( '' !== $title ? $title : $look['title'] ),
					'show_title' => '0' !== $title,
				),
				'heading' => '3' === (string) $a['heading'] ? 3 : 2,
				'ctx'     => $ctx,
			)
		);
	}
}
