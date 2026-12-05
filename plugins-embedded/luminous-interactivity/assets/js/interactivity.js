document.addEventListener('DOMContentLoaded', () => {
    const toggles = document.querySelectorAll('input.node-spoiler-toggle');
    toggles.forEach((toggle) => {
        const update = () => toggle.setAttribute('aria-expanded', String(toggle.checked));
        update();
        toggle.addEventListener('change', () => {
            update();
            if (!toggle.checked) toggle.focus({ preventScroll: true });
        });
        toggle.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                if (!event.repeat) toggle.click();
            }
        });
    });

    document.addEventListener('click', (event) => {
        const summary = event.target.closest?.('.wp-block-node-spoiler > summary');
        if (summary && summary.parentElement.open) {
            summary.focus({ preventScroll: true });
        }
    }, true);

    // 2. CERO Z 警告ダイアログ
    const ceroDialog = document.getElementById('cero-z-dialog');
    if (ceroDialog) {
        const hasAccepted = sessionStorage.getItem('cero_z_accepted');
        if (!hasAccepted) {
            ceroDialog.showModal();
        }
        
        const acceptBtn = document.getElementById('cero-z-accept');
        const declineBtn = document.getElementById('cero-z-decline');

        if (acceptBtn) {
            acceptBtn.addEventListener('click', () => {
                sessionStorage.setItem('cero_z_accepted', 'true');
                ceroDialog.close();
            });
        }

        if (declineBtn) {
            declineBtn.addEventListener('click', () => {
                if (window.history.length > 1) {
                    window.history.back();
                } else {
                    window.location.href = '/';
                }
            });
        }
    }
});
