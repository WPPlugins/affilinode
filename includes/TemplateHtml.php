<?php
/**
 * Fertiges, sicheres HTML für eigene Vorlagen (#79) – Ausgabe der Helfer (Button, Sterne, Hinweis, Galerie …) bzw.
 * die Attribute eines Affiliate-Links ({{{link_attrs}}}).
 *
 * Nur Werte dieser Klasse gibt TemplateLanguage ungeescaped aus ({{{…}}}); jeder andere Wert wird escaped. Die Werte
 * entstehen ausschließlich im Plugin (CustomTemplates::data()), nie aus Eingaben der Vorlage.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TemplateHtml {

	/**
	 * @param string                    $html  Fertiges HTML (von Helfern bzw. Templates escaped erzeugt).
	 * @param array<string, mixed>|null $attrs Attribute eines Affiliate-Links (View::link_attr_list()), sonst null.
	 */
	public function __construct( public readonly string $html, public readonly ?array $attrs = null ) {}

	/**
	 * Attribute eines Affiliate-Links für `<a {{{link_attrs}}}>`.
	 *
	 * @param array<string, mixed> $attrs Name => Wert (unescaped; Ausgabe über View::attrs_html()).
	 */
	public static function attrs( array $attrs ): self {
		return new self( '', $attrs );
	}

	/** Link-Attribute statt HTML? */
	public function is_attrs(): bool {
		return null !== $this->attrs;
	}

	/** Leer (für Bedingungen wie {{#if button}})? */
	public function is_empty(): bool {
		return $this->is_attrs() ? ! $this->attrs : '' === trim( $this->html );
	}
}
