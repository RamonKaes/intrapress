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

	const apiFetch = wp.apiFetch;
	const { __, sprintf } = wp.i18n;
	const { createElement: el, Fragment, useMemo, useState } = wp.element;
	const { useDispatch, useRegistry, useSelect } = wp.data;
	const { escapeHTML } = wp.escapeHtml;
	const { decodeEntities } = wp.htmlEntities;
	const { BlockControls, BlockEditorProvider, BlockList, InspectorControls, useBlockProps } = wp.blockEditor;
	const { Button, PanelBody, Placeholder, ToggleControl, ToolbarButton, TreeSelect } = wp.components;
	const { getBlockType, registerBlockType } = wp.blocks;
	const { createHigherOrderComponent, useRefEffect } = wp.compose;
	const { addQueryArgs, getQueryArgs } = wp.url;

	const ALL_CHANNELS = [ 'taxonomy', 'intrapress_channel', { per_page: -1, context: 'view' } ];
	const NOTHING = [];

	/**
	 * Says what the names are: the text with the word in front, and the switch that leaves it out.
	 */
	const LABELS = {
		/* translators: %s: name of the area in whose name a news item is written, such as "Sales, Hamburg". */
		'intrapress/sender': [ __( 'From: %s', 'intrapress' ), __( 'Show “From:” in front', 'intrapress' ) ],
		/* translators: %s: for whom a news item is meant, such as "Sales with sub-departments at Hamburg". */
		'intrapress/audience': [ __( 'For: %s', 'intrapress' ), __( 'Show “For:” in front', 'intrapress' ) ],
		/* translators: %s: names of the channels in which a news item stands, such as "IT Notices, Staff Magazine". */
		'intrapress/news-channels': [ __( 'Channels: %s', 'intrapress' ), __( 'Show “Channels:” in front', 'intrapress' ) ],
	};

	/**
	 * Returns the text of a block from a news item in the form of the REST API, empty for none. The end stands there in the time of the site and without a time zone, as in its panel.
	 */
	const TEXTS = {
		'intrapress/sender': ( item ) => item.sender_name,
		'intrapress/audience': ( item ) => ( item.audience || NOTHING ).map( ( rule ) => rule.text ).join( '; ' ),
		'intrapress/news-urgent': ( item ) => ( item.urgent ? __( 'Urgent', 'intrapress' ) : '' ),
		'intrapress/news-end': ( item ) => ( item.end ? item.end.slice( 0, 16 ).replace( 'T', ' ' ) : '' ),
		'intrapress/news-channels': ( item, channels ) => channels.filter( ( channel ) => ( item.channels || NOTHING ).includes( channel.id ) ).map( ( channel ) => channel.name ).join( ', ' ),
	};

	/**
	 * Tells whether a request is the one the Query Loop sends for the preview of a list with news: one of a section, or the archive in its template.
	 *
	 * @param {Object} options Options of the request.
	 * @return {boolean} Whether it is.
	 */
	function isForPreview( { path, method = 'GET', parse } ) {
		if ( false !== parse || 'GET' !== method || 'string' !== typeof path || ! path.startsWith( '/intrapress/v1/news?' ) ) {
			return false;
		}
		const asked = getQueryArgs( path );

		return 'edit' === asked.context && ( 'section' in asked || 'intrapress_news' === asked.postType ) && ! ( '_fields' in asked || '_envelope' in asked );
	}

	/**
	 * Tells whether WordPress has refused a list because the person may change no item at all. Any other error says nothing about the right, not even another one with the status 403.
	 *
	 * @param {*} error What the request has thrown.
	 * @return {Promise<boolean>} Whether it has.
	 */
	async function isRefusal( error ) {
		try {
			return 'rest_forbidden_context' === ( await error.clone().json() ).code;
		} catch {
			return false;
		}
	}

	/**
	 * Returns the items of an answer and leaves the answer unread.
	 *
	 * @param {Response} answer Answer of the server.
	 * @return {Promise<Object[]|null>} Items, or null if it is no list.
	 */
	async function itemsOf( answer ) {
		try {
			const items = await answer.clone().json();
			return Array.isArray( items ) ? items : null;
		} catch {
			return null;
		}
	}

	/**
	 * Lets the preview of a list show the items the page shows to the same person.
	 *
	 * WordPress asks for the items of a Query Loop as somebody who wants to change them. Whoever may change none gets an error, and the list keeps loading; whoever may change some gets only those. Then the ones they may read are asked for as well, as on the page, and stand in for those that are missing.
	 *
	 * @param {Object}   options Options of the request.
	 * @param {Function} next    What sends it.
	 * @return {Promise<Response>} Answer of the server, or an answer with the items of both.
	 */
	async function addReadable( options, next ) {
		if ( ! isForPreview( options ) ) {
			return next( options );
		}
		const { path } = options;
		let answer, refusal;
		try {
			answer = await next( { ...options } );
		} catch ( error ) {
			if ( ! ( await isRefusal( error ) ) ) {
				throw error;
			}
			refusal = error;
		}
		const editable = refusal ? [] : await itemsOf( answer );
		if ( answer && ( ! editable || editable.length >= Number( getQueryArgs( path ).per_page ) || editable.length === Number( answer.headers.get( 'X-WP-Total' ) ) ) ) {
			return answer;
		}
		let toRead, readable;
		try {
			toRead = await next( { ...options, path: addQueryArgs( path, { context: 'view' } ) } );
			readable = await itemsOf( toRead );
		} catch {
			// As if nobody had asked for them.
		}
		if ( ! readable ) {
			if ( refusal ) {
				throw refusal;
			}
			return answer;
		}
		const items = readable.map( ( item ) => editable.find( ( { id } ) => id === item.id ) || forPreview( item ) );
		// Without the link to the next page: WordPress would follow it to items without a text to edit.
		const numbers = [ 'X-WP-Total', 'X-WP-TotalPages' ].map( ( name ) => [ name, toRead.headers.get( name ) ] ).filter( ( [ , value ] ) => value );

		return new window.Response( JSON.stringify( items ), { status: 200, headers: answer ? answer.headers : numbers } );
	}

	/**
	 * Returns an item somebody may only read in the form the blocks of WordPress expect. They look for the text as it was written first, and show what readers see if it is empty.
	 *
	 * The editor keeps what it gets as the text to edit, by the ID of the item. So this one has an ID that no item has: under its own, an item that is open, or is opened next, would be empty, and saved like that.
	 *
	 * @param {Object} item Item.
	 * @return {Object} The same with empty texts for editing, and its ID below zero.
	 */
	function forPreview( item ) {
		const texts = [ 'title', 'content', 'excerpt' ].filter( ( name ) => item[ name ] ).map( ( name ) => [ name, { ...item[ name ], raw: '' } ] );

		return { ...item, ...Object.fromEntries( texts ), id: -item.id };
	}

	apiFetch.use( addReadable );

	/**
	 * Returns all channels.
	 *
	 * @param {Function} select Access to the stores.
	 * @return {Array} None while they are loaded.
	 */
	function allChannels( select ) {
		return select( 'core' ).getEntityRecords( ...ALL_CHANNELS ) || NOTHING;
	}

	/**
	 * Shows a block with a text.
	 *
	 * @param {Object} props Properties of the block.
	 * @return {Object} Element.
	 */
	function TextBlock( { name, attributes, setAttributes, context, isSelected } ) {
		const { postId, postType } = context;
		const text = useSelect(
			( select ) => {
				const item = postId && postType ? select( 'core' ).getEditedEntityRecord( 'postType', postType, postId ) : null;

				return item ? decodeEntities( TEXTS[ name ]( item, 'intrapress/news-channels' === name ? allChannels( select ) : NOTHING ) || '' ) : '';
			},
			[ name, postId, postType ]
		);
		const { title } = getBlockType( name );
		const [ label, switchLabel ] = LABELS[ name ] || NOTHING;
		let shown = text;
		if ( text && attributes.hasLabel ) {
			shown = sprintf( label, text );
		} else if ( ! text ) {
			// A template has no item and shows the name of the block. An item without such a text shows nothing, as on the page, until somebody chooses the block in the list view.
			shown = title;
			if ( postId && postType && 'intrapress_news' !== postType ) {
				/* translators: %s: name of a block, such as "Urgent Mark". */
				shown = sprintf( __( '%s: works only in a news item and in a list of news', 'intrapress' ), title );
			} else if ( postId ) {
				/* translators: %s: name of a block, such as "Urgent Mark". */
				shown = isSelected ? sprintf( __( '%s: nothing for this item', 'intrapress' ), title ) : '';
			}
		}

		return el(
			Fragment,
			null,
			label && el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Settings', 'intrapress' ) },
					el( ToggleControl, {
						label: switchLabel,
						help: __( 'Sender, audience and channels are all names. Without the word in front, nobody knows which of them is meant.', 'intrapress' ),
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
	 * Returns the channel of a list.
	 *
	 * @param {Object} query Attribute of the block Query Loop.
	 * @return {number|undefined} ID, if one is chosen.
	 */
	function chosenChannel( query ) {
		return ( ( query.channels && query.channels.terms ) || NOTHING )[ 0 ];
	}

	/**
	 * Returns what changes the channel of a list, and names it in the heading if nobody has written another one there. Both are one step for "Undo".
	 *
	 * @param {Object} props Properties of the block Query Loop.
	 * @return {Function} Takes the ID of a channel.
	 */
	function useChannel( { attributes, clientId, setAttributes } ) {
		const { query } = attributes;
		const { batch, dispatch, select } = useRegistry();
		const channels = useSelect( allChannels, [] );
		// Without a channel it is the heading a new list has.
		const headingOf = ( id ) => decodeEntities( ( channels.find( ( channel ) => channel.id === id ) || { name: __( 'News', 'intrapress' ) } ).name );

		return ( id ) => {
			const heading = select( 'core/block-editor' ).getBlocks( clientId ).find( ( block ) => 'core/heading' === block.name );
			const before = headingOf( chosenChannel( query ) );
			batch( () => {
				// The form of the parameter of the REST API, which the preview asks with.
				setAttributes( { query: { ...query, channels: { terms: [ id ], include_children: true } } } );
				if ( heading && decodeEntities( String( heading.attributes.content ) ) === before ) {
					dispatch( 'core/block-editor' ).updateBlockAttributes( heading.clientId, { content: escapeHTML( headingOf( id ) ) } );
				}
			} );
		};
	}

	/**
	 * Returns why there is no channel to choose from, or an empty text if there is one or nobody knows yet.
	 *
	 * @param {Function} select Selects a store.
	 * @return {string} Reason.
	 */
	function reasonForNone( select ) {
		const { getEntityRecords, hasFinishedResolution } = select( 'core' );
		const channels = getEntityRecords( ...ALL_CHANNELS );
		if ( channels ) {
			return channels.length ? '' : __( 'There are no channels yet. Intranet administrators add them under News > Channels.', 'intrapress' );
		}

		return hasFinishedResolution( 'getEntityRecords', ALL_CHANNELS ) ? __( 'The channels cannot be loaded. Perhaps they are switched off under Settings > IntraPress.', 'intrapress' ) : '';
	}

	/**
	 * Shows the channels to choose from. If the chosen one was deleted, none is chosen: the browser would show the first one instead, and choosing that would change nothing.
	 *
	 * @param {Object}           props          Properties.
	 * @param {number|undefined} props.chosen   ID of the channel that is chosen.
	 * @param {Function}         props.onChoose Takes the ID of another one, or 0 for none.
	 * @param {boolean}          props.hasNone  Whether none can be chosen.
	 * @return {Object} Element.
	 */
	function ChannelSelect( { chosen, onChoose, hasNone } ) {
		const channels = useSelect( allChannels, [] );
		const isThere = channels.some( ( channel ) => channel.id === chosen );

		return el( TreeSelect, {
			label: __( 'Channel', 'intrapress' ),
			help: useSelect( reasonForNone, [] ) || undefined,
			noOptionLabel: hasNone || ! isThere ? __( 'Choose a channel', 'intrapress' ) : undefined,
			tree: toTree( channels ),
			selectedId: isThere ? String( chosen ) : '',
			onChange: ( id ) => onChoose( Number( id ) ),
			__next40pxDefaultSize: true,
			__nextHasNoMarginBottom: true,
		} );
	}

	/**
	 * Shows a form for the channel in the place of the list. It waits for its button: with the keyboard each arrow key names another channel.
	 *
	 * @param {Object}   props          Properties.
	 * @param {Function} props.onChoose Takes the ID of the channel.
	 * @param {Function} props.onCancel Closes the form without a change. Missing if the list has no channel yet.
	 * @param {number}   props.chosen   ID of the channel the list has.
	 * @return {Object} Element.
	 */
	function ChannelForm( { chosen, onChoose, onCancel } ) {
		const [ id, setId ] = useState( chosen );
		// In a page the editor takes the arrow keys to go from block to block, also from a list of options. Without this nobody could choose with the keyboard.
		const keepArrows = useRefEffect( ( element ) => {
			const keep = ( event ) => {
				if ( [ 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight' ].includes( event.key ) ) {
					event.stopPropagation();
				}
			};
			element.addEventListener( 'keydown', keep );

			return () => element.removeEventListener( 'keydown', keep );
		}, [] );
		const blockProps = useBlockProps();
		const isThere = useSelect( allChannels, [] ).some( ( channel ) => channel.id === id );
		const reason = useSelect( reasonForNone, [] );

		return el(
			'div',
			blockProps,
			el(
				Placeholder,
				{
					isColumnLayout: true,
					label: __( 'News of a Channel', 'intrapress' ),
					instructions: reason || __( 'Choose the channel whose news this list shows.', 'intrapress' ),
				},
				! reason && el( 'div', { ref: keepArrows }, el( ChannelSelect, { chosen: id, onChoose: setId, hasNone: true } ) ),
				el(
					'div',
					null,
					! reason && el( Button, { variant: 'primary', disabled: ! isThere, accessibleWhenDisabled: true, onClick: () => onChoose( id ), __next40pxDefaultSize: true }, __( 'Show This Channel', 'intrapress' ) ),
					onCancel && el( Button, { variant: 'tertiary', onClick: onCancel, __next40pxDefaultSize: true }, __( 'Cancel', 'intrapress' ) )
				)
			)
		);
	}

	/**
	 * Tells whether a block is shown to choose from, as in a list of designs.
	 *
	 * WordPress says so of more than that: also of the whole content in the Site Editor before somebody clicks into it, of its revisions, and of all pages in a list of pages but one. The blocks of these are in the store of the editor. Those of a design are only in a store of their own.
	 *
	 * @param {string} clientId ID of the block.
	 * @return {boolean} Whether it is.
	 */
	function useIsDesign( clientId ) {
		return useSelect(
			( select ) => {
				const settings = select( 'core/block-editor' ).getSettings();

				// The name before WordPress 6.8. Asking for the old one where there is a new one makes WordPress warn.
				return Boolean( 'isPreviewMode' in settings ? settings.isPreviewMode : settings.__unstableIsPreviewMode ) && ! wp.data.select( 'core/block-editor' ).getBlockName( clientId );
			},
			[ clientId ]
		);
	}

	/**
	 * Shows what a list without a channel looks like, with the news for everybody. It is for the choice of a design, where the form would look the same for each of them.
	 *
	 * The list in it stands in a store of its own, so nothing of this gets into the page.
	 *
	 * @param {Object} props          Properties.
	 * @param {string} props.clientId ID of the block Query Loop.
	 * @return {Object} Element.
	 */
	function DesignPreview( { clientId } ) {
		const { block, settings } = useSelect(
			( select ) => {
				const { getBlock, getSettings } = select( 'core/block-editor' );

				return { block: getBlock( clientId ), settings: getSettings() };
			},
			[ clientId ]
		);
		const value = useMemo( () => [ { ...block, attributes: { ...block.attributes, query: { ...block.attributes.query, section: 'organization' } } } ], [ block ] );

		return el( 'div', useBlockProps(), el( BlockEditorProvider, { value, settings }, el( BlockList, { renderAppender: false } ) ) );
	}

	/**
	 * Shows a list of a channel, or the form as long as it has none. A list whose design was changed has lost its channel. WordPress 7.2 then hides the settings of the block, since it comes from a pattern, so the toolbar has a button for the form as well.
	 *
	 * @param {Object}   props           Properties.
	 * @param {Function} props.BlockEdit What shows the block.
	 * @param {Object}   props.block     Properties of the block Query Loop.
	 * @return {Object} Element.
	 */
	function ChannelList( { BlockEdit, block } ) {
		const [ isOpen, setIsOpen ] = useState( false );
		const change = useChannel( block );
		const chosen = chosenChannel( block.attributes.query );
		const { selectBlock } = useDispatch( 'core/block-editor' );
		const isDesign = useIsDesign( block.clientId );
		if ( ! chosen && isDesign ) {
			return el( DesignPreview, { clientId: block.clientId } );
		}
		if ( ! chosen || isOpen ) {
			const close = () => {
				setIsOpen( false );
				// The button that was pressed is gone. This gives the focus to the list, also if it was chosen with a click before.
				selectBlock( block.clientId );
			};

			return el( ChannelForm, {
				chosen,
				onChoose: ( id ) => {
					change( id );
					close();
				},
				onCancel: chosen ? close : undefined,
			} );
		}

		return el(
			Fragment,
			null,
			el( BlockEdit, block ),
			block.isSelected && el( BlockControls, { group: 'other' }, el( ToolbarButton, { onClick: () => setIsOpen( true ) }, __( 'Change channel', 'intrapress' ) ) ),
			block.isSelected && el( InspectorControls, null, el( PanelBody, { title: __( 'Channel', 'intrapress' ) }, el( ChannelSelect, { chosen, onChoose: ( id ) => id && change( id ) } ) ) )
		);
	}

	wp.hooks.addFilter(
		'editor.BlockEdit',
		'intrapress/news-channel',
		createHigherOrderComponent(
			( BlockEdit ) => ( props ) => {
				const { query } = props.attributes;

				return 'core/query' === props.name && query && 'channel' === query.section ? el( ChannelList, { BlockEdit, block: props } ) : el( BlockEdit, props );
			},
			'withChannelControl'
		)
	);

	/**
	 * Says in the place of the items why there are none.
	 *
	 * @param {Object} props      Properties.
	 * @param {string} props.text What it says.
	 * @return {Object} Element.
	 */
	function NoItems( { text } ) {
		return el( 'p', useBlockProps(), text );
	}

	/**
	 * Shows the items of a list with the news of the area of the page. The editor knows the area before it is saved, so it gets into the request here, and never into the list itself.
	 *
	 * Where no area is known, it says so. Where a design is chosen it shows the news for everybody instead, as a list without a channel does. In a template or a pattern there is no page, so it shows them as examples: without items the block of WordPress would have no settings there.
	 *
	 * @param {Object}   props           Properties.
	 * @param {Function} props.BlockEdit What shows the block.
	 * @param {Object}   props.block     Properties of the block with the items.
	 * @return {Object} Element.
	 */
	function AreaItems( { BlockEdit, block } ) {
		const { postId, postType } = block.context;
		const area = useSelect(
			( select ) => {
				const page = postId && postType ? select( 'core' ).getEditedEntityRecord( 'postType', postType, postId ) : null;

				return page ? page.sender : undefined;
			},
			[ postId, postType ]
		);
		const isDesign = useIsDesign( block.clientId );
		const context = useMemo( () => ( { ...block.context, query: { ...block.context.query, ...( area ? { area } : { section: 'organization' } ) } } ), [ block.context, area ] );

		const items = el( BlockEdit, { ...block, context } );
		if ( area || isDesign ) {
			return items;
		}
		if ( ! postId ) {
			return el( Fragment, null, el( 'p', null, __( 'On a page that belongs to an area, the news of that area appears in this place. The items below are examples.', 'intrapress' ) ), items );
		}

		return el( NoItems, {
			text: undefined === area
				? __( 'On a page that belongs to an area, the news of that area appears in this place.', 'intrapress' )
				: __( 'No area is chosen here yet. As soon as there is one, its news appears in this place.', 'intrapress' ),
		} );
	}

	wp.hooks.addFilter(
		'editor.BlockEdit',
		'intrapress/news-area',
		createHigherOrderComponent(
			( BlockEdit ) => ( props ) => {
				const query = props.context && props.context.query;

				return 'core/post-template' === props.name && query && 'intrapress_news' === query.postType && 'area' === query.section ? el( AreaItems, { BlockEdit, block: props } ) : el( BlockEdit, props );
			},
			'withAreaOfPage'
		)
	);
}( window.wp ) );
