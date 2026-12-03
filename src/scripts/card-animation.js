const initCardLinkFallback = () => {
    document.querySelectorAll('.m3-card[data-card-url], .c-card[data-card-url]').forEach((card) => {
        if (card.dataset.cardLinkReady === 'true') return;

        card.dataset.cardLinkReady = 'true';
        card.addEventListener('click', (event) => {
            if (
                event.defaultPrevented ||
                event.button !== 0 ||
                event.metaKey ||
                event.ctrlKey ||
                event.shiftKey ||
                event.altKey
            ) {
                return;
            }

            const interactive = event.target.closest('a, button, input, select, textarea, summary, [role="button"], [data-no-card-link]');
            if (interactive) return;

            const url = card.dataset.cardUrl;
            if (url) {
                window.location.href = url;
            }
        });
    });
};

const CARD_MOTION_SELECTOR = [
    '.m3-card',
    '.m3-elevated-nav-card',
    '.special-features__item',
    '.m3-nexus-card',
    '.m3-blogcard',
    '.m3-product-card'
].join(', ');

// Nexusの商品カードは、監視やアニメーションが完了しなくても常に読める状態を保つ。
const getMotionCards = () => Array.from(document.querySelectorAll(CARD_MOTION_SELECTOR))
    .filter(card => !card.closest('.m3-product-card-container--nexus'));

let cardMotionReady = false;

export const hasBelowFoldCardMotion = () => {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return false;

    return getMotionCards().some((card) => {
        if (card.style.display === 'none') return false;
        const rect = card.getBoundingClientRect();
        return !(rect.bottom > 0 && rect.top < window.innerHeight);
    });
};

export const initCardAnimations = () => {
    initCardLinkFallback();

    if (cardMotionReady || typeof gsap === 'undefined') return;

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        cardMotionReady = true;
        return;
    }

    const cards = getMotionCards();
    if (cards.length === 0) return;

    const belowFold = Array.from(cards).filter((card) => {
        const rect = card.getBoundingClientRect();
        return !(rect.bottom > 0 && rect.top < window.innerHeight);
    });

    if (belowFold.length === 0) return;

    cardMotionReady = true;

    // 初期状態（高速化のため y移動を控えめに）
    gsap.set(belowFold, {
        opacity: 0,
        y: 40,
        scale: 0.95
    });

    const observerOptions = {
        threshold: 0.05, // より早く反応するように
        rootMargin: "0px 0px 50px 0px"
    };

    const observer = new IntersectionObserver((entries) => {
        // 表示されている（display: none でない）要素のみをアニメーション対象にする
        const visibleEntries = entries.filter(entry => entry.isIntersecting && entry.target.style.display !== 'none');

        if (visibleEntries.length > 0) {
            const elementsToAnimate = visibleEntries.map(entry => entry.target);

            // 表示領域に入ったカードの遅延画像を即時読み込みへ昇格させる
            elementsToAnimate.forEach((card) => {
                card.querySelectorAll('img[loading="lazy"]').forEach((img) => {
                    img.loading = 'eager';
                });
            });

            // アニメーション高速化 (duration: 0.4s)
            gsap.to(elementsToAnimate, {
                opacity: 1,
                y: 0,
                scale: 1,
                duration: 0.4,
                ease: "power2.out",
                stagger: 0.05, // スタッガーも高速化
                overwrite: true
            });

            elementsToAnimate.forEach(el => observer.unobserve(el));
        }
    }, observerOptions);

    belowFold.forEach(card => observer.observe(card));
};

document.addEventListener('DOMContentLoaded', initCardAnimations);
