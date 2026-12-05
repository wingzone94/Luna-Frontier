import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium, webkit } from 'playwright';

// The WordPress fixtures include two warning-only posts and one with both warnings.
const first = new URL(process.env.ARTICLE_SPOILER_TEST_URL);
const second = new URL(process.env.ARTICLE_SPOILER_SECOND_URL);
const combined = new URL(process.env.ARTICLE_SPOILER_COMBINED_URL);
assert.equal(new Set([first.href, second.href, combined.href]).size, 3);
const selector = 'details.luminous-article-spoiler';
const entry = '.luminous-article-spoiler__content';

async function fixturePage(browser, options = {}) {
    const page = await browser.newPage(options);
    // The fixtures use only local assets. Remote fonts must not delay a navigation.
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        return url.origin === first.origin ? route.continue() : route.abort();
    });
    return page;
}

for (const engine of [chromium, webkit]) {
    test(engine.name() + ' keeps acknowledgement scoped to the article and session', async () => {
        const browser = await engine.launch();
        try {
            const page = await fixturePage(browser);
            await page.goto(first.href, { waitUntil: 'domcontentloaded' });
            const gate = page.locator(selector);
            const isOpen = () => gate.evaluate(el => el.open);
            assert.equal(await isOpen(), false);
            assert.equal(await page.locator(entry).isVisible(), false);
            const anchor = await page.locator(entry + ' [id]').first().getAttribute('id');
            await page.goto(first.href + '#' + encodeURIComponent(anchor));
            assert.equal(await isOpen(), false);
            assert.equal(await page.locator(entry).isVisible(), false);
            await gate.locator(':scope > summary').focus();
            await page.keyboard.press('Tab');
            assert.equal(await page.locator(entry).evaluate(el => el.contains(document.activeElement)), false);
            await gate.locator(':scope > summary').focus();
            await page.keyboard.press('Enter');
            await page.waitForFunction(sel => document.activeElement.matches(sel), entry);
            assert.equal(await isOpen(), true);
            await page.reload({ waitUntil: 'domcontentloaded' });
            assert.equal(await isOpen(), true);
            await page.goto(second.href, { waitUntil: 'domcontentloaded' });
            assert.equal(await isOpen(), false);
            await page.goto(first.href, { waitUntil: 'domcontentloaded' });
            assert.equal(await isOpen(), true);
            const fresh = await fixturePage(browser);
            await fresh.goto(first.href, { waitUntil: 'domcontentloaded' });
            assert.equal(await fresh.locator(selector).evaluate(el => el.open), false);
        } finally {
            await browser.close();
        }
    });

    test(engine.name() + ' keeps cached HTML closed before the interaction script loads', async () => {
        const browser = await engine.launch();
        let resume;
        const delayed = new Promise(resolve => { resume = resolve; });
        try {
            const page = await fixturePage(browser);
            // Replay identical anonymous markup to a reader with a fresh session.
            const response = await page.request.get(first.href);
            assert.equal(response.status(), 200);
            const html = await response.text();
            await page.route(first.href, route => route.fulfill({ contentType: 'text/html', body: html }));
            const requested = page.waitForRequest('**/assets/js/interactivity.js*');
            await page.route('**/assets/js/interactivity.js*', async route => {
                await delayed;
                await route.continue();
            });
            await page.goto(first.href, { waitUntil: 'commit' });
            await Promise.all([requested, page.locator(selector).waitFor()]);
            assert.equal(await page.locator(entry).isVisible(), false);
            await page.locator(selector + ' > summary').click();
            assert.equal(await page.locator(entry).isVisible(), true);
            resume();
            await page.waitForLoadState();
            await page.reload({ waitUntil: 'domcontentloaded' });
            assert.equal(await page.locator(entry).isVisible(), true);
            const fresh = await fixturePage(browser);
            await fresh.route(first.href, route => route.fulfill({ contentType: 'text/html', body: html }));
            await fresh.goto(first.href, { waitUntil: 'domcontentloaded' });
            assert.equal(await fresh.locator(entry).isVisible(), false);
        } finally {
            resume();
            await browser.close();
        }
    });

    test(engine.name() + ' requires independent age and spoiler confirmations', async () => {
        const browser = await engine.launch();
        try {
            for (const javaScriptEnabled of [true, false]) {
                const page = await fixturePage(browser, { javaScriptEnabled });
                await page.goto(combined.href, { waitUntil: 'domcontentloaded' });
                const age = page.locator('details.luminous-article-age');
                assert.equal(await page.locator(entry).isVisible(), false);
                if (javaScriptEnabled) {
                    await page.locator('#cero-z-accept').click();
                } else {
                    await age.locator('summary').click();
                }
                assert.equal(await page.locator(entry).isVisible(), false);
                await page.locator(selector + ' > summary').click();
                assert.equal(await page.locator(entry).isVisible(), true);
                if (javaScriptEnabled) {
                    await page.waitForFunction(sel => document.activeElement.matches(sel), entry);
                    await page.evaluate(() => sessionStorage.removeItem('cero_z_accepted'));
                    await page.reload({ waitUntil: 'domcontentloaded' });
                    assert.equal(await page.locator('#cero-z-dialog').isVisible(), true);
                    assert.equal(await page.locator(entry).isVisible(), false);
                }
                await page.close();
            }
        } finally {
            await browser.close();
        }
    });

    test(engine.name() + ' supports native activation with scripts or storage unavailable', async () => {
        const browser = await engine.launch();
        try {
            for (const javaScriptEnabled of [false, true]) {
                const page = await fixturePage(browser, { javaScriptEnabled, hasTouch: true });
                if (javaScriptEnabled) {
                    await page.addInitScript(() => {
                        Object.defineProperty(window, 'sessionStorage', { get() { throw new Error('Storage blocked'); } });
                    });
                }
                await page.goto(first.href, { waitUntil: 'domcontentloaded' });
                const gate = page.locator(selector);
                assert.equal(await gate.evaluate(el => el.open), false);
                await gate.locator(':scope > summary').tap();
                assert.equal(await gate.evaluate(el => el.open), true);
                await page.reload({ waitUntil: 'domcontentloaded' });
                assert.equal(await gate.evaluate(el => el.open), false);
                await page.close();
            }
        } finally {
            await browser.close();
        }
    });
}
