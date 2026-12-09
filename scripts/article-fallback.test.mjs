import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium, webkit } from 'playwright';

const article = new URL(process.env.ARTICLE_SPOILER_TEST_URL);
const policy = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; object-src 'none'; base-uri 'self'";

for (const engine of [chromium, webkit]) {
    test(engine.name() + ' keeps the fallback article readable and gated under CSP', async () => {
        const browser = await engine.launch();
        try {
            for (const javaScriptEnabled of [false, true]) {
                const page = await browser.newPage({ javaScriptEnabled });
                await page.route('**/*', async route => {
                    const request = route.request();
                    if (new URL(request.url()).origin !== article.origin) return route.abort();
                    if (!request.isNavigationRequest()) return route.continue();
                    const response = await route.fetch();
                    return route.fulfill({
                        response,
                        headers: { ...response.headers(), 'content-security-policy': policy },
                    });
                });
                await page.addInitScript(() => {
                    window.printCalls = 0;
                    window.print = () => window.printCalls++;
                });
                const response = await page.goto(article.href, { waitUntil: 'domcontentloaded' });
                assert.equal(response.status(), 200);
                assert.equal(response.headers()['content-security-policy'], policy);
                assert.equal(await page.locator('link[href*="/assets/css/style.css"]').count(), 1);
                assert.equal(await page.locator('script[src*="/assets/js/main."]').count(), 1);
                assert.equal(await page.locator('body').evaluate(body => getComputedStyle(body).opacity), '1');
                const summary = page.locator('details.luminous-article-spoiler > summary');
                const content = page.locator('.luminous-article-spoiler__content');
                assert.equal(await summary.isVisible(), true);
                assert.equal(await content.isVisible(), false);
                await summary.click();
                assert.equal(await content.isVisible(), true);
                if (javaScriptEnabled) {
                    await page.locator('.m3-share-btn--print').first().evaluate(button => button.click());
                    assert.equal(await page.evaluate(() => window.printCalls), 1);
                }
                await page.close();
            }
        } finally {
            await browser.close();
        }
    });
}
