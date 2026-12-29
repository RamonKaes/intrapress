/**
 * Tests for what `assets/js/blocks.js` does with the requests of the editor for lists of news.
 *
 * The editor keeps what comes back as the text to edit. An item with empty texts in the wrong place would be stored empty.
 *
 * @package IntraPress
 */

'use strict';

const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const { join } = require( 'node:path' );
const { test } = require( 'node:test' );
const vm = require( 'node:vm' );

const LIST = '/intrapress/v1/news?context=edit&per_page=3&section=own_area';

/**
 * Loads the script with stand-ins for the packages of WordPress and returns what it adds to `wp.apiFetch`.
 *
 * @return {Function} The middleware.
 */
function middleware() {
	const added = [];
	const anything = () => new Proxy( () => {}, { get: ( target, name ) => ( 'symbol' === typeof name ? undefined : () => {} ), apply: () => undefined } );
	const wp = new Proxy(
		{
			apiFetch: { use: ( one ) => added.push( one ) },
			url: {
				addQueryArgs: ( path, values ) => {
					const [ route, query ] = path.split( '?' );
					return route + '?' + new URLSearchParams( { ...Object.fromEntries( new URLSearchParams( query ) ), ...values } );
				},
				getQueryArgs: ( path ) => Object.fromEntries( new URLSearchParams( path.split( '?' )[ 1 ] ) ),
			},
		},
		{ get: ( target, name ) => target[ name ] ?? anything() }
	);
	const window = { wp, Response, intrapressBlocks: {} };
	vm.runInNewContext( readFileSync( join( __dirname, '../../assets/js/blocks.js' ), 'utf8' ), { window, wp, Response, URLSearchParams, console } );
	assert.equal( added.length, 1 );

	return added[ 0 ];
}

/**
 * Makes an answer of the REST API, as `wp.apiFetch` hands it on with `parse: false`.
 *
 * @param {*}      body    What it says.
 * @param {number} status  Status.
 * @param {Object} headers Headers.
 * @return {Response} Answer.
 */
const answer = ( body, status = 200, headers = {} ) => new Response( 'string' === typeof body ? body : JSON.stringify( body ), { status, headers } );

/**
 * Makes an item as the REST API shows it to whoever may read it, or change it.
 *
 * @param {number}  id        ID.
 * @param {boolean} isForEdit Whether it is for editing.
 * @return {Object} Item.
 */
const item = ( id, isForEdit = false ) => ( {
	id,
	title: { rendered: `Item ${ id }`, ...( isForEdit && { raw: `Item ${ id }` } ) },
	content: { rendered: '<p>Text</p>', ...( isForEdit && { raw: 'Text' } ) },
	excerpt: { rendered: '<p>Text</p>', ...( isForEdit && { raw: '' } ) },
} );

const refusal = () => answer( { code: 'rest_forbidden_context', message: 'No.' }, 403 );

/**
 * Sends a request through the middleware.
 *
 * @param {Object}   options   Options of the request.
 * @param {Object}   answers   For `edit` and `view` each: an answer, or an error to be thrown.
 * @return {Promise<{result: *, error: *, sent: string[]}>} What came out, and what was asked for.
 */
async function send( options, answers ) {
	const sent = [];
	const next = async ( { path, url } ) => {
		sent.push( path ?? url );
		const found = answers[ /context=view/.test( path ) ? 'view' : 'edit' ];
		if ( ! ( found instanceof Response ) || ! found.ok ) {
			throw found;
		}
		return found;
	};
	try {
		return { result: await middleware()( options, next ), sent };
	} catch ( error ) {
		return { error, sent };
	}
}

const list = ( path = LIST ) => ( { path, parse: false } );

test( 'somebody without a right for news gets the items to read', async () => {
	const { result, sent } = await send( list(), { edit: refusal(), view: answer( [ item( 1 ), item( 2 ) ], 200, { 'X-WP-Total': '205', 'X-WP-TotalPages': '69', Link: '<https://example.org/next>; rel="next"' } ) } );
	assert.deepEqual( await result.json(), [ 1, 2 ].map( ( id ) => ( { id: -id, title: { rendered: `Item ${ id }`, raw: '' }, content: { rendered: '<p>Text</p>', raw: '' }, excerpt: { rendered: '<p>Text</p>', raw: '' } } ) ) );
	assert.equal( sent.length, 2 );
	assert.equal( result.headers.get( 'X-WP-Total' ), '205' );
	assert.equal( result.headers.get( 'X-WP-TotalPages' ), '69' );
	assert.equal( result.headers.get( 'Link' ), null, 'WordPress would follow it to pages without a text to edit.' );
} );

test( 'whoever may change some items gets the others to read, in the order of the page', async () => {
	const headers = { 'X-WP-Total': '3', Link: '<https://example.org/edit>; rel="next"' };
	const { result } = await send( list(), { edit: answer( [ item( 2, true ) ], 200, headers ), view: answer( [ item( 1 ), item( 2 ), item( 3 ) ], 200, { 'X-WP-Total': '3', Link: '<https://example.org/view>; rel="next"' } ) } );
	const items = await result.json();
	assert.deepEqual( items.map( ( { id, title } ) => [ id, title.raw ] ), [ [ -1, '' ], [ 2, 'Item 2' ], [ -3, '' ] ] );
	assert.equal( result.headers.get( 'Link' ), headers.Link );
} );

test( 'an answer with everything stays as it is, without a second request', async () => {
	for ( const [ items, total ] of [ [ [ 1, 2, 3 ], '20' ], [ [ 1, 2 ], '2' ], [ [], '0' ] ] ) {
		const edit = answer( items.map( ( id ) => item( id, true ) ), 200, { 'X-WP-Total': total } );
		const { result, sent } = await send( list(), { edit, view: answer( [] ) } );
		assert.equal( result, edit );
		assert.equal( edit.bodyUsed, false );
		assert.equal( sent.length, 1 );
	}
} );

test( 'an error that is no missing right stays an error', async () => {
	const errors = [ new TypeError( 'Failed to fetch' ), { code: 'fetch_error' }, null, answer( { code: 'busy' }, 503 ), answer( { code: 'rest_cookie_invalid_nonce' }, 403 ), answer( '<h1>Forbidden</h1>', 403 ) ];
	for ( const edit of errors ) {
		const { error, sent } = await send( list(), { edit, view: answer( [ item( 1 ) ] ) } );
		assert.equal( error, edit );
		assert.equal( edit instanceof Response && edit.bodyUsed, false );
		assert.equal( sent.length, 1 );
	}
} );

test( 'without the items to read it is as if nobody had asked for them', async () => {
	for ( const view of [ new TypeError( 'Failed to fetch' ), answer( {}, 500 ), answer( { 1: item( 1 ) } ), answer( 'no JSON' ) ] ) {
		const edit = answer( [ item( 2, true ) ], 200, { 'X-WP-Total': '3' } );
		assert.equal( ( await send( list(), { edit, view: view.clone?.() ?? view } ) ).result, edit );
		assert.equal( edit.bodyUsed, false );
		const no = refusal();
		assert.equal( ( await send( list(), { edit: no, view } ) ).error, no );
		assert.equal( no.bodyUsed, false );
	}
	const odd = answer( { items: [] } );
	assert.equal( ( await send( list(), { edit: odd, view: answer( [ item( 1 ) ] ) } ) ).result, odd );
} );

test( 'an item without a text to edit never has the ID of the one that has it', async () => {
	// It went live between the two requests, or the person may change it by now. Somebody may have it open, or open it next.
	const now = { ...item( 2 ), _links: { self: [ { targetHints: { allow: [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ] } } ] } };
	for ( const edit of [ refusal(), answer( [ item( 1, true ) ], 200, { 'X-WP-Total': '2' } ) ] ) {
		const { result } = await send( list(), { edit, view: answer( [ item( 1 ), now ] ) } );
		for ( const { id, content } of await result.json() ) {
			assert.equal( id > 0, '' !== content.raw, `Item ${ id }` );
		}
	}
} );

test( 'the archive in its template is a list as well', async () => {
	const { sent } = await send( list( '/intrapress/v1/news?context=edit&per_page=3&postType=intrapress_news' ), { edit: refusal(), view: answer( [] ) } );
	assert.equal( sent.length, 2 );
} );

test( 'every other request stays as it is', async () => {
	const others = [
		{ path: LIST },
		{ ...list(), method: 'POST' },
		{ path: null, url: 'https://example.org/wp-json' + LIST, parse: false },
		{ url: 'https://example.org/wp-json' + LIST, parse: false },
		list( '/intrapress/v1/news?context=edit&per_page=3' ),
		list( '/intrapress/v1/news?context=edit&per_page=3&postType=post' ),
		list( '/intrapress/v1/news?context=view&section=urgent' ),
		list( '/intrapress/v1/news/7?context=edit&section=urgent' ),
		list( '/wp/v2/posts?context=edit&section=urgent' ),
		list( LIST + '&_fields=title' ),
		list( LIST + '&_envelope=1' ),
	];
	for ( const options of others ) {
		const no = refusal();
		const { error, sent } = await send( options, { edit: no, view: no } );
		assert.equal( error, no );
		assert.equal( sent.length, 1, JSON.stringify( options ) );
	}
} );
