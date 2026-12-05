(function (blocks, blockEditor, components, element, i18n) {
	'use strict';

	const { registerBlockType } = blocks;
	const { useBlockProps } = blockEditor;
	const { SelectControl, TextareaControl } = components;
	const { createElement: el, Fragment } = element;
	const { __ } = i18n;

	// Keep WordPress shortcodes and bare embed URLs literal through the_content.
	const escapeText = (text) => text
		.replaceAll('&', '&amp;')
		.replaceAll('<', '&lt;')
		.replaceAll('>', '&gt;')
		.replaceAll('[', '&#91;')
		.replaceAll(':', '&#58;');

	registerBlockType('luna-frontier/command', {
		edit({ attributes, setAttributes, name }) {
			const { environment, command, description } = attributes;
			const environments = blocks.getBlockType(name).attributes.environment.enum;
			const blockProps = useBlockProps();

			return el('div', blockProps,
				el(SelectControl, {
					label: __('実行環境', 'node'),
					value: environment,
					options: environments.map((value) => ({
						value,
						label: value === 'other' ? __('その他', 'node') : value,
					})),
					onChange: (value) => setAttributes({ environment: value }),
				}),
				el(TextareaControl, {
					label: __('コマンド本文', 'node'),
					className: 'lf-command-editor__body',
					value: command,
					rows: 6,
					spellCheck: false,
					onChange: (value) => setAttributes({ command: value }),
				}),
				el(TextareaControl, {
					label: __('補足説明（任意）', 'node'),
					value: description,
					rows: 2,
					onChange: (value) => setAttributes({ description: value }),
				})
			);
		},

		save({ attributes: { command, description } }) {
			// Save escaped text in HTML so WordPress can display it without the theme
			// and Gutenberg can recover whitespace after WordPress's HTML filtering.
			return el(Fragment, null,
				el('pre', { className: 'lf-command__body' },
					el('code', {
						className: 'lf-command__text',
						dangerouslySetInnerHTML: { __html: escapeText(command) },
					})
				),
				description && el('p', {
					className: 'lf-command__description',
					dangerouslySetInnerHTML: { __html: escapeText(description) },
				})
			);
		},
	});
})(window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.element, window.wp.i18n);
