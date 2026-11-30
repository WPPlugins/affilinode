/**
 * affilinode – Reise-Boxen [affilinode_packing] und [affilinode_trip_plan]: Die Auswahl (Klima, Jahreszeit bzw.
 * Reisezeitraum) ist ein GET-Formular, das die Seite mit der Auswahl in der Adresse neu lädt. Dieses Skript schickt es
 * schon beim Ändern einer Auswahl ab und blendet den Knopf „Aktualisieren“ aus. Ohne Skript bleibt der Knopf.
 */
(function (d) {
	'use strict';

	function init(form) {
		if (form.getAttribute('data-acp-ready')) { return; }
		form.setAttribute('data-acp-ready', '1');
		form.classList.add('is-js');
		form.addEventListener('change', function (e) {
			if (e.target && e.target.tagName === 'SELECT') { form.submit(); }
		});
	}

	function run() {
		Array.prototype.forEach.call(d.querySelectorAll('form[data-acp-travel]'), init);
	}

	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', run); } else { run(); }
}(document));
