import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium, webkit } from 'playwright';

// In a disposable WordPress site, publish tests/fixtures/spoiler/post.html as
// block markup and copy preview2.png from the same folder into wp-content/uploads.
// Set SPOILER_TEST_URL to the post permalink. The browser uses a signed-out context.
assert.ok(process.env.SPOILER_TEST_URL, 'SPOILER_TEST_URL must point to the published fixture');
const url = new URL(process.env.SPOILER_TEST_URL);
const publicHeadings = ['Public A', 'Public B', 'Public C', 'Public D'];
for (const [engine, browserType] of Object.entries({ chromium, webkit })) {
    for (const javaScriptEnabled of [true, false]) {
        test(engine + ' spoiler disclosures (JavaScript ' + javaScriptEnabled + ')', async () => {
            const browser = await browserType.launch();
            try {
                const page = await browser.newPage({ javaScriptEnabled, hasTouch: true });
                page.setDefaultTimeout(7000);
                await page.route('**/*', route => {
                    const requestUrl = new URL(route.request().url());
                    return requestUrl.origin === url.origin ? route.continue() : route.abort();
                });
                const response = await page.goto(url.href, { waitUntil: 'load' });
                assert.equal(response?.status(), 200);
                // The normal TOC must not index the closed descendant, or shift the
                // public anchors. The JS-enabled floating TOC consumes the export.
                const hiddenHeading = page.locator('details.wp-block-node-spoiler h2').first();
                assert.equal(await hiddenHeading.textContent(), 'SPOILER_HEADING_TEST');
                assert.equal(await hiddenHeading.isVisible(), false);
                assert.equal(await hiddenHeading.getAttribute('id'), 'spoiler-heading');
                const standard = page.locator('ol.lf-toc').first().locator('a.lf-toc__link');
                assert.deepEqual(await standard.allTextContents(), publicHeadings);
                for (const [i, id] of ['public-a', 'public-b', 'public-c', 'public-d'].entries()) {
                    assert.equal(await standard.nth(i).getAttribute('href'), '#' + id);
                    assert.equal(await page.locator('h2#' + id).textContent(), publicHeadings[i]);
                }
                if (javaScriptEnabled) {
                    const trigger = page.locator('#m3-toc-trigger');
                    // The fixture need not activate the scroll threshold for the button.
                    await trigger.evaluate(el => el.click());
                    const floating = page.locator('#m3-sticky-toc');
                    await floating.waitFor({ state: 'visible' });
                    for (const label of publicHeadings) {
                        await floating.getByText(label, { exact: true }).waitFor({ state: 'visible' });
                    }
                    assert.equal(await floating.getByText('SPOILER_HEADING_TEST', { exact: true }).count(), 0);
                    await floating.getByText('Public B', { exact: true }).click();
                    assert.equal(new URL(page.url()).hash, '#public-b');
                    await page.evaluate(() => window.scrollTo(0, 0));
                }

                for (const width of [320, 390, 768, 1280]) {
                    for (const theme of ['light', 'dark']) {
                        await page.setViewportSize({ width, height: 900 });
                        await page.emulateMedia({ colorScheme: theme });

                        await page.evaluate(mode => {
                            document.documentElement.dataset.theme = mode;
                            document.body.dataset.theme = mode;
                        }, theme);
                        const legacy = page.locator('.node-spoiler').first();
                        const legacyText = legacy.locator('.node-spoiler__content');
                        const legacyLabel = legacy.locator('label');
                        assert.equal(await legacyText.isVisible(), false);
                        await legacyLabel.tap();
                        assert.equal(await legacyText.isVisible(), true);
                        const content = page.locator('p .node-spoiler__content').filter({ has: page.locator('a') }).first();
                        const inlineLink = content.locator('a').first();
                        const toggle = page.locator('input[aria-controls="' + await content.getAttribute('id') + '"]');
                        const label = page.locator('label[for="' + await toggle.getAttribute('id') + '"]');
                        assert.equal(await inlineLink.isVisible(), false);
                        assert.equal(await content.getByRole('link').count(), 0);
                        await toggle.focus();
                        await page.keyboard.press('Tab');
                        assert.equal(await inlineLink.evaluate(el => el === document.activeElement), false);
                        await toggle.focus();
                        await page.keyboard.press(javaScriptEnabled ? 'Enter' : 'Space');
                        assert.equal(await inlineLink.isVisible(), true);
                        assert.equal(await legacyText.isVisible(), true);
                        await legacyLabel.click();
                        assert.equal(await inlineLink.isVisible(), true);
                        assert.equal(await inlineLink.evaluate(el => !!el.closest('button,label,summary')), false);
                        if (javaScriptEnabled) {
                            await inlineLink.focus();
                            await label.evaluate(el => el.click());
                            assert.equal(await toggle.evaluate(el => el === document.activeElement), true);
                        } else {
                            await label.tap();
                        }
                        assert.equal(await inlineLink.isVisible(), false);
                        const outer = page.locator('details.wp-block-node-spoiler').first();
                        const summary = outer.locator(':scope > summary');
                        const child = outer.locator('details.wp-block-node-spoiler');
                        const childSummary = child.locator(':scope > summary');
                        const link = outer.locator('a').first();
                        const image = outer.locator('img').first();
                        const table = outer.locator('table').first();
                        assert.equal(await outer.getAttribute('open'), null);
                        assert.equal(await link.isVisible(), false);
                        assert.equal(await childSummary.isVisible(), false);
                        assert.equal(await outer.getByRole('link').count(), 0);
                        await summary.focus();
                        await page.keyboard.press('Tab');
                        assert.equal(await outer.locator('.node-spoiler-block__content').first().evaluate(el => el.contains(document.activeElement)), false);
                        await summary.focus();
                        await page.keyboard.press('Enter');
                        assert.equal(await link.isVisible(), true);
                        await image.scrollIntoViewIfNeeded();
                        await page.waitForFunction(img => img.complete && img.naturalWidth > 0, await image.elementHandle());
                        assert.equal(await table.isVisible(), true);
                        assert.equal(await child.getAttribute('open'), null);
                        // Keep the nested control clear of the fixed mobile actions at the bottom.
                        await childSummary.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }));
                        await childSummary.tap();
                        assert.equal(await child.getAttribute('open'), '');
                        await summary.focus();
                        await page.keyboard.press('Space');
                        assert.equal(await link.isVisible(), false);
                        await summary.click();
                        assert.equal(await child.getAttribute('open'), '');
                        if (javaScriptEnabled) {
                            await link.focus();
                            await summary.evaluate(el => el.click());
                            await page.waitForFunction(() => document.activeElement?.matches('details.wp-block-node-spoiler > summary'));
                        }
                        await summary.evaluate(el => {
                            const block = el.parentElement;
                            block.open = true;
                            block.querySelector('details').open = false;
                        });
                        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                        assert.ok(overflow <= 1, theme + ' ' + width + 'px overflow: ' + overflow);
                        await summary.click();
                    }
                }
            } finally {
                await browser.close();
            }
        });
    }
}

const emptyTocUrl = new URL(process.env.SPOILER_EMPTY_TOC_URL);
for (const [engine, browserType] of Object.entries({ chromium, webkit })) {
    test(engine + ' mobile floating toc matches the public heading and hides when none remain', async () => {
        const browser = await browserType.launch();
        try {
            const page = await browser.newPage({
                viewport: { width: 390, height: 844 },
                hasTouch: true,
                reducedMotion: 'reduce'
            });
            page.setDefaultTimeout(7000);
            await page.route('**/*', route => {
                const requestUrl = new URL(route.request().url());
                return requestUrl.origin === url.origin ? route.continue() : route.abort();
            });
            await page.goto(emptyTocUrl.href, { waitUntil: 'load' });
            await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
            const hiddenTrigger = page.locator('#m3-toc-trigger');
            if (await hiddenTrigger.count()) {
                await page.waitForFunction(() => {
                    const button = document.getElementById('m3-toc-trigger');
                    if (!button) return true;
                    const style = getComputedStyle(button);
                    return style.display === 'none' || style.visibility === 'hidden' || button.getBoundingClientRect().width === 0;
                });
            }
            assert.equal(await page.locator('a.lf-toc__link').count(), 0);

            await page.goto(url.href, { waitUntil: 'load' });
            await page.waitForFunction(() => {
                const card = document.querySelector('.m3-article__header-card, .lf-article-header');
                if (!card) return false;
                const past = card.getBoundingClientRect().bottom + window.scrollY + 120;
                window.scrollTo(0, past);
                const button = document.getElementById('m3-toc-trigger');
                if (!button) return false;
                const style = getComputedStyle(button);
                const rect = button.getBoundingClientRect();
                return style.display !== 'none' && style.visibility === 'visible' && rect.width >= 48 && rect.height >= 48;
            });
            await page.locator('#m3-toc-trigger').click();
            const floating = page.locator('#m3-sticky-toc');
            await floating.waitFor({ state: 'visible' });
            const floatingLinks = floating.locator('a.m3-toc-link');
            const standardLinks = page.locator('ol.lf-toc').first().locator('a.lf-toc__link');
            assert.deepEqual(await floatingLinks.allTextContents(), await standardLinks.allTextContents());
            assert.deepEqual(await floatingLinks.evaluateAll(links => links.map(link => link.getAttribute('href'))), await standardLinks.evaluateAll(links => links.map(link => link.getAttribute('href'))));
            assert.equal(await floating.getByText('SPOILER_HEADING_TEST', { exact: true }).count(), 0);
            await floating.getByRole('link', { name: 'Public B', exact: true }).click();
            await page.waitForFunction(() => location.hash === '#public-b');
            const current = page.locator('#m3-toc-container a[aria-current="location"]');
            assert.equal(await current.getAttribute('href'), '#public-b');
            assert.equal(await page.locator('h2#public-b').evaluate(heading => heading.id), 'public-b');
        } finally {
            await browser.close();
        }
    });
}
