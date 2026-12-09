(() => {
	'use strict';

	// Older browsers and HTTP sites need a synchronous copy during the tap.
	function copyWithSelection(value) {
		const previousFocus = document.activeElement;
		const field = document.createElement('textarea');
		field.className = 'lf-command__clipboard';
		field.readOnly = true;
		field.tabIndex = -1;
		field.value = value;
		document.body.appendChild(field);

		try {
			field.focus({ preventScroll: true });
			field.select();
			field.setSelectionRange(0, field.value.length);
			return document.execCommand('copy');
		} finally {
			field.remove();
			if (previousFocus && previousFocus !== document.body) {
				previousFocus.focus({ preventScroll: true });
			}
		}
	}

	for (const block of document.querySelectorAll('.wp-block-luna-frontier-command')) {
		const body = block.querySelector('.lf-command__body');
		const text = body?.querySelector('.lf-command__text');
		const button = block.querySelector('.lf-command__copy');
		const status = block.querySelector('.lf-command__status');

		if (!text?.textContent || !button || !status) {
			continue;
		}

		body.addEventListener('keydown', (event) => {
			// WebKit does not always scroll a focused <pre> with the arrow keys.
			if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || body.scrollWidth <= body.clientWidth) {
				return;
			}
			if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
				event.preventDefault();
				body.scrollLeft += event.key === 'ArrowLeft' ? -40 : 40;
			}
		});

		let copying = false;
		let manual;
		button.addEventListener('click', async () => {
			if (copying) {
				return;
			}
			copying = true;
			status.textContent = '';

			try {
				if (typeof navigator.clipboard?.writeText === 'function') {
					await navigator.clipboard.writeText(text.textContent);
				} else if (!copyWithSelection(text.textContent)) {
					throw new Error('Clipboard write unavailable');
				}
				status.textContent = button.dataset.copied;
				if (manual) {
					body.hidden = false;
					if (document.activeElement === manual) {
						body.focus({ preventScroll: true });
					}
					manual.hidden = true;
				}
			} catch {
				status.textContent = button.dataset.copyFailed;

				// A text selection in <pre> can lose the last blank line in Chromium.
				if (!manual) {
					manual = document.createElement('textarea');
					manual.className = 'lf-command__manual';
					manual.readOnly = true;
					manual.wrap = 'off';
					manual.setAttribute('aria-label', body.getAttribute('aria-label'));
					manual.value = text.textContent;
					manual.rows = Math.min(12, Math.max(2, manual.value.split('\n').length));
					body.after(manual);
				}
				const focusWasInside = block.contains(document.activeElement);
				body.hidden = true;
				manual.hidden = false;
				if (focusWasInside) {
					manual.focus({ preventScroll: true });
					manual.select();
				}
			} finally {
				copying = false;
			}
		});
		button.hidden = false;
	}
})();
