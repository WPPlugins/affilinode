/**
 * Dialog „Alle Preise vergleichen“ der Produktbox: der Knopf öffnet das folgende <dialog>.
 * Ein Ereignis für die ganze Seite, damit auch nachträglich eingefügte Boxen (Builder, Vorschau) funktionieren.
 */
( function () {
	'use strict';
	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		var button = target && target.closest ? target.closest( '.acp-popup-open' ) : null;
		var dialog = button ? button.nextElementSibling : null;
		if ( dialog && typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		}
	} );
}() );
