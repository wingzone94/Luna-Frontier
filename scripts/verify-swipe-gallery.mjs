/**
 * Luna Frontier — スワイプギャラリー・画像スポイラー E2E 回帰テスト（Playwright）
 *
 * PHP レンダラー（inc/luna/swipe-gallery.php）から実際のマークアップを生成し、
 * Luna Frontier のデザイントークン（_tokens.css）、luna-swipe-gallery.css、
 * luna-swipe-gallery.js を読み込んだテストページ上で Chromium / WebKit / Firefox を検証する。
 */

import { chromium, webkit, firefox } from 'playwright';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const ROOT = resolve(process.cwd());
const ARTIFACT_DIR = process.env.LF_SCREENSHOT_DIR || resolve(ROOT, 'test-results/swipe-gallery');
mkdirSync(ARTIFACT_DIR, { recursive: true });

// 1. PHP レンダラーからテスト用 HTML を生成（実コードの出力をそのまま検証）
const phpHarness = `
define('ABSPATH', '${ROOT}/');
define('LUNA_FRONTIER_DIR', '${ROOT}');
define('LUNA_FRONTIER_URI', 'http://localhost');
function add_filter($t,$c,$p=10,$a=1){}
function add_action($t,$c,$p=10,$a=1){}
function apply_filters($t,$v){return $v;}
function is_admin(){return false;}
function is_feed(){return false;}
function doing_filter($f){return false;}
function absint($v){return abs((int)$v);}
function esc_attr($s){return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');}
function esc_html($s){return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');}
function esc_html__($s,$d=''){return esc_html($s);}
function esc_url($u){return (string)$u;}
function esc_url_raw($u){return (string)$u;}
function sanitize_text_field($s){return trim(strip_tags((string)$s));}
function wp_kses_post($s){return (string)$s;}
function wp_unique_id($p=''){static $i=0; return $p.(++$i);}
function wp_style_is($h,$l=''){return false;}
function wp_script_is($h,$l=''){return false;}
require_once '${ROOT}/inc/luna/swipe-gallery.php';

$svg = function($w, $h, $bg, $label) {
	$raw = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'"><rect width="100%" height="100%" fill="'.$bg.'"/><text x="50%" y="50%" dominant-baseline="middle" text-anchor="middle" fill="#fff" font-size="36" font-family="sans-serif">'.$label.'</text></svg>';
	return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($raw);
};

// A: 通常のギャラリー（横長・縦長・正方形・破損画像の混在）
echo '<h2>A. Normal Gallery</h2>';
echo luna_frontier_render_swipe_gallery_block([
	'images' => [
		['url' => $svg(1200, 675, '#3b5998', 'Slide 1 (16:9)'), 'alt' => 'Landscape 1', 'caption' => '1枚目のキャプション', 'credit' => '© Luminous Core'],
		['url' => $svg(600, 900, '#2e7d32', 'Slide 2 (2:3)'), 'alt' => 'Portrait 2', 'caption' => '2枚目（縦長画像）', 'credit' => ''],
		['url' => $svg(800, 800, '#8e24aa', 'Slide 3 (1:1)'), 'alt' => 'Square 3', 'caption' => '3枚目（正方形）', 'credit' => ''],
		['url' => 'http://127.0.0.1:1/broken-image.png', 'alt' => 'Broken 4', 'caption' => '4枚目（破損画像テスト）', 'credit' => ''],
	],
]);

// B: 個別画像スポイラーを含むギャラリー
echo '<h2>B. Per-Image Spoiler Gallery</h2>';
echo luna_frontier_render_swipe_gallery_block([
	'images' => [
		['url' => $svg(1200, 675, '#1565c0', 'Safe Slide 1'), 'alt' => 'Safe 1', 'caption' => '通常スライド1', 'spoiler' => false],
		['url' => $svg(1200, 675, '#c62828', 'Spoiler Slide 2'), 'alt' => 'Secret Boss 2', 'caption' => 'ボス戦ネタバレキャプション2', 'credit' => '© Spoiler Credit', 'spoiler' => true, 'spoilerWarning' => 'この画像には重要な場面を含みます'],
		['url' => $svg(1200, 675, '#6a1b9a', 'Spoiler Slide 3'), 'alt' => 'Secret Ending 3', 'caption' => 'エンディングネタバレ3', 'spoiler' => true],
	],
]);

// C: ギャラリー全体をネタバレ防止（内部にさらに個別スポイラーあり）
echo '<h2>C. Gallery-Wide Spoiler</h2>';
echo luna_frontier_render_swipe_gallery_block([
	'gallerySpoiler' => true,
	'spoilerWarning' => 'ギャラリー全体がクリア後ネタバレです',
	'images' => [
		['url' => $svg(1200, 675, '#00695c', 'Gallery Spoiler 1'), 'alt' => 'GS 1', 'caption' => 'ギャラリー内通常画像1', 'spoiler' => false],
		['url' => $svg(1200, 675, '#ad1457', 'Nested Individual Spoiler 2'), 'alt' => 'GS 2 Secret', 'caption' => '個別保護付きスライド2', 'spoiler' => true],
	],
]);

// D: 単体画像スポイラー（core/image 拡張）
echo '<h2>D. Standalone Image Spoiler</h2>';
echo luna_frontier_render_core_image_spoiler(
	'<figure class="wp-block-image"><img src="'.$svg(1200, 675, '#bf360c', 'Standalone Spoiler').'" alt="True Identity" /><figcaption>単体ネタバレキャプション</figcaption></figure>',
	['blockName' => 'core/image', 'attrs' => ['lunaSpoiler' => true, 'lunaSpoilerWarning' => '物語終盤のシーンです', 'lunaSpoilerButtonLabel' => 'タップして表示']]
);
`;

const bodyHtml = execFileSync('php', ['-r', phpHarness], { encoding: 'utf8' });
const tokensCss = readFileSync(resolve(ROOT, 'src/luna/styles/_tokens.css'), 'utf8');
const galleryCss = readFileSync(resolve(ROOT, 'src/luna/styles/luna-swipe-gallery.css'), 'utf8');
const galleryJs = readFileSync(resolve(ROOT, 'src/luna/swipe-gallery.js'), 'utf8')
	.replace(/^export\s+/gm, '');

const fullHtml = `<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Luna Frontier Swipe Gallery & Image Spoiler E2E</title>
<style>
${tokensCss}
${galleryCss}
body { margin: 0; padding: 24px 16px; background: var(--lf-paper-sunken, #fff4e5); color: var(--lc-on-surface, #2b1700); }
main { max-width: 760px; margin: 0 auto; }
</style>
</head>
<body class="lf-theme">
<main>
${bodyHtml}
</main>
<script type="module">
${galleryJs}
</script>
</body>
</html>`;

const htmlPath = resolve(ARTIFACT_DIR, 'fixture.html');
writeFileSync(htmlPath, fullHtml, 'utf8');
const fileUrl = 'file://' + htmlPath;

function assert(cond, msg) {
	if (!cond) throw new Error('ASSERTION FAILED: ' + msg);
}

async function runSuiteOnBrowser(browserType, name) {
	let browser;
	try {
		browser = await browserType.launch();
	} catch (err) {
		return { browser: name, status: 'skipped', reason: err.message.split('\n')[0] };
	}

	const results = [];
	try {
		// 1. Desktop (JS Enabled)
		const context = await browser.newContext({ viewport: { width: 1024, height: 900 } });
		const page = await context.newPage();
		await page.goto(fileUrl, { waitUntil: 'load' });
		await page.waitForTimeout(150);

		const galleries = page.locator('[data-lf-swipe-gallery="true"]');
		assert((await galleries.count()) === 3, `${name}: expected 3 galleries`);

		const gA = galleries.nth(0);
		const gB = galleries.nth(1);
		const gC = galleries.nth(2);
		const imgD = page.locator('[data-lf-image-spoiler="true"]').first();

		// A: Prev/Next & Counter & Dots & Aspect Ratio Stability
		const initialHeight = (await gA.locator('.lf-sg-media-box').first().boundingBox()).height;
		assert(await gA.locator('[data-lf-sg-action="prev"]').isDisabled(), `${name}: prev disabled at slide 0`);
		await gA.locator('[data-lf-sg-action="next"]').click();
		await page.waitForTimeout(350);
		assert((await gA.locator('.lf-sg-counter').textContent()).trim() === '2 / 4', `${name}: counter updated to 2 / 4`);
		assert((await gA.locator('.lf-sg-dot').nth(1).getAttribute('aria-current')) === 'true', `${name}: dot 2 active`);
		const secondHeight = (await gA.locator('.lf-sg-media-box').nth(1).boundingBox()).height;
		assert(Math.abs(initialHeight - secondHeight) < 2, `${name}: height stable across mixed aspect ratios (${initialHeight} vs ${secondHeight})`);
		// Inactive slide is inert
		assert(await gA.locator('.lf-sg-slide').nth(0).evaluate((el) => el.inert === true), `${name}: inactive slide 0 is inert`);
		assert(await gA.locator('.lf-sg-slide').nth(1).evaluate((el) => el.inert === false), `${name}: active slide 1 is not inert`);
		results.push('Mouse prev/next, counter, dots, inert & aspect-ratio stability');

		// A: Keyboard ArrowRight / ArrowLeft
		await gA.locator('.lf-sg-track').focus();
		await page.keyboard.press('ArrowRight');
		await page.waitForTimeout(350);
		assert((await gA.locator('.lf-sg-counter').textContent()).trim() === '3 / 4', `${name}: ArrowRight moved to 3 / 4`);
		await page.keyboard.press('ArrowRight');
		await page.waitForTimeout(350);
		assert((await gA.locator('.lf-sg-counter').textContent()).trim() === '4 / 4', `${name}: ArrowRight moved to 4 / 4`);
		assert(await gA.locator('[data-lf-sg-action="next"]').isDisabled(), `${name}: next disabled at last slide`);
		// Broken image fallback on slide 4
		await page.waitForTimeout(250);
		assert(await gA.locator('.lf-sg-slide').nth(3).locator('.lf-sg-error-fallback').isVisible(), `${name}: broken image fallback visible`);
		results.push('Keyboard navigation, end-state disable & broken image fallback');

		// A: Multiple galleries independence (gB still at 1 / 3)
		assert((await gB.locator('.lf-sg-counter').textContent()).trim() === '1 / 3', `${name}: Gallery B independent from A`);
		results.push('Multiple galleries independence');

		// B: Per-slide spoiler reveal, independence across slides, re-hide, and swipe mis-trigger prevention
		await gB.locator('.lf-sg-dot').nth(1).click();
		const galleryTrack = await gB.locator('.lf-sg-track').elementHandle();
		await page.waitForFunction((track) => {
			const slide = track.querySelectorAll('.lf-sg-slide')[1];
			const status = track.closest('[data-lf-swipe-gallery]').querySelector('.lf-sg-live');
			return Math.abs(track.scrollLeft - slide.offsetLeft) <= 1 &&
				status.textContent.startsWith('2 / 3 ');
		}, galleryTrack, { timeout: 5000 });
		const slideB2 = gB.locator('.lf-sg-slide').nth(1);
		const slideB3 = gB.locator('.lf-sg-slide').nth(2);
		assert((await slideB2.getAttribute('data-lf-revealed')) === 'false', `${name}: slide B2 starts locked`);
		assert((await slideB2.locator('img').getAttribute('alt')) === '', `${name}: slide B2 alt empty while locked`);
		assert(await slideB2.locator('.lf-sg-meta').isHidden(), `${name}: slide B2 caption hidden while locked`);

		// Simulate horizontal drag (>10px) over reveal button — must NOT reveal
		const revealB2Btn = slideB2.locator('[data-lf-sg-action="reveal-slide"]');
		const boxB2 = await revealB2Btn.boundingBox();
		await page.mouse.move(boxB2.x + boxB2.width / 2, boxB2.y + boxB2.height / 2);
		await page.mouse.down();
		await page.mouse.move(boxB2.x + boxB2.width / 2 - 40, boxB2.y + boxB2.height / 2, { steps: 4 });
		await page.mouse.up();
		assert((await slideB2.getAttribute('data-lf-revealed')) === 'false', `${name}: swipe drag did NOT accidentally reveal spoiler`);

		// Explicit click reveals ONLY slide B2, NOT slide B3
		await revealB2Btn.click();
		assert((await slideB2.getAttribute('data-lf-revealed')) === 'true', `${name}: slide B2 revealed`);
		assert((await slideB2.locator('img').getAttribute('alt')) === 'Secret Boss 2', `${name}: slide B2 alt restored on reveal`);
		assert(await slideB2.locator('.lf-sg-meta').isVisible(), `${name}: slide B2 caption shown on reveal`);
		assert(await slideB2.locator('.lf-slide-revealed-badge').isVisible(), `${name}: slide B2 status badge shown`);
		assert((await slideB3.getAttribute('data-lf-revealed')) === 'false', `${name}: slide B3 remains locked`);

		// Re-hide slide B2
		await slideB2.locator('[data-lf-sg-action="hide-slide"]').click();
		assert((await slideB2.getAttribute('data-lf-revealed')) === 'false', `${name}: slide B2 re-hidden`);
		assert((await slideB2.locator('img').getAttribute('alt')) === '', `${name}: slide B2 alt cleared on re-hide`);
		results.push('Per-slide spoiler reveal/re-hide, independence & swipe mis-trigger guard');

		// C: Gallery-wide spoiler vs individual slide spoiler distinction
		assert((await gC.getAttribute('data-lf-gallery-revealed')) === 'false', `${name}: Gallery C starts locked`);
		await gC.locator('[data-lf-sg-action="reveal-gallery"]').click();
		assert((await gC.getAttribute('data-lf-gallery-revealed')) === 'true', `${name}: Gallery C unlocked`);
		// Slide C1 (not individually protected) is now visible, while Slide C2 (individually protected) is STILL locked!
		assert((await gC.locator('.lf-sg-slide').nth(0).locator('img').getAttribute('alt')) === 'GS 1', `${name}: Gallery C slide 1 visible after gallery unlock`);
		assert((await gC.locator('.lf-sg-slide').nth(1).getAttribute('data-lf-revealed')) === 'false', `${name}: Gallery C slide 2 stays individually locked`);
		assert((await gC.locator('.lf-sg-slide').nth(1).locator('img').getAttribute('alt')) === '', `${name}: Gallery C slide 2 alt still hidden`);
		// Re-hide entire gallery
		await gC.locator('.lf-sg-slide').nth(0).locator('[data-lf-sg-action="hide-gallery"]').click();
		assert((await gC.getAttribute('data-lf-gallery-revealed')) === 'false', `${name}: Gallery C re-hidden`);
		results.push('Gallery-wide spoiler distinct from individual slide spoiler');

		// D: Standalone core/image spoiler
		assert((await imgD.getAttribute('data-lf-revealed')) === 'false', `${name}: Standalone spoiler starts locked`);
		const dBeforeH = (await imgD.locator('.lf-image-spoiler__frame').boundingBox()).height;
		await imgD.locator('[data-lf-is-action="reveal"]').click();
		assert((await imgD.getAttribute('data-lf-revealed')) === 'true', `${name}: Standalone spoiler revealed`);
		assert((await imgD.locator('img').getAttribute('alt')) === 'True Identity', `${name}: Standalone alt restored`);
		const dAfterH = (await imgD.locator('.lf-image-spoiler__frame').boundingBox()).height;
		assert(Math.abs(dBeforeH - dAfterH) < 2, `${name}: Standalone height stable on reveal`);
		await imgD.locator('[data-lf-is-action="hide"]').click();
		assert((await imgD.getAttribute('data-lf-revealed')) === 'false', `${name}: Standalone re-hidden`);
		results.push('Standalone core/image spoiler reveal/re-hide & layout stability');

		// Light & Dark mode screenshots (Chromium only to avoid duplicate files)
		if (name === 'chromium') {
			await page.screenshot({ path: resolve(ARTIFACT_DIR, 'light-mode.png'), fullPage: true });
			await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
			await page.waitForTimeout(100);
			await page.screenshot({ path: resolve(ARTIFACT_DIR, 'dark-mode.png'), fullPage: true });
			results.push('Light & dark mode screenshots captured');
		}
		await context.close();

		// 2. Touch / Mobile swipe test
		const mobileCtx = await browser.newContext({
			viewport: { width: 390, height: 844 },
			hasTouch: true,
			isMobile: name !== 'firefox',
		});
		const mobilePage = await mobileCtx.newPage();
		await mobilePage.goto(fileUrl, { waitUntil: 'load' });
		await mobilePage.waitForTimeout(150);
		const mTrack = mobilePage.locator('[data-lf-swipe-gallery="true"]').first().locator('.lf-sg-track');
		await mTrack.evaluate((el) => { el.scrollLeft = el.clientWidth; });
		await mobilePage.waitForTimeout(300);
		const mCounter = (await mobilePage.locator('[data-lf-swipe-gallery="true"]').first().locator('.lf-sg-counter').textContent()).trim();
		assert(mCounter === '2 / 4', `${name}: mobile scroll synced counter (${mCounter})`);
		if (name === 'chromium') {
			await mobilePage.screenshot({ path: resolve(ARTIFACT_DIR, 'mobile-view.png'), fullPage: false });
		}
		await mobileCtx.close();
		results.push('Mobile viewport & scroll-snap counter sync');

		// 3. JavaScript Disabled protection & <details> fallback test
		const noJsCtx = await browser.newContext({ viewport: { width: 1024, height: 900 }, javaScriptEnabled: false });
		const noJsPage = await noJsCtx.newPage();
		await noJsPage.goto(fileUrl, { waitUntil: 'load' });
		const noJsImg = noJsPage.locator('[data-lf-image-spoiler="true"]').first();
		const blurBefore = await noJsImg.locator('.lf-image-spoiler__media').evaluate((el) => getComputedStyle(el).filter);
		assert(blurBefore.includes('blur('), `${name}: No-JS spoiler is blurred initially (${blurBefore})`);
		const noJsSummary = noJsImg.locator('.lf-is-nojs summary');
		const waitForNativeSpoiler = async (open, filter) => {
			const deadline = Date.now() + 5000;
			let state;
			do {
				state = await noJsImg.evaluate((spoiler) => {
					const details = spoiler.querySelector('details.lf-is-nojs');
					const media = spoiler.querySelector('.lf-image-spoiler__media');
					return { open: details.open, filter: getComputedStyle(media).filter };
				});
				if (state.open === open && state.filter === filter) return;
				await delay(25);
			} while (Date.now() < deadline);
			throw new Error(`${name}: No-JS spoiler expected open=${open} and filter=${filter}, got ${JSON.stringify(state)}`);
		};
		await noJsSummary.click();
		await waitForNativeSpoiler(true, 'none');
		await noJsSummary.click();
		await waitForNativeSpoiler(false, blurBefore);
		await noJsCtx.close();
		results.push('JavaScript-disabled blur protection & native <details> toggle');

		return { browser: name, status: 'passed', checks: results };
	} finally {
		await browser.close();
	}
}

const targets = [
	[chromium, 'chromium'],
	[webkit, 'webkit'],
	[firefox, 'firefox'],
];

let failed = false;
for (const [type, name] of targets) {
	try {
		const res = await runSuiteOnBrowser(type, name);
		console.log(JSON.stringify(res));
	} catch (err) {
		failed = true;
		console.error(JSON.stringify({ browser: name, status: 'failed', error: err.message }));
	}
}

process.exit(failed ? 1 : 0);
