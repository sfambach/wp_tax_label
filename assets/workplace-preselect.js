/**
 * D-1613, his words 01.12. 06:54: «wenn ich einen Platz auswähle, der schon eine Funktion hat, dann ist die Funktion vorgewählt
 * pro Zeile … wenn er 2 Funktionen hat … dann soll die erste einfach genommen werden». Comfort only: a row of a workplace whose
 * place is chosen and whose function is still empty gets the place's first function shown; a chosen one is never touched. The
 * server counts an empty function the same way, so nothing depends on this script.
 *
 * Nacht-Review 12.12., Nr. 16: a file of its own instead of a script written into the page; what it needs (the field names, each
 * place's first function) stands in the attribute `data-taxmod-workplace-preselect` (WorkplacesPage::preselect()).
 */
(function () {
	'use strict';

	var holder = document.querySelector('[data-taxmod-workplace-preselect]');
	var d = null;

	try {
		d = holder ? JSON.parse(holder.getAttribute('data-taxmod-workplace-preselect')) : null;
	} catch (failure) {
		d = null;
	}

	if (!d || !d.first) {
		return;
	}

	function fill(t) {
		var n = t.name || '';

		if (n.indexOf(d.prefix) !== 0 || n.slice(-d.place.length) !== d.place || (!t.checked && t.type === 'radio')) {
			return;
		}

		var part = n.slice(d.prefix.length, n.length - d.place.length);
		var f = d.first[t.value];

		if (!f) {
			return;
		}

		var fields = document.getElementsByName(d.prefix + part + d.function);
		var i;

		for (i = 0; i < fields.length; i++) {
			var e = fields[i];

			if (e.tagName === 'SELECT') {
				if (e.value !== '') {
					return;
				}

				e.value = String(f);
				e.dispatchEvent(new Event('change', { bubbles: true }));
				return;
			}

			if (e.type === 'radio' && e.checked && e.value !== '') {
				return;
			}
		}

		for (i = 0; i < fields.length; i++) {
			if (fields[i].type === 'radio' && fields[i].value === String(f)) {
				fields[i].checked = true;
				fields[i].dispatchEvent(new Event('change', { bubbles: true }));
			}
		}
	}

	document.addEventListener('change', function (event) {
		fill(event.target);
	});
}());
