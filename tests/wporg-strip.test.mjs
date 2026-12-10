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
