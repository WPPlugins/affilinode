/**
 * Reiter „Offene Auswahl“ des Produkt-Imports.
 *
 * Hier stehen die Aufträge, bei denen mehrere Treffer gleich gut passten. affilinode entscheidet die
 * bewusst NICHT selbst – ein falsch zugeordnetes Produkt fällt später niemandem auf, es steht nur
 * dauerhaft der falsche Preis und der falsche Link im Beitrag.
 *
 * Getrennt vom Importlauf, weil diese Fälle den Lauf überleben: Wer die Seite schließt, findet sie
 * hier wieder – vorher waren sie schlicht verloren.
 */
(function () {
	'use strict';

	// Auswählen und Ablehnen über den gemeinsamen Kern (import-core.js, #117) – wie im Shortcode-Generator
	var core = window.affilinodeImportCore;
	var root = document.getElementById( 'acp-pending-root' );
	var importRoot = document.getElementById( 'acp-import-root' );
	var tabs = document.querySelectorAll( '[data-acp-view]' );
	if ( ! core || ! root || ! importRoot || ! tabs.length ) {
		return;
	}
	var t = core.i18n;
	var geladen = false;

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

	var intro = el( 'p', { class: 'acp-import__hint' }, t.openTitle );
	var reload = el( 'button', { type: 'button', class: 'button' }, t.openReload );
	var head = el( 'div', { class: 'acp-import__controls' } );
	head.appendChild( reload );
	var status = el( 'p', { class: 'acp-import__hint', role: 'status' } );
	head.appendChild( status );
	var list = el( 'div', { class: 'acp-import__results' } );
	root.appendChild( intro );
	root.appendChild( head );
	root.appendChild( list );

	/** Was der Auftraggeber eingegeben hat – für den Menschen, der jetzt entscheidet. */
	function eingabeText( request ) {
		var input = request.input || {};
		return input.query || input.gtin || input.asin || input.mpn || input.url || request.id;
	}

	function zeile( request ) {
		var node = el( 'div', { class: 'acp-row is-warn' } );
		node.appendChild( el( 'div', { class: 'acp-row__line' }, eingabeText( request ) ) );

		var when = request.createdAt ? new Date( request.createdAt ).toLocaleString() : '';
		node.appendChild( el( 'div', { class: 'acp-row__state' }, when ) );

		var detail = el( 'div', { class: 'acp-row__detail' } );
		node.appendChild( detail );

		if ( request.error ) {
			detail.appendChild( el( 'span', { class: 'acp-row__message' }, request.error ) );
		}

		/*
		 * Das Urteil der KI wird angezeigt, auch wenn es nicht zur automatischen Übernahme gereicht
		 * hat – es ist die beste Vorarbeit, die der Mensch hier bekommen kann. Es entscheidet aber
		 * nichts: Der Kandidat, den sie vorschlug, ist nur markiert.
		 */
		var gewählt = request.llmCheck && request.llmCheck.choice;
		if ( request.llmCheck && request.llmCheck.reason ) {
			var pct = Math.round( ( request.llmCheck.confidence || 0 ) * 100 );
			detail.appendChild(
				el( 'span', { class: 'acp-row__message' }, t.aiSays + ' (' + pct + ' %): ' + request.llmCheck.reason )
			);
		}

		// Ein 2er-Pack wird dabei nie ein eigenes Produkt, sondern dem Einzelprodukt zugeordnet (Kern, #117)
		core.renderCandidates( detail, request, {
			limit: 25,
			scores: true,
			marked: gewählt,
			onDone: function ( updated ) {
				node.className = 'acp-row is-ok';
				detail.textContent = '';
				node.querySelector( '.acp-row__state' ).textContent = t.completed;
				if ( updated.productId ) {
					detail.appendChild( el( 'code', {}, '[affilinode_product id="' + updated.productId + '"]' ) );
				}
			},
		} );

		/*
		 * Ablehnen gehört dazu: Eine Prüfliste, aus der man nur durch Annehmen herauskommt, wächst so
		 * lange, bis niemand mehr hinsieht. Mit Rückfrage, weil es nicht rückgängig zu machen ist.
		 */
		// Entscheiden (übernehmen, ablehnen) nur mit publish_posts – der Kern zeigt dann einen Hinweis statt Knöpfen
		if ( core.config.canDecide === false ) {
			return node;
		}
		var ablehnen = el( 'button', { type: 'button', class: 'button button-link-delete' }, t.reject );
		ablehnen.addEventListener( 'click', function () {
			if ( ! window.confirm( t.rejectAsk ) ) {
				return;
			}
			ablehnen.disabled = true;
			core
				.reject( request.id )
				.then( function () {
					node.className = 'acp-row is-muted';
					detail.textContent = '';
					node.querySelector( '.acp-row__state' ).textContent = t.rejected;
				} )
				.catch( function ( err ) {
					ablehnen.disabled = false;
					detail.appendChild( el( 'span', { class: 'acp-row__message' }, err.message ) );
				} );
		} );
		detail.appendChild( ablehnen );

		return node;
	}

	function laden() {
		status.textContent = t.running;
		list.textContent = '';
		core
			.pending()
			.then( function ( data ) {
				var requests = data.requests || [];
				status.textContent = '';
				if ( ! requests.length ) {
					list.appendChild( el( 'p', { class: 'acp-products__empty' }, t.openEmpty ) );
					return;
				}
				requests.forEach( function ( request ) {
					list.appendChild( zeile( request ) );
				} );
			} )
			.catch( function ( err ) {
				// 404 heißt: Der Server ist älter als dieser Endpunkt – das ist keine Störung.
				status.textContent = err.httpCode === 404 ? t.openEmpty : err.message || t.error;
			} );
	}

	reload.addEventListener( 'click', laden );

	// ─── Reiterwechsel ───────────────────────────────────────────────────────

	tabs.forEach( function ( tab ) {
		tab.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			var offen = tab.dataset.acpView === 'open';
			importRoot.hidden = offen;
			root.hidden = ! offen;
			tabs.forEach( function ( other ) {
				other.classList.toggle( 'nav-tab-active', other === tab );
			} );
			// Erst beim ersten Hinsehen laden – wer nur importieren will, soll dafür nicht warten.
			if ( offen && ! geladen ) {
				geladen = true;
				laden();
			}
		} );
	} );
} )();
