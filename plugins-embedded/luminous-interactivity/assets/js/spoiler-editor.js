(function (wp) {
	'use strict';

	const { registerBlockType } = wp.blocks;
	const { InnerBlocks, InspectorControls, RichTextToolbarButton, useBlockProps } = wp.blockEditor;
	const { PanelBody, SelectControl } = wp.components;
	const { createElement: el, Fragment } = wp.element;
	const { registerFormatType, toggleFormat } = wp.richText;
	const { __ } = wp.i18n;
	const name = 'node/spoiler';
	const title = __('ネタバレ', 'luminous-interactivity');

	registerFormatType(name, {
		title,
		tagName: 'span',
		className: 'node-spoiler-inline',
		edit({ isActive, value, onChange }) {
			return el(RichTextToolbarButton, {
				icon: 'hidden',
				title,
				isActive,
				disabled: value.start === value.end,
				onClick() {
					if (value.start === value.end) return;
					const result = toggleFormat(value, { type: name, title });
					if (!isActive) {
						// Keep the disclosure outside links even when only part of a link is selected.
						for (let index = value.start; index < value.end; index++) {
							const formats = result.formats[index];
							const spoiler = formats.find((format) => format.type === name);
							if (spoiler) {
								result.formats[index] = [spoiler, ...formats.filter((format) => format !== spoiler)];
							}
						}
					}
					onChange(result);
				},
			});
		},
	});

	registerBlockType(name, {
		edit({ attributes, setAttributes }) {
			const blockProps = useBlockProps();
			return el(Fragment, null,
				el(InspectorControls, null,
					el(PanelBody, { title },
						el(SelectControl, {
							label: __('表示方式', 'luminous-interactivity'),
							value: attributes.mode,
							options: [
								{ label: __('黒塗り', 'luminous-interactivity'), value: 'blackout' },
								{ label: __('ぼかし', 'luminous-interactivity'), value: 'blur' },
							],
							onChange: (mode) => setAttributes({ mode }),
						})
					)
				),
				el('div', blockProps,
					el('p', { className: 'node-spoiler-block__caption' }, title),
					el(InnerBlocks, { template: [['core/paragraph']] })
				)
			);
		},
		save({ attributes }) {
			const mode = attributes.mode === 'blur' ? 'blur' : 'blackout';
			return el('details', useBlockProps.save({ className: 'is-style-' + mode }),
				el('summary', null, 'ネタバレ'),
				el('div', { className: 'node-spoiler-block__content' }, el(InnerBlocks.Content))
			);
		},
	});
})(window.wp);
