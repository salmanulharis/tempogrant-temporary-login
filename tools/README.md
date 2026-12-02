# Development tools

Tools for producing the WordPress.org listing assets. Nothing in `tools/` is part of the plugin: the production
ZIP is built from an allowlist (`build/build-zip.php`) and `tools/` is excluded from every archive.

```bash
cd tools && npm install      # once: installs puppeteer-core (uses your installed Chrome, Edge or Chromium)
```

Set `TEMPOGRANT_BROWSER` if the browser is not in a standard location. Install [oxipng](https://github.com/shssoichiro/oxipng)
to have PNGs compressed losslessly; without it they are written uncompressed (still valid).

| Task | Command | Output |
|---|---|---|
| Production ZIP | `php build/build-zip.php` | `build/tempogrant-temporary-login-<version>.zip` |
| Icon and banner PNGs | `node tools/assets/export.js [--install]` | `tools/out/assets/`, or `.wordpress-org/` with `--install` |
| Screenshots | `bash tools/screenshots/setup.sh`, then `node tools/screenshots/capture.js [--install]`, then `bash tools/screenshots/teardown.sh` | `tools/out/screenshots/`, or `.wordpress-org/` with `--install` |

Without `--install`, files go to `tools/out/` (git-ignored) so they can be reviewed before replacing the
published ones. Commit the updated files in `.wordpress-org/`, then copy them to the SVN `assets/` folder.

## Icon and banner

The editable sources are in [`design/`](../design/README.md): `icon/icon-source.svg` and `banner/banner.svg`
(text converted to outlines, so no fonts are needed). `export.js` renders each SVG at its exact pixel size and
writes `icon.svg` (the source without comments and ids), `icon-128x128.png`, `icon-256x256.png`,
`banner-772x250.png` and `banner-1544x500.png`. To change the banner text, edit `banner/banner-live-text.svg`
(needs the Inter and Manrope fonts), convert the text to outlines and save it as `banner/banner.svg`.

## Screenshots

`setup.sh` creates a separate, throwaway WordPress site with fictional demo data, and `capture.js` drives the
real plugin UI in a headless browser:

1. `cp tools/screenshots/config.example.env tools/screenshots/.env` and set a **new** folder inside your local
   web server's document root (`DEMO_DIR`), the URL path it is served at (`DEMO_PATH`), the server origin
   (`LOCAL_ORIGIN`) and a **new** database (`DB_*`).
2. `bash tools/screenshots/setup.sh` builds the production ZIP, downloads WordPress with WP-CLI, creates the
   site and database, installs the plugin from the ZIP and seeds the demo data (`seed.php`).
3. `node tools/screenshots/capture.js` captures `screenshot-1.png` to `screenshot-8.png` (2560×1920: a 1280×960
   viewport at 2×; the confirmation page is its centre region at 4×).
4. `bash tools/screenshots/teardown.sh` deletes the demo site, its database and the local state.

Safety:

- `setup.sh` refuses to run if `DEMO_DIR` or the database already exists, so an existing site is never
  modified. `teardown.sh` only deletes a folder that carries the marker file written by `setup.sh`, and only
  the database that this site's `wp-config.php` names.
- No credentials are stored in the repository: the demo admin password is generated per run and kept with the
  self-signed certificate in `tools/screenshots/.state/` (git-ignored, removed by `teardown.sh`).
- The browser sees the site as `https://example.com` through an in-process HTTPS proxy, so no hosts file or
  server configuration changes are needed. The site blocks outbound HTTP and disables WP-Cron, so nothing
  contacts the real example.com. All e-mail addresses use example.com and all IP addresses come from the
  RFC 5737 documentation ranges. The sign-in link shown in screenshot 4 only works on the throwaway site.

Requirements: bash, PHP with mysqli, WP-CLI, OpenSSL, Node.js 18+, a local web server (Apache, nginx, …) and MySQL
or MariaDB. On Windows, use Git Bash for the shell scripts.

Screenshot captions live in `readme.txt` under `== Screenshots ==`; keep them in the same order.
