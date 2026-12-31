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
 * Loads the script with stand-ins for the packages of WordPress.
 *
 * @param {Object} packages Packages that do something here, by their names.
 * @return {{added: Function[], filters: Object, hooks: Object}} What it adds to `wp.apiFetch`, its filters by their names, and what each of them filters.
 */
function load( packages = {} ) {
	const added = [];
	const filters = {};
	const hooks = {};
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
			hooks: { addFilter: ( hook, name, filter ) => {
				filters[ name ] = filter;
				hooks[ name ] = hook;
			} },
			...packages,
		},
		{ get: ( target, name ) => target[ name ] ?? anything() }
	);
	const window = { wp, Response, intrapressBlocks: {} };
	vm.runInNewContext( readFileSync( join( __dirname, '../../assets/js/blocks.js' ), 'utf8' ), { window, wp, Response, URLSearchParams, console } );
	assert.equal( added.length, 1 );

	return { added, filters, hooks };
}

/**
 * Returns what the script adds to `wp.apiFetch`.
 *
 * @return {Function} The middleware.
 */
const middleware = () => load().added[ 0 ];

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

/**
 * Shows the items of a list with the news of the area of the page.
 *
 * @param {Object}      context   What the block gets from those around it.
 * @param {Object|null} page      Page in the editor with what is not saved yet, or null if there is none.
 * @return {{text: string, query: Object}} Text in the place of the items or above them, and what the block of WordPress is asked for, if it is shown.
 */
function showArea( context, page ) {
	const asked = [];
	const { filters } = load( {
		i18n: { __: ( text ) => text, sprintf: ( text ) => text },
		element: { createElement: ( type, props, ...children ) => ( { type, props, children } ), Fragment: 'fragment', useMemo: ( make ) => make() },
		compose: { createHigherOrderComponent: ( wrap ) => wrap },
		blockEditor: { useBlockProps: () => ( { isBlock: true } ) },
		data: {
			useSelect: ( select ) => select( () => ( {
				getEditedEntityRecord: ( ...record ) => {
					asked.push( record );
					return page;
				},
				// The content of a page is in this mode as well, for example in a list of pages.
				getSettings: () => ( { isPreviewMode: true } ),
			} ) ),
		},
	} );
	const BlockEdit = () => {};
	let shown = filters[ 'intrapress/news-area' ]( BlockEdit )( { name: 'core/post-template', clientId: 'a', context } );
	while ( 'function' === typeof shown.type && BlockEdit !== shown.type ) {
		shown = shown.type( shown.props );
	}
	const parts = 'fragment' === shown.type ? shown.children : [ shown ];
	const items = parts.find( ( { type } ) => BlockEdit === type );
	const text = parts.filter( ( { type } ) => 'p' === type ).map( ( { children } ) => children.join( '' ) ).join( '' );
	if ( text ) {
		assert.equal( parts[ 0 ].type, 'p', 'It stands above the items.' );
		assert.equal( Boolean( parts[ 0 ].props?.isBlock ), ! items, 'Without items it is the block somebody can select.' );
	}
	assert.deepEqual( asked.filter( ( [ , type, id ] ) => ! type || ! id ), [], 'Nobody asks for a content without an ID.' );

	return { text, query: items && items.props.context.query, clientId: items && items.props.clientId };
}

test( 'the news of an area are those of the area the page has in the editor', () => {
	const query = { postType: 'intrapress_news', section: 'area', perPage: 5 };
	const context = { query, postId: 7, postType: 'intrapress_page' };
	const shown = showArea( context, { sender: 'location-3' } );
	// The script has objects of its own kind here.
	assert.deepEqual( { ...shown.query }, { ...query, area: 'location-3' } );
	assert.equal( shown.clientId, 'a' );
	assert.deepEqual( query, { postType: 'intrapress_news', section: 'area', perPage: 5 }, 'The list itself never has it.' );
	assert.equal( showArea( { ...context, query: { ...query, area: 'location-4' } }, { sender: 'location-3' } ).query.area, 'location-3', 'Not even if somebody has typed one.' );

	for ( const design of [ {}, { previewPostType: 'intrapress_news' } ] ) {
		const isDesign = 'previewPostType' in design;
		assert.equal( showArea( { ...context, ...design }, { sender: 'location-3' } ).query.area, 'location-3' );

		// Without an area the server would be asked for nothing, and an empty list says nothing. In a design there is no room for words: two of them would look the same.
		const nowhere = [ [ context, { sender: '' }, /^No area is chosen here yet/ ], [ context, { title: 'A page of WordPress' }, /^On a page that belongs to an area/ ], [ context, null, /^On a page that belongs to an area/ ] ];
		for ( const [ place, page, text ] of nowhere ) {
			const { text: said, query: asked } = showArea( { ...place, ...design }, page );
			assert.match( said, isDesign ? /^$/ : text );
			assert.deepEqual( asked && { ...asked }, isDesign ? { ...query, section: 'organization' } : undefined, 'News for everybody are wrong on a page.' );
		}

		// A template and a pattern belong to no page. Without items nobody could change how they look.
		for ( const place of [ { query }, { query, postType: 'wp_template' } ] ) {
			const { text: said, query: asked, clientId } = showArea( { ...place, ...design }, null );
			assert.match( said, isDesign ? /^$/ : /^On a page that belongs to an area, .* examples\.$/ );
			assert.deepEqual( [ { ...asked }, clientId ], [ { ...query, section: 'organization' }, 'a' ] );
		}
	}
} );

test( 'a list without a channel shows the news for everybody only in a design', () => {
	const query = { postType: 'intrapress_news', section: 'channel' };
	const block = { name: 'core/query', clientId: 'a', attributes: { query } };
	const shown = ( { type, props } ) => ( 'string' === typeof type || ! type.name ? type : type( props ) );
	for ( const [ context, more, expected ] of [
		[ {}, {}, 'ChannelForm' ],
		[ undefined, {}, 'ChannelForm' ],
		[ { previewPostType: 'intrapress_news' }, {}, 'DesignPreview' ],
		// One that has a channel is no example.
		[ { previewPostType: 'intrapress_news' }, { channels: { terms: [ 12 ] } }, 'fragment' ],
	] ) {
		const { filters } = load( {
			i18n: { __: ( text ) => text },
			element: { createElement: ( type, props, ...children ) => ( { type, props, children } ), Fragment: 'fragment', useMemo: ( make ) => make(), useState: ( value ) => [ value, () => {} ] },
			compose: { createHigherOrderComponent: ( wrap ) => wrap },
			blockEditor: { useBlockProps: () => ( {} ), BlockList: 'list', store: {} },
			data: {
				useDispatch: () => ( {} ),
				useRegistry: () => ( {} ),
				useSelect: ( select ) => select( () => ( { getSettings: () => ( { isPreviewMode: true } ), getBlock: () => block, getEntityRecords: () => [] } ) ),
			},
		} );
		const list = shown( filters[ 'intrapress/news-channel' ]( () => {} )( { ...block, context, attributes: { query: { ...query, ...more } } } ) );
		assert.equal( list.type.name ?? list.type, expected );
		if ( 'DesignPreview' === expected ) {
			const { value } = list.type( list.props ).children[ 0 ].props;
			assert.deepEqual( { ...value[ 0 ].attributes.query }, { ...query, section: 'organization' } );
			assert.equal( block.attributes.query.section, 'channel', 'The list itself keeps what it is.' );
		}
	}
} );

test( 'only Query Loop gets to know that it stands in a design', () => {
	const { filters, hooks } = load();
	const add = filters[ 'intrapress/news-design' ];
	assert.equal( hooks[ 'intrapress/news-design' ], 'blocks.registerBlockType' );
	assert.equal( add( { title: 'Query Loop' }, 'core/query' ).title, 'Query Loop', 'It keeps everything else, or there would be no such block.' );
	assert.deepEqual( [ ...add( { usesContext: [ 'postType' ] }, 'core/query' ).usesContext ], [ 'postType', 'previewPostType' ] );
	assert.deepEqual( [ ...add( {}, 'core/query' ).usesContext ], [ 'previewPostType' ] );
	const other = { usesContext: [ 'postType' ] };
	assert.equal( add( other, 'core/group' ), other );
} );

test( 'every other list stays as it is', () => {
	for ( const query of [ { postType: 'intrapress_news', section: 'own_area' }, { postType: 'intrapress_news' }, { postType: 'post', section: 'area' }, undefined ] ) {
		assert.equal( showArea( { query, postId: 7, postType: 'intrapress_page' }, { sender: 'location-3' } ).query, query );
	}
} );
