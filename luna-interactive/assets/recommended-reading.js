(() => {
	const { apiFetch, blocks, blockEditor, components, element, i18n, url } = wp;
	const ServerSideRender = wp.serverSideRender;
	const { createElement: el, useEffect, useRef, useState } = element;
	const { Button, Notice, SelectControl, TextControl } = components;
	const { __, sprintf } = i18n;
	const domain = 'luna-interactive';
	const name = 'luna-interactive/recommended-reading';
	const path = '/luna-interactive/v1/recommended-reading';
	const maxItems = 5;

	function Edit({ attributes, setAttributes }) {
		const { heading, items } = attributes;
		const atLimit = items.length >= maxItems;
		const positions = items.map((item, index) => ({
			label: sprintf(__('%d番目', domain), index + 1),
			value: String(index),
		}));
		const wrapper = blockEditor.useBlockProps({ className: 'luna-reading-editor' });
		const [term, setTerm] = useState('');
		const [matches, setMatches] = useState([]);
		const [selectedPosts, setSelectedPosts] = useState([]);
		const [status, setStatus] = useState('');
		const [error, setError] = useState('');
		const [busy, setBusy] = useState(false);
		const currentItems = useRef(items);
		const searchInput = useRef(null);
		currentItems.current = items;

		function updateItems(next) {
			currentItems.current = next;
			setAttributes({ items: next });
		}

		function updateItem(id, changes) {
			updateItems(currentItems.current.map((item) => item.id === id ? { ...item, ...changes } : item));
		}

		useEffect(() => {
			let active = true;
			setMatches([]);
			if (!term.trim()) {
				setStatus('');
				return;
			}
			setStatus(__('検索中…', domain));
			const request = setTimeout(() => {
				apiFetch({ path: url.addQueryArgs(path, { search: term.trim() }) }).then((posts) => {
					if (active) {
						setMatches(posts);
						setStatus(posts.length ? sprintf(__('検索結果 %d 件', domain), posts.length) : __('該当する記事がありません。', domain));
					}
				}).catch(() => {
					if (active) setStatus(__('記事検索に失敗しました。', domain));
				});
			}, 300);
			return () => {
				active = false;
				clearTimeout(request);
			};
		}, [term]);

		const itemIds = items.map(({ id }) => id).sort((a, b) => a - b).join(',');
		useEffect(() => {
			if (!itemIds) return;
			let active = true;
			apiFetch({ path: url.addQueryArgs(path, { ids: itemIds.split(',') }) }).then((posts) => {
				if (active) setSelectedPosts(posts);
			}).catch(() => {
				if (active) setError(__('選択済みの記事を取得できませんでした。', domain));
			});
			return () => { active = false; };
		}, [itemIds]);

		function add(post) {
			const selected = currentItems.current;
			if (selected.length >= maxItems || selected.some(({ id }) => id === post.id)) return;
			setSelectedPosts((previous) => [...previous, post]);
			updateItems([...selected, { id: post.id }]);
			searchInput.current?.focus();
		}

		function moveItem(id, position) {
			const next = [...currentItems.current];
			const from = next.findIndex((item) => item.id === id);
			const to = Number(position);
			if (from < 0 || !Number.isInteger(to) || to < 0 || to >= next.length || from === to) return;

			const [item] = next.splice(from, 1);
			next.splice(to, 0, item);
			updateItems(next);
		}

		async function approve(id, image) {
			setError('');
			setBusy(true);
			try {
				const approval = await apiFetch({ path, method: 'POST', data: { id, image } });
				updateItem(id, approval);
			} catch (failure) {
				setError(failure.message || __('公開予告の設定に失敗しました。', domain));
			} finally {
				setBusy(false);
			}
		}

		return el('div', wrapper,
			el(TextControl, {
				label: __('ブロック見出し', domain),
				value: heading,
				placeholder: __('あわせて読みたい', domain),
				onChange: (value) => setAttributes({ heading: value }),
			}),
			el(TextControl, {
				ref: searchInput,
				label: __('投稿タイトルで検索', domain),
				type: 'search',
				value: term,
				onChange: setTerm,
			}),
			el('p', { role: 'status' },
				sprintf(__('登録済み %1$d / %2$d 件', domain), items.length, maxItems),
				atLimit && ' ',
				atLimit ? sprintf(__('登録上限は%d件です。追加するには登録済みの記事を削除してください。', domain), maxItems) : status && ' ' + status
			),
			matches.length > 0 && el('ul', { className: 'luna-reading-editor__matches' },
				matches.map((post) => el('li', { key: post.id },
					el(Button, {
						variant: 'secondary',
						disabled: atLimit || items.some(({ id }) => id === post.id),
						onClick: () => add(post),
					}, post.title || __('無題', domain), post.future ? __('（予約投稿）', domain) : '')
				))
			),
			error && el(Notice, { status: 'error', onRemove: () => setError('') }, error),
			items.length > 0 && el('ol', { className: 'luna-reading-editor__items' },
				items.map((item, index) => {
					const post = selectedPosts.find(({ id }) => id === item.id);
					const title = post ? post.title || __('無題', domain) : sprintf(__('記事 #%d', domain), item.id);
					return el('li', { key: item.id },
						el('fieldset', null,
							el('legend', null, title),
							items.length > 1 && el(SelectControl, {
								label: __('表示順', domain),
								value: String(index),
								options: positions,
								onChange: (position) => moveItem(item.id, position),
							}),
							el(Button, {
								variant: 'tertiary',
								isDestructive: true,
								label: sprintf(__('%sを削除', domain), title),
								onClick: () => {
									updateItems(currentItems.current.filter(({ id }) => id !== item.id));
									searchInput.current?.focus();
								},
							}, __('削除', domain)),
							el(TextControl, {
								label: __('補足説明（任意・公開）', domain),
								value: item.description || '',
								onChange: (description) => updateItem(item.id, { description }),
							}),
							post?.future && el('div', null,
								!item.approval && el('p', null,
									__('公開予告を表示するには、この予約投稿の公開予告を許可してください。', domain)
								),
								el(components.ToggleControl, {
									label: __('この予約投稿の公開予告を許可', domain),
									checked: !!item.approval,
									disabled: busy,
									onChange: (allowed) => allowed
										? approve(item.id, false)
										: updateItem(item.id, { approval: '', imageId: 0, teaserTitle: '' }),
								}),
								item.approval && el(TextControl, {
									label: __('公開予告用タイトル（任意）', domain),
									help: __('空欄の場合は予約記事のタイトルを自動で表示します。', domain),
									value: item.teaserTitle || '',
									onChange: (teaserTitle) => updateItem(item.id, { teaserTitle }),
								}),
								item.approval && (post.hasImage || !!item.imageId) && el(components.ToggleControl, {
									label: __('現在のアイキャッチの公開を許可', domain),
									help: __('画像を差し替えた場合は、許可を切り替えて新しい画像を承認してください。', domain),
									checked: !!item.imageId,
									disabled: busy,
									onChange: (allowed) => approve(item.id, allowed),
								})
							)
						)
					);
				})
			),
			items.length > 0 && el('div', {
				ref: (preview) => preview?.setAttribute('inert', ''),
			},
				el(ServerSideRender, { block: name, attributes, httpMethod: 'POST' })
			)
		);
	}

	blocks.registerBlockType(name, {
		apiVersion: 3,
		title: __('あわせて読みたい', domain),
		category: 'widgets',
		icon: 'book-alt',
		attributes: {
			heading: { type: 'string', default: '' },
			items: { type: 'array', default: [], items: { type: 'object' } },
		},
		supports: { html: false },
		edit: Edit,
		save: () => null,
	});
})();
