/**
 * The print dialog of LabelButton (D-1068: scripts live in a file, not inline).
 *
 * - «Print» sends the form in the background, closes the dialog and hands the answer to the page's message place as the event
 *   `taxmod:message` ({text, ok}); a page without one (nobody cancels the event) shows the shared `taxmod-toast`.
 * - The preview (D-1207) fetches the dialog's own PDF (one copy) into its frame, on opening and on each change; already when the
 *   pointer rests on the printer button, and once per set of choices (a dialog opened again shows the PDF it has).
 * - A printer whose loaded roll does not allow the chosen label cannot be picked.
 * - The form's one-time mark (D-1434, `_taxmod_once`, put in by the modeller's live.js) is used up by a print sent in the
 *   background; the dialog then clears it, so the next print from the same page carries a fresh one. The preview never sends it.
 *
 * Settings come from `taxmodLabelDialog` (wp_localize_script).
 */
( function () {
	var cfg = window.taxmodLabelDialog || {};

	// ok: true (success), false (refusal) or a tone «info» / «warn» for a step on the way.
	function toast( t, ok ) {
		document.querySelectorAll( '.taxmod-toast' ).forEach( function ( o ) { o.parentNode.removeChild( o ); } );
		var d = document.createElement( 'div' );
		d.className = 'taxmod-toast ' + ( typeof ok === 'string' ? 'taxmod-toast-' + ok : ( ok ? 'taxmod-toast-ok' : 'taxmod-toast-bad' ) );
		d.setAttribute( 'role', 'status' );
		d.textContent = t;
		document.body.appendChild( d );
	}

	function say( t, ok ) {
		var detail = typeof ok === 'string' ? { text: t, tone: ok } : { text: t, ok: ok };
		var ev = new CustomEvent( 'taxmod:message', { detail: detail, cancelable: true } );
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
					// Stefan 02.01.2027: «Connected to printer.» is information, not an error.
					say( j.data.waiting, j.data.tone === 'warn' ? 'warn' : 'info' );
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

	var timers = new WeakMap(), drawn = new WeakMap();

	// Stefan 30.12. «Druck braucht relativ lang, bis das Vorschaufenster angezeigt wird»: the same dialog with the same choices is
	// drawn once — a second opening shows the PDF it already has — and an answer still on its way is waited for, not asked again.
	function keyOf( data ) {
		var parts = [];
		data.forEach( function ( v, k ) {
			if ( typeof v === 'string' ) {
				parts.push( k + '=' + v );
			}
		} );
		return parts.join( '&' );
	}

	// Stefan 30.12.: a dialog whose inside came when it opened brings its preview (LabelButton::withPreview) and the fields it was
	// drawn from; it stands for this form only while the form still holds exactly those, else the preview is asked as before.
	var outside = [ 'action', 'code', 'title', 'subtitle', 'copies', '_wp_http_referer', cfg.nonceField, cfg.onceField ];

	function adopt( f, box, data, key ) {
		var pdf = box.getAttribute( 'data-taxmod-label-preview-pdf' ), of = box.getAttribute( 'data-taxmod-label-preview-of' );
		box.removeAttribute( 'data-taxmod-label-preview-pdf' );
		box.removeAttribute( 'data-taxmod-label-preview-of' );
		if ( ! pdf || ! of || ! window.atob ) {
			return null;
		}
		var want = [], have = [];
		try {
			JSON.parse( of ).forEach( function ( p ) { want.push( p[ 0 ] + '=' + p[ 1 ] ); } );
		} catch ( err ) {
			return null;
		}
		data.forEach( function ( v, k ) {
			if ( typeof v === 'string' && outside.indexOf( k ) < 0 && [ 'how', 'preview' ].indexOf( k ) < 0 ) {
				have.push( k + '=' + v );
			}
		} );
		if ( want.sort().join( '&' ) !== have.sort().join( '&' ) ) {
			return null;
		}
		var bin = window.atob( pdf ), bytes = new Uint8Array( bin.length );
		for ( var i = 0; i < bin.length; i++ ) {
			bytes[ i ] = bin.charCodeAt( i );
		}
		var url = Promise.resolve( URL.createObjectURL( new Blob( [ bytes ], { type: 'application/pdf' } ) ) );
		drawn.set( f, { key: key, url: url } );
		return url;
	}

	function draw( f ) {
		var data = new FormData( f );
		data.set( 'how', 'pdf' );
		data.set( 'copies', '1' );
		data.set( 'preview', '1' );
		if ( cfg.onceField ) {
			data.delete( cfg.onceField );
		}
		var key = keyOf( data ), had = drawn.get( f ), box = f.querySelector( '[data-taxmod-label-preview-pdf]' ), mine = box ? adopt( f, box, data, key ) : null;
		if ( mine ) {
			return mine;
		}
		if ( had && had.key === key ) {
			return had.url;
		}
		var url = fetch( f.getAttribute( 'action' ), { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( r ) {
			var pdf = ( r.headers.get( 'Content-Type' ) || '' ).indexOf( 'application/pdf' ) === 0;
			return r.ok && pdf ? r.blob() : Promise.reject();
		} ).then( function ( b ) {
			return URL.createObjectURL( b );
		} );
		url.catch( function () {
			if ( drawn.get( f ) && drawn.get( f ).url === url ) {
				drawn.delete( f );
			}
		} );
		drawn.set( f, { key: key, url: url } );
		return url;
	}

	function show( f ) {
		var box = f && f.querySelector( '[data-taxmod-label-preview]' ), lazy = f && f.querySelector( '.taxmod-list-lazy' );
		if ( ! box || ! window.fetch || ! window.FormData || ( lazy && lazy.dataset.state !== 'done' ) ) {
			return;
		}
		var frame = box.querySelector( 'iframe' ), note = box.querySelector( '[data-taxmod-label-preview-note]' ), url = draw( f ), key = drawn.get( f ).key;
		if ( frame.dataset.shown !== key ) {
			note.textContent = cfg.drawing;
		}
		frame.dataset.pending = key;
		url.then( function ( u ) {
			if ( frame.dataset.pending !== key ) {
				return;
			}
			if ( frame.dataset.shown !== key ) {
				if ( frame.dataset.url && frame.dataset.url !== u ) {
					URL.revokeObjectURL( frame.dataset.url );
				}
				frame.dataset.url = u;
				frame.dataset.shown = key;
				frame.src = u + '#toolbar=0&navpanes=0&view=Fit';
			}
			note.textContent = '';
		} ).catch( function () {
			if ( frame.dataset.pending === key ) {
				note.textContent = cfg.noPreview;
			}
		} );
	}

	function later( f ) {
		clearTimeout( timers.get( f ) );
		timers.set( f, setTimeout( function () { show( f ); }, 250 ) );
	}

	// Before the click: a pointer resting on the printer button (or a finger or the keyboard on it) starts the dialog's inside and its
	// preview, so the dialog opens with them or nearly; a pointer only passing over asks nothing.
	function warm( opener ) {
		var f = opener && opener.closest && opener.closest( 'form' ), a = f && f.querySelector( 'input[name=action]' );
		if ( ! a || a.value !== cfg.action || ! f.querySelector( '[data-taxmod-label-preview]' ) && ! f.querySelector( '.taxmod-list-lazy' ) ) {
			return;
		}
		var lazy = f.querySelector( '.taxmod-list-lazy' );
		if ( lazy && lazy.dataset.state !== 'done' ) {
			if ( window.taxmodListLoad ) {
				window.taxmodListLoad( lazy );
			}
			return;
		}
		show( f );
	}

	var resting = null;
	document.addEventListener( 'pointerover', function ( e ) {
		var o = e.target && e.target.closest && e.target.closest( '.taxmod-dialog-open' );
		if ( ! o || o === resting ) {
			return;
		}
		resting = o;
		clearTimeout( timers.get( o ) );
		timers.set( o, setTimeout( function () { if ( resting === o ) { warm( o ); } }, 150 ) );
	} );
	document.addEventListener( 'pointerout', function ( e ) {
		var o = e.target && e.target.closest && e.target.closest( '.taxmod-dialog-open' );
		if ( o && o === resting && ! o.contains( e.relatedTarget ) ) {
			resting = null;
		}
	} );
	[ 'pointerdown', 'focusin' ].forEach( function ( type ) {
		document.addEventListener( type, function ( e ) {
			var o = e.target && e.target.closest && e.target.closest( '.taxmod-dialog-open' );
			if ( o ) {
				warm( o );
			}
		}, true );
	} );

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
				show( f );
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
			show( f );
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
