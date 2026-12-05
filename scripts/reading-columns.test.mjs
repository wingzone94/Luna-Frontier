import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { chromium } from 'playwright';

const css = ['style', 'luna-style'].map(name =>
    readFileSync(new URL(`../dist/css/${name}.css`, import.meta.url), 'utf8')
).join('\n');

test('desktop article keeps its reading width when the aside is absent', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({ viewport: { width: 1920, height: 1080 } });
        await page.setContent('<body class="lf-theme single-post"><main class="article-view"><article class="m3-article"><header class="lf-article-header">Title</header><aside class="lf-reading-aside">Contents</aside><div class="m3-article__body">Body</div></article><section>Related</section><div class="lf-comments-layout"><section>Comments</section></div></main>');
        await page.addStyleTag({ content: css });
        const body = page.locator('.m3-article__body');
        const original = await body.boundingBox();
        await page.locator('.lf-reading-aside').evaluate(el => el.remove());
        const centered = await body.boundingBox();
        const comments = await page.locator('.lf-comments-layout > section').boundingBox();
        assert.ok(Math.abs(original.width - centered.width) < 2, 'reading width preserved');
        assert.ok(Math.abs(centered.x + centered.width / 2 - 960) < 2, 'article centered');
        assert.ok(Math.abs(centered.x - comments.x) < 2, 'comments aligned');
        await page.setViewportSize({ width: 390, height: 844 });
        assert.ok(await body.evaluate(el => el.getBoundingClientRect().right <= innerWidth));
    } finally {
        await browser.close();
    }
});

test('home keeps its sidebar on the right on desktop even with few stories', async () => {
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage();
        await page.setContent('<body class="lf-theme"><main class="lf-home"><div class="lf-home__columns"><section class="lf-home__latest"><h2>Latest</h2><div class="lf-home__story-list"></div></section><aside class="lf-home__aside"><div class="lf-home__panel">Discover</div><div class="lf-home__panel">Calendar</div></aside></div></main>');
        await page.addStyleTag({ content: css });
        const latest = page.locator('.lf-home__latest');
        const aside = page.locator('.lf-home__aside');
        const columns = page.locator('.lf-home__columns');
        for (const width of [320, 390, 768, 1000, 1001, 1280]) {
            await page.setViewportSize({ width, height: 900 });
            for (const count of [0, 1, 2, 3, 4]) {
                await page.locator('.lf-home__story-list').evaluate((el, count) => {
                    el.innerHTML = '<article class="lf-home-story--latest">Story</article>'.repeat(count);
                }, count);
                const l = await latest.boundingBox();
                const r = await aside.boundingBox();
                const scenario = `${width}px, ${count} stories`;
                if (width > 1000) {
                    assert.ok(r.x >= l.x + l.width, scenario);
                    assert.equal(r.y, l.y, scenario);
                    assert.equal(await columns.evaluate(el => getComputedStyle(el).alignItems), 'start');
                } else {
                    assert.ok(r.y >= l.y + l.height, scenario);
                }
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), scenario);
            }
        }
    } finally {
        await browser.close();
    }
});
