#!/usr/bin/env python3
"""Remove the self-hosted-only regions from a staged wordpress.org build.

Usage:
  bin/wporg-strip.py strip <dir>   delete every marked region in place
  bin/wporg-strip.py check <dir>   validate the markers and change nothing

A region runs from a start marker line through its end marker line, both
included. A marker line holds the marker and nothing else, apart from
indentation:

  PHP code        // wporg-strip:start      // wporg-strip:end
  PHP template    <?php // wporg-strip:start ?>   <?php // wporg-strip:end ?>
  CSS and JS      /* wporg-strip:start */   /* wporg-strip:end */
  readme.txt      <!-- wporg-strip:start -->   <!-- wporg-strip:end -->

readme.txt also takes directory-only text, written as one HTML comment so the
self-hosted readme hides it:

  <!-- wporg-only:start
  text for the directory build
  wporg-only:end -->

  bin/wporg-strip.py readme wporg <file>        cut the strip regions, keep the only regions
  bin/wporg-strip.py readme selfhosted <file>   keep the strip regions, cut the only regions
  bin/wporg-strip.py readme check <file>        validate both kinds and change nothing

Both readme variants lose every marker line.

The theme's build reads the same syntax. Nesting, an unbalanced marker, a
marker in a file type that has no marker syntax, and the marker text
anywhere else on a line are errors, each reported with file and line, and
exit 1. bin/ never ships, so this script stays out of both zips.
"""

import os
import sys

WORD = 'wporg-strip'
MARKERS = {
    '.php': {
        'start': ('// wporg-strip:start', '<?php // wporg-strip:start ?>'),
        'end': ('// wporg-strip:end', '<?php // wporg-strip:end ?>'),
    },
    '.js': {
        'start': ('/* wporg-strip:start */',),
        'end': ('/* wporg-strip:end */',),
    },
    '.css': {
        'start': ('/* wporg-strip:start */',),
        'end': ('/* wporg-strip:end */',),
    },
    '.txt': {
        'start': ('<!-- wporg-strip:start -->',),
        'end': ('<!-- wporg-strip:end -->',),
    },
}
README_MARKERS = {
    '<!-- wporg-strip:start -->': ('strip', 'start'),
    '<!-- wporg-strip:end -->': ('strip', 'end'),
    '<!-- wporg-only:start': ('only', 'start'),
    'wporg-only:end -->': ('only', 'end'),
}
SKIP_DIRS = {'.git', 'node_modules', 'vendor'}


def scan(path, rel, text, errors):
    """Return (kept text, regions removed) for one file, appending errors."""
    ext = os.path.splitext(path)[1].lower()
    lines = text.splitlines(True)
    syntax = MARKERS.get(ext)
    out = []
    regions = 0
    open_at = 0
    for n, line in enumerate(lines, 1):
        body = line.strip()
        if WORD not in line:
            if not open_at:
                out.append(line)
            continue
        if syntax is None:
            errors.append('%s:%d: marker text in a file type with no marker syntax' % (rel, n))
            continue
        if body in syntax['start']:
            if open_at:
                errors.append('%s:%d: nested start marker (the region opened on line %d is still open)' % (rel, n, open_at))
                continue
            open_at = n
            continue
        if body in syntax['end']:
            if not open_at:
                errors.append('%s:%d: end marker with no start marker' % (rel, n))
                continue
            open_at = 0
            regions += 1
            continue
        errors.append('%s:%d: marker text on a line that is not exactly a marker' % (rel, n))
    if open_at:
        errors.append('%s:%d: start marker with no end marker' % (rel, open_at))
    return ''.join(out), regions


def readme(variant, path):
    """Write one variant of a readme, or validate its markers. Return an exit code."""
    with open(path, encoding='utf-8', newline='') as fh:
        lines = fh.read().splitlines(True)
    keep_in = {'wporg': 'only', 'selfhosted': 'strip'}.get(variant)
    out, errors, counts = [], [], {'strip': 0, 'only': 0}
    region, open_at = None, 0
    for n, line in enumerate(lines, 1):
        marker = README_MARKERS.get(line.strip())
        if marker is None:
            if 'wporg-strip' in line or 'wporg-only' in line:
                errors.append('%s:%d: marker text on a line that is not exactly a marker' % (path, n))
            if region is None or region == keep_in:
                out.append(line)
            continue
        kind, edge = marker
        if edge == 'start':
            if region:
                errors.append('%s:%d: nested start marker (the region opened on line %d is still open)' % (path, n, open_at))
                continue
            region, open_at = kind, n
            continue
        if region != kind:
            errors.append('%s:%d: wporg-%s end marker with no matching start marker' % (path, n, kind))
            continue
        counts[kind] += 1
        region = None
    if region:
        errors.append('%s:%d: start marker with no end marker' % (path, open_at))
    if errors:
        for line in errors:
            sys.stderr.write(line + '\n')
        return 1
    if variant != 'check':
        with open(path, 'w', encoding='utf-8', newline='') as fh:
            fh.write(''.join(out))
    print('readme: %d self-hosted region%s and %d directory region%s' % (counts['strip'], '' if counts['strip'] == 1 else 's', counts['only'], '' if counts['only'] == 1 else 's'))
    return 0


def main(argv):
    if len(argv) == 4 and argv[1] == 'readme' and argv[2] in ('wporg', 'selfhosted', 'check') and os.path.isfile(argv[3]):
        return readme(argv[2], argv[3])
    if len(argv) != 3 or argv[1] not in ('strip', 'check') or not os.path.isdir(argv[2]):
        sys.stderr.write('usage: wporg-strip.py strip|check <dir>\n       wporg-strip.py readme wporg|selfhosted|check <file>\n')
        return 2
    mode, root = argv[1], argv[2]
    errors = []
    changes = []
    for base, dirs, files in os.walk(root):
        dirs[:] = sorted(d for d in dirs if d not in SKIP_DIRS)
        for name in sorted(files):
            path = os.path.join(base, name)
            rel = os.path.relpath(path, root)
            try:
                with open(path, 'rb') as fh:
                    raw = fh.read()
            except OSError as exc:
                errors.append('%s: unreadable (%s)' % (rel, exc))
                continue
            if WORD.encode() not in raw:
                continue
            try:
                text = raw.decode('utf-8')
            except UnicodeDecodeError:
                errors.append('%s: marker text in a file that is not UTF-8 text' % rel)
                continue
            kept, regions = scan(path, rel, text, errors)
            if regions:
                changes.append((path, rel, kept, regions))
    if errors:
        for line in errors:
            sys.stderr.write(line + '\n')
        return 1
    total = 0
    for path, rel, kept, regions in changes:
        total += regions
        print('%s: %d region%s' % (rel, regions, '' if regions == 1 else 's'))
        if mode == 'strip':
            with open(path, 'w', encoding='utf-8', newline='') as fh:
                fh.write(kept)
    print('%d region%s in %d file%s' % (total, '' if total == 1 else 's', len(changes), '' if len(changes) == 1 else 's'))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
