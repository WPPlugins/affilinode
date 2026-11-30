/**
 * affilinode – Produktberater [affilinode_advisor] (#106): eine Frage nach der anderen mit Fortschritt, Zurück und
 * Neu starten; das Ergebnis lädt ohne Neuladen nach, die Antworten stehen in der Adresse (teilbar). Ohne JavaScript
 * bleibt das GET-Formular mit allen Fragen voll funktionsfähig. Spricht nur mit der öffentlichen Route
 * affilinode/v1/public/advisor; der API-Key bleibt auf dem Server, die Konfiguration ist dort signiert.
 *
 * Adressen der Routen nur aus rest.js (Konfiguration des Servers), nie aus data-acp-advisor im Beitrag; aus dem
 * Attribut kommen nur die signierte Konfiguration, die Instanz, ob gezählt wird, und Texte (config()). Das HTML der
 * Antwort übernimmt das Skript bereinigt aus der eigenen Route (rest.js).
 *
 * Die reinen Helfer stehen als window.affilinodeAdvisor bereit (Selbsttest: node bin/advisor-test.mjs).
 */
(function (w, d) {
	'use strict';

	var P = 'aca_';
	var GO = 'aca_go';
	var R = w.affilinodeRest;

	/** Neutrale Werte aus data-acp-advisor: signierte Konfiguration (b), Instanz (uid), Zählen an/aus, Texte. */
	function config(raw) {
		var cfg = raw && typeof raw === 'object' ? raw : {};
		var t = cfg.texts && typeof cfg.texts === 'object' ? cfg.texts : {};
		var texts = {};
		['step', 'loading', 'error', 'copied', 'share', 'restart'].forEach(function (k) { texts[k] = typeof t[k] === 'string' ? t[k].slice(0, 300) : ''; });
		return {
			block: typeof cfg.block === 'string' && /^[A-Za-z0-9+/=_.-]{1,20000}$/.test(cfg.block) ? cfg.block : '',
			uid: typeof cfg.uid === 'string' && /^acp-advisor-[0-9]{1,6}$/.test(cfg.uid) ? cfg.uid : '',
			events: !!cfg.events,
			texts: texts
		};
	}

	/** Antworten als Paare: nur aca_*, leere Werte fallen weg, Mehrfachauswahl (name[]) zusammengefasst. */
	function pairs(entries) {
		var out = [], multi = {};
		(entries || []).forEach(function (e) {
			var name = String(e[0]), value = typeof e[1] === 'string' ? e[1].trim() : '';
			if (name.indexOf(P) !== 0 || name === GO || value === '') { return; }
			if (name.slice(-2) === '[]') {
				name = name.slice(0, -2);
				if (multi[name]) { multi[name][1] += ',' + value; return; }
				multi[name] = [name, value];
				out.push(multi[name]);
				return;
			}
			// Gleichnamig (Zahl und „egal“): der letzte gilt – wie bei PHP
			out = out.filter(function (p) { return p[0] !== name; });
			out.push([name, value]);
		});
		return out;
	}

	function encode(list) {
		return list.map(function (p) { return encodeURIComponent(p[0]) + '=' + encodeURIComponent(p[1]); }).join('&');
	}

	/** Adresse der Seite mit den Antworten: alte aca_* raus, neue rein, alles andere bleibt. Ohne aca_go (teilbar). */
	function pageUrl(href, list) {
		var hash = '', i = href.indexOf('#');
		if (i >= 0) { hash = href.slice(i); href = href.slice(0, i); }
		var q = href.indexOf('?'), base = q >= 0 ? href.slice(0, q) : href, rest = q >= 0 ? href.slice(q + 1) : '';
		var kept = rest.split('&').filter(function (part) {
			if (!part) { return false; }
			var name = part.split('=')[0];
			try { name = decodeURIComponent(name.replace(/\+/g, ' ')); } catch { /* kaputt kodiert: so lassen */ }
			return name.indexOf(P) !== 0;
		});
		var add = encode(list.filter(function (p) { return p[0] !== GO; }));
		var query = kept.concat(add ? [add] : []).join('&');
		return base + (query ? '?' + query : '') + hash;
	}

	/** Adresse der REST-Route: signierte Konfiguration, Instanz, Antworten und aca_go (echter Durchlauf). */
	function restUrl(cfg, list, go) {
		var head = [['b', cfg.block || ''], ['uid', cfg.uid || '']];
		var tail = go ? [[GO, '1']] : [];
		return cfg.rest + (cfg.rest.indexOf('?') >= 0 ? '&' : '?') + encode(head.concat(list, tail));
	}

	/** Fortschritt in Prozent für Frage `index` (0-basiert) von `count`. */
	function progress(index, count) {
		return count > 0 ? Math.round(((index + 1) / count) * 100) : 0;
	}

	function format(template, a, b) {
		return String(template || '').replace('%1$d', a).replace('%2$d', b).replace('%d', a);
	}

	/** Antworten je Frage als Listen: { q1: ['a2'], q2: ['a1', 'a3'], q3: ['250'] } aus pairs(). */
	function answerMap(list) {
		var out = {};
		list.forEach(function (p) { out[p[0].slice(P.length)] = String(p[1]).split(','); });
		return out;
	}

	/**
	 * Welche Fragen werden gestellt? `conds` = je Frage null oder { q, a:[…] } (bedingte Frage, Entscheidungsbaum),
	 * `ids` = Fragen-Kennungen; Rückgabe: Indizes der gestellten Fragen in Reihenfolge. Dieselbe Regel wie
	 * advisorQuestionVisible (@ac/shared) und Advisor::visible() (PHP): nur Antworten gestellter Fragen zählen.
	 */
	function visible(conds, ids, answers) {
		var shown = {}, out = [];
		conds.forEach(function (cond, i) {
			if (cond) {
				var have = shown[cond.q] || [];
				if (!have.some(function (v) { return cond.a.indexOf(v) >= 0; })) { return; }
			}
			out.push(i);
			if (answers[ids[i]]) { shown[ids[i]] = answers[ids[i]]; }
		});
		return out;
	}

	/** Ereignisse für die Abbruchauswertung als Text (text/plain, wie PHP Advisor::events() sie liest). */
	function eventsBody(events) { return JSON.stringify({ events: events }); }

	w.affilinodeAdvisor = { pairs: pairs, pageUrl: pageUrl, restUrl: restUrl, progress: progress, format: format, answerMap: answerMap, visible: visible, eventsBody: eventsBody, config: config };

	function init(root) {
		var raw;
		try { raw = JSON.parse(root.getAttribute('data-acp-advisor') || '{}'); } catch { return; }
		var cfg = config(raw);
		// Adressen nur vom Server (rest.js) – ohne gültige Konfiguration bleibt das GET-Formular
		cfg.rest = R ? R.url('/public/advisor') : '';
		cfg.events = cfg.events && R ? R.url('/public/advisor-events') : '';
		if (!cfg.rest || !cfg.block || root.getAttribute('data-acp-ready')) { return; }
		var form = root.querySelector('.acp-advisor__form');
		var steps = Array.prototype.slice.call(root.querySelectorAll('[data-acp-step]'));
		if (!form || steps.length === 0) { return; }
		root.setAttribute('data-acp-ready', '1');
		root.classList.add('is-js');
		var t = cfg.texts || {};
		var bar = root.querySelector('[data-acp-progress]');
		var label = root.querySelector('[data-acp-step-label]');
		var meter = root.querySelector('.acp-advisor__bar');
		var back = root.querySelector('[data-acp-back]');
		var next = root.querySelector('[data-acp-next]');
		var submit = root.querySelector('.acp-advisor__submit');
		var current = 0, seq = 0, ctl = null, trail = [], seen = {}, pending = [];
		if (bar) { bar.hidden = false; }

		// Bedingte Fragen (Entscheidungsbaum): je Schritt null oder { q, a:[…] }
		var ids = steps.map(function (step) { return step.getAttribute('data-acp-q') || ''; });
		var conds = steps.map(function (step) {
			try { var c = JSON.parse(step.getAttribute('data-acp-show-if') || 'null'); return c && c.q && c.a ? c : null; } catch { return null; }
		});

		function part(name, scope) { return (scope || root).querySelector('[data-acp-part="' + name + '"]'); }
		function announce(text) { var s = part('status'); if (s) { s.textContent = text || ''; } }

		function list() {
			var out = [];
			new FormData(form).forEach(function (value, name) { out.push([name, value]); });
			return pairs(out);
		}
		function order() { return visible(conds, ids, answerMap(list())); }

		// Abbruchauswertung: Frage gezeigt (reach), beantwortet (next), Klick auf ein Ergebnis (click) – anonym,
		// gesammelt, je Frage und Durchlauf nur einmal; geteilte Adressen zählen nicht
		function track(type, question) {
			var key = type + ':' + (question || '');
			if (type !== 'click' && seen[key]) { return; }
			seen[key] = true;
			pending.push(question ? { type: type, question: question } : { type: type });
		}
		function flush() {
			if (!pending.length || !cfg.events) { pending = []; return; }
			var url = cfg.events + (cfg.events.indexOf('?') >= 0 ? '&' : '?') + encode([['b', cfg.block || ''], ['uid', cfg.uid || '']]);
			var body = eventsBody(pending.slice(0, 30));
			pending = [];
			try {
				if (w.navigator.sendBeacon && w.navigator.sendBeacon(url, new Blob([body], { type: 'text/plain' }))) { return; }
				w.fetch(url, { method: 'POST', body: body, headers: { 'Content-Type': 'text/plain' }, keepalive: true, credentials: 'omit' });
			} catch { /* Zählen darf nie stören. */ }
		}
		w.addEventListener('pagehide', flush);
		d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'hidden') { flush(); } });

		/** Frage `index` zeigen (Index in steps); Fortschritt und Knöpfe nach den gestellten Fragen. */
		function show(index, focus) {
			current = Math.max(0, Math.min(steps.length - 1, index));
			steps.forEach(function (step, i) { step.classList.toggle('is-current', i === current); });
			refresh();
			if (focus) {
				var legend = steps[current].querySelector('.acp-advisor__legend');
				if (legend) { legend.focus(); }
			}
		}

		/** Zähler, Fortschrittsbalken und Knöpfe neu berechnen (auch, wenn eine Antwort Folgefragen ein- oder ausblendet). */
		function refresh() {
			var seq2 = order(), pos = Math.max(0, seq2.indexOf(current)), count = seq2.length || 1;
			var last = pos >= count - 1;
			if (back) { back.hidden = trail.length === 0; }
			if (next) { next.hidden = last; }
			if (submit) { submit.hidden = !last; }
			var text = format(t.step, pos + 1, count);
			if (label) { label.textContent = text; }
			var num = steps[current].querySelector('.acp-advisor__num');
			if (num) { num.textContent = String(pos + 1); }
			if (meter) {
				meter.setAttribute('aria-valuemax', String(count));
				meter.setAttribute('aria-valuenow', String(pos + 1));
				meter.setAttribute('aria-valuetext', text);
				meter.style.setProperty('--acp-progress', progress(pos, count) + '%');
				var fill = meter.querySelector('.acp-advisor__fill');
				if (fill) { fill.style.width = progress(pos, count) + '%'; }
			}
			track('reach', ids[current]);
		}

		/** Weiter zur nächsten gestellten Frage; false auf der letzten. */
		function forward() {
			var seq2 = order(), at = seq2.indexOf(current);
			if (at < 0 || at >= seq2.length - 1) { return false; }
			track('next', ids[current]);
			trail.push(current);
			show(seq2[at + 1], true);
			flush();
			return true;
		}

		function swap(html) {
			// Bereinigt geparst (rest.js): ohne Skripte, Rahmen, Ereignis-Attribute und Skript-Adressen
			var doc = R.parse(html);
			var fresh = doc.querySelector('[data-acp-advisor]');
			if (!fresh) { return; }
			var old = part('results'), nextResults = part('results', fresh);
			if (old && nextResults) { old.replaceWith(d.importNode(nextResults, true)); }
			var status = part('status', fresh);
			announce(status ? status.textContent : '');
			d.dispatchEvent(new CustomEvent('affiliate-central:rendered'));
		}

		/** Teilbarer Link unter dem Ergebnis, wenn der Server keinen mitgeliefert hat (Nachladen ohne Seitenadresse). */
		function ensureShare(answers) {
			var results = part('results');
			if (!results || results.querySelector('[data-acp-share]') || !t.share || answers.length === 0) { return; }
			var p = d.createElement('p'), a = d.createElement('a');
			p.className = 'acp-advisor__share';
			a.href = pageUrl(w.location.href, answers);
			a.setAttribute('data-acp-share', '');
			a.rel = 'nofollow';
			a.textContent = t.share;
			p.appendChild(a);
			results.appendChild(p);
		}

		function run() {
			var answers = list();
			// Nur Antworten gestellter Fragen schicken (der Server wertet bedingte Fragen ohnehin nur dann aus)
			var shownIds = order().map(function (i) { return ids[i]; });
			answers = answers.filter(function (p) { return shownIds.indexOf(p[0].slice(P.length)) >= 0; });
			track('next', ids[current]);
			flush();
			var my = ++seq;
			try { w.history.replaceState(w.history.state, '', pageUrl(w.location.href, answers)); } catch { /* z. B. file:// */ }
			if (ctl) { ctl.abort(); }
			ctl = w.AbortController ? new AbortController() : null;
			var results = part('results');
			if (results) { results.setAttribute('aria-busy', 'true'); }
			announce(t.loading);
			if (submit) { submit.disabled = true; }
			fetch(restUrl(cfg, answers, true), { credentials: 'omit', signal: ctl ? ctl.signal : undefined })
				.then(function (r) {
					if (!R.fromSite(r)) { throw new Error(''); }
					return r.json().then(function (j) { if (!r.ok) { throw new Error(j && j.message ? j.message : 'HTTP ' + r.status); } return j; });
				})
				.then(function (j) {
					if (my !== seq) { return; }
					swap(j && typeof j.html === 'string' ? j.html : '');
					ensureShare(answers);
					var fresh = part('results');
					if (fresh) {
						fresh.hidden = false;
						if (fresh.scrollIntoView) { fresh.scrollIntoView({ block: 'start', behavior: window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' }); }
						fresh.focus({ preventScroll: true });
					}
				})
				.catch(function (e) {
					if (my !== seq || (e && e.name === 'AbortError')) { return; }
					announce(t.error);
				})
				.then(function () {
					if (submit) { submit.disabled = false; }
					var r = part('results');
					if (my === seq && r) { r.removeAttribute('aria-busy'); }
				});
		}

		function restart() {
			Array.prototype.forEach.call(form.elements, function (el) {
				if (!el.name || el.name.indexOf(P) !== 0) { return; }
				if (el.type === 'checkbox' || el.type === 'radio') { el.checked = false; }
				else if (el.defaultValue !== undefined) { el.value = el.getAttribute('value') || ''; }
				el.disabled = false;
			});
			root.querySelectorAll('[data-acp-slider]').forEach(function (slider) { slider.disabled = false; });
			var results = part('results');
			if (results) { results.hidden = true; results.textContent = ''; }
			try { w.history.replaceState(w.history.state, '', pageUrl(w.location.href, [])); } catch { /* ohne Adresse weiter */ }
			trail = [];
			seen = {};
			show(0, true);
			announce(format(t.restart, order().length));
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			// Enter in einer früheren Frage: weiter statt abschicken
			if (!(e.submitter && e.submitter === submit) && forward()) { return; }
			run();
		});
		if (next) { next.addEventListener('click', forward); }
		if (back) { back.addEventListener('click', function () { if (trail.length) { show(trail.pop(), true); } }); }
		// Eine Antwort kann Folgefragen ein- oder ausblenden: Zähler und Knöpfe nachziehen
		form.addEventListener('change', refresh);
		root.addEventListener('click', function (e) {
			if (e.target.closest('[data-acp-restart]')) { e.preventDefault(); restart(); return; }
			// Klick auf ein Ergebnis (Produkt oder Angebot) zählt für die Abbruchauswertung
			if (e.target.closest('[data-acp-part="results"] a') && !e.target.closest('[data-acp-share]')) { track('click'); flush(); return; }
			var share = e.target.closest('[data-acp-share]');
			if (share && w.navigator.clipboard) {
				e.preventDefault();
				w.navigator.clipboard.writeText(share.href).then(function () { announce(t.copied); }, function () { w.location.href = share.href; });
			}
		});

		// Schieberegler und Zahlenfeld gleichziehen; „egal“ schaltet beide ab
		root.querySelectorAll('[data-acp-slider]').forEach(function (slider) {
			var input = d.getElementById(slider.getAttribute('data-acp-slider'));
			if (!input) { return; }
			slider.addEventListener('input', function () { input.value = slider.value; });
			input.addEventListener('input', function () { if (input.value !== '') { slider.value = input.value; } });
		});
		root.addEventListener('change', function (e) {
			var box = e.target;
			if (!box.name || box.name.indexOf(P) !== 0) { return; }
			var group = Array.prototype.filter.call(form.elements, function (el) { return el.name === box.name; });
			if (box.hasAttribute('data-acp-any')) {
				group.forEach(function (el) {
					if (el === box) { return; }
					if (el.type === 'checkbox') { if (box.checked) { el.checked = false; } }
					else { el.disabled = box.checked; }
				});
				var range = box.closest('.acp-advisor__range');
				var slider = range ? range.querySelector('[data-acp-slider]') : null;
				if (slider) { slider.disabled = box.checked; }
			} else if (box.type === 'checkbox' && box.checked) {
				group.forEach(function (el) { if (el.hasAttribute('data-acp-any')) { el.checked = false; } });
			}
		});

		// Geteilte Adresse mit Ergebnis: letzte Frage zeigen, Ergebnis bleibt sichtbar
		var shown = part('results');
		var has = shown && !shown.hidden;
		var gestellt = order();
		if (has) { trail = gestellt.slice(0, -1); }
		show(has ? gestellt[gestellt.length - 1] : 0, false);
		if (has) {
			// Geteilte Adresse bzw. Ergebnis ohne JavaScript: kein Teil des Ablaufs, nichts zählen
			pending = [];
			seen = {};
		}
	}

	function start() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-advisor]'), init);
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', start); } else { start(); }
})(window, document);
