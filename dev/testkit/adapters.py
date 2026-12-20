"""Concrete adapters implementing dev/testkit/ports.py across replay, Python domain, CLI, and Serena."""
from __future__ import annotations

import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
from typing import Any

REPO_ROOT = Path(__file__).resolve().parents[2]
DOMAIN_SRC = REPO_ROOT / "resources/mago/serena/domain/src"
if str(DOMAIN_SRC) not in sys.path:
    sys.path.insert(0, str(DOMAIN_SRC))

from testkit.contracts import observation_from_probe
from testkit.ports import BindingObservation


class ControlledReplayBindingAdapter:
    """Fast in-memory peer implementing both BindingLookupPort and WorkspaceControlPort.

    Supports exact healthy behavior AND deliberate fault-injection modes so tests
    can calibrate assertion sensitivity without Docker, MCP, or subprocesses.
    """

    def __init__(self, *, fault_mode: str | None = None, name: str = "controlled_replay"):
        self._name = name
        self._fault_mode = fault_mode
        self._configured: dict[str, str] = {}
        self._prepared: dict[str, str] = {}
        self._generation_counter = 0
        self._generation: str = ""
        self._fresh = False

    @property
    def name(self) -> str:
        return self._name

    def set_binding(self, interface_id: str, concrete_class: str) -> None:
        self._configured[interface_id] = concrete_class
        if self._prepared:
            self._fresh = False

    def configured_binding(self, interface_id: str) -> str:
        return self._configured[interface_id]

    def prepare(self) -> str:
        self._prepared = dict(self._configured)
        if self._fault_mode == "reused_generation" and self._generation:
            self._fresh = True
            return self._generation
        self._generation_counter += 1
        digest = hashlib.sha256(f"gen-{self._generation_counter}-{sorted(self._prepared.items())}".encode()).hexdigest()
        self._generation = digest
        self._fresh = True
        return self._generation

    def resolve_binding(self, interface_id: str) -> BindingObservation:
        if not self._fresh:
            if self._fault_mode == "stale_success_with_generation":
                cls = self._prepared.get(interface_id)
                return BindingObservation(
                    raised=False,
                    resolved_class=cls,
                    found=True,
                    complete=True,
                    preparation_generation=self._generation,
                    raw={
                        "found": True,
                        "complete": True,
                        "preparation_generation": self._generation,
                        "resolved_class": cls,
                    },
                    adapter=self._name,
                )
            if self._fault_mode == "stale_success_without_generation":
                cls = self._prepared.get(interface_id)
                return BindingObservation(
                    raised=False,
                    resolved_class=cls,
                    found=True,
                    complete=True,
                    preparation_generation=None,
                    raw={"found": True, "complete": True, "resolved_class": cls},
                    adapter=self._name,
                )
            if self._fault_mode == "unrelated_transport_error":
                return BindingObservation(
                    raised=True,
                    exception_type="RuntimeError",
                    error="RuntimeError: connection reset by peer",
                    adapter=self._name,
                )
            return BindingObservation(
                raised=True,
                exception_type="IncompleteAnalysisError",
                error="IncompleteAnalysisError: Symfony preparation is stale; run symple prepare.",
                adapter=self._name,
            )

        cls = self._prepared.get(interface_id)
        return BindingObservation(
            raised=False,
            resolved_class=cls,
            found=cls is not None,
            complete=True,
            preparation_generation=self._generation,
            raw={
                "found": cls is not None,
                "complete": True,
                "preparation_generation": self._generation,
                "resolved_class": cls,
            },
            adapter=self._name,
        )


class PreparedFixtureWorkspaceControl:
    """Real filesystem + PHP PreparationSnapshot WorkspaceControlPort for PHP CLI and Python domain adapters."""

    def __init__(self, root: Path, *, php_binary: str | None = None):
        self.root = root.resolve()
        self.php_binary = php_binary or shutil.which("php") or "php"
        self._bindings: dict[str, str] = {}
        self._prepare_count = 0
        self._bootstrap_workspace()

    def _bootstrap_workspace(self) -> None:
        self.root.mkdir(parents=True, exist_ok=True)
        helper = r"""
require $argv[1] . '/vendor/autoload.php';
$root = $argv[2];
(new Minspec\Symple\Tests\Support\PreparedWorkspaceFixture($root))
    ->writeBaseSkeleton('acme/stale-binding-adapter');
"""
        self._run_php(helper, str(self.root))

    def _run_php(self, code: str, *args: str) -> str:
        proc = subprocess.run(
            [self.php_binary, "-r", code, "--", str(REPO_ROOT), *args],
            cwd=REPO_ROOT,
            capture_output=True,
            text=True,
            timeout=60,
            check=False,
        )
        if proc.returncode != 0:
            raise RuntimeError(f"PHP fixture helper failed ({proc.returncode}): {proc.stderr}\n{proc.stdout}")
        return proc.stdout

    def set_binding(self, interface_id: str, concrete_class: str) -> None:
        self._bindings[interface_id] = concrete_class
        cfg_dir = self.root / "config"
        cfg_dir.mkdir(parents=True, exist_ok=True)
        lines = ["services:"]
        for iface, concrete in sorted(self._bindings.items()):
            lines.append(f"  '{iface}': '@{concrete}'")
        (cfg_dir / "services.yaml").write_text("\n".join(lines) + "\n", encoding="utf-8")

    def configured_binding(self, interface_id: str) -> str:
        from conf_graph import load_yaml_file

        doc = load_yaml_file(self.root / "config/services.yaml")
        raw = str(doc["services"][interface_id])
        return raw.lstrip("@")

    def prepare(self) -> str:
        self._prepare_count += 1
        definitions: dict[str, Any] = {}
        aliases: dict[str, str] = {}
        for iface, concrete in sorted(self._bindings.items()):
            definitions[concrete] = {"class": concrete, "arguments": [], "tags": []}
            aliases[iface] = concrete
        prep_id = f"{self._prepare_count:032x}"
        helper = r"""
require $argv[1] . '/vendor/autoload.php';
$root = $argv[2];
$container = json_decode($argv[3], true, 64, JSON_THROW_ON_ERROR);
$prepId = $argv[4];
$fixture = new Minspec\Symple\Tests\Support\PreparedWorkspaceFixture($root);
$fixture->publishPrepared(
    container: $container,
    publishGraph: true,
    preparationId: $prepId,
);
"""
        self._run_php(helper, str(self.root), json.dumps({"definitions": definitions, "aliases": aliases}), prep_id)
        verifier = REPO_ROOT / "resources/mago/serena/verify-preparation.php"
        verify = subprocess.run(
            [self.php_binary, "-n", str(verifier), str(self.root)],
            cwd=REPO_ROOT,
            capture_output=True,
            text=True,
            timeout=30,
            check=True,
        )
        return str(json.loads(verify.stdout)["generation"])


class PythonDomainBindingAdapter:
    """Real adapter executing `symple_php_domain.symfony.resolve_service` + verify-preparation.php."""

    def __init__(self, root: Path, *, php_binary: str | None = None):
        self.root = root.resolve()
        self.php_binary = php_binary or shutil.which("php") or "php"
        self.verifier = REPO_ROOT / "resources/mago/serena/verify-preparation.php"

    @property
    def name(self) -> str:
        return "python_domain"

    def resolve_binding(self, interface_id: str) -> BindingObservation:
        from symple_php_domain.container import resolve_service_binding

        try:
            report = resolve_service_binding(
                self.root,
                interface_id,
                trust_project_code=True,
                php_binary=self.php_binary,
                verifier=self.verifier,
            )
            return BindingObservation(
                raised=False,
                resolved_class=report.resolved_class,
                found=bool(report.found),
                complete=bool(report.complete),
                preparation_generation=report.preparation_generation,
                raw=report.to_dict(),
                adapter=self.name,
            )
        except Exception as exc:  # noqa: BLE001
            return BindingObservation(
                raised=True,
                exception_type=type(exc).__name__,
                error=str(exc),
                raw={"error": str(exc)},
                adapter=self.name,
            )


class PhpCliBindingAdapter:
    """Real adapter executing `bin/symple resolve-service --format=json` against a fixture workspace."""

    def __init__(self, root: Path, *, php_binary: str | None = None):
        self.root = root.resolve()
        self.php_binary = php_binary or shutil.which("php") or "php"
        self.symple_bin = REPO_ROOT / "bin/symple"

    @property
    def name(self) -> str:
        return "php_cli"

    def resolve_binding(self, interface_id: str) -> BindingObservation:
        proc = subprocess.run(
            [
                self.php_binary,
                str(self.symple_bin),
                "resolve-service",
                interface_id,
                "--project-root",
                str(self.root),
                "--format=json",
            ],
            cwd=REPO_ROOT,
            capture_output=True,
            text=True,
            timeout=30,
            check=False,
        )
        try:
            envelope = json.loads(proc.stdout)
        except json.JSONDecodeError:
            return BindingObservation(
                raised=True,
                exception_type="CliDecodeError",
                error=proc.stderr or proc.stdout,
                raw=proc.stdout,
                adapter=self.name,
            )

        data = envelope.get("data") if isinstance(envelope.get("data"), dict) else {}
        status = envelope.get("status")
        if proc.returncode != 0 or status != "completed":
            reason = str(envelope.get("summary") or data.get("reason") or proc.stderr or status)
            return BindingObservation(
                raised=True,
                exception_type="CliIncompleteStatus",
                error=reason,
                raw=envelope,
                adapter=self.name,
            )

        return BindingObservation(
            raised=False,
            resolved_class=data.get("resolved_class"),
            found=bool(data.get("found")),
            complete=bool(data.get("complete")),
            preparation_generation=data.get("preparation_generation"),
            raw=envelope,
            adapter=self.name,
        )


def serena_probe_to_observation(probe_outcome: dict[str, Any]) -> BindingObservation:
    """Adapt a Serena REPL `_probe_repl_expression` capture into BindingObservation."""
    return observation_from_probe(probe_outcome, adapter="serena_repl")
