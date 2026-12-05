( function ( wp ) {
	const el = wp.element.createElement;
	const { __ } = wp.i18n;
	const { PanelRow, ToggleControl, TextControl } = wp.components;
	const { PluginDocumentSettingPanel } = wp.editor;

	function ArticleSpoilerPanel() {
		const meta = wp.data.useSelect( ( select ) => select( 'core/editor' ).getEditedPostAttribute( 'meta' ), [] );
		const { editPost } = wp.data.useDispatch( 'core/editor' );
		if ( ! meta || ! Object.hasOwn( meta, '_luminous_article_spoiler' ) ) {
			return null;
		}
		return el( PluginDocumentSettingPanel, {
			name: 'luminous-article-spoiler', title: __( 'ネタバレ警告', 'luminous-interactivity' ),
		},
			el( PanelRow, null, el( ToggleControl, {
				label: __( '記事にネタバレ警告を表示', 'luminous-interactivity' ),
				checked: meta._luminous_article_spoiler,
				onChange: ( enabled ) => editPost( { meta: { _luminous_article_spoiler: enabled } } ),
			} ) ),
			meta._luminous_article_spoiler && el( TextControl, {
				label: __( '注意文（任意）', 'luminous-interactivity' ),
				help: __( '空欄の場合は標準の注意文を表示します。タイトル・アイキャッチ・手動抜粋は警告の前にも表示されるので、ネタバレを含めないでください。', 'luminous-interactivity' ),
				value: meta._luminous_article_spoiler_note,
				onChange: ( note ) => editPost( { meta: { _luminous_article_spoiler_note: note } } ),
			} )
		);
	}
	wp.plugins.registerPlugin( 'luminous-article-spoiler', { render: ArticleSpoilerPanel } );
} )( window.wp );
