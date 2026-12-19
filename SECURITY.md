# Security policy

## Supported versions

| Version | Supported |
| --- | --- |
| 0.2.x | yes |

## Reporting a vulnerability

Report vulnerabilities privately through GitHub: **Security** > **Report a vulnerability**
(<https://github.com/minspec/symple/security/advisories/new>). Do not open a public issue.

Name the affected executable, Mate tool, or PHP class, the `minspec/symple` version, the relevant
configuration or input, and the observed behavior. Include a minimal reproduction when possible; omit
credentials and private application data.

## Scope

The shipped Composer development package `minspec/symple` installs executables (`symple`,
`symple-mago`, `symple-browser`), Mate tools, agent skills, Mago/Serena container recipes,
and browser diagnostic scripts under `vendor/minspec/symple/`. All execution-trust guards,
path-containment checks, MCP configuration merges, Composer plugin lifecycle hooks, container mounts,
and browser diagnostics boundaries are in scope.

The standalone consumer fixture in `dev/`, static documentation site in `website/`, repository tests, and maintainer scripts are development
infrastructure excluded from shipped Composer archives (`export-ignore`). Report repository or
release-workflow vulnerabilities through the same private channel.

See [OPERATIONS.md](OPERATIONS.md) for the package's execution-trust (`--trust-project-code`, which covers both application execution and writable provider mounts/edits in trusted checkouts) and setup `--apply` rules.
