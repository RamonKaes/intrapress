/**
 * Blocks with which readers find their way through the info pages.
 *
 * It works without a build step, with the packages WordPress loads. Names and settings of the blocks come from their `block.json`. The server makes the HTML, also for the editor, so both show the same.
 *
 * @package IntraPress
 * @since 0.1.0
 */
( function ( wp ) {
	'use strict';

	const apiFetch = wp.apiFetch;
	const { __, sprintf } = wp.i18n;
	const { createElement: el, Fragment, useCallback, useEffect, useState } = wp.element;
	const { useSelect } = wp.data;
	const { decodeEntities } = wp.htmlEntities;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { Disabled, Notice, PanelBody, SelectControl, ToggleControl } = wp.components;
	const { getBlockType, registerBlockType } = wp.blocks;
	const ServerSideRender = wp.serverSideRender;

	const TYPE = 'intrapress_page';

	/**
	 * Returns the areas with a page for whoever edits. They are asked for once, when somebody chooses the block, and again with the next time if there was no answer.
	 *
	 * @param {boolean} isNeeded Whether the choice is open.
	 * @return {{areas: Object[]|null, hasFailed: boolean}} Areas, or null as long as they are not there.
	 */
	function useAreas( isNeeded ) {
		const [ areas, setAreas ] = useState( null );
		const [ hasFailed, setHasFailed ] = useState( false );
		useEffect( () => {
			if ( ! isNeeded || areas ) {
				return undefined;
			}
			let isHere = true;
			setHasFailed( false );
			apiFetch( { path: '/intrapress/v1/info-page-areas' } ).then(
				( found ) => isHere && setAreas( found ),
				() => isHere && setHasFailed( true )
			);

			return () => {
				isHere = false;
			};
		}, [ isNeeded, areas ] );

		return { areas, hasFailed };
	}

	/**
	 * Shows the settings of the navigation.
	 *
	 * @param {Object} props Properties of the block.
	 * @return {Object} Element.
	 */
	function Settings( { attributes, setAttributes, isSelected } ) {
		const { area, hasAllLevels } = attributes;
		const { areas, hasFailed } = useAreas( isSelected );
		const options = [
			{ value: '', label: __( 'The area of this page', 'intrapress' ) },
			{ value: 'own', label: __( 'The areas of whoever reads', 'intrapress' ) },
			...( areas || [] ).map( ( { key, name } ) => ( { value: key, label: decodeEntities( name ) } ) ),
		];
		if ( ! options.some( ( { value } ) => value === area ) ) {
			// Without it the browser would show the first choice. As long as the areas are not there nobody knows more.
			const unknown = hasFailed ? __( 'The area chosen before', 'intrapress' ) : __( 'Loading…', 'intrapress' );
			options.push( { value: area, label: areas ? __( 'An area without info pages for you', 'intrapress' ) : unknown } );
		}

		return el(
			InspectorControls,
			null,
			el(
				PanelBody,
				{ title: __( 'Settings', 'intrapress' ) },
				hasFailed && el( Notice, { status: 'error', isDismissible: false }, __( 'The areas could not be loaded. Select the block again to retry.', 'intrapress' ) ),
				el( SelectControl, {
					label: __( 'Area', 'intrapress' ),
					help: __( 'You can choose the areas with published info pages that are meant for you.', 'intrapress' ),
					value: area,
					options,
					onChange: ( value ) => setAttributes( { area: value } ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} ),
				el( ToggleControl, {
					label: __( 'Show all levels', 'intrapress' ),
					help: __( 'Without this, the list shows the first level and the pages around the one that is open.', 'intrapress' ),
					checked: hasAllLevels,
					onChange: ( isChecked ) => setAttributes( { hasAllLevels: isChecked } ),
					__nextHasNoMarginBottom: true,
				} )
			)
		);
	}

	/**
	 * Shows what the server makes of a block. Links in it lead nowhere, or a click would leave the editor.
	 *
	 * @param {Object} props            Properties.
	 * @param {string} props.name       Name of the block.
	 * @param {Object} props.attributes Attributes for the request.
	 * @param {number} props.postId     ID of the content in which the block stands.
	 * @param {string} props.empty      What to say if there is nothing to show.
	 * @return {Object} Element.
	 */
	function Preview( { name, attributes, postId, empty } ) {
		// Up to WordPress 6.9 another function is a reason to ask the server again, and selecting the block would do it.
		const Empty = useCallback( () => el( 'p', null, empty ), [ empty ] );

		return el(
			Disabled,
			null,
			el( ServerSideRender, {
				block: name,
				attributes,
				urlQueryArgs: postId ? { post_id: postId } : {},
				EmptyResponsePlaceholder: Empty,
			} )
		);
	}

	registerBlockType( 'intrapress/info-pages', {
		edit: ( props ) => {
			const { attributes, context, name } = props;
			const { postId, postType } = context;
			// The editor knows the area of a page before it is saved.
			const sender = useSelect(
				( select ) => {
					const page = postId && postType ? select( 'core' ).getEditedEntityRecord( 'postType', postType, postId ) : null;

					return ( page && page.sender ) || '';
				},
				[ postId, postType ]
			);
			const area = attributes.area || sender;
			const empty = area
				? __( 'Info pages: nothing to show for you here.', 'intrapress' )
				: __( 'The info pages of the area appear here, on a page that belongs to one.', 'intrapress' );

			return el(
				Fragment,
				null,
				el( Settings, props ),
				el( 'div', useBlockProps(), el( Preview, { name, attributes: { area, hasAllLevels: attributes.hasAllLevels }, postId, empty } ) )
			);
		},
		save: () => null,
	} );

	registerBlockType( 'intrapress/breadcrumbs', {
		edit: ( { context, name } ) => {
			const { title } = getBlockType( name );
			const isPage = TYPE === context.postType && context.postId;
			/* translators: %s: name of a block, such as "Breadcrumbs of an Info Page". */
			const empty = sprintf( __( '%s: shown on info pages', 'intrapress' ), title );

			return el( 'div', useBlockProps(), isPage ? el( Preview, { name, attributes: {}, postId: context.postId, empty } ) : empty );
		},
		save: () => null,
	} );
}( window.wp ) );
