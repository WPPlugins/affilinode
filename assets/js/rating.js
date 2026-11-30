/*
 * affilinode – eigene Testbewertung des Beitrags in der Seitenleiste „Beitrag“ des Block-Editors (Rating.php).
 *
 * Schreibt die Beitrags-Meta _affilinode_rating (JSON) über den Editor-Store; gespeichert wird mit dem Beitrag.
 * Kriterien, Vor- und Nachteile werden als Zeilen bearbeitet; der Server macht beim Speichern Listen daraus
 * (Rating::clean()). Passt die Note nicht zur Skala, zeigt das Feld es sofort an – gespeichert würde sonst nichts.
 */
(function (w) {
	'use strict';
	var wp = w.wp;
	if (!wp || !wp.plugins || !wp.element || !wp.data || !wp.components || !wp.data.useSelect) { return; }
	var el = wp.element.createElement;
	var c = wp.components;
	var cfg = w.affilinodeRating || {};
	var t = cfg.texts || {};
	var META = cfg.meta || '_affilinode_rating';
	var RANGES = cfg.ranges || {};
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!Panel) { return; }

	function parse(raw) {
		if (typeof raw !== 'string' || raw === '') { return {}; }
		try {
			var data = JSON.parse(raw);
			return data && typeof data === 'object' ? data : {};
		} catch {
			return {};
		}
	}
	function asLines(value) {
		if (typeof value === 'string') { return value; }
		return Array.isArray(value) ? value.map(function (v) { return typeof v === 'string' ? v : ''; }).join('\n') : '';
	}
	function criteriaLines(value, scale) {
		if (typeof value === 'string') { return value; }
		if (!Array.isArray(value)) { return ''; }
		return value.map(function (cr) {
			var n = typeof cr.score === 'number' ? cr.score : parseFloat(cr.score);
			var text = isNaN(n) ? '' : (scale === 'grade' ? n.toFixed(1) : String(n));
			return (cr.name || '') + ': ' + text.replace('.', ',');
		}).join('\n');
	}
	function number(raw) {
		var s = String(raw === undefined || raw === null ? '' : raw).trim().replace(',', '.');
		return /^-?\d+(\.\d+)?$/.test(s) ? parseFloat(s) : null;
	}
	function valid(scale, score) {
		var r = RANGES[scale];
		if (!r || score === null) { return false; }
		var steps = score / r[3];
		return score >= r[0] && score <= r[1] && Math.abs(steps - Math.round(steps)) < 1e-6;
	}

	function RatingPanel() {
		var meta = wp.data.useSelect(function (select) { return select('core/editor').getEditedPostAttribute('meta') || {}; }, []);
		var editPost = wp.data.useDispatch('core/editor').editPost;
		if (!Object.prototype.hasOwnProperty.call(meta, META)) { return null; }
		var data = parse(meta[META]);
		var scale = RANGES[data.scale] ? data.scale : 'grade';
		var scoreText = data.score === undefined || data.score === null ? '' : String(data.score).replace('.', ',');
		var score = number(data.score);
		var empty = scoreText === '';
		function set(key, value) {
			var next = {};
			Object.keys(data).forEach(function (k) { next[k] = data[k]; });
			next.scale = scale;
			next[key] = value;
			// Alles leer: Meta leeren (dann gilt wieder die Bewertung aus affilinode)
			var blank = ['score', 'tested', 'summary', 'criteria', 'pros', 'cons', 'badge', 'product'].every(function (k) {
				return next[k] === undefined || next[k] === '' || (Array.isArray(next[k]) && next[k].length === 0);
			});
			var patch = {};
			patch[META] = blank ? '' : JSON.stringify(next);
			editPost({ meta: patch });
		}
		function text(key, label, extra) {
			return el(c.TextControl, Object.assign({
				key: key,
				label: label,
				value: typeof data[key] === 'string' ? data[key] : '',
				onChange: function (v) { set(key, v); },
			}, extra || {}));
		}
		function area(key, label, value, extra) {
			return el(c.TextareaControl, Object.assign({
				key: key,
				label: label,
				value: value,
				rows: 3,
				onChange: function (v) { set(key, v); },
			}, extra || {}));
		}
		return el(Panel, { name: 'affilinode-rating', title: t.title || 'affilinode' }, [
			el('p', { key: 'h', className: 'description' }, t.help || ''),
			el(c.SelectControl, {
				key: 'scale',
				label: t.scale || '',
				value: scale,
				options: (cfg.scales || []).map(function (s) { return { value: s[0], label: s[1] }; }),
				onChange: function (v) { set('scale', v); },
			}),
			el(c.TextControl, {
				key: 'score',
				label: t.score || '',
				value: scoreText,
				inputMode: 'decimal',
				onChange: function (v) { set('score', v); },
			}),
			!empty && !valid(scale, score) ? el(c.Notice, { key: 'n', status: 'warning', isDismissible: false }, t.invalid || '') : null,
			text('tested', t.tested || '', { type: 'date' }),
			area('summary', t.summary || '', typeof data.summary === 'string' ? data.summary : ''),
			area('criteria', t.criteria || '', criteriaLines(data.criteria, scale), { placeholder: t.criteria_placeholder || '' }),
			area('pros', t.pros || '', asLines(data.pros)),
			area('cons', t.cons || '', asLines(data.cons)),
			text('badge', t.badge || '', { placeholder: t.badge_placeholder || '' }),
			text('product', t.product || '', { placeholder: 'asin:B0…', spellCheck: false, autoComplete: 'off' }),
		]);
	}

	wp.plugins.registerPlugin('affilinode-rating', { render: RatingPanel, icon: 'awards' });
})(window);
