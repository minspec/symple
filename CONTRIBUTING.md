# Contributing to `minspec/symple`

Thank you for contributing to `minspec/symple`. This guide explains the repository layout,
local setup, verification commands, attribution policy, and release workflow.

## Setup

Requirements:

- PHP `>= 8.4` with `intl`, `mbstring`, `pdo_sqlite`, and `zip` extensions
- Composer `>= 2.8.2`
- Python `>= 3.12` (for harness, package archive, and attribution checks)
- `tmux` (for live consumer lifecycle tests)
- Docker (only needed for container provider and `dev/run.py` consumer image checks)

Install development dependencies:

```sh
composer install
```

## Repository layout

| Path | Responsibility | Shipped in Composer archive |
| --- | --- | --- |
| `bin/` | Shipped CLI executables (`symple`, `symple-mago`, `symple-browser`) | Yes |
| `config/` | Mate extension service wiring (`services.php`) | Yes |
| `resources/` | Mago/Serena container recipes and Playwright browser diagnostics bridge | Yes |
| `skills/` | Bundled Mate agent skills (`setup`, `build`, `verify`) | Yes |
| `src/` | PHP implementation (`Minspec\Symple\`) | Yes |
| `composer.json`, `LICENSE`, `INSTRUCTIONS.md`, `README.md`, `OPERATIONS.md` | Package metadata and shipped consumer documentation | Yes |
| `tests/` | PHPUnit suite and Python attribution policy tests | No (`export-ignore`) |
| `tools/` | `validate-composer.py`, `check-package.py`, command/config guide generator | No (`export-ignore`) |
| `dev/` | Standalone Symfony consumer fixture, container stack, acceptance checks, and harness tests | No (`export-ignore`) |
| `docs/` | Maintainer and onboarding guides (`CONFIGURATION.md`, `AGENT-ONBOARDING.md`, `repository-gates.md`) | No (`export-ignore`) |
| `scripts/` | Attribution checker (`check_attribution.py`) and release planner (`release-plan.sh`) | No (`export-ignore`) |
| `website/` | Static GitHub Pages documentation generator, shared theme, and SEO/AEO exports | No (`export-ignore`) |

Keep the package usable on its own in a Symfony application. Put application fixtures and acceptance checks in
`dev/`. The GitHub language chart excludes the development harness, tests, CI and release tools, and website.
Shipped provider scripts under `resources/` still count.

## Exact provider pins

`composer.json` pins `carthage-software/mago` (`1.61.0`) and `byte-kitsune/mago-symfony-wiring` (`1.3.1`)
to exact versions matching `resources/mago/Dockerfile` so native analysis and container providers agree on
configuration syntax and compiled Symfony wiring. `python3 tools/validate-composer.py` runs
`composer validate --strict --check-lock` and permits only those two exact pins. Update `composer.json`,
`composer.lock`, `resources/mago/Dockerfile`, `src/Preparation/PreparationSnapshot.php`, and tests together
when upgrading either provider.

## Generated documentation

The install block in `README.md` comes from `install.command` in `website/site.json`. Keep the automatic
setup notice and the opt-out command above the installation steps in both places. Separate Composer
commands with ` && ` so the website, copied README commands and fresh Flex test follow the same order.
The command reference in `OPERATIONS.md` and the reference in `docs/CONFIGURATION.md` come from PHP
configuration and command definitions. Regenerate and check all three together.

```sh
composer run docs:generate
composer run docs:check
```

Do not link from shipped entry documents (`README.md`, `OPERATIONS.md`) to `export-ignore` paths such as
`docs/`. `tools/check-package.py` verifies that every relative link in shipped entry documents resolves
inside the exported Composer archive.

## Checks

Run the local checks before opening or updating a pull request:

```sh
# 1. Validate composer.json & composer.lock (strict, allowing only the two exact provider pins)
python3 tools/validate-composer.py

# 2. Verify generated OPERATIONS.md block and docs/CONFIGURATION.md have no drift
composer run docs:check

# 3. PHP syntax check across package, tools, tests, and consumer app
git ls-files -z -- '*.php' 'bin/symple' | xargs -0 -n1 php -l

# 4. Shell syntax and ShellCheck on shipped launchers and build scripts
bash -n bin/symple-mago bin/symple-browser resources/mago/serena/build.sh scripts/release-plan.sh
shellcheck bin/symple-mago bin/symple-browser resources/mago/serena/build.sh scripts/release-plan.sh

# 5. PHPUnit suite (also verified in CI with --prefer-lowest --prefer-stable)
composer test

# 6. Python bytecode compile check and unit test suites
python3 -m py_compile dev/*.py dev/tests/*.py tools/*.py scripts/*.py tests/*.py resources/mago/serena/*.py
SYMPLE_TEST_TMUX=1 python3 -m unittest discover -s dev/tests -p 'test_*.py' -v
python3 -m unittest discover -s tests -p 'test_*.py' -v

# 7. Exported Composer archive verification (inspects committed HEAD via git archive)
python3 tools/check-package.py

# 8. Full reachable-history attribution audit
python3 scripts/check_attribution.py --audit --head HEAD
```

To exercise the exported archive inside a fresh independent Symfony consumer:

```sh
python3 tools/check-package.py --consumer
```

Add `--providers` on a Docker-capable host to also test Mago CLI and Serena MCP/LSP container providers.
See [dev/README.md](dev/README.md) and [dev/AGENTS.md](dev/AGENTS.md) for the standalone consumer stack.

## Commits and pull requests

- Use feature branches named `type/short-topic` (lower-kebab-case) targeting `main`.
- Commit messages and PR titles follow `type(scope): verb and outcome` (optional scope, at most 72 characters).
- Keep scripts and workflows compatible with both 40-character SHA-1 and 64-character SHA-256 Git commit hashes.

### Commit and pull request attribution

Use an accountable person's Git identity or the repository's existing neutral automation identity. Do not
attribute a commit or pull request to Claude, Codex, Grok, Anthropic, OpenAI, or xAI: omit their
author/committer identities, attribution trailers, generated-with signatures, and model session links. This
is a metadata policy, not a ban on using or discussing development tools; ordinary technical references to
those tools and providers remain allowed. Dependabot and established neutral repository automation
identities remain allowed.

Validation checks the full history reachable from a proposed head plus the pull request title and body. A
branch based on superseded history must be rebased; there is no grandfathered range for prohibited
attribution.

The `CI` workflow runs `scripts/check_attribution.py` unconditionally in `lint` on every pull request
(`opened`, `synchronize`, `reopened`, `edited`), on pushes to `main`, and on the weekly schedule, feeding
the required `checks` gate (see [docs/repository-gates.md](docs/repository-gates.md)). `.github/CODEOWNERS`
protects `scripts/check_attribution.py` and `.github/workflows/ci.yml`.

The shared `.claude/settings.json` suppresses default commit and pull-request footers for normal project
configuration. It is a convenience, not an enforcement boundary: higher-precedence local, command-line, or
managed settings can override it. The history audit remains the repository policy gate.

## Releases

1. Move entries under `## [Unreleased]` in [CHANGELOG.md](CHANGELOG.md) into a new `## [X.Y.Z] - YYYY-MM-DD`
   section and update comparison links at the bottom of the changelog.
2. Open a release pull request against `main` (`release/X.Y.Z`) and wait for all required checks to pass.
3. Once merged into `main` and `CI` succeeds, `.github/workflows/release.yml` validates the archive install
   for the newest version heading in `CHANGELOG.md`, creates annotated tag `X.Y.Z` on the commit that added
   that heading, publishes the GitHub Release using that section as the release notes, and calls
   `.github/workflows/pages.yml` to deploy the documentation website for that release.
4. Maintainers verify Packagist synchronization after the tag is published.

Merges that do not publish a release leave GitHub Pages unchanged. To rebuild the latest published
stable release, run the Pages workflow from `main` with `gh workflow run pages.yml --repo minspec/symple --ref main`.
The workflow verifies that the tag belongs to protected `main` and matches the commit recorded in
`main`'s `CHANGELOG.md` via `scripts/release-plan.sh` before checking out or building the site, and
re-verifies the release, tag, and `main` ancestry again before deploying. Maintainers should also
protect release tags (`X.Y.Z`) with a repository tag ruleset to prevent updates or deletions.
Verify that [release.json](https://minspec.github.io/symple/release.json) reports the release number
in both `version` and `ref`, and the tagged commit in `commit`.
