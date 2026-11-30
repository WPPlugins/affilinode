/**
 * Live-Vorschau der Darstellung in den Einstellungen (#71).
 *
 * Die Vorschau (iframe, Admin::appearance_preview()) zeigt Beispielkarten mit den echten Templates. Ändert sich ein
 * Wert der Darstellung (Farben, Buttongröße, Eckenradius, Badge-Farben), holt das Skript das CSS über
 * POST affilinode/v1/appearance – dieselbe Berechnung inkl. Textkontrast wie im Frontend, nichts wird gespeichert –
 * und setzt es in den iframe (Stil-Element affilinode-inline-css der Vorschau-Seite). Wählt jemand eine Farbe, entfällt „Automatisch“ dieses Felds.
 */
(function () {
	'use strict';

	var cfg = window.affilinodeAppearance;
	var frame = document.getElementById( 'acp-appearance-frame' );
	var form = document.getElementById( 'acp-settings' );
	if ( ! cfg || ! frame || ! form || ! window.fetch ) {
		return;
	}
	var timer = null;
	var seq = 0;

	function field( key, part ) {
		return form.querySelector( '[name="acp[' + key + ']' + ( part ? '[' + part + ']' : '' ) + '"]' );
	}

	function value( key ) {
		var auto = field( key, 'auto' );
		if ( auto ) {
			var color = field( key, 'color' );
			return auto.checked || ! color ? '' : color.value;
		}
		var input = field( key );
		return input ? input.value : undefined;
	}

	function update() {
		var values = {};
		cfg.keys.forEach( function ( key ) {
			var v = value( key );
			if ( v !== undefined ) {
				values[ key ] = v;
			}
		} );
		var mine = ++seq;
		fetch( cfg.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( { values: values } ),
		} )
			.then( function ( res ) {
				return res.ok ? res.json() : null;
			} )
			.then( function ( data ) {
				var doc = frame.contentDocument;
				var style = doc && doc.getElementById( 'affilinode-inline-css' );
				if ( data && mine === seq && style && typeof data.css === 'string' ) {
					style.textContent = data.css;
				}
			} )
			.catch( function () {} );
	}

	function relevant( name ) {
		return cfg.keys.some( function ( key ) {
			return name.indexOf( 'acp[' + key + ']' ) === 0;
		} );
	}

	function changed( event ) {
		var name = event.target && event.target.name ? event.target.name : '';
		if ( ! relevant( name ) ) {
			return;
		}
		// Eigene Farbe gewählt → „Automatisch“ aus
		if ( /\[color\]$/.test( name ) ) {
			var auto = form.querySelector( '[name="' + name.replace( /\[color\]$/, '[auto]' ) + '"]' );
			if ( auto ) {
				auto.checked = false;
			}
		}
		clearTimeout( timer );
		timer = setTimeout( update, 250 );
	}

	form.addEventListener( 'input', changed );
	form.addEventListener( 'change', changed );
})();
