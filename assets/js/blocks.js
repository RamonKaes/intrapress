/**
 * Blocks with what stands beside a news item, and the choice of a channel for the block Query Loop.
 *
 * It works without a build step, with the packages WordPress loads. Names and settings of the blocks come from their `block.json`, and the HTML from the server.
 *
 * @package IntraPress
 * @since 0.1.0
 */
( function ( wp ) {
	'use strict';

	const { __, sprintf } = wp.i18n;
	const { createElement: el, Fragment } = wp.element;
	const { useSelect } = wp.data;
	const { decodeEntities } = wp.htmlEntities;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { PanelBody, ToggleControl, TreeSelect } = wp.components;
	const { getBlockType, registerBlockType } = wp.blocks;

	const CHANNELS = 'intrapress_channel';
	const NOTHING = [];

	/**
	 * Returns the text of a block from a news item in the form of the REST API, empty for none. The end stands there in the time of the site and without a time zone, as in its panel.
	 */
	const TEXTS = {
		'intrapress/sender': ( item ) => item.sender_name,
		'intrapress/audience': ( item ) => ( item.audience || NOTHING ).map( ( rule ) => rule.label ).join( '; ' ),
		'intrapress/news-urgent': ( item ) => ( item.urgent ? __( 'Urgent', 'intrapress' ) : '' ),
		'intrapress/news-end': ( item ) => ( item.end ? item.end.slice( 0, 16 ).replace( 'T', ' ' ) : '' ),
		'intrapress/news-channels': ( item, channels ) => channels.filter( ( channel ) => ( item.channels || NOTHING ).includes( channel.id ) ).map( ( channel ) => channel.name ).join( ', ' ),
	};

	/**
	 * Returns all channels.
	 *
	 * @param {Function} select Access to the stores.
	 * @return {Array} None while they are loaded.
	 */
	function allChannels( select ) {
		return select( 'core' ).getEntityRecords( 'taxonomy', CHANNELS, { per_page: -1, context: 'view' } ) || NOTHING;
	}

	/**
	 * Shows a block with a text.
	 *
	 * @param {Object} props Properties of the block.
	 * @return {Object} Element.
	 */
	function TextBlock( { name, attributes, setAttributes, context } ) {
		const { postId, postType } = context;
		const text = useSelect(
			( select ) => {
				const item = postId && postType ? select( 'core' ).getEditedEntityRecord( 'postType', postType, postId ) : null;

				return item ? decodeEntities( TEXTS[ name ]( item, 'intrapress/news-channels' === name ? allChannels( select ) : NOTHING ) || '' ) : '';
			},
			[ name, postId, postType ]
		);
		const { title } = getBlockType( name );
		const hasLabel = undefined !== attributes.hasLabel;
		let shown = text;
		if ( text && attributes.hasLabel ) {
			/* translators: %s: name of the area in whose name a news item is written, such as "Sales, Hamburg". */
			shown = sprintf( 'intrapress/sender' === name ? __( 'From: %s', 'intrapress' ) : __( 'For: %s', 'intrapress' ), text );
		} else if ( ! text ) {
			/* translators: %s: name of a block, such as "Urgent Mark". */
			shown = postId ? sprintf( __( '%s: nothing for this item', 'intrapress' ), title ) : title;
		}

		return el(
			Fragment,
			null,
			hasLabel && el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Settings', 'intrapress' ) },
					el( ToggleControl, {
						label: __( 'Say what it is', 'intrapress' ),
						help: __( 'Sender and audience are areas both. Without the word in front, nobody knows which of them is meant.', 'intrapress' ),
						checked: attributes.hasLabel,
						onChange: ( isChecked ) => setAttributes( { hasLabel: isChecked } ),
						__nextHasNoMarginBottom: true,
					} )
				)
			),
			el( 'div', useBlockProps(), text && 'intrapress/news-urgent' === name ? el( 'strong', null, shown ) : shown )
		);
	}

	Object.keys( TEXTS ).forEach( ( name ) => registerBlockType( name, { edit: TextBlock, save: () => null } ) );

	/**
	 * Returns channels as a tree.
	 *
	 * @param {Array}  channels Channels.
	 * @param {number} parent   ID of the channel above, or 0.
	 * @return {Array} Tree in the form of `TreeSelect`.
	 */
	function toTree( channels, parent = 0 ) {
		return channels
			.filter( ( channel ) => channel.parent === parent )
			.map( ( channel ) => ( { id: String( channel.id ), name: decodeEntities( channel.name ), children: toTree( channels, channel.id ) } ) );
	}

	/**
	 * Shows the choice of the channel in the settings of a list.
	 *
	 * @param {Object} props Properties of the block Query Loop.
	 * @return {Object} Element.
	 */
	function ChannelControl( { attributes, setAttributes } ) {
		const { query } = attributes;
		const channels = useSelect( allChannels, [] );
		const [ chosen ] = ( query.channels && query.channels.terms ) || NOTHING;

		return el(
			InspectorControls,
			null,
			el(
				PanelBody,
				{ title: __( 'Channel', 'intrapress' ) },
				el( TreeSelect, {
					label: __( 'Channel', 'intrapress' ),
					help: chosen ? undefined : __( 'The list is empty until you choose a channel.', 'intrapress' ),
					noOptionLabel: __( 'Choose a channel', 'intrapress' ),
					tree: toTree( channels ),
					selectedId: chosen ? String( chosen ) : '',
					// The form of the parameter of the REST API, which the preview asks with.
					onChange: ( id ) => setAttributes( { query: { ...query, channels: id ? { terms: [ Number( id ) ], include_children: true } : undefined } } ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} )
			)
		);
	}

	wp.hooks.addFilter(
		'editor.BlockEdit',
		'intrapress/news-channel',
		wp.compose.createHigherOrderComponent(
			( BlockEdit ) => ( props ) => {
				const { query } = props.attributes;
				const isChannel = 'core/query' === props.name && query && 'channel' === query.section;

				return el( Fragment, null, el( BlockEdit, props ), isChannel && props.isSelected && el( ChannelControl, props ) );
			},
			'withChannelControl'
		)
	);
}( window.wp ) );
