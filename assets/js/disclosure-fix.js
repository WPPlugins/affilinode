/**
 * Kennzeichnungs-Check (#133): Knöpfe „Hinweis einfügen“ / „rel ergänzen“ → POST disclosure/fix, danach neu laden.
 * Adresse und REST-Nonce kommen aus window.affilinodeDisclosure (PHP: Disclosure::fix_script()).
 */
( function () {
	'use strict';

	var cfg = window.affilinodeDisclosure || {};
	var url = cfg.url || '';
	var nonce = cfg.nonce || '';
	document.querySelectorAll( '[data-acp-disc-fix]' ).forEach( function ( b ) {
		if ( b.dataset.acpBound ) { return; }
		b.dataset.acpBound = '1';
		b.addEventListener( 'click', function () {
			b.disabled = true;
			fetch( url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce }, body: JSON.stringify( { post: Number( b.dataset.post ), fix: b.dataset.acpDiscFix } ) } )
				.then( function ( r ) { return r.json().then( function ( d ) { if ( ! r.ok ) { throw new Error( d && d.message ? d.message : r.status ); } return d; } ); } )
				.then( function () { location.reload(); } )
				.catch( function ( e ) { b.disabled = false; alert( e.message ); } );
		} );
	} );
} )();
