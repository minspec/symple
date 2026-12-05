# Documentation website

Static documentation site built directly from this repository's Markdown guides with zero Node.js
runtime or build tooling.

## Shared theme vs. repository-specific files

This generator shares its visual theme, templates, CSS/JS minifier, and SEO/AEO output across
Xormania documentation repositories (`xormania/uxor-companion`, `xormania/symfony-dev`, matching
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
