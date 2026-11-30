/**
 * Gemeinsamer Kern des Produkt-Imports (#117).
 *
 * Genutzt von der Seite „Produktimport“ (admin-import.js, admin-pending.js) und vom Shortcode-Generator
 * (generator.js: Block, Knopf im klassischen Editor, Format-Knopf „affilinode-Link“, Generator-Seite). Hier
 * steht, was alle gleich machen müssen: Auftrag anlegen (AJAX → ImportPage → POST /v1/product-requests),
 * verfolgen bis zum Endzustand, Kandidaten wählen bzw. ablehnen – und wie ein Ergebnis zu lesen ist (Produkt,
 * 2er-Pack eines Einzelprodukts, Tarif eines Geräts). Die Oberfläche baut jeder Aufrufer selbst.
 *
 * window.affilinodeImportCore steht nur bereit, wenn der Benutzer importieren darf (ImportPage::enqueue_core()).
 */
( function ( w ) {
	'use strict';

	var cfg = w.affilinodeImport;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n || {};

	/** Endzustände der API. Alles andere heißt: läuft noch. */
	var FINAL = [ 'completed', 'needs_selection', 'not_found', 'failed', 'rejected' ];

	/** Höchstens so oft nachfragen (rund zwei Minuten) – danach läuft der Auftrag ohne Zuschauer weiter. */
	var MAX_ATTEMPTS = 12;

	function isFinal( status ) {
		return FINAL.indexOf( status ) >= 0;
	}

	/** Abstand bis zur nächsten Nachfrage: wächst mit jedem Versuch, höchstens 15 Sekunden. */
	function pollDelay( attempt ) {
		return Math.min( 2000 + attempt * 1500, 15000 );
	}

	/**
	 * AJAX an ImportPage. Fehler tragen `reason` (Code der API, z. B. `pack_needs_single`, `quota_exceeded`)
	 * und `httpCode`, damit Oberflächen eigene, übersetzte Hinweise zeigen können.
	 */
	function post( action, body, signal ) {
		var data = new URLSearchParams();
		data.set( 'action', action );
		data.set( '_wpnonce', cfg.nonce );
		Object.keys( body || {} ).forEach( function ( k ) {
			if ( body[ k ] !== undefined && body[ k ] !== null && body[ k ] !== '' ) {
				data.set( k, body[ k ] );
			}
		} );
		return w
			.fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: data.toString(),
				signal: signal,
			} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					var info = ( json && json.data ) || {};
					var err = new Error( info.message || t.error );
					err.reason = info.reason || '';
					err.httpCode = info.code || 0;
					throw err;
				}
				return json.data;
			} );
	}

	/** Tageskontingent erschöpft? Dann trifft es jede weitere Zeile genauso. */
	function isQuota( err ) {
		return !! err && ( err.httpCode === 429 || err.reason === 'quota_exceeded' || /429|Kontingent|quota/i.test( err.message || '' ) );
	}

	/** Abgebrochen (AbortController) – kein Fehler, nur „nicht mehr zusehen“. */
	function isAbort( err ) {
		return !! err && err.name === 'AbortError';
	}

	function wait( ms, signal ) {
		return new Promise( function ( resolve, reject ) {
			if ( signal && signal.aborted ) {
				reject( abortError() );
				return;
			}
			var timer = w.setTimeout( resolve, ms );
			if ( signal ) {
				signal.addEventListener( 'abort', function () {
					w.clearTimeout( timer );
					reject( abortError() );
				} );
			}
		} );
	}

	function abortError() {
		var err = new Error( 'aborted' );
		err.name = 'AbortError';
		return err;
	}

	/**
	 * Einen Auftrag bis zum Endzustand verfolgen. `onUpdate( request )` bei jedem Zwischenstand. Ergebnis:
	 * `{ request, watching }` – `watching` = nach der Obergrenze noch nicht fertig (läuft im Hintergrund weiter).
	 * Abbruch über `signal` lehnt mit einem AbortError ab.
	 */
	function track( request, opts ) {
		opts = opts || {};
		var max = opts.maxAttempts || MAX_ATTEMPTS;
		function step( current, attempt ) {
			if ( opts.onUpdate ) {
				opts.onUpdate( current );
			}
			if ( isFinal( current.status ) ) {
				return Promise.resolve( { request: current, watching: false } );
			}
			if ( attempt >= max ) {
				return Promise.resolve( { request: current, watching: true } );
			}
			return wait( pollDelay( attempt ), opts.signal )
				.then( function () {
					return post( 'affilinode_import_status', { id: current.id }, opts.signal );
				} )
				.then( function ( next ) {
					return step( next, attempt + 1 );
				} );
		}
		return step( request, 0 );
	}

	/** Eine Zeile (ASIN, EAN/GTIN, MPN, Adresse oder Suchbegriff) importieren und verfolgen. */
	function run( line, opts ) {
		opts = opts || {};
		return post( 'affilinode_import', { line: line }, opts.signal ).then( function ( request ) {
			return track( request, opts );
		} );
	}

	/** Kandidat übernehmen; bei einem Mehrstück-Kandidaten optional der Einzelkandidat (`single`). */
	function select( id, ref, single, signal ) {
		return post( 'affilinode_import_select', { id: id, candidate: ref, single: single || '' }, signal );
	}

	function reject( id ) {
		return post( 'affilinode_import_reject', { id: id } );
	}

	function pending( cursor ) {
		return post( 'affilinode_import_pending', { cursor: cursor || '' } );
	}

	/** Stückzahl eines Mehrstück-Kandidaten (2 = 2er-Pack), sonst 0. */
	function packCount( candidate ) {
		var n = candidate && candidate.packCount;
		return typeof n === 'number' && n > 1 ? n : 0;
	}

	/** Einzelkandidaten derselben Auswahl – mögliche Ziele für ein Pack. */
	function singles( request ) {
		return ( ( request && request.candidates ) || [] ).filter( function ( c ) {
			return ! packCount( c );
		} );
	}

	/** Zeile eines Kandidaten: Titel · Preis, dazu „2er-Pack“. */
	function candidateText( candidate ) {
		var n = packCount( candidate );
		return (
			candidate.title +
			( candidate.price && candidate.price.formatted ? ' · ' + candidate.price.formatted : '' ) +
			( n && t.pack ? ' · ' + t.pack.replace( '%d', String( n ) ) : '' )
		);
	}

	/**
	 * Was ein fertiger Auftrag bedeutet: `product` (eigenes Produkt), `pack` (Mehrstück-Angebot am
	 * Einzelprodukt `productId`) oder `tariff` (Gerät + Vertrag als Tarifangebot am Gerät `productId`).
	 * `tariffOffers` zählt Tarifangebote, die nebenbei an das Produkt gehängt wurden.
	 */
	function outcome( request ) {
		var match = ( request && request.match ) || {};
		var kind = match.method === 'pack' ? 'pack' : match.method === 'tariff' ? 'tariff' : 'product';
		var count = match.packCount;
		if ( kind === 'pack' && ! count ) {
			// Ältere Server: Stückzahl nur in der Notiz („2er-Pack (…) als Angebot …“)
			var found = /(\d+)er-Pack/.exec( ( match.notes || [] ).join( ' ' ) );
			count = found ? Number( found[ 1 ] ) : 0;
		}
		return {
			kind: kind,
			productId: ( request && request.productId ) || null,
			packCount: count || 0,
			tariffOffers: match.tariffOffers || 0,
			tariffName: match.tariffName || '',
		};
	}

	// ─── Auswahl bei „Auswahl nötig“ (gemeinsame Oberfläche) ────────────────

	var uid = 0;

	function el( tag, attrs, text ) {
		var node = w.document.createElement( tag );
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

	/** Meldung, die den Grund verständlich macht (eigener Text für bekannte Codes der API). */
	function errorText( err ) {
		if ( err && err.reason === 'pack_needs_single' && t.packNeedsSingle ) {
			return t.packNeedsSingle;
		}
		if ( isQuota( err ) && t.quota ) {
			return t.quota;
		}
		return ( err && err.message ) || t.error;
	}

	/**
	 * Kandidaten eines Auftrags mit „Diesen übernehmen“ in `container` hängen. Ein Mehrstück-Kandidat wird nie
	 * ein eigenes Produkt: Sein Knopf ordnet ihn als Pack zu – dem gewählten Einzelkandidaten derselben Auswahl
	 * oder (ohne Wahl) einem passenden Einzelprodukt im Konto.
	 *
	 * opts: { limit, scores (Trefferquote zeigen), marked (ref, den die KI vorschlug), onDone( request ), onError( err ) }
	 */
	function renderCandidates( container, request, opts ) {
		opts = opts || {};
		var single = singles( request );
		// Übernehmen dürfen nur Benutzer mit publish_posts (Server prüft dasselbe): Kandidaten zeigen, ohne Knöpfe
		var canDecide = cfg.canDecide !== false;
		if ( ! canDecide && ( request.candidates || [] ).length ) {
			container.appendChild( el( 'p', { class: 'acp-row__message' }, t.noDecide || '' ) );
		}
		( request.candidates || [] ).slice( 0, opts.limit || 5 ).forEach( function ( c ) {
			var n = packCount( c );
			var item = el( 'div', { class: 'acp-candidate' + ( n ? ' is-pack' : '' ) } );
			var label = el( 'span', { class: 'acp-candidate__title' }, candidateText( c ) );
			if ( opts.marked && c.ref === opts.marked ) {
				label.appendChild( el( 'span', { class: 'acp-product__tag' }, '★' ) );
			}
			item.appendChild( label );
			if ( c.shop && c.shop.name ) {
				item.appendChild( el( 'span', { class: 'acp-candidate__shop' }, c.shop.name ) );
			}
			if ( opts.scores && typeof c.score === 'number' ) {
				item.appendChild( el( 'span', { class: 'acp-candidate__shop' }, Math.round( c.score * 100 ) + ' %' ) );
			}
			if ( ! canDecide ) {
				container.appendChild( item );
				return;
			}
			var picker = null;
			if ( n && single.length ) {
				var id = 'acp-pack-' + ++uid;
				picker = el( 'select', { id: id, class: 'acp-candidate__single' } );
				picker.appendChild( el( 'option', { value: '' }, t.packAuto ) );
				single.forEach( function ( s ) {
					picker.appendChild( el( 'option', { value: s.ref }, s.title ) );
				} );
				item.appendChild( el( 'label', { for: id, class: 'acp-candidate__shop' }, t.packSingle ) );
				item.appendChild( picker );
			}
			var take = el( 'button', { type: 'button', class: 'button button-small' }, n ? t.packChoose : t.choose );
			var message = el( 'span', { class: 'acp-row__message', role: 'alert' } );
			take.addEventListener( 'click', function () {
				take.disabled = true;
				message.textContent = '';
				select( request.id, c.ref, picker ? picker.value : '' )
					.then( function ( updated ) {
						if ( opts.onDone ) {
							opts.onDone( updated );
						}
					} )
					.catch( function ( err ) {
						take.disabled = false;
						message.textContent = errorText( err );
						if ( opts.onError ) {
							opts.onError( err );
						}
					} );
			} );
			item.appendChild( take );
			item.appendChild( message );
			container.appendChild( item );
		} );
	}

	w.affilinodeImportCore = {
		renderCandidates: renderCandidates,
		errorText: errorText,
		config: cfg,
		i18n: t,
		FINAL: FINAL,
		isFinal: isFinal,
		pollDelay: pollDelay,
		post: post,
		isQuota: isQuota,
		isAbort: isAbort,
		track: track,
		run: run,
		select: select,
		reject: reject,
		pending: pending,
		packCount: packCount,
		singles: singles,
		candidateText: candidateText,
		outcome: outcome,
	};
} )( window );
