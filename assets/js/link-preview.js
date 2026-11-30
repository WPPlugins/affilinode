/**
 * affilinode – Mini-Karte an Textlinks (#80, LinkPreview.php): Bild, Titel, Preis mit Stand und Affiliate-Hinweis,
 * wenn der Mauszeiger auf einem Textlink ruht oder er den Tastaturfokus bekommt.
 *
 * Die Daten stehen am Link (data-acp-lp-…) und werden nur als Text eingesetzt. Es gibt eine einzige schwebende Karte
 * am Ende der Seite (position:absolute) – im Text verschiebt sich nichts. Nach WCAG 1.4.13: Die Karte bleibt, solange
 * der Zeiger auf Link oder Karte ist, Escape schließt sie. Touch und Stift lösen nichts aus (ein Tipp öffnet den
 * Link); Geräte ohne Hover ebenfalls nicht.
 *
 * Ereignisse hängen am Dokument (Delegation) – auch nachgeladene Links funktionieren. Die reinen Helfer stehen als
 * window.affilinodeLinkPreview bereit (Selbsttest: node bin/link-preview-test.mjs).
 */
(function (w, d) {
	'use strict';

	var GAP = 8;
	var EDGE = 8;

	/**
	 * Lage der Karte zum Link: darunter, wenn dort Platz ist, sonst darüber; waagerecht am Link ausgerichtet und im
	 * Fenster gehalten. link: {left, top, bottom}, card: {width, height}, view: {width, height}. Werte relativ zum
	 * Fenster (ohne Scrollposition).
	 */
	function place(link, card, view) {
		var below = link.bottom + GAP + card.height <= view.height - EDGE || link.top - GAP - card.height < EDGE;
		var left = Math.max(EDGE, Math.min(link.left, view.width - EDGE - card.width));
		return { left: left, top: below ? link.bottom + GAP : link.top - GAP - card.height, below: below };
	}

	/** Inhalt der Karte aus den data-Attributen (nur Felder mit Inhalt). */
	function content(get) {
		return {
			title: get('data-acp-lp-title'),
			img: /^https:\/\//i.test(get('data-acp-lp-img')) ? get('data-acp-lp-img') : '',
			shop: get('data-acp-lp-shop'),
			price: get('data-acp-lp-price'),
			note: get('data-acp-lp-note'),
			hint: get('data-acp-lp-hint')
		};
	}

	w.affilinodeLinkPreview = { place: place, content: content };

	var cfg = w.affilinodeLinkPreviewConfig || {};
	var noHover = w.matchMedia ? w.matchMedia('(hover: none)') : null;
	var card = null;
	var active = null;
	var showTimer = 0;
	var hideTimer = 0;
	var dismissed = null;

	function linkOf(el) {
		return el && el.closest ? el.closest('a[data-acp-lp]') : null;
	}

	function el(tag, cls, text) {
		var node = d.createElement(tag);
		if (cls) { node.className = cls; }
		if (text) { node.textContent = text; }
		return node;
	}

	function build(link) {
		if (!card) {
			card = el('div', 'acp acp--' + (cfg.scheme || 'light') + ' acp-lp');
			card.id = 'acp-lp-card';
			card.setAttribute('role', 'tooltip');
			card.hidden = true;
			card.addEventListener('pointerenter', function () { w.clearTimeout(hideTimer); });
			card.addEventListener('pointerleave', function () { hideSoon(); });
			d.body.appendChild(card);
		}
		var c = content(function (name) { return link.getAttribute(name) || ''; });
		card.textContent = '';
		var row = el('div', 'acp-lp__row');
		if (c.img) {
			var img = el('img', 'acp-lp__img');
			img.src = c.img;
			img.alt = '';
			img.width = 64;
			img.height = 64;
			img.decoding = 'async';
			row.appendChild(img);
		}
		var body = el('div', 'acp-lp__body');
		body.appendChild(el('div', 'acp-lp__title', c.title));
		var offer = el('div', 'acp-lp__offer');
		if (c.price) {
			offer.appendChild(el('strong', 'acp-lp__price', c.price + (c.hint ? '*' : '')));
			offer.appendChild(d.createTextNode(' '));
		}
		if (c.shop) {
			offer.appendChild(el('span', 'acp-lp__shop', String(cfg.at || '%s').replace('%s', c.shop)));
		}
		body.appendChild(offer);
		row.appendChild(body);
		card.appendChild(row);
		if (c.note) { card.appendChild(el('p', 'acp-lp__note', c.note)); }
		if (c.hint) { card.appendChild(el('p', 'acp-lp__note', (c.price ? '* ' : '') + c.hint)); }
	}

	function position(link) {
		var r = link.getClientRects()[0] || link.getBoundingClientRect();
		var view = { width: d.documentElement.clientWidth, height: w.innerHeight };
		var pos = place({ left: r.left, top: r.top, bottom: r.bottom }, { width: card.offsetWidth, height: card.offsetHeight }, view);
		card.style.left = (pos.left + w.pageXOffset) + 'px';
		card.style.top = (pos.top + w.pageYOffset) + 'px';
		card.classList.toggle('is-above', !pos.below);
	}

	function show(link) {
		if (dismissed === link) { return; }
		w.clearTimeout(hideTimer);
		if (active === link && card && !card.hidden) { return; }
		hide();
		build(link);
		card.hidden = false;
		card.style.visibility = 'hidden';
		position(link);
		card.style.visibility = '';
		// Browser-Tooltip (title) solange ausblenden – sonst erscheinen zwei
		var title = link.getAttribute('title');
		if (title) {
			link.setAttribute('data-acp-lp-tip', title);
			link.removeAttribute('title');
		}
		link.setAttribute('aria-describedby', card.id);
		active = link;
	}

	function hide() {
		w.clearTimeout(showTimer);
		w.clearTimeout(hideTimer);
		if (active) {
			var tip = active.getAttribute('data-acp-lp-tip');
			if (tip) {
				active.setAttribute('title', tip);
				active.removeAttribute('data-acp-lp-tip');
			}
			active.removeAttribute('aria-describedby');
		}
		if (card) { card.hidden = true; }
		active = null;
	}

	function hideSoon() {
		w.clearTimeout(showTimer);
		w.clearTimeout(hideTimer);
		hideTimer = w.setTimeout(hide, 250);
	}

	d.addEventListener('pointerover', function (e) {
		var link = linkOf(e.target);
		if (!link || e.pointerType !== 'mouse' || (noHover && noHover.matches)) { return; }
		w.clearTimeout(hideTimer);
		w.clearTimeout(showTimer);
		showTimer = w.setTimeout(function () { show(link); }, 300);
	});
	d.addEventListener('pointerout', function (e) {
		var link = linkOf(e.target);
		if (!link || link.contains(e.relatedTarget)) { return; }
		if (dismissed === link) { dismissed = null; }
		hideSoon();
	});
	d.addEventListener('focusin', function (e) {
		var link = linkOf(e.target);
		if (!link) { return; }
		// Nur Tastaturfokus – ein Klick mit Maus oder Finger fokussiert auch
		var keyboard;
		try { keyboard = link.matches(':focus-visible'); } catch { keyboard = true; }
		if (keyboard) { show(link); }
	});
	d.addEventListener('focusout', function (e) {
		if (linkOf(e.target) && active === linkOf(e.target)) { hide(); }
	});
	d.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && active) {
			dismissed = active;
			hide();
		}
	});
	d.addEventListener('pointerdown', function (e) {
		if (e.pointerType !== 'mouse' || !(card && card.contains(e.target))) { hide(); }
	}, true);
	w.addEventListener('scroll', function () { if (active) { position(active); } }, { passive: true });
	w.addEventListener('resize', function () { if (active) { hide(); } });
})(window, document);
