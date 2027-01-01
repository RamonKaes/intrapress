/**
 * Panel of the block editor that says in whose name a content is written and for whom it is meant.
 *
 * It works without a build step, with the packages WordPress loads. What can be chosen comes from `Audience_Panel`. It is a help and no check:
 * whether somebody may choose a sender or an audience is decided when the content is saved.
 *
 * @package IntraPress
 * @since 0.1.0
 */
( function ( wp, settings ) {
	'use strict';

	const { __, sprintf } = wp.i18n;
	const { createElement: el, Fragment, useEffect, useRef, useState } = wp.element;
	const { useDispatch, useSelect } = wp.data;
	const { speak } = wp.a11y;
	const { decodeEntities } = wp.htmlEntities;
	const { BaseControl, Button, CheckboxControl, Flex, FlexBlock, FlexItem, Notice, SelectControl } = wp.components;
	const { PluginDocumentSettingPanel, PluginPrePublishPanel } = wp.editor;

	const UNKNOWN = { text: '', isNobody: false };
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
	 * @param {Object} choices What can be chosen.
	 * @param {Object} chosen  Values of the fields.
	 * @return {Object} Rule in the form of the REST API.
	 */
	function toRule( choices, chosen ) {
		const [ kind, id ] = chosen.place.split( '-' );
		const names = [];
		if ( chosen.department ) {
			const department = nameOf( choices.departments, chosen.department );
			if ( chosen.sub_departments ) {
				/* translators: %s: name of a department. */
				names.push( sprintf( __( '%s with sub-departments', 'intrapress' ), department ) );
			} else {
				/* translators: %s: name of a department. */
				names.push( sprintf( __( '%s without sub-departments', 'intrapress' ), department ) );
			}
		}
		names.push(
			nameOf( choices.locations, chosen.place, 'location-' ),
			nameOf( choices.regions, chosen.place, 'region-' ),
			nameOf( choices.positions, chosen.position )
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
	 * @param {Array|null} audience  Rules.
	 * @param {string}     sender    Key of the sender, or empty.
	 * @param {boolean}    canChoose Whether whoever is logged in may write to anybody. Nobody else gets an answer.
	 * @return {Object} `text`, a sentence, or an empty text while nothing is known, and `isNobody`. Whoever may not know the exact number is not told that it is nobody.
	 */
	function useReach( audience, sender, canChoose ) {
		const [ reach, setReach ] = useState( UNKNOWN );
		const asked = JSON.stringify( [ audience, sender, canChoose ] );
		useEffect( () => {
			if ( ! canChoose || ! audience || ! audience.length ) {
				setReach( UNKNOWN );
				return undefined;
			}
			let isCurrent = true;
			const timer = setTimeout( () => {
				wp.apiFetch( { path: '/intrapress/v1/audience-reach', method: 'POST', data: sender ? { audience, sender } : { audience } } )
					.then(
						( { text, people, is_exact: isExact } ) => ( { text, isNobody: isExact && 0 === people } ),
						( error ) => ( { text: error.message || '', isNobody: false } )
					)
					.then( ( answer ) => isCurrent && setReach( answer ) );
			}, 400 );

			return () => {
				isCurrent = false;
				clearTimeout( timer );
			};
			// The rules are compared by what they say, since the editor makes a new list with every change of the content.
		}, [ asked ] );

		return reach;
	}

	/**
	 * Shows the rules that are chosen, each with a button to remove it.
	 *
	 * @param {Object}   props          Properties.
	 * @param {Array}    props.rules    Rules.
	 * @param {Function} [props.remove] Removes a rule. Without it there are no buttons.
	 * @return {Object} Element.
	 */
	function Chosen( { rules, remove } ) {
		if ( ! rules.length ) {
			return el( 'p', { style: { margin: 0 } }, remove ? __( 'Nobody yet. A content reaches only those you choose here.', 'intrapress' ) : __( 'Choose for whom it is meant before you publish. Without an audience nobody sees it.', 'intrapress' ) );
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
						remove && el(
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
	 * @param {Object}   props         Properties.
	 * @param {Object}   props.choices What can be chosen.
	 * @param {Function} props.add     Adds a rule and says whether it was new.
	 * @return {Object} Element.
	 */
	function NewRule( { choices, add } ) {
		const [ chosen, setChosen ] = useState( NOTHING );
		const set = ( values ) => setChosen( { ...chosen, ...values } );
		const select = __( '— Select —', 'intrapress' );
		const { departments, locations, regions, positions, hasAllDepartments, hasAllLocations } = choices;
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
							onClick: () => add( toRule( choices, chosen ) ) && setChosen( NOTHING ),
						},
						__( 'Add', 'intrapress' )
					)
				)
			)
		);
	}

	/**
	 * Splits the key of a sender into the values of the two lists, as `Sender_Choices::values()` does.
	 *
	 * @param {string} sender Key.
	 * @return {Array|null} Null if the lists do not have it, since somebody else has chosen it.
	 */
	function listsOf( sender ) {
		const { whole, departments, locations, places } = settings.senders;
		const has = ( choices, id ) => choices.some( ( choice ) => choice.value === Number( id ) );
		const [ , department, place, location ] = /^(?:department-(\d+)(?:-location-(\d+))?|location-(\d+))$/.exec( sender ) || [];
		if ( department ) {
			return has( departments, department ) && ( ! place || has( places, place ) ) ? [ `department-${ department }`, place || '' ] : null;
		}

		return '' === sender || ( location ? has( locations, location ) : whole.some( ( area ) => area.value === sender ) ) ? [ sender, '' ] : null;
	}

	/**
	 * Returns the name of a sender, as `Senders::name()` does.
	 *
	 * @param {string} sender Key.
	 * @param {string} stored Key of the one that is stored.
	 * @param {string} name   Name of the one that is stored.
	 * @return {string} Empty for none.
	 */
	function senderName( sender, stored, name ) {
		if ( sender === stored ) {
			return decodeEntities( name );
		}
		const { whole, departments, locations, places } = settings.senders;
		const [ area, place ] = listsOf( sender ) || [ '', '' ];
		const names = [
			...whole.filter( ( choice ) => choice.value === area ).map( ( choice ) => choice.label ),
			nameOf( departments, area, 'department-' ),
			nameOf( locations, area, 'location-' ),
			nameOf( places, place ),
		];

		return decodeEntities( names.filter( Boolean ).join( settings.separator ) );
	}

	/**
	 * Says the reason if the server has refused to save. Newer versions of WordPress say only that it failed and to try again.
	 */
	function useReason() {
		const { reason, notice } = useSelect( ( select ) => {
			const { getCurrentPostId, getCurrentPostType } = select( 'core/editor' );
			const error = select( 'core' ).getLastEntitySaveError( 'postType', getCurrentPostType(), getCurrentPostId() );

			return {
				reason: error && String( error.code ).startsWith( 'intrapress_' ) ? error.message : '',
				notice: select( 'core/notices' ).getNotices().find( ( { id, status } ) => 'editor-save' === id && 'error' === status ),
			};
		}, [] );
		const { createErrorNotice } = useDispatch( 'core/notices' );
		useEffect( () => {
			if ( reason && notice && notice.content !== reason ) {
				createErrorNotice( reason, { id: notice.id } );
			}
		}, [ reason, notice ] );
	}

	/**
	 * Shows the area in whose name the content is written, and what else can be chosen.
	 *
	 * @param {Object}   props        Properties.
	 * @param {string}   props.sender Key of the sender, or empty.
	 * @param {string}   props.stored Key of the one that is stored.
	 * @param {string}   props.name   Name of the one that is stored.
	 * @param {Function} props.choose Gets the key of another one.
	 * @param {string}   props.advice What has to be done if several are stored, or empty.
	 * @return {Object} Element.
	 */
	function Sender( { sender, stored, name, choose, advice } ) {
		const { whole, departments, locations, places, hasAllPlaces } = settings.senders;
		const notice = advice && el( Notice, { status: 'warning', isDismissible: false }, advice );
		if ( ! whole.length && ! departments.length && ! locations.length ) {
			return notice || el( 'p', { style: { margin: 0 } }, sprintf( settings.senders.is, decodeEntities( name ) || __( 'Nobody', 'intrapress' ) ) );
		}
		const lists = listsOf( sender );
		const [ area, place ] = lists || [ sender, '' ];
		// Whoever may only write in the name of a team has to choose a location, unless somebody else has chosen all of them.
		const isMissing = ! hasAllPlaces && ( '' !== place || sender !== stored );

		return el(
			Flex,
			{ direction: 'column', gap: 4, align: 'stretch' },
			notice,
			el(
				SelectControl,
				{
					label: settings.senders.field,
					help: settings.senders.help,
					value: area,
					// With one location there is nothing to choose.
					onChange: ( value ) => choose( value.startsWith( 'department-' ) && ! hasAllPlaces && 1 === places.length ? `${ value }-location-${ places[ 0 ].value }` : value ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				},
				// An empty value would leave the sender as it is.
				'' === sender && el( 'option', { value: '' }, __( '— Select —', 'intrapress' ) ),
				! lists && el( 'option', { value: sender }, decodeEntities( name ) ),
				whole.map( ( choice ) => el( 'option', { key: choice.value, value: choice.value }, decodeEntities( choice.label ) ) ),
				departments.length > 0 && el( 'optgroup', { label: __( 'Departments', 'intrapress' ) }, options( departments, 'department-' ) ),
				locations.length > 0 && el( 'optgroup', { label: __( 'All departments at a location', 'intrapress' ) }, options( locations, 'location-' ) )
			),
			lists && area.startsWith( 'department-' ) && places.length > 0 && el(
				Choice,
				{
					label: __( 'Location of the department', 'intrapress' ),
					none: isMissing ? __( '— Select —', 'intrapress' ) : __( 'All locations', 'intrapress' ),
					value: place,
					onChange: ( value ) => choose( value ? `${ area }-location-${ value }` : area ),
				},
				options( places )
			)
		);
	}

	/**
	 * Shows the panel of a content.
	 *
	 * @return {Object} Element.
	 */
	function AudiencePanel() {
		const { audience, sender: edited, stored, name, names, isNew, isUntouched } = useSelect( ( select ) => {
			const editor = select( 'core/editor' );

			return {
				audience: editor.getEditedPostAttribute( 'audience' ),
				sender: editor.getEditedPostAttribute( 'sender' ),
				stored: editor.getCurrentPostAttribute( 'sender' ),
				name: editor.getCurrentPostAttribute( 'sender_name' ) || '',
				names: editor.getCurrentPostAttribute( 'sender_names' ),
				isNew: editor.isEditedPostNew(),
				isUntouched: editor.isCleanNewPost(),
			};
		}, [] );
		const { editPost } = useDispatch( 'core/editor' );
		const list = useRef( null );
		// If a request died while the sender changed, both are stored, and somebody has to choose one.
		const isSeveral = null === stored && Array.isArray( names ) && names.length > 1;
		const sender = isSeveral && null === edited ? '' : edited;
		const isOpen = isSeveral && '' === sender;
		/* translators: %s: names of areas, such as "Sales; IT". */
		const advice = isOpen ? sprintf( __( 'Several areas are stored here: %s. Choose one. Before that, nobody can be added to the audience, and nobody can publish it.', 'intrapress' ), names.map( decodeEntities ).join( '; ' ) ) : '';
		// Whoever can write in one name only has nothing to choose for a new content. It is stored with what they write, and one nobody has touched stays as it is.
		const only = settings.senders && isNew ? settings.senders.only : '';
		useEffect( () => {
			if ( only && '' === sender && ! isUntouched ) {
				editPost( { sender: only }, { undoIgnore: true } );
			}
		}, [ only, sender, isUntouched ] );
		const choices = settings.senders && sender && ! settings.everybody.includes( sender ) ? settings.own : settings.all;
		const reach = useReach( audience, sender || only, !! choices && ! isOpen );
		const rules = Array.isArray( audience ) ? audience : [];
		const organization = { type: 'organization', department: 0, sub_departments: false, location: 0, region: 0, position: 0, committee: 0, label: __( 'The whole organization', 'intrapress' ) };
		const has = ( rule ) => rules.some( ( other ) => key( other ) === key( rule ) );
		const title = settings.senders ? settings.senders.title : __( 'Audience', 'intrapress' );
		const show = ( ...children ) => el( PluginDocumentSettingPanel, { name: 'audience', title }, el( Flex, { direction: 'column', gap: 4, align: 'stretch' }, ...children ) );
		useReason();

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

		if ( null === audience || null === sender ) {
			return show( el( Notice, { status: 'error', isDismissible: false }, __( 'The audience could not be read. Reload the page before you change it.', 'intrapress' ) ) );
		}

		const panel = show(
			settings.senders && el( Sender, { sender: sender || only, stored, name, advice, choose: ( value ) => editPost( { sender: value } ) } ),
			el(
				'div',
				{ ref: list, tabIndex: -1, role: 'group', 'aria-label': __( 'Chosen audience', 'intrapress' ) },
				el( Chosen, { rules, remove } ),
				el( 'p', { 'aria-live': 'polite', style: { marginBottom: 0 } }, reach.text )
			),
			! choices && el( 'p', { style: { margin: 0 } }, settings.reason ),
			choices && ! isOpen && choices.hasOrganization && ! has( organization ) && el(
				'div',
				null,
				el( Button, { variant: 'secondary', __next40pxDefaultSize: true, onClick: () => add( organization ) }, __( 'Add the whole organization', 'intrapress' ) )
			),
			choices && ! isOpen && el( NewRule, { choices, add } )
		);
		// Whoever publishes looks at it once more.
		const check = el(
			PluginPrePublishPanel,
			// Without this it would get the icon of the plugin behind its title.
			{ title, initialOpen: true, icon: false },
			advice && el( Notice, { status: 'warning', isDismissible: false }, advice ),
			settings.senders && ! advice && el(
				'p',
				null,
				sprintf( settings.senders.is, senderName( sender || only, stored, name ) || __( 'Nobody', 'intrapress' ) )
			),
			rules.length > 0 && el( 'p', null, __( 'Meant for:', 'intrapress' ) ),
			el( Chosen, { rules } ),
			// WordPress asks nothing before it publishes but what stands here. It is no reason to refuse: an item can be meant for those who begin next week.
			reach.isNobody
				? el( 'div', { style: { marginTop: '1em' } }, el( Notice, { status: 'warning', isDismissible: false }, __( 'Reaches nobody now. Whoever belongs to the audience later will see it.', 'intrapress' ) ) )
				: el( 'p', null, reach.text )
		);

		return el( Fragment, null, panel, check );
	}

	/**
	 * Shows the panel while the editor has a content of the type it was opened with. In the same editor somebody can edit a pattern or a template, which has no audience.
	 *
	 * @return {Object|null} Element.
	 */
	function OwnType() {
		const { id, type } = useSelect( ( select ) => ( { id: select( 'core/editor' ).getCurrentPostId(), type: select( 'core/editor' ).getCurrentPostType() } ), [] );

		return settings.type === type ? el( AudiencePanel, { key: id } ) : null;
	}

	wp.plugins.registerPlugin( 'intrapress-audience', { render: OwnType, icon: 'groups' } );
}( window.wp, window.intrapressAudience ) );
