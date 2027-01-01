/**
 * Panel of the block editor that says where an info page stands, who is responsible for it and when it is due for review.
 *
 * It works without a build step, with the packages WordPress loads. What depends on the area comes from `Info_Page_Editor_Controller`. It is a help and no check: what is
 * missing is said when the page is published, and a new page gets it from the server also without this script.
 *
 * @package IntraPress
 * @since 0.1.0
 */
( function ( wp, settings ) {
	'use strict';

	const { __, _n, sprintf } = wp.i18n;
	const { createElement: el, Fragment, useEffect, useRef, useState } = wp.element;
	const { useDispatch, useSelect } = wp.data;
	const { speak } = wp.a11y;
	const { decodeEntities } = wp.htmlEntities;
	const { Button, ComboboxControl, ExternalLink, Flex, Notice, Spinner, TextControl } = wp.components;
	const { PluginDocumentSettingPanel, PluginPrePublishPanel } = wp.editor;

	/**
	 * Number of pages below that a message links to. The panel has all of them.
	 *
	 * @type {number}
	 */
	const LINKED = 5;

	/**
	 * What the panel has to know of the page that is open. The panel itself goes and comes back if somebody edits a pattern, a template or another page in between.
	 *
	 * - `opened`, `openedBelow`: area it had when the editor was opened, and the page above it
	 * - `area`, `stored`: area that is chosen, and the one that is stored
	 * - `above`: pages above that were chosen, by the area
	 * - `place`: area and page above it has now
	 * - `gave`: rules it got by itself, by such a place
	 * - `own`: rules somebody has chosen, as a text, with which it came to its place
	 * - `had`: whether it has rules or has had some since it came to its place
	 * - `said`: what somebody has said about a new page although it is what is stored: nobody, no day, the number 0. The editor would not send it, and the server would take it for nothing said
	 * - `typed`: order and review date as they were typed
	 * - `people`: people who were chosen
	 * - `left`: what somebody has left, by the ID of the message
	 *
	 * @type {Object}
	 */
	let known = {};

	/**
	 * The same of all pages that were open in this editor, by their ID.
	 *
	 * @type {Object}
	 */
	const pages = {};

	// On its way to the server, since the editor has no filter if it saves the page together with something else, such as a pattern that is open instead. An autosave has another address.
	wp.apiFetch.use( ( options, next ) => {
		const [ , id ] = /\/info-pages\/(\d+)(?:\?|$)/.exec( options.path ) || [];
		const isSaved = pages[ id ] && options.data && options.data.sender;

		return next( isSaved ? { ...options, data: { ...pages[ id ].said, ...options.data } } : options );
	} );

	/**
	 * Returns what makes an audience another one, without its texts and its order.
	 *
	 * @param {Array} rules Rules in the form of the REST API.
	 * @return {string} Text to compare.
	 */
	function key( rules ) {
		return rules
			.map( ( rule ) => [ rule.type, rule.department, rule.department && rule.sub_departments ? 1 : 0, rule.location, rule.region, rule.position, rule.committee ].map( ( value ) => String( value || 0 ) ).join( ' ' ) )
			.sort()
			.join( '|' );
	}

	/**
	 * Returns the number that was typed.
	 *
	 * @param {string} text Text.
	 * @return {number} Number, 0 for none.
	 */
	function numberOf( text ) {
		return Number.parseInt( text, 10 ) || 0;
	}

	/**
	 * Loads the pages a page can stand below.
	 *
	 * @param {string} area Key of the area, or empty.
	 * @param {number} id   ID of the page.
	 * @return {{places: Array|null, error: string}} No places while they are loaded.
	 */
	function usePlaces( area, id ) {
		const [ answer, setAnswer ] = useState( { places: null, error: '' } );
		useEffect( () => {
			let isCurrent = true;
			setAnswer( { places: null, error: '' } );
			if ( area ) {
				wp.apiFetch( { path: `/intrapress/v1/info-page-places?area=${ encodeURIComponent( area ) }&page=${ id }` } )
					.then( ( places ) => ( { places, error: '' } ), ( error ) => ( { places: [], error: error.message || __( 'Please try again.', 'intrapress' ) } ) )
					.then( ( result ) => isCurrent && setAnswer( result ) );
			}

			return () => {
				isCurrent = false;
			};
		}, [ area, id ] );

		return answer;
	}

	/**
	 * Asks whose audience the page can take over, a moment after the last change.
	 *
	 * @param {Object} asked Area, page, page above, audience and responsible person.
	 * @return {{answer: Object|null, hasFailed: boolean}} No answer while there is none for this place.
	 */
	function useAudiences( asked ) {
		const { area, parent } = asked;
		const [ result, setResult ] = useState( null );
		useEffect( () => {
			if ( ! area ) {
				setResult( null );
				return undefined;
			}
			let isCurrent = true;
			const timer = setTimeout( () => {
				wp.apiFetch( { path: '/intrapress/v1/info-page-audience', method: 'POST', data: asked } )
					.then( ( answer ) => ( { answer, hasFailed: false, area, parent } ), () => ( { answer: null, hasFailed: true, area, parent } ) )
					.then( ( next ) => isCurrent && setResult( next ) );
			}, 200 );

			return () => {
				isCurrent = false;
				clearTimeout( timer );
			};
			// They are compared by what they say, since the editor makes new lists with every change of the content.
		}, [ JSON.stringify( asked ) ] );

		return result && result.area === area && result.parent === parent ? result : { answer: null, hasFailed: false };
	}

	/**
	 * Finds people by their name, among those whose assignments whoever is logged in sees. Nobody else can be chosen.
	 *
	 * @param {string} search What was typed.
	 * @return {{people: Array, isLoading: boolean, error: string}} People, each with `id`, `name` and `work`, which tells two with the same name apart.
	 */
	function usePeople( search ) {
		const [ found, setFound ] = useState( { people: [], isLoading: false, error: '' } );
		useEffect( () => {
			if ( ! settings.canSearch || ! search.trim() ) {
				// The answer of a search that is running does not count any more.
				setFound( ( { people } ) => ( { people, isLoading: false, error: '' } ) );
				return undefined;
			}
			let isCurrent = true;
			setFound( ( { people } ) => ( { people, isLoading: true, error: '' } ) );
			const nameOf = ( item, kind ) => ( ( ( item._embedded || {} )[ `https://api.w.org/${ kind }` ] || [] )[ 0 ] || {} ).name || '';
			const timer = setTimeout( () => {
				wp.apiFetch( { path: `/intrapress/v1/assignments?per_page=50&_embed=1&search=${ encodeURIComponent( search.trim() ) }` } )
					.then(
						( items ) => ( {
							// Whoever starts next week can be responsible from then on.
							people: items.filter( ( { status } ) => 'ended' !== status ).map( ( item ) => ( {
								id: item.user,
								name: item.user_name,
								work: [ nameOf( item, 'department' ), nameOf( item, 'location' ) ].filter( Boolean ).map( decodeEntities ).join( settings.separator ),
							} ) ),
							isLoading: false,
							error: '',
						} ),
						( error ) => ( { people: [], isLoading: false, error: error.message || __( 'Please try again.', 'intrapress' ) } )
					)
					.then( ( next ) => isCurrent && setFound( next ) );
			}, 300 );

			return () => {
				isCurrent = false;
				clearTimeout( timer );
			};
		}, [ search ] );

		return found;
	}

	/**
	 * Shows the page above, and what becomes of the page and those below it if it gets another area.
	 *
	 * @param {Object}   props            Properties.
	 * @param {string}   props.area       Key of the area, or empty.
	 * @param {boolean}  props.isAnother  Whether the page has another area so far.
	 * @param {string}   props.standing   Below which page it stands if the choice does not show that, and what another area does to that.
	 * @param {string}   props.staying    What becomes of the pages below it then.
	 * @param {string}   props.several    What becomes of the tree if one of several areas is chosen, or empty if it has one.
	 * @param {number}   props.id         ID of the page.
	 * @param {number}   props.parent     ID of the page above.
	 * @param {Function} props.choose     Gets the ID of another one.
	 * @return {Object} Element.
	 */
	function Above( { area, isAnother, standing, staying, several, id, parent, choose } ) {
		const { places, error } = usePlaces( area, id );
		if ( ! area ) {
			return el( 'p', { style: { margin: 0 } }, [ standing, several, __( 'Choose an area first. Then you can choose a page of it that stands above.', 'intrapress' ) ].filter( Boolean ).join( ' ' ) );
		}
		if ( ! places ) {
			return el( 'div', null, el( Spinner ) );
		}
		if ( error ) {
			// Not a choice without pages: the page keeps the one above it.
			return el( Notice, { status: 'error', isDismissible: false }, error );
		}
		const isThere = places.some( ( place ) => place.id === parent );

		return el(
			Flex,
			{ direction: 'column', gap: 2, align: 'stretch' },
			el( ComboboxControl, {
				label: __( 'Parent', 'intrapress' ),
				help: __( 'A page of the same area.', 'intrapress' ),
				value: String( isThere ? parent : 0 ),
				options: [
					{ value: '0', label: __( 'None, it stands at the top level', 'intrapress' ) },
					...places.map( ( place ) => ( { value: String( place.id ), label: decodeEntities( place.path ) } ) ),
				],
				onChange: ( value ) => choose( Number( value ) || 0 ),
				allowReset: false,
				__next40pxDefaultSize: true,
				__nextHasNoMarginBottom: true,
			} ),
			// The page above belongs to another area, so it is not among the pages to choose from.
			standing && ! isThere && el( Notice, { status: 'warning', isDismissible: false }, standing ),
			several && el( Notice, { status: 'warning', isDismissible: false }, several ),
			isAnother && el(
				Notice,
				{ status: 'warning', isDismissible: false },
				[ __( 'With another area the page goes to the top there, unless you choose a page above.', 'intrapress' ), staying ].filter( Boolean ).join( ' ' )
			)
		);
	}

	/**
	 * Returns the text of an audience.
	 *
	 * @param {Array} rules Rules.
	 * @return {string} Text.
	 */
	function textOf( rules ) {
		return rules.map( ( rule ) => decodeEntities( rule.label ) ).join( '; ' ) || __( 'Nobody', 'intrapress' );
	}

	/**
	 * Returns the label of a button, which is the same everywhere.
	 *
	 * @return {string} Label.
	 */
	function takeAbove() {
		return __( 'Take over the audience of the page above', 'intrapress' );
	}

	/**
	 * Says that pages below have more readers.
	 *
	 * @param {number} count Number of pages.
	 * @return {string} Sentence.
	 */
	function belowText( count ) {
		/* translators: %s: number of pages. */
		return sprintf( _n( '%s page directly below this one reaches people who do not see this one.', '%s pages directly below this one reach people who do not see this one.', count, 'intrapress' ), count );
	}

	/**
	 * Shows a message of the editor as soon as something is so that was not so before. What was stored like that when the editor was opened, and what somebody has left, is not said again.
	 *
	 * @param {string}      id       ID of the message.
	 * @param {string|null} about    What it is about, empty if there is nothing to say, null while that is not known yet, or undefined if it will not be known.
	 * @param {boolean}     isStored Whether it is about what is stored.
	 * @param {Function}    make     Returns text and buttons. It gets a function that closes the message for good.
	 */
	function useMessage( id, about, isStored, make ) {
		const { createWarningNotice, removeNotice } = useDispatch( 'core/notices' );
		useEffect( () => {
			if ( null === about ) {
				return;
			}
			if ( undefined === about ) {
				removeNotice( id );
				return;
			}
			const left = known.left[ id ] || ( isStored ? [ about ] : [] );
			known.left[ id ] = left;
			if ( ! about || left.includes( about ) ) {
				removeNotice( id );
				return;
			}
			const { text, actions } = make( () => {
				left.push( about );
				removeNotice( id );
			} );
			createWarningNotice( text, { id, actions } );
		}, [ about ] );
		// It is not about a pattern that is edited in the same editor.
		useEffect( () => () => removeNotice( id ), [] );
	}

	/**
	 * Says who sees this page and not the one above it, and which pages below it have more readers.
	 *
	 * @param {Object} props        Properties.
	 * @param {Object} props.answer What the server says about the page.
	 * @return {Object} Element.
	 */
	function Readers( { answer } ) {
		return el(
			Fragment,
			null,
			answer.more_readers && el( 'p', { style: { margin: 0 } }, decodeEntities( answer.more_readers ) ),
			answer.below.length > 0 && el(
				'div',
				null,
				el( 'p', { style: { margin: 0 } }, belowText( answer.below.length ) ),
				el( 'ul', { style: { margin: '8px 0 0' } }, answer.below.map( ( { id, title, link } ) => el( 'li', { key: id }, el( ExternalLink, { href: link }, decodeEntities( title ) ) ) ) )
			)
		);
	}

	/**
	 * Offers the audience of the page above, or that of the area if there is none, if the page has another one.
	 *
	 * @param {Object}     props          Properties.
	 * @param {Object}     props.answer   What can be taken over.
	 * @param {Array|null} props.above    Rules of the page above that can be taken over, or null.
	 * @param {Array}      props.audience Rules the page has.
	 * @param {boolean}    props.isNew    Whether the page has no area yet.
	 * @param {Array|null} props.coming   Rules the page gets with the first change, or null.
	 * @param {Function}   props.take     Gets the rules to take over.
	 * @return {Object} Element.
	 */
	function Offers( { answer, above, audience, isNew, coming, take } ) {
		const group = useRef( null );
		const offer = ( rules, text, label ) =>
			! coming && rules && key( rules ) !== key( audience ) && el(
				'div',
				null,
				el( 'p', { style: { margin: 0 } }, sprintf( text, textOf( rules ) ) ),
				el(
					Button,
					{
						variant: 'link',
						onClick: () => {
							take( rules );
							// The button is gone then.
							group.current.focus();
						},
					},
					label
				)
			);

		return el(
			'div',
			{ ref: group, tabIndex: -1, role: 'group', 'aria-label': __( 'Take over an audience', 'intrapress' ) },
			el(
				Flex,
				{ direction: 'column', gap: 2, align: 'stretch' },
				/* translators: %s: rules of an audience, such as "Sales, Hamburg". */
				coming && el( 'p', { style: { margin: 0 } }, sprintf( __( 'As soon as you change something, the page gets this audience: %s', 'intrapress' ), textOf( coming ) ) ),
				! answer.is_above_known && el(
					'p',
					{ style: { margin: 0 } },
					isNew ? __( 'You may not edit the page above, so you do not see its whole audience. A new page gets that of its area.', 'intrapress' ) : __( 'You may not edit the page above, so nothing is said here about whether this page has more readers.', 'intrapress' )
				),
				! coming && el( Readers, { answer } ),
				/* translators: %s: rules of an audience, such as "Sales, Hamburg". */
				offer( above, __( 'Audience of the page above: %s', 'intrapress' ), takeAbove() ),
				/* translators: %s: rules of an audience, such as "Sales, Hamburg". */
				! answer.of_above && offer( answer.of_area, __( 'Audience the area gives: %s', 'intrapress' ), __( 'Take over the audience of the area', 'intrapress' ) )
			)
		);
	}

	/**
	 * Shows what whoever publishes should see once more, and lets them take over the audience of the page above.
	 *
	 * @param {Object}   props         Properties.
	 * @param {Object}   props.answer  What the server says about the page.
	 * @param {boolean}  props.isTaken Whether it was taken over here.
	 * @param {boolean}  props.canTake Whether it can be.
	 * @param {Function} props.take    Takes it over.
	 * @return {Object} Element.
	 */
	function Check( { answer, isTaken, canTake, take } ) {
		const group = useRef( null );

		return el(
			'div',
			{ ref: group, tabIndex: -1, role: 'group', 'aria-label': __( 'Compared with the pages above and below', 'intrapress' ) },
			el(
				Flex,
				{ direction: 'column', gap: 2, align: 'stretch' },
				answer && el( Readers, { answer } ),
				isTaken && el( 'p', { style: { margin: 0 } }, __( 'The audience was taken over.', 'intrapress' ) ),
				canTake && el(
					'div',
					null,
					el(
						Button,
						{
							variant: 'link',
							onClick: () => {
								take();
								// The button is gone then.
								group.current.focus();
							},
						},
						takeAbove()
					)
				)
			)
		);
	}

	/**
	 * Shows who is responsible.
	 *
	 * @param {Object}   props          Properties.
	 * @param {number}   props.id       ID of the account, 0 for nobody.
	 * @param {string}   props.name     Name of whoever is stored.
	 * @param {number}   props.stored   ID of whoever is stored.
	 * @param {string}   props.outsider Sentence if they do not belong to the audience.
	 * @param {Array}    props.chosen   People who were chosen before.
	 * @param {Function} props.choose   Gets another person.
	 * @return {Object} Element.
	 */
	function Person( { id, name, stored, outsider, chosen, choose } ) {
		const [ search, setSearch ] = useState( '' );
		const { people: found, isLoading, error } = usePeople( search );
		const people = [ stored && { id: stored, name, work: '' }, settings.me.id && settings.me, ...chosen, ...found ].filter( Boolean );
		const shown = people.filter( ( person, index ) => people.findIndex( ( other ) => other.id === person.id ) === index );
		/* translators: 1: name of a person, 2: where they work, such as "Sales, Hamburg". */
		const withWork = __( '%1$s (%2$s)', 'intrapress' );
		const field = el( ComboboxControl, {
			label: __( 'Responsible person', 'intrapress' ),
			help: withHint( outsider, [
				__( 'Readers see the name, so they know whom to tell about a mistake. It gives no right.', 'intrapress' ),
				settings.canSearch && __( 'Type a name to find somebody else.', 'intrapress' ),
			].filter( Boolean ).join( ' ' ) ),
			value: id ? String( id ) : null,
			options: shown.map( ( person ) => ( { value: String( person.id ), label: person.work ? sprintf( withWork, decodeEntities( person.name ), person.work ) : decodeEntities( person.name ) } ) ),
			isLoading,
			onFilterValueChange: setSearch,
			onChange: ( value ) => {
				const person = shown.find( ( other ) => String( other.id ) === value );
				if ( person ) {
					choose( person );
				}
			},
			allowReset: false,
			__next40pxDefaultSize: true,
			__nextHasNoMarginBottom: true,
		} );

		return el( Flex, { direction: 'column', gap: 2, align: 'stretch' }, field, error && el( Notice, { status: 'error', isDismissible: false }, error ) );
	}

	/**
	 * Puts what to look at in front of the explanation of a field, so that a screen reader reads both with it.
	 *
	 * @param {string} hint What to look at, or empty.
	 * @param {string} help Explanation.
	 * @return {Object|string} Element or text.
	 */
	function withHint( hint, help ) {
		return hint ? el( Fragment, null, el( 'strong', null, hint ), ' ', help ) : help;
	}

	/**
	 * Shows the panel of a page.
	 *
	 * @return {Object|null} Element.
	 */
	function InfoPagePanel() {
		const page = useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			const now = ( name ) => editor.getEditedPostAttribute( name );
			const stored = ( name ) => editor.getCurrentPostAttribute( name );

			return {
				id: editor.getCurrentPostId(),
				area: now( 'sender' ),
				storedArea: stored( 'sender' ),
				isSeveral: null === stored( 'sender' ) && ( stored( 'sender_names' ) || [] ).length > 1,
				storedAudience: stored( 'audience' ) || [],
				parent: now( 'parent' ) || 0,
				storedParent: stored( 'parent' ) || 0,
				order: now( 'menu_order' ) || 0,
				storedOrder: stored( 'menu_order' ) || 0,
				audience: now( 'audience' ),
				responsible: now( 'responsible' ) || 0,
				storedResponsible: stored( 'responsible' ) || 0,
				name: stored( 'responsible_name' ) || '',
				review: now( 'review_date' ) || '',
				storedReview: stored( 'review_date' ) || '',
				isUnsaved: editor.isEditedPostNew(),
				isUntouched: editor.isCleanNewPost(),
				isOut: [ 'publish', 'future', 'private' ].includes( stored( 'status' ) ),
			};
		}, [] );
		const { editPost } = useDispatch( 'core/editor' );
		const isNew = '' === page.storedArea;
		// The panel for the audience stores the only area somebody has with the first change.
		const area = page.area || ( page.isUnsaved ? settings.only : '' );
		pages[ page.id ] = pages[ page.id ] || { opened: page.storedArea, openedBelow: page.storedParent, area, stored: page.storedArea, above: {}, place: '', gave: {}, own: null, had: false, said: {}, typed: {}, people: [], left: {} };
		known = pages[ page.id ];
		// What was typed, as long as it is not stored: an empty field is not the same as one nobody has touched. After an undo it is not what the page has.
		const [ typed, setTyped ] = useState( known.typed );
		const stored = { order: `${ page.storedOrder } ${ page.storedArea }`, day: `${ page.storedReview } ${ page.storedArea }` };
		const typedText = ( name ) => ( typed[ name ] && typed[ name ].stored === stored[ name ] ? typed[ name ].text : null );
		const type = ( name, text ) => {
			known.typed = { ...known.typed, [ name ]: { text, stored: stored[ name ] } };
			setTyped( known.typed );
		};
		const order = null !== typedText( 'order' ) && numberOf( typedText( 'order' ) ) === page.order ? typedText( 'order' ) : null;
		const day = typedText( 'day' ) === page.review ? page.review : null;

		const audience = Array.isArray( page.audience ) ? page.audience : [];
		const responsible = page.responsible || ( isNew ? settings.me.id : 0 );
		const review = null !== day ? day : page.review || ( isNew ? settings.firstReview : '' );
		const { answer, hasFailed } = useAudiences( { area, page: page.id, parent: page.parent, audience, responsible } );
		known.had = known.had || audience.length > 0;

		// A page of the old area cannot stay above it. What was chosen comes back with the area. With its first area a page keeps the one above it, as the server does if it fits.
		useEffect( () => {
			if ( known.stored !== page.storedArea ) {
				known.stored = page.storedArea;
				known.above = {};
			}
			if ( known.area !== area ) {
				known.above[ known.area ] = page.parent;
				known.area = area;
				editPost( { parent: known.above[ area ] ?? ( isNew || page.isSeveral || area === page.storedArea ? page.storedParent : 0 ) }, { undoIgnore: true } );
			}
		}, [ area, page.storedArea ] );

		// What a new page got by itself goes with the place it got it for. Whoever saves before the answer for the next one leaves it to the server.
		const place = `${ area } ${ page.parent }`;
		// Whoever has emptied one means nobody.
		const isGiven = () => {
			const gave = known.gave[ known.place ];

			return ! known.had || ( !! gave && key( gave ) === key( audience ) && known.own !== key( audience ) );
		};
		useEffect( () => {
			if ( known.place === place ) {
				return;
			}
			const isLeft = isNew && isGiven();
			known.place = place;
			// What somebody has chosen is still their choice if this place gives the same.
			known.own = isLeft ? null : key( audience );
			if ( isLeft && audience.length ) {
				editPost( { audience: page.storedAudience }, { undoIgnore: true } );
			}
			known.had = known.had && ! isLeft;
		}, [ place ] );

		// The audience of a new page follows area and page above until somebody chooses another one. One nobody has touched stays as it is.
		const given = answer && ( answer.of_above || answer.of_area || [] );
		useEffect( () => {
			if ( ! isNew || page.isUntouched || ! given ) {
				return;
			}
			if ( ! isGiven() ) {
				return;
			}
			known.gave[ place ] = given;
			if ( key( audience ) !== key( given ) ) {
				editPost( { audience: given }, { undoIgnore: true } );
			}
		}, [ isNew, page.isUntouched, given && key( given ) ] );

		useEffect( () => {
			known.said = isNew && {
				...( ( known.had || ( given && ! given.length ) ) && ! audience.length && { audience: [] } ),
				...( order && ! page.order && { menu_order: 0 } ),
				...( '' === day && { review_date: '' } ),
			};
		} );

		const take = ( rules ) => {
			// It is a choice, also if this place has given the same before.
			known.own = key( rules );
			editPost( { audience: rules } );
			speak( __( 'The audience was taken over. It is stored when you save.', 'intrapress' ) );
		};
		const isStored = area === page.storedArea && page.parent === page.storedParent && key( audience ) === key( page.storedAudience );
		// One that is out needs an audience, so nobody can take over that it is for nobody.
		const offered = answer && answer.of_above && ( answer.of_above.length || ! page.isOut ) ? answer.of_above : null;
		// The button of a message that is open takes what is offered now.
		const latest = useRef( null );
		latest.current = offered;
		const about = ( text ) => ( hasFailed || ! area ? undefined : answer && text( answer ) );
		useMessage( 'intrapress-more-readers', about( ( { more_readers: text } ) => text ), isStored, ( leave ) => ( {
			text: decodeEntities( answer.more_readers ),
			actions: [
				offered && {
					label: takeAbove(),
					onClick: () => latest.current && take( latest.current ),
				},
				{ label: __( 'Leave it', 'intrapress' ), onClick: leave },
			].filter( Boolean ),
		} ) );
		useMessage( 'intrapress-more-readers-below', about( ( { below } ) => below.map( ( { id } ) => id ).join( ' ' ) ), isStored, () => ( {
			text: belowText( answer.below.length ),
			actions: answer.below.slice( 0, LINKED ).map( ( { title, link } ) => ( { label: decodeEntities( title ), url: link } ) ),
		} ) );

		// It stands with the field, which has the focus if somebody has just chosen the person.
		const outsider = answer ? decodeEntities( answer.outsider ) : '';
		const isChanged = ! isStored || responsible !== page.storedResponsible;
		useEffect( () => {
			if ( outsider && isChanged ) {
				speak( outsider );
			}
		}, [ outsider ] );
		// The rules that were taken over in the check before publishing. As long as the page has them, the check stays: it has the focus.
		const [ taken, setTaken ] = useState( null );
		const isTaken = taken === key( audience );

		if ( ( null === page.area && ! page.isSeveral ) || null === page.audience ) {
			// The panel for the audience says that it could not be read.
			return null;
		}

		// Whoever publishes sees it once more.
		const check = ( isTaken || ( answer && ( answer.more_readers || answer.below.length > 0 ) ) ) && el(
			PluginPrePublishPanel,
			{ title: __( 'Compared with the pages above and below', 'intrapress' ), initialOpen: true, icon: false },
			el( Check, {
				answer,
				isTaken,
				canTake: ! isTaken && !! answer.more_readers && !! offered,
				take: () => {
					setTaken( key( offered ) );
					take( offered );
				},
			} )
		);

		const panel = el(
			PluginDocumentSettingPanel,
			{ name: 'info-page', title: __( 'Place and responsibility', 'intrapress' ) },
			el(
				Flex,
				{ direction: 'column', gap: 4, align: 'stretch' },
				el( Above, {
					area,
					several: page.isSeveral ? settings.several : '',
					isAnother: ! isNew && ! page.isSeveral && area !== page.storedArea,
					// It is about the place the page had then, and another area can have taken it away from there.
					standing: settings.id === page.id && known.opened === page.storedArea && [ page.parent, page.storedParent ].every( ( parent ) => parent === known.openedBelow ) ? settings.standing : '',
					// Once another area is stored, nothing stands below the page any more.
					staying: settings.id === page.id && known.opened === page.storedArea ? settings.staying : '',
					id: page.id,
					parent: page.parent,
					choose: ( parent ) => editPost( { parent } ),
				} ),
				hasFailed && el(
					Notice,
					{ status: 'warning', isDismissible: false },
					[
						__( 'The audiences of the area and of the page above could not be loaded.', 'intrapress' ),
						isNew && ! audience.length && ! known.had && __( 'The page gets its audience when you save it.', 'intrapress' ),
					].filter( Boolean ).join( ' ' )
				),
				answer && el( Offers, { answer, above: offered, audience, isNew, coming: isNew && page.isUntouched && ! audience.length ? given : null, take } ),
				el( TextControl, {
					label: __( 'Order', 'intrapress' ),
					help: isNew ? __( 'The smallest number stands first. Without one the page comes behind the others.', 'intrapress' ) : __( 'The smallest number stands first.', 'intrapress' ),
					type: 'number',
					step: 1,
					value: null !== order ? order : ( isNew && ! page.order ? '' : String( page.order ) ),
					onChange: ( value ) => {
						type( 'order', value );
						editPost( { menu_order: numberOf( value ) } );
					},
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} ),
				el( Person, {
					id: responsible,
					name: page.name,
					stored: page.storedResponsible,
					outsider,
					chosen: known.people,
					choose: ( person ) => {
						known.people = [ ...known.people, person ];
						editPost( { responsible: person.id } );
					},
				} ),
				el( TextControl, {
					label: __( 'Review date', 'intrapress' ),
					help: withHint( review && review <= settings.today ? __( 'Due for review', 'intrapress' ) : '', __( 'From this day on the page is marked as due for review. Readers see no difference.', 'intrapress' ) ),
					type: 'date',
					min: settings.first,
					max: settings.last,
					value: review,
					onChange: ( value ) => {
						type( 'day', value );
						editPost( { review_date: value } );
					},
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} )
			)
		);

		return el( Fragment, null, panel, check );
	}

	/**
	 * Shows the panel while the editor has an info page. In the same editor somebody can edit a pattern or a template, which has none of the fields.
	 *
	 * @return {Object|null} Element.
	 */
	function OwnType() {
		const { id, type } = useSelect( ( select ) => ( { id: select( 'core/editor' ).getCurrentPostId(), type: select( 'core/editor' ).getCurrentPostType() } ), [] );

		return settings.type === type ? el( InfoPagePanel, { key: id } ) : null;
	}

	wp.plugins.registerPlugin( 'intrapress-info-page', { render: OwnType, icon: 'media-document' } );
}( window.wp, window.intrapressInfoPage ) );
