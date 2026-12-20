"""Unit tests for the fail-closed CI path classifier (tools/ci-changes.py)."""

from __future__ import annotations

import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import textwrap
import unittest
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[1]
if str(ROOT / "dev") not in sys.path:
    sys.path.insert(0, str(ROOT / "dev"))

from conf_graph import load_config_graph, load_yaml_file  # noqa: E402

SPEC = importlib.util.spec_from_file_location("ci_changes", ROOT / "tools/ci-changes.py")
ci_changes = importlib.util.module_from_spec(SPEC)
assert SPEC.loader is not None
SPEC.loader.exec_module(ci_changes)


def _git(repo: Path, *args: str) -> str:
    return subprocess.check_output(
        ["git", *args],
        cwd=repo,
        stderr=subprocess.PIPE,
        text=True,
    ).strip()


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
    def test_pure_repo_docs_pr_skips_harness_and_archive_consumer(self) -> None:
        for path in sorted(ci_changes.REPO_DOCS_ONLY_PATHS):
            with self.subTest(path=path):
                decision = ci_changes.classify_paths([path], event_name="pull_request")
                self.assertEqual(
                    {
                        "lint": True,
                        "test": True,
                        "harness": False,
                        "archive_consumer": False,
                        "classification": "repo-docs-only",
                    },
                    {k: decision[k] for k in ("lint", "test", "harness", "archive_consumer", "classification")},
                )

        combined = ci_changes.classify_paths(sorted(ci_changes.REPO_DOCS_ONLY_PATHS), event_name="pull_request")
        self.assertFalse(combined["harness"])
        self.assertFalse(combined["archive_consumer"])
        self.assertEqual("repo-docs-only", combined["classification"])

    def test_normalized_relative_repo_doc_path_is_accepted(self) -> None:
        decision = ci_changes.classify_paths(["./AGENTS.md", "./docs/repository-gates.md"], event_name="pull_request")
        self.assertEqual("repo-docs-only", decision["classification"])
        self.assertFalse(decision["harness"])
        self.assertFalse(decision["archive_consumer"])

    def test_shipped_code_docs_config_tools_dev_tests_and_ci_run_everything(self) -> None:
        full_paths = [
            "src/Config.php",
            "bin/symple",
            "config/services.php",
            "resources/mago/Dockerfile",
            "skills/symple-setup/SKILL.md",
            "composer.json",
            "composer.lock",
            "README.md",
            "OPERATIONS.md",
            "INSTRUCTIONS.md",
            "CHANGELOG.md",
            "docs/CONFIGURATION.md",
            "tools/ci-changes.py",
            "tools/check-package.py",
            "dev/run.py",
            "tests/ConfigTest.php",
            ".gitattributes",
            ".github/workflows/ci.yml",
            ".github/workflows/mago-providers.yml",
            "scripts/check_attribution.py",
        ]
        for path in full_paths:
            with self.subTest(path=path):
                decision = ci_changes.classify_paths([path], event_name="pull_request")
                self.assertTrue(decision["lint"])
                self.assertTrue(decision["test"])
                self.assertTrue(decision["harness"])
                self.assertTrue(decision["archive_consumer"])
                self.assertEqual("full", decision["classification"])

    def test_mixed_repo_docs_and_code_runs_everything(self) -> None:
        decision = ci_changes.classify_paths(["AGENTS.md", "src/Config.php"], event_name="pull_request")
        self.assertTrue(decision["harness"])
        self.assertTrue(decision["archive_consumer"])
        self.assertEqual("full", decision["classification"])

    def test_classification_examples_from_config_graph_match_with_reasons(self) -> None:
        examples = load_config_graph(ROOT).ref("conf.ci.lanes#classification_examples")
        self.assertGreaterEqual(len(examples), 4)
        for example in examples:
            with self.subTest(example=example["id"]):
                decision = ci_changes.classify_paths(example["paths"], event_name=example["event"])
                expected = example["expected"]
                for key in ("classification", "lint", "test", "harness", "archive_consumer", "providers"):
                    self.assertEqual(expected[key], decision[key], f"{example['id']} field {key}: {decision}")
                self.assertIn(expected["reason_contains"], str(decision["reason"]))
                self.assertIn(expected["providers_reason_contains"], str(decision["providers_reason"]))

    def test_mago_providers_workflow_paths_match_config_graph(self) -> None:
        workflow_path = ROOT / ".github/workflows/mago-providers.yml"
        configured_paths = list(load_config_graph(ROOT).ref("conf.ci.lanes#provider_trigger_paths"))

        # Verify both default loader (PyYAML when installed) and PyYAML-absent fallback loader.
        for mode in ("default", "fallback_no_pyyaml"):
            with self.subTest(loader=mode):
                if mode == "fallback_no_pyyaml":
                    with patch.dict(sys.modules, {"yaml": None}):
                        workflow = load_yaml_file(workflow_path)
                else:
                    workflow = load_yaml_file(workflow_path)
                on_section = workflow.get("on") if "on" in workflow else workflow.get(True)
                self.assertIsInstance(on_section, dict)
                pr_paths = list(on_section["pull_request"]["paths"])
                push_paths = list(on_section["push"]["paths"])
                self.assertEqual(
                    configured_paths,
                    pr_paths,
                    ".github/workflows/mago-providers.yml pull_request paths diverged from dev/conf/ci/lanes.yml.",
                )
                self.assertEqual(configured_paths, push_paths)

    def test_unknown_and_unsafe_paths_fail_closed(self) -> None:
        for paths in (
            [],
            None,
            ["docs/new-unclassified-guide.md"],
            ["UNKNOWN_FILE"],
            ["../AGENTS.md"],
            ["/AGENTS.md"],
            ["AGENTS.md\n"],
            [""],
        ):
            with self.subTest(paths=paths):
                decision = ci_changes.classify_paths(paths, event_name="pull_request")
                self.assertTrue(decision["lint"])
                self.assertTrue(decision["test"])
                self.assertTrue(decision["harness"])
                self.assertTrue(decision["archive_consumer"])
                self.assertEqual("full", decision["classification"])

    def test_non_pull_request_events_always_run_everything(self) -> None:
        for event in ("push", "workflow_dispatch", "schedule", ""):
            with self.subTest(event=event):
                decision = ci_changes.classify_paths(["AGENTS.md"], event_name=event)
                self.assertTrue(decision["lint"])
                self.assertTrue(decision["test"])
                self.assertTrue(decision["harness"])
                self.assertTrue(decision["archive_consumer"])
                self.assertEqual("full", decision["classification"])

    def test_git_diff_handles_docs_only_pr_and_main_advancing(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp)
            _init_repo(repo)
            base = _commit_file(repo, "src/App.php", "<?php\n", "initial")
            _git(repo, "checkout", "-b", "docs/update")
            head = _commit_file(repo, "AGENTS.md", "# Updated\n", "docs only")
            _git(repo, "checkout", "main")
            moved_base = _commit_file(repo, "src/App.php", "<?php // main advanced\n", "advance main")

            decision = ci_changes.classify_git("pull_request", moved_base, head, repo=repo)
            self.assertEqual("repo-docs-only", decision["classification"])
            self.assertFalse(decision["harness"])
            self.assertFalse(decision["archive_consumer"])

            # Empty diff (same commit) fails closed.
            same = ci_changes.classify_git("pull_request", base, base, repo=repo)
            self.assertEqual("full", same["classification"])
            self.assertTrue(same["harness"])

    def test_git_diff_rename_from_code_to_doc_does_not_bypass_full_lanes(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp)
            _init_repo(repo)
            base = _commit_file(repo, "src/Module.php", "identical content for rename detection\n", "initial")
            _git(repo, "checkout", "-b", "tricky/rename")
            _git(repo, "mv", "src/Module.php", "AGENTS.md")
            _git(repo, "commit", "-m", "rename code file to AGENTS.md")
            head = _git(repo, "rev-parse", "HEAD")

            decision = ci_changes.classify_git("pull_request", base, head, repo=repo)
            self.assertEqual("full", decision["classification"])
            self.assertTrue(decision["harness"])
            self.assertTrue(decision["archive_consumer"])

    def test_git_diff_supports_sha256_repositories_and_fails_closed_on_bad_refs(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp)
            _init_repo(repo, object_format="sha256")
            base = _commit_file(repo, "AGENTS.md", "v1\n", "initial")
            self.assertEqual(64, len(base))
            _git(repo, "checkout", "-b", "docs/sha256")
            head = _commit_file(repo, "CONTRIBUTING.md", "guide\n", "docs")
            self.assertEqual(64, len(head))

            decision = ci_changes.classify_git("pull_request", base, head, repo=repo)
            self.assertEqual("repo-docs-only", decision["classification"])

            bad = ci_changes.classify_git("pull_request", "--option", head, repo=repo)
            self.assertEqual("full", bad["classification"])
            missing = ci_changes.classify_git("pull_request", "", head, repo=repo)
            self.assertEqual("full", missing["classification"])

    def test_cli_writes_github_output_and_json(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            output_file = Path(tmp) / "github_output.txt"
            proc = subprocess.run(
                [
                    "python3",
                    str(ROOT / "tools/ci-changes.py"),
                    "--event",
                    "pull_request",
                    "--paths",
                    "AGENTS.md",
                    "SECURITY.md",
                    "--github-output",
                    str(output_file),
                ],
                cwd=ROOT,
                check=True,
                capture_output=True,
                text=True,
            )
            payload = json.loads(proc.stdout)
            self.assertEqual("repo-docs-only", payload["classification"])
            written = dict(
                line.split("=", 1) for line in output_file.read_text(encoding="utf-8").splitlines()
            )
            self.assertEqual("true", written["lint"])
            self.assertEqual("true", written["test"])
            self.assertEqual("false", written["harness"])
            self.assertEqual("false", written["archive_consumer"])
            self.assertEqual("repo-docs-only", written["classification"])
            self.assertNotIn("\n", written["reason"])

    def test_ci_checks_gate_script_enforces_selection_and_writes_summary(self) -> None:
        workflow = (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8")
        marker = "              run: |\n"
        checks_section = workflow.split("\n    checks:\n", 1)[1]
        self.assertIn(marker, checks_section)
        script = textwrap.dedent(checks_section.split(marker, 1)[1])

        cases = [
            (
                "full run passes",
                {
                    "CHANGES": "success",
                    "CLASSIFICATION": "full",
                    "REASON": "code, package, config, or workflow paths changed",
                    "SELECT_HARNESS": "true",
                    "SELECT_ARCHIVE_CONSUMER": "true",
                    "LINT": "success",
                    "TEST": "success",
                    "HARNESS": "success",
                    "ARCHIVE_CONSUMER": "success",
                },
                0,
            ),
            (
                "repo-docs-only skipped lanes pass",
                {
                    "CHANGES": "success",
                    "CLASSIFICATION": "repo-docs-only",
                    "REASON": "only repository documentation paths changed",
                    "SELECT_HARNESS": "false",
                    "SELECT_ARCHIVE_CONSUMER": "false",
                    "LINT": "success",
                    "TEST": "success",
                    "HARNESS": "skipped",
                    "ARCHIVE_CONSUMER": "skipped",
                },
                0,
            ),
            (
                "selected harness skipped fails",
                {
                    "CHANGES": "success",
                    "CLASSIFICATION": "full",
                    "REASON": "code, package, config, or workflow paths changed",
                    "SELECT_HARNESS": "true",
                    "SELECT_ARCHIVE_CONSUMER": "true",
                    "LINT": "success",
                    "TEST": "success",
                    "HARNESS": "skipped",
                    "ARCHIVE_CONSUMER": "success",
                },
                1,
            ),
            (
                "selected archive-consumer skipped fails",
                {
                    "CHANGES": "success",
                    "CLASSIFICATION": "full",
                    "REASON": "code, package, config, or workflow paths changed",
                    "SELECT_HARNESS": "true",
                    "SELECT_ARCHIVE_CONSUMER": "true",
                    "LINT": "success",
                    "TEST": "success",
                    "HARNESS": "success",
                    "ARCHIVE_CONSUMER": "skipped",
                },
                1,
            ),
            (
                "upstream changes failure fails even if lanes skipped",
                {
                    "CHANGES": "failure",
                    "CLASSIFICATION": "",
                    "REASON": "",
                    "SELECT_HARNESS": "",
                    "SELECT_ARCHIVE_CONSUMER": "",
                    "LINT": "success",
                    "TEST": "success",
                    "HARNESS": "skipped",
                    "ARCHIVE_CONSUMER": "skipped",
                },
                1,
            ),
            (
                "lint failure fails on repo-docs-only PR",
                {
                    "CHANGES": "success",
                    "CLASSIFICATION": "repo-docs-only",
                    "REASON": "only repository documentation paths changed",
                    "SELECT_HARNESS": "false",
                    "SELECT_ARCHIVE_CONSUMER": "false",
                    "LINT": "failure",
                    "TEST": "success",
                    "HARNESS": "skipped",
                    "ARCHIVE_CONSUMER": "skipped",
                },
                1,
            ),
            (
                "test failure fails on repo-docs-only PR",
                {
                    "CHANGES": "success",
                    "CLASSIFICATION": "repo-docs-only",
                    "REASON": "only repository documentation paths changed",
                    "SELECT_HARNESS": "false",
                    "SELECT_ARCHIVE_CONSUMER": "false",
                    "LINT": "success",
                    "TEST": "failure",
                    "HARNESS": "skipped",
                    "ARCHIVE_CONSUMER": "skipped",
                },
                1,
            ),
        ]

        for label, extra_env, expected_code in cases:
            with self.subTest(case=label), tempfile.TemporaryDirectory() as tmp:
                summary = Path(tmp) / "summary.md"
                env = dict(os.environ, GITHUB_STEP_SUMMARY=str(summary), WEBSITE="success", **extra_env)
                proc = subprocess.run(
                    ["bash", "--noprofile", "--norc", "-eo", "pipefail", "-c", script],
                    env=env,
                    capture_output=True,
                    text=True,
                )
                self.assertEqual(expected_code, proc.returncode, msg=proc.stderr)
                content = summary.read_text(encoding="utf-8")
                self.assertIn("### CI lane selection", content)
                self.assertIn("| `harness` |", content)
                self.assertIn("| `archive-consumer` |", content)


if __name__ == "__main__":
    unittest.main()
