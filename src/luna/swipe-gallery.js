/**
 * Luna Frontier — スワイプギャラリー & 画像スポイラー フロントエンド制御
 *
 * - 既存の Luna Interactivity 思想（軽量・バニラ JS・Progressive Enhancement）に準拠
 * - CSS Scroll Snap + scrollend（未対応環境はデバウンス scroll フォールバック）
 * - 各ギャラリー・各画像スポイラーは DOM インスタンス単位で完全に独立して状態管理
 * - スワイプ操作中の誤タップによるスポイラー解除を防止
 * - 非表示スライドへ inert を付与し、キーボードフォーカス・スクリーンリーダー侵入を防止
 * - 端の前後ボタン無効化時はフォーカス喪失を防ぐため反対側ボタンへリダイレクト
 * - ページ再読み込み時は常に非表示状態（sessionStorage 等に永続化しない）
 */

const SWIPE_CANCEL_THRESHOLD_PX = 10;
const SCROLL_SETTLE_FALLBACK_MS = 140;

const supportsScrollEnd = typeof window !== 'undefined' && 'onscrollend' in window;

function prefersReducedMotion() {
	return (
		typeof window !== 'undefined' &&
		typeof window.matchMedia === 'function' &&
		window.matchMedia('(prefers-reduced-motion: reduce)').matches
	);
}

/**
 * ライブリージョンへスクリーンリーダー向け通知を送る。
 */
function announce(liveEl, message) {
	if (!liveEl || !message) return;
	liveEl.textContent = '';
	window.requestAnimationFrame(() => {
		liveEl.textContent = message;
	});
}

/**
 * 画像読み込み失敗時のフォールバック表示を設定する。
 */
function bindImageErrorFallback(container) {
	const imgs = container.querySelectorAll('img');
	imgs.forEach((img) => {
		const mediaBox = img.closest('.lf-sg-media-box, .lf-image-spoiler__frame');
		const fallback = mediaBox ? mediaBox.querySelector('.lf-sg-error-fallback') : null;
		if (!fallback) return;

		const showFallback = () => {
			img.hidden = true;
			fallback.hidden = false;
		};

		img.addEventListener('error', showFallback);
		if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) {
			showFallback();
		}
	});
}

/**
 * 単体画像スポイラー（core/image 拡張）を初期化する。
 */
function initImageSpoiler(root) {
	if (root.dataset.lfInitialized === 'true') return;
	root.dataset.lfInitialized = 'true';
	root.dataset.lfEnhanced = 'true';

	const media = root.querySelector('.lf-image-spoiler__media');
	const img = media ? media.querySelector('img') : null;
	const overlay = root.querySelector('[data-lf-spoiler-overlay]');
	const statusBadge = root.querySelector('.lf-image-spoiler__status-badge');
	const meta = root.querySelector('.lf-sg-meta');
	const masked = root.querySelector('.lf-sg-meta-masked');
	const revealBtn = root.querySelector('[data-lf-is-action="reveal"]');
	const hideBtn = root.querySelector('[data-lf-is-action="hide"]');
	const liveEl = root.querySelector('.lf-is-live');

	bindImageErrorFallback(root);

	const applyState = (revealed, { notify = false, manageFocus = false } = {}) => {
		root.dataset.lfRevealed = revealed ? 'true' : 'false';

		if (overlay) {
			overlay.hidden = revealed;
		}
		if (statusBadge) {
			statusBadge.hidden = !revealed;
		}
		if (hideBtn) {
			hideBtn.hidden = !revealed;
		}
		if (revealBtn) {
			revealBtn.setAttribute('aria-expanded', revealed ? 'true' : 'false');
		}
		if (meta) {
			meta.hidden = !revealed;
		}
		if (masked) {
			masked.hidden = revealed;
		}
		if (media) {
			if (revealed) {
				media.removeAttribute('aria-hidden');
			} else {
				media.setAttribute('aria-hidden', 'true');
			}
		}
		if (img) {
			const realAlt = img.getAttribute('data-lf-alt') || '';
			img.setAttribute('alt', revealed ? realAlt : '');
		}

		if (notify) {
			announce(
				liveEl,
				revealed
					? 'ネタバレ防止を解除して画像を表示しました。'
					: '画像を再び非表示にしました。'
			);
		}
		if (manageFocus) {
			if (revealed && hideBtn) {
				hideBtn.focus();
			} else if (!revealed && revealBtn) {
				revealBtn.focus();
			}
		}
	};

	// 初期状態は必ず非表示
	applyState(false);

	if (revealBtn) {
		revealBtn.addEventListener('click', () => {
			applyState(true, { notify: true, manageFocus: true });
		});
	}

	if (hideBtn) {
		hideBtn.addEventListener('click', () => {
			applyState(false, { notify: true, manageFocus: true });
		});
	}
}

/**
 * スワイプギャラリーブロックを初期化する。
 */
function initSwipeGallery(root) {
	if (root.dataset.lfInitialized === 'true') return;
	root.dataset.lfInitialized = 'true';
	root.dataset.lfEnhanced = 'true';

	const track = root.querySelector('.lf-sg-track');
	const slides = Array.from(root.querySelectorAll('.lf-sg-slide'));
	const slideCount = slides.length;
	if (!track || slideCount === 0) return;

	const prevBtn = root.querySelector('[data-lf-sg-action="prev"]');
	const nextBtn = root.querySelector('[data-lf-sg-action="next"]');
	const counterEl = root.querySelector('.lf-sg-counter');
	const dots = Array.from(root.querySelectorAll('.lf-sg-dot'));
	const liveEl = root.querySelector('.lf-sg-live');

	const hasGallerySpoiler = root.dataset.lfGallerySpoiler === 'true';
	const galleryOverlay = root.querySelector('[data-lf-gallery-overlay]');
	const galleryRevealBtn = root.querySelector('[data-lf-sg-action="reveal-gallery"]');
	const galleryHideBtns = Array.from(root.querySelectorAll('[data-lf-sg-action="hide-gallery"]'));
	const galleryRevealedBadge = root.querySelector('.lf-sg-gallery-revealed-badge');

	let galleryRevealed = !hasGallerySpoiler;
	let currentIndex = 0;
	let settledIndex = 0;
	let pendingTargetIndex = null;
	let rafId = 0;
	let settleTimer = 0;

	// スワイプ誤解除防止用のポインター追跡
	let pointerStartX = 0;
	let pointerStartY = 0;
	let pointerMoved = false;
	let isTrackScrolling = false;
	let scrollingResetTimer = 0;

	bindImageErrorFallback(root);

	/**
	 * 個別スライドの表示/保護状態を DOM へ反映する。
	 */
	const syncSlideSpoilerDOM = (slide, index) => {
		const isSlideSpoiler = slide.dataset.lfSlideSpoiler === 'true';
		const isSlideRevealed = slide.dataset.lfRevealed === 'true';
		const effectivelyVisible = galleryRevealed && (!isSlideSpoiler || isSlideRevealed);

		const mediaInner = slide.querySelector('.lf-sg-media-inner');
		const img = mediaInner ? mediaInner.querySelector('img') : null;
		const slideOverlay = slide.querySelector('[data-lf-slide-overlay]');
		const slideRevealBtn = slide.querySelector('[data-lf-sg-action="reveal-slide"]');
		const slideHideBtn = slide.querySelector('[data-lf-sg-action="hide-slide"]');
		const slideRevealedBadge = slide.querySelector('.lf-slide-revealed-badge');
		const meta = slide.querySelector('.lf-sg-meta');
		const masked = slide.querySelector('.lf-sg-meta-masked');

		if (mediaInner) {
			if (effectivelyVisible) {
				mediaInner.removeAttribute('aria-hidden');
			} else {
				mediaInner.setAttribute('aria-hidden', 'true');
			}
		}

		if (img && (isSlideSpoiler || hasGallerySpoiler)) {
			const realAlt = img.getAttribute('data-lf-alt') || '';
			img.setAttribute('alt', effectivelyVisible ? realAlt : '');
		}

		if (slideOverlay) {
			slideOverlay.hidden = !galleryRevealed || isSlideRevealed;
		}
		if (slideRevealBtn) {
			slideRevealBtn.setAttribute('aria-expanded', isSlideRevealed ? 'true' : 'false');
		}
		if (slideHideBtn) {
			slideHideBtn.hidden = !(galleryRevealed && isSlideSpoiler && isSlideRevealed);
		}
		if (slideRevealedBadge) {
			slideRevealedBadge.hidden = !(galleryRevealed && isSlideSpoiler && isSlideRevealed);
		}
		if (meta) {
			meta.hidden = !effectivelyVisible;
		}
		if (masked) {
			masked.hidden = effectivelyVisible;
		}

		// 非アクティブスライドおよびギャラリー未解除時は inert でフォーカス侵入を遮断
		slide.inert = !galleryRevealed || index !== currentIndex;
	};

	const syncAllSlides = () => {
		slides.forEach((slide, idx) => syncSlideSpoilerDOM(slide, idx));
	};

	const syncGallerySpoilerState = ({ notify = false, manageFocus = false } = {}) => {
		root.dataset.lfGalleryRevealed = galleryRevealed ? 'true' : 'false';

		if (galleryOverlay) {
			galleryOverlay.hidden = galleryRevealed;
		}
		if (galleryRevealBtn) {
			galleryRevealBtn.setAttribute('aria-expanded', galleryRevealed ? 'true' : 'false');
		}
		if (galleryRevealedBadge) {
			galleryRevealedBadge.hidden = !galleryRevealed;
		}
		galleryHideBtns.forEach((btn) => {
			btn.hidden = !galleryRevealed;
		});

		track.inert = !galleryRevealed;
		syncAllSlides();

		if (notify) {
			announce(
				liveEl,
				galleryRevealed
					? 'ギャラリー全体のネタバレ防止を解除しました。'
					: 'ギャラリー全体を再び非表示にしました。'
			);
		}
		if (manageFocus) {
			if (galleryRevealed) {
				const activeHide = slides[currentIndex]?.querySelector('[data-lf-sg-action="hide-gallery"]');
				if (activeHide && !activeHide.hidden) {
					activeHide.focus();
				} else if (nextBtn && !nextBtn.disabled) {
					nextBtn.focus();
				}
			} else if (galleryRevealBtn) {
				galleryRevealBtn.focus();
			}
		}
	};

	const updateNavigationUI = (index, { redirectFocus = false } = {}) => {
		currentIndex = index;
		root.dataset.lfCurrent = String(index);

		if (counterEl) {
			counterEl.textContent = `${index + 1} / ${slideCount}`;
		}

		dots.forEach((dot, i) => {
			dot.setAttribute('aria-current', i === index ? 'true' : 'false');
		});

		if (prevBtn && nextBtn) {
			const shouldDisablePrev = index <= 0;
			const shouldDisableNext = index >= slideCount - 1;
			const activeEl = document.activeElement;

			if (redirectFocus && shouldDisablePrev && activeEl === prevBtn && !shouldDisableNext) {
				nextBtn.focus();
			} else if (redirectFocus && shouldDisableNext && activeEl === nextBtn && !shouldDisablePrev) {
				prevBtn.focus();
			}

			prevBtn.disabled = shouldDisablePrev;
			nextBtn.disabled = shouldDisableNext;
		}

		slides.forEach((slide, i) => {
			slide.inert = !galleryRevealed || i !== index;
		});
	};

	const getNearestSlideIndex = () => {
		const width = track.clientWidth;
		if (width <= 0) return currentIndex;
		const raw = Math.round(track.scrollLeft / width);
		return Math.max(0, Math.min(slideCount - 1, raw));
	};

	const scrollToSlide = (targetIndex, { behavior } = {}) => {
		if (!galleryRevealed) return;
		const clamped = Math.max(0, Math.min(slideCount - 1, targetIndex));
		pendingTargetIndex = clamped;
		updateNavigationUI(clamped, { redirectFocus: true });

		const slide = slides[clamped];
		const left = slide ? slide.offsetLeft : clamped * track.clientWidth;
		const resolvedBehavior = behavior || (prefersReducedMotion() ? 'instant' : 'smooth');

		track.scrollTo({
			left,
			behavior: resolvedBehavior === 'instant' ? 'auto' : 'smooth',
		});

		if (resolvedBehavior === 'instant' || !supportsScrollEnd) {
			window.clearTimeout(settleTimer);
			settleTimer = window.setTimeout(handleScrollSettled, SCROLL_SETTLE_FALLBACK_MS);
		}
	};

	const handleScrollSettled = () => {
		const index = pendingTargetIndex !== null ? pendingTargetIndex : getNearestSlideIndex();
		pendingTargetIndex = null;
		isTrackScrolling = false;

		updateNavigationUI(index, { redirectFocus: true });

		if (index !== settledIndex) {
			settledIndex = index;
			const slide = slides[index];
			const isLocked =
				!galleryRevealed ||
				(slide && slide.dataset.lfSlideSpoiler === 'true' && slide.dataset.lfRevealed !== 'true');
			const suffix = isLocked ? '（ネタバレ防止で非表示中）' : '';
			announce(liveEl, `${index + 1} / ${slideCount} 枚目の画像を表示中${suffix}`);
		}
	};

	// ポインター移動の検知（スワイプ時の誤タップ解除を防止）
	track.addEventListener(
		'pointerdown',
		(e) => {
			pointerStartX = e.clientX;
			pointerStartY = e.clientY;
			pointerMoved = false;
		},
		{ passive: true }
	);

	track.addEventListener(
		'pointermove',
		(e) => {
			if (pointerMoved) return;
			const dx = Math.abs(e.clientX - pointerStartX);
			const dy = Math.abs(e.clientY - pointerStartY);
			if (dx > SWIPE_CANCEL_THRESHOLD_PX || dy > SWIPE_CANCEL_THRESHOLD_PX) {
				pointerMoved = true;
			}
		},
		{ passive: true }
	);

	// ドラッグ後に click が発火しないブラウザ（Firefox 等）やトラック外で離した場合でも確実にリセット
	const resetPointerMovedAsync = () => {
		if (!pointerMoved) return;
		window.setTimeout(() => {
			pointerMoved = false;
		}, 0);
	};
	window.addEventListener('pointerup', resetPointerMovedAsync, { passive: true });
	window.addEventListener('pointercancel', resetPointerMovedAsync, { passive: true });

	track.addEventListener(
		'scroll',
		() => {
			isTrackScrolling = true;
			window.clearTimeout(scrollingResetTimer);
			scrollingResetTimer = window.setTimeout(() => {
				isTrackScrolling = false;
			}, 120);

			if (pendingTargetIndex === null) {
				if (!rafId) {
					rafId = window.requestAnimationFrame(() => {
						rafId = 0;
						const nearest = getNearestSlideIndex();
						if (nearest !== currentIndex) {
							updateNavigationUI(nearest);
						}
					});
				}
			}

			if (!supportsScrollEnd) {
				window.clearTimeout(settleTimer);
				settleTimer = window.setTimeout(handleScrollSettled, SCROLL_SETTLE_FALLBACK_MS);
			}
		},
		{ passive: true }
	);

	if (supportsScrollEnd) {
		track.addEventListener('scrollend', handleScrollSettled);
	}

	// 前後ボタン
	if (prevBtn) {
		prevBtn.addEventListener('click', () => {
			const base = pendingTargetIndex !== null ? pendingTargetIndex : currentIndex;
			scrollToSlide(base - 1);
		});
	}

	if (nextBtn) {
		nextBtn.addEventListener('click', () => {
			const base = pendingTargetIndex !== null ? pendingTargetIndex : currentIndex;
			scrollToSlide(base + 1);
		});
	}

	// ページネーションドット
	dots.forEach((dot, idx) => {
		dot.addEventListener('click', () => {
			scrollToSlide(idx);
		});
	});

	// キーボード操作（左右矢印・Home・End）
	root.addEventListener('keydown', (e) => {
		if (!galleryRevealed || slideCount <= 1) return;
		const tag = e.target && e.target.tagName ? e.target.tagName.toLowerCase() : '';
		if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

		if (e.key === 'ArrowRight') {
			e.preventDefault();
			const base = pendingTargetIndex !== null ? pendingTargetIndex : currentIndex;
			if (base < slideCount - 1) {
				scrollToSlide(base + 1);
			}
		} else if (e.key === 'ArrowLeft') {
			e.preventDefault();
			const base = pendingTargetIndex !== null ? pendingTargetIndex : currentIndex;
			if (base > 0) {
				scrollToSlide(base - 1);
			}
		} else if (e.key === 'Home') {
			e.preventDefault();
			scrollToSlide(0);
		} else if (e.key === 'End') {
			e.preventDefault();
			scrollToSlide(slideCount - 1);
		}
	});

	// ギャラリー全体スポイラー解除 / 再非表示
	if (galleryRevealBtn) {
		galleryRevealBtn.addEventListener('click', (e) => {
			if (pointerMoved) {
				e.preventDefault();
				pointerMoved = false;
				return;
			}
			galleryRevealed = true;
			syncGallerySpoilerState({ notify: true, manageFocus: true });
		});
	}

	galleryHideBtns.forEach((btn) => {
		btn.addEventListener('click', () => {
			galleryRevealed = false;
			syncGallerySpoilerState({ notify: true, manageFocus: true });
		});
	});

	// 個別スライドのスポイラー解除 / 再非表示（他スライドには影響しない）
	slides.forEach((slide, idx) => {
		const revealBtn = slide.querySelector('[data-lf-sg-action="reveal-slide"]');
		const hideBtn = slide.querySelector('[data-lf-sg-action="hide-slide"]');

		if (revealBtn) {
			revealBtn.addEventListener('click', (e) => {
				if (pointerMoved || isTrackScrolling) {
					e.preventDefault();
					pointerMoved = false;
					return;
				}
				slide.dataset.lfRevealed = 'true';
				syncSlideSpoilerDOM(slide, idx);
				announce(liveEl, `${idx + 1}枚目のネタバレ防止を解除して画像を表示しました。`);
				if (hideBtn && !hideBtn.hidden) {
					hideBtn.focus();
				}
			});
		}

		if (hideBtn) {
			hideBtn.addEventListener('click', () => {
				slide.dataset.lfRevealed = 'false';
				syncSlideSpoilerDOM(slide, idx);
				announce(liveEl, `${idx + 1}枚目の画像を再び非表示にしました。`);
				if (revealBtn) {
					revealBtn.focus();
				}
			});
		}
	});

	// 初期状態の同期（初回ロード時はライブリージョンを鳴らさない）
	syncGallerySpoilerState({ notify: false });
	updateNavigationUI(0);

	// ウィンドウリサイズ・画面回転時に現在スライド位置へスナップを維持
	if (typeof ResizeObserver === 'function') {
		let lastWidth = track.clientWidth;
		const ro = new ResizeObserver(() => {
			const w = track.clientWidth;
			if (w > 0 && w !== lastWidth) {
				lastWidth = w;
				const slide = slides[currentIndex];
				track.scrollTo({ left: slide ? slide.offsetLeft : currentIndex * w, behavior: 'auto' });
			}
		});
		ro.observe(track);
	}
}

/**
 * ページ内の全スワイプギャラリーおよび画像スポイラーを初期化する。
 */
export function initLunaMediaInteractivity(scope = document) {
	scope.querySelectorAll('[data-lf-swipe-gallery="true"]').forEach(initSwipeGallery);
	scope.querySelectorAll('[data-lf-image-spoiler="true"]').forEach(initImageSpoiler);
}

// 既存の Luna Interactivity 名前空間へ統合
if (typeof window !== 'undefined') {
	window.LunaInteractivity = window.LunaInteractivity || {};
	window.LunaInteractivity.initMediaInteractivity = initLunaMediaInteractivity;
}

if (typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => initLunaMediaInteractivity(document));
	} else {
		initLunaMediaInteractivity(document);
	}
}
