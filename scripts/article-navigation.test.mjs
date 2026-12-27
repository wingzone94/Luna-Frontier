// Run against a local multi-page post with a TOC and share controls.
import assert from 'node:assert/strict';
import { chromium } from 'playwright';

const url = new URL(process.env.LUNA_TEST_ARTICLE);
assert(['localhost', '127.0.0.1'].includes(url.hostname));
const browser = await chromium.launch({ channel: 'chrome' });
try {
    for (const width of [390, 768, 1440]) {
        const page = await browser.newPage({
            viewport: { width, height: 900 }, hasTouch: width < 1000, reducedMotion: 'reduce',
        });
        await page.route('**/*', route => new URL(route.request().url()).origin === url.origin
            ? route.continue() : route.abort());
        await page.goto(url.href);
        const links = await page.locator('.lf-aside-block--toc a').evaluateAll(nodes =>
            nodes.map(a => ({ href: a.getAttribute('href'), text: a.textContent.trim() })));
        const local = links.filter(link => link.href.startsWith('#'));
        assert(local.length >= 2);
        assert.equal(new Set(local.map(link => link.href)).size, local.length);
        for (const { href, text } of local) {
            const title = await page.evaluate(hash =>
                document.getElementById(decodeURIComponent(hash.slice(1)))?.textContent.trim(), href);
            assert.equal(title, text);
        }
        const cross = links.findIndex(link => !link.href.startsWith('#'));
        assert(cross > 0);
        {
            await page.locator('.wp-block-heading').nth(1).evaluate(el => el.scrollIntoView());
            for (const index of [1, cross]) {
                if (await page.locator('.lf-aside-block--toc a').first().isVisible()) {
                    const link = page.locator('.lf-aside-block--toc a').nth(index);
                    if (width < 1000) await link.tap();
                    else await link.click();
                } else {
                    await page.locator('#m3-toc-trigger').tap();
                    await page.locator('#m3-toc-container .m3-toc-link').nth(index).tap();
                }
                await page.waitForURL(new URL(links[index].href, url).href);
                await page.waitForFunction(text => {
                    const heading = document.getElementById(decodeURIComponent(location.hash.slice(1)));
                    const top = heading?.getBoundingClientRect().top;
                    return heading?.textContent.trim() === text && top >= 64 && top < 180;
                }, links[index].text);
            }
            await page.locator('.lf-page-steps [rel=prev]').click();
            await page.waitForURL(url.href);
        }
        const copy = page.locator('#m3-copy-trigger');
        await copy.evaluate(el => el.scrollIntoView({ block: 'center' }));
        await page.evaluate(() => document.fonts.ready);
        await copy.hover();
        const boxes = () => page.locator('[data-share-buttons] .m3-share-btn:visible').evaluateAll(nodes =>
            nodes.map(node => {
                const { left, top, width, height } = node.getBoundingClientRect();
                return [left, Math.round(top + scrollY), width, height];
            }));
        const before = await boxes();
        await page.mouse.down();
        assert.deepEqual(await boxes(), before);
        await page.mouse.up();
        await page.waitForSelector('#m3-copy-trigger.is-copy-armed');
        assert.deepEqual(await boxes(), before);
        await copy.press('Enter');
        await page.waitForSelector('#m3-copy-trigger.is-success:not(.is-copy-armed)');
        assert.deepEqual(await boxes(), before);
        await page.waitForSelector('#m3-copy-trigger:not(.is-success)');
        assert.deepEqual(await boxes(), before);
        console.log('PASS', width);
        await page.close();
    }
} finally {
    await browser.close();
}
