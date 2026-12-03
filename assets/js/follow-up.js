( function ( wp ) {
	const el = wp.element.createElement;
	const { Button, ComboboxControl, TextareaControl } = wp.components;

	function FollowUpPanel() {
		const [ search, setSearch ] = wp.element.useState( '' );
		const { value, records, selected } = wp.data.useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			const core = select( 'core' );
			const value = editor.getEditedPostAttribute( 'meta' )?._node_follow_up || {};
			const records = core.getEntityRecords( 'postType', 'post', {
				status: 'publish', search, per_page: 30, exclude: [ editor.getCurrentPostId() ], context: 'edit',
			} ) || [];
			const selected = value.target && core.getEntityRecord( 'postType', 'post', value.target );
			return { value, records, selected };
		}, [ search ] );
		const { editPost } = wp.data.useDispatch( 'core/editor' );
		const update = ( change ) => editPost( { meta: { _node_follow_up: { text: '', target: 0, ...value, ...change } } } );
		const targets = new Map();
		for ( const post of [ selected, ...records ] ) {
			if ( post && post.status === 'publish' && ! post.password ) {
				targets.set( post.id, { value: String( post.id ), label: post.title.raw || '#' + post.id } );
			}
		}
		return el( wp.editor.PluginDocumentSettingPanel, { name: 'follow-up', title: 'その後' },
			el( TextareaControl, { label: '追記文', value: value.text || '', onChange: ( text ) => update( { text } ) } ),
			el( ComboboxControl, { label: '続報記事', options: Array.from( targets.values() ),
				value: value.target ? String( value.target ) : null, onFilterValueChange: setSearch,
				onChange: ( id ) => update( { target: Number( id ) } ) } ),
			el( Button, { variant: 'link', disabled: ! value.text && ! value.target,
				onClick: () => update( { text: '', target: 0 } ) }, '設定を解除' )
		);
	}
	wp.plugins.registerPlugin( 'node-follow-up', { render: FollowUpPanel } );
} )( window.wp );
