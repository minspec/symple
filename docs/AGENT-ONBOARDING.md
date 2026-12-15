# Give a coding agent its first `symple` task

Start with one route or controller in your Symfony application. This walkthrough covers installing the
development tooling, confirming which checkout the agent inspects, running read-only static analysis and
browser diagnostics, and cleanly detaching managed files if you later remove the package.

## Install and inspect the setup plan

**Before installing or upgrading**, choose whether Symple should configure the project and
initialize Mate automatically. Development installs and updates do this by default. Discovery
can change project instructions and skills. To opt out, run
`composer config --json extra.symple.auto-setup false` in the application first.

For this walkthrough, choose manual setup if PHP runs in a container at a different path from
the host or if you need to redirect Mate's instructions. From the host, set the option in the
running PHP service **before** installing Symple.

```sh
docker compose exec -T php composer config --json extra.symple.auto-setup false
```

Follow the [installation guide](../README.md#install). Review the runtime bundles, scoped Mate
beta requirements and both Composer plugin decisions with the application owner. Flex can still
update configuration. Check the clean production install.

With automatic setup, skip manual initialization. Call
`vendor/bin/mate tools:call symple_project --format=json` and
[confirm the checkout](#confirm-which-application-the-agent-sees).

Run PHP and Composer in the application's runtime. The Docker examples run from the host checkout
with a Compose service named `php`, working directory `/app` and a user that can write as the checkout
owner. For native PHP, run commands from the project root without the Compose prefix or either
project path option.

```sh
docker compose exec -T php php -v
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" --format=json
```

Review the proposed files before repeating the setup command with `--apply`. Customize paths, MCP
server names and modules through [extra.symple](CONFIGURATION.md). For the browser test below,
check that the plan includes the Playwright bridge, normally `.symple/browser.mjs`.

## Discover Mate tools without changing root instructions

Use this section after opting out of automatic setup and before first initializing Mate.
Skip it for standalone Symple commands. The following behavior was verified with Symfony AI Mate 1.0.0-BETA1.

- `mate init -n` scaffolds `mate/` (including `config.php`, `.env`, `extensions.php` and
  `AGENT_INSTRUCTIONS.md`), adds missing Composer metadata and a development autoloader, and
  writes managed blocks in `AGENTS.md` and `CLAUDE.md` by default. `-n` accepts defaults.
- `mate discover --composer` reconciles extensions, skills under `.agents/skills` and
  `.claude/skills`, and generated instructions. `--composer` selects compact output.
  If automatic setup is enabled later, discovery can run again on a development install
  or update. Redirect the output before initialization to keep root files unchanged.

If those managed blocks are welcome, skip the redirection and run the initialization and discovery
commands below. Otherwise, try this in a disposable checkout with your existing instructions first.
This example assumes both files exist, the default vendor directory and no prior Mate configuration.
The Composer command **replaces** `extra.ai-mate`. If it exists, merge the include and scan directory
into the current settings instead. Preserve existing service configuration and skip `init` if already
initialized.

```sh
before=$(sha256sum AGENTS.md CLAUDE.md)
mkdir -p mate/generated
docker compose exec -T php composer config --json extra.ai-mate \
    '{"extension":false,"scan-dirs":["mate/src"],"includes":["mate/config.php"]}'
```

Create `mate/config.php` **before** running `init`. The Composer include makes Mate load this service
override on the first invocation. Set the command an agent runs from the host and the application's
PHP major.minor (here 8.5). Keep `mate.root_dir` pointing at the application. Only the writer of
generated instructions gets a different directory. For native PHP use `vendor/bin/mate` as the
invocation.

```php
<?php

use Symfony\AI\Mate\Agent\AgentInstructionsMaterializer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->parameters()
        ->set('mate.invocation', 'docker compose exec -T php vendor/bin/mate')
        ->set('mate.php_version', '8.5');

    $container->services()->get(AgentInstructionsMaterializer::class)
        ->arg('$rootDir', '%mate.root_dir%/mate/generated');
};
```

Keep the configuration private (`chmod 600 mate/config.php`). Run initialization and discovery,
then try a real tool. The Mate CLI is sufficient for this workflow.

```sh
docker compose exec -T php vendor/bin/mate init -n
docker compose exec -T php composer dump-autoload
docker compose exec -T php vendor/bin/mate discover --composer
docker compose exec -T php vendor/bin/mate tools:call symple_project --format=json
```

With redirection, check for `AGENTS.md` and `CLAUDE.md` under `mate/generated/`. The summary from
`init` can still name both files without their directory. Read the generated instructions at
`mate/generated/mate/AGENT_INSTRUCTIONS.md`. To keep the usual path readable on systems supporting
symlinks, move aside **only** the fresh scaffold at `mate/AGENT_INSTRUCTIONS.md` after review, then
run `ln -s generated/mate/AGENT_INSTRUCTIONS.md mate/AGENT_INSTRUCTIONS.md`.

Review the Composer changes. Refresh the lock hash if the manifest changed. With redirection enabled,
verify the original files after discovery and again after a normal development install.

```sh
printf '%s\n' "$before" | sha256sum --check
docker compose exec -T php composer update --lock --no-interaction
docker compose exec -T php composer install --no-interaction
docker compose exec -T php vendor/bin/mate tools:call symple_project --format=json
printf '%s\n' "$before" | sha256sum --check
```

Expect two `OK` results each time. Review the skill changes separately. Repeat the checks when
upgrading Mate, as this override depends on the installed service definition.

## Confirm which application the agent sees

Check the same checkout through the standalone CLI. With a custom `vendor-dir`, see the
[Mate launcher instructions](../OPERATIONS.md#custom-composer-directories).

```sh
docker compose exec -T php vendor/bin/symple inspect --format=json
docker compose exec -T php vendor/bin/symple environment --format=json
```

Compare `data.root` (under `untrusted_data` in Mate JSON), Symfony and Composer paths, and the
resolved `extra.symple` settings with the checkout serving the application. Expect `/app` here.

## Connect an MCP client without collisions

Choose one client if needed. Preview its plan and repeat with `--apply` after review.
Keep the absolute host path in local configuration.

```sh
# Claude Code (.mcp.json)
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" \
    --client=claude --format=json

# Codex (.codex/config.toml)
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" \
    --client=codex --format=json

# Custom MCP client (JSON or TOML)
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" \
    --client=custom --mcp-file=.cursor/mcp.json --format=json
```

## Prepare compiled Symfony container wiring

After reviewing the application, prepare compiled Symfony wiring for Serena or Mago.

```sh
docker compose exec -T php vendor/bin/symple prepare --project-root=/app --trust-project-code --format=json
```

Repeat preparation after changing source, tests, configuration or dependencies. The Docker provider
mounts the checkout read-only by default. Only add `--write` for an authorized edit.

## Verify the checkout and a real method

From the trusted **host** checkout, check that Docker and the application runtime can each run their
part of the workflow. The host needs PHP capable of starting Symple. With native PHP, omit
`--runtime=symfony-docker`.

```sh
vendor/bin/symple environment --runtime=symfony-docker --probe --trust-project-code --format=json
```

For Symfony Docker, read `data.runtimes.host` and `data.runtimes.application` separately. If either
is incomplete, follow the [runtime checks](../OPERATIONS.md#split-the-checks-between-the-host-and-application-php).
When a provider image is missing, run `vendor/bin/symple-mago pull` on the Docker host and retry.

Check a real lookup in a fresh Serena session. Replace both arguments with a Git-tracked file and
a method declared in it. Run this command from the same host checkout.

```sh
vendor/bin/symple-mago --trust-project-code verify src/Controller/DevelopmentController.php DevelopmentController/health
```

Expect exit 0 and `checks.symbol` set to `resolved`. For an incomplete lookup, follow the
[verification guide](../OPERATIONS.md#verify-a-php-method-in-the-project-provider). If you also
use an MCP client, check that its active session resolves the same method.

## Match a browser visit to a Symfony profile

Use a non-sensitive development route that returns HTTP 200. The stock welcome page can
return 404. These examples use `/_probe` with a Turbo link named **Continue** to `/_probe/next`,
which renders a **Done** heading. Substitute your routes and labels. Keep authentication and
other sensitive paths out of saved profiles using the application's profiler exclusions. Keep
captures, profiler data and local certificates out of version control and production images.

### Share one directory with the PHP service

Run `mkdir -p var/symple` as the checkout owner on the host **before** starting the service.
If a container volume covers `/app/var`, add this narrower bind mount to the development Compose
configuration. The optional loopback port supports a separate HTTP server for Chromium.

```yaml
services:
  php:
    volumes:
      - ./var/symple:/app/var/symple
    ports:
      - "127.0.0.1::8081"
    environment:
      PROFILER_COLLECT: "1"
```

Recreate the service with `docker compose up -d php`. Symple's fallback dev profiler uses
`PROFILER_COLLECT`. An existing application profiler policy takes precedence. Enable collection
for the test routes through that policy. Turn it back off after testing.

### Check HTTPS and run the browser on the host

Find the published HTTPS port. For Caddy's local issuer, use the public root certificate from
this development service for one request. Adapt the path and hostname to your installation.

```sh
https_port=$(docker compose port php 443)
docker compose exec -T php cat /data/caddy/pki/authorities/local/root.crt > var/symple/local-ca.crt
curl --fail --silent --show-error --cacert var/symple/local-ca.crt \
    -o /dev/null -w '%{http_code}\n' "https://localhost:${https_port##*:}/_probe"
```

Expect 200. This curl option does not change Chromium's trust store. If Chromium already trusts
the development certificate, export `PROBE_ORIGIN` with that HTTPS origin. Otherwise, for a local
HTTP-compatible route, run the following in a separate terminal on the isolated development
network using the loopback mapping above.

```sh
docker compose exec -T php php -S 0.0.0.0:8081 -t public
```

On the host, use Node.js 20+ and npm for the native browser. The packaged Docker browser also
needs network access to the chosen origin. If a container cannot reach the host loopback port,
use the native browser. Skip the first line when using HTTPS.

```sh
export PROBE_ORIGIN="http://$(docker compose port php 8081)"
capture=var/symple/browser-diagnostics.json
vendor/bin/symple-browser --output "$capture" "$PROBE_ORIGIN/_probe"
sha256sum "$capture"
docker compose exec -T php sha256sum "$capture"
```

Both hashes should match. Use a project-relative path ending in `browser-diagnostics.json`
even when passing an explicit path. A missing file in PHP often means a mount hid the host file.

### Read the captured request

Read the capture in application PHP. The standalone CLI exposes the result under `data`.

```sh
docker compose exec -T php vendor/bin/symple browser-diagnostics "$capture" --format=json
```

If you initialized Mate, its tool exposes the same result under `untrusted_data.data`.

```sh
docker compose exec -T php vendor/bin/mate tools:call symple_browser_diagnostics \
    --path="$capture" --format=json
```

Check the result for empty `pageErrors` and `requestFailures`, no dropped entries and
a successful standalone `visit`. Select the exact `responses[]` row by URL, method, status and,
when needed, request ID. An empty list means the capture has no same-origin response with an
`X-Debug-Token`. Check profiler collection in the PHP process serving the request.

Use the response token to open the matching request in the application's Symfony profiler.
With Mate, read that row's `profileUri` (replace `<token>` below). A later toolbar request can have the
newest timestamp. On Mate 1.0.0-BETA1 the resource is under `[0].text.untrusted_data`. Check
`token`, `url`, `method` and `status_code` against the capture's `token`, `url`, `method` and
`status`. Follow the returned `collectors[].uri` for the request collector if present.

```sh
profile='symfony-profiler://profile/<token>'
docker compose exec -T php vendor/bin/mate resources:read "$profile" --format=json
docker compose exec -T php vendor/bin/mate resources:read "$profile/request" --format=json \
    | jq '.[0].text.untrusted_data.summary | {route, method, path, status_code}'
```

The second command uses host `jq` to show only the request summary. Other collectors may put
details under `data.raw`, as Twig did in the tested application. Inspect only what you need locally.

### Verify a Turbo visit

The standalone browser has its own private runtime. The bridge imports the separate
[Playwright Test package](https://www.npmjs.com/package/%40playwright/test). Use an existing
test workspace that resolves that import from `.symple/browser.mjs`. For a disposable checkout
without a package manifest, first run `npm --prefix "$PWD" init -y` in the application root.
Check that `npm prefix` names the intended project. Install the runner as a development dependency
(tested with 1.66.0), then install Chromium separately. Set `test_package` to the scoped package
name from the first import in `.symple/browser.mjs`.

```sh
npm --prefix "$PWD" install --save-dev --save-exact "${test_package:?set the Playwright Test package name}"
npx playwright install chromium
```

Save this example as `probe.spec.mjs` next to `.symple/`. Disable Turbo prefetch on the test
link with `data-turbo-prefetch="false"` for one unambiguous navigation. The event listener lives
on the first page, so a full reload would lose it.

```js
import { test, expect } from './.symple/browser.mjs';

test.use({ baseURL: process.env.PROBE_ORIGIN });

test('visit with Turbo', async ({ page }) => {
    const start = await page.goto('/_probe');
    expect(start.status()).toBe(200);
    await page.evaluate(() => {
        window.addEventListener('turbo:load', () => { window.visited = location.pathname; });
    });
    await page.getByRole('link', { name: 'Continue' }).click();
    await expect(page.getByRole('heading', { name: 'Done' })).toBeVisible();
    await expect.poll(() => page.evaluate(() => window.visited)).toBe('/_probe/next');
});
```

Enable the fixture on the host independently of the PHP setting. Playwright clears its output
directory at startup, so use a dedicated subdirectory.

```sh
PROFILER_COLLECT=1 npx playwright test probe.spec.mjs --output=var/symple/tests --workers=1
find var/symple/tests -name browser-diagnostics.json -print
```

Set `capture` to the path for that test and [read the captured request](#read-the-captured-request)
again. The fixture records responses and errors without a standalone `visit`. Verify both 200
responses against their own profiles, including the two routes. Report only the resulting status,
routes and any failures. Stop the temporary HTTP server when done.

## Detach cleanly before removing the package

When retiring `minspec/symple`, review the detachment plan before applying it. Check that
customized files and sibling MCP servers stay intact.

```sh
docker compose exec -T php vendor/bin/symple detach --format=json
docker compose exec -T php vendor/bin/symple detach --apply --format=json
docker compose exec -T php composer remove --dev minspec/symple
```
