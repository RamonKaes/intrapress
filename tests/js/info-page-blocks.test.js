/**
 * Tests for what `assets/js/info-page-blocks.js` shows in the editor.
 *
 * The server makes the lists. The script says which area they are for, and what the choice of an area says while the server does not answer.
 *
 * @package IntraPress
 */

'use strict';

const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const { join } = require( 'node:path' );
const { test } = require( 'node:test' );
const vm = require( 'node:vm' );

const AREAS = [ { key: 'organization', name: 'Organization' }, { key: 'department-4', name: 'Sales &amp; more' } ];
const ON_A_PAGE = 'The info pages of the area appear here, on a page that belongs to one.';
const NOTHING = 'Info pages: nothing to show for you here.';

/**
 * Puts a block into an editor with stand-ins for the packages of WordPress, whose components run their effects as React does.
 *
 * @param {string}     name       Name of the block.
 * @param {Object}     attributes Attributes.
 * @param {Object}     page       Content with the block, as the editor has it.
 * @param {Function[]} answers    Answers to the requests for the areas, one after the other.
 * @return {Object} What a test can do with it.
 */
function open( name, attributes = {}, page = {}, answers = [ () => Promise.resolve( AREAS ) ] ) {
	const blocks = {};
	const requests = [];
	const places = new Map();
	const props = { name, attributes: { area: '', hasAllLevels: false, ...attributes }, isSelected: false, context: { postId: 7, postType: 'intrapress_page' } };
	let current = null;
	let seen = [];
	const hook = ( make ) => {
		const place = current.next++;
		current.hooks[ place ] ??= make();
		return current.hooks[ place ];
	};
	const isSame = ( one, other ) => one && one.every( ( value, index ) => Object.is( value, other[ index ] ) );
	const wp = {
		i18n: { __: ( text ) => text, sprintf: ( text, value ) => text.replace( '%s', value ) },
		element: {
			createElement: ( type, values, ...children ) => ( { type, props: values || {}, children } ),
			Fragment: 'Fragment',
			useCallback: ( call, needs ) => {
				const kept = hook( () => ( {} ) );
				if ( ! isSame( kept.needs, needs ) ) {
					Object.assign( kept, { call, needs } );
				}
				return kept.call;
			},
			useEffect: ( run, needs ) => {
				const kept = hook( () => ( {} ) );
				if ( ! isSame( kept.needs, needs ) ) {
					current.effects.push( () => {
						kept.end?.();
						kept.end = run();
					} );
				}
				kept.needs = needs;
			},
			useState: ( value ) => {
				const state = hook( () => ( { value } ) );
				return [ state.value, ( next ) => {
					state.value = next;
				} ];
			},
		},
		data: { useSelect: ( select ) => select( () => ( { getEditedEntityRecord: () => page } ) ) },
		htmlEntities: { decodeEntities: ( text ) => text.replace( /&amp;/g, '&' ) },
		blockEditor: { InspectorControls: 'InspectorControls', useBlockProps: () => ( {} ) },
		components: Object.fromEntries( [ 'Disabled', 'Notice', 'PanelBody', 'SelectControl', 'ToggleControl' ].map( ( one ) => [ one, one ] ) ),
		blocks: { getBlockType: () => ( { title: 'Breadcrumbs of an Info Page' } ), registerBlockType: ( one, { edit } ) => {
			blocks[ one ] = edit;
		} },
		serverSideRender: 'ServerSideRender',
		apiFetch: ( { path } ) => {
			requests.push( path );
			return answers[ Math.min( requests.length, answers.length ) - 1 ]();
		},
	};
	vm.runInNewContext( readFileSync( join( __dirname, '../../assets/js/info-page-blocks.js' ), 'utf8' ), { window: { wp } } );
	const draw = ( element, path ) => {
		if ( Array.isArray( element ) ) {
			element.forEach( ( one, index ) => draw( one, `${ path }.${ index }` ) );
		} else if ( 'string' === typeof element ) {
			seen.push( { type: 'text', text: element } );
		} else if ( element && 'function' === typeof element.type ) {
			const kept = places.get( path ) || { hooks: [] };
			places.set( path, kept );
			Object.assign( kept, { next: 0, effects: [] } );
			const before = current;
			current = kept;
			const made = element.type( element.props );
			current = before;
			draw( made, `${ path }>` );
			kept.effects.forEach( ( run ) => run() );
		} else if ( element ) {
			seen.push( element );
			draw( element.children, `${ path }>` );
		}
	};
	const show = async ( changes = {} ) => {
		Object.assign( props, changes );
		// Until nothing changes any more: an effect, an answer, and what comes of it.
		for ( let i = 0; i < 4; i++ ) {
			seen = [];
			draw( { type: blocks[ name ], props: { ...props }, children: [] }, '' );
			await new Promise( ( resolve ) => setImmediate( resolve ) );
		}
	};
	const find = ( type ) => seen.find( ( one ) => type === one.type );

	return {
		requests,
		show,
		find,
		preview: () => find( 'ServerSideRender' )?.props,
		empty: () => find( 'ServerSideRender' )?.props.EmptyResponsePlaceholder().children[ 0 ],
		choice: () => Array.from( find( 'SelectControl' ).props.options, ( { label } ) => label ),
		says: () => seen.filter( ( { type } ) => 'text' === type ).map( ( { text } ) => text ),
	};
}

test( 'The areas are asked for once, as soon as somebody chooses the block', async () => {
	const block = open( 'intrapress/info-pages', { area: 'department-4' } );
	await block.show();
	assert.deepEqual( block.requests, [] );
	assert.deepEqual( block.choice(), [ 'The area of this page', 'The areas of whoever reads', 'Loading…' ] );
	await block.show( { isSelected: true } );
	await block.show( { isSelected: false } );
	await block.show( { isSelected: true } );
	assert.deepEqual( block.requests, [ '/intrapress/v1/info-page-areas' ] );
	assert.deepEqual( block.choice(), [ 'The area of this page', 'The areas of whoever reads', 'Organization', 'Sales & more' ] );
	assert.equal( block.find( 'Notice' ), undefined );
} );

test( 'An area without a page for whoever edits stays chosen, and is not named', async () => {
	const block = open( 'intrapress/info-pages', { area: 'committee-3' } );
	await block.show( { isSelected: true } );
	assert.equal( block.find( 'SelectControl' ).props.value, 'committee-3' );
	assert.equal( block.choice().at( -1 ), 'An area without info pages for you' );
} );

test( 'Without an answer the choice says so, and the next time it asks again', async () => {
	const block = open( 'intrapress/info-pages', { area: 'department-4' }, {}, [ () => Promise.reject( new Error( 'Not today.' ) ), () => Promise.resolve( AREAS ) ] );
	await block.show( { isSelected: true } );
	assert.equal( block.requests.length, 1, 'It does not ask without an end.' );
	assert.deepEqual( block.choice(), [ 'The area of this page', 'The areas of whoever reads', 'The area chosen before' ] );
	assert.equal( block.find( 'Notice' ).props.status, 'error' );
	assert.ok( block.says().includes( 'The areas could not be loaded. Select the block again to retry.' ) );
	await block.show( { isSelected: false } );
	await block.show( { isSelected: true } );
	assert.equal( block.requests.length, 2 );
	assert.equal( block.find( 'Notice' ), undefined );
	assert.equal( block.choice().at( -1 ), 'Sales & more' );
} );

test( 'Choosing the block gives the preview no reason to ask the server again', async () => {
	for ( const name of [ 'intrapress/info-pages', 'intrapress/breadcrumbs' ] ) {
		const block = open( name );
		await block.show();
		const before = block.preview();
		await block.show( { isSelected: true } );
		assert.deepEqual( block.preview(), before, name );
		assert.equal( block.preview().EmptyResponsePlaceholder, before.EmptyResponsePlaceholder, name );
	}
} );

test( 'The preview is for the area somebody has chosen for the page but not stored yet', async () => {
	const page = { sender: 'department-4' };
	const block = open( 'intrapress/info-pages', { hasAllLevels: true }, page );
	await block.show();
	assert.deepEqual( { ...block.preview().attributes }, { area: 'department-4', hasAllLevels: true } );
	assert.deepEqual( { ...block.preview().urlQueryArgs }, { post_id: 7 } );
	assert.equal( block.empty(), NOTHING, 'The page belongs to an area, which has no published page.' );
	page.sender = '';
	await block.show();
	assert.equal( block.preview().attributes.area, '' );
	assert.equal( block.empty(), ON_A_PAGE );
	await block.show( { attributes: { area: 'own', hasAllLevels: false } } );
	assert.equal( block.preview().attributes.area, 'own' );
	assert.equal( block.empty(), NOTHING );
} );

test( 'In a template there is no page to ask for', async () => {
	const navigation = open( 'intrapress/info-pages' );
	await navigation.show( { context: {} } );
	assert.deepEqual( { ...navigation.preview().urlQueryArgs }, {} );
	assert.equal( navigation.empty(), ON_A_PAGE );
	for ( const context of [ {}, { postId: 7, postType: 'page' } ] ) {
		const breadcrumbs = open( 'intrapress/breadcrumbs' );
		await breadcrumbs.show( { context } );
		assert.equal( breadcrumbs.preview(), undefined );
		assert.deepEqual( breadcrumbs.says(), [ 'Breadcrumbs of an Info Page: shown on info pages' ] );
	}
} );
