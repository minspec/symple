---
name: symfony-dev-verify
description: Use to diagnose failed Symfony requests and verify runtime behavior with headless browser captures, exact Symfony Profiler tokens, and logs.
---

# Diagnose and verify Symfony runtime behavior

Follow the consuming application's instructions, authorized task and runtime.

## Procedure

1. Reproduce the failing request or user journey. Record its URL, time, HTTP status, and exact `X-Debug-Token`.
2. Read that exact profile through Mate (`symfony-profiler://profile/<token>`), checking exception, request,
   database, and logger collectors. Never assume the newest profile belongs to your request.
3. Preserve historical profiles and logs before any cache reset.
4. For quick headless browser inspection, run `vendor/bin/symfony-dev-browser URL` (with `--wait-for SELECTOR`
   when needed) and inspect the printed artifact with `symfony_dev_browser_diagnostics`.
5. For multi-step tests, import the Playwright fixture from the configured `browser-bridge` (default
   `.symfony-dev/browser.mjs`) with `PROFILER_COLLECT=1`.
6. Trace root causes with Serena/Mago, add a failing regression test, fix the defect, and verify a fresh request.
7. Review diagnostic traces for sensitive data before sharing.
