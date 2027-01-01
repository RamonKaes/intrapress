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
	const { createElement: el, Fragment, useEffect, useState } = wp.element;
	const { useSelect } = wp.data;
	const { decodeEntities } = wp.htmlEntities;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { Disabled, PanelBody, SelectControl, ToggleControl } = wp.components;
	const { getBlockType, registerBlockType } = wp.blocks;
	const ServerSideRender = wp.serverSideRender;

	const TYPE = 'intrapress_page';

	/**
	 * Returns the areas with a page for whoever edits. They are asked for once, when somebody chooses the block.
	 *
	 * @param {boolean} isNeeded Whether the choice is open.
	 * @return {Object[]|null} Areas, or null as long as they are not there.
	 */
	function useAreas( isNeeded ) {
		const [ areas, setAreas ] = useState( null );
		useEffect( () => {
			if ( ! isNeeded || areas ) {
				return undefined;
			}
			let isHere = true;
			apiFetch( { path: '/intrapress/v1/info-page-areas' } ).then(
				( found ) => isHere && setAreas( found ),
				() => isHere && setAreas( [] )
			);

			return () => {
				isHere = false;
			};
		}, [ isNeeded, areas ] );

		return areas;
	}

	/**
	 * Shows the settings of the navigation.
	 *
	 * @param {Object} props Properties of the block.
	 * @return {Object} Element.
	 */
	function Settings( { attributes, setAttributes, isSelected } ) {
		const { area, hasAllLevels } = attributes;
		const areas = useAreas( isSelected );
		const options = [
			{ value: '', label: __( 'The area of this page', 'intrapress' ) },
			{ value: 'own', label: __( 'The areas of whoever reads', 'intrapress' ) },
			...( areas || [] ).map( ( { key, name } ) => ( { value: key, label: decodeEntities( name ) } ) ),
		];
		if ( ! options.some( ( { value } ) => value === area ) ) {
			// Without it the browser would show the first choice. While the areas are loaded nobody knows more.
			options.push( { value: area, label: areas ? __( 'An area without info pages for you', 'intrapress' ) : __( 'Loading…', 'intrapress' ) } );
		}

		return el(
			InspectorControls,
			null,
			el(
				PanelBody,
				{ title: __( 'Settings', 'intrapress' ) },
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
		return el(
			Disabled,
			null,
			el( ServerSideRender, {
				block: name,
				attributes,
				urlQueryArgs: postId ? { post_id: postId } : {},
				EmptyResponsePlaceholder: () => el( 'p', null, empty ),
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
			const empty = attributes.area
				? __( 'Info pages: nothing to show for you here.', 'intrapress' )
				: __( 'The info pages of the area appear here, on a page that belongs to one.', 'intrapress' );

			return el(
				Fragment,
				null,
				el( Settings, props ),
				el( 'div', useBlockProps(), el( Preview, { name, attributes: { area: attributes.area || sender, hasAllLevels: attributes.hasAllLevels }, postId, empty } ) )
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
