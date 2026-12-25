#!/usr/bin/env bash
#
# Build a publishable Perdita Core plugin zip and its update manifest.
#
# Adapted from the theme's bin/build-release.sh, and it exists for the same
# reason: a build cut from somebody's working tree once shipped code that was
# not committed until six days later, and a security fix sat on main for a day
# while users kept downloading the vulnerable build. This script packages
# `git archive HEAD`, so the artifact can only ever contain committed code,
# and it refuses to run on a dirty tree.
#
# Usage:
#   bin/build-release.sh [output-dir]            (default: ./dist)
#   bin/build-release.sh --wporg [output-dir]
#
# --wporg strips inc/class-perdita-core-updater.php from the staged tree, for
# the wordpress.org build, and deletes every region between wporg-strip
# markers (bin/wporg-strip.py has the syntax, the same as the theme's): a plugin in the directory takes its updates from
# the directory, and a second updater bolted on top of that is both redundant
# and a guidelines violation. That build gets its own filename and no
# manifest, so it can never be mistaken for the self-hosted artifact or
# checked against its checksum. That zip has one version, with no pre-release
# label: the plugin header, PERDITA_CORE_VERSION, and the Stable tag all say
# plain X.Y.Z, and the file is <output-dir>/wporg/perdita-core-X.Y.Z.zip. The
# plugin uploader rejects any Version with characters other than digits and
# periods, and the directory reviewer asked for the same number everywhere.
# The readme.txt changelog keeps the current entry only, under that version,
# as the theme's does. We then run bin/wporg-gates.py on the whole tree.
#
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_root"

# Parsed without arrays on purpose: macOS still ships bash 3.2, where
# "${args[0]:-default}" on an empty array is an unbound-variable error under
# `set -u`.
wporg=0
out_dir=""
for arg in "$@"; do
	case "$arg" in
		--wporg) wporg=1 ;;
		-*) printf '\033[31merror:\033[0m unknown flag %s\n' "$arg" >&2; exit 1 ;;
		*) out_dir="$arg" ;;
	esac
done
[ -n "$out_dir" ] || out_dir="$repo_root/dist"

slug="perdita-core"
update_host="perdita.app"

# Paths that are development-only and must not reach a user's site.
EXCLUDE_TOP=(
	.gitignore
	.infra-leak-allow
	CLAUDE.md
	README.md
)
EXCLUDE_DIRS=(bin tests dist wporg-assets)

# Words a reviewer of the directory build should never read in a shipped
# file: a person's name beside internal item numbers, client sites, and the
# private release infrastructure. --wporg fails on any of them in the stripped
# tree (PERDITA_ALLOW_INTERNAL_NOTES=1 turns that into a warning). "Eric" is
# allowed only on the plugin header's Author line, in readme.txt's header and
# Copyright lines, and in LICENSE.
INTERNAL_NOTES=(
	'Eric'
	'mycancertesting'
	'hsatracker'
	'nonprofitmanager'
	'perdita.ericrosenberg.com'
	'license server'
	'license-server'
	'MASTER-HANDOFF'
	'handoff'
)

die() { printf '\033[31merror:\033[0m %s\n' "$1" >&2; exit 1; }
ok()  { printf '\033[32m  ok\033[0m %s\n' "$1"; }

# --- sign the release ----------------------------------------------------------
# Every self-hosted updater (theme, Core, Pro) refuses a package unless the
# manifest carries an Ed25519 signature over
#   perdita-release-v1 \n <slug> \n <version> \n <sha256 of the zip>
# from the key whose public half is SIGNING_KEY in the shipped updater. The
# manifest and the zip sit on the same server, so this is what stops a
# compromised update server from pushing code to every site. The secret key
# never leaves this machine (backup: Seafile "App Signing Keys/perdita").
# The signature is checked against the packaged updater's SIGNING_KEY before
# anything is written, so a build can never carry a manifest its own code
# would refuse. The key value is never printed.
sign_release() { # slug version checksum updater-file
	signing_key="${PERDITA_SIGNING_KEY_FILE:-$HOME/.perdita-secrets/release-signing.key}"
	[ -r "$signing_key" ] || die "no release signing key at $signing_key (set PERDITA_SIGNING_KEY_FILE). Every updater since 0.19.1-alpha refuses unsigned releases."
	command -v php >/dev/null 2>&1 || die "php is needed to sign the release"
	pubkey="$(sed -n "s/.*const SIGNING_KEY = '\([^']*\)'.*/\1/p" "$4" | head -1)"
	[ -n "$pubkey" ] || die "could not read SIGNING_KEY from $4"
	php -r '
		$sk = base64_decode( trim( (string) file_get_contents( $argv[1] ) ), true );
		if ( false === $sk || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $sk ) ) { fwrite( STDERR, "signing key file is not a base64 Ed25519 secret key\n" ); exit( 1 ); }
		$msg = "perdita-release-v1\n" . $argv[2] . "\n" . $argv[3] . "\n" . $argv[4];
		$sig = sodium_crypto_sign_detached( $msg, $sk );
		sodium_memzero( $sk );
		$pk = base64_decode( $argv[5], true );
		if ( false === $pk || ! sodium_crypto_sign_verify_detached( $sig, $msg, $pk ) ) { fwrite( STDERR, "signature does not verify against the packaged SIGNING_KEY\n" ); exit( 1 ); }
		echo base64_encode( $sig );
	' "$signing_key" "$1" "$2" "$3" "$pubkey" || die "release signing failed"
}

# Clear any previous artifacts BEFORE the gates run. Publishing is a separate
# step, so a failed build that left last run's zip and manifest sitting in
# dist/ under the same version name is a loaded gun: both files are internally
# consistent and the checksum matches, so nothing downstream can tell that the
# artifact does not correspond to the code.
# Each build only clears its own artifacts, so making a wordpress.org zip never
# deletes the self-hosted zip and manifest that still describe a live release.
mkdir -p "$out_dir"
# Absolute, since zip runs from inside the staging folder.
out_dir="$(cd "$out_dir" && pwd)"
# We give the directory zip its own folder: for a release with no label, we'd
# name both builds' zips the same.
if [ "$wporg" = "1" ]; then
	mkdir -p "$out_dir/wporg"
	rm -f "$out_dir"/wporg/${slug}-*.zip "$out_dir"/${slug}-*-wporg.zip
else
	find "$out_dir" -maxdepth 1 -name "${slug}-*.zip" ! -name '*-wporg.zip' -delete 2>/dev/null || true
	rm -f "$out_dir"/${slug}.json
fi

# --- 1. refuse to build anything that is not committed -----------------------
git rev-parse --verify HEAD >/dev/null 2>&1 \
	|| die "no commits yet. The zip is built from HEAD, so there is nothing to package."
git diff --quiet HEAD -- 2>/dev/null \
	|| die "working tree is dirty. Commit first -- the zip is built from HEAD, so uncommitted changes would silently NOT ship."
ok "working tree clean"

# --- 2. version must agree in both places it is declared ---------------------
version="$(git show HEAD:${slug}.php | sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' | head -1 | tr -d '\r' | sed 's/[[:space:]]*$//')"
[ -n "$version" ] || die "could not read the Version header from ${slug}.php"
const_version="$(git show HEAD:${slug}.php | sed -n "s/.*PERDITA_CORE_VERSION'[[:space:]]*,[[:space:]]*'\([^']*\)'.*/\1/p" | head -1)"
[ "$version" = "$const_version" ] \
	|| die "version drift: the plugin header says '$version' but PERDITA_CORE_VERSION says '$const_version'"
ok "version $version (plugin header and PERDITA_CORE_VERSION agree)"

declared="$version"
if [ "$wporg" = "1" ]; then
	declared="${version%%-*}"
	printf '%s' "$declared" | grep -Eq '^[0-9]+\.[0-9]+(\.[0-9]+)?$' \
		|| die "cannot turn '$version' into the digits-and-periods Version the plugin directory accepts (got '$declared')"
	ok "wporg build declares Version $declared"
fi

# --- 2c. lock step with the sibling checkouts --------------------------------
# The theme, Perdita Core, and Perdita Pro ship as one release under one
# version number, and each warns in wp-admin when the installed versions
# differ. A build of one piece at a version the others do not share is a
# release that warns on every site it reaches. bin/bump-version.sh (theme
# repo) moves all of them at once; this refuses to package anything else.
for sibling in perdita perdita-core perdita-pro; do
	sibling_dir="$(cd "$repo_root/../$sibling" 2>/dev/null && pwd || true)"
	if [ -z "$sibling_dir" ] || [ "$sibling_dir" = "$repo_root" ] || [ ! -e "$sibling_dir/.git" ]; then
		continue
	fi
	if [ "$sibling" = perdita ]; then
		sibling_version="$(git -C "$sibling_dir" show HEAD:style.css 2>/dev/null | sed -n 's/^[[:space:]]*Version:[[:space:]]*//p' | head -1 | tr -d '\r')"
	else
		sibling_version="$(git -C "$sibling_dir" show "HEAD:$sibling.php" 2>/dev/null | sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' | head -1 | tr -d '\r' | sed 's/[[:space:]]*$//')"
	fi
	[ "$sibling_version" = "$version" ] \
		|| die "lock step: $sibling is at '$sibling_version' (committed) but this build is '$version'. Run bin/bump-version.sh $version and commit every repo."
	ok "lock step: $sibling is also $version"
done

# --- 2b. a version number may name exactly one artifact ----------------------
# Perdita_Core_Updater offers an update only on version_compare(manifest,
# installed, '>'), so re-publishing the same version with different bytes
# silently reaches nobody who already has it. Refuse to build that. Skipped
# for --wporg, which publishes nothing to the update server.
if [ "$wporg" != "1" ] && command -v curl >/dev/null 2>&1; then
	live="$(curl -fsS --max-time 20 "https://${update_host}/updates/${slug}.json" 2>/dev/null || true)"
	if [ -n "$live" ]; then
		live_version="$(printf '%s' "$live" | sed -n 's/.*"version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p')"
		if [ "$live_version" = "$version" ]; then
			PUBLISHED_CHECK="$version"
			ok "live manifest already advertises $version -- will verify bytes match before finishing"
		fi
	else
		printf '\033[33m  warn\033[0m could not reach perdita.app, so the already-published check did not run\n'
		if [ "${PERDITA_ALLOW_UNVERIFIED_VERSION:-}" != "1" ]; then
			die "no update host answered. Fix the network, or set PERDITA_ALLOW_UNVERIFIED_VERSION=1 to build anyway"
		fi
	fi
fi

# --- 2c. no mutable artifact filenames on the update server ------------------
# This script only ever emits ${slug}-<version>.zip. The theme once had a
# hand-cut perdita-latest.zip published alongside the versioned zips, left
# holding an aborted build after its replacement shipped, so one version
# string named three different artifacts and stopped being usable to tell a
# patched deployment from an unpatched one. /updates is served with a
# ten-year max-age, so whatever a mutable name holds at the next edge purge is
# pinned for a decade.
#
# Warn rather than die: this is a condition on the server, not in the build, so
# it must not stand between an urgent security fix and a release.
if [ "$wporg" != "1" ] && command -v curl >/dev/null 2>&1; then
	stray="$(curl -fsS -o /dev/null -w '%{http_code}' --max-time 20 \
		"https://${update_host}/updates/${slug}-latest.zip" 2>/dev/null || true)"
	if [ "$stray" = "200" ]; then
		printf '\033[33m  warn\033[0m %s-latest.zip is publicly reachable (HTTP 200).\n' "$slug"
		printf '        Nothing generates it -- it must not be published. If it was just\n'
		printf '        removed at origin, this is the CDN edge still serving it and the\n'
		printf '        URL needs a purge. Publish only versioned zips.\n'
	else
		ok "${slug}-latest.zip is not publicly reachable (HTTP ${stray:-none})"
	fi
fi

# --- 3. stage a tree straight out of the commit ------------------------------
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/$slug"
git archive HEAD | tar -x -C "$work/$slug"
for p in "${EXCLUDE_TOP[@]}";  do rm -f  "$work/$slug/$p"; done
for d in "${EXCLUDE_DIRS[@]}"; do rm -rf "$work/$slug/$d"; done

# readme.txt holds both builds' text. Each build keeps its own passages and
# loses every marker line (bin/wporg-strip.py has the syntax).
command -v python3 >/dev/null 2>&1 || die "python3 is needed to write this build's readme.txt"
readme_variant=selfhosted
[ "$wporg" = "1" ] && readme_variant=wporg
readme_log="$(python3 "$repo_root/bin/wporg-strip.py" readme "$readme_variant" "$work/$slug/readme.txt" 2>&1)" \
	|| { printf '%s\n' "$readme_log" >&2; die "the readme.txt markers are broken (file and line above)"; }
! grep -q 'wporg-' "$work/$slug/readme.txt" || die "readme.txt still holds marker text"
ok "$readme_log, $readme_variant variant written"

if [ "$wporg" = "1" ]; then
	rm -f "$work/$slug/inc/class-perdita-core-updater.php"
	[ ! -f "$work/$slug/inc/class-perdita-core-updater.php" ] || die "--wporg: the self-hosted updater is still in the staged tree"
	ok "--wporg: self-hosted updater removed from the staged tree"
	# We keep the call between strip markers, and we fail the build in
	# bin/wporg-gates.py on the file or any reference to the class.
	rm -f "$work/$slug/inc/class-perdita-core-legacy.php"
	rm -f "$work/$slug/inc/class-perdita-crypto-upgrade.php"
	ok "--wporg: self-hosted clean-up class removed from the staged tree"
	# Self-hosted-only regions. An unbalanced or nested marker stops the
	# build with its file and line, and a clean run lists each file it cut.
	command -v python3 >/dev/null 2>&1 || die "--wporg: python3 is needed for the strip-marker step"
	strip_log="$(python3 "$repo_root/bin/wporg-strip.py" strip "$work/$slug" 2>&1)" \
		|| { printf '%s\n' "$strip_log" >&2; die "--wporg: the strip markers are broken (file and line above)"; }
	printf '%s\n' "$strip_log" | sed 's/^/        /'
	! grep -rIl 'wporg-strip' "$work/$slug" >/dev/null 2>&1 || die "--wporg: marker text is still in the stripped tree: $(grep -rIl 'wporg-strip' "$work/$slug" | sed "s|^$work/||" | tr '\n' ' ')"
	ok "--wporg: self-hosted-only regions removed, no marker text left"
	# The self-hosted header names its own update channel in Update URI, so
	# wordpress.org never offers the directory build to a self-hosted site.
	# The directory rejects the header, so the wporg build drops it.
	perl -ni -e 'print unless /^\s*\*\s*Update URI:/' "$work/$slug/$slug.php"
	! grep -q 'Update URI' "$work/$slug/$slug.php" || die "--wporg: $slug.php still has an Update URI header"
	ok "--wporg: Update URI header removed"
	perl -pi -e "s/^(\s*\*\s*Version:\s*)\S+/\${1}$declared/" "$work/$slug/$slug.php"
	perl -pi -e "s/^(Stable tag:\s*)\S+/\${1}$declared/" "$work/$slug/readme.txt"
	perl -pi -e "s/(define\(\s*'PERDITA_CORE_VERSION',\s*')[^']*(')/\${1}$declared\${2}/" "$work/$slug/$slug.php"
	# A release whose readme.txt lines only fit the self-hosted build (the
	# updater, Pro, lock step) can commit the directory's own lines as
	# bin/wporg-changelog/<version>.txt. bin/ never ships, so the self-hosted
	# zip stays byte-identical. Read from HEAD, like the rest of the build.
	wporg_notes=""
	if git -C "$repo_root" cat-file -e "HEAD:bin/wporg-changelog/$version.txt" 2>/dev/null; then
		wporg_notes="$work/wporg-changelog.txt"
		git -C "$repo_root" show "HEAD:bin/wporg-changelog/$version.txt" >"$wporg_notes"
		ok "--wporg: changelog lines from bin/wporg-changelog/$version.txt"
	fi
	README_FILE="$work/$slug/readme.txt" RELEASE_VERSION="$version" DECLARED_VERSION="$declared" WPORG_NOTES_FILE="$wporg_notes" python3 - <<'PY' || die "--wporg: could not trim the readme.txt changelog"
import os, re, sys
path = os.environ['README_FILE']
text = open(path, encoding='utf-8').read()
m = re.search(r'(== Changelog ==\n\n)= ' + re.escape(os.environ['RELEASE_VERSION']) + r' =\n(.*?)(?=\n= |\n== |\Z)', text, re.S)
if not m:
    sys.exit('no changelog entry for ' + os.environ['RELEASE_VERSION'])
end = text.find('\n== ', m.end())
end = len(text) if end < 0 else end + 1
notes = m.group(2)
if os.environ.get('WPORG_NOTES_FILE'):
    notes = open(os.environ['WPORG_NOTES_FILE'], encoding='utf-8').read()
    if not notes.strip():
        sys.exit('bin/wporg-changelog file is empty')
text = text[:m.start()] + m.group(1) + '= ' + os.environ['DECLARED_VERSION'] + ' =\n' + notes.strip('\n') + '\n\n' + text[end:]
open(path, 'w', encoding='utf-8').write(text)
PY
	header_version="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "$work/$slug/$slug.php" | head -1 | tr -d '\r' | sed 's/[[:space:]]*$//')"
	[ "$header_version" = "$declared" ] || die "--wporg: $slug.php declares '$header_version', expected '$declared'"
	grep -q "define( 'PERDITA_CORE_VERSION', '$declared' );" "$work/$slug/$slug.php" || die "--wporg: expected '$declared' in PERDITA_CORE_VERSION, as in the plugin header"
	ok "--wporg: Version, Stable tag, and PERDITA_CORE_VERSION all $declared, changelog trimmed to this release"
	# Every gate on the whole tree, all failures in one run.
	python3 "$repo_root/bin/wporg-gates.py" "$work/$slug" || die "--wporg: fix the gate failures above"
	ok "--wporg: bin/wporg-gates.py passed"
	# The directory readme: no word of the self-hosted update check, a named
	# service for every outside request, the theme's download page, and a
	# size under the directory's 10,000 byte guidance.
	! grep -qE 'perdita\.app/updates|update check|Update URI' "$work/$slug/readme.txt" || die "--wporg: readme.txt still describes the self-hosted update check"
	grep -q '^== External services ==$' "$work/$slug/readme.txt" || die "--wporg: readme.txt has no External services section"
	grep -q 'https://perdita.app/download' "$work/$slug/readme.txt" || die "--wporg: readme.txt doesn't say where to get the Perdita theme"
	readme_bytes="$(wc -c < "$work/$slug/readme.txt" | tr -d ' ')"
	[ "$readme_bytes" -le 10000 ] || die "--wporg: readme.txt is $readme_bytes bytes, and the directory asks for 10,000 or fewer (shorten bin/wporg-changelog/$version.txt or the readme)"
	ok "--wporg: readme has no update check, names its services, and is $readme_bytes bytes"
	# The directory serves this plugin's updates. Nothing in the zip may name
	# the self-hosted updater, an Update URI, or hook WordPress's update data.
	hits="$(grep -rnE 'Perdita_Core_Updater|Update URI|add_filter\([[:space:]]*.(pre_set_site_transient_update_plugins|site_transient_update_plugins|pre_site_transient_update_plugins|auto_update_plugin|upgrader_pre_download|plugins_api).' "$work/$slug" --include='*.php' --include='*.js' --include='*.txt' || true)"
	[ -z "$hits" ] || { printf '%s\n' "$hits" | sed "s|^$work/|    |" >&2; die "--wporg: the stripped tree still names the updater or hooks update data"; }
	ok "--wporg: no Perdita_Core_Updater, no Update URI, and no update filter"
	# Only the owner changes which plugins are active (wordpress.org's
	# "Changing Active Plugins"). No call may (de)activate a plugin or write
	# the active list. The plugin has no self-deactivation, so no exception.
	hits="$(grep -rnE "\\b(deactivate_plugins|activate_plugins?)[[:space:]]*\\(|update_(site_|network_)?option\\([[:space:]]*'active_(sitewide_)?plugins'" "$work/$slug" --include='*.php' || true)"
	[ -z "$hits" ] || { printf '%s\n' "$hits" | sed "s|^$work/|    |" >&2; die "--wporg: the stripped tree changes another plugin's activation"; }
	ok "--wporg: no call changes a plugin's activation status"
	# One behavior: the zip holds no build check, no word of another build,
	# no consent model that measures first, and no session token (2026-12-20
	# review). bin/wporg-gates.py covers keys, salts, and cookie names.
	hits="$(grep -rnE "directory_build|self_hosted|[Ss]elf-hosted (build|copy|source)|directory build|opt_out|OPT_OUT|session_tokens|wp_get_session_token|set_logged_in_cookie|wp_hash\\(|<\\?php exit" "$work/$slug" --include='*.php' --include='*.js' || true)"
	[ -z "$hits" ] || { printf '%s\n' "$hits" | sed "s|^$work/|    |" >&2; die "--wporg: the stripped tree still holds a build check, an opt-out model, or an authentication hash"; }
	ok "--wporg: no build check, opt-out model, session token, or authentication hash"
	# The same for a comment that hints at a cut-down copy, with line breaks
	# and comment stars folded, since a phrase can sit across two lines. And
	# no variable a stripped region leaves behind, set and never filled.
	hits="$(python3 - "$work/$slug" <<'PY'
import os, re, sys
root = sys.argv[1]
phrase = re.compile(r"(?i)\b(?:directory|this|another|other|wordpress\.org|wporg|free|full|self[- ]hosted) build\b|\boutside the directory\b|\bupdate manifest\b|\bself[- ]hosted (?:copy|source|updates?|version)\b|\b(?:those|these|that|this) (?:are|is) (?:in )?pro\b|\bpro-only\b|\bonly (?:in|with) (?:perdita )?pro\b|\bstripped (?:from|out of) (?:the|this) (?:zip|build|copy)\b|\$(?:absent_pro|pro_state|pro_labels)\b|\$locked\s*= array\(|\$pro = ''")
for base, _, names in os.walk(root):
    for name in names:
        if not name.endswith(('.php', '.js', '.css', '.txt')):
            continue
        path = os.path.join(base, name)
        text = open(path, encoding='utf-8', errors='replace').read()
        flat = re.sub(r'[ \t]*\r?\n[ \t]*(?:\*(?!/)|//|#)?[ \t]*', ' ', text)
        for m in phrase.finditer(flat):
            print(os.path.relpath(path, root) + ': ...' + flat[max(0, m.start() - 50):m.end() + 50] + '...')
PY
)" || die "--wporg: the folded comment check didn't run"
	[ -z "$hits" ] || { printf '%s\n' "$hits" | sed 's/^/    /' >&2; die "--wporg: a comment or a leftover variable hints at a cut-down build"; }
	ok "--wporg: no hint of another build, line breaks folded"
	# Every JS file still parses once its regions are gone.
	if command -v node >/dev/null 2>&1; then
		n=0
		while IFS= read -r f; do
			node --check "$f" >/dev/null 2>&1 || die "--wporg: node --check fails on ${f#$work/}"
			n=$((n + 1))
		done < <(find "$work/$slug" -name '*.js')
		ok "--wporg: node --check clean across $n files"
	else
		printf '\033[33m  warn\033[0m no node on PATH -- skipped the JS syntax check\n'
	fi
	# Internal names a reviewer should not read (INTERNAL_NOTES above).
	notes=""
	for word in "${INTERNAL_NOTES[@]}"; do
		found="$(grep -rnIF -- "$word" "$work/$slug" || true)"
		[ -n "$found" ] || continue
		if [ "$word" = Eric ]; then
			found="$(printf '%s\n' "$found" | grep -vE "^$work/$slug/LICENSE:|^$work/$slug/$slug\.php:[0-9]+:[[:space:]]*\\*[[:space:]]*Author:|^$work/$slug/readme\.txt:[0-9]+:(Contributors:|Copyright)" || true)"
			# readme.txt's header runs until its first blank line.
			hdr_end="$(grep -n '^[[:space:]]*$' "$work/$slug/readme.txt" | head -1 | cut -d: -f1)"
			found="$(printf '%s\n' "$found" | awk -F: -v r="$work/$slug/readme.txt" -v h="${hdr_end:-0}" '!($1 == r && $2 + 0 < h)' || true)"
		fi
		[ -n "$found" ] && notes="$notes$(printf '%s\n' "$found" | sed "s|^$work/|    [$word] |")"$'\n'
	done
	if [ -n "$notes" ]; then
		printf '%s' "$notes" >&2
		if [ "${PERDITA_ALLOW_INTERNAL_NOTES:-}" = "1" ]; then
			printf '\033[33m  warn\033[0m --wporg: %s internal-name hits above (PERDITA_ALLOW_INTERNAL_NOTES=1)\n' "$(printf '%s' "$notes" | grep -c .)"
		else
			die "--wporg: internal names in the stripped tree (above). Set PERDITA_ALLOW_INTERNAL_NOTES=1 to build anyway."
		fi
	else
		ok "--wporg: no internal names in the stripped tree"
	fi
fi

# git archive stamps every file with the commit date, but the directories --
# the top-level plugin folder that mkdir just made, and anything tar recreated
# -- get the current time, and zip records directory entries too. That is a
# two-byte difference in the DOS seconds field, invisible to `unzip -lv`
# because its listing is only minute-granular, and it is enough to change the
# sha256 on every build.
#
# Pin to a FIXED epoch, not to the commit time. Pinning to the commit time
# makes the checksum depend on which commit you happen to be standing on, so a
# later commit that does not touch a single packaged file (a README edit, say,
# which is excluded from the zip) still changes the artifact. With a fixed
# epoch the zip is a pure function of the packaged tree, which is the property
# that actually lets someone verify a published checksum against source.
SOURCE_DATE_EPOCH="${SOURCE_DATE_EPOCH:-315532800}" # 1980-01-01, the zip format's floor
# BSD touch (macOS) has no -d "@epoch"; -t is understood by both BSD and GNU.
stamp="$(date -u -r "$SOURCE_DATE_EPOCH" +%Y%m%d%H%M.%S 2>/dev/null || date -u -d "@$SOURCE_DATE_EPOCH" +%Y%m%d%H%M.%S)"
find "$work" -exec touch -t "$stamp" {} +
ok "staged $(find "$work/$slug" -type f | wc -l | tr -d ' ') files from $(git rev-parse --short HEAD)"

# --- 4. release gates on the staged tree, not on the repo --------------------
# Anything here is a thing that has actually shipped broken before.

# 4a. every secret-wiping call must be capability-guarded. sodium_compat makes
#     function_exists() true without the extension, so the guard has to be
#     extension_loaded(), and this checks the file we are about to hand to
#     users rather than the one in the repo.
while IFS= read -r f; do
	awk -v file="$f" '
		/extension_loaded\([[:space:]]*.sodium./ { guard = NR }
		/sodium_memzero\(/ {
			if (guard == 0 || NR - guard > 4) {
				printf "%s:%d: unguarded sodium_memzero()\n", file, NR
				bad = 1
			}
		}
		END { exit bad }
	' "$f" || die "release gate failed: unguarded sodium_memzero() in the packaged tree"
done < <(grep -rl 'sodium_memzero' "$work/$slug" --include='*.php' || true)
ok "no unguarded sodium_memzero() in packaged tree"

# 4b. no debugging output in a shipped build. var_dump()/print_r()/var_export()
#     print straight into a live page, and error_log() fills a customer's disk
#     with lines only we can read. Every one of these belongs in a local
#     session, never in an artifact.
#     One exception: the firewall writes PHP files, and var_export() is how we
#     write a PHP literal. A line may call var_export() only with the phpcs
#     justification below on the same line, and nothing else is exempt.
debug_hits() {
	grep -rn --include='*.php' -E '\b(var_dump|var_export|print_r)[[:space:]]*\(|\berror_log[[:space:]]*\(' "$work/$slug" \
		| grep -vE 'phpcs:ignore WordPress\.PHP\.DevelopmentFunctions\.error_log_var_export -- (a PHP string literal|writes)' \
		|| true
}
grep -rn --include='*.php' -E '\b(var_dump|print_r)[[:space:]]*\(|\berror_log[[:space:]]*\(' "$work/$slug" >/dev/null 2>&1 && exempt_ok=0 || exempt_ok=1
if [ -n "$(debug_hits)" ] || [ "$exempt_ok" = 0 ]; then
	grep -rn --include='*.php' -E '\b(var_dump|var_export|print_r)[[:space:]]*\(|\berror_log[[:space:]]*\(' "$work/$slug" \
		| grep -vE 'error_log_var_export -- (a PHP string literal|writes)' | sed 's|^'"$work"'/|    |'
	die "release gate failed: debugging output in the packaged tree"
fi
if grep -rn --include='*.js' -E '\bconsole\.(log|debug)[[:space:]]*\(' "$work/$slug" >/dev/null 2>&1; then
	grep -rn --include='*.js' -E '\bconsole\.(log|debug)[[:space:]]*\(' "$work/$slug" | sed 's|^'"$work"'/|    |'
	die "release gate failed: console.log() in the packaged tree"
fi
ok "no debugging output in packaged tree"

# 4c. stale version strings in user-facing docs sent a reviewer to the wrong
#     zip once. Warn loudly rather than block the build.
if grep -rn --include='*.md' --include='*.pot' -E '[0-9]+\.[0-9]+\.[0-9]+(-[a-z]+)?' "$work/$slug" \
	| grep -v "$version" >/dev/null 2>&1; then
	printf '\033[33m  warn\033[0m version strings not matching %s in packaged docs:\n' "$version"
	grep -rn --include='*.md' --include='*.pot' -E '[0-9]+\.[0-9]+\.[0-9]+(-[a-z]+)?' "$work/$slug" \
		| grep -v "$version" | sed 's|^'"$work"'/|    |'
fi
# readme.txt lists older versions in its Changelog on purpose; only the Stable
# tag has to agree with the plugin header, and wordpress.org rejects a mismatch.
stable="$(sed -n 's/^Stable tag:[[:space:]]*//p' "$work/$slug/readme.txt" | head -1 | tr -d '\r')"
[ "$stable" = "$declared" ] || die "readme.txt Stable tag is '$stable' but the plugin header Version is '$declared'"
ok "readme.txt Stable tag matches"

# 4d. syntax-check everything we are about to ship, if a PHP is available.
if command -v php >/dev/null 2>&1; then
	n=0
	while IFS= read -r f; do
		php -l "$f" >/dev/null || die "PHP syntax error in $f"
		n=$((n + 1))
	done < <(find "$work/$slug" -name '*.php')
	ok "php -l clean across $n files"
else
	printf '\033[33m  warn\033[0m no php on PATH -- skipped syntax check\n'
fi

# 4e. a plugin WordPress will refuse to install, or wordpress.org will refuse
#     to list, is not a release.
for required in "${slug}.php" readme.txt uninstall.php; do
	[ -f "$work/$slug/$required" ] || die "packaged tree is missing $required"
done
grep -q '^[[:space:]]*\*[[:space:]]*Plugin Name:' "$work/$slug/${slug}.php" \
	|| die "packaged ${slug}.php has no Plugin Name header"
ok "required plugin files present"

# --- 5. emit the zip and, for the self-hosted build, its manifest ------------
if [ "$wporg" = "1" ]; then
	zip_name="wporg/${slug}-${declared}.zip"
else
	zip_name="${slug}-${version}.zip"
fi
# -X drops the "extended timestamp" extra field, which carries each file's
# atime/ctime. Those change on every extraction, so without -X the zip has a
# different sha256 on every build even when the contents are byte-identical.
( cd "$work" && zip -qrX "$out_dir/$zip_name" "$slug" -x '.*' )
checksum="$( (sha256sum "$out_dir/$zip_name" 2>/dev/null || shasum -a 256 "$out_dir/$zip_name") | cut -d' ' -f1)"

if [ "$wporg" = "1" ]; then
	printf '\n\033[32mbuilt\033[0m %s\n  sha256 %s\n' "$out_dir/$zip_name" "$checksum"
	printf '\nThis is the wordpress.org build: no updater, and no manifest on purpose.\n'
	printf 'Do not publish it to /updates -- the self-hosted updater would install it\nand leave those sites with no update path at all.\n'
	exit 0
fi

# Same version already live? Then the bytes must be identical, or this build is
# an invisible release: the updater will not offer it to anyone who has it.
if [ -n "${PUBLISHED_CHECK:-}" ]; then
	live_checksum="$(printf '%s' "$live" | sed -n 's/.*"checksum"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p')"
	if [ "$live_checksum" != "$checksum" ]; then
		rm -f "$out_dir/$zip_name"
		die "$version is already published with a different checksum.
    published: $live_checksum
    this build: $checksum
  Re-publishing one version with different bytes reaches nobody who already has
  it (version_compare requires strictly greater). Bump the version instead."
	fi
	ok "$version already published and byte-identical -- nothing to do"
fi

# Read the compatibility headers from the packaged readme.txt so the manifest
# can never drift from what the plugin itself declares.
hdr() { sed -n "s/^$1:[[:space:]]*//p" "$work/$slug/readme.txt" | head -1 | tr -d '\r'; }
requires="$(hdr 'Requires at least')"; requires_php="$(hdr 'Requires PHP')"; tested="$(hdr 'Tested up to')"
[ -n "$requires" ] && [ -n "$requires_php" ] && [ -n "$tested" ] \
	|| die "readme.txt is missing a Requires at least / Requires PHP / Tested up to header"

signature="$(sign_release perdita-core "$version" "$checksum" "$work/$slug/inc/class-perdita-core-updater.php")"
ok "signed with the release key"

cat > "$out_dir/${slug}.json" <<EOF
{
  "name": "Perdita Core", "version": "${version}",
  "download_url": "https://${update_host}/updates/${zip_name}",
  "checksum": "${checksum}",
  "signature": "${signature}",
  "requires": "${requires}", "requires_php": "${requires_php}", "tested": "${tested}",
  "url": "https://${update_host}", "last_updated": "$(git show -s --format=%cd --date=short HEAD)"
}
EOF

printf '\n\033[32mbuilt\033[0m %s\n  sha256 %s\n  manifest %s\n' \
	"$out_dir/$zip_name" "$checksum" "$out_dir/${slug}.json"
printf '\nPublish with ~/Code/perdita/bin/publish-release.sh (uploads the zip, then the\nmanifest, then proves the live channel names this build and serves these bytes):\n'
printf '  ~/Code/perdita/bin/publish-release.sh %s\n' "$out_dir"
