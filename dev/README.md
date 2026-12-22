# Development consumer harness

This directory contains the independent Symfony consumer (`dev/app/`), its pinned FrankenPHP Docker recipe
(`dev/images/php/Dockerfile`, `dev/compose.yaml`, `dev/Caddyfile`), acceptance helpers, and Python test suites
for verifying `minspec/symple`.

```sh
python3 dev/run.py up
python3 dev/run.py status
python3 dev/run.py check
python3 dev/run.py down
```

For native host PHP `>=8.6.1` and Composer ^2.11.4:

```sh
python3 dev/run.py --native prepare
python3 dev/run.py --native check
```

Run `python3 -m unittest discover -s dev/tests -p 'test_*.py'` for the harness and provider checks.
Keep dependencies, cache files, local environment overrides and generated setup files out of commits.
