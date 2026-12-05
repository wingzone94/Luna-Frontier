function initLuminousInteractivity() {
    // 1. スポイラー機能
    const spoilers = document.querySelectorAll('.node-spoiler');
    spoilers.forEach(spoiler => {
        const content = spoiler.querySelector('.node-spoiler__content');
        if (!spoiler.classList.contains('is-revealed')) {
            spoiler.setAttribute('aria-label', 'ネタバレを表示（クリックまたはEnterで展開）');
            if (content) {
                content.setAttribute('aria-hidden', 'true');
            }
        }
        spoiler.addEventListener('click', () => {
            spoiler.classList.add('is-revealed');
            spoiler.setAttribute('aria-expanded', 'true');
            spoiler.removeAttribute('aria-label');
            if (content) {
                content.removeAttribute('aria-hidden');
            }
        });
        spoiler.setAttribute('tabindex', '0');
        spoiler.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                spoiler.click();
            }
        });
    });

    // Native disclosures remain usable while this script loads or storage is unavailable.
    const gate = document.querySelector('details.luminous-article-spoiler');
    const age = document.querySelector('details.luminous-article-age');
    const dialog = document.getElementById('cero-z-dialog');
    const key = gate ? 'luminous_article_spoiler_' + gate.dataset.postId : '';
    function read(key) {
        try { return sessionStorage.getItem(key); } catch { return null; }
    }
    function remember(key, value) {
        try {
            if (value) sessionStorage.setItem(key, value);
            else sessionStorage.removeItem(key);
        } catch { /* The current page still holds the user's choice. */ }
    }

    function restoreSpoiler() {
        if (!gate || (age && !age.open)) return;
        if (gate.open) remember(key, '1');
        else if (read(key) === '1') gate.open = true;
    }

    if (dialog) {
        const accepted = read('cero_z_accepted') === 'true' || age?.open;
        if (accepted) {
            if (age) age.open = true;
        } else if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        }
        dialog.querySelector('#cero-z-accept')?.addEventListener('click', () => {
            remember('cero_z_accepted', 'true');
            if (age) age.open = true;
            dialog.close();
            restoreSpoiler();
            gate?.querySelector('summary')?.focus();
        });
        dialog.querySelector('#cero-z-decline')?.addEventListener('click', () => {
            if (window.history.length > 1) window.history.back();
            else window.location.href = '/';
        });
        if (age) {
            age.addEventListener('toggle', () => {
                if (age.open) {
                    remember('cero_z_accepted', 'true');
                    restoreSpoiler();
                }
            });
        }
    }

    if (gate) {
        const summary = gate.querySelector('summary');
        const content = document.getElementById(summary.getAttribute('aria-controls'));
        let userOpening = false;
        summary.addEventListener('click', () => { userOpening = !gate.open; });
        restoreSpoiler();
        gate.addEventListener('toggle', () => {
            if (age && !age.open) return;
            remember(key, gate.open ? '1' : null);
            if (gate.open && userOpening) content?.focus();
            userOpening = false;
        });
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initLuminousInteractivity, { once: true });
} else {
    initLuminousInteractivity();
}
