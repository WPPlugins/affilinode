/**
 * Link-Wächter im Beitrags-Check (#122, #127): Knöpfe „Ersetzen“, „Nachfolger“, „Ignorieren“, „Rückgängig“ und die
 * Sammelaktionen rufen POST affilinode/v1/link-guard/… auf und laden die Seite neu. Adresse und REST-Nonce kommen
 * aus window.affilinodeLinkGuard (PHP: LinkGuard::render_section()).
 */
( function () {
	'use strict';

	var cfg = window.affilinodeLinkGuard || {};
	var base = cfg.base || '';
	var nonce = cfg.nonce || '';

	function call( path, body ) {
		return fetch( base + path, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce }, body: JSON.stringify( body ) } )
			.then( function ( r ) { return r.json().then( function ( d ) { if ( ! r.ok ) { throw new Error( d && d.message ? d.message : r.status ); } return d; } ); } );
	}
	function replace( row ) {
		var select = row.querySelector( '[data-acp-lg-to]' );
		return call( 'replace', { post: Number( row.dataset.post ), from: row.dataset.ref, to: select.value, title: select.options[ select.selectedIndex ].text } );
	}
	function done( p ) { p.then( function () { location.reload(); } ).catch( function ( e ) { alert( e.message ); } ); }
	// Nachfolger verfügbar (#127): ersetzen bzw. ergänzen je Beitrag oder für alle offenen einer Gruppe
	function successor( row, mode ) {
		return call( 'replace', { post: Number( row.dataset.post ), from: row.dataset.ref, to: row.dataset.to, title: row.dataset.toTitle, mode: mode } );
	}
	document.querySelectorAll( '[data-acp-lg-succ]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () { b.disabled = true; done( successor( b.closest( 'tr' ), b.dataset.acpLgSucc ) ); } );
	} );
	document.querySelectorAll( '[data-acp-lg-succ-all]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var rows = b.closest( '[data-acp-lg-group]' ).querySelectorAll( 'tr[data-acp-lg-open]' );
			if ( ! rows.length ) { return; }
			b.disabled = true;
			var chain = Promise.resolve();
			Array.prototype.forEach.call( rows, function ( row ) { chain = chain.then( function () { return successor( row, b.dataset.acpLgSuccAll ); } ); } );
			done( chain );
		} );
	} );
	document.querySelectorAll( '[data-acp-lg-replace]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () { b.disabled = true; done( replace( b.closest( 'tr' ) ) ); } );
	} );
	document.querySelectorAll( '[data-acp-lg-ignore]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () { var row = b.closest( 'tr' ); done( call( 'ignore', { post: Number( row.dataset.post ), ref: row.dataset.ref, ignored: b.dataset.acpLgIgnore === '1' } ) ); } );
	} );
	document.querySelectorAll( '[data-acp-lg-undo]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () { b.disabled = true; done( call( 'undo', { entry: b.dataset.acpLgUndo } ) ); } );
	} );
	var all = document.querySelector( '[data-acp-lg-all]' );
	if ( all ) {
		all.addEventListener( 'change', function () { document.querySelectorAll( '[data-acp-lg-pick]' ).forEach( function ( c ) { c.checked = all.checked; } ); } );
	}
	var bulk = document.querySelector( '[data-acp-lg-bulk]' );
	if ( bulk ) {
		bulk.addEventListener( 'click', function () {
			var rows = Array.prototype.map.call( document.querySelectorAll( '[data-acp-lg-pick]:checked' ), function ( c ) { return c.closest( 'tr' ); } );
			if ( ! rows.length ) { return; }
			bulk.disabled = true;
			// Nacheinander – zwei Ersetzungen im selben Beitrag dürfen sich nicht überschreiben
			var chain = Promise.resolve();
			rows.forEach( function ( row ) { chain = chain.then( function () { return replace( row ); } ); } );
			done( chain );
		} );
	}
} )();
