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

	const { __, sprintf } = wp.i18n;
	const { createElement: el, useEffect, useRef, useState } = wp.element;
	const { useDispatch, useSelect } = wp.data;
	const { speak } = wp.a11y;
	const { decodeEntities } = wp.htmlEntities;
	const { Button, ComboboxControl, Flex, Notice, Spinner, TextControl } = wp.components;
	const { PluginDocumentSettingPanel } = wp.editor;

	/**
	 * What somebody has said about a new page although it is what is stored: nobody, no day, the number 0. The editor would not send it, and the server would take it for nothing said.
	 *
	 * @type {{id: number, values: Object}|null}
	 */
	let said = null;

	wp.hooks.addFilter( 'editor.preSavePost', 'intrapress/info-page', ( edits, options ) =>
		said && edits && edits.id === said.id && ! ( options && options.isAutosave ) ? { ...said.values, ...edits } : edits
	);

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
					.then( ( places ) => ( { places, error: '' } ), ( error ) => ( { places: [], error: error.message || '' } ) )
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
	 * @return {Object|null} Answer, with the place it is for, or null while there is none.
	 */
	function useAudiences( asked ) {
		const [ answer, setAnswer ] = useState( null );
		useEffect( () => {
			if ( ! asked.area ) {
				setAnswer( null );
				return undefined;
			}
			let isCurrent = true;
			const timer = setTimeout( () => {
				wp.apiFetch( { path: '/intrapress/v1/info-page-audience', method: 'POST', data: asked } )
					.then( ( result ) => ( { ...result, area: asked.area, parent: asked.parent } ), () => null )
					.then( ( result ) => isCurrent && setAnswer( result ) );
			}, 200 );

			return () => {
				isCurrent = false;
				clearTimeout( timer );
			};
			// They are compared by what they say, since the editor makes new lists with every change of the content.
		}, [ JSON.stringify( asked ) ] );

		return answer && answer.area === asked.area && answer.parent === asked.parent ? answer : null;
	}

	/**
	 * Finds people by their name, among those whose assignments whoever is logged in sees. Nobody else can be chosen.
	 *
	 * @param {string} search What was typed.
	 * @return {Array} People, each with `id`, `name` and `work`, which tells two with the same name apart.
	 */
	function usePeople( search ) {
		const [ people, setPeople ] = useState( [] );
		useEffect( () => {
			if ( ! settings.canSearch || ! search.trim() ) {
				return undefined;
			}
			let isCurrent = true;
			const nameOf = ( item, kind ) => ( ( ( item._embedded || {} )[ `https://api.w.org/${ kind }` ] || [] )[ 0 ] || {} ).name || '';
			const timer = setTimeout( () => {
				wp.apiFetch( { path: `/intrapress/v1/assignments?status=current&per_page=20&_embed=1&search=${ encodeURIComponent( search.trim() ) }` } )
					.then(
						( items ) => items.map( ( item ) => ( {
							id: item.user,
							name: item.user_name,
							work: [ nameOf( item, 'department' ), nameOf( item, 'location' ) ].filter( Boolean ).map( decodeEntities ).join( settings.separator ),
						} ) ),
						() => []
					)
					.then( ( found ) => isCurrent && setPeople( found ) );
			}, 300 );

			return () => {
				isCurrent = false;
				clearTimeout( timer );
			};
		}, [ search ] );

		return people;
	}

	/**
	 * Shows the page above, and what becomes of the page and those below it if it gets another area.
	 *
	 * @param {Object}   props            Properties.
	 * @param {string}   props.area       Key of the area, or empty.
	 * @param {boolean}  props.isAnother  Whether the page has another area so far.
	 * @param {string}   props.staying    What becomes of the pages below it then.
	 * @param {number}   props.id         ID of the page.
	 * @param {number}   props.parent     ID of the page above.
	 * @param {Function} props.choose     Gets the ID of another one.
	 * @return {Object} Element.
	 */
	function Above( { area, isAnother, staying, id, parent, choose } ) {
		const { places, error } = usePlaces( area, id );
		if ( ! area ) {
			return el( 'p', { style: { margin: 0 } }, __( 'Choose an area first. Then you can choose a page of it that stands above.', 'intrapress' ) );
		}
		if ( ! places ) {
			return el( 'div', null, el( Spinner ) );
		}
		const isThere = places.some( ( place ) => place.id === parent );

		return el(
			Flex,
			{ direction: 'column', gap: 2, align: 'stretch' },
			el( ComboboxControl, {
				label: __( 'Page above', 'intrapress' ),
				help: __( 'A page of the same area.', 'intrapress' ),
				value: String( isThere ? parent : 0 ),
				options: [
					{ value: '0', label: __( 'None, it stands at the top', 'intrapress' ) },
					...places.map( ( place ) => ( { value: String( place.id ), label: decodeEntities( place.path ) } ) ),
				],
				onChange: ( value ) => choose( Number( value ) || 0 ),
				allowReset: false,
				__next40pxDefaultSize: true,
				__nextHasNoMarginBottom: true,
			} ),
			error && el( Notice, { status: 'error', isDismissible: false }, error ),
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
	 * Offers the audience of the page above, or that of the area if there is none, if the page has another one.
	 *
	 * @param {Object}     props          Properties.
	 * @param {Object}     props.answer   What can be taken over.
	 * @param {Array}      props.audience Rules the page has.
	 * @param {boolean}    props.isNew    Whether the page has no area yet.
	 * @param {Array|null} props.coming   Rules the page gets with the first change, or null.
	 * @param {Function}   props.take     Gets the rules to take over.
	 * @return {Object} Element.
	 */
	function Offers( { answer, audience, isNew, coming, take } ) {
		const group = useRef( null );
		const offer = ( rules, text, label ) =>
			! coming && rules && key( rules ) !== key( audience ) && el(
				'div',
				null,
				el( 'p', { style: { margin: 0 } }, text + ' ' + textOf( rules ) ),
				el(
					Button,
					{
						variant: 'link',
						onClick: () => {
							take( rules );
							speak( __( 'The audience was taken over. It is stored when you save.', 'intrapress' ) );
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
				! answer.is_above_known && isNew && el( 'p', { style: { margin: 0 } }, __( 'You may not edit the page above, so you do not see its whole audience. A new page gets that of its area.', 'intrapress' ) ),
				offer( answer.of_above, __( 'Audience of the page above:', 'intrapress' ), __( 'Take over from above', 'intrapress' ) ),
				! answer.of_above && offer( answer.of_area, __( 'Audience the area gives:', 'intrapress' ), __( 'Take over from the area', 'intrapress' ) )
			)
		);
	}

	/**
	 * Shows who is responsible.
	 *
	 * @param {Object}   props        Properties.
	 * @param {number}   props.id     ID of the account, 0 for nobody.
	 * @param {string}   props.name   Name of whoever is stored.
	 * @param {number}   props.stored ID of whoever is stored.
	 * @param {Function} props.choose Gets the ID of another account.
	 * @return {Object} Element.
	 */
	function Person( { id, name, stored, choose } ) {
		const [ search, setSearch ] = useState( '' );
		const [ chosen, setChosen ] = useState( null );
		const people = [ stored && { id: stored, name, work: '' }, settings.me.id && settings.me, chosen, ...usePeople( search ) ].filter( Boolean );
		const shown = people.filter( ( person, index ) => people.findIndex( ( other ) => other.id === person.id ) === index );

		return el( ComboboxControl, {
			label: __( 'Responsible person', 'intrapress' ),
			help: [
				__( 'Readers see the name and tell them about mistakes. It gives no right.', 'intrapress' ),
				settings.canSearch && __( 'Type a name to find somebody else.', 'intrapress' ),
			].filter( Boolean ).join( ' ' ),
			value: id ? String( id ) : null,
			options: shown.map( ( person ) => ( { value: String( person.id ), label: person.name + ( person.work ? ` (${ person.work })` : '' ) } ) ),
			onFilterValueChange: setSearch,
			onChange: ( value ) => {
				const person = shown.find( ( other ) => String( other.id ) === value );
				if ( person ) {
					setChosen( person );
					choose( person.id );
				}
			},
			allowReset: false,
			__next40pxDefaultSize: true,
			__nextHasNoMarginBottom: true,
		} );
	}

	/**
	 * Shows the panel.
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
			};
		}, [] );
		const { editPost } = useDispatch( 'core/editor' );
		// What was typed, as long as it is not stored: an empty field is not the same as one nobody has touched.
		const [ order, setOrder ] = useState( null );
		const [ day, setDay ] = useState( null );
		useEffect( () => setOrder( null ), [ page.storedOrder, page.storedArea ] );
		useEffect( () => setDay( null ), [ page.storedReview, page.storedArea ] );

		const isNew = '' === page.storedArea;
		// The panel for the audience stores the only area somebody has with the first change.
		const area = page.area || ( page.isUnsaved ? settings.only : '' );
		const audience = Array.isArray( page.audience ) ? page.audience : [];
		const responsible = page.responsible || ( isNew ? settings.me.id : 0 );
		const review = null !== day ? day : page.review || ( isNew ? settings.firstReview : '' );
		const answer = useAudiences( { area, page: page.id, parent: page.parent, audience, responsible } );

		// A page of the old area cannot stay above it, and that of the stored one comes back with the area.
		const opened = useRef( page.storedArea );
		const areaBefore = useRef( area );
		useEffect( () => {
			if ( areaBefore.current !== area ) {
				areaBefore.current = area;
				editPost( { parent: area === page.storedArea ? page.storedParent : 0 }, { undoIgnore: true } );
			}
		}, [ area ] );

		// The audience of a new page follows area and page above until somebody chooses another one. One nobody has touched stays as it is.
		const given = answer && ( answer.of_above || answer.of_area || [] );
		const givenBefore = useRef( null );
		useEffect( () => {
			if ( ! isNew || page.isUntouched || ! given || key( audience ) !== key( givenBefore.current || [] ) ) {
				return;
			}
			givenBefore.current = given;
			if ( key( audience ) !== key( given ) ) {
				editPost( { audience: given }, { undoIgnore: true } );
			}
		}, [ isNew, page.isUntouched, given && key( given ) ] );

		useEffect( () => {
			said = ! isNew || ! area ? null : {
				id: page.id,
				values: {
					...( givenBefore.current && ! audience.length && { audience: [] } ),
					...( order && ! page.order && { menu_order: 0 } ),
					...( '' === day && { review_date: '' } ),
				},
			};

			return () => {
				said = null;
			};
		} );

		if ( null === page.area || null === page.audience ) {
			// The panel for the audience says that it could not be read.
			return null;
		}

		return el(
			PluginDocumentSettingPanel,
			{ name: 'info-page', title: __( 'Place and responsibility', 'intrapress' ) },
			el(
				Flex,
				{ direction: 'column', gap: 4, align: 'stretch' },
				el( Above, {
					area,
					isAnother: ! isNew && area !== page.storedArea,
					// Once another area is stored, nothing stands below the page any more.
					staying: opened.current === page.storedArea ? settings.staying : '',
					id: page.id,
					parent: page.parent,
					choose: ( parent ) => editPost( { parent } ),
				} ),
				answer && el( Offers, { answer, audience, isNew, coming: isNew && page.isUntouched && ! audience.length ? given : null, take: ( rules ) => editPost( { audience: rules } ) } ),
				el( TextControl, {
					label: __( 'Order', 'intrapress' ),
					help: isNew ? __( 'The smallest number stands first. Without one the page comes behind the others.', 'intrapress' ) : __( 'The smallest number stands first.', 'intrapress' ),
					type: 'number',
					step: 1,
					value: null !== order ? order : ( isNew && ! page.order ? '' : String( page.order ) ),
					onChange: ( value ) => {
						setOrder( value );
						editPost( { menu_order: Number.parseInt( value, 10 ) || 0 } );
					},
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} ),
				el( Person, { id: responsible, name: page.name, stored: page.storedResponsible, choose: ( id ) => editPost( { responsible: id } ) } ),
				answer && answer.outsider && el( Notice, { status: 'warning', isDismissible: false }, answer.outsider ),
				el( TextControl, {
					label: __( 'Review date', 'intrapress' ),
					help: __( 'From this day on the page is marked as due for review. Readers see no difference.', 'intrapress' ),
					type: 'date',
					min: settings.first,
					max: settings.last,
					value: review,
					onChange: ( value ) => {
						setDay( value );
						editPost( { review_date: value } );
					},
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} ),
				review && review <= settings.today && el( 'p', { style: { margin: 0 } }, el( 'strong', null, __( 'Due for review', 'intrapress' ) ) )
			)
		);
	}

	wp.plugins.registerPlugin( 'intrapress-info-page', { render: InfoPagePanel, icon: 'media-document' } );
}( window.wp, window.intrapressInfoPage ) );
