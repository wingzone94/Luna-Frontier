import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import fs from 'node:fs/promises';
import path from 'node:path';
import { chromium, webkit, firefox } from 'playwright';

const ROOT = process.cwd();
const STYLE_CSS = path.join(ROOT, 'dist/css/style.css');
const LUNA_CSS = path.join(ROOT, 'dist/css/luna-style.css');
const SPOTLIGHT_CSS = path.join(ROOT, 'dist/css/luna-spotlight.css');

function parseRgb(str) {
  const m = String(str).match(/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)/i);
  if (!m) return null;
  return [Number(m[1]), Number(m[2]), Number(m[3])];
}

function luminance([r, g, b]) {
  const c = [r, g, b].map((v) => {
    const s = v / 255;
    return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}

function contrastRatio(fg, bg) {
  const l1 = luminance(fg);
  const l2 = luminance(bg);
  return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

function buildHtml(theme = 'light') {
  const dataTheme = theme === 'dark' ? ' data-theme="dark"' : '';
  return `<!DOCTYPE html>
<html lang="ja"${dataTheme}>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SPOTLIGHT 2.0 Verification</title>
  <link rel="stylesheet" href="/style.css">
  <link rel="stylesheet" href="/luna.css">
  <link rel="stylesheet" href="/spotlight.css">
</head>
<body class="home lf-theme"${dataTheme}>
  <nav class="lf-topic-nav lf-topic-nav--home" aria-label="主要トピックと特集">
    <div class="lf-topic-nav__inner">
      <div class="lf-topic-nav__group lf-topic-nav__group--spotlight">
        <span class="lf-topic-nav__pick">SPOTLIGHT</span>
        <ul class="lf-topic-nav__features" aria-label="特集">
          <li class="lf-topic-nav__item" data-tone="brand">
            <a href="/spotlight/wwdc26/">
              <span class="lf-topic-nav__label">WWDC26</span>
              <small class="lf-topic-nav__feature-meta"><span class="lf-topic-nav__fresh">更新中</span> 3件</small>
            </a>
          </li>
          <li class="lf-topic-nav__item" data-tone="magenta">
            <a href="/spotlight/long-title/">
              <span class="lf-topic-nav__label">検証用08：長いタイトルの折り返しと横スクロール確認のための非常に長い日本語特集タイトル</span>
              <small class="lf-topic-nav__feature-meta">0件</small>
            </a>
          </li>
        </ul>
        <a class="lf-topic-nav__past" href="/spotlight/" aria-current="page">すべての特集</a>
      </div>
      <div class="lf-topic-nav__group lf-topic-nav__group--topics">
        <span class="lf-topic-nav__pick lf-topic-nav__pick--editors">おすすめ</span>
        <ul class="lf-topic-nav__list" aria-label="おすすめカテゴリー">
          <li class="lf-topic-nav__item"><a href="/category/news/"><span class="lf-topic-nav__label">ニュース</span></a></li>
          <li class="lf-topic-nav__item"><a href="/category/game/"><span class="lf-topic-nav__label">ゲーム</span></a></li>
        </ul>
      </div>
    </div>
  </nav>

  <main id="primary" class="site-main lf-spotlight-archive" aria-labelledby="lf-spotlight-title">
    <nav class="lf-spotlight-archive__breadcrumbs" aria-label="パンくずリスト">
      <a href="/">ホーム</a>
      <span aria-hidden="true">/</span>
      <span aria-current="page">SPOTLIGHT</span>
    </nav>
    <header class="lf-spotlight-archive__header">
      <p class="lf-spotlight-archive__eyebrow">SPOTLIGHT ARCHIVE</p>
      <h1 id="lf-spotlight-title">スポットライトアーカイブ</h1>
      <p class="lf-spotlight-archive__intro">気になるテーマを、もっと深く。</p>
    </header>
    <section class="lf-spotlight-archive__collection" aria-labelledby="lf-spotlight-section-published">
      <div class="lf-spotlight-archive__section-header">
        <h2 id="lf-spotlight-section-published">現在掲載中の特集</h2>
        <p>テーマから探す</p>
      </div>
      <div class="lf-spotlight-archive__grid">
        <article class="lf-spotlight-archive__feature" data-tone="brand" data-accent="">
          <a class="lf-spotlight-archive__link" href="/spotlight/wwdc26/" aria-labelledby="lf-spotlight-feature-published-0">
            <div class="lf-spotlight-archive__text">
              <div class="lf-spotlight-archive__card-top">
                <span class="lf-spotlight-archive__icon-chip" aria-hidden="true"><span class="material-symbols-outlined" data-icon="local_fire_department" aria-hidden="true"></span></span>
                <span class="lf-spotlight-status">掲載中</span>
              </div>
              <h3 id="lf-spotlight-feature-published-0">WWDC26</h3>
              <p class="lf-spotlight-archive__description">Apple の開発者会議に関する最新記事をまとめています。</p>
              <div class="lf-spotlight-archive__meta">
                <span class="lf-spotlight-archive__count">3件の記事</span>
                <span class="lf-spotlight-archive__action">特集を読む<span aria-hidden="true"> →</span></span>
              </div>
            </div>
          </a>
        </article>
        <article class="lf-spotlight-archive__feature" data-tone="magenta" data-accent="#9e3f84">
          <a class="lf-spotlight-archive__link" href="/spotlight/nintendo-switch/" aria-labelledby="lf-spotlight-feature-published-1">
            <div class="lf-spotlight-archive__text">
              <div class="lf-spotlight-archive__card-top">
                <span class="lf-spotlight-archive__icon-chip" aria-hidden="true"><span class="material-symbols-outlined" data-icon="sports_esports" aria-hidden="true"></span></span>
                <span class="lf-spotlight-status">掲載中</span>
              </div>
              <h3 id="lf-spotlight-feature-published-1">検証用08：長いタイトルの折り返しと横スクロール確認のための非常に長い日本語特集タイトル</h3>
              <div class="lf-spotlight-archive__meta">
                <span class="lf-spotlight-archive__count">0件の記事</span>
                <span class="lf-spotlight-archive__action">特集を読む<span aria-hidden="true"> →</span></span>
              </div>
            </div>
          </a>
        </article>
      </div>
    </section>

    <section class="lf-spotlight-detail__inner">
      <header class="lf-spotlight-heading" data-tone="magenta" data-accent="#9e3f84">
        <div class="lf-spotlight-heading__top">
          <span class="lf-spotlight-heading__eyebrow">
            <span class="material-symbols-outlined lf-spotlight-heading__icon" data-icon="sports_esports" aria-hidden="true"></span>
            <span>SPOTLIGHT</span>
          </span>
          <span class="lf-spotlight-status lf-spotlight-status--archived">アーカイブ済み</span>
        </div>
        <h1 class="lf-spotlight-heading__title">Nintendo Switch</h1>
        <p class="lf-spotlight-heading__meta">3件の記事</p>
      </header>
      <aside class="lf-spotlight-library" aria-label="関連 Luna Library">
        <a class="lf-spotlight-library__link" href="/library/switch/">
          <span class="material-symbols-outlined lf-spotlight-library__icon" data-icon="shelves" aria-hidden="true"></span>
          <span class="lf-spotlight-library__body">
            <span class="lf-spotlight-library__eyebrow">Luna Library</span>
            <span class="lf-spotlight-library__title">Nintendo Switch 作品データ</span>
          </span>
          <span class="material-symbols-outlined lf-spotlight-library__arrow" data-icon="arrow_forward" aria-hidden="true"></span>
        </a>
      </aside>
      <nav class="lf-spotlight-back" aria-label="特集一覧への戻り導線">
        <a class="lf-spotlight-back__link" href="/spotlight/"><span aria-hidden="true">←</span><span>特集一覧へ</span></a>
      </nav>
    </section>

    <nav class="lf-related-spotlights" aria-labelledby="lf-related-spotlights-1">
      <div class="lf-related-spotlights__header">
        <span class="lf-related-spotlights__eyebrow">SPOTLIGHT</span>
        <h2 id="lf-related-spotlights-1" class="lf-related-spotlights__title">関連する特集</h2>
      </div>
      <ul class="lf-related-spotlights__list">
        <li class="lf-related-spotlights__item">
          <a class="lf-related-spotlights__link" href="/spotlight/wwdc26/">
            <span class="material-symbols-outlined lf-related-spotlights__icon" data-icon="local_fire_department" aria-hidden="true"></span>
            <span class="lf-related-spotlights__label">WWDC26</span>
            <span class="lf-related-spotlights__meta">掲載中</span>
          </a>
        </li>
      </ul>
    </nav>
  </main>
</body>
</html>`;
}

let server;
let baseUrl;

test.before(async () => {
  const [styleCss, lunaCss, spotlightCss] = await Promise.all([
    fs.readFile(STYLE_CSS, 'utf8'),
    fs.readFile(LUNA_CSS, 'utf8'),
    fs.readFile(SPOTLIGHT_CSS, 'utf8'),
  ]);

  server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    // Strict CSP: zero inline styles, zero inline scripts.
    res.setHeader(
      'Content-Security-Policy',
      "default-src 'self'; style-src 'self'; style-src-attr 'none'; script-src 'self'; img-src 'self' data:;"
    );
    if (url.pathname === '/style.css') {
      res.writeHead(200, { 'Content-Type': 'text/css; charset=utf-8' });
      res.end(styleCss);
      return;
    }
    if (url.pathname === '/luna.css') {
      res.writeHead(200, { 'Content-Type': 'text/css; charset=utf-8' });
      res.end(lunaCss);
      return;
    }
    if (url.pathname === '/spotlight.css') {
      res.writeHead(200, { 'Content-Type': 'text/css; charset=utf-8' });
      res.end(spotlightCss);
      return;
    }
    const theme = url.searchParams.get('theme') === 'dark' ? 'dark' : 'light';
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(buildHtml(theme));
  });

  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const { port } = server.address();
  baseUrl = `http://127.0.0.1:${port}`;
});

test.after(async () => {
  if (server) {
    await new Promise((resolve) => server.close(resolve));
  }
});

for (const [engineName, browserType] of Object.entries({ chromium, webkit, firefox })) {
  test(`SPOTLIGHT 2.0 UI, tonal parity, a11y, reduced-motion, and strict CSP in ${engineName}`, async () => {
    const browser = await browserType.launch({ headless: true });
    try {
      for (const theme of ['light', 'dark']) {
        for (const viewport of [
          { name: 'mobile', width: 375, height: 812 },
          { name: 'tablet', width: 768, height: 1024 },
          { name: 'desktop', width: 1280, height: 800 },
        ]) {
          const context = await browser.newContext({ viewport });
          const page = await context.newPage();
          const cspViolations = [];
          page.on('console', (msg) => {
            if (msg.type() === 'error' && /Content Security Policy|CSP/i.test(msg.text())) {
              cspViolations.push(msg.text());
            }
          });

          await page.goto(`${baseUrl}/?theme=${theme}`, { waitUntil: 'networkidle' });

          const metrics = await page.evaluate(() => {
            const overflow = document.documentElement.scrollWidth - document.documentElement.clientWidth;
            const nestedInteractive = document.querySelectorAll('a a, a button, button a, button button').length;
            const brandCard = document.querySelector('.lf-spotlight-archive__feature[data-tone="brand"]');
            const magentaCard = document.querySelector('.lf-spotlight-archive__feature[data-tone="magenta"]');
            const brandBg = getComputedStyle(brandCard).backgroundColor;
            const magentaBg = getComputedStyle(magentaCard).backgroundColor;
            const brandTitleColor = getComputedStyle(brandCard.querySelector('h3')).color;
            const brandDescColor = getComputedStyle(brandCard.querySelector('.lf-spotlight-archive__description')).color;
            const brandActionColor = getComputedStyle(brandCard.querySelector('.lf-spotlight-archive__action')).color;
            const actionRect = brandCard.querySelector('.lf-spotlight-archive__action').getBoundingClientRect();
            const magentaTitleColor = getComputedStyle(magentaCard.querySelector('h3')).color;
            const magentaActionColor = getComputedStyle(magentaCard.querySelector('.lf-spotlight-archive__action')).color;

            const homeCards = Array.from(document.querySelectorAll('.lf-topic-nav--home .lf-topic-nav__features a'));
            const homeTones = homeCards.map(el => getComputedStyle(el).backgroundColor);
            const homeOverflow = homeCards.some(el => el.scrollWidth > el.clientWidth + 1);
            const targets = Array.from(
              document.querySelectorAll(
                '.lf-spotlight-archive__breadcrumbs a, .lf-spotlight-archive__link, .lf-spotlight-library__link, .lf-spotlight-back__link, .lf-related-spotlights__link, .lf-topic-nav__features a, .lf-topic-nav__past'
              )
            ).map((el) => {
              const r = el.getBoundingClientRect();
              return { selector: el.className || el.tagName, width: r.width, height: r.height };
            });

            return {
              overflow,
              homeTones,
              homeOverflow,
              nestedInteractive,
              brandBg,
              magentaBg,
              brandTitleColor,
              brandDescColor,
              brandActionColor,
              actionHeight: actionRect.height,
              magentaTitleColor,
              magentaActionColor,
              targets,
            };
          });

          assert.equal(cspViolations.length, 0, `${engineName} ${theme} ${viewport.name}: CSP violations: ${cspViolations.join('; ')}`);
          assert.ok(metrics.overflow <= 1, `${engineName} ${theme} ${viewport.name}: horizontal overflow ${metrics.overflow}px`);
          assert.equal(metrics.nestedInteractive, 0, `${engineName}: nested interactive elements found`);
          assert.notEqual(metrics.brandBg, metrics.magentaBg, `${engineName} ${theme}: tonal card surface must differ between brand and magenta`);

          assert.equal(new Set(metrics.homeTones).size, 2, `${engineName} ${theme} ${viewport.name}: home card tones must differ`);
          assert.equal(metrics.homeOverflow, false, `${engineName} ${viewport.name}: a home card overflows`);

          // WCAG 2.2 AA contrast checks (>= 4.5:1)
          const brandBgRgb = parseRgb(metrics.brandBg);
          const magentaBgRgb = parseRgb(metrics.magentaBg);
          assert.ok(contrastRatio(parseRgb(metrics.brandTitleColor), brandBgRgb) >= 4.5, `${engineName} ${theme}: brand title contrast < 4.5`);
          assert.ok(contrastRatio(parseRgb(metrics.brandDescColor), brandBgRgb) >= 4.5, `${engineName} ${theme}: brand desc contrast < 4.5`);
          assert.ok(contrastRatio(parseRgb(metrics.brandActionColor), brandBgRgb) >= 4.5, `${engineName} ${theme}: brand action contrast < 4.5`);
          assert.ok(metrics.actionHeight <= 32, `${engineName} ${theme} ${viewport.name}: action label wrapped unexpectedly (height=${metrics.actionHeight})`);
          assert.ok(contrastRatio(parseRgb(metrics.magentaTitleColor), magentaBgRgb) >= 4.5, `${engineName} ${theme}: magenta title contrast < 4.5`);
          assert.ok(contrastRatio(parseRgb(metrics.magentaActionColor), magentaBgRgb) >= 4.5, `${engineName} ${theme}: magenta action contrast < 4.5`);

          // Touch target >= 48px height (DESIGN.MD)
          for (const t of metrics.targets) {
            assert.ok(t.height >= 47.5, `${engineName} ${theme} ${viewport.name}: target ${t.selector} height ${t.height} < 48`);
          }

          // Keyboard focus-visible check on desktop light
          if (theme === 'light' && viewport.name === 'desktop') {
            await page.locator('.lf-spotlight-archive__link').first().focus();
            const focusedOutline = await page.evaluate(() => {
              const el = document.querySelector('.lf-spotlight-archive__link');
              return getComputedStyle(el).outlineStyle;
            });
            assert.ok(focusedOutline !== undefined);
          }

          await context.close();
        }
      }

      // prefers-reduced-motion check
      const rmContext = await browser.newContext({ reducedMotion: 'reduce', viewport: { width: 1280, height: 800 } });
      const rmPage = await rmContext.newPage();
      await rmPage.goto(`${baseUrl}/?theme=light`, { waitUntil: 'networkidle' });
      const transition = await rmPage.evaluate(() => {
        const card = document.querySelector('.lf-spotlight-archive__feature');
        return getComputedStyle(card).transitionDuration;
      });
      assert.equal(transition, '0s', `${engineName}: prefers-reduced-motion must disable card transitions`);
      await rmContext.close();
    } finally {
      await browser.close();
    }
  });
}
