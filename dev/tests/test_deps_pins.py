"""Tests for repository-wide dependency pin consolidation (dev/conf/deps/pins.yml + tools/sync-deps.py)."""
from __future__ import annotations

import importlib.util
import json
from pathlib import Path
import shutil
import sys
import tempfile
import unittest

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import _load_cached, load_config_graph  # noqa: E402

SPEC = importlib.util.spec_from_file_location("sync_deps", REPO_ROOT / "tools/sync-deps.py")
sync_deps = importlib.util.module_from_spec(SPEC)
assert SPEC.loader is not None
SPEC.loader.exec_module(sync_deps)


class DependencyPinsConsolidationTest(unittest.TestCase):
    def test_repository_pins_match_single_source_of_truth(self):
        drifts = sync_deps.run_sync(REPO_ROOT, apply=False)
        self.assertEqual([], drifts, "Dependency pin drift detected:\n" + "\n".join(drifts))

        # Verify conf.deps.pins is indexed and linked in the configuration graph.
        graph = load_config_graph(REPO_ROOT)
        node = graph.node("conf.deps.pins")
        self.assertEqual("deps", node.category)
        self.assertFalse(node.exported)
        self.assertIn("conf.deps.pins", graph.dependencies_of("conf.packaging.archive"))

    def test_sync_deps_detects_and_repairs_drift_across_ecosystems(self):
        with tempfile.TemporaryDirectory() as tmp:
            fake = Path(tmp)
            # Copy only the files touched by sync-deps.py into an isolated temp repository.
            for rel in (
                "composer.json",
                "src/Preparation/PreparationSnapshot.php",
                "bin/symple-mago",
                "dev/images/php/Dockerfile",
                "resources/mago/Dockerfile",
                "resources/mago/serena/Dockerfile",
                "resources/browser/Dockerfile",
                "resources/browser/package.json",
            ):
                dst = fake / rel
                dst.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(REPO_ROOT / rel, dst)
            shutil.copytree(REPO_ROOT / "dev/conf", fake / "dev/conf")
            shutil.copytree(REPO_ROOT / ".github/workflows", fake / ".github/workflows")

            _load_cached.cache_clear()
            self.assertEqual([], sync_deps.run_sync(fake, apply=False))

            # Introduce drift across Composer, PHP constant, Dockerfile, npm, provider tag, and workflow SHA.
            (fake / "composer.json").write_text(
                (fake / "composer.json").read_text(encoding="utf-8").replace('"1.3.2"', '"1.3.0"', 1),
                encoding="utf-8",
            )
            (fake / "src/Preparation/PreparationSnapshot.php").write_text(
                (fake / "src/Preparation/PreparationSnapshot.php").read_text(encoding="utf-8").replace("'1.3.2'", "'1.3.0'", 1),
                encoding="utf-8",
            )
            (fake / "dev/images/php/Dockerfile").write_text(
                (fake / "dev/images/php/Dockerfile").read_text(encoding="utf-8").replace("composer:2.11.4@", "composer:2.11.0@", 1),
                encoding="utf-8",
            )
            serena = fake / "resources/mago/serena/Dockerfile"
            original = serena.read_text(encoding="utf-8")
            serena.write_text("# syntax=docker/dockerfile:1.7\n" + original.split("\n", 1)[1], encoding="utf-8")
            (fake / "resources/browser/package.json").write_text(
                json.dumps({"name": "symple-headless-browser", "private": True, "dependencies": {"playwright-core": "1.65.0"}}, indent=2) + "\n",
                encoding="utf-8",
            )
            (fake / "bin/symple-mago").write_text(
                (fake / "bin/symple-mago").read_text(encoding="utf-8").replace("php8.6.1", "php8.6.0", 1),
                encoding="utf-8",
            )
            (fake / ".github/workflows/pages.yml").write_text(
                (fake / ".github/workflows/pages.yml").read_text(encoding="utf-8").replace(
                    "184611a949513b20f61dfa428290541c8711cfdf # v5.0.1",
                    "fc324d3547104276b827a68afc52ff2a11cc49c9 # v5.0.0",
                ),
                encoding="utf-8",
            )

            drifts = sync_deps.run_sync(fake, apply=False)
            self.assertEqual(7, len(drifts), drifts)

            # Reconcile all drifted pins in one pass.
            repaired = sync_deps.run_sync(fake, apply=True)
            self.assertEqual(drifts, repaired)
            self.assertEqual(original, serena.read_text(encoding="utf-8"))
            self.assertEqual([], sync_deps.run_sync(fake, apply=False))
            _load_cached.cache_clear()


if __name__ == "__main__":
    unittest.main()
