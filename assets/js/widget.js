/**
 * Formular des Sidebar-Widgets „affilinode“ (includes/Widget.php): zeigt nur die Felder der gewählten Darstellung.
 *
 * Abschnitte tragen `data-acp-show="product offers"` (Darstellungen mit Leerzeichen); der Anfangszustand kommt
 * schon aus PHP, hier wird nur beim Wechsel der Auswahl umgeschaltet. Lauscht am Dokument, weil WordPress die
 * Formulare im Widget-Bereich, im Block-Widget-Editor und im Customizer nachträglich einsetzt.
 */
(function (d) {
	'use strict';

	d.addEventListener('change', function (event) {
		var select = event.target;
		if (!select || !select.classList || !select.classList.contains('acp-widget-display')) { return; }
		var form = select.closest('.acp-widget-form');
		if (!form) { return; }
		form.querySelectorAll('[data-acp-show]').forEach(function (part) {
			part.hidden = String(part.getAttribute('data-acp-show')).split(' ').indexOf(select.value) < 0;
		});
	});
})(document);
