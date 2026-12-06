// Run: node --test tests/brand-colors.test.mjs
// (tests/smoke-brand-css.php runs it from smoke.php when node is on PATH.)
//
// Static checks for the 2026-12 brand pass. No WordPress needed. They pin the
// consent banner's ring and link colors, hold every fallback inside a
// var(--perdita-color-*, ...) or var(--perdita-ui-*, ...) to the theme's
// default preset, keep form inputs on the muted control border, and keep
// the old inline green off the files the pass changed.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const ROOT = new URL('..', import.meta.url).pathname;

function walk(dir, ext, out = []) {
	for (const name of readdirSync(dir)) {
		if (['tests', '.git', 'node_modules', 'vendor'].includes(name)) continue;
		const p = join(dir, name);
		if (statSync(p).isDirectory()) walk(p, ext, out);
		else if (name.endsWith(ext)) out.push(p);
	}
	return out;
}
const read = (rel) => readFileSync(join(ROOT, rel), 'utf8');
const cssFiles = walk(ROOT, '.css');

// Declarations of a selector block whose selector contains `needle`.
function blocks(css, needle) {
	const found = [];
	const re = /([^{}]+)\{([^{}]*)\}/g;
	let m;
	while ((m = re.exec(css))) {
		if (m[1].includes(needle)) found.push(m[2]);
	}
	return found;
}

test('consent banner: focus ring is fixed #9fb5ae on the link and both buttons', () => {
	const css = read('inc/modules/analytics/assets/banner.css');
	for (const sel of ['.perdita-consent-banner__link:focus-visible', '.perdita-consent-banner__btn:focus-visible']) {
		const b = blocks(css, sel);
		assert.equal(b.length, 1, sel);
		assert.match(b[0], /outline:\s*3px solid #9fb5ae;/i, sel);
		assert.doesNotMatch(b[0], /--perdita-consent-accent/, sel);
	}
});

test('consent banner: Accept border is #9fb5ae and the fill keeps the accent', () => {
	const css = read('inc/modules/analytics/assets/banner.css');
	const b = blocks(css, '__btn--accept').find((x) => /background/.test(x));
	assert.match(b, /background:\s*var\( --perdita-consent-accent, #3f6b5e \)/);
	assert.match(b, /border-color:\s*#9fb5ae;/i);
});

test('consent banner: link is #c2d0cb, hover #f4f2ec, page ring keeps the accent', () => {
	const css = read('inc/modules/analytics/assets/banner.css');
	const link = blocks(css, '.perdita-consent-banner__link').find((x) => /^\s*color:/.test(x));
	assert.match(link, /color:\s*#c2d0cb;/i);
	const hover = blocks(css, '.perdita-consent-banner__link:hover')[0];
	assert.match(hover, /color:\s*#f4f2ec;/i);
	const prefs = blocks(css, '#perdita-consent-prefs:focus-visible')[0];
	assert.match(prefs, /var\( --perdita-consent-accent, #3f6b5e \)/);
	assert.doesNotMatch(css, /#b9d3c9/i);
});

// The theme's default preset, with the post-pass muted.
const PRESET = {
	primary: '#3f6b5e', 'primary-hover': '#2e5246', 'link-hover': '#2e5246',
	muted: '#6b675f', bg: '#f4f2ec', surface: '#fbfaf6', border: '#e4e1d8',
	heading: '#1c1b18', text: '#33312c', radius: '8px',
};
// danger has no preset value (the documented exception), and the -rgb triplets are not hex.
const SKIP = /^(danger|danger-hover|primary-rgb|primary-hover-rgb)$/;

test('no var(--perdita-color-*|ui-*, fallback) in Core CSS differs from the preset', () => {
	const bad = [];
	let seen = 0;
	for (const f of cssFiles) {
		const css = readFileSync(f, 'utf8');
		const re = /([a-z-]+)\s*:\s*[^;{}]*?var\(\s*--perdita-(?:color|ui)-([a-z-]+)\s*,\s*(#[0-9a-f]{3,8}|[0-9.]+px)\s*\)/gi;
		let m;
		while ((m = re.exec(css))) {
			const [, prop, token, fb] = m;
			if (SKIP.test(token) || !(token in PRESET)) continue;
			seen++;
			// Form fields use the muted token as their border, with the same #6b675f fallback.
			if (fb.toLowerCase() !== PRESET[token]) {
				bad.push(`${relative(ROOT, f)}: ${prop} ${token} ${fb}`);
			}
		}
	}
	assert.ok(seen > 20, `parsed ${seen} fallbacks`);
	assert.deepEqual(bad, []);
});

test('form, subscribe, and related-post controls use the muted control border', () => {
	for (const rel of ['assets/css/forms.css', 'inc/modules/subscriptions/assets/subscriptions.css']) {
		const css = read(rel);
		const b = blocks(css, 'input[type=').concat(blocks(css, 'select'), blocks(css, 'textarea')).join('\n');
		assert.match(b, /border:\s*1px solid var\(--perdita-color-muted, #6b675f\);/, rel);
		assert.doesNotMatch(b, /--perdita-color-border/, rel);
	}
});

test('front-end form messages use the decided ok and error colors', () => {
	for (const rel of ['assets/css/forms.css', 'inc/modules/subscriptions/assets/subscriptions.css']) {
		const css = read(rel);
		assert.match(css, /is-success\s*\{\s*color:\s*#2f6a3a;/, rel);
		assert.match(css, /is-error\s*\{\s*color:\s*#a3361f;/, rel);
		assert.doesNotMatch(css, /#0a7c2f|#b32d2e/i, rel);
	}
});

test('store button is #1c1b18 and Core CSS outside the admin sheet uses no radius under 8px except pills', () => {
	assert.doesNotMatch(read('inc/modules/sales/assets/store.css'), /#1a1a1a/i);
	const bad = [];
	for (const f of cssFiles) {
		if (f.endsWith('perdita-admin.css')) continue;
		const re = /border-radius:\s*([^;]+);/g;
		let m;
		const css = readFileSync(f, 'utf8');
		while ((m = re.exec(css))) {
			if (/^\d+px$/.test(m[1].trim()) && ![8, 999].includes(parseInt(m[1], 10))) bad.push(`${relative(ROOT, f)}: ${m[1]}`);
		}
	}
	assert.deepEqual(bad, []);
});

test('no inline #008a20 remains in the PHP files this pass changed', () => {
	const changed = [
		'inc/class-perdita-forms-admin.php',
		'inc/modules/sales/class-perdita-sales-admin.php',
		'inc/modules/pagespeed/class-perdita-pagespeed-admin.php',
		'inc/modules/mcp/class-perdita-mcp-oauth.php',
		'inc/class-perdita-seo-admin.php',
	];
	for (const rel of changed) assert.doesNotMatch(read(rel), /#008a20/i, rel);
	assert.match(read('inc/class-perdita-forms-admin.php'), /color:#007017;/);
	assert.match(read('inc/modules/mcp/class-perdita-mcp-oauth.php'), /border:1px solid #e4e1d8;/);
	// #996800 is 4.25:1 on the admin page gray. #8a4d00 is 5.87:1.
	assert.match(read('inc/modules/sales/class-perdita-sales-admin.php'), /'Pending', 'perdita-core' \), '#8a4d00'/);
	assert.doesNotMatch(read('inc/modules/sales/class-perdita-sales-admin.php'), /#996800/i);
});

test('admin danger red is the brand #a3361f, never WordPress #b32d2e (item 188d)', () => {
	const files = walk(ROOT, '.css').concat(walk(ROOT, '.php'));
	const bad = files.filter((p) => !p.includes('/tests/') && /#b32d2e|#8a2424/i.test(readFileSync(p, 'utf8'))).map((p) => relative(ROOT, p));
	assert.deepEqual(bad, []);
	assert.match(read('inc/class-perdita-core-admin-ui.php'), /'--perdita-ui-danger'\s*=> '#a3361f'/);
	assert.match(read('inc/class-perdita-core-admin-ui.php'), /'--perdita-ui-danger-hover'\s*=> '#8b2e1a'/);
});
