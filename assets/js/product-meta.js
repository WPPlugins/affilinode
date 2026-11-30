/**
 * Produktseite: Produkt suchen und die Kennung übernehmen.
 *
 * Spricht nur mit den WordPress-Routen (affilinode/v1/search) – der API-Schlüssel bleibt
 * serverseitig. Ohne Build-Schritt, ohne Abhängigkeit zum Editor.
 */
(function (w, d) {
	'use strict';

	var cfg = w.affilinodeProductMeta;
	if (!cfg) { return; }

	var __ = w.wp.i18n.__;

	d.addEventListener('DOMContentLoaded', function () {
		var box = d.querySelector('.acp-productmeta');
		var field = d.getElementById('acp-product-id');
		var search = d.getElementById('acp-product-search');
		var hits = d.getElementById('acp-product-hits');
		if (!box || !field || !search || !hits) { return; }

		var timer = null;
		var nonce = box.getAttribute('data-nonce') || '';

		function show(message) {
			hits.innerHTML = '';
			var li = d.createElement('li');
			li.className = 'acp-productmeta__hint';
			li.textContent = message;
			hits.appendChild(li);
		}

		function pick(hit) {
			field.value = hit.id;
			field.dispatchEvent(new Event('change', { bubbles: true }));
			hits.innerHTML = '';
			search.value = '';
			var title = d.getElementById('title');
			// Leeren Titel mit dem Produktnamen vorbelegen – der Autor kann ihn jederzeit ändern.
			if (title && !title.value) {
				title.value = hit.title;
				title.dispatchEvent(new Event('change', { bubbles: true }));
			}
		}

		function render(list) {
			hits.innerHTML = '';
			if (!list.length) { show(__('No results', 'affilinode')); return; }
			list.forEach(function (hit) {
				var li = d.createElement('li');
				var button = d.createElement('button');
				button.type = 'button';
				button.className = 'acp-productmeta__hit';
				button.addEventListener('click', function () { pick(hit); });
				var name = d.createElement('span');
				name.className = 'acp-productmeta__title';
				name.textContent = hit.title;
				var meta = d.createElement('span');
				meta.className = 'acp-productmeta__meta';
				meta.textContent = [hit.brand, hit.bestPrice && hit.bestPrice.formatted].filter(Boolean).join(' · ');
				button.appendChild(name);
				button.appendChild(meta);
				li.appendChild(button);
				hits.appendChild(li);
			});
		}

		search.addEventListener('input', function () {
			var term = search.value.trim();
			w.clearTimeout(timer);
			if (term.length < 2) { hits.innerHTML = ''; return; }
			timer = w.setTimeout(function () {
				show(__('Searching …', 'affilinode'));
				w.fetch(cfg.rest + 'search?limit=10&q=' + encodeURIComponent(term), {
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': nonce },
				})
					.then(function (response) {
						if (!response.ok) { throw new Error(String(response.status)); }
						return response.json();
					})
					.then(function (data) { render((data && data.hits) || []); })
					.catch(function () { show(__('Search failed', 'affilinode')); });
			}, 300);
		});
	});
}(window, document));
