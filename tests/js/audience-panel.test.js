/**
 * Tests for what `assets/js/audience-panel.js` says before somebody publishes.
 *
 * @package IntraPress
 */

'use strict';

const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const { join } = require( 'node:path' );
const { test } = require( 'node:test' );
const vm = require( 'node:vm' );

const WARNING = 'Reaches nobody now. Whoever belongs to the audience later will see it.';
const RULE = { type: 'place', department: 4, sub_departments: true, location: 0, region: 0, position: 0, committee: 0, label: 'Sales with sub-departments' };

/**
 * Opens the panel for an item with stand-ins for the packages of WordPress, and waits until the server has answered.
 *
 * @param {Function} answer   Returns what the server says about the reach, or throws.
 * @param {Array}    audience Rules of the item.
 * @param {Object}   stored   What else is stored about it.
 * @param {Object}   edited   What was chosen since then.
 * @return {Object} What stands in the check before publishing: the text of warnings, the other text, and the questions to the server. And `panel` with all that stands in the panel.
 */
async function check( answer, audience = [ RULE ], stored = {}, edited = {} ) {
	const requests = [];
	const states = new Map();
	let Panel = null;
	let own = null;
	const hook = ( make ) => {
		const place = own.next++;
		own.hooks[ place ] ??= make();
		return own.hooks[ place ];
	};
	const post = { audience, sender: 'department-4', sender_name: 'Sales', ...stored };
	const editor = {
		getCurrentPostId: () => 7,
		getCurrentPostType: () => 'intrapress_news',
		getEditedPostAttribute: ( name ) => ( { ...post, ...edited } )[ name ],
		getCurrentPostAttribute: ( name ) => post[ name ],
		isEditedPostNew: () => false,
		isCleanNewPost: () => false,
		getLastEntitySaveError: () => undefined,
		getNotices: () => [],
	};
	const wp = {
		i18n: { __: ( text ) => text, sprintf: ( text, ...values ) => text.replace( /%s/g, () => values.shift() ) },
		element: {
			createElement: ( type, props, ...children ) => ( { type, props: props || {}, children } ),
			Fragment: 'Fragment',
			useEffect: ( run, needs ) => {
				const effect = hook( () => ( {} ) );
				if ( JSON.stringify( needs ) !== effect.needs ) {
					effect.needs = JSON.stringify( needs );
					own.effects.push( run );
				}
			},
			useRef: ( value ) => hook( () => ( { current: value } ) ),
			useState: ( value ) => {
				const state = hook( () => ( { value } ) );
				return [ state.value, ( next ) => {
					state.value = next;
				} ];
			},
		},
		data: { useSelect: ( select ) => select( () => editor ), useDispatch: () => ( { editPost() {}, createErrorNotice() {} } ) },
		a11y: { speak() {} },
		htmlEntities: { decodeEntities: ( text ) => text },
		components: Object.fromEntries( [ 'Button', 'CheckboxControl', 'Flex', 'FlexBlock', 'FlexItem', 'Notice', 'SelectControl' ].map( ( name ) => [ name, name ] ) ),
		editor: { PluginDocumentSettingPanel: 'PluginDocumentSettingPanel', PluginPrePublishPanel: 'PluginPrePublishPanel' },
		plugins: { registerPlugin: ( name, { render } ) => {
			Panel = render;
		} },
		apiFetch: async ( request ) => {
			requests.push( request );
			return answer();
		},
	};
	wp.components.BaseControl = { VisualLabel: 'VisualLabel' };
	const choices = { departments: [], locations: [], regions: [], positions: [], hasAllDepartments: true, hasAllLocations: true, hasOrganization: true };
	const senders = { whole: [], departments: stored.sender_names ? [ { value: 4, label: 'Sales', name: 'Sales' }, { value: 6, label: 'IT', name: 'IT' } ] : [], locations: [], places: [], hasAllPlaces: true, only: '', is: 'From: %s', title: 'Sender and audience', field: '', help: '' };
	const settings = { type: 'intrapress_news', separator: ', ', all: choices, own: choices, everybody: [], reason: '', senders };
	vm.runInNewContext( readFileSync( join( __dirname, '../../assets/js/audience-panel.js' ), 'utf8' ), { window: { wp, intrapressAudience: settings }, setTimeout: ( run ) => run(), clearTimeout() {} } );

	/**
	 * Runs a component and those in it.
	 *
	 * @param {*}      element Element.
	 * @param {string} place   Place in the tree, by which its state is kept.
	 * @param {Array}  above   Types of what it stands in.
	 * @return {Array} Each text with the types of what it stands in.
	 */
	const render = ( element, place, above ) => {
		if ( Array.isArray( element ) ) {
			return element.flatMap( ( child, index ) => render( child, `${ place }/${ index }`, above ) );
		}
		if ( ! element || 'object' !== typeof element ) {
			return element ? [ { text: String( element ), above } ] : [];
		}
		if ( 'function' !== typeof element.type ) {
			return render( element.children, `${ place }/${ element.type }`, [ ...above, `${ element.type } ${ element.props.status || '' }`.trim() ] );
		}
		const key = `${ place }/${ element.type.name }`;
		const before = own;
		own = states.get( key ) || { hooks: [] };
		states.set( key, own );
		Object.assign( own, { next: 0, effects: [] } );
		const { effects } = own;
		const shown = element.type( element.props );
		own = before;
		effects.forEach( ( effect ) => effect() );
		return render( shown, key, above );
	};
	let seen = [];
	for ( let turn = 0; turn < 4; turn++ ) {
		seen = render( { type: Panel, props: {}, children: [] }, '', [] );
		await new Promise( setImmediate );
	}
	const before = seen.filter( ( { above } ) => above.includes( 'PluginPrePublishPanel' ) );
	const isWarning = ( { above } ) => above.includes( 'Notice warning' );

	return {
		warnings: before.filter( isWarning ).map( ( { text } ) => text ),
		texts: before.filter( ( part ) => ! isWarning( part ) ).map( ( { text } ) => text ),
		requests,
		panel: seen.filter( ( { above } ) => above.includes( 'PluginDocumentSettingPanel' ) ).map( ( { text, above } ) => ( above.includes( 'Notice warning' ) ? `Warning: ${ text }` : text ) ),
	};
}

test( 'whoever publishes for nobody is warned', async () => {
	const { warnings, texts, requests } = await check( () => ( { people: 0, is_exact: true, text: 'Reaches nobody now.' } ) );
	assert.deepEqual( warnings, [ WARNING ] );
	assert.deepEqual( texts, [ 'From: Sales', 'Meant for:', 'Sales with sub-departments' ], 'It is not said twice.' );
	assert.equal( requests.length, 1 );
} );

test( 'nobody is warned if it reaches somebody, or if that is not known', async () => {
	for ( const answer of [
		{ people: 1, is_exact: true, text: 'Reaches 1 person now.' },
		{ people: 0, is_exact: false, text: 'Reaches fewer than 10 people now, or nobody.' },
	] ) {
		const { warnings, texts } = await check( () => answer );
		assert.deepEqual( warnings, [] );
		assert.equal( texts.at( -1 ), answer.text );
	}
	const failed = await check( () => {
		throw new Error( 'Not today.' );
	} );
	assert.deepEqual( failed.warnings, [] );
	assert.equal( failed.texts.at( -1 ), 'Not today.' );
} );

test( 'without an audience the panel says so, and asks nothing', async () => {
	const { warnings, texts, requests } = await check( () => assert.fail(), [] );
	assert.deepEqual( warnings, [] );
	assert.match( texts.at( -1 ), /^Choose for whom it is meant before you publish/ );
	assert.equal( requests.length, 0 );
} );

test( 'one of several senders has to be chosen before somebody is added', async () => {
	const advice = 'Several areas are stored here: Sales; IT. Choose one. Before that, nobody can be added to the audience, and nobody can publish it.';
	const both = { sender: null, sender_name: 'Unknown', sender_names: [ 'Sales', 'IT' ] };
	const open = await check( () => assert.fail(), [ RULE ], both );
	assert.deepEqual( open.warnings, [ advice ] );
	assert.deepEqual( open.texts, [ 'Meant for:', 'Sales with sub-departments' ] );
	assert.deepEqual( open.panel.slice( 0, 4 ), [ `Warning: ${ advice }`, '— Select —', 'Sales', 'IT' ] );
	assert.ok( open.panel.includes( 'Remove' ), 'Fewer people are possible.' );
	assert.ok( ! open.panel.includes( 'Add' ) && ! open.panel.includes( 'Add the whole organization' ) );

	const { warnings, texts, panel, requests } = await check( () => ( { people: 3, is_exact: true, text: 'Reaches 3 people now.' } ), [ RULE ], both, { sender: 'department-6' } );
	assert.deepEqual( warnings, [] );
	assert.deepEqual( texts, [ 'From: IT', 'Meant for:', 'Sales with sub-departments', 'Reaches 3 people now.' ] );
	assert.ok( panel.includes( 'Add' ) );
	assert.equal( requests[ 0 ].data.sender, 'department-6' );
} );

test( 'a sender that could not be read is not taken for several', async () => {
	const { panel } = await check( () => assert.fail(), [ RULE ], { sender: null, sender_names: [] } );
	assert.deepEqual( panel, [ 'The audience could not be read. Reload the page before you change it.' ] );
} );
