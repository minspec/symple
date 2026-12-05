# Consumer development fixture (`dev/`)

`dev/app/` is an independent Symfony application that consumes `xormania/symfony-dev` from the repository root
(and is exported clean by `tools/check-package.py --consumer` to verify archive install, setup, prepare, Mate,
browser diagnostics, production `--no-dev`, detach, and removal).

- Run `python3 dev/run.py --native prepare` or `python3 dev/run.py up` to prepare the locked consumer.
- Run `python3 -m unittest discover -s dev/tests -p 'test_*.py'` to verify the Python harness and provider guards.
- Never commit `dev/app/vendor/`, `dev/app/var/`, `dev/app/.env.local`, or generated setup files under `dev/app/`.
