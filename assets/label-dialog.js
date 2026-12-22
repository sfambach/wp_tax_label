/**
 * The print dialog of LabelButton (D-1068: scripts live in a file, not inline).
 *
 * - «Print» sends the form in the background, closes the dialog and hands the answer to the page's message place as the event
 *   `taxmod:message` ({text, ok}); a page without one (nobody cancels the event) shows the shared `taxmod-toast`.
 * - The preview (D-1207) fetches the dialog's own PDF (one copy) into its frame, on opening and on each change.
 * - A printer whose loaded roll does not allow the chosen label cannot be picked.
 * - The form's one-time mark (D-1434, `_taxmod_once`, put in by the modeller's live.js) is used up by a print sent in the
 *   background; the dialog then clears it, so the next print from the same page carries a fresh one. The preview never sends it.
 *
 * Settings come from `taxmodLabelDialog` (wp_localize_script).
 */
( function () {
	var cfg = window.taxmodLabelDialog || {};

	function toast( t, ok ) {
		document.querySelectorAll( '.taxmod-toast' ).forEach( function ( o ) { o.parentNode.removeChild( o ); } );
		var d = document.createElement( 'div' );
		d.className = 'taxmod-toast ' + ( ok ? 'taxmod-toast-ok' : 'taxmod-toast-bad' );
		d.setAttribute( 'role', 'status' );
		d.textContent = t;
		document.body.appendChild( d );
	}

	function say( t, ok ) {
		var ev = new CustomEvent( 'taxmod:message', { detail: { text: t, ok: ok }, cancelable: true } );
		if ( document.dispatchEvent( ev ) ) {
			toast( t, ok );
		}
	}

	function watch( f, job, n ) {
		if ( n >= 200 ) {
			return;
		}
		setTimeout( function () {
			var d = new FormData();
			d.append( 'action', cfg.statusAction );
			d.append( 'job', job );
			var nn = f.querySelector( 'input[name="' + cfg.nonceField + '"]' );
			if ( nn ) {
				d.append( cfg.nonceField, nn.value );
			}
			fetch( cfg.ajaxUrl, { method: 'POST', body: d, credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } ).then( function ( j ) {
				if ( ! j || ! j.success ) {
					return;
				}
				if ( j.data.done ) {
					say( j.data.message, !! j.data.ok );
					return;
				}
				if ( j.data.waiting && j.data.waiting !== f.dataset.waiting ) {
					f.dataset.waiting = j.data.waiting;
					say( j.data.waiting, false );
				}
				watch( f, job, n + 1 );
			} ).catch( function () {} );
		}, 3000 );
	}

	// Stefan 22.12. «2. Position manuell drucken … geht nur nach Refresh»: the server took the mark with the first print and answered
	// a second print from the same page with the page of the first (no job, no message). Cleared, live.js puts a fresh one in.
	function freshMark( f ) {
		var m = cfg.onceField ? f.querySelector( 'input[name="' + cfg.onceField + '"]' ) : null;
		if ( m ) {
			m.value = '';
		}
	}

	function send( f, b, data, again ) {
		var st = 0;
		fetch( f.getAttribute( 'action' ), { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( r ) { st = r.status; freshMark( f ); return r.json(); } ).then( function ( j ) {
			if ( j && ! j.success && j.data && j.data.nonce && again ) {
				document.querySelectorAll( 'input[name="' + cfg.nonceField + '"]' ).forEach( function ( n ) { n.value = j.data.nonce; } );
				data.set( cfg.nonceField, j.data.nonce );
				send( f, b, data, false );
				return;
			}
			say( ( j && j.data && j.data.message ) || cfg.failed, !! ( j && j.success ) );
			if ( j && j.success ) {
				var sw = f.querySelector( '.taxmod-dialog-switch' );
				if ( sw ) {
					sw.checked = false;
				}
				if ( j.data.job ) {
					watch( f, j.data.job, 0 );
				}
			}
			b.disabled = false;
		} ).catch( function () {
			say( cfg.failed + ( st ? ' (HTTP ' + st + ')' : '' ), false );
			b.disabled = false;
		} );
	}

	// Load time 22.12.: a dialog whose inside is still loading (or failed to) prints nothing — the template is not there yet.
	document.addEventListener( 'submit', function ( e ) {
		var f = e.target, a = f && f.querySelector && f.querySelector( 'input[name=action]' ), w = f && f.querySelector && f.querySelector( '.taxmod-list-lazy' );
		if ( a && a.value === cfg.action && w && w.dataset.state !== 'done' ) {
			e.preventDefault();
			e.stopImmediatePropagation();
		}
	}, true );

	document.addEventListener( 'submit', function ( e ) {
		var f = e.target, b = e.submitter;
		if ( ! f || ! b || b.name !== 'how' || b.value !== 'service' ) {
			return;
		}
		var a = f.querySelector( 'input[name=action]' );
		if ( ! a || a.value !== cfg.action || ! window.fetch || ! window.FormData ) {
			return;
		}
		e.preventDefault();
		var data = new FormData( f );
		data.append( 'how', 'service' );
		data.append( 'taxmod_ajax', '1' );
		b.disabled = true;
		send( f, b, data, true );
	}, true );

	var timers = new WeakMap();

	function show( f ) {
		var box = f && f.querySelector( '[data-taxmod-label-preview]' );
		if ( ! box || ! window.fetch || ! window.FormData ) {
			return;
		}
		var frame = box.querySelector( 'iframe' ), note = box.querySelector( '[data-taxmod-label-preview-note]' ), data = new FormData( f );
		data.set( 'how', 'pdf' );
		data.set( 'copies', '1' );
		data.set( 'preview', '1' );
		if ( cfg.onceField ) {
			data.delete( cfg.onceField );
		}
		note.textContent = cfg.drawing;
		fetch( f.getAttribute( 'action' ), { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( r ) {
			var pdf = ( r.headers.get( 'Content-Type' ) || '' ).indexOf( 'application/pdf' ) === 0;
			return r.ok && pdf ? r.blob() : Promise.reject();
		} ).then( function ( b ) {
			if ( frame.dataset.url ) {
				URL.revokeObjectURL( frame.dataset.url );
			}
			frame.dataset.url = URL.createObjectURL( b );
			frame.src = frame.dataset.url + '#toolbar=0&navpanes=0&view=Fit';
			note.textContent = '';
		} ).catch( function () {
			note.textContent = cfg.noPreview;
		} );
	}

	function later( f ) {
		clearTimeout( timers.get( f ) );
		timers.set( f, setTimeout( function () { show( f ); }, 250 ) );
	}

	function sync( form, pick ) {
		var l = form.querySelector( '[data-taxmod-label-choice]' ), p = form.querySelector( '[data-taxmod-label-printer]' );
		if ( ! l || ! p ) {
			return;
		}
		// The printers in the workplace's order, its default first: [[id, "label label …" or "*"], …].
		var list = [], map = {}, keep = null;
		try {
			list = JSON.parse( p.getAttribute( 'data-taxmod-label-allows' ) || '[]' ) || [];
		} catch ( err ) {
			list = [];
		}
		list.forEach( function ( entry ) { map[ String( entry[ 0 ] ) ] = String( entry[ 1 ] ).split( ' ' ); } );
		Array.prototype.forEach.call( p.options, function ( o ) {
			var a = o.value === '' ? [ '*' ] : ( map[ o.value ] || [] );
			o.disabled = a.indexOf( '*' ) < 0 && a.indexOf( l.value ) < 0;
		} );
		list.forEach( function ( entry ) {
			var o = p.querySelector( 'option[value="' + entry[ 0 ] + '"]' );
			if ( keep === null && o && ! o.disabled ) {
				keep = o;
			}
		} );
		if ( pick || ( p.selectedOptions.length && p.selectedOptions[ 0 ].disabled ) ) {
			p.value = keep ? keep.value : '';
		}
	}

	document.addEventListener( 'change', function ( e ) {
		var t = e.target, f = t && t.form;
		if ( t.matches && t.matches( '[data-taxmod-label-choice]' ) ) {
			sync( f, true );
		}
		if ( ! f || ! f.querySelector( '[data-taxmod-label-preview]' ) ) {
			return;
		}
		if ( t.classList.contains( 'taxmod-dialog-switch' ) ) {
			if ( t.checked ) {
				later( f );
			}
			return;
		}
		if ( t.name !== 'copies' ) {
			later( f );
		}
	} );

	// Load time 22.12.: the inside arrived when the dialog opened — the printers follow the template, the preview is drawn.
	document.addEventListener( 'taxmod:details', function ( e ) {
		var f = e.target && e.target.closest && e.target.closest( 'form' );
		if ( ! f ) {
			return;
		}
		sync( f, false );
		if ( f.querySelector( '[data-taxmod-label-preview]' ) ) {
			later( f );
		}
	} );

	function syncAll() {
		document.querySelectorAll( '[data-taxmod-label-choice]' ).forEach( function ( l ) { sync( l.form, false ); } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', syncAll );
	} else {
		syncAll();
	}
}() );
