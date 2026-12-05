---
name: contributing-theme-sync
description: Use when updating the shared static documentation theme or website generator across Xormania repositories.
---

# Sync the shared documentation website theme

Follow [website/README.md](../../../website/README.md).

## Procedure

1. Copy only the shared theme and generator files listed in [website/README.md](../../../website/README.md):
   `website/assets/{site.css,site.js,logo.jpg,hero.webp}`, `website/templates/*.html.twig`, `website/src/*.php`,
   `website/bin/build`, `website/composer.{json,lock}`, `website/phpunit.xml.dist`, `website/tests/WebsiteTest.php`,
   and `website/README.md`.
2. Never overwrite repository-specific files: `website/site.json` and `website/assets/og-image.jpg`.
3. Validate and test locally: `composer validate --strict --working-dir=website`,
   `composer install --working-dir=website`, `website/vendor/bin/phpunit -c website/phpunit.xml.dist`, and
   `php website/bin/build --output=_site --base-path=/symfony-dev --branch=main --check-links`.
4. Confirm `website/` remains excluded from the Composer archive (`python3 tools/check-package.py`) and remove `_site/`.
