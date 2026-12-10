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
	// The theme prints --perdita-color-on-primary (#fff for the preset), the label on a primary fill.
	'on-primary': '#fff',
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

test('related-post title hover reads the link token, then the preset primary (A208l)', () => {
	const css = read('inc/modules/related-posts/assets/related-posts.css');
	const hover = blocks(css, '.perdita-related__card:hover .perdita-related__title');
	assert.equal(hover.length, 1);
	assert.match(hover[0], /color:\s*var\(--perdita-color-link,\s*var\(--perdita-color-primary,\s*#3f6b5e\)\);/);
	assert.doesNotMatch(hover[0], /color:\s*var\(--perdita-color-primary/);
});

test('the required-field marker reads the link token, then the preset primary', () => {
	const css = read('assets/css/forms.css');
	const req = blocks(css, '.perdita-form__req');
	assert.equal(req.length, 1);
	assert.match(req[0], /color:\s*var\(--perdita-color-link,\s*var\(--perdita-color-primary,\s*#3f6b5e\)\);/);
	assert.doesNotMatch(req[0], /color:\s*var\(--perdita-color-primary/);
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

// Dark mode (theme setting layout.dark_mode, body class perdita-dark-ready).
// Front-end sheets only: the admin and Switch sheets stay as they are.
const frontCss = cssFiles.filter((f) => !/admin|switch/.test(relative(ROOT, f)));

// Every @media (prefers-color-scheme: dark) { ... } body in a sheet, brace matched.
function darkBlocks(css) {
	const out = [];
	const re = /@media\s*\(\s*prefers-color-scheme:\s*dark\s*\)\s*\{/g;
	let m;
	while ((m = re.exec(css))) {
		let depth = 1;
		let i = re.lastIndex;
		for (; i < css.length && depth > 0; i++) {
			if (css[i] === '{') depth++;
			else if (css[i] === '}') depth--;
		}
		out.push(css.slice(re.lastIndex, i - 1));
	}
	return out;
}

test('dark mode: no front-end rule paints a #fff label on the primary fill', () => {
	assert.ok(frontCss.length >= 5, `front-end sheets: ${frontCss.length}`);
	const bad = [];
	for (const f of frontCss) {
		const css = readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
		const re = /([^{}]+)\{([^{}]*)\}/g;
		let m;
		while ((m = re.exec(css))) {
			if (/background(?:-color)?:\s*var\(\s*--perdita-color-primary\b/.test(m[2]) && /(^|[;\s])color:\s*(#fff\b|#ffffff\b|white\b)/i.test(m[2])) {
				bad.push(`${relative(ROOT, f)}: ${m[1].trim()}`);
			}
		}
	}
	assert.deepEqual(bad, []);
	for (const rel of ['assets/css/forms.css', 'inc/modules/subscriptions/assets/subscriptions.css']) {
		assert.match(read(rel), /color:\s*var\(--perdita-color-on-primary, #fff\);/, rel);
	}
});

test('dark mode: every dark rule sits in a prefers-color-scheme dark block, scoped by .perdita-dark-ready', () => {
	let rules = 0;
	const bad = [];
	for (const f of frontCss) {
		const raw = readFileSync(f, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
		const inside = darkBlocks(raw);
		let rest = raw;
		for (const body of inside) {
			rest = rest.replace(body, '');
			const re = /([^{}]+)\{[^{}]*\}/g;
			let m;
			while ((m = re.exec(body))) {
				rules++;
				for (const sel of m[1].split(',')) {
					if (!sel.trim().startsWith('.perdita-dark-ready ')) bad.push(`${relative(ROOT, f)}: ${sel.trim()}`);
				}
			}
		}
		if (rest.includes('perdita-dark-ready')) bad.push(`${relative(ROOT, f)}: .perdita-dark-ready outside a dark block`);
	}
	assert.ok(rules >= 8, `dark rules: ${rules}`);
	assert.deepEqual(bad, []);
});

test('dark mode: status messages lighten to the decided dark colors', () => {
	for (const rel of ['assets/css/forms.css', 'inc/modules/subscriptions/assets/subscriptions.css']) {
		const dark = darkBlocks(read(rel)).join('\n');
		// #8fd19e is 7.36:1 and #ff9e8a 6.57:1 on a page of relative luminance 0.03.
		assert.match(dark, /is-success\s*\{\s*color:\s*#8fd19e;/, rel);
		assert.match(dark, /is-error\s*\{\s*color:\s*#ff9e8a;/, rel);
	}
	const store = darkBlocks(read('inc/modules/sales/assets/store.css')).join('\n');
	assert.match(store, /\.perdita-sales-btn\s*\{[^}]*background:\s*var\(--perdita-color-heading, #1c1b18\);[^}]*color:\s*var\(--perdita-color-bg, #f4f2ec\);/);
	assert.doesNotMatch(store, /rgba\(/);
});

test('admin menu shows the Playfair P mark, and the zip leaves out the wordpress.org art (item 188a)', () => {
	const php = read('inc/class-perdita-core-admin.php');
	assert.doesNotMatch(php, /dashicons-layout/);
	const m = php.match(/const MENU_ICON = 'data:image\/svg\+xml;base64,([A-Za-z0-9+/=]+)';/);
	assert.ok(m, 'MENU_ICON data URI');
	const svg = Buffer.from(m[1], 'base64').toString('utf8');
	assert.match(svg, /viewBox="0 0 20 20"/);
	assert.match(svg, /<path fill="#000" d="M2\.836 2Q/);
	assert.match(php, /self::MENU_ICON,\s*\n\s*59/);
	assert.match(read('bin/build-release.sh'), /^EXCLUDE_DIRS=\(bin tests dist wporg-assets\)$/m);
	for (const f of ['banner-772x250.png', 'banner-1544x500.png', 'icon-128x128.png', 'icon-256x256.png', 'icon.svg']) {
		assert.ok(statSync(join(ROOT, 'wporg-assets', f)).size > 0, f);
	}
});
