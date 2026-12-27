# and1 (27 Dec 2026): S Hari POS for Android

Base: `release-20261227-mp27`. No migration. sw `shg-v390`, `/pos/` worker `pos-7`. Windows app 1.2.2 (same page), Android app 1.0.0 (code 1).

- `downloads/S-Hari-POS.apk`, copied by hand. Buttons on Admin -> Printer setup and the staff door appear only when the file is there. `api/app-version.php?app=pos` tells an installed app about a newer one (numbers on Admin -> Driver app, or `AppVersions::save('pos', ...)`).
- Source: `shari-pos-android` (own git, no remote). `build.sh <site>` with open-source parts only; `test/run.sh` and `test/page.py`. Raise CODE / VERSION with every release. `keys/` is NOT in git: without it no update can be installed over this app.
- Any change under `/pos/` = build both apps again.
