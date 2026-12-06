# Documentation website

Static documentation site built directly from this repository's Markdown guides with zero Node.js
runtime or build tooling.

## Shared theme vs. repository-specific files

This generator shares its visual theme, templates, CSS/JS minifier, and SEO/AEO output across
Xormania documentation repositories (`xormania/uxor-companion`, `xormania/php-xor`, matching
`xormania/uxor`). When updating the theme across repositories:

- **Shared files (copy verbatim across repositories):**
  - `website/assets/site.css`
  - `website/assets/site.js`
  - `website/assets/logo.jpg`
  - `website/assets/hero.webp`
  - `website/templates/*.html.twig`
  - `website/src/*.php`
  - `website/bin/build`
  - `website/composer.json`
  - `website/phpunit.xml.dist`
  - `website/tests/WebsiteTest.php`
  - `website/README.md`
- **Repository-specific files (keep per repository):**
  - `website/site.json` — package metadata, navigation, highlights, and guide map
  - `website/assets/og-image.jpg` — 1200x630 Open Graph / social preview card

## Stable entry points (SEO / AEO contract)

Every Xormania documentation site publishes the same canonical URLs so cross-repository links
and coding agents never depend on internal guide slugs:

- `/` — Home, overview, install command, and structured JSON-LD metadata
- `/install/` (and `/install.md`) — Installation and quickstart guide
- `/docs/` (and `/docs.md`) — Primary CLI and operations reference
- `/changelog/` (and `/changelog.md`) — Release history and notable changes
- `/llms.txt` (plus `/llms-full.txt`, `/catalog.json`, `/sitemap.xml`, `/robots.txt`, `/release.json`) — Machine-readable index

Merging any pull request into `main` runs `CI` and then publishes GitHub Pages automatically via
`.github/workflows/release.yml` -> `.github/workflows/pages.yml` (tagged releases publish at `X.Y.Z`;
other `main` merges publish from `main`).

## Build locally

```sh
composer install --working-dir=website
php website/bin/build --output=_site --base-path=/uxor-companion --branch=main --check-links
website/vendor/bin/phpunit -c website/phpunit.xml.dist
```

Preview locally at `http://127.0.0.1:8088/`:

```sh
php website/bin/build --output=_site --base-path="" --site-url=http://127.0.0.1:8088 --branch=main --check-links
php -S 127.0.0.1:8088 -t _site
```
