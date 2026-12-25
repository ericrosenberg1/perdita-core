#!/usr/bin/env python3
"""Check a staged wordpress.org build tree, after the strip step.

Usage:
  bin/wporg-gates.py <dir>

We run every gate on every file and list all failures in one run, each with
file and line, then exit 1. We exempt no file. In inc/switch/ alone we allow
the names of the cache drop-in and its wp-config.php constant, since there we
only read other plugins' leftovers. We leave bin/ out of both zips.
"""

import os
import re
import sys

BINARY = ('.png', '.jpg', '.jpeg', '.gif', '.webp', '.ico', '.woff', '.woff2', '.ttf', '.eot', '.mo', '.zip', '.pdf')
# One pre-release label rule for version strings: a number with a label, or a
# quoted label on its own.
LABEL = r'(?<![\d.])\d+\.\d+(?:\.\d+)*[-+~_ .]?(?i:alpha|beta|rc)(?![A-Za-z])|[\'"]-(?i:alpha|beta|rc)(?:\.?\d+)?[\'"]'
WRITE_CALL = r'\b(?:file_put_contents|fopen|fwrite|rename|copy|unlink|wp_delete_file|write_atomic|put_contents|move_uploaded_file|touch|chmod)\s*\('


def outside_switch(rel):
    return not rel.startswith('inc/switch/')


# (error message, pattern, which files). We also match each pattern against
# the file's own path.
RULES = [
    ('a WordPress key, salt, or sign-in cookie name',
     r'\bwp_salt\b|\b(?:SECURE_AUTH|LOGGED_IN|AUTH|NONCE)_(?:KEY|COOKIE)\b|\b[A-Z0-9_]*_SALT\b|wordpress_logged_in', None),
    ('a PHP prepend line or a must-use plugin',
     r'auto_prepend_file|\.user\.ini|mu-plugins|WPMU_PLUGIN_DIR', None),
    ('advanced-cache.php or WP_CACHE outside inc/switch/',
     r'advanced-cache\.php|WP_CACHE(?![A-Za-z0-9])', outside_switch),
    ('a write of wp-config.php or the cache drop-in',
     WRITE_CALL + r'.*(?:wp[-_]config|advanced[-_]cache)', None),
    ('var_export', r'\bvar_export\b', None),
    ('a hard-coded uploads folder (use wp_upload_dir())',
     r'wp-content[\\/]+uploads|WP_CONTENT_(?:DIR|URL)\s*\.\s*[\'"]/?uploads', None),
    ('a pre-release label in a version string', LABEL, None),
    ('the self-hosted clean-up class', r'Perdita_Core_Legacy|class-perdita-core-legacy|Perdita_Crypto_Upgrade|class-perdita-crypto-upgrade', None),
]
INCLUDE_MESSAGE = 'include or require with a path not built from PERDITA_CORE_DIR or __DIR__'
OWN_FOLDER = re.compile(r'^(?:PERDITA_CORE_DIR\b|__DIR__\b|dirname\s*\(\s*__DIR__\s*(?:,\s*\d+\s*)?\)|dirname\s*\(\s*__FILE__\s*\))\s*(?:\.|$)')


def mask_php(src):
    """Blank out comments, string bodies, and inline HTML, keeping offsets.

    We keep each "$" inside a double-quoted string, the sign of a variable
    path. We skip heredoc, which we refuse elsewhere.
    """
    out = list(src)
    n = len(src)

    def blank(a, b, fill=' ', keep=''):
        for k in range(a, min(b, n)):
            if out[k] != '\n' and out[k] not in keep:
                out[k] = fill

    i = 0
    php = False
    while i < n:
        if not php:
            j = src.find('<?', i)
            j = n if j < 0 else j
            blank(i, j)
            opener = re.compile(r'<\?(?:php\b|=)?', re.I).match(src, j)
            i = opener.end() if opener else n
            php = True
            continue
        c = src[i]
        if src.startswith('?>', i):
            php = False
            i += 2
        elif src.startswith('/*', i):
            j = src.find('*/', i + 2)
            j = n if j < 0 else j + 2
            blank(i, j)
            i = j
        elif c == '#' or src.startswith('//', i):
            end = re.compile(r'\n|\?>').search(src, i)
            j = end.start() if end else n
            blank(i, j)
            i = j
        elif c in '\'"':
            j = i + 1
            while j < n and src[j] != c:
                j += 2 if src[j] == '\\' else 1
            blank(i + 1, j, 'x', '$' if c == '"' else '')
            i = j + 1
        else:
            i += 1
    return ''.join(out)


def bad_includes(src):
    """Line numbers of include and require statements we can't trust."""
    code = mask_php(src)
    lines = []
    for m in re.finditer(r'(?<![\w$>:])(?:include|require)(?:_once)?\b', code, re.I):
        if re.search(r'function\s+&?$', code[:m.start()]):
            continue
        depth = 0
        i = m.end()
        while i < len(code):
            c = code[i]
            if c in '([{':
                depth += 1
            elif c in ')]}':
                if not depth:
                    break
                depth -= 1
            elif not depth and (c in ';,' or code.startswith('?>', i)):
                break
            i += 1
        expr = code[m.end():i].strip()
        # Drop parentheses around the whole path.
        while expr.startswith('(') and expr.endswith(')'):
            expr = expr[1:-1].strip()
        # A path with no variable and no call is a fixed one.
        if '$' not in expr and '(' not in expr:
            continue
        # With a ternary or ?? outside parentheses, PHP may read another path.
        top = expr
        while True:
            top, count = re.subn(r'\([^()]*\)|\[[^\[\]]*\]', '', top)
            if not count:
                break
        if OWN_FOLDER.match(expr) and '?' not in top:
            continue
        lines.append(code.count('\n', 0, m.start()) + 1)
    return lines


def check(root):
    """Return {error message: [hit, ...]} for the tree at root."""
    hits = {}
    for base, dirs, files in os.walk(root):
        dirs.sort()
        for name in sorted(files):
            path = os.path.join(base, name)
            rel = os.path.relpath(path, root).replace(os.sep, '/')
            rules = [r for r in RULES if r[2] is None or r[2](rel)]
            for message, pattern, _ in rules:
                if re.search(pattern, rel):
                    hits.setdefault(message, []).append('%s: the file name' % rel)
            if name.lower().endswith(BINARY):
                continue
            with open(path, encoding='utf-8', errors='replace') as fh:
                src = fh.read()
            lines = src.split('\n')
            found = []
            for n, line in enumerate(lines, 1):
                for message, pattern, _ in rules:
                    m = re.search(pattern, line)
                    if m:
                        found.append((message, n, m.start()))
            if name.lower().endswith('.php'):
                found += [(INCLUDE_MESSAGE, n, 0) for n in bad_includes(src)]
            for message, n, at in found:
                text = lines[n - 1][max(0, at - 60):at + 100].strip()
                hits.setdefault(message, []).append('%s:%d: %s' % (rel, n, text))
    return hits


def main(argv):
    if len(argv) != 2 or not os.path.isdir(argv[1]):
        sys.stderr.write('usage: wporg-gates.py <dir>\n')
        return 2
    hits = check(argv[1])
    if not hits:
        print('every wordpress.org gate passed')
        return 0
    for message, found in hits.items():
        sys.stderr.write('gate failed: %s (%d)\n' % (message, len(found)))
        for line in found:
            sys.stderr.write('    %s\n' % line)
    total = sum(len(f) for f in hits.values())
    sys.stderr.write('%d gate%s failed with %d hit%s\n' % (len(hits), '' if len(hits) == 1 else 's', total, '' if total == 1 else 's'))
    return 1


if __name__ == '__main__':
    sys.exit(main(sys.argv))
