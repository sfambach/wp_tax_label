/**
 * D-1507: fits a postage PDF (eBay's DHL label, a Deutsche Post Internetmarke) onto the 62 mm tape of the Brother QL-810W: every page is
 * rendered, cropped to its printed area, turned upright and printed at tape width, with an optional caption in its empty corner. The PDF
 * is read in the browser only and printed only on a click; D-1517: what may leave the browser is the cropped picture, to the print service.
 *
 * Other modules use it through the handle taxmod-label62: taxmodLabel62.run(blob, caption) → Promise<boolean>, or a button with
 * data-taxmod-label62-pick="caption" that asks for the PDF file. D-1511: the same building block chooses and reads the PDF for everyone —
 * taxmodLabel62.runPicture(canvas, caption, {fallback, title}) → Promise<boolean> for a picture drawn elsewhere (D-1595), or
 * taxmodLabel62.pick() → Promise<File|null> and taxmodLabel62.lines(blob) → Promise<list<string>>, the printed text top to bottom.
 * D-1517: where the print service has printers, the module's print dialog asks for the printer (the workplace's default chosen)
 * and shows the cropped label; «Drucken» sends it as a picture to the print service. The PDF itself never leaves the browser here.
 * run() answers false when the dialog is cancelled.
 */
(function () {
	'use strict';

	var TAPE_MM = 62;
	// The QL-810W cannot print the outer 1.5 mm of the tape; 3 mm keep clear of it.
	var PRINT_MM = 58;
	// The Brother driver's paper for endless 62 mm tape is 62 × 100 mm; a longer page is shrunk by the browser to fit
	// it (the first prints came out at half width). So the label fits into one such page.
	var PAGE_MM = 100;
	// The QL-810W leaves about 3 mm unprinted at the start and end of each label.
	var FREE_MM = PAGE_MM - 9;
	var DPI = 300;

	pdfjsLib.GlobalWorkerOptions.workerSrc = taxmodLabel62.worker;

	// Ink only: light grey (frames, cut marks, anti-aliasing) and single specks do not widen the label. Only the
	// first block of ink counts — eBay's PDF carries the postage label on top and notes further down the page.
	// gap: the blank height in pixels that ends the block.
	function crop(canvas, gap, cutMarks) {
		var data = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
		var ink = new Uint8Array(canvas.width * canvas.height);
		var rows = new Uint32Array(canvas.height), across = new Uint32Array(canvas.width);
		var MIN = 3;

		for (var p = 0; p < ink.length; p++) {
			if (data[p * 4] + data[p * 4 + 1] + data[p * 4 + 2] < 384) {
				ink[p] = 1;
			}
		}

		if (cutMarks) {
			dropCutMarks(ink, canvas.width, canvas.height);
		}

		for (var q = 0; q < ink.length; q++) {
			if (ink[q]) {
				across[q % canvas.width]++;
			}
		}

		// Lines through nearly the whole picture are a page frame, not the label.
		for (var y = 0; y < canvas.height; y++) {
			for (var x = 0; x < canvas.width; x++) {
				if (ink[y * canvas.width + x] && across[x] < canvas.height * 0.8) {
					rows[y]++;
				}
			}

			if (rows[y] > canvas.width * 0.8) {
				rows[y] = 0;
			}
		}

		var top = rows.findIndex(function (n) { return n >= MIN; });

		if (top < 0) {
			return null;
		}

		var bottom = top;

		for (var row = top, blank = 0; row < canvas.height && blank < gap; row++) {
			if (rows[row] >= MIN) {
				bottom = row;
				blank = 0;
			} else {
				blank++;
			}
		}

		var columns = new Uint32Array(canvas.width);

		for (var y2 = top; y2 <= bottom; y2++) {
			for (var x2 = 0; x2 < canvas.width; x2++) {
				if (ink[y2 * canvas.width + x2] && across[x2] < canvas.height * 0.8) {
					columns[x2]++;
				}
			}
		}

		var left = columns.findIndex(function (n) { return n >= MIN; });
		var right = canvas.width - 1;
		while (columns[right] < MIN) { right--; }

		var pad = Math.round(gap / 12);
		left = Math.max(0, left - pad);
		top = Math.max(0, top - pad);
		right = Math.min(canvas.width - 1, right + pad);
		bottom = Math.min(canvas.height - 1, bottom + pad);

		var width = right - left + 1, height = bottom - top + 1;
		// Long side along the tape: the short side then fills its width and the label prints large.
		var upright = width > height;
		var out = document.createElement('canvas');
		out.width = upright ? height : width;
		out.height = upright ? width : height;
		var context = out.getContext('2d');

		if (upright) {
			context.translate(out.width, 0);
			context.rotate(Math.PI / 2);
		}

		context.drawImage(canvas, left, top, width, height, 0, 0, width, height);
		context.setTransform(1, 0, 0, 1, 0, 0);
		// Pure black and white: grey edges are dithered by the thermal printer and blur the matrix code.
		var image = context.getImageData(0, 0, out.width, out.height);

		for (var k = 0; k < image.data.length; k += 4) {
			var value = image.data[k] + image.data[k + 1] + image.data[k + 2] < 540 ? 0 : 255;
			image.data[k] = image.data[k + 1] = image.data[k + 2] = value;
			image.data[k + 3] = 255;
		}

		context.putImageData(image, 0, 0);
		out.upright = upright;
		return out;
	}

	async function open(file) {
		return pdfjsLib.getDocument({ data: await file.arrayBuffer(), cMapUrl: taxmodLabel62.cmaps, cMapPacked: true, standardFontDataUrl: taxmodLabel62.fonts }).promise;
	}

	// Text items grouped into lines, page after page, each page top to bottom and each line's words left to right.
	async function lines(file) {
		var pdf = await open(file);
		var all = [];

		for (var number = 1; number <= pdf.numPages; number++) {
			var content = await (await pdf.getPage(number)).getTextContent();
			var rows = [];

			content.items.forEach(function (item) {
				if (!item.str.trim()) {
					return;
				}

				var y = item.transform[5];
				var row = rows.find(function (r) { return Math.abs(r.y - y) < 3; });

				if (!row) {
					row = { y: y, words: [] };
					rows.push(row);
				}

				row.words.push({ x: item.transform[4], text: item.str.trim() });
			});

			rows.sort(function (a, b) { return b.y - a.y; }).forEach(function (row) {
				all.push(row.words.sort(function (a, b) { return a.x - b.x; }).map(function (w) { return w.text; }).join(' ').replace(/\s+/g, ' '));
			});
		}

		return all;
	}

	// The Post shop's Internetmarke carries a small cross at each corner to cut along; counted as ink they keep the label
	// small (Stefan 20.11. «Etwas klein»). Ink is grouped in 1 mm cells; a group no larger than a cross that sits in a
	// corner of all the ink is dropped, and only when all four corners have one. Only for callers that ask (cutMarks).
	function dropCutMarks(ink, width, height) {
		var cell = Math.round(DPI / 25.4), cols = Math.ceil(width / cell), lines = Math.ceil(height / cell);
		var grid = new Uint8Array(cols * lines), group = new Int32Array(cols * lines).fill(-1), boxes = [];

		for (var p = 0; p < ink.length; p++) {
			if (ink[p]) {
				grid[Math.floor(Math.floor(p / width) / cell) * cols + Math.floor((p % width) / cell)] = 1;
			}
		}

		for (var start = 0; start < grid.length; start++) {
			if (!grid[start] || group[start] >= 0) {
				continue;
			}

			var box = { left: cols, top: lines, right: 0, bottom: 0 }, stack = [start];
			group[start] = boxes.length;

			while (stack.length) {
				var at = stack.pop(), x = at % cols, y = Math.floor(at / cols);
				box.left = Math.min(box.left, x); box.right = Math.max(box.right, x);
				box.top = Math.min(box.top, y); box.bottom = Math.max(box.bottom, y);

				for (var dy = -1; dy <= 1; dy++) {
					for (var dx = -1; dx <= 1; dx++) {
						var nx = x + dx, ny = y + dy, next = ny * cols + nx;

						if (nx >= 0 && ny >= 0 && nx < cols && ny < lines && grid[next] && group[next] < 0) {
							group[next] = boxes.length;
							stack.push(next);
						}
					}
				}
			}

			boxes.push(box);
		}

		var all = boxes.reduce(function (sum, b) {
			return { left: Math.min(sum.left, b.left), top: Math.min(sum.top, b.top), right: Math.max(sum.right, b.right), bottom: Math.max(sum.bottom, b.bottom) };
		}, { left: cols, top: lines, right: 0, bottom: 0 });
		var SMALL = 7, NEAR = 3;
		var marks = boxes.map(function (b) {
			var small = b.right - b.left < SMALL && b.bottom - b.top < SMALL;
			var side = b.left - all.left < NEAR || all.right - b.right < NEAR;
			var end = b.top - all.top < NEAR || all.bottom - b.bottom < NEAR;
			return small && side && end;
		});

		// Stefan 30.11. «bis auf die Schnittkanten»: eBay asks for every label, so a lone small corner element (a DHL label's
		// logo) is no cut mark; the stamp has a cross at all four corners.
		if (marks.filter(Boolean).length < 4) {
			return;
		}

		for (var i = 0; i < ink.length; i++) {
			if (ink[i] && marks[group[Math.floor(Math.floor(i / width) / cell) * cols + Math.floor((i % width) / cell)]]) {
				ink[i] = 0;
			}
		}
	}

	async function labels(file, cutMarks) {
		var pdf = await open(file);
		var pages = [];

		for (var number = 1; number <= pdf.numPages; number++) {
			var page = await pdf.getPage(number);
			var viewport = page.getViewport({ scale: DPI / 72 });
			var canvas = document.createElement('canvas');
			canvas.width = Math.ceil(viewport.width);
			canvas.height = Math.ceil(viewport.height);
			var context = canvas.getContext('2d');
			context.fillStyle = '#fff';
			context.fillRect(0, 0, canvas.width, canvas.height);
			// Print intent with form fields drawn in: eBay's postage label keeps stamp and address in annotations.
			await page.render({ canvasContext: context, viewport: viewport, intent: 'print', annotationMode: pdfjsLib.AnnotationMode.ENABLE_STORAGE }).promise;
			var label = crop(canvas, Math.round(DPI / 25.4 * 12), cutMarks);

			if (label) {
				pages.push(label);
			}
		}

		return pages;
	}

	// Order and seller go into the empty bottom right corner of the label itself, so the label keeps the full page.
	function stamp(label, caption) {
		if (!caption || label.stamped) {
			return;
		}

		label.stamped = true;

		var context = label.getContext('2d');
		var size = Math.round(Math.min(label.width, label.height) * 0.035);
		var margin = Math.round(size * 0.6);
		context.save();
		context.fillStyle = '#000';
		context.font = size + 'px sans-serif';
		context.textAlign = 'right';

		if (label.upright) {
			context.translate(margin, label.height - margin);
			context.rotate(Math.PI / 2);
		} else {
			context.translate(label.width - margin, label.height - margin);
		}

		context.fillText(caption, 0, 0);
		context.restore();
	}

	function print(pages, caption) {
		var frame = document.createElement('iframe');
		frame.style.cssText = 'position:fixed;width:0;height:0;border:0';
		document.body.appendChild(frame);
		var doc = frame.contentDocument;
		var body = '';
		pages.forEach(function (label) {
			var width = Math.min(PRINT_MM, FREE_MM * label.width / label.height);
			stamp(label, caption);
			body += '<section><img style="width:' + width.toFixed(1) + 'mm" src="' + label.toDataURL('image/png') + '" alt=""></section>';
		});

		doc.open();
		doc.write('<!doctype html><html><head><meta charset="utf-8"><style>'
			+ '@page{size:' + TAPE_MM + 'mm ' + PAGE_MM + 'mm;margin:0}'
			+ 'body{margin:0;font:7pt/1.2 sans-serif}section{padding:4.5mm 2mm}section+section{break-before:page}'
			+ 'img{display:block;margin:0 auto;image-rendering:pixelated}</style></head><body>' + body + '</body></html>');
		doc.close();

		var images = Array.prototype.slice.call(doc.images);

		// Settled once the print dialog is closed: a page that goes on (Versand records the stamp and reloads) must not
		// leave before, or the frame and its print are gone (Stefan 20.11.: «er druckt nicht»).
		return Promise.all(images.map(function (image) {
			return image.complete ? null : new Promise(function (done) { image.onload = done; });
		})).then(function () {
			return new Promise(function (done) {
				var view = frame.contentWindow;
				view.focus();
				// Chrome holds here until the dialog is closed, so what follows runs after the print.
				view.print();
				done();
			});
		}).then(function () {
			setTimeout(function () { frame.remove(); }, 60000);
		});
	}

	// D-1517: what the print service did. Nacht-Review 12.12., Nr. 15: said in the page's message field through the event
	// `taxmod:message` (D-1203), as the label button does — no box of its own and no browser dialog. A page without the field
	// (nobody cancels the event) shows the shared toast. tone: 'ok', 'bad' or 'info'.
	function say(text, tone) {
		if (!text) {
			return;
		}

		var told = new CustomEvent('taxmod:message', { detail: { text: text, tone: tone || 'info' }, cancelable: true });

		if (document.dispatchEvent(told)) {
			document.querySelectorAll('.taxmod-toast').forEach(function (old) { old.remove(); });
			var box = document.createElement('div');
			box.className = 'taxmod-toast ' + (tone === 'bad' ? 'taxmod-toast-bad' : 'taxmod-toast-ok');
			box.setAttribute('role', 'status');
			box.textContent = text;
			document.body.appendChild(box);
		}
	}

	function post(fields) {
		var body = new FormData();
		Object.keys(fields).forEach(function (name) { body.append(name, fields[name]); });

		return fetch(taxmodLabel62.service.url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (response) {
			return response.json().catch(function () { return { success: false, data: { message: response.statusText } }; });
		});
	}

	// The job is watched until the service says it is done, at most WAIT seconds: a page that goes on afterwards (Versand
	// records the stamp and reloads) then shows nothing more, and a job still waiting prints once the service picks it up.
	// Answers false where the service failed or cancelled it: the browser's dialog then prints.
	var WAIT = 30;

	function watch(job) {
		var service = taxmodLabel62.service;

		return new Promise(function (done) {
			var started = Date.now();

			(function ask() {
				var fields = { action: service.status, job: job };
				fields[service.statusField] = service.statusNonce;
				post(fields).then(function (answer) {
					var data = answer.data || {};

					// The service took the job: only its own «failed» or «cancelled» lets the browser print too. An unanswered
					// status (Stefan 29.11.: «danach geht trotzdem der Druckdialog auf») must not print it a second time.
					if (!answer.success) {
						return done(true);
					}

					if (data.done) {
						say(data.message || '', data.ok ? 'ok' : 'bad');
						return done(!!data.ok);
					}

					if (data.waiting) {
						say(data.waiting, data.tone === 'warn' ? 'warn' : 'info');
					}

					return Date.now() - started > WAIT * 1000 ? done(true) : setTimeout(ask, 2000);
				}).catch(function () { done(true); });
			}());
		});
	}

	// D-1517 (Stefan 20.11. «aufs moderne Drucken umstellen»): each label as a picture to the print service. Answers 'sent', or
	// 'browser' where the service cannot: a refusal, a failed job.
	function toService(pages, caption, printer) {
		var service = taxmodLabel62.service;

		return pages.reduce(function (before, label) {
			return before.then(function (state) {
				if (state !== 'sent') {
					return state;
				}

				say(service.sending, 'info');

				return new Promise(function (done) { label.toBlob(done, 'image/png'); }).then(function (png) {
					// D-1595: a picture drawn elsewhere names its job itself (the insert is no «Porto»); the caption stays what is stamped.
					var fields = { action: service.action, caption: label.jobTitle || caption || '', printer: printer, png: png };
					fields[service.nonceField] = service.nonce;
					return post(fields);
				}).then(function (answer) {
					var data = answer.data || {};

					if (!answer.success) {
						say(data.message || '', 'bad');
						return 'browser';
					}

					say(data.message, 'info');
					return watch(data.job).then(function (printed) { return printed ? 'sent' : 'browser'; });
				}).catch(function (failure) {
					say(failure.message, 'bad');
					return 'browser';
				});
			});
		}, Promise.resolve('sent'));
	}

	// Stefan 20.11. 18:28 «eigentlich müsste ja der Druckdialog kommen … der Drucker … mit der Voransicht»: the label module's
	// print dialog, drawn by the server (LabelButton::postageDialog) — printer, preview, «Drucken». Answers 'sent', 'browser' (no
	// printer, «Ohne Drucker», or the service failed) or 'cancelled'.
	function confirmed(pages, caption) {
		var service = taxmodLabel62.service;
		var fields = { action: service.dialog };
		fields[service.nonceField] = service.nonce;

		// Prüftor Check 59: a picture with a job title (runPicture) names the dialog; the postage label sends none.
		if (pages[0] && pages[0].jobTitle) {
			fields.title = pages[0].jobTitle;
			fields.caption = caption || '';
		}

		return post(fields).then(function (answer) {
			var data = answer.data || {};

			if (!answer.success) {
				say(data.message || '', 'bad');
				return 'browser';
			}

			var holder = document.createElement('div');
			holder.innerHTML = data.html;
			document.body.appendChild(holder);
			var preview = holder.querySelector('[data-taxmod-label62-preview]');

			pages.forEach(function (label) {
				stamp(label, caption);
				var image = document.createElement('img');
				image.src = label.toDataURL('image/png');
				image.alt = '';
				image.style.cssText = 'display:block;max-width:100%;max-height:320px;margin:0 auto 4px;border:1px solid #c3c4c7;background:#fff';
				preview.appendChild(image);
			});

			return new Promise(function (done) {
				var settled = false;
				var finish = function (state) {
					if (!settled) {
						settled = true;
						holder.remove();
						done(state);
					}
				};

				holder.querySelector('.taxmod-dialog-switch').addEventListener('change', function (event) {
					if (!event.target.checked) {
						finish('cancelled');
					}
				});
				holder.querySelector('[data-taxmod-label62-send]').addEventListener('click', function () {
					var printer = holder.querySelector('[name="printer"]').value;

					// «Ohne Drucker (wie bisher)»: the browser's own print, as before the print service.
					if (!printer) {
						finish('browser');
						return;
					}

					holder.remove();
					settled = true;
					toService(pages, caption, printer).then(done);
				});
			});
		}).catch(function (failure) {
			say(failure.message, 'bad');
			return 'browser';
		});
	}

	// options.cutMarks: the PDF has corner crosses to cut along (the Post shop's stamp); they are left out of the label.
	// options.browser: the browser's print dialog even where the print service is set up.
	function run(source, caption, options) {
		return labels(source, !!(options && options.cutMarks)).then(function (pages) {
			if (!pages.length) {
				say(taxmodLabel62.empty, 'bad');
				return false;
			}

			var asked = taxmodLabel62.service && !(options && options.browser) ? confirmed(pages, caption) : Promise.resolve('browser');

			return asked.then(function (state) {
				if (state === 'cancelled') {
					return false;
				}

				return state === 'sent' ? true : print(pages, caption).then(function () { return true; });
			});
		}).catch(function (failure) {
			say(taxmodLabel62.failed + ' ' + failure.message, 'bad');
			return false;
		});
	}

	// D-1595: a picture another module drew (the eBay parcel insert) through the same dialog to the print service. Where the
	// service cannot, options.fallback prints it the module's own way (answers false when it could not), else the browser here.
	function runPicture(canvas, caption, options) {
		var pages = [canvas];
		canvas.jobTitle = options && options.title ? String(options.title) : '';
		var asked = taxmodLabel62.service ? confirmed(pages, caption) : Promise.resolve('browser');

		return asked.then(function (state) {
			if (state === 'cancelled') {
				return false;
			}

			if (state === 'sent') {
				return true;
			}

			if (options && typeof options.fallback === 'function' && options.fallback() !== false) {
				return true;
			}

			return print(pages, caption).then(function () { return true; });
		}).catch(function (failure) {
			say(taxmodLabel62.failed + ' ' + failure.message, 'bad');
			return false;
		});
	}

	// The PDF from the owner's own disk: read here, never sent anywhere. A closed file dialog answers nothing.
	function pick() {
		return new Promise(function (done) {
			var input = document.createElement('input'); // G20: the browser's file picker, no field value, Etiketten
			input.type = 'file';
			input.accept = 'application/pdf,.pdf';
			input.addEventListener('change', function () {
				done(input.files && input.files.length ? input.files[0] : null);
			});
			input.click();
		});
	}

	taxmodLabel62.run = run;
	taxmodLabel62.runPicture = runPicture;
	taxmodLabel62.pick = pick;
	taxmodLabel62.lines = lines;
	// The one way a script around the 62 mm print says something (the Versand's stamp upload, the eBay label).
	taxmodLabel62.say = say;

	document.addEventListener('click', function (event) {
		var button = event.target.closest('[data-taxmod-label62-pick]');

		if (!button) {
			return;
		}

		event.preventDefault();
		// D-1661: a shared button is locked by the modeller's live.js from the click until `taxmod:done`; an older one locks here.
		var done = function () {
			button.disabled = false;
			button.dispatchEvent(new CustomEvent('taxmod:done', { bubbles: true }));
		};

		pick().then(function (file) {
			if (!file) {
				done();
				return;
			}

			button.disabled = true;
			run(file, button.getAttribute('data-taxmod-label62-pick'), { cutMarks: button.hasAttribute('data-taxmod-label62-cut-marks') }).finally(done);
		});
	});
}());
