/**
 * Panel of the block editor that says for whom a content is meant.
 *
 * It works without a build step, with the packages WordPress loads. What can be chosen comes from `Audience_Panel`. It is a help and no check:
 * whether somebody may choose an audience is decided when the content is saved.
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
	const { BaseControl, Button, CheckboxControl, Flex, FlexBlock, FlexItem, Notice, SelectControl } = wp.components;
	const { PluginDocumentSettingPanel } = wp.editor;

	const NOTHING = { department: '', sub_departments: true, place: '', position: '' };

	/**
	 * Returns what makes a rule another one, without its text.
	 *
	 * @param {Object} rule Rule in the form of the REST API.
	 * @return {string} Text to compare.
	 */
	function key( rule ) {
		return [ rule.type, rule.department, rule.department && rule.sub_departments ? 1 : 0, rule.location, rule.region, rule.position, rule.committee ]
			.map( ( value ) => String( value || 0 ) )
			.join( ' ' );
	}

	/**
	 * Returns the text of a rule. WordPress stores the names of terms with `&amp;`, and the REST API gives them as they are stored.
	 *
	 * @param {Object} rule Rule in the form of the REST API.
	 * @return {string} Text to show.
	 */
	function textOf( rule ) {
		return decodeEntities( rule.label );
	}

	/**
	 * Returns the name of a choice.
	 *
	 * @param {Array}  choices Choices.
	 * @param {string} value   Chosen value.
	 * @param {string} prefix  What stands before the ID, so that a location and a region can be in one list.
	 * @return {string} Empty if it is none of them.
	 */
	function nameOf( choices, value, prefix = '' ) {
		const found = choices.find( ( choice ) => prefix + choice.value === value );

		return found ? found.name : '';
	}

	/**
	 * Makes a rule from what is chosen. It gets the same text as from the server.
	 *
	 * @param {Object} chosen Values of the fields.
	 * @return {Object} Rule in the form of the REST API.
	 */
	function toRule( chosen ) {
		const [ kind, id ] = chosen.place.split( '-' );
		const names = [];
		if ( chosen.department ) {
			const department = nameOf( settings.departments, chosen.department );
			if ( chosen.sub_departments ) {
				/* translators: %s: name of a department. */
				names.push( sprintf( __( '%s with sub-departments', 'intrapress' ), department ) );
			} else {
				/* translators: %s: name of a department. */
				names.push( sprintf( __( '%s without sub-departments', 'intrapress' ), department ) );
			}
		}
		names.push(
			nameOf( settings.locations, chosen.place, 'location-' ),
			nameOf( settings.regions, chosen.place, 'region-' ),
			nameOf( settings.positions, chosen.position )
		);

		return {
			type: 'place',
			department: Number( chosen.department ),
			sub_departments: '' !== chosen.department && chosen.sub_departments,
			location: 'location' === kind ? Number( id ) : 0,
			region: 'region' === kind ? Number( id ) : 0,
			position: Number( chosen.position ),
			committee: 0,
			label: names.filter( Boolean ).join( settings.separator ),
		};
	}

	/**
	 * Returns the options of a list.
	 *
	 * @param {Array}  choices Choices.
	 * @param {string} prefix  What stands before the ID.
	 * @return {Array} Elements.
	 */
	function options( choices, prefix = '' ) {
		return choices.map( ( choice ) => el( 'option', { key: choice.value, value: prefix + choice.value, disabled: choice.disabled }, decodeEntities( choice.label ) ) );
	}

	/**
	 * Asks how many people an audience has, a moment after the last change.
	 *
	 * @param {Array|null} audience Rules.
	 * @return {string} Sentence, or an empty text while nothing is known.
	 */
	function useReach( audience ) {
		const [ text, setText ] = useState( '' );
		const asked = JSON.stringify( audience );
		useEffect( () => {
			if ( ! settings.canChoose || ! audience || ! audience.length ) {
				setText( '' );
				return undefined;
			}
			let isCurrent = true;
			const timer = setTimeout( () => {
				wp.apiFetch( { path: '/intrapress/v1/audience-reach', method: 'POST', data: { audience } } )
					.then( ( reach ) => reach.text, ( error ) => error.message || '' )
					.then( ( answer ) => isCurrent && setText( answer ) );
			}, 400 );

			return () => {
				isCurrent = false;
				clearTimeout( timer );
			};
			// The rules are compared by what they say, since the editor makes a new list with every change of the content.
		}, [ asked ] );

		return text;
	}

	/**
	 * Shows the rules that are chosen, each with a button to remove it.
	 *
	 * @param {Object}   props        Properties.
	 * @param {Array}    props.rules  Rules.
	 * @param {Function} props.remove Removes a rule.
	 * @return {Object} Element.
	 */
	function Chosen( { rules, remove } ) {
		if ( ! rules.length ) {
			return el( 'p', { style: { margin: 0 } }, __( 'Nobody yet. A content reaches only those you choose here.', 'intrapress' ) );
		}

		return el(
			'ul',
			{ style: { margin: 0 } },
			rules.map( ( rule ) =>
				el(
					'li',
					{ key: key( rule ) },
					el(
						Flex,
						{ align: 'flex-start' },
						el( FlexBlock, null, textOf( rule ) ),
						el(
							FlexItem,
							null,
							el(
								Button,
								{
									variant: 'link',
									isDestructive: true,
									onClick: () => remove( rule ),
									/* translators: %s: rule of an audience, such as "Sales, Hamburg". */
									'aria-label': sprintf( __( 'Remove: %s', 'intrapress' ), textOf( rule ) ),
								},
								__( 'Remove', 'intrapress' )
							)
						)
					)
				)
			)
		);
	}

	/**
	 * Shows a list to choose from.
	 *
	 * @param {Object}   props          Properties.
	 * @param {string}   props.label    Label.
	 * @param {string}   props.none     Text of the first option.
	 * @param {string}   props.value    Chosen value.
	 * @param {Function} props.onChange Gets the new value.
	 * @param {Array}    props.children Options.
	 * @return {Object} Element.
	 */
	function Choice( { label, none, value, onChange, children } ) {
		return el( SelectControl, { label, value, onChange, __next40pxDefaultSize: true, __nextHasNoMarginBottom: true }, el( 'option', { value: '' }, none ), children );
	}

	/**
	 * Shows the fields for one more rule.
	 *
	 * @param {Object}   props     Properties.
	 * @param {Function} props.add Adds a rule and says whether it was new.
	 * @return {Object} Element.
	 */
	function NewRule( { add } ) {
		const [ chosen, setChosen ] = useState( NOTHING );
		const set = ( values ) => setChosen( { ...chosen, ...values } );
		const select = __( '— Select —', 'intrapress' );
		const { departments, locations, regions, positions, hasAllDepartments, hasAllLocations } = settings;
		// Whoever may only write to a team has to choose a department and a location.
		const isComplete = ( chosen.department || chosen.place || chosen.position ) && ( chosen.department || hasAllDepartments ) && ( chosen.place || hasAllLocations );
		let places = options( locations, 'location-' );
		if ( regions.length ) {
			places = [
				el( 'optgroup', { key: 'regions', label: __( 'Regions', 'intrapress' ) }, options( regions, 'region-' ) ),
				el( 'optgroup', { key: 'locations', label: __( 'Locations', 'intrapress' ) }, places ),
			];
		}

		return el(
			'fieldset',
			{ 'aria-describedby': 'intrapress-audience-help' },
			el( BaseControl.VisualLabel, { as: 'legend' }, __( 'Add people by their work', 'intrapress' ) ),
			el(
				Flex,
				{ direction: 'column', gap: 4, align: 'stretch' },
				el( 'p', { id: 'intrapress-audience-help', style: { margin: 0 } }, __( 'What you choose here has to apply together, such as Sales in Hamburg. Add others separately.', 'intrapress' ) ),
				el(
					Choice,
					{
						label: __( 'Department', 'intrapress' ),
						none: hasAllDepartments ? __( 'Any department', 'intrapress' ) : select,
						value: chosen.department,
						onChange: ( department ) => set( { department } ),
					},
					options( departments )
				),
				chosen.department && el( CheckboxControl, {
					label: __( 'With all sub-departments', 'intrapress' ),
					help: __( 'Also those that are added later.', 'intrapress' ),
					checked: chosen.sub_departments,
					onChange: ( isChecked ) => set( { sub_departments: isChecked } ),
					__nextHasNoMarginBottom: true,
				} ),
				el(
					Choice,
					{
						label: regions.length ? __( 'Location or region', 'intrapress' ) : __( 'Location', 'intrapress' ),
						none: hasAllLocations ? __( 'Any location', 'intrapress' ) : select,
						value: chosen.place,
						onChange: ( place ) => set( { place } ),
					},
					places
				),
				positions.length > 0 && el(
					Choice,
					{
						label: __( 'Position', 'intrapress' ),
						none: __( 'Any position', 'intrapress' ),
						value: chosen.position,
						onChange: ( position ) => set( { position } ),
					},
					options( positions )
				),
				el(
					'div',
					null,
					el(
						Button,
						{
							variant: 'secondary',
							__next40pxDefaultSize: true,
							disabled: ! isComplete,
							accessibleWhenDisabled: true,
							onClick: () => add( toRule( chosen ) ) && setChosen( NOTHING ),
						},
						__( 'Add', 'intrapress' )
					)
				)
			)
		);
	}

	/**
	 * Shows the panel.
	 *
	 * @return {Object} Element.
	 */
	function AudiencePanel() {
		const audience = useSelect( ( select ) => select( 'core/editor' ).getEditedPostAttribute( 'audience' ), [] );
		const { editPost } = useDispatch( 'core/editor' );
		const list = useRef( null );
		const reach = useReach( audience );
		const rules = Array.isArray( audience ) ? audience : [];
		const organization = { type: 'organization', department: 0, sub_departments: false, location: 0, region: 0, position: 0, committee: 0, label: __( 'The whole organization', 'intrapress' ) };
		const has = ( rule ) => rules.some( ( other ) => key( other ) === key( rule ) );
		const show = ( ...children ) => el( PluginDocumentSettingPanel, { name: 'audience', title: __( 'Audience', 'intrapress' ) }, el( Flex, { direction: 'column', gap: 4, align: 'stretch' }, ...children ) );

		function add( rule ) {
			if ( has( rule ) ) {
				/* translators: %s: rule of an audience, such as "Sales, Hamburg". */
				speak( sprintf( __( 'Already chosen: %s', 'intrapress' ), textOf( rule ) ) );
				return false;
			}
			editPost( { audience: [ ...rules, rule ] } );
			/* translators: %s: rule of an audience, such as "Sales, Hamburg". */
			speak( sprintf( __( 'Added: %s', 'intrapress' ), textOf( rule ) ) );
			// The button for the whole organization is gone then.
			if ( 'organization' === rule.type ) {
				list.current.focus();
			}
			return true;
		}

		function remove( rule ) {
			editPost( { audience: rules.filter( ( other ) => key( other ) !== key( rule ) ) } );
			/* translators: %s: rule of an audience, such as "Sales, Hamburg". */
			speak( sprintf( __( 'Removed: %s', 'intrapress' ), textOf( rule ) ) );
			// The button that had the focus is gone.
			list.current.focus();
		}

		if ( null === audience ) {
			return show( el( Notice, { status: 'error', isDismissible: false }, __( 'The audience could not be read. Reload the page before you change it.', 'intrapress' ) ) );
		}

		return show(
			el(
				'div',
				{ ref: list, tabIndex: -1, role: 'group', 'aria-label': __( 'Chosen audience', 'intrapress' ) },
				el( Chosen, { rules, remove } ),
				el( 'p', { 'aria-live': 'polite', style: { marginBottom: 0 } }, reach )
			),
			! settings.canChoose && el( 'p', { style: { margin: 0 } }, settings.reason ),
			settings.canChoose && settings.hasOrganization && ! has( organization ) && el(
				'div',
				null,
				el( Button, { variant: 'secondary', __next40pxDefaultSize: true, onClick: () => add( organization ) }, __( 'Add the whole organization', 'intrapress' ) )
			),
			settings.canChoose && el( NewRule, { add } )
		);
	}

	wp.plugins.registerPlugin( 'intrapress-audience', { render: AudiencePanel, icon: 'groups' } );
}( window.wp, window.intrapressAudience ) );
