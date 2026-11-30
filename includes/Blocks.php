<?php
/**
 * Echte Blöcke für den Block-Editor – eine Darstellung je Block.
 *
 * Die Blöcke sind nur eine andere Eingabe für dieselben Shortcodes: Attribute, Standardwerte und
 * Ausgabe kommen aus Shortcodes::defaults() bzw. Shortcodes::shortcode(). Damit gibt es keine zweite
 * Wahrheit – ein Beitrag mit Block und ein Beitrag mit Shortcode zeigen dasselbe.
 *
 * Die Beschreibung der Felder (Beschriftungen, Auswahllisten, Grenzen) entsteht hier in PHP und geht
 * als `window.affilinodeBlocks` an das Editor-Skript. So sind die Texte übersetzt, ohne dass für JavaScript
 * eigene Übersetzungsdateien nötig wären, und assets/js/blocks.js bleibt eine reine Anzeige.
 *
 * Der alte Block „affilinode“ (Generator.php) bleibt bestehen: vorhandene Beiträge laufen unverändert.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Blocks {

	public const PREFIX = 'affilinode/';

	/**
	 * Namensraum der Blöcke bis 0.29. Beiträge enthalten noch `<!-- wp:affiliate-central/product … -->`; diese
	 * Blöcke bleiben (im Inserter versteckt) registriert, rendern wie bisher und lassen sich umwandeln.
	 */
	public const LEGACY_PREFIX = 'affiliate-central/';

	public const HANDLE = 'affilinode-blocks';

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
	}

	/** Name ohne Präfix zu einem (ggf. alten) Blocknamen dieses Plugins; '' bei fremden Blöcken. */
	public static function key( string $name ): string {
		foreach ( array( self::PREFIX, self::LEGACY_PREFIX ) as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return substr( $name, strlen( $prefix ) );
			}
		}
		return '';
	}

	/**
	 * Beschreibung aller Blöcke: Name ohne Präfix => Angaben.
	 *
	 * Feld: array( Attribut, Typ, Beschriftung, Zusatz ). Typen:
	 *   product   – ein Produkt suchen und wählen
	 *   products  – mehrere Produkte, Reihenfolge änderbar (Zusatz: min, max)
	 *   list      – gespeicherte Liste wählen
	 *   view      – Kategorie-Sicht wählen („Zigbee-Steckdosen“)
	 *   categories – Produktarten ankreuzen (Wert: Schlüssel mit Komma, leer = alle)
	 *   category  – eine Produktart wählen (leer = alle)
	 *   system    – ein System des Kompatibilitäts-Checks wählen (<art>:<wert>, leer = Besucher wählen)
	 *   select    – Auswahlliste (Zusatz: Werte als array( array( Wert, Beschriftung ) ))
	 *   toggle    – Schalter (Zusatz: array( Wert an, Wert aus ))
	 *   number    – Zahl (Zusatz: array( min, max ))
	 *   text      – Freitext
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function spec(): array {
		$yes_no  = array( 'on' => '1', 'off' => '0' );
		$off_on  = array( 'on' => '1', 'off' => '' );
		// Welcher Titel: leer = Einstellung der Site (Darstellung → Produkttitel in Boxen)
		$title_styles = array(
			array( '', __( 'As configured', 'affilinode' ) ),
			array( 'short', __( 'Short', 'affilinode' ) ),
			array( 'detailed', __( 'Detailed', 'affilinode' ) ),
		);
		$columns = array(
			array( '2', '2' ),
			array( '3', '3' ),
			array( '4', '4' ),
		);
		$shops   = array(
			array( 'best', __( 'Cheapest shop', 'affilinode' ) ),
			array( 'amazon', 'Amazon' ),
			array( 'ebay', 'eBay' ),
			array( 'awin', 'Awin' ),
		);
		// Eigene Amazon-Tracking-ID (TrackingId.php) – bei allen Darstellungen mit Affiliate-Links, jeweils als letztes Feld
		$tracking = array( 'tracking', 'text', __( 'Amazon tracking ID (empty = post or website)', 'affilinode' ) );
		// Sortieren und Filtern mehrerer Produkte (#69, Shortcodes::arrangement())
		$sorts     = self::sort_options();
		$available = array( 'only_available', 'toggle', __( 'Only available products', 'affilinode' ), $off_on );
		/* translators: Not a placeholder: "%" is the percent sign, "…" stands for the input field. */
		$discount = array( 'min_discount', 'number', __( 'At least … % discount (not with Amazon)', 'affilinode' ), array( 'min' => 0, 'max' => 95 ) );
		$brand    = array( 'brand', 'text', __( 'Only these brands (comma-separated)', 'affilinode' ) );
		// Nicht verfügbare Einzeldarstellung ausblenden (#69): Box und Button folgen sonst der Einstellung
		$hide = array(
			'hide_unavailable',
			'select',
			__( 'When unavailable', 'affilinode' ),
			array(
				array( '', __( 'As set in the settings', 'affilinode' ) ),
				array( '1', __( 'Hide', 'affilinode' ) ),
				array( '0', __( 'Always show', 'affilinode' ) ),
			),
		);
		// Seit #50: „In den Amazon-Warenkorb“ bei Amazon-Buttons dieser Box ('' = Einstellung)
		$cart        = array(
			'cart',
			'select',
			__( 'Amazon cart button', 'affilinode' ),
			array(
				array( '', __( 'As set in the settings', 'affilinode' ) ),
				array( '1', __( 'Add to the Amazon cart', 'affilinode' ) ),
				array( '0', __( 'Normal button', 'affilinode' ) ),
			),
		);
		$hide_inline = array( 'hide_unavailable', 'toggle', __( 'Hide when unavailable', 'affilinode' ), $off_on );
		// Karussell (#80): als Darstellung (template="carousel") und optionaler automatischer Wechsel
		$carousel = array( 'carousel', __( 'Carousel', 'affilinode' ) );
		$autoplay = array( 'autoplay', 'number', __( 'Carousel: change automatically every … seconds (0 = off)', 'affilinode' ), array( 'min' => 0, 'max' => Shortcodes::AUTOPLAY['max'] ) );
		// Ebene der Überschrift der Fakten- und Reise-Boxen
		$level = array(
			'heading',
			'select',
			__( 'Heading level', 'affilinode' ),
			array(
				array( '2', 'H2' ),
				array( '3', 'H3' ),
			),
		);
		$spec  = array(
			'product'        => array(
				'tag'         => 'affilinode_product',
				'title'       => __( 'Product box', 'affilinode' ),
				'description' => __( 'A single product with image, specs, price and button.', 'affilinode' ),
				'icon'        => 'products',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'box', __( 'Box', 'affilinode' ) ),
							array( 'horizontal', __( 'Horizontal', 'affilinode' ) ),
							array( 'compact', __( 'Compact', 'affilinode' ) ),
							array( 'card', __( 'Card', 'affilinode' ) ),
						),
					),
					array( 'thumbs', 'toggle', __( 'More images', 'affilinode' ), $yes_no ),
					array( 'variants', 'toggle', __( 'Variant picker', 'affilinode' ), $off_on ),
					array( 'spare_parts', 'toggle', __( 'Spare parts', 'affilinode' ), $off_on ),
					// Seit #108: Alternativen unter der Box ('' = Einstellung)
					array(
						'alternatives',
						'select',
						__( 'Alternatives below the box', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( '1', __( 'Show', 'affilinode' ) ),
							array( '0', __( 'Hide', 'affilinode' ) ),
						),
					),
					// Seit #110: „Auf einen Blick“ unter der Box ('' = Einstellung)
					array(
						'glance',
						'select',
						__( '“At a glance” below the box', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( '1', __( 'Show', 'affilinode' ) ),
							array( '0', __( 'Hide', 'affilinode' ) ),
						),
					),
					// Seit #115: Gutscheine des Händlers unter der Box ('' = Einstellung)
					array(
						'coupons',
						'select',
						__( 'Vouchers below the box', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( '1', __( 'Show', 'affilinode' ) ),
							array( '0', __( 'Hide', 'affilinode' ) ),
						),
					),
					// Seit #121: Hinweis auf den günstigeren Stückpreis im Pack und Box „Packungsgrößen“ darunter
					array(
						'packs',
						'select',
						__( 'Note on the cheaper price per piece in a pack', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( 'hint', __( 'Show', 'affilinode' ) ),
							array( 'off', __( 'Hide', 'affilinode' ) ),
						),
					),
					array(
						'packs_box',
						'select',
						__( 'Pack sizes below the box', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( '1', __( 'Show', 'affilinode' ) ),
							array( '0', __( 'Hide', 'affilinode' ) ),
						),
					),
					array( 'rating', 'toggle', __( 'Test rating in the box', 'affilinode' ), $off_on ),
					// Seit #129: „Wieder verfügbar“-Formular darunter, solange das Produkt nicht lieferbar ist
					array( 'stock_alert', 'toggle', __( 'Back-in-stock notification below the box', 'affilinode' ), $off_on ),
					array( 'docs', 'toggle', __( 'Downloads (data sheet, manual, energy label)', 'affilinode' ), $off_on ),
					array( 'title_style', 'select', __( 'Title', 'affilinode' ), $title_styles ),
					array( 'title', 'text', __( 'Custom title', 'affilinode' ) ),
					$hide,
					$cart,
					$tracking,
				),
			),
			'products'       => array(
				'tag'         => 'affilinode_products',
				'title'       => __( 'Product grid', 'affilinode' ),
				'description' => __( 'Several products side by side.', 'affilinode' ),
				'icon'        => 'grid-view',
				'fields'      => array(
					array( 'ids', 'products', __( 'Products', 'affilinode' ), array( 'min' => 1, 'max' => 24 ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'card', __( 'Card', 'affilinode' ) ),
							array( 'box', __( 'Box', 'affilinode' ) ),
							array( 'horizontal', __( 'Horizontal', 'affilinode' ) ),
							array( 'compact', __( 'Compact', 'affilinode' ) ),
							$carousel,
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					$autoplay,
					array( 'rating', 'toggle', __( 'Test rating in the box', 'affilinode' ), $off_on ),
					array( 'sort', 'select', __( 'Sort by', 'affilinode' ), $sorts ),
					$available,
					$discount,
					$brand,
					array( 'limit', 'number', __( 'At most … products (0 = all)', 'affilinode' ), array( 'min' => 0, 'max' => 24 ) ),
					$cart,
					$tracking,
				),
			),
			'list'           => array(
				'tag'         => 'affilinode_list',
				'title'       => __( 'Product list', 'affilinode' ),
				'description' => __( 'A list maintained in affilinode, always up to date.', 'affilinode' ),
				'icon'        => 'editor-ul',
				'fields'      => array(
					array( 'id', 'list', __( 'List', 'affilinode' ) ),
					array( 'view', 'view', __( 'Or: category view', 'affilinode' ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
							$carousel,
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					$autoplay,
					array( 'limit', 'number', __( 'At most … entries (0 = all)', 'affilinode' ), array( 'min' => 0, 'max' => 100 ) ),
					array( 'title', 'toggle', __( 'Show the list title', 'affilinode' ), $yes_no ),
					array( 'ranking', 'toggle', __( 'Show rankings', 'affilinode' ), $off_on ),
					array(
						'replace',
						'select',
						__( 'Products that are gone', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( 'notice', __( 'Replace, with a note', 'affilinode' ) ),
							array( 'silent', __( 'Replace, without a note', 'affilinode' ) ),
							array( 'off', __( 'Leave as is', 'affilinode' ) ),
						),
					),
					array( 'sort', 'select', __( 'Sort by', 'affilinode' ), $sorts ),
					$available,
					$discount,
					$brand,
					$cart,
					$tracking,
				),
			),
			'amazon-list'    => array(
				'tag'         => 'affilinode_amazon_list',
				'title'       => __( 'Amazon bestsellers', 'affilinode' ),
				'description' => __( 'Bestsellers or new releases on Amazon for a search term, updated by affilinode at most every 24 hours.', 'affilinode' ),
				'icon'        => 'chart-bar',
				'fields'      => array(
					array( 'keyword', 'text', __( 'Search term (e.g. headphones)', 'affilinode' ) ),
					array(
						'sort',
						'select',
						__( 'Kind', 'affilinode' ),
						array(
							array( 'bestseller', __( 'Bestsellers', 'affilinode' ) ),
							array( 'new', __( 'New releases', 'affilinode' ) ),
						),
					),
					array( 'limit', 'number', __( 'Number of products', 'affilinode' ), array( 'min' => 1, 'max' => Shortcodes::AMAZON_LIST['max'] ) ),
					array( 'node', 'text', __( 'Amazon category (browse node ID, optional)', 'affilinode' ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
							$carousel,
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					$autoplay,
					array( 'title', 'toggle', __( 'Show the list title', 'affilinode' ), $yes_no ),
					array( 'ranking', 'toggle', __( 'Show rankings', 'affilinode' ), $off_on ),
					// sort ist hier die Listenart – die Sortierung der gezeigten Produkte heißt order
					array( 'order', 'select', __( 'Sort by', 'affilinode' ), $sorts ),
					$available,
					$discount,
					$brand,
					$tracking,
				),
			),
			'deals'          => array(
				'tag'         => 'affilinode_deals',
				'title'       => __( 'Deals', 'affilinode' ),
				'description' => __( 'Products whose price has just dropped noticeably – optionally only from selected categories.', 'affilinode' ),
				'icon'        => 'tag',
				'fields'      => array(
					array( 'type', 'categories', __( 'Categories (none selected = all)', 'affilinode' ) ),
					/* translators: Not a placeholder: "%" is the percent sign, "…" stands for the input field. */
					array( 'min', 'number', __( 'At least … % cheaper', 'affilinode' ), array( 'min' => 3, 'max' => 80 ) ),
					array( 'filter', 'text', __( 'Feature filter (e.g. matter=native)', 'affilinode' ) ),
					/* translators: Not a placeholder: "…" stands for the input field (number of days). */
					array( 'best', 'number', __( 'Only lowest prices of the last … days (7–365, empty = off)', 'affilinode' ), array( 'min' => 7, 'max' => 365 ) ),
					/* translators: Not a placeholder: "…" stands for the input field (number of shops). */
					array( 'min_offers', 'number', __( 'At least … shops with a price (1–10, empty = off)', 'affilinode' ), array( 'min' => 1, 'max' => 10 ) ),
					array( 'limit', 'number', __( 'At most … deals', 'affilinode' ), array( 'min' => 1, 'max' => 24 ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'list', __( 'Stacked', 'affilinode' ) ),
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							$carousel,
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					$autoplay,
					array( 'title', 'text', __( 'Heading (empty = “Current deals”)', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					array( 'sort', 'select', __( 'Sort by', 'affilinode' ), $sorts ),
					$brand,
					$tracking,
				),
			),
			// Seit 0.34.0: Produkte zum übermittelten Beitrag (Inhalte per API, ContentSync.php)
			'context'        => array(
				'tag'         => 'affilinode_context',
				'title'       => __( 'Related to this article', 'affilinode' ),
				'description' => __( 'Matching products for this post – from the post content sent to affilinode, with the reason for each suggestion.', 'affilinode' ),
				'icon'        => 'lightbulb',
				'fields'      => array(
					array( 'limit', 'number', __( 'At most … products', 'affilinode' ), array( 'min' => 1, 'max' => 12 ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
							$carousel,
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					$autoplay,
					array( 'title', 'text', __( 'Heading (empty = “Related to this article”)', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			'offers'         => array(
				'tag'         => 'affilinode_offers',
				'title'       => __( 'Price comparison', 'affilinode' ),
				'description' => __( 'All offers for a product, sorted by price.', 'affilinode' ),
				'icon'        => 'money-alt',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'limit', 'number', __( 'At most … offers', 'affilinode' ), array( 'min' => 1, 'max' => 50 ) ),
					array( 'header', 'toggle', __( 'Show the header', 'affilinode' ), $yes_no ),
					array( 'only_available', 'toggle', __( 'Only offers in stock', 'affilinode' ), $off_on ),
					// Seit #121: Packungsgrößen – Reiter je Größe und/oder Hinweis ('' = Einstellung)
					array(
						'packs',
						'select',
						__( 'Pack sizes', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( 'off', __( 'Off', 'affilinode' ) ),
							array( 'hint', __( 'Only the note', 'affilinode' ) ),
							array( 'tabs', __( 'Tabs and note', 'affilinode' ) ),
						),
					),
					$cart,
					$tracking,
				),
			),
			// Seit #121: je Packungsgröße das günstigste Angebot mit Stückpreis und Ersparnis je Stück
			'packs'          => array(
				'tag'         => 'affilinode_packs',
				'title'       => __( 'Pack sizes', 'affilinode' ),
				'description' => __( 'Single, 2-pack, 3-pack …: per size the cheapest offer with total price, price per piece and saving per piece – the best price per piece highlighted.', 'affilinode' ),
				'icon'        => 'screenoptions',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array(
						'sort',
						'select',
						__( 'Sort by', 'affilinode' ),
						array(
							array( 'quantity', __( 'Number of pieces', 'affilinode' ) ),
							array( 'unit', __( 'Price per piece', 'affilinode' ) ),
						),
					),
					array( 'only_available', 'toggle', __( 'Hide sizes without an available offer', 'affilinode' ), $off_on ),
					array( 'title', 'text', __( 'Heading (empty = “Pack sizes”, 0 = none)', 'affilinode' ) ),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', __( 'H2 – sections of the page', 'affilinode' ) ),
							array( '3', __( 'H3 – below an existing heading', 'affilinode' ) ),
						),
					),
					$tracking,
				),
			),
			'details'        => array(
				'tag'         => 'affilinode_details',
				'title'       => __( 'Product details', 'affilinode' ),
				'description' => __( 'Description, pros and cons and technical data of a product.', 'affilinode' ),
				'icon'        => 'media-text',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array(
						'show',
						'select',
						__( 'Sections', 'affilinode' ),
						array(
							array( 'description,proscons,specs', __( 'Description, pros and cons, technical data', 'affilinode' ) ),
							array( 'description,proscons', __( 'Description, pros and cons', 'affilinode' ) ),
							array( 'description', __( 'Description only', 'affilinode' ) ),
							array( 'proscons', __( 'Pros and cons only', 'affilinode' ) ),
							array( 'specs', __( 'Technical data only', 'affilinode' ) ),
						),
					),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', __( 'H2 – sections of the page', 'affilinode' ) ),
							array( '3', __( 'H3 – below an existing heading', 'affilinode' ) ),
						),
					),
				),
			),
			// Testbewertung (#68): Note aus dem Dashboard oder aus der Seitenleiste „affilinode: Testbewertung“ des Beitrags
			'rating'         => array(
				'tag'         => 'affilinode_rating',
				'title'       => __( 'Test review', 'affilinode' ),
				'description' => __( 'Your own test of a product: score, test date, verdict, criteria, pros and cons and a button to the best offer.', 'affilinode' ),
				'icon'        => 'awards',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Custom heading', 'affilinode' ) ),
					array( 'criteria', 'toggle', __( 'Criteria', 'affilinode' ), $yes_no ),
					array( 'proscons', 'toggle', __( 'Pros and cons', 'affilinode' ), $yes_no ),
					array( 'button', 'toggle', __( 'Button to the best offer', 'affilinode' ), $yes_no ),
					array( 'title_style', 'select', __( 'Title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			'compare'        => array(
				'tag'         => 'affilinode_compare',
				'title'       => __( 'Product comparison', 'affilinode' ),
				'description' => __( 'Compare two to five products in a table – or show a comparison table saved in affilinode.', 'affilinode' ),
				'icon'        => 'editor-table',
				'fields'      => array(
					array( 'ids', 'products', __( 'Products', 'affilinode' ), array( 'min' => 2, 'max' => 5 ) ),
					// Gespeicherte Vergleichstabelle aus dem Dashboard – dann sind keine Produkte nötig (blocks.js ready())
					array( 'table', 'text', __( 'Or: saved comparison table (ID from the affilinode dashboard)', 'affilinode' ) ),
					array( 'rows', 'text', __( 'Rows (e.g. price,rating,field:display_size – empty = all technical data)', 'affilinode' ) ),
					array( 'highlight', 'text', __( 'Highlighted product (position 1, 2 … or product ID)', 'affilinode' ) ),
					array( 'badge', 'text', __( 'Badge of the highlighted product (e.g. Test winner)', 'affilinode' ) ),
					$cart,
					$tracking,
				),
			),
			// Seit #132: „A vs B“ – zwei oder drei Produkte mit Urteil je Bereich, Fazit, Preisen und FAQ
			'versus'         => array(
				'tag'         => 'affilinode_versus',
				'title'       => __( '“A vs B” comparison', 'affilinode' ),
				'description' => __( 'Two or three products side by side: verdict per area from the data sheet (battery, display, performance …), the differences, who should buy which, prices and frequently asked questions.', 'affilinode' ),
				'icon'        => 'columns',
				'fields'      => array(
					array( 'ids', 'products', __( 'Products', 'affilinode' ), array( 'min' => Versus::PRODUCTS['min'], 'max' => Versus::PRODUCTS['max'] ) ),
					array( 'title', 'text', __( 'Heading (empty = “A vs. B”, 0 = none)', 'affilinode' ) ),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', __( 'H2 – sections of the page', 'affilinode' ) ),
							array( '3', __( 'H3 – below an existing heading', 'affilinode' ) ),
						),
					),
					array( 'faq', 'number', __( 'Frequently asked questions (0 = none, empty = 6)', 'affilinode' ), array( 'min' => 0, 'max' => Versus::FAQ['max'] ) ),
					array(
						'schema',
						'select',
						__( 'FAQ as structured data', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( '1', __( 'On', 'affilinode' ) ),
							array( '0', __( 'Off', 'affilinode' ) ),
						),
					),
					$tracking,
				),
			),
			'compare-picker' => array(
				'tag'         => 'affilinode_compare_picker',
				'title'       => __( 'Comparison picker', 'affilinode' ),
				'description' => __( 'Visitors choose for themselves which products are compared.', 'affilinode' ),
				'icon'        => 'forms',
				'fields'      => array(
					array( 'type', 'text', __( 'Product type (key, e.g. air_purifier)', 'affilinode' ) ),
					array( 'ids', 'products', __( 'Products to choose from (instead of a product type)', 'affilinode' ), array( 'min' => 0, 'max' => 24 ) ),
					array( 'max', 'number', __( 'At most … at a time', 'affilinode' ), array( 'min' => 2, 'max' => PublicRoutes::MAX_COMPARE ) ),
					array( 'title', 'text', __( 'Heading', 'affilinode' ) ),
					$tracking,
				),
			),
			// Seit #74: Produktsuche mit Facetten (Search.php)
			'search'         => array(
				'tag'         => 'affilinode_search',
				'title'       => __( 'Product search', 'affilinode' ),
				'description' => __( 'Search field with live results and filters (brand, price, availability, technical data) – visitors filter the catalog themselves.', 'affilinode' ),
				'icon'        => 'search',
				'fields'      => array(
					array( 'type', 'category', __( 'Category (empty = all products)', 'affilinode' ) ),
					array( 'facets', 'text', __( 'Filters (e.g. brand,price,availability,field:display_size – empty = automatic)', 'affilinode' ) ),
					array( 'per_page', 'number', __( 'Results per page', 'affilinode' ), array( 'min' => 1, 'max' => Search::LIMITS['max_page'] ) ),
					array(
						'view',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array(
						'scope',
						'select',
						__( 'Products', 'affilinode' ),
						array(
							array( '', __( 'All products of the account', 'affilinode' ) ),
							array( 'site', __( 'Only products used on this website', 'affilinode' ) ),
						),
					),
					array( 'title', 'text', __( 'Heading', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			// Seit #106: Produktberater / Kaufberater-Quiz (Advisor.php); Fragen und Regeln kommen aus dem Dashboard
			'advisor'        => array(
				'tag'         => 'affilinode_advisor',
				'title'       => __( 'Product advisor', 'affilinode' ),
				'description' => __( 'Buying guide quiz: visitors answer a few questions and get matching products with the reasons why they fit.', 'affilinode' ),
				'icon'        => 'editor-help',
				'fields'      => array(
					array( 'id', 'text', __( 'Advisor ID (affilinode dashboard → Product advisors)', 'affilinode' ) ),
					array(
						'view',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array(
						'scope',
						'select',
						__( 'Products', 'affilinode' ),
						array(
							array( '', __( 'All products of the account', 'affilinode' ) ),
							array( 'site', __( 'Only products used on this website', 'affilinode' ) ),
						),
					),
					array( 'title', 'text', __( 'Heading (empty = name of the advisor)', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			// Seit #109: „Bester in der Kategorie“ – automatische Top 3 (TopBox.php)
			'top'            => array(
				'tag'         => 'affilinode_top',
				'title'       => __( 'Best in category', 'affilinode' ),
				'description' => __( 'The top 3 of a category by test score, value for money or a technical value – updates itself, with podium, badges and the reason for each place.', 'affilinode' ),
				'icon'        => 'awards',
				'fields'      => array(
					array( 'type', 'category', __( 'Category (product type)', 'affilinode' ) ),
					array(
						'by',
						'select',
						__( 'Ranked by', 'affilinode' ),
						array(
							array( 'rating', __( 'Test score', 'affilinode' ) ),
							array( 'value', __( 'Value for money (not with Amazon)', 'affilinode' ) ),
							array( 'field', __( 'Technical value', 'affilinode' ) ),
						),
					),
					array( 'field', 'text', __( 'Technical value (field key, e.g. battery_capacity) – for “Technical value”, optional for value for money', 'affilinode' ) ),
					array( 'limit', 'number', __( 'Places', 'affilinode' ), array( 'min' => 1, 'max' => TopBox::LIMITS['max'] ) ),
					array(
						'view',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'podium', __( 'Podium', 'affilinode' ) ),
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns (grid)', 'affilinode' ), $columns ),
					array(
						'scope',
						'select',
						__( 'Products', 'affilinode' ),
						array(
							array( '', __( 'All products of the account', 'affilinode' ) ),
							array( 'site', __( 'Only products used on this website', 'affilinode' ) ),
						),
					),
					array(
						'available',
						'select',
						__( 'Without current price', 'affilinode' ),
						array(
							array( '', __( 'Leave out', 'affilinode' ) ),
							array( '0', __( 'Include (not with value for money)', 'affilinode' ) ),
						),
					),
					array( 'badge', 'text', __( 'Badge of place 1 (empty = automatic, e.g. Test winner)', 'affilinode' ) ),
					array( 'reasons', 'toggle', __( 'Show the reason for each place', 'affilinode' ), $yes_no ),
					array( 'title', 'text', __( 'Heading (empty = automatic)', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			// Seit #111: Preis-Leistungs-Diagramm (ScatterChart.php)
			'scatter'        => array(
				'tag'         => 'affilinode_scatter',
				'title'       => __( 'Price-performance chart', 'affilinode' ),
				'description' => __( 'A scatter chart of a category: current price against a technical value, one point per product, linked to the offer – optionally with one product highlighted.', 'affilinode' ),
				'icon'        => 'chart-area',
				'fields'      => array(
					array( 'type', 'category', __( 'Category (product type)', 'affilinode' ) ),
					array( 'field', 'text', __( 'Technical value (numeric field key, e.g. battery_capacity)', 'affilinode' ) ),
					array( 'highlight', 'product', __( 'Highlight this product (optional)', 'affilinode' ) ),
					array( 'limit', 'number', __( 'Points at most', 'affilinode' ), array( 'min' => 1, 'max' => ScatterChart::LIMITS['max'] ) ),
					array(
						'scope',
						'select',
						__( 'Products', 'affilinode' ),
						array(
							array( '', __( 'All products of the account', 'affilinode' ) ),
							array( 'site', __( 'Only products used on this website', 'affilinode' ) ),
						),
					),
					array(
						'height',
						'select',
						__( 'Chart height', 'affilinode' ),
						array(
							array( '', __( 'Automatic', 'affilinode' ) ),
							array( '240', __( 'Low (240 px)', 'affilinode' ) ),
							array( '320', __( 'Medium (320 px)', 'affilinode' ) ),
							array( '400', __( 'High (400 px)', 'affilinode' ) ),
						),
					),
					array( 'table', 'toggle', __( 'Show the table opened', 'affilinode' ), $yes_no ),
					array( 'title', 'text', __( 'Heading (empty = automatic)', 'affilinode' ) ),
					$tracking,
				),
			),
			// Seit #107: Kompatibilitäts-Check „Passt das zu meinem …?“ (CompatCheck.php)
			'compat'         => array(
				'tag'         => 'affilinode_compat',
				'title'       => __( 'Compatibility check', 'affilinode' ),
				'description' => __( 'Visitors choose their system (smart home hub, battery platform, CPU socket …) and see the matching products – or check whether one product fits.', 'affilinode' ),
				'icon'        => 'yes-alt',
				'fields'      => array(
					array( 'system', 'system', __( 'System (empty = visitors choose)', 'affilinode' ) ),
					array( 'product', 'product', __( 'Check this product (empty = list matching products)', 'affilinode' ) ),
					array(
						'choose',
						'select',
						__( 'System selection', 'affilinode' ),
						array(
							array( '1', __( 'Visitors can choose', 'affilinode' ) ),
							array( '0', __( 'Fixed (only the system above)', 'affilinode' ) ),
						),
					),
					array(
						'kind',
						'select',
						__( 'Selectable systems', 'affilinode' ),
						array(
							array( '', __( 'All', 'affilinode' ) ),
							array( 'hub', __( 'Smart home hubs', 'affilinode' ) ),
							array( 'ecosystem', __( 'Ecosystems and voice assistants', 'affilinode' ) ),
							array( 'radio', __( 'Wireless protocols', 'affilinode' ) ),
							array( 'battery', __( 'Battery platforms', 'affilinode' ) ),
							array( 'socket', __( 'CPU sockets', 'affilinode' ) ),
							array( 'lens_mount', __( 'Lens mounts', 'affilinode' ) ),
						),
					),
					array( 'type', 'category', __( 'Category of the results (empty = all)', 'affilinode' ) ),
					array( 'per_page', 'number', __( 'Results per page', 'affilinode' ), array( 'min' => 1, 'max' => CompatCheck::LIMITS['max_page'] ) ),
					array(
						'sort',
						'select',
						__( 'Sort by', 'affilinode' ),
						array(
							array( '', __( 'Popularity', 'affilinode' ) ),
							array( 'price', __( 'Price: low to high', 'affilinode' ) ),
							array( '-price', __( 'Price: high to low', 'affilinode' ) ),
							array( 'title', __( 'Name (A–Z)', 'affilinode' ) ),
						),
					),
					array(
						'view',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array( 'title', 'text', __( 'Heading', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			'price-history'  => array(
				'tag'         => 'affilinode_price_history',
				'title'       => __( 'Price history', 'affilinode' ),
				'description' => __( 'How the price of a product developed over time.', 'affilinode' ),
				'icon'        => 'chart-line',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'days', 'number', __( 'Period in days', 'affilinode' ), array( 'min' => Shortcodes::HISTORY_DAYS['min'], 'max' => Shortcodes::HISTORY_DAYS['max'] ) ),
					array( 'height', 'number', __( 'Height in pixels (empty = default)', 'affilinode' ), array( 'min' => 120, 'max' => 600 ) ),
				),
			),
			'price-alert'    => array(
				'tag'         => 'affilinode_price_alert',
				'title'       => __( 'Price alert', 'affilinode' ),
				'description' => __( 'Readers leave a target price and are notified when it is reached.', 'affilinode' ),
				'icon'        => 'bell',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading', 'affilinode' ) ),
					/* translators: Not a placeholder: "%" is the percent sign. */
					array( 'target', 'text', __( 'Suggested target price (empty = 5 % below the current price)', 'affilinode' ) ),
				),
			),
			// Seit #129: „Wieder verfügbar“ – Formular nur, solange das Produkt nicht lieferbar ist (ohne Amazon)
			'stock-alert'    => array(
				'tag'         => 'affilinode_stock_alert',
				'title'       => __( 'Back-in-stock notification', 'affilinode' ),
				'description' => __( 'Readers leave their email address and get one email when an unavailable product is back (shops other than Amazon). Switch on under Settings → Price alerts.', 'affilinode' ),
				'icon'        => 'email-alt',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading', 'affilinode' ) ),
				),
			),
			'calculator'     => array(
				'tag'         => 'affilinode_calculator',
				'title'       => __( 'Tariff calculator', 'affilinode' ),
				'description' => __( 'Comparison calculators from CHECK24, Tarifcheck & co. (electricity, gas, DSL, mobile, travel) – set up under affilinode → Tariff calculators.', 'affilinode' ),
				'icon'        => 'calculator',
				'fields'      => array(
					array( 'key', 'text', __( 'Calculator (key, e.g. strom)', 'affilinode' ) ),
					array(
						'consent',
						'select',
						__( 'Loading', 'affilinode' ),
						array(
							array( '', __( 'As configured for the calculator', 'affilinode' ) ),
							array( 'click', __( 'Only after a click', 'affilinode' ) ),
							array( 'direct', __( 'Immediately (the consent tool handles it)', 'affilinode' ) ),
						),
					),
				),
			),
			'spare-parts'    => array(
				'tag'         => 'affilinode_spare_parts',
				'title'       => __( 'Spare parts', 'affilinode' ),
				'description' => __( 'Matching spare parts for a device, grouped by type.', 'affilinode' ),
				'icon'        => 'admin-tools',
				'fields'      => array(
					array( 'id', 'product', __( 'Device', 'affilinode' ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array( 'limit', 'number', __( 'At most … parts (0 = all)', 'affilinode' ), array( 'min' => 0, 'max' => 100 ) ),
					array( 'title', 'toggle', __( 'Show the headings', 'affilinode' ), $yes_no ),
					$tracking,
				),
			),
			'accessories'    => array(
				'tag'         => 'affilinode_accessories',
				'title'       => __( 'Accessories', 'affilinode' ),
				'description' => __( 'Matching accessories for a product (case, charger, cable …), grouped by type – not spare parts.', 'affilinode' ),
				'icon'        => 'plugins-checked',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array(
						'template',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array( 'limit', 'number', __( 'At most … accessories per type (0 = all)', 'affilinode' ), array( 'min' => 0, 'max' => 100 ) ),
					array( 'title', 'toggle', __( 'Show the headings', 'affilinode' ), $yes_no ),
					$tracking,
				),
			),
			// Seit #108: günstigere, besser ausgestattete Produkte und Nachfolger aus dem eigenen Katalog
			'alternatives'   => array(
				'tag'         => 'affilinode_alternatives',
				'title'       => __( 'Alternatives', 'affilinode' ),
				'description' => __( 'A cheaper alternative with similar features, a better equipped one and the successor of a product – as small cards with the reason.', 'affilinode' ),
				'icon'        => 'randomize',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array(
						'kinds',
						'select',
						__( 'Which alternatives', 'affilinode' ),
						array(
							array( 'cheaper,better,successor', __( 'Cheaper, better equipped and successor', 'affilinode' ) ),
							array( 'cheaper', __( 'Only cheaper', 'affilinode' ) ),
							array( 'better', __( 'Only better equipped', 'affilinode' ) ),
							array( 'successor', __( 'Only successor', 'affilinode' ) ),
							array( 'cheaper,better', __( 'Cheaper and better equipped', 'affilinode' ) ),
						),
					),
					array( 'limit', 'number', __( 'Products per kind', 'affilinode' ), array( 'min' => 1, 'max' => Alternatives::LIMIT['max'] ) ),
					array(
						'view',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array(
						'scope',
						'select',
						__( 'Products', 'affilinode' ),
						array(
							array( '', __( 'All products of the account', 'affilinode' ) ),
							array( 'site', __( 'Only products used on this website', 'affilinode' ) ),
						),
					),
					array( 'title', 'text', __( 'Heading (empty = “Alternatives to …”, 0 = none)', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			// Issue #231: andere Geräte, die man zusätzlich kauft (bestätigtes „Passt dazu“)
			'complements'    => array(
				'tag'         => 'affilinode_complements',
				'title'       => __( 'Goes well with', 'affilinode' ),
				'description' => __( 'Other devices people often buy in addition – only pairs you have confirmed as “Goes well with” in affilinode.', 'affilinode' ),
				'icon'        => 'screenoptions',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'limit', 'number', __( 'Number of products', 'affilinode' ), array( 'min' => 1, 'max' => Complements::LIMIT['max'] ) ),
					array(
						'view',
						'select',
						__( 'Layout', 'affilinode' ),
						array(
							array( 'grid', __( 'Grid', 'affilinode' ) ),
							array( 'list', __( 'Stacked', 'affilinode' ) ),
						),
					),
					array( 'columns', 'select', __( 'Columns', 'affilinode' ), $columns ),
					array(
						'scope',
						'select',
						__( 'Products', 'affilinode' ),
						array(
							array( '', __( 'All products of the account', 'affilinode' ) ),
							array( 'site', __( 'Only products used on this website', 'affilinode' ) ),
						),
					),
					array( 'title', 'text', __( 'Heading (empty = “Also goes well with”, 0 = none)', 'affilinode' ) ),
					array( 'title_style', 'select', __( 'Product title', 'affilinode' ), $title_styles ),
					$tracking,
				),
			),
			// Seit #110: Kernwerte als Kacheln, je Wert eingeordnet gegenüber der Produktart
			'glance'         => array(
				'tag'         => 'affilinode_glance',
				'title'       => __( 'At a glance', 'affilinode' ),
				'description' => __( 'The most important key values of a product as tiles, each ranked against the product type (e.g. “better than 80 % of smartphones”).', 'affilinode' ),
				'icon'        => 'grid-view',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'count', 'number', __( 'Number of key values', 'affilinode' ), array( 'min' => Glance::COUNT['min'], 'max' => Glance::COUNT['max'] ) ),
					array( 'fields', 'text', __( 'Fields (keys with commas, e.g. battery_capacity,ram – empty = the most important)', 'affilinode' ) ),
					array( 'button', 'toggle', __( 'Button to the best offer', 'affilinode' ), $off_on ),
					array( 'title', 'text', __( 'Heading (empty = “At a glance”, 0 = none)', 'affilinode' ) ),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', __( 'H2 – sections of the page', 'affilinode' ) ),
							array( '3', __( 'H3 – below an existing heading', 'affilinode' ) ),
						),
					),
					$tracking,
				),
			),
			// Seit #112: Strom- und Wasserkosten nach dem EU-Energielabel, optional gegenüber einem zweiten Produkt
			'energy'         => array(
				'tag'         => 'affilinode_energy',
				'title'       => __( 'Running costs', 'affilinode' ),
				'description' => __( 'Electricity (and water) costs per year and over several years from the EU energy label – optionally compared with a second product. Visitors can change the assumptions.', 'affilinode' ),
				'icon'        => 'chart-line',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'compare', 'text', __( 'Compare with (product ID, optional)', 'affilinode' ) ),
					// Grenzen wie Energy::YEARS (ohne Verweis, damit Blocks ohne Energy.php lädt)
					array( 'years', 'number', __( 'Period in years', 'affilinode' ), array( 'min' => 1, 'max' => 20 ) ),
					array( 'price', 'text', __( 'Electricity price in ct/kWh (empty = settings)', 'affilinode' ) ),
					array( 'water', 'text', __( 'Water price in €/m³ (empty = settings)', 'affilinode' ) ),
					array( 'cycles', 'text', __( 'Cycles per week (empty = default of the product type)', 'affilinode' ) ),
					array( 'hours', 'text', __( 'Hours of use per day (empty = default of the product type)', 'affilinode' ) ),
					array( 'button', 'toggle', __( 'Button to the best offer', 'affilinode' ), $off_on ),
					array( 'title', 'text', __( 'Heading (empty = “Running costs”, 0 = none)', 'affilinode' ) ),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', __( 'H2 – sections of the page', 'affilinode' ) ),
							array( '3', __( 'H3 – below an existing heading', 'affilinode' ) ),
						),
					),
					$tracking,
				),
			),
			// Seit #115: Gutscheine und Aktionen der Händler aus den Netzwerken bzw. eigene aus dem Dashboard
			'coupons'        => array(
				'tag'         => 'affilinode_coupons',
				'title'       => __( 'Vouchers', 'affilinode' ),
				'description' => __( 'Current vouchers and deals of the merchants from your partner programs – with “Show code”, copy button and validity. Never from Amazon.', 'affilinode' ),
				'icon'        => 'tickets-alt',
				'fields'      => array(
					array( 'merchant', 'text', __( 'Merchant (name, empty = all)', 'affilinode' ) ),
					array( 'product', 'text', __( 'Only merchants that sell this product (product ID, optional)', 'affilinode' ) ),
					array( 'shop', 'text', __( 'Shop ID (affilinode dashboard → Vouchers, optional)', 'affilinode' ) ),
					array(
						'kind',
						'select',
						__( 'Type', 'affilinode' ),
						array(
							array( '', __( 'All', 'affilinode' ) ),
							array( 'code', __( 'Only vouchers with code', 'affilinode' ) ),
							array( 'offer,free_shipping', __( 'Only deals without code', 'affilinode' ) ),
						),
					),
					// Grenzen wie Coupons::LIMIT (ohne Verweis, damit Blocks ohne Coupons.php lädt)
					array( 'limit', 'number', __( 'At most … vouchers', 'affilinode' ), array( 'min' => 1, 'max' => 50 ) ),
					array( 'title', 'text', __( 'Heading (empty = “Vouchers and deals”, 0 = none)', 'affilinode' ) ),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', __( 'H2 – sections of the page', 'affilinode' ) ),
							array( '3', __( 'H3 – below an existing heading', 'affilinode' ) ),
						),
					),
					$tracking,
				),
			),
			// Seit #170: Werbebanner aus den Partnerprogrammen (Import ADCELL/Webgains bzw. Upload im Dashboard)
			'banner'         => array(
				'tag'         => 'affilinode_banner',
				'title'       => __( 'Banner', 'affilinode' ),
				'description' => __( 'An ad banner from your partner programs in the format that fits – marked as an ad, with tracking link. Never from Amazon.', 'affilinode' ),
				'icon'        => 'format-image',
				'fields'      => array(
					array( 'id', 'text', __( 'Banner ID (affilinode dashboard → Banners; several with commas = the first that fits)', 'affilinode' ) ),
					array( 'shop', 'text', __( 'Or: shop ID (a banner of this shop)', 'affilinode' ) ),
					array( 'program', 'text', __( 'Or: program (ID or name)', 'affilinode' ) ),
					array(
						'network',
						'select',
						__( 'Network', 'affilinode' ),
						array(
							array( '', __( 'All', 'affilinode' ) ),
							array( 'adcell', 'ADCELL' ),
							array( 'webgains', 'Webgains' ),
							array( 'awin', 'Awin' ),
							array( 'tradedoubler', 'Tradedoubler' ),
							array( 'ebay', 'eBay' ),
							array( 'cj', 'CJ' ),
							array( 'other', __( 'Own banners', 'affilinode' ) ),
						),
					),
					array( 'format', 'text', __( 'Format (empty = automatic; e.g. 300x250, horizontal, vertical, square)', 'affilinode' ) ),
					// Grenzen wie Banners::WIDTH (ohne Verweis, damit Blocks ohne Banners.php lädt)
					array( 'max_width', 'number', __( 'Maximum width in px (empty = width of the column)', 'affilinode' ), array( 'min' => 0, 'max' => 4000 ) ),
					array( 'label', 'text', __( 'Label (empty = your ad label)', 'affilinode' ) ),
					array(
						'consent',
						'select',
						__( 'Banners loaded from the network', 'affilinode' ),
						array(
							array( '', __( 'Only after a click', 'affilinode' ) ),
							array( 'direct', __( 'Immediately (consent tool)', 'affilinode' ) ),
						),
					),
					$tracking,
				),
			),
			// Seit #172: „Shop my Look“ – Bilder mit Punkten zu Produkten (Dashboard → Links → Shop my Look)
			'look'           => array(
				'tag'         => 'affilinode_look',
				'title'       => __( 'Shop my look', 'affilinode' ),
				'description' => __( 'A picture from your affilinode dashboard with clickable spots for the products shown, and the product list below it.', 'affilinode' ),
				'icon'        => 'format-gallery',
				'fields'      => array(
					array( 'id', 'text', __( 'Code or address of the look (affilinode dashboard → Shop my Look → Share)', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading (empty = name of the look, 0 = none)', 'affilinode' ) ),
					array(
						'heading',
						'select',
						__( 'Heading level', 'affilinode' ),
						array(
							array( '2', 'H2' ),
							array( '3', 'H3' ),
						),
					),
					$tracking,
				),
			),
			// Fakten-Boxen: Angaben zu einem Produkt, ohne Angebote und Affiliate-Links
			'software'       => array(
				'tag'         => 'affilinode_software',
				'title'       => __( 'Software profile', 'affilinode' ),
				'description' => __( 'Current version, release date, licence and what is new, with links to the maker’s official page and changelog.', 'affilinode' ),
				'icon'        => 'media-code',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading (empty = “Software at a glance”, 0 = none)', 'affilinode' ) ),
					$level,
				),
			),
			'support'        => array(
				'tag'         => 'affilinode_support',
				'title'       => __( 'How long will it get updates?', 'affilinode' ),
				'description' => __( 'Until when the maker promises updates or support, with a note when the period ends soon or is already over.', 'affilinode' ),
				'icon'        => 'update',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading (empty = “How long will it get updates?”, 0 = none)', 'affilinode' ) ),
					$level,
				),
			),
			'buytime'        => array(
				'tag'         => 'affilinode_buytime',
				'title'       => __( 'Buy now or wait?', 'affilinode' ),
				'description' => __( 'Puts the current price in context of the price history of the last months (without Amazon prices), with sale days and running costs per year.', 'affilinode' ),
				'icon'        => 'chart-line',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading (empty = “Buy now or wait?”, 0 = none)', 'affilinode' ) ),
					$level,
				),
			),
			'seals'          => array(
				'tag'         => 'affilinode_seals',
				'title'       => __( 'Seals and certificates', 'affilinode' ),
				'description' => __( 'Test marks and eco labels recorded for the product, each with a short explanation of what it stands for.', 'affilinode' ),
				'icon'        => 'awards',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading (empty = “Seals and certificates”, 0 = none)', 'affilinode' ) ),
					$level,
				),
			),
			// Reise-Boxen: Packliste und Reiseplan aus dem Dashboard (Kürzel)
			'packing'        => array(
				'tag'         => 'affilinode_packing',
				'title'       => __( 'Packing list', 'affilinode' ),
				'description' => __( 'A packing list from your affilinode dashboard by climate and season, with product suggestions where you added them.', 'affilinode' ),
				'icon'        => 'portfolio',
				'fields'      => array(
					array( 'id', 'text', __( 'Code of the packing list (affilinode dashboard → Travel)', 'affilinode' ) ),
					array(
						'climate',
						'select',
						__( 'Climate (preselected)', 'affilinode' ),
						array(
							array( '', __( 'As set in the list', 'affilinode' ) ),
							array( 'hot', __( 'Hot', 'affilinode' ) ),
							array( 'warm', __( 'Warm', 'affilinode' ) ),
							array( 'mild', __( 'Mild', 'affilinode' ) ),
							array( 'cold', __( 'Cold', 'affilinode' ) ),
							array( 'freezing', __( 'Freezing', 'affilinode' ) ),
							array( 'rainy', __( 'Rainy season', 'affilinode' ) ),
						),
					),
					array(
						'season',
						'select',
						__( 'Season (preselected)', 'affilinode' ),
						array(
							array( '', __( 'As set in the list', 'affilinode' ) ),
							array( 'spring', __( 'Spring', 'affilinode' ) ),
							array( 'summer', __( 'Summer', 'affilinode' ) ),
							array( 'autumn', __( 'Autumn', 'affilinode' ) ),
							array( 'winter', __( 'Winter', 'affilinode' ) ),
						),
					),
					array( 'controls', 'toggle', __( 'Let visitors choose climate and season', 'affilinode' ), $yes_no ),
					array( 'title', 'text', __( 'Heading (empty = “Packing list for …”, 0 = none)', 'affilinode' ) ),
					$level,
					$tracking,
				),
			),
			'trip-plan'      => array(
				'tag'         => 'affilinode_trip_plan',
				'title'       => __( 'Trip plan', 'affilinode' ),
				'description' => __( 'A trip plan from your affilinode dashboard: flights, accommodation and more, each with a link to the partner with the dates filled in.', 'affilinode' ),
				'icon'        => 'location-alt',
				'fields'      => array(
					array( 'id', 'text', __( 'Code of the trip plan (affilinode dashboard → Travel)', 'affilinode' ) ),
					array( 'title', 'text', __( 'Heading (empty = name of the plan, 0 = none)', 'affilinode' ) ),
					$level,
				),
			),
			'tariffs'        => array(
				'tag'         => 'affilinode_tariffs',
				'title'       => __( 'Device + tariffs', 'affilinode' ),
				'description' => __( 'A smartphone without contract from the shops and, below it, offers with a mobile contract, by effective monthly price.', 'affilinode' ),
				'icon'        => 'smartphone',
				'fields'      => array(
					array( 'id', 'product', __( 'Device', 'affilinode' ) ),
					array( 'limit', 'number', __( 'At most … tariffs', 'affilinode' ), array( 'min' => 1, 'max' => Shortcodes::TARIFFS['max'] ) ),
					array(
						'sort',
						'select',
						__( 'Sort tariffs by', 'affilinode' ),
						array(
							array( 'effective', __( 'Effective monthly price', 'affilinode' ) ),
							array( 'monthly', __( 'Monthly price', 'affilinode' ) ),
							array( 'upfront', __( 'One-off device price', 'affilinode' ) ),
						),
					),
					array( 'offers', 'number', __( 'Shop offers without contract (0 = none)', 'affilinode' ), array( 'min' => 0, 'max' => 10 ) ),
					array(
						'view',
						'select',
						__( 'View', 'affilinode' ),
						array(
							array( 'full', __( 'Device with shop offers and tariffs', 'affilinode' ) ),
							array( 'compact', __( 'Phone + tariff (compact)', 'affilinode' ) ),
							array( 'details', __( 'Tariff details (data sheet)', 'affilinode' ) ),
						),
					),
					array( 'provider', 'text', __( 'Only this provider (e.g. telekom)', 'affilinode' ) ),
					array(
						'network',
						'select',
						__( 'Only this network', 'affilinode' ),
						array(
							array( '', __( 'All networks', 'affilinode' ) ),
							array( 'telekom', __( 'Telekom network', 'affilinode' ) ),
							array( 'vodafone', __( 'Vodafone network', 'affilinode' ) ),
							array( 'o2', __( 'o2 network', 'affilinode' ) ),
							array( '1und1', __( '1&1 network', 'affilinode' ) ),
						),
					),
					array( 'title', 'text', __( 'Custom heading', 'affilinode' ) ),
					$tracking,
				),
			),
			'button'         => array(
				'tag'         => 'affilinode_button',
				'title'       => __( 'Buy button', 'affilinode' ),
				'description' => __( 'A single button to the best or to a chosen shop.', 'affilinode' ),
				'icon'        => 'cart',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'shop', 'select', __( 'Shop', 'affilinode' ), $shops ),
					array( 'label', 'text', __( 'Label', 'affilinode' ) ),
					$hide,
					$cart,
					$tracking,
				),
			),
			// Textlink und Einzelfeld stehen meist im Fließtext (Shortcode oder „affilinode“ in der Format-Leiste eines
			// Absatzes); als Block in einem eigenen Absatz.
			'link'           => array(
				'tag'         => 'affilinode_link',
				'title'       => __( 'Text link', 'affilinode' ),
				'description' => __( 'A text link to the best or a chosen shop, optionally with the price.', 'affilinode' ),
				'icon'        => 'admin-links',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'text', 'text', __( 'Link text (empty = product title)', 'affilinode' ) ),
					array( 'price', 'toggle', __( 'Price in the link text', 'affilinode' ), $off_on ),
					array( 'shop', 'select', __( 'Shop', 'affilinode' ), $shops ),
					array( 'title_style', 'select', __( 'Title', 'affilinode' ), $title_styles ),
					// Seit #80: Mini-Karte bei Zeiger/Fokus ('' = Einstellung)
					array(
						'preview',
						'select',
						__( 'Mini card on hover', 'affilinode' ),
						array(
							array( '', __( 'As set in the settings', 'affilinode' ) ),
							array( '1', __( 'Show', 'affilinode' ) ),
							array( '0', __( 'Hide', 'affilinode' ) ),
						),
					),
					$hide_inline,
					$tracking,
				),
			),
			'field'          => array(
				'tag'         => 'affilinode_field',
				'title'       => __( 'Product field', 'affilinode' ),
				'description' => __( 'A single value of a product – price, title, rating, image, shop or availability – for tables and your own layouts.', 'affilinode' ),
				'icon'        => 'editor-code',
				'fields'      => array(
					array( 'id', 'product', __( 'Product', 'affilinode' ) ),
					array( 'field', 'select', __( 'Field', 'affilinode' ), self::field_options() ),
					array( 'text', 'text', __( 'Custom title (title, link, image, button)', 'affilinode' ) ),
					array( 'shop', 'select', __( 'Shop', 'affilinode' ), $shops ),
					array( 'image', 'number', __( 'Image number (image, thumbnail)', 'affilinode' ), array( 'min' => 1, 'max' => 10 ) ),
					array( 'title_style', 'select', __( 'Title', 'affilinode' ), $title_styles ),
					$hide_inline,
					$tracking,
				),
			),
		);
		return self::with_custom_templates( $spec );
	}

	/**
	 * Eigene Vorlagen (#79) als weitere Werte der Auswahl „Layout“ bei Blöcken, die sie zeigen können
	 * (CustomTemplates::supports()): template="custom:<slug>".
	 *
	 * @param array<string, array<string, mixed>> $spec Beschreibung der Blöcke.
	 * @return array<string, array<string, mixed>>
	 */
	private static function with_custom_templates( array $spec ): array {
		$choices = CustomTemplates::choices();
		if ( ! $choices ) {
			return $spec;
		}
		foreach ( $spec as $key => $block ) {
			if ( ! CustomTemplates::supports( (string) ( $block['tag'] ?? '' ) ) ) {
				continue;
			}
			foreach ( (array) $block['fields'] as $i => $field ) {
				if ( 'template' === ( $field[0] ?? '' ) && 'select' === ( $field[1] ?? '' ) ) {
					$spec[ $key ]['fields'][ $i ][3] = array_merge( (array) $field[3], $choices );
				}
			}
		}
		return $spec;
	}

	/**
	 * Auswahl der Felder von [affilinode_field] (Shortcodes::FIELDS ohne asin – die steht ohnehin im Shortcode).
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function field_options(): array {
		return array(
			array( 'price', __( 'Price', 'affilinode' ) ),
			array( 'title', __( 'Title', 'affilinode' ) ),
			array( 'link', __( 'Text link', 'affilinode' ) ),
			array( 'button', __( 'Button', 'affilinode' ) ),
			array( 'url', __( 'Link address (URL)', 'affilinode' ) ),
			array( 'shop', __( 'Shop name', 'affilinode' ) ),
			array( 'availability', __( 'Availability', 'affilinode' ) ),
			array( 'stars', __( 'Star rating', 'affilinode' ) ),
			array( 'rating', __( 'Rating (number)', 'affilinode' ) ),
			array( 'reviews', __( 'Number of ratings', 'affilinode' ) ),
			array( 'image', __( 'Image address', 'affilinode' ) ),
			array( 'thumb', __( 'Image with link', 'affilinode' ) ),
			array( 'brand', __( 'Brand', 'affilinode' ) ),
			array( 'description', __( 'Highlights as a list', 'affilinode' ) ),
			array( 'list_price', __( 'List price', 'affilinode' ) ),
			array( 'amount_saved', __( 'Saving (amount)', 'affilinode' ) ),
			array( 'percentage_saved', __( 'Saving (percent)', 'affilinode' ) ),
			array( 'last_update', __( 'Price last updated', 'affilinode' ) ),
			array( 'sales_rank', __( 'Amazon sales rank', 'affilinode' ) ),
		);
	}

	/**
	 * Auswahl der Sortierung mehrerer Produkte (Shortcodes::SORTS, #69); leer = Reihenfolge der Quelle.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function sort_options(): array {
		return array(
			array( '', __( 'As in the source (list order)', 'affilinode' ) ),
			array( 'price', __( 'Price, lowest first', 'affilinode' ) ),
			array( '-price', __( 'Price, highest first', 'affilinode' ) ),
			array( 'rating', __( 'Customer rating', 'affilinode' ) ),
			array( 'discount', __( 'Discount (not with Amazon)', 'affilinode' ) ),
			array( 'title', __( 'Title (A–Z)', 'affilinode' ) ),
		);
	}

	/** Felder, die jeder Block zusätzlich unter „Sprache und Land“ zeigt. */
	public static function common_fields(): array {
		return array(
			array( 'locale', 'text', __( 'Language (e.g. de-DE)', 'affilinode' ) ),
			array( 'country', 'text', __( 'Country (e.g. AT)', 'affilinode' ) ),
			array(
				'render',
				'select',
				__( 'Loading', 'affilinode' ),
				array(
					array( '', __( 'As set in the settings', 'affilinode' ) ),
					array( 'server', __( 'With the page', 'affilinode' ) ),
					array( 'ajax', __( 'Load afterwards', 'affilinode' ) ),
					array( 'hybrid', __( 'With the page, prices afterwards', 'affilinode' ) ),
				),
			),
		);
	}

	/** Block-Attribute aus den Shortcode-Standardwerten – eine Wahrheit für beide Wege. */
	public static function attributes( string $tag ): array {
		$attributes = array();
		foreach ( Shortcodes::defaults( $tag ) as $key => $default ) {
			$attributes[ $key ] = array(
				'type'    => 'string',
				'default' => (string) $default,
			);
		}
		return $attributes;
	}

	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$spec = self::spec();
		wp_register_style( self::HANDLE, plugins_url( 'assets/css/blocks.css', FILE ), array(), VERSION );
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/blocks.js', FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-api-fetch', 'wp-i18n' ),
			VERSION,
			true
		);
		// Stile des Editors und die Beschreibung der Felder für blocks.js braucht nur der Editor (Administration):
		// Besucher-Seiten sparen die Stil-Handles samt Einstellungs-CSS und die JSON-Beschreibung aller Blöcke.
		if ( is_admin() ) {
			Assets::register();
			wp_add_inline_script(
				self::HANDLE,
				'window.affilinodeBlocks=' . wp_json_encode(
					array(
						'prefix' => self::PREFIX,
						'legacy' => self::LEGACY_PREFIX,
						// Verweis aus dem Hinweis „Vorschau leer“ – nur für Nutzer, die die Einstellungen öffnen dürfen
						'settingsUrl' => function_exists( 'admin_url' ) && current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=' . Admin::SLUG ) : '',
						'blocks' => self::client_spec( $spec ),
						'i18n'   => self::strings(),
					)
				) . ';',
				'before'
			);
		}

		foreach ( $spec as $name => $block ) {
			foreach ( array( self::PREFIX => true, self::LEGACY_PREFIX => false ) as $prefix => $current ) {
				register_block_type(
					$prefix . $name,
					array(
						'api_version'     => 3,
						'title'           => $block['title'],
						'description'     => $block['description'],
						'category'        => 'widgets',
						'editor_script'   => self::HANDLE,
						'editor_style'    => array( self::HANDLE, Assets::STYLE, Assets::STYLE . '-cards', Assets::STYLE . '-offers', Assets::STYLE . '-compare', Assets::STYLE . '-price-history', Assets::STYLE . '-tariffs' ),
						'attributes'      => self::attributes( $block['tag'] ),
						'render_callback' => static function ( $attributes ) use ( $block, $name, $current ): string {
							if ( ! $current ) {
								// Alter Name affiliate-central/…: als veraltet melden (nur mit WP_DEBUG), entfällt mit 1.0 (#147)
								Legacy::deprecated_block( $name );
							}
							$html = self::render( $block['tag'], is_array( $attributes ) ? $attributes : array() );
							// Page-Builder-Widgets (Elementor, Divi, Beaver) rufen render() selbst auf und melden Leeres auf ihre Weise.
							return '' === trim( $html ) ? self::empty_note() : $html;
						},
						'supports'        => array(
							'html'     => false,
							'anchor'   => true,
							'inserter' => $current,
						),
					)
				);
			}
		}
	}

	/**
	 * Block-Ausgabe: nur bekannte Attribute weiterreichen, den Rest macht der Shortcode.
	 *
	 * @param array $attributes Block-Attribute.
	 */
	public static function render( string $tag, array $attributes ): string {
		$allowed = Shortcodes::defaults( $tag );
		$atts    = array();
		foreach ( $attributes as $key => $value ) {
			if ( array_key_exists( $key, $allowed ) && ( is_string( $value ) || is_numeric( $value ) ) ) {
				$atts[ $key ] = (string) $value;
			}
		}
		$html = Plugin::instance()->shortcodes()->shortcode( $atts, null, $tag );
		// Textlink und Einzelfeld sind Inline-Elemente – als Block stehen sie in einem eigenen Absatz.
		return '' !== $html && in_array( $tag, Shortcodes::INLINE, true ) ? '<div class="acp-inline-block">' . $html . '</div>' : $html;
	}

	/**
	 * Hinweis für Redakteure, wenn ein Block gar nichts ausgibt. Der Editor zeigte sonst nur „Block rendered as empty.“, ohne
	 * Grund. Besucher und Feeds bekommen weiterhin nichts; die Gründe im Einzelnen nennen die Darstellungen selbst.
	 */
	public static function empty_note(): string {
		if ( ! current_user_can( 'edit_posts' ) || ( function_exists( 'is_feed' ) && is_feed() ) ) {
			return '';
		}
		$link = function_exists( 'admin_url' ) && current_user_can( 'manage_options' )
			? ' <a href="' . esc_url( admin_url( 'admin.php?page=' . ( class_exists( Admin::class ) ? Admin::SLUG : 'affiliate-central-settings' ) ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open the affilinode settings', 'affilinode' ) . '</a>'
			: '';
		return '<p class="acp-missing" role="note">'
			. esc_html__( 'affilinode: This block has nothing to show. Please check the settings of the block and the connection to affilinode.', 'affilinode' )
			. $link . ' <small>' . esc_html__( 'Only visible to logged-in editors.', 'affilinode' ) . '</small></p>';
	}

	/**
	 * Beschreibung für das Editor-Skript: Felder samt Standardwerten aus den Shortcodes.
	 *
	 * @param array $spec Beschreibung aus spec().
	 */
	private static function client_spec( array $spec ): array {
		$common = self::common_fields();
		$out    = array();
		foreach ( $spec as $name => $block ) {
			$defaults = Shortcodes::defaults( $block['tag'] );
			$fields   = array();
			foreach ( array_merge( $block['fields'], $common ) as $field ) {
				$key      = $field[0];
				$fields[] = array(
					'attr'    => $key,
					'type'    => $field[1],
					'label'   => $field[2],
					'extra'   => $field[3] ?? null,
					'default' => (string) ( $defaults[ $key ] ?? '' ),
				);
			}
			$out[] = array(
				'name'        => $name,
				'tag'         => $block['tag'],
				'title'       => $block['title'],
				'description' => $block['description'],
				'icon'        => $block['icon'],
				'fields'      => $fields,
				'defaults'    => $defaults,
			);
		}
		return $out;
	}

	/** Texte des Editor-Skripts – über PHP übersetzt, damit JavaScript ohne eigene Sprachdateien auskommt. */
	private static function strings(): array {
		return array(
			'search'     => __( 'Search product', 'affilinode' ),
			'searching'  => __( 'Searching …', 'affilinode' ),
			'noHits'     => __( 'No results', 'affilinode' ),
			'failed'     => __( 'Search failed', 'affilinode' ),
			'none'       => __( 'Nothing chosen yet', 'affilinode' ),
			'remove'     => __( 'Remove', 'affilinode' ),
			'up'         => __( 'Move up', 'affilinode' ),
			'down'       => __( 'Move down', 'affilinode' ),
			'choose'     => __( 'Selection', 'affilinode' ),
			'options'    => __( 'Layout', 'affilinode' ),
			'language'   => __( 'Language and country', 'affilinode' ),
			'lists'      => __( 'Loading lists …', 'affilinode' ),
			'noLists'    => __( 'No lists available', 'affilinode' ),
			'noViews'    => __( 'No category views available', 'affilinode' ),
			'categories' => __( 'Loading categories …', 'affilinode' ),
			'noCategories' => __( 'No categories with products found', 'affilinode' ),
			'systems'    => __( 'Loading systems …', 'affilinode' ),
			'noSystems'  => __( 'No systems with compatibility information yet', 'affilinode' ),
			'placeholder' => __( 'Please choose something in the sidebar first.', 'affilinode' ),
			'max'        => __( 'That is the maximum.', 'affilinode' ),
			'empty'      => __( 'affilinode: The preview came back empty. Please check the product and the connection to affilinode.', 'affilinode' ),
			'emptyLink'  => __( 'Open the affilinode settings', 'affilinode' ),
		);
	}
}
