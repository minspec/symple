# Contributing to `minspec/symple`

## Who we build for

Symple helps developers start new Symfony projects. During pre-1.0 development, move quickly to
new PHP and Symfony releases. Use prereleases when they simplify a workflow or let us test an
upcoming framework change early. Drop the previous target and remove its workarounds in the same
change. If an older path still serves a current project, explain the use case in the pull request.

Breaking changes are welcome. Describe what users need to change and test the new path from a
clean install. Keep project files, user choices, and execution permissions safe across updates
and removal.

Check prereleases with `composer show --all <package>` when reviewing dependencies.
`composer outdated` can miss a new major version while it is in beta.
Read the upstream release notes and migration guides. Look for
new syntax Symple should understand, APIs that replace workarounds, and changed defaults
that affect applications. Test the behavior with a small example and explain any pins that
have to stay behind. Run the lowest dependency check to catch a missing version floor.

## Current Symfony target

Target **Symfony 8.3.x only**. Composer resolves `8.3.*@dev` to the development branch until
8.3 tags become available. The constraint also accepts future 8.3 releases. The application
controls Composer stability. The Symfony 8.3 Flex skeleton allows development versions, prefers
stable packages and limits framework components to `8.3.*`.

Use Twig 4 starting with Beta 3. Keep Twig in the fixture's runtime requirements alongside
TwigBundle so the application uses the same parser in development and production.

When advancing the target, update the package, consumer fixture and website manifests and locks
together. Check the actual framework and kernel versions. Flex controls the release line in a Flex
app. For non-Flex lock updates, use Composer's `--with` option for transitive framework components
that would otherwise resolve to older stable tags. Keep independently versioned packages such as
Mate, MakerBundle and the polyfills on their own release lines.

## Setup

Requirements:

- PHP `>= 8.6.1` with `intl`, `mbstring`, `pdo_sqlite`, and `zip` extensions
- Composer `^2.11.4`
- Python `>= 3.12` (for unified verification CLI, harness, archive, and attribution checks)
- `tmux` (optional, only for local `tools/verify.py consumer --tmux` sessions)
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

### Application boundaries

Keep managed paths, modules and provider settings configurable through `extra.symple`.
Honor `auto-setup: false` before any automatic setup or discovery. Manual writes require
`setup --apply` and running application PHP through a provider requires `--trust-project-code`.
The [operations guide](OPERATIONS.md) covers the commands and permissions.

## Exact provider pins

`composer.json` pins `carthage-software/mago` (`1.68.0`) and `byte-kitsune/mago-symfony-wiring` (`1.3.2`)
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

Run the unified verification CLI before opening or updating a pull request (CI runs the exact same
commands; see [docs/TESTING.md](docs/TESTING.md)):

```sh
# 1. Fast suite: PHP/Python/Bash lint, Composer validation, docs:check, config graph,
#    bloat-check, archive verification, attribution audit, PHPUnit, website PHPUnit, Python suites
python3 tools/verify.py fast

# 2. Lowest supported Composer dependencies (isolated temp copy; leaves composer.lock untouched)
python3 tools/verify.py lowest --isolated

# 3. Exported Composer archive consumer scenarios (add --scenario <name> or --tmux locally)
python3 tools/verify.py consumer

# 4. Optional: Docker Mago CLI + Serena providers, lockfile audits, inventory, and defect calibration
python3 tools/verify.py providers
python3 tools/verify.py audit
python3 tools/verify.py inventory --markdown
python3 tools/verify.py calibrate
```

Run the fast suite again after committing so the archive and attribution checks inspect the
proposed commit. Report failures and skipped checks in the pull request. See the
[development guide](dev/README.md) for the standalone consumer stack.

## Commits and pull requests

- Use an isolated worktree on shared machines. Leave other checkouts and running servers alone.
- Keep credentials, local dependencies and generated runtime files out of commits.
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

The `CI` workflow runs `scripts/check_attribution.py` unconditionally in `verify` on every pull request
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
