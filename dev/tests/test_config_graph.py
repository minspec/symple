"""Integrity and zero-regex YAML parser parity tests for dev/conf/ configuration graph."""
from __future__ import annotations

from pathlib import Path
import shutil
import sys
import tempfile
import unittest

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

import conf_graph  # noqa: E402


class ConfigGraphIntegrityTest(unittest.TestCase):
    def test_graph_index_edges_and_paths_are_valid(self):
        graph = conf_graph.load_config_graph(REPO_ROOT)
        self.assertGreaterEqual(len(graph.nodes), 8)
        self.assertGreater(len(graph.edges()), 0)
        self.assertEqual([], graph.validate(), "Configuration graph validation failed.")

        # Verify ref traversal and DAG queries work cleanly.
        priority = graph.ref("conf.contracts.resolution#kind_priority")
        self.assertEqual(20, len(priority))
        self.assertEqual("route", priority[0])
        self.assertIn("conf.packaging.archive", graph.dependencies_of("conf.harness.runtime"))
        self.assertIn("conf.tests.obligations", graph.dependents_of("conf.ci.lanes"))

    def test_zero_regex_fallback_yaml_parser_matches_pyyaml_on_all_conf_files(self):
        graph = conf_graph.load_config_graph(REPO_ROOT)
        all_files = [REPO_ROOT / conf_graph.INDEX_REL] + [REPO_ROOT / node.path for node in graph.nodes.values()]
        for file_path in all_files:
            with self.subTest(file=file_path.relative_to(REPO_ROOT).as_posix()):
                raw = file_path.read_text(encoding="utf-8")
                expected = conf_graph.load_yaml(raw)
                fallback = conf_graph._parse_yaml_fallback(raw)
                self.assertEqual(expected, fallback)

    def test_zero_regex_fallback_parses_workflow_anchors_aliases_and_block_scalars(self):
        workflow_raw = (REPO_ROOT / ".github/workflows/mago-providers.yml").read_text(encoding="utf-8")
        pyyaml_doc = conf_graph.load_yaml(workflow_raw)
        fallback_doc = conf_graph._parse_yaml_fallback(workflow_raw)
        pyyaml_on = pyyaml_doc.get("on") if "on" in pyyaml_doc else pyyaml_doc.get(True)
        fallback_on = fallback_doc.get("on")
        self.assertIsInstance(fallback_on, dict)
        self.assertEqual(pyyaml_on["pull_request"]["paths"], fallback_on["pull_request"]["paths"])
        self.assertEqual(pyyaml_on["push"]["paths"], fallback_on["push"]["paths"])
        self.assertEqual(pyyaml_doc["jobs"], fallback_doc["jobs"])

    def test_validate_detects_unindexed_file_missing_consumer_and_cycle(self):
        with tempfile.TemporaryDirectory() as tmp:
            fake_repo = Path(tmp)
            shutil.copytree(REPO_ROOT / "dev/conf", fake_repo / "dev/conf")
            # Create an unindexed YAML file under dev/conf/ci/.
            (fake_repo / "dev/conf/ci/orphan.yml").write_text("version: 1\n", encoding="utf-8")
            conf_graph._load_cached.cache_clear()
            graph = conf_graph.load_config_graph(fake_repo)
            errors = graph.validate()
            self.assertTrue(
                any("Unindexed configuration file on disk: dev/conf/ci/orphan.yml" in e for e in errors),
                errors,
            )
            self.assertTrue(
                any("consumer does not exist" in e for e in errors),
                errors,
            )

            # Inject a cycle between two nodes and confirm Kahn's check catches it.
            (fake_repo / "dev/conf/index.yml").write_text(
                "version: 1\n"
                "nodes:\n"
                "  - id: conf.ci.a\n"
                "    path: dev/conf/ci/lanes.yml\n"
                "    category: ci\n"
                "    title: A\n"
                "    description: A\n"
                "    depends_on: [conf.ci.b]\n"
                "    consumers: [dev/conf/ci/lanes.yml]\n"
                "    enforced_by: [dev/conf/ci/lanes.yml]\n"
                "    ci_lanes: []\n"
                "    tags: []\n"
                "    exported: false\n"
                "  - id: conf.ci.b\n"
                "    path: dev/conf/ci/orphan.yml\n"
                "    category: ci\n"
                "    title: B\n"
                "    description: B\n"
                "    depends_on: [conf.ci.a]\n"
                "    consumers: [dev/conf/ci/orphan.yml]\n"
                "    enforced_by: [dev/conf/ci/orphan.yml]\n"
                "    ci_lanes: []\n"
                "    tags: []\n"
                "    exported: false\n",
                encoding="utf-8",
            )
            conf_graph._load_cached.cache_clear()
            cycle_errors = conf_graph.load_config_graph(fake_repo).validate()
            self.assertTrue(any("Cycle detected" in e for e in cycle_errors), cycle_errors)
            conf_graph._load_cached.cache_clear()


if __name__ == "__main__":
    unittest.main()
