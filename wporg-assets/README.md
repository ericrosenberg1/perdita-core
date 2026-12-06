# Perdita Core wordpress.org assets

Eric picked the Playfair Display 900 P on 2026-12-06 (handoff 188a). The license server's `brand/make_kit.py` writes these files to `perdita-license-server/brand/wporg/`. Copy them here when the mark changes.

- `banner-772x250.png` and `banner-1544x500.png`: the plugin page banner.
- `icon-128x128.png`, `icon-256x256.png`, and `icon.svg`: the plugin icon.

`bin/build-release.sh` leaves this folder out of every zip. wordpress.org reads these files from the SVN `assets/` folder, never from the plugin zip.

## Upload step (after wordpress.org approves Perdita Core, item A46)

1. Run `svn checkout https://plugins.svn.wordpress.org/perdita-core perdita-core-svn --depth immediates`, then `svn update perdita-core-svn/assets --set-depth infinity`. Use the slug from the approval email if wordpress.org assigns another one.
2. Copy the five files into `perdita-core-svn/assets/`.
3. Run `svn add --force perdita-core-svn/assets` and `svn propset svn:mime-type image/png perdita-core-svn/assets/*.png`, and `svn propset svn:mime-type image/svg+xml perdita-core-svn/assets/icon.svg`.
4. Run `svn commit perdita-core-svn/assets -m "Add the Perdita banner and icon"` as eric1985. SVN asks for the SVN password from the wordpress.org profile, so Eric types it.
