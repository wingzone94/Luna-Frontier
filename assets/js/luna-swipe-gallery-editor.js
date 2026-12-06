/**
 * Luna Frontier — スワイプギャラリーブロック & 画像スポイラー（Gutenberg エディター）
 *
 * 1. `luna-frontier/swipe-gallery` ブロックの編集 UI と公開に近いプレビュー
 * 2. 既存 `core/image` ブロックへのネタバレ防止設定の拡張（save() を変更せず互換性を維持）
 */
(function (wp) {
	'use strict';

	if (!wp || !wp.blocks || !wp.element || !wp.blockEditor || !wp.components) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var RichText = wp.blockEditor.RichText;
	var MediaUpload = wp.blockEditor.MediaUpload;
	var MediaUploadCheck = wp.blockEditor.MediaUploadCheck;
	var MediaPlaceholder = wp.blockEditor.MediaPlaceholder;
	var PanelBody = wp.components.PanelBody;
	var Button = wp.components.Button;
	var ToggleControl = wp.components.ToggleControl;
	var TextControl = wp.components.TextControl;
	var TextareaControl = wp.components.TextareaControl;
	var SelectControl = wp.components.SelectControl;
	var Notice = wp.components.Notice;
	var addFilter = wp.hooks && wp.hooks.addFilter;
	var createHigherOrderComponent = wp.compose && wp.compose.createHigherOrderComponent;

	var DEFAULT_IMAGE_WARNING = 'この画像には重要な場面を含みます';
	var DEFAULT_GALLERY_WARNING = 'このギャラリーには重要な場面を含みます';
	var DEFAULT_BUTTON_LABEL = 'タップして表示';

	function normalizeMediaItem(item) {
		var url = item.url || '';
		if (item.sizes && item.sizes.large && item.sizes.large.url) {
			url = item.sizes.large.url;
		}
		var caption = '';
		if (typeof item.caption === 'string') {
			caption = item.caption;
		} else if (item.caption && typeof item.caption.raw === 'string') {
			caption = item.caption.raw;
		}

		return {
			id: item.id ? Number(item.id) : 0,
			url: url,
			alt: item.alt || '',
			caption: caption,
			credit: '',
			spoiler: false,
			spoilerWarning: DEFAULT_IMAGE_WARNING,
			spoilerButtonLabel: DEFAULT_BUTTON_LABEL,
		};
	}

	/* ==========================================================================
	 * 1. luna-frontier/swipe-gallery ブロック
	 * ========================================================================== */
	if (wp.blocks.getBlockType && wp.blocks.getBlockType('luna-frontier/swipe-gallery')) {
		wp.blocks.unregisterBlockType('luna-frontier/swipe-gallery');
	}

	registerBlockType('luna-frontier/swipe-gallery', {
		apiVersion: 3,
		title: 'スワイプギャラリー（Luna Frontier）',
		description: '複数枚の画像を1箇所にまとめてスワイプ・矢印で切り替えられるギャラリー。画像単位・全体のネタバレ防止に対応。',
		category: 'media',
		icon: 'images-alt2',
		keywords: ['ギャラリー', 'スワイプ', 'カルーセル', 'ネタバレ', 'スポイラー', 'swipe', 'gallery'],
		supports: {
			align: ['wide', 'full'],
			html: false,
		},
		attributes: {
			images: { type: 'array', default: [] },
			aspectRatio: { type: 'string', default: '16/9' },
			objectFit: { type: 'string', default: 'contain' },
			gallerySpoiler: { type: 'boolean', default: false },
			spoilerWarning: { type: 'string', default: DEFAULT_GALLERY_WARNING },
			spoilerButtonLabel: { type: 'string', default: DEFAULT_BUTTON_LABEL },
			ariaLabel: { type: 'string', default: '' },
		},

		edit: function (props) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var images = Array.isArray(attributes.images) ? attributes.images : [];
			var activeState = useState(0);
			var activeIndex = activeState[0];
			var setActiveIndex = activeState[1];
			var previewBlurState = useState(true);
			var previewBlur = previewBlurState[0];
			var setPreviewBlur = previewBlurState[1];

			var safeIndex = images.length > 0 ? Math.min(activeIndex, images.length - 1) : 0;
			var currentImage = images[safeIndex] || null;
			var blockProps = useBlockProps({ className: 'lf-sg-editor-root' });

			function onSelectNewImages(mediaList) {
				if (!Array.isArray(mediaList) || mediaList.length === 0) return;
				var next = images.concat(mediaList.map(normalizeMediaItem));
				setAttributes({ images: next });
				if (images.length === 0) {
					setActiveIndex(0);
				}
			}

			function updateImage(index, patch) {
				var next = images.map(function (img, i) {
					if (i !== index) return img;
					return Object.assign({}, img, patch);
				});
				setAttributes({ images: next });
			}

			function removeImage(index) {
				var next = images.filter(function (_, i) {
					return i !== index;
				});
				setAttributes({ images: next });
				if (safeIndex >= next.length) {
					setActiveIndex(Math.max(0, next.length - 1));
				}
			}

			function moveImage(index, delta) {
				var target = index + delta;
				if (target < 0 || target >= images.length) return;
				var next = images.slice();
				var temp = next[index];
				next[index] = next[target];
				next[target] = temp;
				setAttributes({ images: next });
				setActiveIndex(target);
			}

			function replaceImage(index, media) {
				if (!media || !media.url) return;
				var normalized = normalizeMediaItem(media);
				updateImage(index, {
					id: normalized.id,
					url: normalized.url,
					alt: normalized.alt || images[index].alt || '',
				});
			}

			var isCurrentBlurred =
				previewBlur &&
				currentImage &&
				(attributes.gallerySpoiler || currentImage.spoiler);

			var inspector = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: 'スワイプギャラリー設定', initialOpen: true },
					el(SelectControl, {
						label: '縦横比',
						value: attributes.aspectRatio || '16/9',
						options: [
							{ label: '16:9（ワイド・推奨）', value: '16/9' },
							{ label: '4:3（標準）', value: '4/3' },
							{ label: '3:2（写真）', value: '3/2' },
							{ label: '1:1（正方形）', value: '1/1' },
							{ label: '4:5（縦長）', value: '4/5' },
							{ label: '自動（最小高さを維持）', value: 'auto' },
						],
						onChange: function (val) {
							setAttributes({ aspectRatio: val });
						},
					}),
					el(SelectControl, {
						label: '表示方法',
						value: attributes.objectFit || 'contain',
						options: [
							{ label: '画像全体を表示（トリミングなし・デフォルト）', value: 'contain' },
							{ label: '枠いっぱいにトリミング（cover）', value: 'cover' },
						],
						onChange: function (val) {
							setAttributes({ objectFit: val });
						},
					}),
					el(ToggleControl, {
						label: 'ギャラリー全体をネタバレ防止',
						help: 'オンにするとギャラリー全体を初期状態でぼかし保護します（個別画像の保護状態とは区別されます）。',
						checked: !!attributes.gallerySpoiler,
						onChange: function (val) {
							setAttributes({ gallerySpoiler: !!val });
						},
					}),
					attributes.gallerySpoiler &&
						el(
							Fragment,
							null,
							el(TextControl, {
								label: 'ギャラリー全体の警告メッセージ',
								value: attributes.spoilerWarning || DEFAULT_GALLERY_WARNING,
								onChange: function (val) {
									setAttributes({ spoilerWarning: val });
								},
							}),
							el(TextControl, {
								label: 'ギャラリー全体の表示ボタン文言',
								value: attributes.spoilerButtonLabel || DEFAULT_BUTTON_LABEL,
								onChange: function (val) {
									setAttributes({ spoilerButtonLabel: val });
								},
							})
						),
					el(ToggleControl, {
						label: '非表示状態をプレビュー',
						checked: previewBlur,
						onChange: function (val) {
							setPreviewBlur(!!val);
						},
					}),
					el(
						Notice,
						{ status: 'info', isDismissible: false },
						'CSS のぼかしは読者の誤閲覧を防ぐための表示であり、アクセス制御ではありません。機密画像の保護には使用しないでください。'
					)
				),
				currentImage &&
					el(
						PanelBody,
						{
							title: '選択中の画像設定（' + (safeIndex + 1) + ' / ' + images.length + '）',
							initialOpen: true,
						},
						el(ToggleControl, {
							label: 'この画像をネタバレ防止',
							checked: !!currentImage.spoiler,
							onChange: function (val) {
								updateImage(safeIndex, { spoiler: !!val });
							},
						}),
						currentImage.spoiler &&
							el(
								Fragment,
								null,
								el(TextControl, {
									label: '警告メッセージ',
									value: currentImage.spoilerWarning || DEFAULT_IMAGE_WARNING,
									onChange: function (val) {
										updateImage(safeIndex, { spoilerWarning: val });
									},
								}),
								el(TextControl, {
									label: '表示ボタンの文言',
									value: currentImage.spoilerButtonLabel || DEFAULT_BUTTON_LABEL,
									onChange: function (val) {
										updateImage(safeIndex, { spoilerButtonLabel: val });
									},
								})
							),
						el(TextareaControl, {
							label: 'キャプション',
							value: currentImage.caption || '',
							rows: 2,
							onChange: function (val) {
								updateImage(safeIndex, { caption: val });
							},
						}),
						el(TextControl, {
							label: '代替テキスト（alt）',
							help: 'ネタバレ防止が有効な場合、解除前はスクリーンリーダーにも読み上げられません。',
							value: currentImage.alt || '',
							onChange: function (val) {
								updateImage(safeIndex, { alt: val });
							},
						}),
						el(TextControl, {
							label: '出典・クレジット',
							value: currentImage.credit || '',
							onChange: function (val) {
								updateImage(safeIndex, { credit: val });
							},
						})
					)
			);

			if (images.length === 0) {
				return el(
					'div',
					blockProps,
					inspector,
					el(MediaPlaceholder, {
						icon: 'images-alt2',
						labels: {
							title: 'スワイプギャラリー（Luna Frontier）',
							instructions: 'メディアライブラリから複数枚の画像を選択するか、ドラッグ＆ドロップして追加してください。',
						},
						allowedTypes: ['image'],
						accept: 'image/*',
						multiple: true,
						onSelect: onSelectNewImages,
					})
				);
			}

			var ratioStyle =
				attributes.aspectRatio && attributes.aspectRatio !== 'auto'
					? { aspectRatio: attributes.aspectRatio.replace('/', ' / ') }
					: { minHeight: '260px' };

			return el(
				'div',
				blockProps,
				inspector,
				el(
					'div',
					{ className: 'lf-sg-editor-card' },
					// 公開に近いプレビューステージ
					el(
						'div',
						{
							className:
								'lf-sg-editor-stage lf-sg-editor-stage--' +
								(attributes.objectFit === 'cover' ? 'cover' : 'contain') +
								(isCurrentBlurred ? ' is-blurred' : ''),
							style: ratioStyle,
						},
						images.length > 1 &&
							el(
								'div',
								{ className: 'lf-sg-editor-topbar' },
								el('span', { className: 'lf-sg-editor-pill lf-sg-editor-pill--primary' }, '複数枚の写真を表示中'),
								el('span', { className: 'lf-sg-editor-pill lf-sg-editor-pill--dark' }, safeIndex + 1 + ' / ' + images.length)
							),
						el('img', {
							src: currentImage.url,
							alt: currentImage.alt || '',
							className: 'lf-sg-editor-img',
						}),
						isCurrentBlurred &&
							el(
								'div',
								{ className: 'lf-sg-editor-spoiler-overlay' },
								el('span', { className: 'lf-sg-editor-spoiler-badge' }, 'ネタバレ防止'),
								el(
									'p',
									{ className: 'lf-sg-editor-spoiler-warning' },
									attributes.gallerySpoiler
										? attributes.spoilerWarning || DEFAULT_GALLERY_WARNING
										: currentImage.spoilerWarning || DEFAULT_IMAGE_WARNING
								),
								el(
									'span',
									{ className: 'lf-sg-editor-spoiler-cta' },
									attributes.gallerySpoiler
										? attributes.spoilerButtonLabel || DEFAULT_BUTTON_LABEL
										: currentImage.spoilerButtonLabel || DEFAULT_BUTTON_LABEL
								)
							),
						images.length > 1 &&
							el(
								'div',
								{ className: 'lf-sg-editor-arrows' },
								el(
									Button,
									{
										className: 'lf-sg-editor-arrow',
										disabled: safeIndex <= 0,
										onClick: function () {
											setActiveIndex(Math.max(0, safeIndex - 1));
										},
										'aria-label': '前の画像へ',
									},
									'‹'
								),
								el(
									Button,
									{
										className: 'lf-sg-editor-arrow',
										disabled: safeIndex >= images.length - 1,
										onClick: function () {
											setActiveIndex(Math.min(images.length - 1, safeIndex + 1));
										},
										'aria-label': '次の画像へ',
									},
									'›'
								)
							)
					),

					// ドットプレビュー
					images.length > 1 &&
						el(
							'div',
							{ className: 'lf-sg-editor-dots' },
							images.map(function (_, idx) {
								return el('button', {
									key: idx,
									type: 'button',
									className: 'lf-sg-editor-dot' + (idx === safeIndex ? ' is-active' : ''),
									onClick: function () {
										setActiveIndex(idx);
									},
									'aria-label': idx + 1 + '枚目の画像を選択',
								});
							})
						),

					// キャプション・クレジット（通常の画像ブロックと同様に画像直下で直接入力可能）
					el(
						'div',
						{ className: 'lf-sg-editor-footer' },
						RichText
							? el(RichText, {
									tagName: 'figcaption',
									className: 'lf-sg-editor-caption',
									placeholder: 'キャプションを追加…',
									value: currentImage.caption || '',
									onChange: function (val) {
										updateImage(safeIndex, { caption: val });
									},
									allowedFormats: ['core/bold', 'core/italic', 'core/link'],
							  })
							: el('input', {
									type: 'text',
									className: 'lf-sg-editor-caption-input',
									placeholder: 'キャプションを追加…',
									value: currentImage.caption || '',
									onChange: function (e) {
										updateImage(safeIndex, { caption: e.target.value });
									},
							  }),
						el('input', {
							type: 'text',
							className: 'lf-sg-editor-credit-input',
							placeholder: '出典・クレジットを追加（任意）…',
							'aria-label': '出典・クレジット',
							value: currentImage.credit || '',
							onChange: function (e) {
								updateImage(safeIndex, { credit: e.target.value });
							},
						})
					),

					// 画像リスト（追加・削除・並べ替え・差し替え）
					el(
						'div',
						{ className: 'lf-sg-editor-strip' },
						images.map(function (img, idx) {
							var isSelected = idx === safeIndex;
							return el(
								'div',
								{
									key: (img.id || 'url') + '-' + idx,
									className:
										'lf-sg-editor-thumb' +
										(isSelected ? ' is-selected' : '') +
										(img.spoiler ? ' is-spoiler' : ''),
									onClick: function () {
										setActiveIndex(idx);
									},
								},
								el('img', { src: img.url, alt: '' }),
								img.spoiler && el('span', { className: 'lf-sg-editor-thumb-flag' }, 'ネタバレ'),
								el(
									'div',
									{
										className: 'lf-sg-editor-thumb-actions',
										onClick: function (e) {
											e.stopPropagation();
										},
									},
									el(
										Button,
										{
											isSmall: true,
											disabled: idx === 0,
											onClick: function () {
												moveImage(idx, -1);
											},
											label: '左へ移動',
										},
										'←'
									),
									el(
										Button,
										{
											isSmall: true,
											disabled: idx === images.length - 1,
											onClick: function () {
												moveImage(idx, 1);
											},
											label: '右へ移動',
										},
										'→'
									),
									el(
										MediaUploadCheck,
										null,
										el(MediaUpload, {
											allowedTypes: ['image'],
											value: img.id || undefined,
											onSelect: function (media) {
												replaceImage(idx, media);
											},
											render: function (obj) {
												return el(
													Button,
													{
														isSmall: true,
														onClick: obj.open,
														label: '差し替え',
													},
													'差替'
												);
											},
										})
									),
									el(
										Button,
										{
											isSmall: true,
											isDestructive: true,
											onClick: function () {
												removeImage(idx);
											},
											label: '削除',
										},
										'×'
									)
								)
							);
						}),
						el(
							MediaUploadCheck,
							null,
							el(MediaUpload, {
								allowedTypes: ['image'],
								multiple: true,
								gallery: false,
								onSelect: onSelectNewImages,
								render: function (obj) {
									return el(
										Button,
										{
											variant: 'secondary',
											className: 'lf-sg-editor-add-btn',
											onClick: obj.open,
										},
										'+ 画像を追加'
									);
								},
							})
						)
					)
				)
			);
		},

		save: function () {
			return null;
		},
	});

	/* ==========================================================================
	 * 2. 既存 core/image ブロックのネタバレ防止拡張（互換性維持・save() 非改変）
	 * ========================================================================== */
	if (addFilter && createHigherOrderComponent) {
		addFilter(
			'blocks.registerBlockType',
			'luna-frontier/core-image-spoiler-attributes',
			function (settings, name) {
				if (name !== 'core/image') {
					return settings;
				}
				return Object.assign({}, settings, {
					attributes: Object.assign({}, settings.attributes, {
						lunaSpoiler: { type: 'boolean', default: false },
						lunaSpoilerWarning: { type: 'string', default: DEFAULT_IMAGE_WARNING },
						lunaSpoilerButtonLabel: { type: 'string', default: DEFAULT_BUTTON_LABEL },
					}),
				});
			}
		);

		var withImageSpoilerControls = createHigherOrderComponent(function (BlockEdit) {
			return function (props) {
				if (props.name !== 'core/image') {
					return el(BlockEdit, props);
				}

				var attrs = props.attributes || {};
				var setAttributes = props.setAttributes;
				var previewState = useState(true);
				var previewHidden = previewState[0];
				var setPreviewHidden = previewState[1];
				var isSpoiler = !!attrs.lunaSpoiler;

				return el(
					Fragment,
					null,
					el(
						'div',
						{
							className:
								'lf-core-image-spoiler-wrap' +
								(isSpoiler && previewHidden ? ' is-spoiler-preview' : ''),
							'data-lf-spoiler-cta': attrs.lunaSpoilerButtonLabel || DEFAULT_BUTTON_LABEL,
						},
						el(BlockEdit, props)
					),
					el(
						InspectorControls,
						null,
						el(
							PanelBody,
							{ title: 'ネタバレ防止（Luna Frontier）', initialOpen: isSpoiler },
							el(ToggleControl, {
								label: 'ネタバレ防止を有効にする',
								help: '読者が明示的に表示ボタンを押すまで画像をぼかし、キャプション・代替テキストも隠します。',
								checked: isSpoiler,
								onChange: function (val) {
									setAttributes({ lunaSpoiler: !!val });
								},
							}),
							isSpoiler &&
								el(
									Fragment,
									null,
									el(TextControl, {
										label: '警告メッセージ',
										value: attrs.lunaSpoilerWarning || DEFAULT_IMAGE_WARNING,
										onChange: function (val) {
											setAttributes({ lunaSpoilerWarning: val });
										},
									}),
									el(TextControl, {
										label: '表示ボタンの文言',
										value: attrs.lunaSpoilerButtonLabel || DEFAULT_BUTTON_LABEL,
										onChange: function (val) {
											setAttributes({ lunaSpoilerButtonLabel: val });
										},
									}),
									el(ToggleControl, {
										label: '非表示状態のプレビュー',
										checked: previewHidden,
										onChange: function (val) {
											setPreviewHidden(!!val);
										},
									}),
									el(
										Notice,
										{ status: 'info', isDismissible: false },
										'CSS のぼかしはアクセス制御ではありません。機密画像の保護には使用しないでください。'
									)
								)
						)
					)
				);
			};
		}, 'withImageSpoilerControls');

		addFilter('editor.BlockEdit', 'luna-frontier/core-image-spoiler-edit', withImageSpoilerControls);
	}
})(window.wp);
