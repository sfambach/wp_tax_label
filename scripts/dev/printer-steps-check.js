/**
 * Stefan 02.01.2027: «Auftrag 840 am Drucker: Connected to printer.» and «… Waiting for job to complete.» stood red as errors
 * although the label came out — «Die 2 sind … keine Fehler, die sind einfach nur Informationen». What the printer says on the
 * way stands blue as a note and opens no error pop-up; the end («ist gedruckt») stands green; a failed job stays red.
 *
 * Real browser (Playwright), a tiny local server, this repository's label-dialog.js with the modeller's messages.js + admin.css
 * (sibling checkout ../wp-taxonomy-modeler). Nothing is printed.
 * Run: node scripts/dev/printer-steps-check.js
 */
'use strict';

const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { chromium } = require( 'playwright' );

const repo = path.join( __dirname, '..', '..' );
const modeller = path.join( repo, '..', 'wp-taxonomy-modeler', 'assets' );
const files = {
	'/messages.js': path.join( modeller, 'messages.js' ),
	'/admin.css': path.join( modeller, 'admin.css' ),
	'/label-dialog.js': path.join( repo, 'assets', 'label-dialog.js' ),
};
const PAGE = '<!doctype html><html><head><meta charset="utf-8"><link rel="stylesheet" href="/admin.css"></head><body><div class="wrap taxmod-page">'
	+ '<h1>Box<span class="taxmod-messages" role="status"><button type="button" class="taxmod-messages-last"></button><ol class="taxmod-messages-list" hidden></ol></span></h1>'
	+ '<form method="post" action="/print"><input type="hidden" name="action" value="taxmod_label_print"><input type="hidden" name="_nonce" value="n">'
	+ '<button type="submit" name="how" value="service" id="print">Drucken</button></form></div>'
	+ '<script>window.taxmodLabelDialog={action:"taxmod_label_print",statusAction:"taxmod_label_status",nonceField:"_nonce",ajaxUrl:"/wp-admin/admin-ajax.php",failed:"Nicht gedruckt"};</script>'
	+ '<script src="/messages.js"></script><script src="/label-dialog.js"></script></body></html>';

let steps = [];

const server = http.createServer( ( req, res ) => {
	const url = new URL( req.url, 'http://x' );
	const json = ( body ) => {
		res.writeHead( 200, { 'content-type': 'application/json' } );
		res.end( JSON.stringify( body ) );
	};

	if ( files[ url.pathname ] ) {
		res.writeHead( 200, { 'content-type': url.pathname.endsWith( '.js' ) ? 'text/javascript' : 'text/css' } );
		res.end( fs.readFileSync( files[ url.pathname ] ) );
	} else if ( url.pathname === '/print' ) {
		json( { success: true, data: { message: 'Auftrag 840 wartet auf den Druckdienst.', job: 840 } } );
	} else if ( url.pathname === '/wp-admin/admin-ajax.php' ) {
		json( { success: true, data: steps.shift() } );
	} else {
		res.writeHead( 200, { 'content-type': 'text/html; charset=utf-8' } );
		res.end( PAGE );
	}
} );

let failed = 0;

function check( what, ok, detail ) {
	console.log( ( ok ? '  OK   ' : '  FAIL ' ) + what + ( ok ? '' : ' — ' + detail ) );
	failed += ok ? 0 : 1;
}

server.listen( 0, async () => {
	const base = 'http://127.0.0.1:' + server.address().port + '/';
	const browser = await chromium.launch();
	const tab = await browser.newPage( { viewport: { width: 1400, height: 900 } } );
	const run = async ( answers ) => {
		steps = answers;
		await tab.goto( base );
		await tab.evaluate( () => window.localStorage.clear() );
		await tab.goto( base );
		await tab.click( '#print' );
		await tab.waitForTimeout( 3500 * answers.length + 2000 );

		return tab.evaluate( () => ( {
			list: [ ...document.querySelectorAll( '.taxmod-messages-list li' ) ].map( ( li ) => li.className + ' ' + li.textContent.slice( 7 ) ),
			alarms: document.querySelectorAll( '.taxmod-alarm li' ).length,
		} ) );
	};

	const good = await run( [
		{ status: 'sent', done: false, ok: false, message: '', waiting: 'Auftrag 840 am Drucker: Mit dem Drucker verbunden. (QL-810W_take-993)', tone: 'info' },
		{ status: 'sent', done: false, ok: false, message: '', waiting: 'Auftrag 840 am Drucker: Druckt gerade … (QL-810W_take-993)', tone: 'info' },
		{ status: 'printed', done: true, ok: true, message: 'Auftrag 840 ist gedruckt.', waiting: '', tone: 'info' },
	] );
	check( 'the steps on the way stand as notes', good.list.filter( ( l ) => /^is-info .*am Drucker/.test( l ) ).length === 2, JSON.stringify( good ) );
	check( 'the end stands as a success', /^is-ok .*ist gedruckt/.test( good.list[ 0 ] || '' ), JSON.stringify( good ) );
	check( 'and no error pop-up opened', good.alarms === 0, JSON.stringify( good ) );

	const slow = await run( [
		{ status: 'sent', done: false, ok: false, message: '', waiting: 'Auftrag 841 am Drucker: Der Drucker antwortet nicht. (QL-810W_take-994)', tone: 'warn' },
		{ status: 'failed', done: true, ok: false, message: 'Auftrag 841 fehlgeschlagen: Host is down', waiting: '', tone: 'info' },
	] );
	check( 'a printer that does not answer stands as a warning', slow.list.some( ( l ) => /^is-warn .*antwortet nicht/.test( l ) ), JSON.stringify( slow ) );
	check( 'a failed job stays red with the pop-up', /^is-bad .*fehlgeschlagen/.test( slow.list[ 0 ] || '' ) && slow.alarms === 1, JSON.stringify( slow ) );

	await browser.close();
	server.close();
	console.log( failed === 0 ? 'All checks passed.' : failed + ' failed' );
	process.exit( failed === 0 ? 0 : 1 );
} );
