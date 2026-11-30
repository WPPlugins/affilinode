/**
 * Produktübersicht im WordPress-Admin.
 *
 * Kein Framework: Die Seite besteht aus einer Filterleiste und einer Liste, das rechtfertigt keine
 * Abhängigkeit. Der API-Schlüssel bleibt auf dem Server – dieses Skript spricht ausschließlich mit
 * admin-ajax.php (siehe ProductsPage::ajax_products).
 */
(function () {
	'use strict';

	var cfg = window.affilinodeProducts;
	var root = document.getElementById( 'acp-products-root' );
	if ( ! cfg || ! root ) {
		return;
	}
	var t = cfg.i18n;

	/** Zustand der Ansicht. `cursor` ist der Blätterpunkt der Kategorie-Liste. */
	var state = { q: '', type: '', cursor: '', loading: false, items: [], total: null };

	function post( body ) {
		var data = new URLSearchParams();
		data.set( 'action', 'affilinode_products' );
		data.set( '_wpnonce', cfg.nonce );
		Object.keys( body ).forEach( function ( k ) {
			data.set( k, body[ k ] );
		} );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: data.toString(),
		} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || t.error );
				}
				return json.data;
			} );
	}

	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( k === 'class' ) {
				node.className = attrs[ k ];
			} else {
				node.setAttribute( k, attrs[ k ] );
			}
		} );
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	// ─── Aufbau ──────────────────────────────────────────────────────────────

	var bar = el( 'div', { class: 'acp-products__bar' } );
	var search = el( 'input', { type: 'search', class: 'acp-products__search', placeholder: t.search } );
	var types = el( 'select', { class: 'acp-products__types' } );
	var count = el( 'span', { class: 'acp-products__count' } );
	bar.appendChild( search );
	bar.appendChild( types );
	bar.appendChild( count );

	var list = el( 'div', { class: 'acp-products__list' } );
	var footer = el( 'div', { class: 'acp-products__footer' } );
	var more = el( 'button', { type: 'button', class: 'button' }, t.more );
	var status = el( 'p', { class: 'acp-products__status', role: 'status' } );
	footer.appendChild( more );
	footer.appendChild( status );

	root.appendChild( bar );
	root.appendChild( list );
	root.appendChild( footer );

	// ─── Darstellung ─────────────────────────────────────────────────────────

	/**
	 * Preis eines Produkts. `bestPrice` ist null, solange das Produkt nur Katalogeintrag ist – es hat
	 * dann noch keinen abgefragten Preis. Das ist kein Fehler, sondern der Normalfall für alles, was
	 * noch niemand angefordert hat.
	 */
	function priceText( product ) {
		if ( product.bestPrice && product.bestPrice.formatted ) {
			return product.bestPrice.formatted;
		}
		return t.noOffer;
	}

	function card( product ) {
		var row = el( 'div', { class: 'acp-product' } );

		var figure = el( 'div', { class: 'acp-product__image' } );
		if ( product.image && product.image.url ) {
			figure.appendChild(
				el( 'img', { src: product.image.url, alt: product.image.alt || '', loading: 'lazy' } )
			);
		}
		row.appendChild( figure );

		var body = el( 'div', { class: 'acp-product__body' } );
		body.appendChild( el( 'strong', { class: 'acp-product__title' }, product.title || '' ) );
		var meta = el( 'div', { class: 'acp-product__meta' } );
		if ( product.brand ) {
			meta.appendChild( el( 'span', {}, product.brand ) );
		}
		if ( product.productType && product.productType.label ) {
			meta.appendChild( el( 'span', {}, product.productType.label ) );
		}
		if ( product.activityState === 'catalog' ) {
			// Katalogeinträge bekommen keine Preisaktualisierung, bis sie jemand anfordert.
			meta.appendChild( el( 'span', { class: 'acp-product__tag' }, t.catalogOnly ) );
		}
		meta.appendChild( el( 'span', { class: 'acp-product__price' }, priceText( product ) ) );
		body.appendChild( meta );

		var shortcode = '[affilinode_product id="' + ( product.id || '' ) + '"]';
		var actions = el( 'div', { class: 'acp-product__actions' } );
		var copy = el( 'button', { type: 'button', class: 'button button-small' }, t.copy );
		copy.addEventListener( 'click', function () {
			copyText( shortcode ).then( function () {
				copy.textContent = t.copied;
				window.setTimeout( function () {
					copy.textContent = t.copy;
				}, 1500 );
			} );
		} );
		actions.appendChild( copy );
		if ( cfg.pageAction && product.id ) {
			// Eigene Produktseite: Formular statt Link, damit die Anlage per POST mit Nonce läuft.
			var form = el( 'form', { method: 'post', action: cfg.pageAction, class: 'acp-product__page' } );
			form.appendChild( el( 'input', { type: 'hidden', name: 'action', value: 'affilinode_create_product_page' } ) );
			form.appendChild( el( 'input', { type: 'hidden', name: '_wpnonce', value: cfg.pageNonce } ) );
			form.appendChild( el( 'input', { type: 'hidden', name: 'product', value: product.id } ) );
			form.appendChild( el( 'input', { type: 'hidden', name: 'title', value: product.title || '' } ) );
			form.appendChild( el( 'button', { type: 'submit', class: 'button button-small' }, t.createPage ) );
			actions.appendChild( form );
		}
		actions.appendChild( el( 'code', { class: 'acp-product__code' }, shortcode ) );
		if ( product.id && cfg.channels && cfg.channels.length ) {
			body.appendChild( geoLinkForm( product ) );
		}
		if ( cfg.dashboard && product.id ) {
			var link = el(
				'a',
				{
					class: 'acp-product__link',
					href: cfg.dashboard + '/products/' + product.id,
					target: '_blank',
					rel: 'noreferrer noopener',
				},
				t.openInDash
			);
			actions.appendChild( link );
		}
		body.appendChild( actions );
		row.appendChild( body );
		return row;
	}

	/**
	 * Social-Assistent (#124): Geo-Kurzlink für das Produkt erzeugen – Ziel je Land des Besuchers nach den Regeln
	 * der Site. Regeln, Ausnahmen je Land und Klicks stehen im Dashboard unter „Links“.
	 */
	function geoLinkForm( product ) {
		var box = el( 'details', { class: 'acp-product__geo' } );
		box.appendChild( el( 'summary', {}, t.geoLink ) );
		box.appendChild( el( 'p', { class: 'description' }, t.geoLinkHint ) );
		var row = el( 'div', { class: 'acp-product__actions' } );
		var select = el( 'select', { 'aria-label': t.channel } );
		cfg.channels.forEach( function ( channel ) {
			select.appendChild( el( 'option', { value: channel }, channel.charAt( 0 ).toUpperCase() + channel.slice( 1 ) ) );
		} );
		row.appendChild( select );
		var label = el( 'label', {} );
		var overview = el( 'input', { type: 'checkbox' } );
		label.appendChild( overview );
		label.appendChild( document.createTextNode( ' ' + t.overview ) );
		row.appendChild( label );
		var button = el( 'button', { type: 'button', class: 'button button-small' }, t.create );
		row.appendChild( button );
		box.appendChild( row );
		var result = el( 'div', { class: 'acp-product__actions' } );
		box.appendChild( result );
		button.addEventListener( 'click', function () {
			button.disabled = true;
			button.textContent = t.creating;
			result.textContent = '';
			post( { what: 'shortlink', product: product.id, channel: select.value, overview: overview.checked ? '1' : '' } )
				.then( function ( data ) {
					var input = el( 'input', { type: 'text', readonly: 'readonly', class: 'regular-text', value: data.shortUrl || '' } );
					var copy = el( 'button', { type: 'button', class: 'button button-small' }, t.copyLink );
					copy.addEventListener( 'click', function () {
						copyText( data.shortUrl || '' ).then( function () {
							copy.textContent = t.copied;
						} );
					} );
					result.appendChild( input );
					result.appendChild( copy );
					( data.notes || [] ).forEach( function ( note ) {
						result.appendChild( el( 'p', { class: 'description' }, note ) );
					} );
					// Eigene Rabattcodes (#175): fertige Textbausteine mit Code und Kurzlink zum Kopieren
					( data.codes || [] ).forEach( function ( code ) {
						var snippet = el( 'textarea', { readonly: 'readonly', rows: '2', class: 'large-text', 'aria-label': t.codeSnippet } );
						snippet.value = code.text || '';
						var copySnippet = el( 'button', { type: 'button', class: 'button button-small' }, t.copyText );
						copySnippet.addEventListener( 'click', function () {
							copyText( code.text || '' ).then( function () {
								copySnippet.textContent = t.copied;
							} );
						} );
						result.appendChild( el( 'p', { class: 'description' }, t.codeSnippet ) );
						result.appendChild( snippet );
						result.appendChild( copySnippet );
					} );
				} )
				.catch( function ( err ) {
					result.appendChild( el( 'p', { class: 'acp-error' }, err.message || t.error ) );
				} )
				.then( function () {
					button.disabled = false;
					button.textContent = t.create;
				} );
		} );
		return box;
	}

	/** Zwischenablage: `navigator.clipboard` gibt es nur in sicheren Kontexten, sonst der alte Weg. */
	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		return new Promise( function ( resolve ) {
			var area = document.createElement( 'textarea' );
			area.value = text;
			area.setAttribute( 'readonly', 'readonly' );
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild( area );
			area.select();
			try {
				document.execCommand( 'copy' );
			} catch {
				/* Dann eben nicht – der Shortcode steht daneben und lässt sich markieren. */
			}
			document.body.removeChild( area );
			resolve();
		} );
	}

	function render() {
		list.textContent = '';
		if ( ! state.items.length && ! state.loading ) {
			list.appendChild( el( 'p', { class: 'acp-products__empty' }, root.dataset.empty ) );
		}
		state.items.forEach( function ( product ) {
			list.appendChild( card( product ) );
		} );
		more.hidden = ! state.cursor;
		count.textContent = state.total === null ? '' : state.total + ' ' + t.resultCount;
	}

	// ─── Laden ───────────────────────────────────────────────────────────────

	function load( append ) {
		if ( state.loading ) {
			return;
		}
		if ( state.q && state.q.length < 2 && ! state.type ) {
			status.textContent = t.searchHint;
			return;
		}
		state.loading = true;
		status.textContent = t.loading;
		post( { q: state.q, type: state.type, cursor: append ? state.cursor : '' } )
			.then( function ( data ) {
				// Zwei Endpunkte, zwei Namen: `items` aus der Kategorie-Liste, `hits` aus der Suche.
				var products = data.items || data.hits || [];
				state.items = append ? state.items.concat( products ) : products;
				state.cursor = data.nextCursor || '';
				state.total = typeof data.total === 'number' ? data.total : null;
				status.textContent = data.needsType ? t.searchHint : '';
				render();
			} )
			.catch( function ( err ) {
				status.textContent = err.message || t.error;
			} )
			.finally( function () {
				state.loading = false;
			} );
	}

	var timer = 0;
	search.addEventListener( 'input', function () {
		window.clearTimeout( timer );
		timer = window.setTimeout( function () {
			state.q = search.value.trim();
			state.cursor = '';
			load( false );
		}, 350 );
	} );
	types.addEventListener( 'change', function () {
		state.type = types.value;
		state.cursor = '';
		load( false );
	} );
	more.addEventListener( 'click', function () {
		load( true );
	} );

	// Produktarten holen und die erste als Startansicht nehmen – eine leere Seite hilft niemandem.
	post( { what: 'categories' } )
		.then( function ( data ) {
			/*
			 * Nur Arten anzeigen, unter denen wirklich Produkte liegen. Abstrakte Arten gliedern nur
			 * ("Computer-Hardware") und hätten keine eigene Liste; leere Arten wären ein Klick ins Nichts.
			 */
			var categories = ( data.categories || [] ).filter( function ( c ) {
				return ! c.abstract && c.productCount > 0;
			} );
			types.appendChild( el( 'option', { value: '' }, t.allTypes ) );
			categories.forEach( function ( c ) {
				types.appendChild(
					el( 'option', { value: c.key }, ( c.labelPlural || c.label ) + ' (' + c.productCount + ')' )
				);
			} );
			// Die größte Art als Startansicht – eine leere Seite hilft niemandem.
			if ( categories.length ) {
				var biggest = categories.reduce( function ( a, b ) {
					return b.productCount > a.productCount ? b : a;
				} );
				types.value = biggest.key;
				state.type = biggest.key;
			}
			load( false );
		} )
		.catch( function ( err ) {
			status.textContent = err.message || t.error;
		} );
} )();
