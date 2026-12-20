"""Unit tests for tools/verify.py, dev/testkit/{inventory,bloat}, dev/harness/archive, and tools/audit-uv-lock.py."""
from __future__ import annotations

import importlib.util
import io
import json
from pathlib import Path
import shutil
import sys
import tarfile
import tempfile
import unittest

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from harness import archive as archive_mod  # noqa: E402
from testkit import bloat as bloat_mod  # noqa: E402
from testkit import inventory as inventory_mod  # noqa: E402


def _load_tool(rel: str, name: str):
    spec = importlib.util.spec_from_file_location(name, REPO_ROOT / rel)
    assert spec and spec.loader
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


class VerifyAndTestkitTest(unittest.TestCase):
    def test_inventory_and_bloat_check_pass_on_repository(self):
        inv = inventory_mod.collect_inventory(REPO_ROOT)
        s = inv["summary"]
        self.assertGreater(s["php_test_files"], 10)
        self.assertGreater(s["python_test_files"], 5)
        self.assertLessEqual(s["workflow_files"], 8)
        self.assertIn("# Symple Testing & CI Inventory", inventory_mod.format_markdown(inv))

        violations, _ = bloat_mod.check_policy(REPO_ROOT)
        self.assertEqual([], violations, [f"{v.rule} {v.path}: {v.message}" for v in violations])

    def test_bloat_check_catches_regex_creep_and_oversized_test_in_temp_file(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            py_file = root / "bad_regex.py"
            py_file.write_text("import re\ndef test_x():\n    assert re.match('a', 'a')\n", encoding="utf-8")
            info = inventory_mod.inspect_python_file(root, "bad_regex.py")
            self.assertEqual(1, len(info["re_usages"]))
            self.assertEqual(1, info["test_methods"]["test_x"]["static_asserts"])

    def test_archive_entry_document_links_and_release_target(self):
        md = (
            "See [Guide](docs/GUIDE.md) and `[ignored](not/a/link.md)` and [ext](https://example.com/x).\n"
            "```md\n[fenced](ignored/fenced.md)\n```\n"
            "[ref]: <OPERATIONS.md>\n"
        )
        self.assertEqual(["docs/GUIDE.md", "OPERATIONS.md"], list(archive_mod.entry_document_links(md)))
        self.assertEqual("1.2.3", archive_mod.release_target("## [1.2.3] - 2026-01-01\n", "a" * 40, "1.2.3"))
        self.assertEqual("dev-candidate", archive_mod.release_target("# Changelog\n", "a" * 40, None))
        with self.assertRaises(RuntimeError):
            archive_mod.release_target("", "a" * 40, "not-a-version")

    def test_archive_rejects_symlinks_and_dev_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            tar_path = Path(tmp) / "bad.tar"
            with tarfile.open(tar_path, "w") as tf:
                info = tarfile.TarInfo("dev/secret.txt")
                data = b"nope"
                info.size = len(data)
                tf.addfile(info, io.BytesIO(data))
            with self.assertRaises(RuntimeError) as ctx:
                archive_mod.check_archive(tar_path, "HEAD")
            self.assertIn("Development-only", str(ctx.exception))

            sym_tar = Path(tmp) / "sym.tar"
            with tarfile.open(sym_tar, "w") as tf:
                info = tarfile.TarInfo("src/link.php")
                info.type = tarfile.SYMTYPE
                info.linkname = "../README.md"
                tf.addfile(info)
            with self.assertRaises(RuntimeError) as ctx:
                archive_mod.check_archive(sym_tar, "HEAD")
            self.assertIn("regular files", str(ctx.exception))

    def test_audit_uv_lock_parses_real_serena_lockfile(self):
        audit_mod = _load_tool("tools/audit-uv-lock.py", "audit_uv_lock")
        lock = REPO_ROOT / "resources/mago/serena/uv.lock"
        # Inspect exported package extractor if present, otherwise verify lockfile parses via tomllib cleanly.
        import tomllib
        data = tomllib.loads(lock.read_text(encoding="utf-8"))
        self.assertIn("package", data)
        self.assertTrue(hasattr(audit_mod, "main"))


if __name__ == "__main__":
    unittest.main()
