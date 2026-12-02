# Design sources

Editable sources for the WordPress.org listing assets. Exports live in [`../.wordpress-org/`](../.wordpress-org/)
(uploaded to the SVN `assets/` folder, never shipped in the plugin ZIP).

| Source | Exports |
|---|---|
| `icon/icon-source.svg` | `icon.svg` (same artwork without comments/ids), `icon-256x256.png`, `icon-128x128.png` |
| `banner/banner.svg` (master, text as outlines) | `banner-1544x500.png`, `banner-772x250.png` (same artboard rendered at half size) |
| `banner/banner-live-text.svg` | Editable copy of the banner with live text. Needs Inter and Manrope (free, Google Fonts). Outline the text again before exporting. |

**Palette:** midnight `#1B2340`, amber `#F2B33D`, white `#FFFFFF`, spent-ring blue `#333E66`; banner ground `#F1F2F6`.

**Exporting:** `node tools/assets/export.js` renders every source at its exact pixel size into `tools/out/assets/`
(add `--install` to write into `.wordpress-org/`); see [`tools/README.md`](../tools/README.md). Keep the icon unchanged.

Screenshots (`screenshot-N.png`, 2560×1920) are captured with `tools/screenshots/` from a throwaway demo site
with fictional data; captions are in `readme.txt` under *Screenshots*.
