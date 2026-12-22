"""Unit tests for fail-closed CI lane selection (tools/ci-changes.py) and CI gate wiring."""
from __future__ import annotations

import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT / "dev") not in sys.path:
    sys.path.insert(0, str(ROOT / "dev"))

from conf_graph import load_config_graph, load_yaml_file  # noqa: E402

SPEC = importlib.util.spec_from_file_location("ci_changes", ROOT / "tools/ci-changes.py")
assert SPEC and SPEC.loader
ci_changes = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(ci_changes)


def _git(repo: Path, *args: str) -> str:
    return subprocess.check_output(["git", *args], cwd=repo, stderr=subprocess.PIPE, text=True).strip()


def _init_repo(repo: Path, *, object_format: str = "sha1") -> None:
    _git(repo, "init", "-b", "main", f"--object-format={object_format}")
    _git(repo, "config", "user.name", "Test Author")
    _git(repo, "config", "user.email", "test@example.invalid")


def _commit_file(repo: Path, relative: str, content: str, message: str) -> str:
    target = repo / relative
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(content, encoding="utf-8")
    _git(repo, "add", relative)
    _git(repo, "commit", "-m", message)
    return _git(repo, "rev-parse", "HEAD")


class CiChangesClassificationTest(unittest.TestCase):
    def test_pure_repo_docs_pr_skips_archive_consumer_and_providers(self) -> None:
        for path in sorted(ci_changes.REPO_DOCS_ONLY_PATHS):
            with self.subTest(path=path):
                decision = ci_changes.classify_paths([path], event_name="pull_request")
                self.assertEqual(
                    {"verify": True, "archive_consumer": False, "providers": False, "arm64_recipe": False, "classification": "repo-docs-only"},
                    {k: decision[k] for k in ("verify", "archive_consumer", "providers", "arm64_recipe", "classification")},
                )

        normalized = ci_changes.classify_paths(["./AGENTS.md", "./docs/repository-gates.md"], event_name="pull_request")
        self.assertEqual("repo-docs-only", normalized["classification"])
        self.assertFalse(normalized["archive_consumer"])

    def test_shipped_code_docs_config_tools_dev_tests_and_ci_run_full_lanes(self) -> None:
        for path in (
            "src/Config.php", "bin/symple", "config/services.php", "resources/mago/Dockerfile",
            "skills/symple-setup/SKILL.md", "composer.json", "composer.lock", "README.md",
            "OPERATIONS.md", "INSTRUCTIONS.md", "CHANGELOG.md", "docs/CONFIGURATION.md",
            "tools/ci-changes.py", "tools/check-package.py", "tools/verify.py", "dev/run.py",
            "tests/ConfigTest.php", ".gitattributes", ".github/workflows/ci.yml",
            ".github/workflows/mago-providers.yml", "scripts/check_attribution.py",
        ):
            with self.subTest(path=path):
                decision = ci_changes.classify_paths([path], event_name="pull_request")
                self.assertTrue(decision["verify"])
                self.assertTrue(decision["archive_consumer"])
                self.assertEqual("full", decision["classification"])

        mixed = ci_changes.classify_paths(["AGENTS.md", "src/Config.php"], event_name="pull_request")
        self.assertEqual("full", mixed["classification"])
        self.assertTrue(mixed["archive_consumer"])
        self.assertTrue(mixed["providers"])
        self.assertFalse(mixed["arm64_recipe"])

        recipe = ci_changes.classify_paths(["resources/mago/Dockerfile"], event_name="pull_request")
        self.assertTrue(recipe["providers"])
        self.assertTrue(recipe["arm64_recipe"])

    def test_classification_examples_from_config_graph_match(self) -> None:
        examples = load_config_graph(ROOT).ref("conf.ci.lanes#classification_examples")
        self.assertGreaterEqual(len(examples), 4)
        for example in examples:
            with self.subTest(example=example["id"]):
                decision = ci_changes.classify_paths(example["paths"], event_name=example["event"])
                expected = example["expected"]
                for key in ("classification", "verify", "archive_consumer", "providers"):
                    self.assertEqual(expected[key], decision[key], f"{example['id']} field {key}: {decision}")
                self.assertIn(expected["reason_contains"], str(decision["reason"]))
                self.assertIn(expected["providers_reason_contains"], str(decision["providers_reason"]))

    def test_mago_providers_workflow_paths_match_config_graph(self) -> None:
        workflow_path = ROOT / ".github/workflows/mago-providers.yml"
        configured_paths = list(load_config_graph(ROOT).ref("conf.ci.lanes#provider_trigger_paths"))
        for mode in ("default", "fallback_no_pyyaml"):
            with self.subTest(loader=mode):
                if mode == "fallback_no_pyyaml":
                    with patch.dict(sys.modules, {"yaml": None}):
                        workflow = load_yaml_file(workflow_path)
                else:
                    workflow = load_yaml_file(workflow_path)
                on_section = workflow.get("on") if "on" in workflow else workflow.get(True)
                self.assertEqual(configured_paths, list(on_section["pull_request"]["paths"]))
                self.assertEqual(configured_paths, list(on_section["push"]["paths"]))

    def test_unknown_unsafe_and_non_pr_events_fail_closed(self) -> None:
        for paths in (["docs/unknown.md"], ["UNKNOWN"]):
            with self.subTest(paths=paths):
                decision = ci_changes.classify_paths(paths, event_name="pull_request")
                self.assertTrue(decision["verify"] and decision["archive_consumer"])
                self.assertFalse(decision["providers"])
                self.assertEqual("full", decision["classification"])
        for paths in ([], None, ["../AGENTS.md"], ["/AGENTS.md"], ["AGENTS.md\n"], [""]):
            with self.subTest(paths=paths):
                decision = ci_changes.classify_paths(paths, event_name="pull_request")
                self.assertTrue(decision["verify"] and decision["archive_consumer"] and decision["providers"])
                self.assertEqual("full", decision["classification"])
        for event in ("push", "workflow_dispatch", "schedule", ""):
            with self.subTest(event=event):
                decision = ci_changes.classify_paths(["AGENTS.md"], event_name=event)
                self.assertTrue(decision["verify"] and decision["archive_consumer"] and decision["providers"] and decision["arm64_recipe"])

    def test_git_diff_handles_docs_only_renames_sha256_and_bad_refs(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp) / "sha1"
            repo.mkdir()
            _init_repo(repo)
            base = _commit_file(repo, "src/App.php", "identical content for rename test\n", "init")
            _git(repo, "checkout", "-b", "docs/only")
            head = _commit_file(repo, "AGENTS.md", "# Docs\n", "docs")
            _git(repo, "checkout", "main")
            moved_base = _commit_file(repo, "src/App.php", "updated main\n", "main")
            self.assertEqual("repo-docs-only", ci_changes.classify_git("pull_request", moved_base, head, repo=repo)["classification"])
            self.assertEqual("full", ci_changes.classify_git("pull_request", base, base, repo=repo)["classification"])

            _git(repo, "checkout", "-b", "rename/check", base)
            _git(repo, "mv", "src/App.php", "AGENTS.md")
            _git(repo, "commit", "-m", "rename code to doc")
            rename_head = _git(repo, "rev-parse", "HEAD")
            self.assertEqual("full", ci_changes.classify_git("pull_request", base, rename_head, repo=repo)["classification"])

            repo256 = Path(tmp) / "sha256"
            repo256.mkdir()
            _init_repo(repo256, object_format="sha256")
            b256 = _commit_file(repo256, "AGENTS.md", "v1\n", "init")
            self.assertEqual(64, len(b256))
            _git(repo256, "checkout", "-b", "docs/256")
            h256 = _commit_file(repo256, "CONTRIBUTING.md", "v2\n", "docs")
            self.assertEqual("repo-docs-only", ci_changes.classify_git("pull_request", b256, h256, repo=repo256)["classification"])
            self.assertEqual("full", ci_changes.classify_git("pull_request", "--option", h256, repo=repo256)["classification"])
            self.assertEqual("full", ci_changes.classify_git("pull_request", "", h256, repo=repo256)["classification"])

    def test_verify_select_forwards_classifier_options(self) -> None:
        command = [sys.executable, "tools/verify.py", "select"]
        for separator in ([], ["--"]):
            with self.subTest(separator=separator):
                output = subprocess.check_output(
                    [*command, *separator, "--event", "pull_request", "--paths", "src/Config.php"],
                    cwd=ROOT, text=True,
                )
                self.assertEqual(ci_changes.classify_paths(["src/Config.php"]), json.loads(output))

    def test_cli_writes_github_output_and_ci_gate_enforces_selection(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            output_file = Path(tmp) / "github_output.txt"
            proc = subprocess.run(
                [sys.executable, str(ROOT / "tools/ci-changes.py"), "--event", "pull_request",
                 "--paths", "AGENTS.md", "SECURITY.md", "--github-output", str(output_file)],
                cwd=ROOT, check=True, capture_output=True, text=True,
            )
            self.assertEqual("repo-docs-only", json.loads(proc.stdout)["classification"])
            written = dict(line.split("=", 1) for line in output_file.read_text(encoding="utf-8").splitlines())
            self.assertEqual(("true", "false", "false", "false"), (written["verify"], written["archive_consumer"], written["providers"], written["arm64_recipe"]))

        workflow = load_yaml_file(ROOT / ".github/workflows/ci.yml")
        checks_job = workflow["jobs"]["checks"]
        gate_step = next(step for step in checks_job["steps"] if "run" in step)
        script = str(gate_step["run"])

        cases = [
            ("full passes", {"VERIFY": "success", "ARCHIVE_CONSUMER": "success", "SELECT_ARCHIVE_CONSUMER": "true", "CLASSIFICATION": "full", "REASON": "code changed"}, 0),
            ("docs-only skipped passes", {"VERIFY": "success", "ARCHIVE_CONSUMER": "skipped", "SELECT_ARCHIVE_CONSUMER": "false", "CLASSIFICATION": "repo-docs-only", "REASON": "docs only"}, 0),
            ("selected archive-consumer skipped fails", {"VERIFY": "success", "ARCHIVE_CONSUMER": "skipped", "SELECT_ARCHIVE_CONSUMER": "true", "CLASSIFICATION": "full", "REASON": "code changed"}, 1),
            ("verify failure fails", {"VERIFY": "failure", "ARCHIVE_CONSUMER": "skipped", "SELECT_ARCHIVE_CONSUMER": "false", "CLASSIFICATION": "repo-docs-only", "REASON": "docs only"}, 1),
            ("empty select fails closed", {"VERIFY": "success", "ARCHIVE_CONSUMER": "skipped", "SELECT_ARCHIVE_CONSUMER": "", "CLASSIFICATION": "", "REASON": ""}, 1),
        ]
        for label, extra_env, expected_code in cases:
            with self.subTest(case=label), tempfile.TemporaryDirectory() as tmp:
                summary = Path(tmp) / "summary.md"
                env = dict(os.environ, GITHUB_STEP_SUMMARY=str(summary), **extra_env)
                proc = subprocess.run(["bash", "--noprofile", "--norc", "-eo", "pipefail", "-c", script], env=env, capture_output=True, text=True)
                self.assertEqual(expected_code, proc.returncode, msg=proc.stderr)
                self.assertIn("### CI lane selection", summary.read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
