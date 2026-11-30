/*
 * affilinode – Vorschau auf der Seite „Automatische Verlinkung“ (AutolinkPage.php).
 *
 * Schickt den Beispieltext an admin-ajax.php (affilinode_autolink_preview) und zeigt das Ergebnis mit den markierten
 * Treffern; das Ziel steht im title jeder Markierung. Das HTML kommt durch wp_kses_post vom Server.
 */
(function (w, d) {
	'use strict';
	var cfg = w.affilinodeAutolinkAdmin || {};
	var t = cfg.texts || {};
	var run = d.getElementById('acp-autolink-preview-run');
	var input = d.getElementById('acp-autolink-sample');
	var out = d.getElementById('acp-autolink-preview');
	var status = d.getElementById('acp-autolink-preview-status');
	if (!run || !input || !out || !cfg.ajax) { return; }

	run.addEventListener('click', function () {
		var body = new w.FormData();
		body.append('action', 'affilinode_autolink_preview');
		body.append('nonce', cfg.nonce || '');
		body.append('text', input.value);
		run.disabled = true;
		status.textContent = t.busy || '';
		w.fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (res) { return res.json(); })
			.then(function (json) {
				if (!json || !json.success) { throw new Error('preview'); }
				out.innerHTML = json.data.html;
				out.hidden = false;
				var found = out.querySelectorAll('mark').length;
				status.textContent = found ? (t.count || '%d').replace('%d', String(json.data.links)) : (t.none || '');
			})
			.catch(function () { status.textContent = t.error || ''; })
			.then(function () { run.disabled = false; });
	});
})(window, document);
