/**
 * Vorlagen-Editor (#79): Code-Editor von WordPress (CodeMirror) für die Vorlage, Platzhalter per Klick einfügen,
 * Live-Vorschau mit Demo-Daten und Fehlerliste über POST affilinode/v1/template-preview (speichert nichts), Rückfrage
 * vor dem Löschen. Texte kommen übersetzt aus PHP (window.affilinodeTemplateEditor).
 *
 * Ohne Skript bleiben Textfelder, Speichern und die Vorschau des gespeicherten Stands.
 */
(function () {
	'use strict';

	var cfg = window.affilinodeTemplateEditor || {};

	// Löschen nur nach Rückfrage
	document.querySelectorAll( 'form[data-acp-confirm]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( ! window.confirm( cfg.confirm || '' ) ) {
				event.preventDefault();
			}
		} );
	} );

	var form = document.getElementById( 'acp-tpl-form' );
	if ( ! form ) {
		return;
	}
	var source = document.getElementById( 'acp-tpl-source' );
	var type = document.getElementById( 'acp-tpl-type' );
	var frame = document.getElementById( 'acp-tpl-frame' );
	var errors = document.getElementById( 'acp-tpl-errors' );
	var editors = { source: null };
	var timer = null;
	var seq = 0;

	function editor( textarea, settings ) {
		if ( ! textarea || ! settings || ! window.wp || ! window.wp.codeEditor ) {
			return null;
		}
		var instance = window.wp.codeEditor.initialize( textarea, settings );
		var cm = instance && instance.codemirror;
		if ( cm ) {
			cm.on( 'change', function () {
				cm.save();
				schedule();
			} );
			if ( textarea.readOnly ) {
				cm.setOption( 'readOnly', true );
			}
		}
		return cm || null;
	}

	editors.source = editor( source, cfg.html );

	function value( textarea, cm ) {
		return cm ? cm.getValue() : textarea ? textarea.value : '';
	}

	// Platzhalter an der Schreibmarke einfügen (zuletzt benutztes Feld, sonst die Vorlage)
	document.querySelectorAll( '[data-acp-insert]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var text = button.getAttribute( 'data-acp-insert' ) || '';
			var target = source;
			var cm = editors.source;
			if ( cm ) {
				cm.replaceSelection( text );
				cm.focus();
				return;
			}
			var start = target.selectionStart || 0;
			var end = target.selectionEnd || 0;
			target.value = target.value.slice( 0, start ) + text + target.value.slice( end );
			target.selectionStart = target.selectionEnd = start + text.length;
			target.focus();
			schedule();
		} );
	} );
	[ source ].forEach( function ( textarea ) {
		if ( textarea ) {
			textarea.addEventListener( 'input', schedule );
		}
	} );
	if ( type ) {
		type.addEventListener( 'change', schedule );
	}

	function showErrors( list ) {
		if ( ! errors ) {
			return;
		}
		errors.textContent = '';
		if ( ! list || ! list.length ) {
			var ok = document.createElement( 'p' );
			ok.className = 'acp-tpl-ok';
			ok.textContent = cfg.valid || '';
			errors.appendChild( ok );
			return;
		}
		var ul = document.createElement( 'ul' );
		ul.className = 'acp-tpl-bad';
		list.forEach( function ( error ) {
			var li = document.createElement( 'li' );
			var strong = document.createElement( 'strong' );
			strong.textContent = String( cfg.line || '%d' ).replace( '%d', String( error.line ) ) + ': ';
			li.appendChild( strong );
			li.appendChild( document.createTextNode( String( error.message ) ) );
			ul.appendChild( li );
		} );
		errors.appendChild( ul );
	}

	function update() {
		if ( ! cfg.url || ! window.fetch ) {
			return;
		}
		var mine = ++seq;
		var slug = form.querySelector( '[name="slug"]' );
		fetch( cfg.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( {
				source: value( source, editors.source ),
				type: type ? type.value : 'box',
				slug: slug ? slug.value : '',
			} ),
		} )
			.then( function ( res ) {
				return res.ok ? res.json() : null;
			} )
			.then( function ( data ) {
				if ( ! data || mine !== seq ) {
					return;
				}
				showErrors( data.errors );
				var doc = frame && frame.contentDocument;
				if ( doc && doc.body && typeof data.html === 'string' ) {
					// Der iframe ist sandboxed ohne Skripte; das HTML kommt bereinigt vom Server
					doc.body.innerHTML = data.html;
				}
			} )
			.catch( function () {} );
	}

	function schedule() {
		clearTimeout( timer );
		timer = setTimeout( update, 400 );
	}
})();
