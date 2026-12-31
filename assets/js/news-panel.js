/**
 * Panel of the block editor that says where a news item stands in lists: urgent, pinned and until when.
 *
 * It works without a build step, with the packages WordPress loads. The texts and the time zone come from `News_Form`. What is missing is said when the item is published.
 *
 * @package IntraPress
 * @since 0.1.0
 */
( function ( wp, settings ) {
	'use strict';

	const { __ } = wp.i18n;
	const { createElement: el } = wp.element;
	const { useDispatch, useSelect } = wp.data;
	const { CheckboxControl, Flex, TextControl } = wp.components;
	const { PluginDocumentSettingPanel } = wp.editor;

	/**
	 * Shows the panel of an item.
	 *
	 * @return {Object} Element.
	 */
	function NewsPanel() {
		const { urgent, pinned, end } = useSelect( ( select ) => {
			const { getEditedPostAttribute } = select( 'core/editor' );

			return { urgent: getEditedPostAttribute( 'urgent' ), pinned: getEditedPostAttribute( 'pinned' ), end: getEditedPostAttribute( 'end' ) || '' };
		}, [] );
		const { editPost } = useDispatch( 'core/editor' );
		const isMissing = urgent && '' === end;

		return el(
			PluginDocumentSettingPanel,
			{ name: 'news', title: __( 'Place in lists', 'intrapress' ) },
			el(
				Flex,
				{ direction: 'column', gap: 4, align: 'stretch' },
				el( CheckboxControl, {
					label: __( 'Urgent', 'intrapress' ),
					help: __( 'Stands in front of all others until its end.', 'intrapress' ),
					checked: !! urgent,
					onChange: ( isChecked ) => editPost( { urgent: isChecked } ),
					__nextHasNoMarginBottom: true,
				} ),
				el( CheckboxControl, {
					label: __( 'Pinned', 'intrapress' ),
					help: __( 'Stands in front of those that are not pinned.', 'intrapress' ),
					checked: !! pinned,
					onChange: ( isChecked ) => editPost( { pinned: isChecked } ),
					__nextHasNoMarginBottom: true,
				} ),
				el( TextControl, {
					label: __( 'End', 'intrapress' ),
					help: settings.help + ( isMissing ? ' ' + __( 'Without an end it does not count as urgent.', 'intrapress' ) : '' ),
					type: 'datetime-local',
					// The REST API has the seconds as well, which are always zero.
					value: end.slice( 0, 16 ),
					onChange: ( value ) => editPost( { end: value ? `${ value.slice( 0, 16 ) }:00` : '' } ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} )
			)
		);
	}

	/**
	 * Shows the panel while the editor has news. In the same editor somebody can edit a pattern or a template, which has none of the fields.
	 *
	 * @return {Object|null} Element.
	 */
	function OwnType() {
		const { id, type } = useSelect( ( select ) => ( { id: select( 'core/editor' ).getCurrentPostId(), type: select( 'core/editor' ).getCurrentPostType() } ), [] );

		return settings.type === type ? el( NewsPanel, { key: id } ) : null;
	}

	wp.plugins.registerPlugin( 'intrapress-news', { render: OwnType, icon: 'megaphone' } );
}( window.wp, window.intrapressNews ) );
