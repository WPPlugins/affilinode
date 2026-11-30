/* affilinode – „Nur Unterschiede anzeigen“ für [affilinode_compare]. Ohne JS bleiben alle Zeilen sichtbar. */
(function () {
	'use strict';
	function init() {
		document.querySelectorAll('[data-acp-compare]').forEach(function (box) {
			var toggle = box.querySelector('[data-acp-diff]');
			if (!toggle || toggle.dataset.acpReady) {
				return;
			}
			toggle.dataset.acpReady = '1';
			toggle.hidden = false;
			toggle.addEventListener('click', function () {
				var on = toggle.getAttribute('aria-pressed') !== 'true';
				toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
				box.classList.toggle('is-diff', on);
			});
		});
	}
	// Auch nach dem Nachladen per Ajax/Hybrid initialisieren.
	document.addEventListener('affiliate-central:rendered', init);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
