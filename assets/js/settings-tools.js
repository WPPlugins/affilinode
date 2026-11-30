/**
 * Werkzeuge der Einstellungsseite (#218): Suche, „Erweiterte Einstellungen anzeigen“ und „Abschnitt zurücksetzen“.
 *
 * Setzt settings-tabs.js voraus (Reiter, Klasse nav-tab-active). Ohne dieses Skript bleibt alles sichtbar und
 * unverändert: Leiste und Zurücksetzen-Knöpfe sind bis hierher per hidden verborgen, Felder werden nie entfernt.
 *
 * - Suche: Alle Wörter müssen in Name, Hilfetext oder Auswahltexten einer Zeile vorkommen. Treffer erscheinen
 *   abschnittsübergreifend (mit Abschnittsüberschrift); erweiterte Felder zählen mit. Ein Klick auf einen Reiter
 *   beendet die Suche.
 * - Erweitert: Zeilen mit data-acp-advanced sind ausgeblendet, solange der Schalter aus ist (Merkzettel im Browser).
 *   Ausgeblendete Felder werden beim Speichern trotzdem mitgeschickt.
 * - Zurücksetzen: Setzt die Felder eines Abschnitts im Formular auf die Standardwerte (data-acp-default); gespeichert
 *   wird erst mit „Einstellungen speichern“. Geheimnisse (kein data-acp-default) bleiben unberührt; bei „Netzwerkwert
 *   verwenden“ (Multisite) wird dieses Häkchen gesetzt.
 */
( function () {
	'use strict';

	var STORE = 'affilinodeShowAdvanced';
	var bar = document.getElementById( 'acp-settings-tools' );
	var form = document.getElementById( 'acp-settings' );
	var search = document.getElementById( 'acp-settings-search' );
	if ( ! bar || ! form || ! search ) { return; }
	var advanced = document.getElementById( 'acp-settings-advanced' );
	var found = document.getElementById( 'acp-settings-found' );

	var rows = Array.prototype.slice.call( form.querySelectorAll( 'tr[data-acp-key]' ) ).map( function ( row ) {
		var text = ( row.textContent || '' ) + ' ' + ( row.dataset.acpKey || '' );
		return { row: row, text: text.toLowerCase().replace( /\s+/g, ' ' ), advanced: !! row.dataset.acpAdvanced };
	} );
	var panels = Array.prototype.slice.call( form.querySelectorAll( '[data-acp-panel]' ) );
	var tabs = Array.prototype.slice.call( form.querySelectorAll( '[data-acp-tab]' ) );
	var resets = Array.prototype.slice.call( form.querySelectorAll( '[data-acp-reset]' ) );

	var terms = [];
	var showAdvanced = false;
	try { showAdvanced = '1' === window.localStorage.getItem( STORE ); } catch ( e ) { void e; /* ohne Speicher: Standard */ }
	if ( advanced ) { advanced.checked = showAdvanced; }

	function activeKey() {
		var tab = form.querySelector( '.nav-tab-active' );
		return tab ? tab.dataset.acpTab : '';
	}

	function matches( entry ) {
		return terms.every( function ( term ) { return entry.text.indexOf( term ) !== -1; } );
	}

	function render() {
		var searching = terms.length > 0;
		var total = 0;
		var perPanel = {};
		rows.forEach( function ( entry ) {
			var hit = searching && matches( entry );
			entry.row.hidden = searching ? ! hit : ( entry.advanced && ! showAdvanced );
			if ( hit ) {
				total++;
				var panel = entry.row.closest( '[data-acp-panel]' );
				if ( panel ) { perPanel[ panel.dataset.acpPanel ] = true; }
			}
		} );
		var active = activeKey();
		panels.forEach( function ( panel ) {
			var key = panel.dataset.acpPanel;
			panel.hidden = searching ? ! perPanel[ key ] : key !== active;
			var title = panel.querySelector( '.acp-settings__panel-title' );
			if ( title ) { title.hidden = ! searching; }
			var reset = panel.querySelector( '.acp-settings__reset' );
			if ( reset ) { reset.hidden = searching; }
		} );
		tabs.forEach( function ( tab ) {
			tab.classList.toggle( 'acp-settings__tab--nomatch', searching && ! perPanel[ tab.dataset.acpTab ] );
		} );
		form.classList.toggle( 'is-searching', searching );
		if ( found ) {
			if ( ! searching ) {
				found.textContent = '';
			} else if ( 0 === total ) {
				found.textContent = bar.dataset.foundNone || '';
			} else if ( 1 === total ) {
				found.textContent = bar.dataset.foundOne || '';
			} else {
				found.textContent = ( bar.dataset.foundMany || '' ).replace( '%d', String( total ) );
			}
		}
	}

	function setQuery( value ) {
		search.value = value;
		terms = value.toLowerCase().split( /\s+/ ).filter( Boolean );
		render();
	}

	function fire( el, type ) {
		if ( typeof Event === 'function' && el.dispatchEvent ) {
			el.dispatchEvent( new Event( type, { bubbles: true } ) );
		}
	}

	function setChecked( el, on ) {
		if ( el.checked === on ) { return; }
		el.checked = on;
		fire( el, 'change' );
	}

	function setValue( el, value ) {
		if ( el.value === value ) { return; }
		el.value = value;
		fire( el, 'input' );
		fire( el, 'change' );
	}

	function resetRow( row ) {
		var inherit = row.querySelector( 'input[name^="acp_inherit"]' );
		if ( inherit ) {
			setChecked( inherit, true );
			return;
		}
		var def = row.dataset.acpDefault;
		Array.prototype.forEach.call( row.querySelectorAll( 'input, select, textarea' ), function ( el ) {
			var name = el.getAttribute( 'name' ) || '';
			if ( 0 === name.indexOf( 'acp_clear' ) ) { return; }
			if ( 'checkbox' === el.type ) {
				// „Automatisch“ bei Farben mit Automatik: an, wenn der Standard leer ist
				setChecked( el, /\[auto\]$/.test( name ) ? '' === def : '1' === def );
			} else if ( /\[color\]$/.test( name ) ) {
				if ( '' !== def ) { setValue( el, def ); }
			} else {
				setValue( el, def );
			}
		} );
	}

	search.addEventListener( 'input', function () { setQuery( search.value ); } );
	search.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && search.value ) {
			event.preventDefault();
			setQuery( '' );
		}
	} );

	if ( advanced ) {
		advanced.addEventListener( 'change', function () {
			showAdvanced = advanced.checked;
			try { window.localStorage.setItem( STORE, showAdvanced ? '1' : '0' ); } catch ( e ) { void e; /* nur Komfort */ }
			render();
		} );
	}

	// Wer einen Reiter wählt, will diesen Abschnitt sehen – die Suche endet (die Reiter-Skripte haben schon umgeschaltet).
	tabs.forEach( function ( tab ) {
		tab.addEventListener( 'click', function () { if ( terms.length ) { setQuery( '' ); } } );
		tab.addEventListener( 'keydown', function ( event ) {
			if ( terms.length && [ 'ArrowLeft', 'ArrowRight', 'Home', 'End', ' ' ].indexOf( event.key ) !== -1 ) { setQuery( '' ); }
		} );
	} );

	resets.forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			if ( ! window.confirm( bar.dataset.resetConfirm || '' ) ) { return; }
			var panel = button.closest( '[data-acp-panel]' );
			if ( ! panel ) { return; }
			Array.prototype.forEach.call( panel.querySelectorAll( 'tr[data-acp-default]' ), resetRow );
			if ( found ) { found.textContent = bar.dataset.resetDone || ''; }
		} );
	} );

	/*
	 * Ein Pflichtfeld, das die Suche oder „Erweitert“ gerade ausblendet, lässt sich nicht anzeigen – der Browser bräche das
	 * Absenden wortlos ab. Also die Ausblendung aufheben (den Reiter öffnet settings-tabs.js).
	 */
	form.addEventListener(
		'invalid',
		function ( event ) {
			var row = event.target.closest ? event.target.closest( 'tr[data-acp-key]' ) : null;
			if ( ! row || ! row.hidden ) { return; }
			if ( terms.length ) { setQuery( '' ); }
			if ( advanced && ! showAdvanced ) {
				showAdvanced = true;
				advanced.checked = true;
			}
			render();
		},
		true
	);

	bar.hidden = false;
	resets.forEach( function ( button ) { button.parentNode.hidden = false; } );
	render();
} )();
