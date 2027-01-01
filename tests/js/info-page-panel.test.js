/**
 * Tests for what `assets/js/info-page-panel.js` puts into an info page before somebody saves it.
 *
 * What the panel shows and what is stored have to be the same. A new page gets its audience by itself, and one somebody has emptied must not get it back without a word.
 *
 * @package IntraPress
 */

'use strict';

const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const { join } = require( 'node:path' );
const { test } = require( 'node:test' );
const vm = require( 'node:vm' );

const SALES = 'department-4';
const SUPPORT = 'department-6';
const TAKE = 'Take over the audience of the page above';
const ABOVE = 'intrapress-more-readers';
const BELOW = 'intrapress-more-readers-below';

/**
 * Makes a rule as the REST API has it.
 *
 * @param {number}  department ID of the department.
 * @param {boolean} isDeep     Whether its sub-departments belong to it.
 * @return {Object} Rule.
 */
const rule = ( department, isDeep = true ) => ( { type: 'place', department, sub_departments: isDeep, location: 0, region: 0, position: 0, committee: 0, label: `Department ${ department }` } );

/**
 * Opens the editor with stand-ins for the packages of WordPress: a post with its changes, and components that run their effects as React does.
 *
 * @param {Object} stored  Page as it is stored.
 * @param {Object} answers Answers to `info-page-audience`, by area and page above.
 * @param {Object} more    Settings of the panel.
 * @return {Object} What a test can do with it.
 */
async function open( stored, answers, more = {} ) {
	const post = { id: 7, type: 'intrapress_page', sender: '', parent: 0, menu_order: 0, audience: [], responsible: 0, responsible_name: '', review_date: '', status: 'auto-draft', ...stored };
	const edits = {};
	const first = { ...post };
	const away = {};
	const middlewares = [];
	const spoken = [];
	const focused = [];
	const messages = new Map();
	const requests = [];
	const timers = [];
	let Panel = null;
	let states = new Map();
	let seen = null;
	let current = null;
	const same = ( one, other ) => one && other && one.length === other.length && one.every( ( value, index ) => Object.is( value, other[ index ] ) );
	const editor = {
		getCurrentPostId: () => post.id,
		getCurrentPostType: () => post.type,
		getEditedPostAttribute: ( name ) => ( name in edits ? edits[ name ] : post[ name ] ),
		getCurrentPostAttribute: ( name ) => post[ name ],
		isEditedPostNew: () => 'auto-draft' === post.status,
		isCleanNewPost: () => 'auto-draft' === post.status && ! Object.keys( edits ).length,
	};
	const steps = [];
	const calls = [];
	const editPost = ( values, { undoIgnore = false } = {} ) => {
		calls.push( values );
		if ( ! undoIgnore ) {
			steps.push( Object.keys( values ).join( ' ' ) );
		}
		Object.entries( values ).forEach( ( [ name, value ] ) => {
			// What is stored already is no change, as in the editor.
			if ( JSON.stringify( value ) === JSON.stringify( post[ name ] ) ) {
				delete edits[ name ];
			} else {
				edits[ name ] = value;
			}
		} );
	};
	const hook = ( make ) => {
		const place = current.next++;
		current.hooks[ place ] ??= make();
		return current.hooks[ place ];
	};
	const useEffect = ( run, needs ) => {
		const effect = hook( () => ( {} ) );
		if ( ! needs || ! same( effect.needs, needs ) ) {
			current.effects.push( () => {
				effect.end?.();
				effect.end = run();
			} );
		}
		effect.needs = needs;
	};
	const wp = {
		i18n: { __: ( text ) => text, _n: ( one, many, count ) => ( 1 === count ? one : many ), sprintf: ( text, ...values ) => text.replace( /%(?:(\d)\$)?s/g, ( part, place ) => ( place ? values[ place - 1 ] : values.shift() ) ) },
		element: {
			createElement: ( type, props, ...children ) => ( { type, props: props || {}, children } ),
			Fragment: 'Fragment',
			useEffect,
			useRef: ( value ) => hook( () => ( { current: value } ) ),
			useState: ( value ) => {
				const state = hook( () => ( { value } ) );
				return [ state.value, ( next ) => {
					state.value = 'function' === typeof next ? next( state.value ) : next;
				} ];
			},
		},
		data: { useSelect: ( select ) => select( () => editor ), useDispatch: () => ( {
			editPost,
			createWarningNotice: ( text, { id, actions } ) => messages.set( id, { text, actions } ),
			removeNotice: ( id ) => messages.delete( id ),
		} ) },
		a11y: { speak: ( text ) => spoken.push( text ) },
		htmlEntities: { decodeEntities: ( text ) => text.replace( /&amp;/g, '&' ) },
		components: Object.fromEntries( [ 'Button', 'ComboboxControl', 'ExternalLink', 'Flex', 'Notice', 'Spinner', 'TextControl' ].map( ( name ) => [ name, name ] ) ),
		editor: { PluginDocumentSettingPanel: 'PluginDocumentSettingPanel', PluginPrePublishPanel: 'PluginPrePublishPanel' },
		plugins: { registerPlugin: ( name, { render } ) => {
			Panel = render;
		} },
		apiFetch: ( { path, data } ) => {
			requests.push( { path, data } );
			if ( path.includes( 'info-page-places' ) ) {
				if ( more.isDown ) {
					return Promise.reject( new Error( 'Not today.' ) );
				}
				return Promise.resolve( [ { id: 20, title: 'Tools', path: 'Tools &amp; Keys', level: 0 }, { id: 21, title: 'Prices', path: 'Tools &amp; Keys › Prices', level: 1 } ] );
			}
			if ( path.includes( 'assignments' ) ) {
				const work = { 'https://api.w.org/department': [ { name: 'Sales &amp; more' } ] };
				const asked = /[?&]status=([a-z]+)/.exec( path );
				return more.isDown ? Promise.reject( new Error( 'Not today.' ) ) : Promise.resolve( [
					{ user: 3, user_name: 'Kim &amp; Co', status: 'future', _embedded: work },
					{ user: 3, user_name: 'Kim &amp; Co', status: 'current' },
					{ user: 5, user_name: 'Robin', status: 'current' },
					{ user: 6, user_name: 'Kimberly', status: 'ended' },
				].filter( ( { status } ) => ! asked || asked[ 1 ] === status ).filter( ( { user_name: name } ) => name.toLowerCase().includes( decodeURIComponent( /[?&]search=([^&]*)/.exec( path )[ 1 ] ) ) ) );
			}
			const answer = answers[ `${ data.area } ${ data.parent }` ];
			return answer ? new Promise( ( resolve ) => resolve( { of_area: null, of_above: null, is_above_known: true, more_readers: '', below: [], outsider: '', ...( 'function' === typeof answer ? answer( data ) : answer ) } ) ) : Promise.reject( new Error( 'No.' ) );
		},
	};
	wp.apiFetch.use = ( middleware ) => middlewares.push( middleware );
	const settings = { type: 'intrapress_page', id: 7, separator: ', ', only: '', me: { id: 5, name: 'Robin' }, canSearch: true, standing: '', staying: '', firstReview: '2027-12-31', today: '2026-12-31', first: '1000-01-01', last: '9999-12-31', ...more };
	const setTimeout = ( run ) => timers.push( { run } );
	const clearTimeout = ( id ) => {
		timers[ id - 1 ].run = null;
	};
	const window = { wp, intrapressInfoPage: settings };
	vm.runInNewContext( readFileSync( join( __dirname, '../../assets/js/info-page-panel.js' ), 'utf8' ), { window, setTimeout, clearTimeout, encodeURIComponent, console } );

	/**
	 * Runs a component and those in it, and gives a flat list of what they show.
	 *
	 * @param {*}      element Element.
	 * @param {string} place   Place in the tree, by which its state is kept.
	 * @param {Map}    kept    State of what is shown.
	 * @return {Array} Elements without a component of their own.
	 */
	const render = ( element, place, kept ) => {
		if ( Array.isArray( element ) ) {
			return element.flatMap( ( child, index ) => render( child, `${ place }/${ index }`, kept ) );
		}
		if ( ! element || 'object' !== typeof element ) {
			return element || 0 === element ? [ { text: String( element ) } ] : [];
		}
		if ( 'function' !== typeof element.type ) {
			// A reference to something that is on the screen.
			if ( element.props.ref ) {
				element.props.ref.current = { focus: () => focused.push( element.props[ 'aria-label' ] ) };
			}
			return [ { type: element.type, props: element.props }, ...render( element.props.help, `${ place }/help`, kept ), ...render( element.children, `${ place }/${ element.type }`, kept ) ];
		}
		// Another key is another component, as with React.
		const own = `${ place }/${ element.type.name }#${ element.props.key ?? '' }`;
		const before = current;
		current = states.get( own ) || { hooks: [] };
		current.next = 0;
		current.effects = [];
		kept.set( own, current );
		const mine = current;
		const shown = element.type( element.props );
		current = before;
		const inside = render( shown, own, kept );
		mine.effects.forEach( ( effect ) => effect() );
		return inside;
	};
	const settle = async ( isWaiting = false ) => {
		for ( let turn = 0; turn < 12; turn++ ) {
			const kept = new Map();
			seen = render( { type: Panel, props: {}, children: [] }, '', kept );
			states.forEach( ( { hooks }, own ) => kept.has( own ) || hooks.forEach( ( { end } ) => end?.() ) );
			states = kept;
			( isWaiting ? [] : timers ).forEach( ( timer ) => {
				const { run } = timer;
				timer.run = null;
				run?.();
			} );
			await new Promise( setImmediate );
		}
	};
	const byLabel = ( label ) => seen.find( ( { props } ) => props && ( label === props.label ) );

	await settle();

	return {
		edits,
		steps,
		calls,
		requests,
		spoken,
		focused,
		field: byLabel,
		text: () => seen.map( ( { text } ) => text || '' ).join( '\n' ),
		messages: () => Object.fromEntries( Array.from( messages, ( [ id, { text, actions } ] ) => [ id, [ text, ...Array.from( actions, ( { label, url } ) => label + ( url ? ` ${ url }` : '' ) ) ] ] ) ),
		isChecked: () => seen.some( ( { type } ) => 'PluginPrePublishPanel' === type ),
		async answer( id, label ) {
			messages.get( id ).actions.find( ( action ) => label === action.label ).onClick();
			await settle();
		},
		// Goes to something else in the same editor, and back.
		async go( type, id ) {
			Object.assign( post, { type, id } );
			await settle();
		},
		// Goes to another page in the same editor. What was changed here waits.
		async leave( id, stored = {} ) {
			away[ post.id ] = [ { ...post }, { ...edits } ];
			const [ other, changes ] = away[ id ] || [ { ...first, ...stored, id }, {} ];
			Object.assign( post, other );
			Object.keys( edits ).forEach( ( name ) => delete edits[ name ] );
			Object.assign( edits, changes );
			await settle();
		},
		// With `isWaiting` the server is not asked yet.
		async edit( values, isWaiting = false ) {
			editPost( values );
			await settle( isWaiting );
		},
		async change( label, value ) {
			byLabel( label ).props.onChange( value );
			await settle();
		},
		async find( label, value, isWaiting = false ) {
			byLabel( label ).props.onFilterValueChange( value );
			await settle( isWaiting );
		},
		async press( label, isLast = false ) {
			const index = seen[ isLast ? 'findLastIndex' : 'findIndex' ]( ( { text } ) => label === text );
			seen.slice( 0, index ).findLast( ( { type } ) => 'Button' === type ).props.onClick();
			await settle();
		},
		/**
		 * Saves as the editor does, alone or together with others: with the changes, and with what becomes of them on their way.
		 *
		 * @param {string} route   What stands behind the address of the page.
		 * @param {Object} values  What is sent, or null for the changes.
		 * @param {string} address Address, that of the page that is open if it is left out.
		 * @return {Object} What the server gets.
		 */
		sent: ( route = '', values = null, address = `/intrapress/v1/info-pages/${ post.id }` ) => JSON.parse( JSON.stringify( middlewares.reduce(
			( next, middleware ) => ( options ) => middleware( options, next ),
			( { data } ) => data
		)( { path: address + route, method: 'PUT', data: values || { id: post.id, ...edits } } ) ) ),
		async store( values = {} ) {
			Object.assign( post, edits, { status: 'auto-draft' === post.status ? 'draft' : post.status }, values );
			Object.keys( edits ).forEach( ( name ) => delete edits[ name ] );
			await settle();
		},
	};
}

const ANSWERS = {
	[ `${ SALES } 0` ]: { of_area: [ rule( 4 ) ] },
	[ `${ SALES } 20` ]: { of_area: [ rule( 4 ) ], of_above: [ rule( 4, false ) ] },
	[ `${ SALES } 21` ]: { of_area: [ rule( 4 ) ], of_above: [] },
	[ `${ SUPPORT } 0` ]: { of_area: [ rule( 6 ) ] },
};

test( 'a page nobody has touched stays as it is', async () => {
	const page = await open( {}, ANSWERS, { only: SALES } );
	assert.deepEqual( page.edits, {} );
	assert.match( page.text(), /the page gets this audience: Department 4/ );
	assert.equal( page.field( 'Responsible person' ).props.value, '5' );
	assert.equal( page.field( 'Review date' ).props.value, '2027-12-31' );
	assert.deepEqual( page.sent(), { id: 7 } );
	assert.deepEqual( page.calls, [] );
} );

test( 'the audience of a new page follows its area and the page above', async () => {
	const page = await open( {}, ANSWERS );
	assert.match( page.text(), /Choose an area first/ );
	await page.edit( { sender: SALES } );
	assert.deepEqual( page.edits.audience, [ rule( 4 ) ] );
	assert.deepEqual( Array.from( page.field( 'Parent' ).props.options, ( { label } ) => label ), [ 'None, it stands at the top level', 'Tools & Keys', 'Tools & Keys › Prices' ] );
	await page.change( 'Parent', '20' );
	assert.deepEqual( page.edits.audience, [ rule( 4, false ) ] );
	await page.change( 'Parent', '21' );
	assert.deepEqual( page.sent().audience, [], 'The page above is for nobody.' );
	await page.change( 'Parent', '0' );
	assert.deepEqual( page.edits.audience, [ rule( 4 ) ] );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.edits.audience, [ rule( 6 ) ] );
} );

test( 'what a page got for one place is not sent with another one', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
	await page.edit( { sender: SUPPORT }, true );
	assert.deepEqual( page.sent(), { id: 7, sender: SUPPORT }, 'The server fills it in.' );
	await page.edit( {} );
	assert.deepEqual( page.sent().audience, [ rule( 6 ) ] );
	await page.edit( { sender: SALES } );
	await page.change( 'Parent', '20' );
	assert.deepEqual( page.sent().audience, [ rule( 4, false ) ] );
	// There is no answer for a page below this one.
	await page.edit( { parent: 22 } );
	assert.equal( page.sent().audience, undefined );
	assert.match( page.text(), /could not be loaded. The page gets its audience when you save it/ );
	// What somebody has chosen stays, also if they have chosen nobody before the first answer.
	await page.edit( { audience: [ rule( 9 ) ] } );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent().audience, [ rule( 9 ) ] );
	const other = await open( {}, ANSWERS );
	await other.edit( { sender: SALES, audience: [ rule( 9 ) ] }, true );
	await other.edit( { audience: [] }, true );
	await other.edit( {} );
	assert.deepEqual( other.sent().audience, [] );
	await other.edit( { sender: SUPPORT } );
	assert.deepEqual( other.sent().audience, [] );
	// Undo takes back what somebody has done, and not what followed from it.
	assert.deepEqual( page.steps, [ 'sender', 'sender', '', 'sender', 'parent', 'parent', 'audience', 'sender' ] );
} );

test( 'what a page got follows if the place gives something else by now', async () => {
	let isDeep = true;
	const page = await open( {}, { [ `${ SALES } 0` ]: () => ( { of_area: [ rule( 4, isDeep ) ] } ) } );
	await page.edit( { sender: SALES } );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
	isDeep = false;
	await page.edit( { responsible: 3 } );
	assert.deepEqual( page.sent().audience, [ rule( 4, false ) ] );
	// Nor does a page nobody has touched say that it is for nobody.
	const other = await open( {}, { [ `${ SALES } 0` ]: { of_area: null } }, { only: SALES } );
	assert.deepEqual( other.sent(), { id: 7 } );
} );

test( 'what somebody has chosen stays, also if a place gives the same', async () => {
	const answers = { ...ANSWERS, [ `${ SUPPORT } 20` ]: { of_area: [ rule( 6 ) ], of_above: [ rule( 7 ) ] } };
	const page = await open( {}, answers );
	await page.edit( { sender: SALES } );
	await page.edit( { audience: [ rule( 4 ), rule( 9 ) ] } );
	await page.edit( { sender: SUPPORT } );
	await page.edit( { audience: [ rule( 4 ) ] } );
	await page.go( 'wp_block', 30 );
	await page.go( 'intrapress_page', 7 );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
	await page.change( 'Parent', '20' );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
	// Whoever takes over that of the page above has chosen it as well.
	await page.edit( { audience: [ rule( 7 ) ] } );
	await page.change( 'Parent', '0' );
	assert.deepEqual( page.sent().audience, [ rule( 7 ) ] );

	// Each of these goes over a place that gives the same as was chosen, and back.
	for ( const [ from, chosen, over, back ] of [
		[ { sender: SALES }, [ rule( 4, false ) ], { parent: 20 }, { parent: 0 } ],
		[ { sender: SALES }, [], { parent: 21 }, { parent: 0 } ],
		[ { sender: SUPPORT }, [ rule( 4 ) ], { sender: SALES }, { sender: SUPPORT } ],
	] ) {
		const other = await open( {}, answers );
		await other.edit( from );
		await other.edit( { audience: chosen } );
		await other.edit( over );
		assert.deepEqual( other.sent().audience, chosen );
		await other.edit( back );
		assert.deepEqual( other.sent().audience, chosen );
	}

	// The place it goes over has given it before.
	const known = await open( {}, answers );
	await known.edit( { sender: SALES } );
	await known.edit( { sender: SUPPORT } );
	await known.edit( { audience: [ rule( 4 ) ] } );
	await known.edit( { sender: SALES } );
	await known.edit( { sender: SUPPORT } );
	assert.deepEqual( known.sent().audience, [ rule( 4 ) ] );
	// If somebody takes their steps back, it is the one the place gave, and goes with it.
	await known.edit( { audience: [ rule( 6 ) ] } );
	await known.edit( { sender: SALES } );
	assert.deepEqual( known.sent().audience, [ rule( 4 ) ] );
	await known.edit( { sender: SUPPORT } );
	assert.deepEqual( known.sent().audience, [ rule( 6 ) ] );
} );

test( 'what a page got by itself from two places in a row follows as well', async () => {
	const page = await open( {}, { ...ANSWERS, [ `${ SALES } 20` ]: { of_area: [ rule( 4 ) ], of_above: [ rule( 4 ) ] } } );
	await page.edit( { sender: SALES } );
	await page.edit( { parent: 20 } );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent().audience, [ rule( 6 ) ] );
} );

test( 'what was emptied is also sent if the page is saved from a pattern or from another page', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	await page.edit( { audience: [] } );
	await page.change( 'Order', '0' );
	await page.change( 'Review date', '' );
	const address = '/intrapress/v1/info-pages/7';
	const expected = { id: 7, sender: SALES, audience: [], menu_order: 0, review_date: '' };
	assert.deepEqual( page.sent(), expected );
	await page.go( 'wp_block', 30 );
	assert.deepEqual( page.sent( '', { id: 7, sender: SALES }, address ), expected );
	await page.go( 'intrapress_page', 7 );
	await page.leave( 8 );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent( '', { id: 7, sender: SALES }, address ), expected );
	assert.deepEqual( page.sent(), { id: 8, sender: SUPPORT, audience: [ rule( 6 ) ] } );
	// Once it is stored, nothing is said for it any more: a colleague can have changed it since.
	await page.leave( 7 );
	await page.store();
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent(), { id: 7, sender: SUPPORT } );
} );

test( 'what was taken over with the button is chosen, also if the place gave it before', async () => {
	const page = await open( {}, { ...ANSWERS, [ `${ SALES } 20` ]: { of_area: [ rule( 4 ) ], of_above: [ rule( 4, false ) ], more_readers: 'More.' } } );
	await page.edit( { sender: SALES } );
	await page.edit( { parent: 20 } );
	await page.edit( { audience: [ rule( 9 ) ] } );
	await page.answer( ABOVE, TAKE );
	assert.deepEqual( page.sent().audience, [ rule( 4, false ) ] );
	await page.edit( { parent: 0 } );
	assert.deepEqual( page.sent().audience, [ rule( 4, false ) ] );
} );

test( 'a page that has its area by now keeps what somebody chooses, also if it once got the same', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	await page.store();
	await page.edit( { audience: [ rule( 9 ) ] } );
	await page.store();
	await page.edit( { audience: [ rule( 4 ) ] } );
	await page.change( 'Parent', '20' );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
} );

test( 'what a page got stays while a pattern is edited, also if the server is gone by then', async () => {
	const answers = { ...ANSWERS };
	const page = await open( {}, answers );
	await page.edit( { sender: SALES } );
	delete answers[ `${ SALES } 0` ];
	await page.go( 'wp_block', 30 );
	await page.go( 'intrapress_page', 7 );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
} );

test( 'what was emptied stays empty if the server has nothing for a while', async () => {
	let rules = [ rule( 4 ) ];
	const page = await open( {}, { ...ANSWERS, [ `${ SALES } 0` ]: () => ( { of_area: rules } ) } );
	await page.edit( { sender: SALES } );
	await page.edit( { audience: [] } );
	rules = null;
	await page.edit( { responsible: 3 } );
	rules = [ rule( 4 ) ];
	await page.edit( { responsible: 5 } );
	assert.deepEqual( page.sent().audience, [] );
	// The same over an area nobody may write to.
	rules = null;
	await page.edit( { sender: SUPPORT } );
	await page.edit( { sender: SALES } );
	rules = [ rule( 4 ) ];
	await page.edit( { responsible: 3 } );
	assert.deepEqual( page.sent().audience, [] );
} );

test( 'an audience a draft without an area has already does not come back after another one was chosen', async () => {
	const page = await open( { status: 'draft', audience: [ rule( 9 ) ] }, ANSWERS );
	await page.edit( { sender: SALES } );
	assert.equal( page.sent().audience, undefined );
	await page.edit( { audience: [ rule( 4 ) ] } );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent().audience, [ rule( 4 ) ] );
} );

test( 'a page is as it was after another one was edited in the same editor', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	await page.leave( 8 );
	assert.deepEqual( page.sent(), { id: 8 } );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent(), { id: 8, sender: SUPPORT, audience: [ rule( 6 ) ] } );
	await page.leave( 7 );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.sent().audience, [ rule( 6 ) ], 'It got the other one by itself.' );
	await page.edit( { audience: [] } );
	await page.change( 'Order', '0' );
	await page.change( 'Review date', '' );
	const before = page.sent();
	assert.deepEqual( [ before.audience, before.menu_order, before.review_date ], [ [], 0, '' ] );
	await page.leave( 8 );
	assert.deepEqual( page.sent(), { id: 8, sender: SUPPORT, audience: [ rule( 6 ) ] } );
	await page.leave( 7 );
	assert.deepEqual( page.sent(), before );
} );

test( 'an audience somebody has chosen does not follow', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	await page.edit( { audience: [ rule( 4 ), rule( 6 ) ] } );
	await page.change( 'Parent', '20' );
	assert.deepEqual( page.edits.audience, [ rule( 4 ), rule( 6 ) ] );
	assert.match( page.text(), /Audience of the page above: Department 4/ );
	await page.press( TAKE );
	assert.deepEqual( page.edits.audience, [ rule( 4, false ) ] );
	assert.equal( page.spoken.length, 1 );
	assert.deepEqual( page.focused, [ 'Take over an audience' ] );
	assert.doesNotMatch( page.text(), /Take over/ );

	const chosen = await open( { audience: [ rule( 9 ) ], status: 'draft' }, ANSWERS );
	await chosen.edit( { sender: SALES } );
	assert.equal( chosen.edits.audience, undefined );
} );

test( 'an audience somebody has emptied is sent as empty', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	await page.edit( { audience: [] } );
	assert.deepEqual( page.edits, { sender: SALES } );
	assert.deepEqual( page.sent(), { id: 7, sender: SALES, audience: [] } );
	assert.deepEqual( page.sent( '/autosaves' ), { id: 7, sender: SALES } );
	// Nor does anything else that is sent about the page say so.
	assert.deepEqual( page.sent( '', { id: 7, meta: { color: 'red' } } ), { id: 7, meta: { color: 'red' } } );
	assert.deepEqual( page.sent( '?_locale=user' ), { id: 7, sender: SALES, audience: [] } );
	assert.deepEqual( page.sent( '', { sender: SALES }, '/intrapress/v1/news/7' ), { sender: SALES } );
	assert.deepEqual( page.sent( '', { sender: SALES }, '/intrapress/v1/info-pages/17' ), { sender: SALES } );
	// What another plugin says itself stays.
	assert.deepEqual( page.sent( '', { sender: SALES, audience: [ rule( 9 ) ] } ), { sender: SALES, audience: [ rule( 9 ) ] } );
	// As long as the server has not answered, it has not been shown either.
	const silent = await open( {}, {} );
	await silent.edit( { sender: SALES } );
	assert.deepEqual( silent.sent(), { id: 7, sender: SALES } );
	assert.match( silent.text(), /could not be loaded. The page gets its audience when you save it/ );
	// One of their own is emptied, before there was an answer and after it.
	for ( const answers of [ {}, ANSWERS ] ) {
		const own = await open( {}, answers );
		await own.edit( { sender: SALES, audience: [ rule( 9 ) ] } );
		assert.doesNotMatch( own.text(), /gets its audience/ );
		await own.edit( { audience: [] } );
		await own.change( 'Parent', '20' );
		assert.deepEqual( own.sent(), { id: 7, sender: SALES, parent: 20, audience: [] } );
	}
} );

test( 'a page that has an area keeps its audience', async () => {
	const page = await open( { sender: SALES, audience: [ rule( 4 ) ], status: 'publish' }, ANSWERS );
	await page.change( 'Parent', '20' );
	await page.edit( { audience: [] } );
	assert.deepEqual( page.sent(), { id: 7, parent: 20, audience: [] } );
	const empty = await open( { sender: SALES, status: 'draft' }, ANSWERS );
	assert.deepEqual( empty.sent(), { id: 7 } );
	assert.match( empty.text(), /Audience the area gives: Department 4\n+.*Take over the audience of the area/ );
} );

test( 'with another area a page leaves the one above, and gets it back with the old one', async () => {
	const page = await open( { sender: SALES, audience: [ rule( 4 ) ], parent: 20, status: 'publish' }, ANSWERS, { staying: 'Prices stays.' } );
	assert.deepEqual( page.edits, {} );
	assert.doesNotMatch( page.text(), /Prices stays/ );
	await page.edit( { sender: SUPPORT } );
	assert.equal( page.edits.parent, 0 );
	assert.match( page.text(), /goes to the top there.*Prices stays/ );
	await page.edit( { sender: SALES } );
	assert.deepEqual( page.edits, {} );
	// The one that was chosen comes back as well, on both sides.
	await page.change( 'Parent', '21' );
	await page.edit( { sender: SUPPORT } );
	await page.change( 'Parent', '20' );
	await page.edit( { sender: SALES } );
	assert.deepEqual( page.edits, { parent: 21 } );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.edits, { sender: SUPPORT }, 'The one chosen there has the number that is stored.' );
	await page.change( 'Parent', '0' );
	// Once it is stored, the pages below have moved up already.
	await page.store();
	await page.edit( { sender: SALES } );
	assert.equal( page.edits.parent, undefined, 'Nothing is known of before.' );
	assert.match( page.text(), /goes to the top there/ );
	assert.doesNotMatch( page.text(), /Prices stays/ );
} );

test( 'what somebody types about a new page is sent, also if it is nothing', async () => {
	const page = await open( {}, ANSWERS );
	await page.edit( { sender: SALES } );
	assert.equal( page.field( 'Order' ).props.value, '' );
	await page.change( 'Order', '0' );
	await page.change( 'Review date', '' );
	assert.equal( page.field( 'Order' ).props.value, '0' );
	assert.equal( page.field( 'Review date' ).props.value, '' );
	assert.deepEqual( page.sent(), { id: 7, sender: SALES, audience: [ rule( 4 ) ], menu_order: 0, review_date: '' } );
	await page.change( 'Order', '' );
	await page.change( 'Review date', '2027-02-01' );
	assert.deepEqual( page.sent(), { id: 7, sender: SALES, audience: [ rule( 4 ) ], review_date: '2027-02-01' } );
	await page.store();
	assert.deepEqual( page.sent(), { id: 7 }, 'It is no longer new.' );
	assert.equal( page.field( 'Order' ).props.value, '0', 'Now it shows what is stored.' );
} );

test( 'after an undo the fields show what the page has', async () => {
	const page = await open( { sender: SALES, menu_order: 5, review_date: '2027-05-01', status: 'draft' }, ANSWERS );
	await page.change( 'Order', '' );
	await page.change( 'Review date', '' );
	assert.deepEqual( [ 'Order', 'Review date' ].map( ( label ) => page.field( label ).props.value ), [ '', '' ] );
	await page.edit( { menu_order: 5, review_date: '2027-05-01' } );
	assert.deepEqual( [ 'Order', 'Review date' ].map( ( label ) => page.field( label ).props.value ), [ '5', '2027-05-01' ] );
} );

test( 'a page that gets its first area keeps the one above it', async () => {
	const page = await open( { parent: 20, status: 'draft' }, ANSWERS );
	await page.edit( { sender: SALES } );
	assert.equal( page.edits.parent, undefined );
	assert.equal( page.field( 'Parent' ).props.value, '20' );
	assert.deepEqual( page.edits.audience, [ rule( 4, false ) ] );
} );

test( 'a page with several areas keeps the one above it until the server knows better', async () => {
	const page = await open( { sender: null, sender_names: [ 'Sales', 'Support' ], audience: [ rule( 4 ) ], parent: 20, status: 'draft' }, ANSWERS, { several: 'It stays if it fits.' } );
	assert.match( page.text(), /It stays if it fits\. Choose an area first/ );
	assert.deepEqual( page.edits, {} );
	await page.edit( { sender: SUPPORT } );
	assert.deepEqual( page.edits, { sender: SUPPORT }, 'A parent that is sent would be a choice.' );
	assert.match( page.text(), /It stays if it fits/ );
	assert.doesNotMatch( page.text(), /goes to the top there/ );
	await page.edit( { sender: SALES } );
	assert.deepEqual( page.edits, { sender: SALES } );
	await page.store( { sender_names: [] } );
	assert.doesNotMatch( page.text(), /It stays if it fits/ );
	// A page below it is not in the choice of its own area either, and says so.
	const below = await open( { sender: SALES, audience: [ rule( 4 ) ], parent: 30, status: 'publish' }, ANSWERS, { standing: 'It stands below “Tools”.' } );
	assert.match( below.text(), /It stands below “Tools”/ );
	assert.deepEqual( below.edits, {} );
	// Saving something else leaves it there. Once it has gone to the top, the sentence is over.
	await below.store( { title: 'New' } );
	assert.match( below.text(), /It stands below “Tools”/ );
	await below.store( { parent: 0 } );
	assert.doesNotMatch( below.text(), /It stands below/ );
	const moved = await open( { sender: SALES, audience: [ rule( 4 ) ], parent: 30, status: 'publish' }, ANSWERS, { standing: 'It stands below “Tools”.' } );
	await moved.store( { sender: 'organization', parent: 0 } );
	assert.doesNotMatch( moved.text(), /It stands below/, 'With another area it has left the place.' );
	// One that could not be read is not taken for several.
	const unknown = await open( { sender: null, sender_names: [], status: 'draft' }, ANSWERS );
	assert.equal( unknown.text(), '' );
} );

test( 'a page without an area says below which page it stands, and what another area does', async () => {
	const settings = { standing: 'It stands below “Tools”.' };
	const page = await open( { parent: 30, status: 'draft' }, ANSWERS, settings );
	assert.match( page.text(), /It stands below “Tools”. Choose an area first/ );
	assert.deepEqual( page.edits, {} );
	// The page above is of another area.
	await page.edit( { sender: SALES } );
	assert.match( page.text(), /It stands below “Tools”/ );
	assert.equal( page.field( 'Parent' ).props.value, '0' );
	await page.change( 'Parent', '20' );
	assert.doesNotMatch( page.text(), /It stands below/, 'Another one is chosen.' );
	await page.change( 'Parent', '0' );
	assert.doesNotMatch( page.text(), /It stands below/ );
	// One of the same area stands in the choice.
	const same = await open( { parent: 20, status: 'draft' }, ANSWERS, settings );
	await same.edit( { sender: SALES } );
	assert.doesNotMatch( same.text(), /It stands below/ );
	// With an area it is over, and it is not about another page in the same editor.
	await page.store( { parent: 30 } );
	assert.doesNotMatch( page.text(), /It stands below/ );
	await same.leave( 8, { sender: '', parent: 30 } );
	assert.doesNotMatch( same.text(), /It stands below/ );
} );

test( 'a person can be found and is there once', async () => {
	const page = await open( { sender: SALES, responsible: 9, responsible_name: 'Alex', status: 'publish' }, ANSWERS );
	assert.deepEqual( Array.from( page.field( 'Responsible person' ).props.options, ( { value } ) => value ), [ '9', '5' ] );
	await page.find( 'Responsible person', 'ki' );
	assert.deepEqual( Array.from( page.field( 'Responsible person' ).props.options, ( { label } ) => label ), [ 'Alex', 'Robin', 'Kim & Co (Sales & more)' ], 'Whoever starts soon as well, and nobody who has left.' );
	await page.change( 'Responsible person', '3' );
	assert.equal( page.edits.responsible, 3 );
	assert.ok( page.requests.some( ( { path } ) => path.includes( 'assignments' ) ) );
	const alone = await open( { sender: SALES }, ANSWERS, { canSearch: false } );
	await alone.find( 'Responsible person', 'ki' );
	assert.ok( ! alone.requests.some( ( { path } ) => path.includes( 'assignments' ) ) );
	const down = await open( { sender: SALES }, ANSWERS, { isDown: true } );
	await down.find( 'Responsible person', 'ki' );
	assert.match( down.text(), /Not today.*Not today/s, 'The pages above, and the people.' );
	assert.equal( down.field( 'Parent' ), undefined, 'It does not say that there is none.' );
} );

test( 'a search that is given up is over', async () => {
	const page = await open( { sender: SALES, status: 'draft' }, ANSWERS );
	await page.find( 'Responsible person', 'ki', true );
	assert.equal( page.field( 'Responsible person' ).props.isLoading, true );
	await page.find( 'Responsible person', '' );
	assert.equal( page.field( 'Responsible person' ).props.isLoading, false );
	const failed = await open( { sender: SALES, status: 'draft' }, ANSWERS, { isDown: true } );
	await failed.find( 'Responsible person', 'ki' );
	const errors = failed.text().match( /Not today/g ).length;
	await failed.find( 'Responsible person', '' );
	assert.equal( ( failed.text().match( /Not today/g ) || [] ).length, errors - 1 );
} );

test( 'whoever was chosen keeps their name', async () => {
	const page = await open( { sender: SALES, responsible: 9, responsible_name: 'Alex', status: 'draft' }, ANSWERS );
	const shown = () => {
		const { value, options } = page.field( 'Responsible person' ).props;
		return Array.from( options ).filter( ( option ) => option.value === value ).map( ( { label } ) => label );
	};
	await page.find( 'Responsible person', 'ki' );
	await page.change( 'Responsible person', '3' );
	await page.find( 'Responsible person', 'rob' );
	await page.change( 'Responsible person', '5' );
	// As after an undo.
	await page.edit( { responsible: 3 } );
	assert.deepEqual( shown(), [ 'Kim & Co (Sales & more)' ] );
	await page.go( 'wp_block', 30 );
	await page.go( 'intrapress_page', 7 );
	assert.deepEqual( shown(), [ 'Kim & Co (Sales & more)' ] );
} );

test( 'a page is due on the day itself', async () => {
	for ( const [ day, isDue ] of [ [ '2026-12-31', true ], [ '2027-01-01', false ] ] ) {
		const page = await open( { sender: SALES, review_date: day, status: 'publish' }, ANSWERS );
		assert.equal( page.text().includes( 'Due for review' ), isDue, day );
	}
} );

test( 'a person who does not belong to the audience is said at the field', async () => {
	const page = await open( { sender: SALES, status: 'publish', responsible: 5 }, { [ `${ SALES } 0` ]: ( { responsible } ) => ( { outsider: 3 === responsible ? 'Kim &amp; Co does not belong.' : '' } ) } );
	assert.doesNotMatch( page.text(), /does not belong/ );
	await page.find( 'Responsible person', 'ki' );
	await page.change( 'Responsible person', '3' );
	assert.match( page.text(), /Kim & Co does not belong/ );
	assert.deepEqual( page.spoken, [ 'Kim & Co does not belong.' ] );
	const stored = await open( { sender: SALES, status: 'publish', responsible: 3 }, { [ `${ SALES } 0` ]: { outsider: 'Kim does not belong.' } } );
	assert.match( stored.text(), /Kim does not belong/ );
	assert.deepEqual( stored.spoken, [], 'Nobody is interrupted when the editor opens.' );
} );

test( 'nothing is shown for a pattern in the same editor, and the page is as it was afterwards', async () => {
	const page = await open( {}, { ...ANSWERS, [ `${ SALES } 20` ]: compared } );
	await page.edit( { sender: SALES } );
	await page.change( 'Parent', '20' );
	await page.edit( { audience: [ rule( 6 ) ] } );
	assert.deepEqual( Object.keys( page.messages() ), [ ABOVE ] );
	await page.change( 'Order', '0' );
	await page.change( 'Review date', '' );
	const before = page.sent();
	assert.deepEqual( [ before.menu_order, before.review_date ], [ 0, '' ] );
	await page.go( 'wp_block', 30 );
	assert.equal( page.text(), '' );
	assert.deepEqual( page.messages(), {} );
	assert.deepEqual( page.sent(), { id: 30, ...page.edits } );
	await page.go( 'intrapress_page', 7 );
	assert.deepEqual( page.sent(), before );
	assert.deepEqual( Object.keys( page.messages() ), [ ABOVE ] );
	// Without an area nothing stands above it.
	await page.edit( { sender: '' } );
	assert.deepEqual( page.messages(), {} );
	await page.edit( { sender: SALES } );
	assert.deepEqual( Object.keys( page.messages() ), [ ABOVE ] );
	await page.answer( ABOVE, 'Leave it' );
	await page.edit( { audience: [] } );
	await page.go( 'wp_block', 30 );
	await page.go( 'intrapress_page', 7 );
	assert.equal( page.edits.audience, undefined, 'It was emptied, and stays so.' );
	await page.edit( { audience: [ rule( 6 ) ] } );
	assert.deepEqual( page.messages(), {}, 'It was left.' );
} );

test( 'nothing is offered if the audience could not be read', async () => {
	const page = await open( { sender: null, audience: null, status: 'publish' }, ANSWERS );
	assert.equal( page.text(), '' );
	assert.deepEqual( page.sent(), { id: 7 } );
} );

/**
 * Answers as the server does below a page for Sales: whoever else can read the page is named.
 *
 * @param {Object} data What was asked.
 * @return {Object} Answer.
 */
const compared = ( { audience } ) => {
	const others = audience.filter( ( { department } ) => 4 !== department ).map( ( { label } ) => label );
	return { of_area: [ rule( 4 ) ], of_above: [ rule( 4 ) ], more_readers: others.length ? `Not above: ${ others.join( '; ' ) } &amp; more.` : '' };
};
const STORED = { sender: SALES, parent: 20, audience: [ rule( 4 ) ], status: 'publish' };

test( 'more readers than above are said as soon as it is so', async () => {
	const page = await open( STORED, { [ `${ SALES } 20` ]: compared } );
	assert.deepEqual( page.messages(), {} );
	assert.equal( page.isChecked(), false );
	await page.edit( { audience: [ rule( 4 ), rule( 6 ) ] } );
	assert.deepEqual( page.messages(), { [ ABOVE ]: [ 'Not above: Department 6 & more.', TAKE, 'Leave it' ] } );
	assert.equal( page.text().split( 'Not above: Department 6 & more.' ).length, 3, 'The panel says it as well, and the check before publishing.' );
	assert.equal( page.isChecked(), true );
	// Saving does not close it.
	await page.store();
	assert.deepEqual( Object.keys( page.messages() ), [ ABOVE ] );
	await page.answer( ABOVE, TAKE );
	assert.deepEqual( page.edits.audience, [ rule( 4 ) ] );
	assert.deepEqual( page.messages(), {} );
	assert.equal( page.spoken.length, 1 );
	assert.equal( page.isChecked(), false );
} );

test( 'the check before publishing keeps the focus after the audience was taken over', async () => {
	const page = await open( { ...STORED, status: 'draft' }, { [ `${ SALES } 20` ]: compared } );
	await page.edit( { audience: [ rule( 6 ) ] } );
	await page.press( TAKE, true );
	assert.deepEqual( page.edits, {} );
	assert.deepEqual( page.focused, [ 'Compared with the pages above and below' ] );
	assert.equal( page.isChecked(), true );
	assert.match( page.text(), /The audience was taken over\./ );
	await page.edit( { audience: [ rule( 9 ) ] } );
	assert.doesNotMatch( page.text(), /The audience was taken over\./ );
} );

test( 'if the comparison fails, nothing old stays on the screen', async () => {
	let isDown = false;
	const page = await open( STORED, { [ `${ SALES } 20` ]: ( data ) => {
		if ( isDown ) {
			throw new Error( 'Not today.' );
		}
		return compared( data );
	} } );
	await page.edit( { audience: [ rule( 6 ) ] } );
	assert.deepEqual( Object.keys( page.messages() ), [ ABOVE ] );
	isDown = true;
	await page.edit( { audience: [ rule( 9 ) ] } );
	assert.deepEqual( page.messages(), {} );
	assert.match( page.text(), /could not be loaded\./ );
	assert.doesNotMatch( page.text(), /gets its audience|Not above/ );

	// If it was the first one, the next answer still is about what is stored.
	const other = await open( { ...STORED, audience: [ rule( 6 ) ] }, { [ `${ SALES } 20` ]: ( data ) => {
		if ( isDown ) {
			throw new Error( 'Not today.' );
		}
		return compared( data );
	} } );
	isDown = false;
	await other.edit( { responsible: 5 } );
	assert.match( other.text(), /Not above/ );
	assert.deepEqual( other.messages(), {} );
} );

test( 'a page that is out cannot take over that it is for nobody', async () => {
	for ( const [ status, isOffered ] of [ [ 'publish', false ], [ 'draft', true ] ] ) {
		const page = await open( { ...STORED, parent: 21, status }, ANSWERS );
		assert.equal( page.text().includes( TAKE ), isOffered, status );
	}
} );

test( 'what somebody leaves is not said again, but another one is', async () => {
	const page = await open( STORED, { [ `${ SALES } 20` ]: compared } );
	await page.edit( { audience: [ rule( 6 ) ] } );
	await page.answer( ABOVE, 'Leave it' );
	assert.deepEqual( page.messages(), {} );
	assert.match( page.text(), /Not above: Department 6/, 'It stays in the panel.' );
	await page.edit( { audience: [ rule( 6 ), rule( 9 ) ] } );
	assert.match( page.messages()[ ABOVE ][ 0 ], /Department 9/ );
	await page.edit( { audience: [ rule( 6 ) ] } );
	assert.deepEqual( page.messages(), {} );
} );

test( 'what is stored like that is not said when the editor opens', async () => {
	const page = await open( { ...STORED, audience: [ rule( 6 ) ] }, { [ `${ SALES } 20` ]: compared } );
	assert.deepEqual( page.messages(), {} );
	assert.match( page.text(), /Not above: Department 6/ );
	await page.edit( { audience: [ rule( 9 ) ] } );
	assert.deepEqual( Object.keys( page.messages() ), [ ABOVE ] );
} );

test( 'without a right to write to them nothing can be taken over', async () => {
	const page = await open( STORED, { [ `${ SALES } 20` ]: ( data ) => ( { ...compared( data ), of_above: null } ) } );
	await page.edit( { audience: [ rule( 6 ) ] } );
	assert.deepEqual( page.messages()[ ABOVE ].slice( 1 ), [ 'Leave it' ] );
} );

test( 'a page above that is not known is said once', async () => {
	const unknown = { [ `${ SALES } 20` ]: { of_area: [ rule( 4 ) ], is_above_known: false } };
	const page = await open( STORED, unknown );
	assert.match( page.text(), /nothing is said here/ );
	assert.doesNotMatch( page.text(), /A new page gets/ );
	assert.deepEqual( page.messages(), {} );
	const fresh = await open( { parent: 20 }, unknown );
	await fresh.edit( { sender: SALES } );
	assert.doesNotMatch( fresh.text(), /nothing is said here/ );
	assert.match( fresh.text(), /A new page gets that of its area/ );
} );

test( 'pages below with more readers are named with their editor', async () => {
	const names = [ 'One &amp; two', 'Three', 'Four', 'Five', 'Six', 'Seven' ];
	const below = names.map( ( title, index ) => ( { id: index + 30, title, link: `/${ index + 30 }` } ) );
	const page = await open( STORED, { [ `${ SALES } 20` ]: ( { audience } ) => ( { below: 6 === audience[ 0 ].department ? below : below.slice( 0, 1 ) } ) } );
	assert.deepEqual( page.messages(), {} );
	assert.match( page.text(), /1 page directly below.*\n+One & two/ );
	await page.edit( { audience: [ rule( 6 ) ] } );
	assert.deepEqual( page.messages()[ BELOW ], [ '6 pages directly below this one reach people who do not see this one.', 'One & two /30', 'Three /31', 'Four /32', 'Five /33', 'Six /34' ] );
	assert.match( page.text(), /Seven/, 'The panel has all of them.' );
	assert.equal( page.isChecked(), true );
} );
