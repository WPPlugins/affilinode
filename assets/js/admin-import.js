/**
 * Produkt-Import im WordPress-Admin.
 *
 * Eine Zeile je Produkt. Die Zeilen werden NACHEINANDER geschickt, nicht parallel: Jeder Auftrag löst
 * echte Shop-Anfragen aus, und ein Schwall von fünfzig gleichzeitig wäre für das Kontingent und für die
 * Shops gleichermaßen unfreundlich. Der Mensch sieht dafür Zeile für Zeile, was passiert.
 *
 * Anlegen, Verfolgen und Auswählen macht der gemeinsame Kern (import-core.js, #117) – derselbe wie im
 * Shortcode-Generator.
 */
(function () {
	'use strict';

	var core = window.affilinodeImportCore;
	var root = document.getElementById( 'acp-import-root' );
	if ( ! core || ! root ) {
		return;
	}
	var cfg = core.config;
	var t = core.i18n;

	var LABEL = {
		queued: t.queued,
		searching: t.searching,
		selecting: t.selecting,
		completed: t.completed,
		needs_selection: t.needsChoice,
		not_found: t.notFound,
		failed: t.failed,
		rejected: t.rejected,
	};
	var TONE = {
		completed: 'ok',
		needs_selection: 'warn',
		not_found: 'muted',
		failed: 'bad',
		rejected: 'muted',
	};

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

	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		return Promise.resolve();
	}

	// ─── Aufbau ──────────────────────────────────────────────────────────────

	var form = el( 'div', { class: 'acp-import__form' } );
	var area = el( 'textarea', {
		class: 'acp-import__input',
		rows: '8',
		spellcheck: 'false',
		placeholder: t.placeholder,
	} );
	var start = el( 'button', { type: 'button', class: 'button button-primary' }, t.start );
	var hint = el( 'p', { class: 'acp-import__hint', role: 'status' } );
	form.appendChild( area );
	var controls = el( 'div', { class: 'acp-import__controls' } );
	controls.appendChild( start );
	controls.appendChild( hint );
	form.appendChild( controls );

	var results = el( 'div', { class: 'acp-import__results' } );
	root.appendChild( form );
	root.appendChild( results );

	// ─── Eine Zeile ──────────────────────────────────────────────────────────

	function Row( line ) {
		var node = el( 'div', { class: 'acp-row' } );
		var label = el( 'div', { class: 'acp-row__line' }, line );
		var state = el( 'div', { class: 'acp-row__state' }, t.running );
		var detail = el( 'div', { class: 'acp-row__detail' } );
		node.appendChild( label );
		node.appendChild( state );
		node.appendChild( detail );
		results.appendChild( node );

		function setState( status, message ) {
			state.textContent = LABEL[ status ] || status;
			node.className = 'acp-row is-' + ( TONE[ status ] || 'running' );
			detail.textContent = '';
			if ( message ) {
				detail.appendChild( el( 'span', { class: 'acp-row__message' }, message ) );
			}
		}

		function showProduct( request ) {
			var shortcode = '[affilinode_product id="' + request.productId + '"]';
			var code = el( 'code', {}, shortcode );
			var copy = el( 'button', { type: 'button', class: 'button button-small' }, t.copy );
			copy.addEventListener( 'click', function () {
				copyText( shortcode ).then( function () {
					copy.textContent = t.copied;
				} );
			} );
			detail.appendChild( code );
			detail.appendChild( copy );
		}

		function finish( request ) {
			setState( request.status, request.error || '' );
			if ( 'completed' === request.status && request.productId ) {
				showProduct( request );
			} else if ( 'needs_selection' === request.status ) {
				// Bei `needs_selection`: Kandidaten zeigen, damit ein Mensch entscheidet.
				core.renderCandidates( detail, request, { onDone: finish } );
			}
		}

		this.run = function () {
			return core
				.run( line, {
					onUpdate: function ( request ) {
						if ( ! core.isFinal( request.status ) ) {
							setState( request.status, '' );
						}
					},
				} )
				.then( function ( result ) {
					if ( result.watching ) {
						// Obergrenze erreicht – der Auftrag läuft weiter, nur ohne Zuschauer.
						detail.appendChild( el( 'span', { class: 'acp-row__message' }, t.stillRunning ) );
					} else {
						finish( result.request );
					}
					return result.request;
				} )
				.catch( function ( err ) {
					setState( 'failed', core.errorText( err ) );
					throw err;
				} );
		};
	}

	// ─── Ablauf ──────────────────────────────────────────────────────────────

	start.addEventListener( 'click', function () {
		var lines = area.value
			.split( /\r?\n/ )
			.map( function ( l ) {
				return l.trim();
			} )
			.filter( function ( l ) {
				return '' !== l;
			} );

		if ( ! lines.length ) {
			hint.textContent = t.empty;
			return;
		}
		if ( lines.length > cfg.maxLines ) {
			hint.textContent = t.tooMany.replace( '%d', String( cfg.maxLines ) );
			return;
		}

		start.disabled = true;
		hint.textContent = t.running;
		results.textContent = '';

		// Nacheinander, nicht parallel – siehe Kopfkommentar.
		var chain = Promise.resolve();
		var abgebrochen = false;
		lines.forEach( function ( line ) {
			chain = chain.then( function () {
				if ( abgebrochen ) {
					return null;
				}
				return new Row( line ).run().catch( function ( err ) {
					// Ein erschöpftes Tageskontingent trifft jede weitere Zeile genauso – dann aufhören.
					if ( core.isQuota( err ) ) {
						abgebrochen = true;
						hint.textContent = t.quota;
					}
					return null;
				} );
			} );
		} );
		chain.finally( function () {
			start.disabled = false;
			if ( ! abgebrochen ) {
				hint.textContent = '';
			}
		} );
	} );
} )();
