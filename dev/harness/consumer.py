"""Independent Symfony consumer lifecycle scenarios for exported minspec/symple archives."""
from __future__ import annotations

import copy
import fcntl
import hashlib
import json
import os
from pathlib import Path
import secrets
import shlex
import shutil
import socket
import subprocess
import sys
import time
from urllib.error import HTTPError, URLError
from urllib.request import urlopen

from harness.archive import archive_repository, versioned_archive
from harness.runtime import (
    AUTO_SETUP_FILES,
    BROWSER_DIAGNOSTICS_MODULE,
    COMPOSER_OPTS,
    CONSUMER_SKILL_NAMES,
    FIXTURE,
    FIXTURE_PAGES,
    MATE_PACKAGES,
    MATE_TOOLS,
    NON_FLEX_DEBUG_PACKAGES,
    PACKAGE_NAME,
    PANEL_PAGE,
    PINNED_NATIVE_VERSIONS,
    ROOT,
    SETUP_APPLY_FILES,
    composer_command,
    consumer_instruction_parts,
    discard,
    execute,
    extract_inline_code_spans,
    instruction_sections,
    is_lower_hex,
    operation_result,
    php_bin,
    remove_dev_profiler_policy_yaml,
    run_cmd,
    snapshot,
    symple_op,
)
from lifecycle_events import operation

_SYMFONY_MINOR = "8.3"
_REL_VENDOR = "dependencies/php"
_REL_BIN = "tools/commands"


def verify_profile(response: dict, profile: dict) -> None:
    """Independent HTTP-to-profiler identity oracle."""
    expected = (response["token"], "GET", response["url"], response["status"])
    actual = (profile.get("token"), profile.get("method"), profile.get("url"), profile.get("status_code"))
    if actual != expected:
        raise AssertionError(f"Profile does not identify exact request: {actual!r} != {expected!r}")


@operation("fixture.export")
def create_consumer_fixture(application: Path, revision: str) -> dict:
    fixture = FIXTURE.relative_to(ROOT)
    tracked = execute("git.list-fixture", ["git", "ls-tree", "-rz", revision, "--", fixture.as_posix()], ROOT, capture=True)
    fixture_files = list(filter(None, tracked.split("\0")))
    if not fixture_files:
        raise RuntimeError(f"No consumer fixture found at {revision}:{fixture}")
    for entry in fixture_files:
        metadata, filename = entry.split("\t", 1)
        mode, _, blob = metadata.split()
        source = Path(filename).relative_to(fixture)
        if source in (Path("mate/config.php"), Path("composer.lock")):
            continue
        dest = application / source
        dest.parent.mkdir(parents=True, exist_ok=True)
        dest.write_bytes(subprocess.check_output(["git", "cat-file", "blob", blob], cwd=ROOT))
        if mode == "100755":
            dest.chmod(0o755)
    (application / ".env.local").write_text("APP_SECRET=" + secrets.token_hex(32) + "\n")
    manifest = json.loads((application / "composer.json").read_text())
    if manifest.get("minimum-stability") != "dev" or manifest.get("prefer-stable") is not True:
        raise RuntimeError("Archive consumer must allow the Symfony development branch and prefer stable releases")
    if set(manifest["require-dev"]) != {PACKAGE_NAME}:
        raise RuntimeError("Fresh archive consumer must get dev tools from its single symple requirement")
    return manifest


def _check_consumer_versions(application: Path, *, vendor: str = "vendor", production: bool = False) -> dict[str, str]:
    """Verify the packages Composer actually installed, including relocated and cold production installs."""
    installed = json.loads((application / vendor / "composer/installed.json").read_text())["packages"]
    versions = {p["name"]: p["version"].removeprefix("v") for p in installed}
    components = {"symfony/console", "symfony/dotenv", "symfony/framework-bundle",
                  "symfony/http-kernel", "symfony/runtime", "symfony/yaml"}
    if "symfony/twig-bundle" in versions:
        components.add("symfony/twig-bundle")
    if not production or "symfony/twig-bundle" in versions:
        version = versions.get("twig/twig", "")
        if not version.startswith("4."):
            raise RuntimeError(f"Expected 4.x twig/twig, installed {version!r}")
    if not production:
        components.add("symfony/process")
        for name in MATE_PACKAGES:
            version = versions.get(name, "")
            if not version.startswith("1."):
                raise RuntimeError(f"Expected 1.x {name}, installed {version!r}")
    for name in sorted(components):
        version = versions.get(name, "")
        if not version.startswith(_SYMFONY_MINOR + "."):
            raise RuntimeError(f"Expected {_SYMFONY_MINOR}.x {name}, installed {version!r}")
    return versions


def _write_consumer_skills(application: Path) -> dict[str, bytes]:
    sources: dict[str, bytes] = {}
    for name in CONSUMER_SKILL_NAMES:
        path = application / "project-skills" / name / "SKILL.md"
        path.parent.mkdir(parents=True)
        sources[name] = (
            f"---\nname: {name}\ndescription: Application-specific {name} instructions.\n---\n"
            f"Follow this application's {name} procedure.\n"
        ).encode()
        path.write_bytes(sources[name])
    return sources


def _check_skills(application: Path, php: str, consumer_sources: dict[str, bytes], marker: str) -> None:
    listed = json.loads(execute("mate.skills-list", [php, "vendor/bin/mate", "skills:list", "--format=json"], application, capture=True))
    expected = {("_custom", n) for n in consumer_sources} | {(PACKAGE_NAME, f"symple-{n}") for n in CONSUMER_SKILL_NAMES}
    skills = [s for s in listed["skills"] if s["package"] in ("_custom", PACKAGE_NAME)]
    if {(s["package"], s["original_name"]) for s in skills} != expected:
        raise RuntimeError("Mate must list application skills and the three symple skills under their owners")
    for skill in skills:
        name = skill["original_name"]
        installed = f"mate-{name}"
        if skill["installed_name"] != installed or not skill["enabled"] or skill["status"] != "ok":
            raise RuntimeError(f"Mate did not install healthy, enabled {installed}")
        if skill["package"] == "_custom":
            source = consumer_sources[name]
            if (application / "project-skills" / name / "SKILL.md").read_bytes() != source:
                raise RuntimeError(f"Mate modified application's {name} source")
        else:
            source = (application / "vendor" / PACKAGE_NAME / "skills" / name / "SKILL.md").read_bytes()
            if marker.encode() not in source:
                raise RuntimeError(f"Packaged {name} has wrong archive version")
        content = source.replace(f"\nname: {name}\n".encode(), f"\nname: {installed}\n".encode(), 1)
        for target in (".agents/skills", ".claude/skills"):
            if (application / target / installed / "SKILL.md").read_bytes() != content:
                raise RuntimeError(f"Mate installed wrong content in {target}/{installed}")
    skill_names = {s[k] for s in skills for k in ("original_name", "installed_name")}
    guidance = (application / ".agents/skills/mate-symple-build/SKILL.md").read_text()
    if (extract_inline_code_spans(guidance) & skill_names) != {"mate-symple-verify"}:
        raise RuntimeError("mate-symple-build must refer only to mate-symple-verify")


def _check_mate_application(application: Path, mate: list[str], vendor: str, binaries: str) -> None:
    result = operation_result(
        execute("mate.inspect", [*mate, "tools:call", "symple_project", "--format=json"], application, capture=True),
        "inspect",
    )
    if result["status"] != "completed":
        raise RuntimeError(f"Mate could not inspect application: {result}")
    data = result["data"]
    if (data["root"], data["vendor_directory"], data["bin_directory"]) != (str(application), vendor, binaries):
        raise RuntimeError("Mate inspected a different project or ignored Composer directories")


def _check_mate_tools(application: Path, mate: list[str]) -> None:
    def call(name: str, op: str, *args: str) -> dict:
        payload = execute(f"mate.{name}", [*mate, "tools:call", name, *args, "--format=json"], application, capture=True)
        return operation_result(payload, op)

    tools = json.loads(execute("mate.tools-list", [*mate, "tools:list", "--format=json"], application, capture=True))["tools"]
    owned = sorted(name for name, tool in tools.items() if tool.get("extension") == PACKAGE_NAME)
    if owned != sorted(MATE_TOOLS):
        raise RuntimeError(f"Mate discovered symple tools {owned}; expected {sorted(MATE_TOOLS)}")
    for name in MATE_TOOLS:
        schema = json.loads(execute(f"mate.inspect-{name}", [*mate, "tools:inspect", name, "--format=json"], application, capture=True))
        if schema.get("name") != name or not isinstance(schema.get("input_schema"), dict):
            raise RuntimeError(f"Mate did not describe input schema of {name}")
        props = schema["input_schema"].get("properties", {})
        req = set(schema["input_schema"].get("required", []))
        if name == "symple_setup" and (props.get("saveProjectTrust", {}).get("type") != "boolean" or "saveProjectTrust" in req or {"install", "trustProjectCode"} & set(props)):
            raise RuntimeError("symple_setup schema violated trust boundary")
        if name == "symple_resolve_service" and (props.get("query", {}).get("type") != "string" or "query" not in req):
            raise RuntimeError("symple_resolve_service must require string query")
        if name == "symple_refactor" and (props.get("apply", {}).get("type") != "boolean" or not {"action", "from", "to"}.issubset(req)):
            raise RuntimeError("symple_refactor must require action/from/to and optional boolean apply")

    setup = call("symple_setup", "setup")
    if setup["data"]["mode"] != "plan" or setup["data"]["mcp_binding"]["requested_saved_project_trust"] or setup["changes"] or setup["data"]["executions"]:
        raise RuntimeError("Mate default setup must be a side-effect-free plan")
    if call("symple_detach", "detach")["data"]["mode"] != "plan":
        raise RuntimeError("Mate default detach must be a plan")
    native = call("symple_tools", "tools")
    if native["status"] != "incomplete" or native["data"]["project_code_executed"]:
        raise RuntimeError("Mate native tool discovery must refuse execution without trust")
    for tool_name, op, args in (
        ("symple_resolve_service", "resolve-service", ("--query=App\\Kernel",)),
        ("symple_graph", "graph", ("--action=summary",)),
        ("symple_intel", "intel", ("--action=briefing",)),
    ):
        res = call(tool_name, op, *args)
        if res["status"] != "incomplete" or res["data"]["complete"] is not False:
            raise RuntimeError(f"{tool_name} must report incomplete before preparation")
    if call("symple_docs", "docs", "--action=list")["data"]["total"] < 1:
        raise RuntimeError("symple_docs must list docs before preparation")
    if call("symple_ast", "ast", "--language=yaml")["data"]["files_scanned"] < 1:
        raise RuntimeError("symple_ast must query YAML before preparation")
    if call("symple_intel", "intel", "--action=evolution")["data"]["total_snapshots"] != 0:
        raise RuntimeError("symple_intel evolution must report 0 snapshots before preparation")
    ref = call("symple_refactor", "refactor", "--action=rename-route", "--from=development_home", "--to=development_landing")
    if ref["status"] != "completed" or ref["data"]["applied"] is not False or ref["data"]["preview"] is not True:
        raise RuntimeError("symple_refactor must default to dry-run preview")


def _check_automatic_setup(root: Path, php: str) -> None:
    manifest = json.loads((root / "composer.json").read_text())
    inspected = symple_op(root, php, "inspect")
    if "auto-setup" in manifest.get("extra", {}).get("symple", {}) or inspected["data"]["config"]["auto_setup"] is not True:
        raise RuntimeError("Application did not receive automatic setup by default")
    for name in AUTO_SETUP_FILES:
        if not (root / name).is_file():
            raise RuntimeError("Automatic setup omitted " + name)
    binding = json.loads((root / ".symple/mcp.json").read_text())["mcpServers"]["symple-mago"]
    if "--trust-project-code" in binding["args"] or "--write" in binding["args"]:
        raise RuntimeError("Automatic setup saved execution or write flags")


def _add_autoload_markers(application: Path, manifest: dict) -> None:
    dep = application / "local-package"
    dep.mkdir()
    pkg = {"name": "consumer/local-package", "version": "1.0.0"}
    for directory, meta in ((application, manifest), (dep, pkg)):
        meta.setdefault("autoload", {}).setdefault("files", []).append("bootstrap.php")
        (directory / "bootstrap.php").write_text(
            "<?php\nif (is_file(__DIR__.'/autoload.marker')) { file_put_contents(__DIR__.'/autoload.marker', 'loaded'); }\n"
        )
    (dep / "composer.json").write_text(json.dumps(pkg, indent=4) + "\n")
    manifest["require"][pkg["name"]] = pkg["version"]
    manifest["repositories"].append({"type": "path", "url": dep.name, "options": {"symlink": True}})


def _check_automatic_hooks(name: str, arguments: list[str], application: Path) -> None:
    markers = (application / "autoload.marker", application / "local-package/autoload.marker")
    for m in markers:
        m.write_text("")
    execute(name, [*composer_command(), *arguments, *COMPOSER_OPTS], application)
    if loaded := [str(p.relative_to(application)) for p in markers if p.read_text()]:
        raise RuntimeError(f"{name} ran unrelated Composer autoload.files: {loaded}")
    execute("autoload.control", [php_bin(), "-r", "require 'vendor/autoload.php';"], application)
    for m in markers:
        if m.read_text() != "loaded":
            raise RuntimeError(f"Autoloader did not exercise {m.relative_to(application)}")
        m.unlink()


def _render_pages(application: Path, php: str, environment: str, pages: dict[str, str]) -> None:
    render = r"""
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
$kernel = new App\Kernel($argv[1], false);
foreach (json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR) as $path => $marker) {
    $request = Symfony\Component\HttpFoundation\Request::create($path);
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || !str_contains($response->getContent(), $marker)) {
        fwrite(STDERR, $argv[1].' consumer did not render '.$path.' with '.$marker.PHP_EOL);
        exit(1);
    }
    $kernel->terminate($request, $response);
}
$kernel->shutdown();
"""
    execute("symfony.render", [php, "-r", render, environment, json.dumps(pages)], application)


def _check_application_profiler(root: Path, php: str, expected: bool, **switches: str) -> None:
    probe = r"""
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
$kernel = new App\Kernel('dev', true);
$request = Symfony\Component\HttpFoundation\Request::create('/health');
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
if (200 !== $response->getStatusCode()) { throw new RuntimeException('Health failed: '.$response->getStatusCode()); }
echo $response->headers->has('X-Debug-Token') ? 'collected' : 'disabled';
$kernel->shutdown();
"""
    env = dict(os.environ)
    env.pop("PROFILER_COLLECT", None)
    env.update(switches)
    res = subprocess.run([php, "-r", probe], cwd=root, text=True, capture_output=True, check=True, timeout=30, env=env)
    want = "collected" if expected else "disabled"
    if res.stdout != want:
        raise RuntimeError(f"Application profiler policy expected {want}, got {res.stdout!r}")


def _check_preparation_readers(root: Path, php: str, *, fresh: bool) -> str | None:
    status = symple_op(root, php, "environment")["data"]["capabilities"]["symfony_wiring"]
    expected_exit = (0,) if fresh else (3,)
    worker = run_cmd("mago.check-preparation", [php, ".symple/mago/worker.php", "--check"], root, allowed=expected_exit)
    observed = json.loads(worker.stdout)
    if (status["fresh"] is not fresh or observed["fresh"] is not fresh
            or not status["enabled"] or not observed["enabled"]
            or status["preparation_id"] != observed["preparationId"]):
        raise RuntimeError(f"Preparation readers disagree (fresh={fresh}): {status['state']}, {observed}")
    if fresh and (status["state"] != "ready" or not is_lower_hex(status["preparation_id"], 32)):
        raise RuntimeError("Installed package did not identify ready preparation")
    verifier = f"vendor/{PACKAGE_NAME}/resources/mago/serena/verify-preparation.php"
    result = run_cmd("provider.check-preparation", [php, "-n", verifier, str(root)], root, allowed=expected_exit)
    if not fresh:
        return None
    proof = json.loads(result.stdout)
    if proof["enabled"] is not True or proof["fresh"] is not True or not is_lower_hex(proof["generation"], 64):
        raise RuntimeError("Isolated provider verifier rejected prepared project")
    return proof["generation"]


@operation("consumer.manual-setup")
def _check_manual_setup(application: Path, manifest: dict, php: str) -> None:
    application.mkdir()
    manual = copy.deepcopy(manifest)
    manual["extra"]["symple"] = {"auto-setup": False}
    manual["require-dev"][PACKAGE_NAME] = "0.0.*"
    (application / "composer.json").write_text(json.dumps(manual, indent=4) + "\n")
    for name in ("AGENTS.md", "CLAUDE.md"):
        (application / name).write_text(f"# Project rules for {name}\n")
    before = snapshot(application)
    install = [*composer_command(), "install", *COMPOSER_OPTS]
    execute("composer.install-manual", install, application)
    _check_consumer_versions(application)
    after = snapshot(application)
    del after["composer.lock"]
    if after != before or any(os.path.lexists(application / p) for p in (".symple", "mate", "mago.toml")):
        raise RuntimeError("auto-setup: false modified files during installation")
    preview = symple_op(application, php, "setup")
    if preview["data"]["config"]["auto_setup"] is not False or preview["changes"]:
        raise RuntimeError("setup preview ignored auto-setup: false")
    symple_op(application, php, "setup", "--apply")
    if not (application / ".symple/mcp.json").is_file() or not (application / "mago.toml").is_file():
        raise RuntimeError("auto-setup: false blocked explicit setup --apply")
    execute("mate.init", [php, "vendor/bin/mate", "init", "--no-interaction"], application)
    (application / "AGENTS.md").write_text("# Instructions maintained outside Mate\n")
    before = snapshot(application)
    execute("composer.reinstall-manual", install, application)
    if snapshot(application) != before:
        raise RuntimeError("Composer refreshed initialized Mate despite auto-setup: false")


@operation("consumer.setup")
def _check_setup_and_repeat(root: Path, php: str) -> None:
    policy = root / "config/packages/dev/application.yaml"
    policy.parent.mkdir(parents=True, exist_ok=True)
    policy.write_text("parameters:\n    env(APP_CAPTURE_REQUESTS): '0'\nframework:\n    profiler:\n        collect: '%env(bool:APP_CAPTURE_REQUESTS)%'\n")
    before = snapshot(root)
    if symple_op(root, php, "setup", allowed=(0, 2))["changes"] or snapshot(root) != before:
        raise RuntimeError("Setup planning modified consumer")
    instructions = (root / "AGENTS.md").read_bytes()
    composer_state = {n: (root / n).read_bytes() for n in ("composer.json", "composer.lock")}
    installed = symple_op(root, php, "setup", "--apply", allowed=(0, 2))
    if installed["data"]["executions"] or any((root / n).read_bytes() != c for n, c in composer_state.items()):
        raise RuntimeError("setup --apply modified Composer files or ran subprocess")
    for name in SETUP_APPLY_FILES:
        if not (root / name).is_file():
            raise RuntimeError("setup --apply omitted " + name)
    _check_application_profiler(root, php, False, APP_CAPTURE_REQUESTS="0", PROFILER_COLLECT="1")
    _check_application_profiler(root, php, True, APP_CAPTURE_REQUESTS="1", PROFILER_COLLECT="0")
    policy.unlink()
    framework = root / "config/packages/framework.yaml"
    original_fw = framework.read_text()
    try:
        framework.write_text(remove_dev_profiler_policy_yaml(original_fw))
        _check_application_profiler(root, php, False)
        _check_application_profiler(root, php, True, PROFILER_COLLECT="1")
    finally:
        framework.write_text(original_fw)
    binding = json.loads((root / ".symple/mcp.json").read_text())["mcpServers"]["symple-mago"]
    if "--trust-project-code" in binding["args"] or "--write" in binding["args"]:
        raise RuntimeError("Saved Serena binding contains trust/write flags")
    if b"[extension-hosts." in (root / ".symple/mago/config.toml").read_bytes():
        raise RuntimeError("Setup activated enrichment before prepare")
    if not (root / "AGENTS.md").read_bytes().startswith(instructions) or (root / ".mcp.json").exists():
        raise RuntimeError("Setup altered AGENTS.md or wrote unselected client")
    packages = _check_consumer_versions(root)
    if "symfony/flex" in packages or ((NON_FLEX_DEBUG_PACKAGES | {"symfony/maker-bundle"}) - packages.keys()):
        raise RuntimeError("Unexpected non-Flex dev dependency state")
    if [i["package"] for i in installed["data"]["dependencies"] if not i["compatible"]]:
        raise RuntimeError("Setup reported incompatible installed dependencies")
    for pkg_name, pin in PINNED_NATIVE_VERSIONS.items():
        if packages.get(pkg_name) != pin:
            raise RuntimeError(f"Installed {pkg_name} {packages.get(pkg_name)} != pinned {pin}")

    # Repeat setup idempotence with application-owned Mate customization.
    config = root / "mate/config.php"
    with config.open("a") as stream:
        stream.write("\n// Application-owned Mate configuration.\n")
    expected_config = config.read_bytes()
    current = snapshot(root)
    repeated = symple_op(root, php, "setup", "--apply", allowed=(0, 2))
    if repeated["changes"] or snapshot(root) != current or config.read_bytes() != expected_config:
        raise RuntimeError("Repeated setup modified configured consumer")


@operation("consumer.browser-diagnostics")
def _check_browser_diagnostics(application: Path, installed: Path, php: str, mate: list[str]) -> None:
    recorder = installed / BROWSER_DIAGNOSTICS_MODULE
    path = "var/browser-diagnostics/sample-workflow/browser-diagnostics.json"
    artifact = application / path
    artifact.parent.mkdir(parents=True, exist_ok=True)
    url = "http://127.0.0.1:8765/panel?page=1"
    responses = [
        {"requestId": 1, "token": "a1b2c3", "method": "GET", "url": url, "status": 200, "turboFrame": "development-panel"},
        {"requestId": 2, "token": "d4e5f6", "method": "GET", "url": url, "status": 200, "turboFrame": None},
    ]
    request_failures = [{"requestId": 2, "method": "GET", "url": url, "turboFrame": None, "error": "net::ERR_ABORTED"}]
    page_errors = [{"name": "AbortError", "message": "signal is aborted without reason", "stack": None}]
    capture = """
import { EventEmitter } from 'node:events';
import { pathToFileURL } from 'node:url';
const [recorder, path, scenario] = process.argv.slice(1);
process.env.PROFILER_COLLECT = '1';
const { recordBrowserDiagnostics } = await import(pathToFileURL(recorder).href);
const { responses, requestFailures, pageErrors } = JSON.parse(scenario);
const context = new EventEmitter();
const requests = new Map();
await recordBrowserDiagnostics({ context, baseURL: 'http://127.0.0.1:8765' }, async () => {
    for (const r of responses) {
        const req = {
            method: () => r.method, url: () => r.url,
            headers: () => ({ 'turbo-frame': r.turboFrame }),
            failure: () => ({ errorText: requestFailures.find((f) => f.requestId === r.requestId)?.error }),
        };
        requests.set(r.requestId, req);
        context.emit('response', { headers: () => ({ 'x-debug-token': r.token }), url: req.url, request: () => req, status: () => r.status });
    }
    for (const f of requestFailures) context.emit('requestfailed', requests.get(f.requestId));
    context.emit('weberror', { error: () => ({ name: 'Error', message: 'a'.repeat(1024 * 1024) }) });
    for (const e of pageErrors) context.emit('weberror', { error: () => e });
}, { outputPath: () => path, attach: async () => {} });
"""
    execute("browser.record-diagnostics", ["node", "--input-type=module", "-e", capture, str(recorder), str(artifact),
                                           json.dumps({"responses": responses, "requestFailures": request_failures, "pageErrors": page_errors})],
            application)
    cli = json.loads(execute("symple.browser-diagnostics", [php, "vendor/bin/symple", "browser-diagnostics", path, "--format=json"], application, capture=True))
    expected_responses = [r | {"profileUri": f"symfony-profiler://profile/{r['token']}"} for r in responses]
    data = cli.get("data", {})
    if (cli.get("status") != "completed" or data.get("artifact") != path or data.get("responses") != expected_responses
            or data.get("requestFailures") != request_failures or data.get("pageErrors") != page_errors
            or data.get("dropped") != {"responses": 0, "requestFailures": 0, "pageErrors": 1}):
        raise RuntimeError("Installed CLI failed browser diagnostics correlation")
    mate_payload = json.loads(execute("mate.browser-diagnostics", [*mate, "tools:call", "symple_browser_diagnostics", f"--path={path}", "--format=json"], application, capture=True))
    if mate_payload.get("untrusted_data") != cli:
        raise RuntimeError("Mate browser diagnostics diverged from CLI")


@operation("consumer.diagnose-and-repair")
def _exercise_live_profiler_and_prepare(root: Path, php: str) -> None:
    run_cmd("symfony.make-controller", [php, "bin/console", "make:controller", "SympleAcceptanceController", "--no-interaction"], root)
    controller = root / "src/Controller/SympleAcceptanceController.php"
    if not controller.is_file():
        raise RuntimeError("Native Maker did not generate controller")
    controller.write_text(
        "<?php\nnamespace App\\Controller;\nuse Symfony\\Component\\HttpFoundation\\JsonResponse;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n"
        "final class SympleAcceptanceController {\n"
        "    public const CUSTOMIZATION = 'keep-application-value';\n"
        "    #[Route('/_symple_probe/{marker}', name: 'symple_acceptance_probe', methods: ['GET'])]\n"
        "    public function __invoke(string $marker): JsonResponse { return new JsonResponse(['marker' => $marker, 'value' => 'broken', 'custom' => self::CUSTOMIZATION]); }\n"
        "}\n"
    )
    secret_before = (root / ".env.local").read_bytes()
    run_cmd("symfony.warm-dev-cache", [php, "bin/console", "cache:warmup", "--env=dev", "--no-interaction"], root)
    run_cmd("mate.discover", [php, "vendor/bin/mate", "discover", "--no-interaction"], root)
    service = json.loads(run_cmd("mate.service-detail", [php, "vendor/bin/mate", "tools:call", "symfony-service-detail",
                                                         "--id=App\\Controller\\SympleAcceptanceController", "--format=json"], root).stdout)["untrusted_data"]
    if service.get("class") != "App\\Controller\\SympleAcceptanceController":
        raise RuntimeError("Mate did not observe compiled controller")

    with socket.socket() as reserve:
        reserve.bind(("127.0.0.1", 0))
        port = reserve.getsockname()[1]
    base = f"http://127.0.0.1:{port}"
    env = dict(os.environ, APP_ENV="dev", APP_DEBUG="1", PROFILER_COLLECT="1")
    with (root.parent / "consumer-profile-server.log").open("w") as log:
        server = subprocess.Popen(
            [php, "-d", "opcache.enable=0", "-d", "opcache.enable_cli=0", "-d", "variables_order=GPCS",
             "-S", f"127.0.0.1:{port}", "-t", "public", "public/index.php"],
            cwd=root, env=env, stdout=log, stderr=subprocess.STDOUT,
        )
        try:
            deadline = time.monotonic() + 30
            while True:
                if server.poll() is not None:
                    raise RuntimeError("Consumer HTTP server exited early")
                try:
                    with urlopen(base + "/health", timeout=1) as resp:
                        if resp.status == 200:
                            break
                except (OSError, URLError):
                    pass
                if time.monotonic() >= deadline:
                    raise RuntimeError("Consumer HTTP server did not become ready")
                time.sleep(0.1)

            def request(marker: str) -> dict:
                url = f"{base}/_symple_probe/{marker}"
                try:
                    resp = urlopen(url, timeout=15)
                except HTTPError as err:
                    resp = err
                with resp:
                    token = resp.headers.get("X-Debug-Token")
                    if resp.status != 200 or not is_lower_hex(token, 6):
                        raise RuntimeError(f"GET {url} returned HTTP {resp.status}, token={token!r}")
                    return {"url": url, "status": resp.status, "token": token, "body": json.load(resp)}

            def profile(req: dict) -> dict:
                data = json.loads(run_cmd("mate.read-profile", [php, "vendor/bin/mate", "tools:call", "symfony-profiler-get",
                                                                "--token=" + req["token"], "--format=json"], root).stdout)["untrusted_data"]
                verify_profile(req, data)
                return data

            first = request("first-" + secrets.token_hex(6))
            unrelated = request("unrelated-" + secrets.token_hex(6))
            if first["token"] == unrelated["token"]:
                raise RuntimeError("Distinct requests reused profiler token")
            first_profile, unrelated_profile = profile(first), profile(unrelated)
            try:
                verify_profile(first, unrelated_profile)
            except AssertionError:
                pass
            else:
                raise RuntimeError("Exact-request oracle accepted substituted profile")

            profiler_root = root / "var/cache/dev/profiler"
            orig_profiles = {p: hashlib.sha256(p.read_bytes()).hexdigest() for p in profiler_root.rglob("*") if p.is_file() and p.name != "index.csv"}
            prepared = symple_op(root, php, "prepare", "--trust-project-code")
            if prepared["data"].get("state") != "ready" or not prepared["data"].get("fresh"):
                raise RuntimeError("Preparation did not reach ready/fresh")
            for p, digest in orig_profiles.items():
                if not p.is_file() or hashlib.sha256(p.read_bytes()).hexdigest() != digest:
                    raise RuntimeError("Preparation mutated recorded profiler evidence")
            if profile(first) != first_profile:
                raise RuntimeError("Preparation altered exact profile")
            gen = _check_preparation_readers(root, php, fresh=True)
            with (root / ".symple/mago/.prepare.lock").open("rb") as lock:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                _check_preparation_readers(root, php, fresh=False)
            if _check_preparation_readers(root, php, fresh=True) != gen:
                raise RuntimeError("Lock check mutated generation")

            controller.write_text(controller.read_text().replace("'value' => 'broken'", "'value' => 'fixed'", 1))
            _check_preparation_readers(root, php, fresh=False)
            repaired = symple_op(root, php, "prepare", "--trust-project-code")
            if repaired["data"]["preparation_id"] == prepared["data"]["preparation_id"] or _check_preparation_readers(root, php, fresh=True) == gen:
                raise RuntimeError("Preparation reused generation after source edit")
            final = request("repaired-" + secrets.token_hex(6))
            profile(final)
            if final["body"] != {"marker": final["url"].rsplit("/", 1)[1], "value": "fixed", "custom": "keep-application-value"}:
                raise RuntimeError(f"Repaired controller returned {final['body']!r}")
            if (root / ".env.local").read_bytes() != secret_before:
                raise RuntimeError("Preparation modified .env.local")
        finally:
            server.terminate()
            try:
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=10)


def _check_detached_tools(root: Path, php: str) -> None:
    """Verify detached browser bridge (zero-network Node ESM stub) and native Mago without symple."""
    stub_dir = root / "node_modules/@playwright/test"
    stub_dir.mkdir(parents=True, exist_ok=True)
    (stub_dir / "package.json").write_text('{"name":"@playwright/test","type":"module","exports":"./index.mjs"}\n')
    (stub_dir / "index.mjs").write_text(
        "export const expect = (actual) => ({ toBe(expected) { if (actual !== expected) throw new Error(`Expected ${expected}, got ${actual}`); } });\n"
        "function makeTest(fixtures = {}) {\n"
        "  const opts = { ...fixtures };\n"
        "  const fn = (name, body) => body(opts);\n"
        "  fn.use = (overrides) => Object.assign(opts, overrides);\n"
        "  fn.extend = (defs) => makeTest({ ...opts, ...Object.fromEntries(Object.entries(defs).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v])) });\n"
        "  return fn;\n"
        "}\n"
        "export const test = makeTest();\n"
    )
    run_cmd("browser.detached-fixture", ["node", "application.spec.mjs"], root)
    shutil.rmtree(root / "node_modules")

    source = root / "src/DetachedProbe.php"
    source.write_text("<?php\ndeclare(strict_types=1);\nnamespace App;\nfinal class DetachedProbe { public function value(): int { return 'wrong'; } }\n")
    result = run_cmd("mago.detached-native", [php, "vendor/bin/mago", "analyze", "--reporting-format", "json", "--reporting-target", "stdout", "--", "src/DetachedProbe.php"],
                     root, allowed=(1,), timeout=180)
    issues = json.loads(result.stdout)["issues"]
    if not any(i.get("code") == "invalid-return-statement" and any(n.get("kind") == "Primary" and Path(n["span"]["file_id"]["name"]).name == source.name for n in i.get("annotations", [])) for i in issues):
        raise RuntimeError("Native Mago did not diagnose detached return type error")


def _check_workspace_extension(root: Path, php: str, mate: list[str]) -> None:
    fixture = ROOT / "dev/fixtures/workspace"
    composer, services = root / "composer.json", root / "config/services_extension.yaml"
    original = composer.read_bytes()
    fixture_paths = {source: root / "src" / source.name for source in fixture.glob("*.php")}
    fixture_paths[fixture / "services.yaml"] = services
    if any(os.path.lexists(target) for target in fixture_paths.values()):
        raise RuntimeError("Workspace extension fixture would overwrite an application file")
    manifest = json.loads(original)
    manifest.setdefault("extra", {})["symple"] = {"extensions": ["App\\StorefrontExtension"]}
    controller = root / "src/Controller/DevelopmentController.php"
    before = controller.read_bytes()
    try:
        for source, target in fixture_paths.items():
            shutil.copyfile(source, target)
        composer.write_text(json.dumps(manifest))
        pending = symple_op(root, php, "intel", "capabilities", allowed=(2,))["data"]
        if pending["pending_extensions"] != manifest["extra"]["symple"]["extensions"]:
            raise RuntimeError("Untrusted discovery did not report pending application code")
        active = symple_op(root, php, "intel", "capabilities", "--trust-project-code")["data"]
        history = active["adapters"]["planner:cross_layer_ast"]
        if [entry["operation"] for entry in history] != ["register", "decorate"] or history[-1]["owner"] != pending["pending_extensions"][0]:
            raise RuntimeError("The planner decorator was not attributed to the selected extension")
        impact = symple_op(root, php, "intel", "impact", "route:development_home", "--trust-project-code")["data"]
        payload = execute("mate.extension", [
            *mate, "tools:call", "symple_intel", "--action=impact", "--query=route:development_home",
            "--trustProjectCode=true", "--format=json",
        ], root, capture=True)
        if "store:shop" not in impact["nodes"] or operation_result(payload, "intel")["data"]["nodes"] != impact["nodes"]:
            raise RuntimeError("CLI and Mate did not resolve the storefront dependency")
        veto = symple_op(root, php, "refactor", "rename-route", "development_home", "new_home",
                         "--trust-project-code", "--apply", "--acknowledge-dynamic", allowed=(2,))
        if veto["data"]["conflicts"] != [{"reason": "Public storefront route."}] or controller.read_bytes() != before:
            raise RuntimeError("The planner decorator failed to protect a published route")

        probe = r"""
require 'vendor/autoload.php';
$kernel = new App\Kernel('extension', false);
$kernel->boot();
$result = $kernel->getContainer()->get('store.operations')->run('intel', [
    'project_root' => getcwd(), 'action' => 'impact', 'query' => 'route:development_home',
    'trust_project_code' => true,
]);
echo json_encode($result, JSON_THROW_ON_ERROR);
"""
        native = json.loads(execute("symfony.extension", [php, "-r", probe], root, capture=True))
        if "store:preview" not in native["data"]["nodes"] or "store:shop" in native["data"]["nodes"]:
            raise RuntimeError("The Symfony decorator did not replace the storefront source")
    finally:
        composer.write_bytes(original)
        for target in fixture_paths.values():
            target.unlink(missing_ok=True)


@operation("consumer-lifecycle")
def run_core_scenario(archive: Path, temporary: Path, revision: str) -> None:
    application = temporary / "consumer"
    manifest = create_consumer_fixture(application, revision)
    manifest_path = application / "composer.json"
    first_archive = temporary / "symple-0.0.0.tar"
    second_archive = temporary / "symple-0.0.1.tar"
    old_marker = versioned_archive(archive, first_archive, "0.0.0")
    new_marker = versioned_archive(archive, second_archive, "0.0.1")
    manifest["repositories"] = [archive_repository(first_archive)]
    manifest["config"]["vendor-dir"] = "./vendor"
    manifest["autoload"]["psr-4"]["App\\"] = "./src/"
    del manifest["require-dev"][PACKAGE_NAME]
    php = php_bin()

    manual = temporary / "manual"
    _check_manual_setup(manual, manifest, php)
    discard(manual)

    _add_autoload_markers(application, manifest)
    manifest["extra"]["ai-mate"]["skills"] = ["project-skills"]
    consumer_sources = _write_consumer_skills(application)
    manifest_path.write_text(json.dumps(manifest, indent=4) + "\n")
    custom_instructions = "# Consumer instructions\n\nAdoption history belongs to this application.\n"
    instructions_path = application / "AGENTS.md"
    instructions_path.write_text(custom_instructions)
    (application / "CLAUDE.md").write_text("# Application conventions\n\nKeep panel layout.\n")

    _check_automatic_hooks("composer.require", ["require", "--dev", f"{PACKAGE_NAME}:0.0.*"], application)
    installed = application / "vendor" / PACKAGE_NAME
    if installed.is_symlink() or not installed.is_dir():
        raise RuntimeError("Consumer must install archive, not symlink")
    _check_automatic_setup(application, php)
    _check_consumer_versions(application)
    execute("mago.help", ["vendor/bin/symple-mago", "--help"], application)
    mate = [php, "vendor/bin/mate"]
    _, managed, _ = instruction_sections(instructions_path.read_text())
    if "mate/AGENT_INSTRUCTIONS.md" not in managed or old_marker not in (application / "mate/AGENT_INSTRUCTIONS.md").read_text():
        raise RuntimeError("Composer did not publish archive instructions")
    _check_mate_tools(application, mate)
    _check_workspace_extension(application, php, mate)
    _check_mate_application(application, mate, "vendor", "vendor/bin")
    _check_skills(application, php, consumer_sources, old_marker)

    (application / "mate/extensions.php").unlink()
    _check_automatic_hooks("composer.reinstall", ["install"], application)
    _check_mate_application(application, mate, "vendor", "vendor/bin")
    _check_setup_and_repeat(application, php)
    _check_browser_diagnostics(application, installed, php, mate)

    # Archive update 0.0.0 -> 0.0.1
    with operation("consumer.update"):
        execute("mate.override-skill", [*mate, "skills:override", "system-information", "--no-interaction"], application)
        override = application / "mate/skills/system-information/SKILL.md"
        custom_skill = override.read_bytes() + b"\nUse this application's system checks.\n"
        override.write_bytes(custom_skill)
        roots = {instructions_path: "AI_MATE_INSTRUCTIONS", application / "CLAUDE.md": "AI_MATE_AGENTS_IMPORT"}
        custom_parts = {path: consumer_instruction_parts(path.read_text(), block) for path, block in roots.items()}
        panel = application / "templates/panel.html.twig"
        panel_bytes = panel.read_bytes()
        m = json.loads(manifest_path.read_text())
        m["repositories"][0] = archive_repository(second_archive)
        manifest_path.write_text(json.dumps(m, indent=4) + "\n")
        _check_automatic_hooks("composer.update", ["update", PACKAGE_NAME], application)
        _check_consumer_versions(application)
        _check_skills(application, php, consumer_sources, new_marker)
        guidance = (application / "mate/AGENT_INSTRUCTIONS.md").read_text()
        if new_marker not in guidance or old_marker in guidance:
            raise RuntimeError("Archive update failed to refresh guidance")
        for path, block in roots.items():
            if consumer_instruction_parts(path.read_text(), block) != custom_parts[path]:
                raise RuntimeError(f"Archive update altered application instructions in {path.name}")
        if override.read_bytes() != custom_skill or panel.read_bytes() != panel_bytes:
            raise RuntimeError("Archive update altered the application skill override or panel")
        _render_pages(application, php, "dev", PANEL_PAGE)

    _exercise_live_profiler_and_prepare(application, php)

    with operation("consumer.production"):
        execute("composer.install-no-dev", [*composer_command(), "install", "--no-dev", *COMPOSER_OPTS], application)
        prod_pkgs = _check_consumer_versions(application, production=True).keys()
        if ((NON_FLEX_DEBUG_PACKAGES | {PACKAGE_NAME, *MATE_PACKAGES}) & prod_pkgs) or installed.exists():
            raise RuntimeError("Dev tools remain after --no-dev")
        execute("symfony.clear-prod-cache", [php, "bin/console", "cache:clear", "--env=prod", "--no-debug", "--no-interaction"], application)
        _render_pages(application, php, "prod", FIXTURE_PAGES | PANEL_PAGE)

    _check_automatic_hooks("composer.restore-dev", ["install"], application)
    with operation("consumer.remove"):
        execute("composer.retain-app-tools", [*composer_command(), "require", "--dev", "symfony/ai-mate",
                                              "symfony/ai-symfony-mate-extension", "symfony/maker-bundle", "carthage-software/mago",
                                              "--no-interaction", "--no-progress"], application)
        client = application / ".mcp.json"
        neighbor = {"mcpServers": {"application": {"command": "project-service", "args": ["serve"]}}}
        client.write_text(json.dumps(neighbor))
        symple_op(application, php, "setup", "--apply", "--client=claude", allowed=(0, 2))
        spec = application / "application.spec.mjs"
        spec.write_text(
            "import { test as base, expect } from './.symple/browser.mjs';\n"
            "const test = base.extend({ localSetting: [null, { option: true }] });\n"
            "test.use({ localSetting: 'application value' });\n"
            "test('detached fixture', ({ localSetting }) => { expect(localSetting).toBe('application value'); });\n"
        )
        symple_op(application, php, "detach", "--apply")
        if json.loads(client.read_text()) != neighbor or symple_op(application, php, "detach", "--apply")["changes"]:
            raise RuntimeError("Detach did not preserve neighbor or was not idempotent")
        execute("composer.remove", [*composer_command(), "remove", "--dev", PACKAGE_NAME, "--no-interaction", "--no-progress"], application)
        for gone in (f"vendor/{PACKAGE_NAME}", "vendor/bin/symple", "vendor/bin/symple-mago"):
            if os.path.lexists(application / gone):
                raise RuntimeError(f"Removal left {gone}")
        tools = json.loads(execute("mate.tools-list", [*mate, "tools:list", "--format=json"], application, capture=True))["tools"]
        if "symfony-service-detail" not in tools or any(n.startswith("symple_") for n in tools):
            raise RuntimeError("Remaining Mate lost Symfony tools or kept symple tools")
        _check_detached_tools(application, php)
        execute("symfony.clear-dev-cache", [php, "bin/console", "cache:clear", "--env=dev", "--no-debug", "--no-interaction"], application)
        _render_pages(application, php, "dev", PANEL_PAGE)
    print("Core lifecycle: opt-out, install handoff, update, profiler/prepare, no-dev, detach & removal passed.")


@operation("consumer.providers-only")
def run_providers_only_scenario(archive: Path, temporary: Path, revision: str, target: str) -> None:
    """Single-install consumer prepared exclusively for Docker Mago/Serena provider checks."""
    application = temporary / "provider-consumer"
    manifest = create_consumer_fixture(application, revision)
    manifest["repositories"] = [archive_repository(archive, version=target)]
    manifest["require-dev"][PACKAGE_NAME] = target
    (application / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
    php = php_bin()
    execute("composer.install-providers", [*composer_command(), "install", *COMPOSER_OPTS], application)
    _check_consumer_versions(application)
    symple_op(application, php, "setup", "--apply", allowed=(0, 2))
    run_cmd("symfony.warm-dev-cache", [php, "bin/console", "cache:warmup", "--env=dev", "--no-interaction"], application)
    execute(
        "provider.check",
        [sys.executable, str(ROOT / "dev/check-mago.py"), "--application", str(application),
         "--launcher", str(application / "vendor/bin/symple-mago")],
        ROOT,
    )


def _check_production_clone(root: Path, php: str, composer: list[str], excluded: set[str], suffix: str) -> Path:
    prod = root.with_name(root.name + "-" + suffix)
    shutil.copytree(root, prod, ignore=shutil.ignore_patterns("vendor", "var"))
    run_cmd("composer.install-no-dev", [*composer, "install", "--no-dev", *COMPOSER_OPTS], prod, timeout=600,
            env={**os.environ, "APP_ENV": "prod", "APP_DEBUG": "0"})
    installed = _check_consumer_versions(prod, production=True).keys()
    if unexpected := excluded & installed:
        raise RuntimeError("Cold production install kept dev tools: " + ", ".join(sorted(unexpected)))
    run_cmd("symfony.prod-about", [php, "bin/console", "about", "--env=prod", "--no-debug", "--no-interaction"], prod)
    return prod


def _create_flex_project(root: Path, composer: list[str], candidate: dict) -> dict:
    # Bootstrap Flex first so its Symfony version filter also applies to transitive components.
    run_cmd("composer.create-skeleton", [*composer, "create-project", f"symfony/skeleton:{_SYMFONY_MINOR}.*@dev",
                                         root.name, *COMPOSER_OPTS], root.parent, timeout=600)
    project = json.loads((root / "composer.json").read_text())
    project["repositories"] = [candidate]
    return project


@operation("consumer.fresh-install")
def run_fresh_scenario(root: Path, candidate: dict, revision: str) -> None:
    php, composer = php_bin(), composer_command()
    site = json.loads(execute("git.install-guide", ["git", "show", f"{revision}:website/site.json"], ROOT, capture=True))
    project = _create_flex_project(root, composer, candidate)
    manifest = root / "composer.json"
    manifest.write_text(json.dumps(project, indent=4) + "\n")
    pkg = candidate["package"]
    for step in site["install"]["command"].split(" && "):
        args = shlex.split(step)
        args = [f"{pkg['name']}:{pkg['version']}" if arg == pkg["name"] else arg for arg in args]
        run_cmd("composer.fresh-" + args[1], [*composer, "--no-interaction", *args[1:]], root, timeout=600)
    installed = json.loads(manifest.read_text())
    for key in ("minimum-stability", "prefer-stable"):
        if installed.get(key) != project.get(key):
            raise RuntimeError(f"Fresh install changed the skeleton's {key} setting")
    lock = json.loads((root / "composer.lock").read_text())
    dev = {r["name"]: r for r in lock["packages-dev"]}
    if dev.get(pkg["name"], {}).get("dist", {}).get("url") != pkg["dist"]["url"]:
        raise RuntimeError("Fresh install did not lock candidate archive")
    _check_automatic_setup(root, php)
    _check_consumer_versions(root)
    prod = _check_production_clone(root, php, composer, set(dev), "production")
    for task in (["cache:warmup"], ["lint:container"], ["lint:twig", "templates"]):
        run_cmd("symfony.prod-" + task[0], [php, "bin/console", *task, "--env=prod", "--no-debug"], prod)
    discard(prod)
    print("Fresh Flex skeleton: published install command + cold production checks passed.")


@operation("consumer.custom-composer-paths")
def run_paths_scenario(parent: Path, candidate: dict, revision: str) -> None:
    """Relocated vendor-dir/bin-dir + occupied commands (6-way symlink matrix covered in ComposerPluginTest)."""
    parent.mkdir()
    php, composer = php_bin(), composer_command()
    pkg_spec = f"{PACKAGE_NAME}:{candidate['package']['version']}"
    config = {"vendor-dir": _REL_VENDOR, "bin-dir": _REL_BIN, "allow-plugins": {
        PACKAGE_NAME: True, "carthage-software/mago": True, "symfony/ai-mate-composer-plugin": True, "symfony/runtime": True,
    }}
    fixture = f"{revision}:{FIXTURE.relative_to(ROOT).as_posix()}/composer.json"
    runtime = json.loads(execute("git.fixture-manifest", ["git", "show", fixture], ROOT, capture=True))["require"]
    manifest = {"name": "consumer/custom-paths", "type": "project", "config": config, "require": runtime,
                "repositories": [candidate], "minimum-stability": "dev", "prefer-stable": True}

    # 1. Explicit opt-out creates neither vendor link nor Symple/Mate files.
    manual = parent / "manual"
    manual.mkdir()
    (manual / "composer.json").write_text(json.dumps(manifest | {"extra": {"symple": {"auto-setup": False}}}, indent=4) + "\n")
    (manual / "AGENTS.md").write_text("# Owned\n")
    run_cmd("composer.require-manual", [*composer, "require", "--dev", pkg_spec, *COMPOSER_OPTS], manual, timeout=600)
    _check_consumer_versions(manual, vendor=_REL_VENDOR)
    if any(os.path.lexists(manual / f) for f in ("vendor", ".symple", "mate", "mago.toml")):
        raise RuntimeError("auto-setup: false created files on relocated install")

    # 2. Relocated install, link restoration, occupied bin/mate & bin/symple-mate preservation, detach & remove.
    root = parent / "relocated"
    root.mkdir()
    (root / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
    (root / "AGENTS.md").write_text("# Owned\n")
    occupied_mate = root / _REL_BIN / "mate"
    occupied_symple_mate = root / _REL_BIN / "symple-mate"
    occupied_mate.parent.mkdir(parents=True)
    occupied_mate.write_text("application-owned-mate-file")
    occupied_symple_mate.write_text("application-owned-symple-mate-file")
    mate_stat = occupied_mate.lstat()
    sm_stat = occupied_symple_mate.lstat()
    run_cmd("composer.require-relocated", [*composer, "require", "--dev", pkg_spec, *COMPOSER_OPTS], root, timeout=600)
    if (not os.path.samestat(mate_stat, occupied_mate.lstat()) or occupied_mate.read_text() != "application-owned-mate-file"
            or not os.path.samestat(sm_stat, occupied_symple_mate.lstat()) or occupied_symple_mate.read_text() != "application-owned-symple-mate-file"):
        raise RuntimeError("Relocated install overwrote occupied bin/mate or bin/symple-mate")
    alias = root / "vendor"
    if not alias.is_symlink() or not alias.samefile(root / _REL_VENDOR):
        raise RuntimeError("Relocated install did not create compatibility vendor link")
    _check_consumer_versions(root, vendor=_REL_VENDOR)
    _check_mate_application(root.resolve(), [php, _REL_BIN + "/symple", "mate"], _REL_VENDOR, _REL_BIN)
    if _REL_BIN + "/symple mate tools:list" not in (root / "mate/AGENT_INSTRUCTIONS.md").read_text():
        raise RuntimeError("Relocated guide points to wrong executable")
    alias.unlink()
    run_cmd("composer.reinstall-relocated", [*composer, "install", *COMPOSER_OPTS], root)
    if not alias.is_symlink() or not alias.samefile(root / _REL_VENDOR):
        raise RuntimeError("Reinstall did not restore compatibility link")
    symple_op(root, php, "detach", "--apply", bin_path=_REL_BIN + "/symple", allowed=(0, 2))
    if os.path.lexists(alias):
        raise RuntimeError("Detach did not remove owned compatibility link")
    run_cmd("composer.remove-relocated", [*composer, "remove", "--dev", PACKAGE_NAME, "--no-interaction", "--no-progress"], root)
    if os.path.lexists(alias) or not occupied_symple_mate.is_file() or occupied_symple_mate.read_text() != "application-owned-symple-mate-file":
        raise RuntimeError("Removal left vendor link or altered occupied bin/symple-mate")
    print("Relocated paths: opt-out, custom vendor/bin, occupied bin/mate, detach & removal passed.")


@operation("consumer.flex-debug-pack")
def run_flex_scenario(root: Path, candidate: dict) -> None:
    php, composer = php_bin(), composer_command()
    manifest = _create_flex_project(root, composer, candidate)
    manifest["config"]["allow-plugins"].update({
        "carthage-software/mago": True, "symfony/ai-mate-composer-plugin": True, PACKAGE_NAME: True,
    })
    manifest["extra"]["symple"] = {"auto-setup": True}
    (root / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
    owned = root / "config/packages/twig.yaml"
    owned_bytes = b"parameters:\n    app.consumer_policy: 'owned'\n"
    owned.write_bytes(owned_bytes)
    run_cmd("composer.require-symple", [*composer, "require", "--dev", f"{PACKAGE_NAME}:{candidate['package']['version']}", *COMPOSER_OPTS], root, timeout=600)

    _check_consumer_versions(root)
    call = run_cmd("mate.first-inspect", [php, "vendor/bin/mate", "tools:call", "symple_project", "--format=json"], root)
    if operation_result(call.stdout, "inspect").get("status") != "completed":
        raise RuntimeError("Flex install did not expose symple_project via Mate")

    # Pack manifest alignment check against live resolved packs.
    lock = json.loads((root / "composer.lock").read_text())
    resolved = {p["name"]: p for p in lock["packages"] + lock["packages-dev"]}
    for pack_name in ("symfony/debug-pack", "symfony/profiler-pack"):
        res_pkg = resolved[pack_name]
        bundled = json.loads((root / "vendor" / PACKAGE_NAME / "resources/symfony/packs" / pack_name.split("/")[1] / "composer.json").read_text())
        for field in ("name", "type", "require", "require-dev"):
            if bundled.get(field) != res_pkg.get(field):
                raise RuntimeError(f"Bundled {pack_name} differs from resolved {res_pkg['version']} in {field}")

    tools = {"symfony/debug-bundle", "symfony/monolog-bundle", "symfony/web-profiler-bundle", "symfony/stopwatch",
             PACKAGE_NAME, "symfony/maker-bundle", *MATE_PACKAGES,
             "carthage-software/mago", "byte-kitsune/mago-symfony-wiring"}
    discard(_check_production_clone(root, php, composer, tools, "production"))

    live = symple_op(root, php, "environment", "--probe", "--trust-project-code", allowed=(0, 2))["data"]["capabilities"]
    if live["debug"]["observed"] != "command_available" or live["profiler"]["observed"] != "service_available":
        raise RuntimeError(f"Flex live probe failed: {live}")

    # Real dump() + monolog-search capture.
    probe_ctrl = root / "src/Controller/DebugProbe.php"
    probe_ctrl.parent.mkdir(parents=True, exist_ok=True)
    probe_ctrl.write_text(
        "<?php\nnamespace App\\Controller;\nuse Psr\\Log\\LoggerInterface;\nuse Symfony\\Component\\HttpFoundation\\Response;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n"
        "final class DebugProbe { #[Route('/debug-probe/{marker}', methods: ['GET'])] public function __invoke(string $marker, LoggerInterface $logger): Response { dump($marker); $logger->info('Flex debug probe '.$marker, ['probe_id' => $marker]); return new Response($marker); } }\n"
    )
    marker = "probe-" + secrets.token_hex(6)
    run_cmd("symfony.flex-debug-profile", [php, "-r",
        "require 'vendor/autoload.php'; (new Symfony\\Component\\Dotenv\\Dotenv())->bootEnv('.env'); "
        "$k = new App\\Kernel('dev', true); $r = Symfony\\Component\\HttpFoundation\\Request::create('/debug-probe/'.$argv[1]); "
        "$res = $k->handle($r); $k->terminate($r, $res); "
        "$p = $k->getContainer()->get('profiler')->loadProfileFromResponse($res); "
        "foreach ($p->getCollector('dump')->getDumps('html') as $d) { if (str_contains($d['data'], $argv[1])) exit(0); } exit(1);",
        marker], root)
    entries = json.loads(run_cmd("mate.flex-monolog-search", [php, "vendor/bin/mate", "tools:call", "monolog-search",
                                                               "--term=" + marker, "--environment=dev", "--channel=app", "--level=INFO", "--format=json"], root).stdout)["untrusted_data"]["entries"]
    if not any(e["message"] == f"Flex debug probe {marker}" for e in entries):
        raise RuntimeError("Mate monolog-search missed Flex log record")

    # Promote monolog to runtime, verify cold prod boot with monolog, then remove symple preserving owned twig.yaml.
    run_cmd("composer.promote-monolog", [*composer, "require", "symfony/monolog-bundle", *COMPOSER_OPTS], root, timeout=600)
    prod_mono = _check_production_clone(root, php, composer, tools - {"symfony/monolog-bundle"}, "with-monolog")
    if not json.loads(run_cmd("symfony.promoted-monolog", [php, "bin/console", "debug:config", "monolog", "--format=json", "--env=prod", "--no-debug"], prod_mono).stdout)["monolog"]["handlers"]:
        raise RuntimeError("Promoted Monolog handlers missing in prod")
    discard(prod_mono)
    run_cmd("composer.remove-flex-symple", [*composer, "remove", "--dev", PACKAGE_NAME, "--no-interaction", "--no-progress"], root, timeout=600)
    if not owned.is_file() or owned.read_bytes() != owned_bytes:
        raise RuntimeError("Flex removal altered consumer-owned config/packages/twig.yaml")
    print("Flex consumer: packs, live probe, dump+monolog capture, Monolog promotion & clean removal passed.")
