/**
 * affilinode – Karussell für Listen und Raster (#80, templates/list-carousel.php), ohne Bibliothek.
 *
 * Die Reihe scrollt mit CSS-Scroll-Snap; dieses Skript ergänzt nach dem APG-Muster „Carousel“:
 * - Knöpfe „Vorherige/Nächste Produkte“ blättern um so viele Karten, wie zu sehen sind; am Anfang bzw. Ende
 *   aria-disabled (nicht disabled – der Fokus bleibt auf dem Knopf). Passt alles hinein, bleiben sie verborgen.
 * - Tasten: Pfeil links/rechts (bei rechts-nach-links gespiegelt) springen von Karte zu Karte und setzen den Fokus
 *   auf ihren ersten Link, Pos1/Ende auf die erste bzw. letzte Karte.
 * - Statuszeile für Screenreader („Produkte 4 bis 6 von 8“) nach Knopf oder Taste, nie beim automatischen Wechsel.
 * - Automatischer Wechsel nur mit data-acp-autoplay (Attribut autoplay); bei „Bewegung reduzieren“ startet er nicht
 *   von selbst. Er pausiert, solange der Zeiger im Karussell ist; kommt der Fokus hinein, hält er an, bis jemand den
 *   Knopf „Automatischen Wechsel starten“ drückt. Der Knopf steht als erstes Element vor den Folien.
 *
 * Ereignisse hängen am Dokument (Delegation); nachgeladene Boxen (Ajax/Hybrid) werden nach
 * „affiliate-central:rendered“ eingerichtet. Die reinen Helfer stehen als window.affilinodeCarousel bereit
 * (Selbsttest: node bin/carousel-test.mjs).
 */
(function (w, d) {
	'use strict';

	/** Erste Karte der nächsten bzw. vorigen Seite (dir = 1 | -1), begrenzt auf die Liste. */
	function target(first, last, count, dir) {
		var per = Math.max(1, last - first + 1);
		if (dir > 0) {
			return Math.min(Math.max(0, count - 1), first + per);
		}
		return Math.max(0, first - per);
	}

	/** „Produkte %1$s bis %2$s von %3$s“ mit Zahlen füllen. */
	function format(text, a, b, c) {
		return String(text || '').replace('%1$s', a).replace('%2$s', b).replace('%3$s', c);
	}

	/**
	 * Sichtbare Karten: deren Mitte im sichtbaren Bereich liegt. rects: [{left, width}], box: {left, right}.
	 *
	 * @return {{first: number, last: number}}
	 */
	function range(rects, box) {
		var first = -1;
		var last = -1;
		for (var i = 0; i < rects.length; i++) {
			var mid = rects[i].left + rects[i].width / 2;
			if (mid >= box.left - 1 && mid <= box.right + 1) {
				if (first < 0) { first = i; }
				last = i;
			}
		}
		if (first < 0) {
			// Schmaler als eine Karte: die, deren Anfang am nächsten am Rand liegt
			var best = 0;
			for (var j = 1; j < rects.length; j++) {
				if (Math.abs(rects[j].left - box.left) < Math.abs(rects[best].left - box.left)) { best = j; }
			}
			first = last = best;
		}
		return { first: first, last: last };
	}

	w.affilinodeCarousel = { target: target, format: format, range: range };

	var reduce = w.matchMedia ? w.matchMedia('(prefers-reduced-motion: reduce)') : null;

	function reduced() {
		return !!(reduce && reduce.matches);
	}

	function parts(car) {
		return {
			track: car.querySelector('.acp-carousel__track'),
			slides: car.querySelectorAll('.acp-carousel__slide'),
			controls: car.querySelector('.acp-carousel__controls'),
			prev: car.querySelector('[data-acp-prev]'),
			next: car.querySelector('[data-acp-next]'),
			rotation: car.querySelector('[data-acp-rotation]'),
			status: car.querySelector('[data-acp-status]')
		};
	}

	function rtl(el) {
		return w.getComputedStyle(el).direction === 'rtl';
	}

	function visible(car) {
		var p = parts(car);
		var box = p.track.getBoundingClientRect();
		var rects = Array.prototype.map.call(p.slides, function (s) { return s.getBoundingClientRect(); });
		var r = range(rects, { left: box.left, right: box.right });
		r.count = p.slides.length;
		return r;
	}

	/** Zur Karte index scrollen (an den Anfang der Reihe), optional ihren ersten Link fokussieren. */
	function go(car, index, focus) {
		var p = parts(car);
		if (!p.slides.length) { return; }
		index = Math.max(0, Math.min(p.slides.length - 1, index));
		var slide = p.slides[index];
		var box = p.track.getBoundingClientRect();
		var rect = slide.getBoundingClientRect();
		var delta = rtl(p.track) ? rect.right - box.right : rect.left - box.left;
		var behavior = reduced() ? 'auto' : 'smooth';
		if (typeof p.track.scrollBy === 'function') {
			p.track.scrollBy({ left: delta, behavior: behavior });
		} else {
			p.track.scrollLeft += delta;
		}
		if (focus) {
			var link = slide.querySelector('a[href], button, [tabindex]:not([tabindex="-1"])');
			if (link) { link.focus({ preventScroll: true }); }
		}
	}

	/** Knöpfe am Anfang bzw. Ende als nicht verfügbar markieren; verbergen, wenn alles hineinpasst. */
	function update(car) {
		var p = parts(car);
		if (!p.track || !p.prev || !p.next) { return; }
		var max = p.track.scrollWidth - p.track.clientWidth;
		var pos = Math.abs(p.track.scrollLeft);
		p.controls.hidden = max <= 1;
		p.prev.setAttribute('aria-disabled', pos <= 1 ? 'true' : 'false');
		p.next.setAttribute('aria-disabled', pos >= max - 1 ? 'true' : 'false');
	}

	function announce(car) {
		var p = parts(car);
		if (!p.status || car.acpTimer) { return; }
		// Erst nach dem Scrollen zählen, welche Karten zu sehen sind
		w.setTimeout(function () {
			var v = visible(car);
			p.status.textContent = format(car.getAttribute('data-acp-status-text'), v.first + 1, v.last + 1, v.count);
		}, reduced() ? 50 : 400);
	}

	function page(car, dir) {
		var v = visible(car);
		var p = parts(car);
		var max = p.track.scrollWidth - p.track.clientWidth;
		var pos = Math.abs(p.track.scrollLeft);
		if ((dir < 0 && pos <= 1) || (dir > 0 && pos >= max - 1)) { return false; }
		go(car, target(v.first, v.last, v.count, dir), false);
		return true;
	}

	// ─── Automatischer Wechsel ──────────────────────────────────────────────────

	function seconds(car) {
		return parseInt(car.getAttribute('data-acp-autoplay') || '0', 10) || 0;
	}

	function stopTimer(car) {
		if (car.acpTimer) {
			w.clearInterval(car.acpTimer);
			car.acpTimer = 0;
		}
	}

	function startTimer(car) {
		stopTimer(car);
		if (car.acpStopped || car.acpHover || seconds(car) <= 0) { return; }
		car.acpTimer = w.setInterval(function () {
			var p = parts(car);
			var max = p.track.scrollWidth - p.track.clientWidth;
			if (Math.abs(p.track.scrollLeft) >= max - 1) {
				go(car, 0, false);
			} else {
				page(car, 1);
			}
		}, seconds(car) * 1000);
	}

	function setRotation(car, on) {
		var p = parts(car);
		car.acpStopped = !on;
		if (p.rotation) {
			p.rotation.classList.toggle('is-paused', !on);
			p.rotation.setAttribute('aria-label', p.rotation.getAttribute(on ? 'data-acp-label-stop' : 'data-acp-label-start') || '');
		}
		if (on) { startTimer(car); } else { stopTimer(car); }
	}

	// ─── Einrichten ─────────────────────────────────────────────────────────────

	function init(car) {
		if (car.getAttribute('data-acp-ready')) { return; }
		car.setAttribute('data-acp-ready', '1');
		var p = parts(car);
		if (!p.track) { return; }
		var frame = 0;
		p.track.addEventListener('scroll', function () {
			if (frame) { return; }
			frame = w.requestAnimationFrame(function () {
				frame = 0;
				update(car);
			});
		}, { passive: true });
		if (w.ResizeObserver) {
			new w.ResizeObserver(function () { update(car); }).observe(p.track);
		}
		update(car);
		if (seconds(car) > 0) {
			if (reduced()) {
				// Bewegung reduzieren: kein Wechsel; der Knopf startet ihn auf Wunsch
				setRotation(car, false);
			} else {
				setRotation(car, true);
			}
			car.addEventListener('mouseenter', function () { car.acpHover = true; stopTimer(car); });
			car.addEventListener('mouseleave', function () { car.acpHover = false; startTimer(car); });
		}
	}

	function initAll() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-carousel]'), init);
	}

	function carouselOf(el) {
		return el && el.closest ? el.closest('[data-acp-carousel]') : null;
	}

	d.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-acp-prev], [data-acp-next], [data-acp-rotation]') : null;
		var car = carouselOf(btn);
		if (!car) { return; }
		init(car);
		if (btn.hasAttribute('data-acp-rotation')) {
			setRotation(car, !!car.acpStopped);
			return;
		}
		if (btn.getAttribute('aria-disabled') === 'true') { return; }
		if (page(car, btn.hasAttribute('data-acp-next') ? 1 : -1)) {
			announce(car);
		}
	});

	d.addEventListener('keydown', function (e) {
		var car = carouselOf(e.target);
		if (!car || e.altKey || e.ctrlKey || e.metaKey) { return; }
		var slide = e.target.closest('.acp-carousel__slide');
		if (!slide) { return; }
		var slides = Array.prototype.slice.call(parts(car).slides);
		var index = slides.indexOf(slide);
		var flip = rtl(slide) ? -1 : 1;
		var next = -1;
		if (e.key === 'ArrowRight') { next = index + flip; }
		if (e.key === 'ArrowLeft') { next = index - flip; }
		if (e.key === 'Home') { next = 0; }
		if (e.key === 'End') { next = slides.length - 1; }
		if (next < 0 || next >= slides.length || next === index) { return; }
		e.preventDefault();
		go(car, next, true);
		announce(car);
	});

	// Fokus kommt ins Karussell: Wechsel anhalten; er startet erst wieder über den Knopf (APG)
	d.addEventListener('focusin', function (e) {
		var car = carouselOf(e.target);
		if (!car || seconds(car) <= 0 || car.acpStopped) { return; }
		// Der Knopf selbst nicht: Sein Klick entscheidet (sonst hielte der Fokus an und der Klick startete wieder)
		if (e.target.hasAttribute && e.target.hasAttribute('data-acp-rotation')) { return; }
		init(car);
		setRotation(car, false);
	});

	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', initAll);
	} else {
		initAll();
	}
	d.addEventListener('affiliate-central:rendered', initAll);
})(window, document);
