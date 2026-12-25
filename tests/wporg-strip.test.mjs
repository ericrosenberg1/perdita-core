// Run: node --test tests/wporg-strip.test.mjs
// (tests/smoke.php runs it when node and python3 are on PATH.)
//
// The strip-marker step of bin/build-release.sh --wporg: bin/wporg-strip.py
// cuts every self-hosted-only region out of the staged tree. These checks run
// it on fixture trees in a temp folder, and check the repo's own markers.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, readFileSync, rmSync, cpSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { spawnSync } from 'node:child_process';

const ROOT = new URL('..', import.meta.url).pathname;
const SCRIPT = join(ROOT, 'bin/wporg-strip.py');
const GATES = join(ROOT, 'bin/wporg-gates.py');

function tree(files) {
	const dir = mkdtempSync(join(tmpdir(), 'wporg-strip-'));
	for (const [rel, body] of Object.entries(files)) {
		mkdirSync(join(dir, rel, '..'), { recursive: true });
		writeFileSync(join(dir, rel), body);
	}
	return dir;
}
function run(mode, dir) {
	return spawnSync('python3', [SCRIPT, mode, dir], { encoding: 'utf8' });
}

test('strip: PHP, template, CSS, and JS regions go with both marker lines, everything else stays', () => {
	const dir = tree({
		'a.php': "<?php\n$a = 1;\n\t// wporg-strip:start\n$b = 2;\n\t// wporg-strip:end\n$c = 3;\n",
		'tpl.php': "<div>\n<?php // wporg-strip:start ?>\n<p>self-hosted</p>\n<?php // wporg-strip:end ?>\n</div>\n",
		'x.css': ".a{}\n/* wporg-strip:start */\n.b{}\n/* wporg-strip:end */\n.c{}\n",
		'x.js': "var a=1;\n  /* wporg-strip:start */\nvar b=2;\n  /* wporg-strip:end */\nvar c=3;\n",
		'plain.php': "<?php\n$untouched = true;\n",
	});
	const r = run('strip', dir);
	assert.equal(r.status, 0, r.stderr);
	assert.equal(readFileSync(join(dir, 'a.php'), 'utf8'), "<?php\n$a = 1;\n$c = 3;\n");
	assert.equal(readFileSync(join(dir, 'tpl.php'), 'utf8'), "<div>\n</div>\n");
	assert.equal(readFileSync(join(dir, 'x.css'), 'utf8'), ".a{}\n.c{}\n");
	assert.equal(readFileSync(join(dir, 'x.js'), 'utf8'), "var a=1;\nvar c=3;\n");
	assert.equal(readFileSync(join(dir, 'plain.php'), 'utf8'), "<?php\n$untouched = true;\n");
	assert.match(r.stdout, /4 regions in 4 files/);
	rmSync(dir, { recursive: true, force: true });
});

test('check: validates and changes nothing', () => {
	const body = "<?php\n// wporg-strip:start\n$b = 2;\n// wporg-strip:end\n";
	const dir = tree({ 'a.php': body });
	const r = run('check', dir);
	assert.equal(r.status, 0, r.stderr);
	assert.equal(readFileSync(join(dir, 'a.php'), 'utf8'), body);
	rmSync(dir, { recursive: true, force: true });
});

for (const [name, files, message] of [
	['nesting', { 'n.php': "<?php\n// wporg-strip:start\n// wporg-strip:start\n// wporg-strip:end\n// wporg-strip:end\n" }, /n\.php:3: nested start marker/],
	['a start with no end', { 'u.php': "<?php\n$a = 1;\n// wporg-strip:start\n$b = 2;\n" }, /u\.php:3: start marker with no end marker/],
	['an end with no start', { 'e.css': ".a{}\n/* wporg-strip:end */\n" }, /e\.css:2: end marker with no start marker/],
	['a marker sharing its line with code', { 'm.php': "<?php\n$a = 1; // wporg-strip:start\n// wporg-strip:end\n" }, /m\.php:2: marker text on a line that is not exactly a marker/],
	['PHP comment syntax in a JS file', { 'w.js': "// wporg-strip:start\n// wporg-strip:end\n" }, /w\.js:1: marker text on a line/],
	['a marker in a file with no marker syntax', { 'notes.md': "wporg-strip:start\n" }, /notes\.md:1: marker text in a file type/],
	['a readme marker that is not the whole line', { 'readme.txt': "wporg-strip:start\n" }, /readme\.txt:1: marker text on a line that is not exactly a marker/],
]) {
	test(`error: ${name} fails with file and line and leaves the tree alone`, () => {
		const dir = tree(files);
		const before = Object.fromEntries(Object.keys(files).map((f) => [f, readFileSync(join(dir, f), 'utf8')]));
		const r = run('strip', dir);
		assert.equal(r.status, 1);
		assert.match(r.stderr, message);
		for (const f of Object.keys(files)) assert.equal(readFileSync(join(dir, f), 'utf8'), before[f]);
		rmSync(dir, { recursive: true, force: true });
	});
}

test('repo: every marker in the shipped code is balanced, and a stripped copy has no marker text', () => {
	const dir = mkdtempSync(join(tmpdir(), 'wporg-strip-repo-'));
	for (const part of ['perdita-core.php', 'uninstall.php', 'inc', 'assets']) cpSync(join(ROOT, part), join(dir, part), { recursive: true });
	const r = run('strip', dir);
	assert.equal(r.status, 0, r.stderr);
	assert.ok(!/ 0 regions/.test(r.stdout), 'the repo carries strip regions');
	const left = spawnSync('grep', ['-rIl', 'wporg-strip', dir], { encoding: 'utf8' });
	assert.equal(left.stdout, '');
	rmSync(dir, { recursive: true, force: true });
});

test('build script: --wporg runs the strip step and its gates', () => {
	const sh = readFileSync(join(ROOT, 'bin/build-release.sh'), 'utf8');
	assert.match(sh, /bin\/wporg-strip\.py" strip "\$work\/\$slug"/);
	assert.match(sh, /bin\/wporg-strip\.py" readme "\$readme_variant" "\$work\/\$slug\/readme\.txt"/);
	assert.match(sh, /readme\.txt still describes the self-hosted update check/);
	assert.match(sh, /the directory asks for 10,000 or fewer/);
	assert.match(sh, /no Perdita_Core_Updater, no Update URI, and no update filter/);
	assert.match(sh, /no call changes a plugin's activation status/);
	assert.match(sh, /node --check/);
	assert.match(sh, /PERDITA_ALLOW_INTERNAL_NOTES/);
	assert.match(sh, /bin\/wporg-gates\.py" "\$work\/\$slug"/);
	assert.match(sh, /rm -f "\$work\/\$slug\/inc\/class-perdita-core-legacy\.php"/);
	assert.match(sh, /zip_name="wporg\/\$\{slug\}-\$\{declared\}\.zip"/);
	assert.ok(!sh.includes('grep -v "$slug/inc/class-perdita-crypto.php'), 'no crypto exemption');
	for (const word of ['mycancertesting', 'hsatracker', 'nonprofitmanager', 'perdita.ericrosenberg.com', 'license server', 'license-server', 'MASTER-HANDOFF', 'handoff']) {
		assert.ok(sh.includes(`\t'${word}'\n`), word);
	}
});

test('readme: each variant keeps its own passages and loses every marker line', () => {
	const body = "Intro\n<!-- wporg-strip:start -->\nself-hosted only\n<!-- wporg-strip:end -->\n<!-- wporg-only:start\ndirectory only\nwporg-only:end -->\nOutro\n";
	const dir = tree({ 'readme.txt': body, 'copy.txt': body });
	let r = spawnSync('python3', [SCRIPT, 'readme', 'wporg', join(dir, 'readme.txt')], { encoding: 'utf8' });
	assert.equal(r.status, 0, r.stderr);
	assert.equal(readFileSync(join(dir, 'readme.txt'), 'utf8'), "Intro\ndirectory only\nOutro\n");
	r = spawnSync('python3', [SCRIPT, 'readme', 'selfhosted', join(dir, 'copy.txt')], { encoding: 'utf8' });
	assert.equal(r.status, 0, r.stderr);
	assert.equal(readFileSync(join(dir, 'copy.txt'), 'utf8'), "Intro\nself-hosted only\nOutro\n");
	rmSync(dir, { recursive: true, force: true });
});

test('readme: a nested, unclosed, or mismatched marker fails and leaves the file alone', () => {
	const cases = [
		"<!-- wporg-strip:start -->\na\n<!-- wporg-only:start\nb\nwporg-only:end -->\n<!-- wporg-strip:end -->\n",
		"<!-- wporg-only:start\nnever closed\n",
		"<!-- wporg-strip:start -->\na\nwporg-only:end -->\n",
		"text <!-- wporg-strip:start --> on a line with other words\n",
	];
	for (const body of cases) {
		const dir = tree({ 'readme.txt': body });
		const r = spawnSync('python3', [SCRIPT, 'readme', 'wporg', join(dir, 'readme.txt')], { encoding: 'utf8' });
		assert.equal(r.status, 1, body);
		assert.equal(readFileSync(join(dir, 'readme.txt'), 'utf8'), body);
		rmSync(dir, { recursive: true, force: true });
	}
});

test("readme: the repo's own readme.txt has balanced markers", () => {
	const dir = tree({ 'readme.txt': readFileSync(join(ROOT, 'readme.txt'), 'utf8') });
	const r = spawnSync('python3', [SCRIPT, 'readme', 'check', join(dir, 'readme.txt')], { encoding: 'utf8' });
	assert.equal(r.status, 0, r.stderr);
	rmSync(dir, { recursive: true, force: true });
});

// --- bin/wporg-gates.py, each gate against a small fixture ---

function gates(files) {
	const dir = tree(files);
	const r = spawnSync('python3', [GATES, dir], { encoding: 'utf8' });
	rmSync(dir, { recursive: true, force: true });
	return r;
}
const php = (line) => `<?php\n${line}\n`;

for (const [gate, message, lines] of [
	['keys, salts, and cookies', /a WordPress key, salt, or sign-in cookie name/, [
		"wp_salt( 'auth' );", '$k = AUTH_KEY;', '$k = SECURE_AUTH_KEY;', '$k = LOGGED_IN_KEY;', '$k = NONCE_KEY;',
		'$k = NONCE_SALT;', '$k = WP_CACHE_KEY_SALT;', '$c = LOGGED_IN_COOKIE;', '$c = AUTH_COOKIE;',
		'$c = SECURE_AUTH_COOKIE;', "$n = 'wordpress_logged_in_';", '// Reads no wordpress_logged_in cookie.',
	]],
	['prepend and must-use', /a PHP prepend line or a must-use plugin/, [
		"$a = 'auto_prepend_file';", "$f = $root . '.user.ini';", "$d = $content . '/mu-plugins';", '$d = WPMU_PLUGIN_DIR;',
	]],
	['cache words', /advanced-cache\.php or WP_CACHE outside inc\/switch\//, [
		"$f = 'advanced-cache.php';", "if ( defined( 'WP_CACHE' ) ) {}", '$l = self::WP_CACHE_LINE;',
	]],
	['config writes', /a write of wp-config\.php or the cache drop-in/, [
		"file_put_contents( $root . 'wp-config.php', $x );", 'rename( $tmp, $wp_config );', 'unlink( $this->advanced_cache );',
	]],
	['var_export', /gate failed: var_export/, ['echo var_export( $a, true ); // phpcs:ignore -- writes']],
	['uploads path', /a hard-coded uploads folder/, [
		"$d = ABSPATH . 'wp-content/uploads/x';", "$d = WP_CONTENT_DIR . '/uploads';",
	]],
	['pre-release label', /a pre-release label in a version string/, [
		"define( 'PERDITA_CORE_VERSION', '1.2.3-beta' );", "const MIN_THEME = '0.17.0-alpha';", '// Since 1.2.3-beta.',
		"$v = $version . '-beta';", "$v = '2.0 RC';",
	]],
	['clean-up class', /the self-hosted clean-up class/, [
		'Perdita_Core_Legacy::run();', "require PERDITA_CORE_DIR . 'inc/class-perdita-core-legacy.php';",
	]],
	['include paths', /include or require with a path not built from PERDITA_CORE_DIR or __DIR__/, [
		'require $file;', 'include_once( $dir . \'/x.php\' );', '$c = include self::path();', 'require_once WP_PLUGIN_DIR . "/$slug/x.php";',
		"require get_template_directory() . '/x.php';", "require $base . PERDITA_CORE_DIR . 'x.php';",
		"require PERDITA_CORE_DIR_OLD . $x;", "require __DIR__ . '/a.php' === $x ?: $other;", "require $x ?? __DIR__ . '/a.php';",
	]],
]) {
	test(`gate: ${gate}`, () => {
		for (const line of lines) {
			const r = gates({ 'inc/a.php': php(line) });
			assert.equal(r.status, 1, line);
			assert.match(r.stderr, message, line);
			assert.match(r.stderr, /inc\/a\.php:2: /, line);
		}
	});
}

test('gate: what stays allowed', () => {
	const r = gates({
		'inc/a.php': php([
			"require PERDITA_CORE_DIR . 'inc/x.php';",
			"require_once PERDITA_CORE_DIR . 'inc/modules/' . $id . '/module.php';",
			"include __DIR__ . '/' . $name . '.php';",
			"require dirname( __DIR__, 2 ) . '/x.php';",
			"require_once ( dirname( __FILE__ ) . '/x.php' );",
			"require_once ABSPATH . 'wp-admin/includes/upgrade.php';",
			"// We never include $this one, or require $that.",
			"$t = 'Please include the $amount'; $o->require( $x ); $include = 1;",
			"$g = 'v1beta'; $h = 'public beta'; $u = wp_upload_dir(); $p = 1.5;",
			'$t = NONCE_ACTION . SALT_LENGTH_X;',
		].join('\n')),
		'tpl.php': '<p>Please include $5 and require $6.</p>\n<?php echo 1; ?>\n',
	});
	assert.equal(r.status, 0, r.stderr);
});

test('gate: inc/switch/ may name the drop-in and WP_CACHE, and nothing else', () => {
	const ok = gates({ 'inc/switch/a.php': php("$f = 'advanced-cache.php'; $w = defined( 'WP_CACHE' );") });
	assert.equal(ok.status, 0, ok.stderr);
	const write = gates({ 'inc/switch/a.php': php("unlink( $dir . '/advanced-cache.php' );") });
	assert.match(write.stderr, /a write of wp-config\.php or the cache drop-in/);
	const salt = gates({ 'inc/switch/a.php': php('wp_salt();'), 'inc/class-perdita-crypto.php': php('wp_salt();') });
	assert.match(salt.stderr, /inc\/switch\/a\.php:2/);
	assert.match(salt.stderr, /inc\/class-perdita-crypto\.php:2/, 'no exemption for Perdita_Crypto');
});

test('gate: file names and readme text count, and one run lists every failure', () => {
	const r = gates({
		'inc/class-perdita-core-legacy.php': php('$a = 1;'),
		'inc/.user.ini': '\n',
		'readme.txt': 'Stable tag: 1.2.3\n= 1.2.3-beta =\n* We write mu-plugins.\n',
		'inc/b.php': php('var_export( $x ); require $y;'),
	});
	assert.equal(r.status, 1);
	for (const want of [
		/class-perdita-core-legacy\.php: the file name/, /\.user\.ini: the file name/, /readme\.txt:2: /, /readme\.txt:3: /,
		/gate failed: var_export/, /include or require/, /\d+ gates failed with \d+ hits/,
	]) assert.match(r.stderr, want);
});
