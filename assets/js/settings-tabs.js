/**
 * Reiter-Umschaltung der Einstellungen.
 *
 * Ohne JavaScript bleiben alle Abschnitte sichtbar (die Klasse `is-enhanced` setzt erst dieses Skript) –
 * eine Einstellungsseite, die ohne Skript leer ist, wäre schlechter als eine ohne Reiter. Der aktive
 * Reiter steht im Anker der Adresse, damit ein Lesezeichen oder ein Neuladen dort bleibt, wo man war.
 *
 * Für Hilfstechnik wird aus den Links das WAI-ARIA-Reitermuster: role=tablist/tab/tabpanel, aria-selected,
 * aria-controls/aria-labelledby, nur der aktive Reiter ist per Tab-Taste erreichbar (tabindex), Pfeiltasten
 * wechseln den Reiter, Pos1/Ende springen an Anfang und Ende.
 */
( function () {
	'use strict';

	var form = document.getElementById( 'acp-settings' );
	if ( ! form ) { return; }
	var tabs = Array.prototype.slice.call( form.querySelectorAll( '[data-acp-tab]' ) );
	var panels = form.querySelectorAll( '[data-acp-panel]' );
	if ( ! tabs.length ) { return; }
	form.classList.add( 'is-enhanced' );

	var list = tabs[ 0 ].parentNode;
	list.setAttribute( 'role', 'tablist' );
	tabs.forEach( function ( tab ) {
		tab.setAttribute( 'role', 'tab' );
		tab.setAttribute( 'aria-controls', 'acp-sec-' + tab.dataset.acpTab );
		// Statt „aktuelle Seite“ gilt jetzt aria-selected
		tab.removeAttribute( 'aria-current' );
	} );
	panels.forEach( function ( panel ) {
		panel.setAttribute( 'role', 'tabpanel' );
		panel.setAttribute( 'aria-labelledby', 'acp-tab-' + panel.dataset.acpPanel );
	} );

	function show( key ) {
		var found = false;
		panels.forEach( function ( panel ) {
			var match = panel.dataset.acpPanel === key;
			panel.hidden = ! match;
			found = found || match;
		} );
		tabs.forEach( function ( tab ) {
			var active = tab.dataset.acpTab === key;
			tab.classList.toggle( 'nav-tab-active', active );
			tab.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', active ? '0' : '-1' );
		} );
		return found;
	}

	function select( tab ) {
		show( tab.dataset.acpTab );
		history.replaceState( null, '', '#acp-sec-' + tab.dataset.acpTab );
	}

	tabs.forEach( function ( tab ) {
		tab.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			select( tab );
		} );
		tab.addEventListener( 'keydown', function ( event ) {
			var index = tabs.indexOf( tab );
			var next = null;
			if ( 'ArrowRight' === event.key ) {
				next = tabs[ ( index + 1 ) % tabs.length ];
			} else if ( 'ArrowLeft' === event.key ) {
				next = tabs[ ( index - 1 + tabs.length ) % tabs.length ];
			} else if ( 'Home' === event.key ) {
				next = tabs[ 0 ];
			} else if ( 'End' === event.key ) {
				next = tabs[ tabs.length - 1 ];
			} else if ( ' ' === event.key ) {
				// Ein Link mit role=tab reagiert von Haus aus nur auf die Eingabetaste
				event.preventDefault();
				select( tab );
				return;
			}
			if ( ! next ) { return; }
			event.preventDefault();
			select( next );
			next.focus();
		} );
	} );

	var fromHash = ( location.hash || '' ).replace( '#acp-sec-', '' );
	if ( ! fromHash || ! show( fromHash ) ) {
		show( tabs[ 0 ].dataset.acpTab );
	}

	/*
	 * Ein Pflichtfeld in einem ausgeblendeten Reiter lässt sich nicht anzeigen – der Browser
	 * bricht das Absenden dann wortlos ab. Deshalb beim Fehlschlag den Reiter aufmachen, in dem
	 * das Feld steckt.
	 */
	form.addEventListener(
		'invalid',
		function ( event ) {
			var panel = event.target.closest( '[data-acp-panel]' );
			if ( panel ) { show( panel.dataset.acpPanel ); }
		},
		true
	);
} )();
