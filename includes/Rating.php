<?php
/**
 * Testbewertung (Issue #68, Vorbild ATKP: Testnote, Testdatum, fünf Stufen).
 *
 * Herkunft der Bewertung, in dieser Reihenfolge:
 * 1. Eigene Testnote des Beitrags (Meta `_affilinode_rating`, Seitenleiste im Block-Editor bzw. Metabox) – gilt für
 *    das dort eingetragene Produkt oder, ohne Produkt, für jede Testbewertung im Beitrag.
 * 2. Testbewertung aus dem affilinode-Dashboard (Produkt → Reiter „Testbewertung“, publicProduct.review der API).
 *
 * Skalen wie in @ac/shared (packages/shared/src/reviews.ts): grade = Schulnote 1,0–6,0 (1 = beste), points10,
 * points100, stars5. Intern normalisiert auf 0–100 (100 = bestmöglich); daraus die fünf Stufen „sehr gut“ bis
 * „mangelhaft“. Die Rechnung ist dieselbe wie im Dashboard, damit Beitrag und Dashboard gleich urteilen.
 *
 * Pro/Contra und Badge kommen aus dem Produkt (Dashboard → Texte); die Beitrags-Meta kann beides ersetzen.
 * schema.org: Review im Product-JSON-LD nur, wenn unter Einstellungen → Darstellung eingeschaltet (StructuredData).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Rating {

	public const META   = '_affilinode_rating';
	public const NONCE  = 'affilinode_rating_meta';
	public const HANDLE = 'affilinode-rating';

	/** Skala => array( kleinster Wert, größter Wert, bester ist 'min'|'max', Abstufung ). */
	public const SCALES = array(
		'grade'     => array( 1.0, 6.0, 'min', 0.1 ),
		'points10'  => array( 0.0, 10.0, 'max', 0.1 ),
		'points100' => array( 0.0, 100.0, 'max', 1.0 ),
		'stars5'    => array( 0.0, 5.0, 'max', 0.1 ),
	);

	/** Untergrenzen der fünf Stufen auf dem normalisierten Wert (wie REVIEW_LEVELS in @ac/shared). */
	public const LEVELS = array( 1 => 90, 2 => 70, 3 => 50, 4 => 30, 5 => 0 );

	/** Grenzen der Eingabe (wie REVIEW_LIMITS). */
	public const LIMITS = array(
		'summary'   => 1000,
		'criteria'  => 20,
		'name'      => 80,
		'lines'     => 10,
		'line'      => 200,
		'badge'     => 60,
	);

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_meta' ) );
		if ( is_admin() ) {
			add_action( 'enqueue_block_editor_assets', array( self::class, 'assets' ) );
			add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
			add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
		}
	}

	// ─── Rechnen ─────────────────────────────────────────────────────────────────

	/** Note in den Bereich der Skala zwingen. */
	public static function clamp( string $scale, float $score ): float {
		[ $min, $max ] = self::SCALES[ $scale ] ?? self::SCALES['grade'];
		return max( $min, min( $max, $score ) );
	}

	/** Note → 0–100 (100 = bestmöglich), eine Nachkommastelle. */
	public static function normalize( string $scale, float $score ): float {
		[ $min, $max, $best ] = self::SCALES[ $scale ] ?? self::SCALES['grade'];
		$ratio                = ( self::clamp( $scale, $score ) - $min ) / ( $max - $min );
		return round( ( 'min' === $best ? 1 - $ratio : $ratio ) * 1000 ) / 10;
	}

	/** Stufe 1 (sehr gut) bis 5 (mangelhaft). */
	public static function level( float $normalized ): int {
		foreach ( self::LEVELS as $level => $min ) {
			if ( $normalized >= $min ) {
				return $level;
			}
		}
		return 5;
	}

	/** Urteil in Worten. */
	public static function verdict( int $level ): string {
		return match ( $level ) {
			1 => __( 'very good', 'affilinode' ),
			2 => __( 'good', 'affilinode' ),
			3 => __( 'satisfactory', 'affilinode' ),
			4 => __( 'adequate', 'affilinode' ),
			default => __( 'poor', 'affilinode' ),
		};
	}

	/** Liegt die Note im Bereich und auf der Abstufung der Skala? */
	public static function valid( string $scale, float $score ): bool {
		if ( ! isset( self::SCALES[ $scale ] ) || ! is_finite( $score ) ) {
			return false;
		}
		[ $min, $max, , $step ] = self::SCALES[ $scale ];
		$steps                  = $score / $step;
		return $score >= $min && $score <= $max && abs( $steps - round( $steps ) ) < 1e-6;
	}

	/** Zahl als Text: Schulnote immer mit einer Nachkommastelle, Punkte 0–100 ganz, sonst nur wenn nötig. */
	public static function number( string $scale, float $score ): string {
		$score    = self::clamp( $scale, $score );
		$decimals = 'grade' === $scale ? 1 : ( 'points100' === $scale || abs( $score - round( $score ) ) < 1e-6 ? 0 : 1 );
		return number_format_i18n( $score, $decimals );
	}

	/**
	 * Note für Screenreader und als Text neben der Grafik: „Testnote 1,7 (gut)“, „8,5 von 10 Punkten (gut)“.
	 */
	public static function label( string $scale, float $score, string $verdict ): string {
		$number = self::number( $scale, $score );
		return match ( $scale ) {
			/* translators: 1: grade, e.g. 1.7, 2: verdict, e.g. good */
			'grade' => sprintf( __( 'Grade %1$s (%2$s)', 'affilinode' ), $number, $verdict ),
			/* translators: 1: score, 2: verdict */
			'points10' => sprintf( __( '%1$s out of 10 points (%2$s)', 'affilinode' ), $number, $verdict ),
			/* translators: 1: score, 2: verdict */
			'points100' => sprintf( __( '%1$s out of 100 points (%2$s)', 'affilinode' ), $number, $verdict ),
			/* translators: 1: score, 2: verdict */
			default => sprintf( __( '%1$s out of 5 stars (%2$s)', 'affilinode' ), $number, $verdict ),
		};
	}

	/** Zahl aus einer Eingabe („1,7“, „1.7“); keine Zahl → null. */
	public static function parse_number( $raw ): ?float {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return (float) $raw;
		}
		$raw = str_replace( ',', '.', trim( (string) $raw ) );
		return preg_match( '/^-?\d+(\.\d+)?$/', $raw ) ? (float) $raw : null;
	}

	// ─── Beitrags-Meta ───────────────────────────────────────────────────────────

	/**
	 * Eingabe bereinigen (Seitenleiste, Metabox, REST): JSON mit scale, score, tested, summary, criteria, pros, cons,
	 * badge, product. Kriterien, Vor- und Nachteile auch als Zeilen („Akku: 1,7“). Ohne gültige Note → ''.
	 *
	 * @param mixed $value JSON-Text oder Array.
	 */
	public static function clean( $value ): string {
		$data = self::sanitize( is_array( $value ) ? $value : json_decode( (string) $value, true ) );
		return $data ? (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
	}

	/**
	 * Bereinigte Bewertung des Beitrags oder null.
	 *
	 * @param mixed $raw Rohdaten.
	 * @return array{scale: string, score: float, tested: string, summary: string, criteria: array<int, array{name: string, score: float}>, pros: string[], cons: string[], badge: string, product: string}|null
	 */
	public static function sanitize( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$scale = (string) ( $raw['scale'] ?? 'grade' );
		$scale = isset( self::SCALES[ $scale ] ) ? $scale : 'grade';
		$score = self::parse_number( $raw['score'] ?? '' );
		if ( null === $score || ! self::valid( $scale, $score ) ) {
			return null;
		}
		$tested = (string) ( $raw['tested'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $tested ) || ! checkdate( (int) substr( $tested, 5, 2 ), (int) substr( $tested, 8, 2 ), (int) substr( $tested, 0, 4 ) ) ) {
			$tested = '';
		}
		$criteria = array();
		foreach ( self::criteria_input( $raw['criteria'] ?? array() ) as [ $name, $value ] ) {
			$name  = self::cut( sanitize_text_field( $name ), self::LIMITS['name'] );
			$value = self::parse_number( $value );
			if ( '' !== $name && null !== $value && self::valid( $scale, $value ) && count( $criteria ) < self::LIMITS['criteria'] ) {
				$criteria[] = array(
					'name'  => $name,
					'score' => $value,
				);
			}
		}
		$ids = Shortcodes::ids( (string) ( $raw['product'] ?? '' ) );
		return array(
			'scale'    => $scale,
			'score'    => $score,
			'tested'   => $tested,
			'summary'  => self::cut( trim( sanitize_textarea_field( (string) ( $raw['summary'] ?? '' ) ) ), self::LIMITS['summary'] ),
			'criteria' => $criteria,
			'pros'     => self::lines( $raw['pros'] ?? array() ),
			'cons'     => self::lines( $raw['cons'] ?? array() ),
			'badge'    => self::cut( sanitize_text_field( (string) ( $raw['badge'] ?? '' ) ), self::LIMITS['badge'] ),
			'product'  => $ids[0] ?? '',
		);
	}

	/**
	 * Kriterien als Liste von array( Name, Note ): aus [{name, score}] oder aus Zeilen „Name: Note“ (auch „|“, „=“ oder
	 * Tabulator als Trenner).
	 *
	 * @param mixed $raw Eingabe.
	 * @return array<int, array{0: string, 1: mixed}>
	 */
	public static function criteria_input( $raw ): array {
		$out = array();
		if ( is_string( $raw ) ) {
			foreach ( preg_split( '/\R/', $raw ) as $line ) {
				if ( preg_match( '/^(.+?)\s*[:|=\t]\s*(-?\d+(?:[.,]\d+)?)\s*$/u', trim( $line ), $m ) ) {
					$out[] = array( $m[1], $m[2] );
				}
			}
			return $out;
		}
		foreach ( (array) $raw as $entry ) {
			if ( is_array( $entry ) ) {
				$out[] = array( (string) ( $entry['name'] ?? '' ), $entry['score'] ?? '' );
			}
		}
		return $out;
	}

	/**
	 * Vor- bzw. Nachteile: Liste oder Zeilen, ohne leere, höchstens LIMITS['lines'].
	 *
	 * @param mixed $raw Eingabe.
	 * @return string[]
	 */
	public static function lines( $raw ): array {
		$list = is_string( $raw ) ? preg_split( '/\R/', $raw ) : (array) $raw;
		$out  = array();
		foreach ( $list as $line ) {
			$line = self::cut( sanitize_text_field( is_scalar( $line ) ? (string) $line : '' ), self::LIMITS['line'] );
			if ( '' !== $line && count( $out ) < self::LIMITS['lines'] ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/** Text auf höchstens $max Zeichen kürzen (Zeichen, nicht Bytes – ohne mbstring). */
	private static function cut( string $text, int $max ): string {
		return preg_match( '/^.{0,' . $max . '}/us', $text, $m ) ? trim( $m[0] ) : '';
	}

	/** Bewertung eines Beitrags oder null. */
	public static function for_post( int $post_id ): ?array {
		if ( $post_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return null;
		}
		$raw = get_post_meta( $post_id, self::META, true );
		return self::sanitize( is_array( $raw ) ? $raw : json_decode( (string) $raw, true ) );
	}

	/**
	 * Gilt die Bewertung des Beitrags für dieses Produkt? Ohne eingetragenes Produkt: ja. Sonst muss die Kennung zu
	 * einer Kennung des Shortcodes oder zur ID bzw. einer EAN des Produkts passen.
	 *
	 * @param array    $override Bewertung des Beitrags (sanitize()).
	 * @param string[] $ids      Kennungen aus dem Shortcode.
	 * @param array    $product  Produkt der API.
	 */
	public static function applies( array $override, array $ids, array $product ): bool {
		$target = strtolower( (string) ( $override['product'] ?? '' ) );
		if ( '' === $target ) {
			return true;
		}
		$known = array_map( 'strtolower', $ids );
		$known[] = strtolower( (string) ( $product['id'] ?? '' ) );
		foreach ( (array) ( $product['gtins'] ?? array() ) as $gtin ) {
			$known[] = 'gtin:' . strtolower( (string) $gtin );
		}
		return in_array( $target, $known, true );
	}

	// ─── Anzeige-Modell ──────────────────────────────────────────────────────────

	/**
	 * Anzeige-Modell der Testbewertung: aus dem Beitrag (falls übergeben) oder aus dem Produkt. null = keine.
	 *
	 * @param array      $product  Produkt der API (normalisiert).
	 * @param array|null $override Bewertung des Beitrags (sanitize()), wenn sie für das Produkt gilt.
	 * @return array<string, mixed>|null
	 */
	public static function model( array $product, ?array $override = null ): ?array {
		if ( $override ) {
			$source = 'post';
			$data   = $override;
		} else {
			$review = is_array( $product['review'] ?? null ) ? $product['review'] : null;
			$data   = $review ? self::sanitize(
				array(
					'scale'    => $review['scale'] ?? '',
					'score'    => $review['score'] ?? '',
					'tested'   => $review['testedAt'] ?? '',
					'summary'  => $review['summary'] ?? '',
					'criteria' => $review['criteria'] ?? array(),
				)
			) : null;
			$source = 'product';
		}
		if ( ! $data ) {
			return null;
		}
		$scale      = $data['scale'];
		$normalized = self::normalize( $scale, $data['score'] );
		$level      = self::level( $normalized );
		$verdict    = self::verdict( $level );
		$criteria   = array();
		foreach ( $data['criteria'] as $c ) {
			$n          = self::normalize( $scale, $c['score'] );
			$criteria[] = array(
				'name'       => $c['name'],
				'score'      => $c['score'],
				'score_text' => self::number( $scale, $c['score'] ),
				'normalized' => $n,
				'label'      => self::label( $scale, $c['score'], self::verdict( self::level( $n ) ) ),
			);
		}
		$pros_cons = is_array( $product['prosCons'] ?? null ) ? $product['prosCons'] : array();
		$pros      = $data['pros'] ? $data['pros'] : array_values( array_filter( (array) ( $pros_cons['pros'] ?? array() ), 'is_string' ) );
		$cons      = $data['cons'] ? $data['cons'] : array_values( array_filter( (array) ( $pros_cons['cons'] ?? array() ), 'is_string' ) );
		return array(
			'source'      => $source,
			'scale'       => $scale,
			'score'       => $data['score'],
			'normalized'  => $normalized,
			'level'       => $level,
			'verdict'     => $verdict,
			'score_text'  => self::number( $scale, $data['score'] ),
			'max_text'    => 'grade' === $scale ? '' : number_format_i18n( self::SCALES[ $scale ][1] ),
			'label'       => self::label( $scale, $data['score'], $verdict ),
			'tested'      => $data['tested'],
			'tested_text' => '' !== $data['tested'] ? self::date_text( $data['tested'] ) : '',
			'summary'     => $data['summary'],
			'criteria'    => $criteria,
			'pros'        => $pros,
			'cons'        => $cons,
			'badge'       => '' !== $data['badge'] ? $data['badge'] : (string) ( $product['badge'] ?? '' ),
		);
	}

	/** Datum (YYYY-MM-DD) im Datumsformat der Website. */
	public static function date_text( string $date ): string {
		$ts = strtotime( $date . ' 12:00:00 UTC' );
		if ( false === $ts ) {
			return '';
		}
		$format = function_exists( 'get_option' ) ? (string) get_option( 'date_format', 'd.m.Y' ) : 'd.m.Y';
		return function_exists( 'wp_date' ) ? (string) wp_date( '' !== $format ? $format : 'd.m.Y', $ts ) : gmdate( 'd.m.Y', $ts );
	}

	// ─── schema.org ──────────────────────────────────────────────────────────────

	/** Review-Daten im Product-JSON-LD eingeschaltet (Einstellungen → Darstellung)? */
	public static function schema_enabled(): bool {
		return (bool) Settings::get( 'structured_data' ) && (bool) Settings::get( 'review_schema' );
	}

	/**
	 * schema.org/Review zu einem Anzeige-Modell (reine Funktion, testbar).
	 *
	 * Schulnoten sind umgekehrt (1 = beste); schema.org kennt nur „höher ist besser“ (bestRating = höchster Wert).
	 * Deshalb steht die Schulnote als Prozentwert (0–100) im Markup – dieselbe Zahl wie die Balken der Box.
	 *
	 * @param array                         $model  Anzeige-Modell (model()).
	 * @param array{name: string, type: string} $author Autor (Person bzw. Organization).
	 * @param string                        $date   Veröffentlichungsdatum (YYYY-MM-DD), wenn kein Testdatum.
	 * @return array<string, mixed>
	 */
	public static function schema( array $model, array $author, string $date ): array {
		$scale = (string) $model['scale'];
		if ( 'grade' === $scale ) {
			$rating = array(
				'ratingValue' => self::schema_number( (float) $model['normalized'] ),
				'bestRating'  => '100',
				'worstRating' => '0',
			);
		} else {
			$rating = array(
				'ratingValue' => self::schema_number( (float) $model['score'] ),
				'bestRating'  => self::schema_number( self::SCALES[ $scale ][1] ),
				'worstRating' => self::schema_number( self::SCALES[ $scale ][0] ),
			);
		}
		$node = array(
			'@type'        => 'Review',
			'reviewRating' => array( '@type' => 'Rating' ) + $rating,
			'author'       => array(
				'@type' => 'Organization' === $author['type'] ? 'Organization' : 'Person',
				'name'  => $author['name'],
			),
		);
		$published = '' !== (string) $model['tested'] ? (string) $model['tested'] : $date;
		if ( '' !== $published ) {
			$node['datePublished'] = $published;
		}
		if ( '' !== (string) $model['summary'] ) {
			$node['reviewBody'] = self::cut( wp_strip_all_tags( (string) $model['summary'] ), 500 );
		}
		foreach ( array(
			'positiveNotes' => $model['pros'],
			'negativeNotes' => $model['cons'],
		) as $key => $entries ) {
			if ( $entries ) {
				$items = array();
				foreach ( array_values( $entries ) as $i => $entry ) {
					$items[] = array(
						'@type'    => 'ListItem',
						'position' => $i + 1,
						'name'     => (string) $entry,
					);
				}
				$node[ $key ] = array(
					'@type'           => 'ItemList',
					'itemListElement' => $items,
				);
			}
		}
		return $node;
	}

	private static function schema_number( float $value ): string {
		return rtrim( rtrim( number_format( $value, 1, '.', '' ), '0' ), '.' );
	}

	/**
	 * Autor des Reviews nach Einstellung: Autor des Beitrags (Person) oder Name der Website (Organization).
	 *
	 * @return array{name: string, type: string}
	 */
	public static function author( int $post_id ): array {
		$site = function_exists( 'get_bloginfo' ) ? wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) : '';
		if ( 'author' === Settings::get( 'review_author' ) && $post_id > 0 && function_exists( 'get_post_field' ) && function_exists( 'get_the_author_meta' ) ) {
			$name = trim( wp_strip_all_tags( (string) get_the_author_meta( 'display_name', (int) get_post_field( 'post_author', $post_id ) ) ) );
			if ( '' !== $name ) {
				return array(
					'name' => $name,
					'type' => 'Person',
				);
			}
		}
		return array(
			'name' => '' !== $site ? $site : (string) wp_parse_url( (string) home_url( '/' ), PHP_URL_HOST ),
			'type' => 'Organization',
		);
	}

	/** Veröffentlichungsdatum des Beitrags (YYYY-MM-DD) oder ''. */
	public static function post_date( int $post_id ): string {
		return $post_id > 0 && function_exists( 'get_the_date' ) ? (string) get_the_date( 'Y-m-d', $post_id ) : '';
	}

	// ─── Eingabe im Editor ───────────────────────────────────────────────────────

	/** Meta für alle Beitragstypen (im Block-Editor nur bei Typen mit „custom-fields“ über REST erreichbar). */
	public static function register_meta(): void {
		if ( ! function_exists( 'register_post_meta' ) ) {
			return;
		}
		register_post_meta(
			'',
			self::META,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => true,
				'sanitize_callback' => array( self::class, 'clean' ),
				'auth_callback'     => static fn( $allowed, $meta_key = '', $post_id = 0 ): bool => current_user_can( 'edit_post', (int) $post_id ),
			)
		);
	}

	/** Beitragstypen mit Feld: öffentlich sichtbare, ohne Anhänge. */
	private static function supported( string $post_type ): bool {
		return '' !== $post_type && 'attachment' !== $post_type && function_exists( 'is_post_type_viewable' ) && is_post_type_viewable( $post_type );
	}

	/** Seitenleiste im Block-Editor (über die REST-Meta; braucht „custom-fields“ beim Beitragstyp). */
	public static function assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! self::supported( (string) $screen->post_type ) || ! post_type_supports( (string) $screen->post_type, 'custom-fields' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/rating.js', FILE ),
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-editor', 'wp-edit-post' ),
			VERSION,
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.affilinodeRating=' . wp_json_encode(
				array(
					'meta'   => self::META,
					'scales' => self::scale_choices(),
					'ranges' => self::SCALES,
					'texts'  => self::strings(),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Metabox für den klassischen Editor (im Block-Editor übernimmt die Seitenleiste, siehe TrackingId::meta_box()).
	 *
	 * @param string $post_type Beitragstyp.
	 */
	public static function meta_box( $post_type = '' ): void {
		$post_type = (string) $post_type;
		if ( ! self::supported( $post_type ) ) {
			return;
		}
		add_meta_box(
			'acp-rating',
			__( 'affilinode: test rating', 'affilinode' ),
			array( self::class, 'render_meta_box' ),
			$post_type,
			'side',
			'default',
			array( '__back_compat_meta_box' => post_type_supports( $post_type, 'custom-fields' ) )
		);
	}

	/**
	 * @param \WP_Post $post Beitrag.
	 */
	public static function render_meta_box( $post ): void {
		$data  = self::for_post( (int) $post->ID );
		$texts = self::strings();
		$value = static fn( string $key ): string => (string) ( $data[ $key ] ?? '' );
		$lines = static fn( array $list ): string => implode( "\n", $list );
		$crit  = $data ? implode( "\n", array_map( static fn( $c ) => $c['name'] . ': ' . self::number( $data['scale'], $c['score'] ), $data['criteria'] ) ) : '';
		wp_nonce_field( self::NONCE, self::NONCE );
		?>
		<p class="description"><?php echo esc_html( $texts['help'] ); ?></p>
		<p>
			<label for="acp-rating-scale"><?php echo esc_html( $texts['scale'] ); ?></label>
			<select id="acp-rating-scale" name="acp_rating[scale]" class="widefat">
				<?php foreach ( self::scale_choices() as [ $key, $label ] ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>"<?php echo $key === ( $data['scale'] ?? 'grade' ) ? ' selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p>
			<label for="acp-rating-score"><?php echo esc_html( $texts['score'] ); ?></label>
			<input type="text" id="acp-rating-score" name="acp_rating[score]" class="widefat" inputmode="decimal" value="<?php echo esc_attr( $data ? self::number( $data['scale'], $data['score'] ) : '' ); ?>">
		</p>
		<p>
			<label for="acp-rating-tested"><?php echo esc_html( $texts['tested'] ); ?></label>
			<input type="date" id="acp-rating-tested" name="acp_rating[tested]" class="widefat" value="<?php echo esc_attr( $value( 'tested' ) ); ?>">
		</p>
		<p>
			<label for="acp-rating-summary"><?php echo esc_html( $texts['summary'] ); ?></label>
			<textarea id="acp-rating-summary" name="acp_rating[summary]" class="widefat" rows="3" maxlength="<?php echo (int) self::LIMITS['summary']; ?>"><?php echo esc_textarea( $value( 'summary' ) ); ?></textarea>
		</p>
		<p>
			<label for="acp-rating-criteria"><?php echo esc_html( $texts['criteria'] ); ?></label>
			<textarea id="acp-rating-criteria" name="acp_rating[criteria]" class="widefat" rows="3" placeholder="<?php echo esc_attr( $texts['criteria_placeholder'] ); ?>"><?php echo esc_textarea( $crit ); ?></textarea>
		</p>
		<p>
			<label for="acp-rating-pros"><?php echo esc_html( $texts['pros'] ); ?></label>
			<textarea id="acp-rating-pros" name="acp_rating[pros]" class="widefat" rows="3"><?php echo esc_textarea( $lines( $data['pros'] ?? array() ) ); ?></textarea>
		</p>
		<p>
			<label for="acp-rating-cons"><?php echo esc_html( $texts['cons'] ); ?></label>
			<textarea id="acp-rating-cons" name="acp_rating[cons]" class="widefat" rows="3"><?php echo esc_textarea( $lines( $data['cons'] ?? array() ) ); ?></textarea>
		</p>
		<p>
			<label for="acp-rating-badge"><?php echo esc_html( $texts['badge'] ); ?></label>
			<input type="text" id="acp-rating-badge" name="acp_rating[badge]" class="widefat" maxlength="<?php echo (int) self::LIMITS['badge']; ?>" value="<?php echo esc_attr( $value( 'badge' ) ); ?>" placeholder="<?php echo esc_attr( $texts['badge_placeholder'] ); ?>">
		</p>
		<p>
			<label for="acp-rating-product"><?php echo esc_html( $texts['product'] ); ?></label>
			<input type="text" id="acp-rating-product" name="acp_rating[product]" class="widefat code" value="<?php echo esc_attr( $value( 'product' ) ); ?>" placeholder="asin:B0…" spellcheck="false" autocomplete="off">
		</p>
		<?php
	}

	/**
	 * @param int      $post_id Beitrag.
	 * @param \WP_Post $post    Beitrag.
	 */
	public static function save( $post_id, $post ): void {
		unset( $post );
		// Erst das Recht, dann das Nonce, erst danach wird irgendein weiterer Wert gelesen.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		// Jedes Feld des Formulars einzeln lesen und bereinigen; clean() prüft danach Feld für Feld.
		$raw = array();
		foreach ( array( 'scale', 'score', 'tested', 'summary', 'criteria', 'pros', 'cons', 'badge', 'product' ) as $field ) {
			if ( isset( $_POST['acp_rating'][ $field ] ) ) {
				$raw[ $field ] = sanitize_textarea_field( wp_unslash( $_POST['acp_rating'][ $field ] ) );
			}
		}
		$value = self::clean( $raw );
		if ( '' === $value ) {
			delete_post_meta( $post_id, self::META );
			return;
		}
		update_post_meta( $post_id, self::META, wp_slash( $value ) );
	}

	/** @return array<int, array{0: string, 1: string}> */
	public static function scale_choices(): array {
		return array(
			array( 'grade', __( 'School grade 1.0–6.0 (1 = best)', 'affilinode' ) ),
			array( 'points10', __( 'Points 0–10', 'affilinode' ) ),
			array( 'points100', __( 'Points 0–100', 'affilinode' ) ),
			array( 'stars5', __( 'Stars 0–5', 'affilinode' ) ),
		);
	}

	/** Texte für Seitenleiste und Metabox – über PHP übersetzt. */
	private static function strings(): array {
		return array(
			'title'                => __( 'affilinode: test rating', 'affilinode' ),
			'help'                 => __( 'Your own test rating for [affilinode_rating] and the block “Test review” in this post. Empty = the test rating from the affilinode dashboard. Only for products you have tested yourself.', 'affilinode' ),
			'scale'                => __( 'Scale', 'affilinode' ),
			'score'                => __( 'Overall score', 'affilinode' ),
			'tested'               => __( 'Test date', 'affilinode' ),
			'summary'              => __( 'Verdict', 'affilinode' ),
			'criteria'             => __( 'Criteria (one per line, “Name: score”)', 'affilinode' ),
			'criteria_placeholder' => __( "Battery: 1.7\nCamera: 2.3", 'affilinode' ),
			'pros'                 => __( 'Pros (one per line, empty = from affilinode)', 'affilinode' ),
			'cons'                 => __( 'Cons (one per line, empty = from affilinode)', 'affilinode' ),
			'badge'                => __( 'Badge (empty = from affilinode)', 'affilinode' ),
			'badge_placeholder'    => __( 'e.g. Test winner', 'affilinode' ),
			'product'              => __( 'Only for product (ID, asin:… – empty = all test ratings in this post)', 'affilinode' ),
			'invalid'              => __( 'The score does not fit the scale – the rating from affilinode is shown instead.', 'affilinode' ),
		);
	}
}
