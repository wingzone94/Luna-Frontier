import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');

test('hero slider CSS defines all 5 responsive title size tiers with >=1rem floor', () => {
	const css = readFileSync(join(root, 'assets/css/lf-hero-slider.css'), 'utf8');

	for (const tier of ['xl', 'lg', 'md', 'sm', 'xs']) {
		const desktopMatches = css.match(new RegExp(`\\.lf-hero-slide__title\\[data-lf-hero-title-size="${tier}"\\]`, 'g')) || [];
		assert.equal(
			desktopMatches.length,
			2,
			`tier "${tier}" must appear once in desktop base rules and once in @media (max-width: 767px)`
		);
	}

	assert.doesNotMatch(
		css,
		/\.lf-hero-slide__title\[data-lf-hero-title-size="[^"]+"\]\s*\{[^}]*font-size:\s*(?:0\.\d+rem|1[0-4]px)/,
		'hero slide title minimum font-size must not drop below 1rem'
	);
});

test('hero slider template renders data-lf-hero-title-size and JS does not mutate title sizes post-render', () => {
	const php = readFileSync(join(root, 'inc/hero-slider.php'), 'utf8');
	const tpl = readFileSync(join(root, 'template-parts/hero-slider.php'), 'utf8');
	const js = readFileSync(join(root, 'assets/js/lf-hero-slider.js'), 'utf8');

	assert.match(php, /function lf_hero_slider_get_title_size\(/);
	assert.match(tpl, /data-lf-hero-title-size="/);
	assert.doesNotMatch(
		js,
		/fitHeroTitles|data-lf-hero-title-size/,
		'JS must not overwrite data-lf-hero-title-size after render (prevents slide switch layout jump)'
	);
});
