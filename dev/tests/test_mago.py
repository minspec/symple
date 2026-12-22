"""Exercise the installed Mago command with a recording Docker executable."""
import csv
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

_HEX_CHARS = frozenset("0123456789abcdef")


def _is_sha256_hex(value: str) -> bool:
    return len(value) == 64 and all(ch in _HEX_CHARS for ch in value)


def _dockerfile_from_stages(dockerfile: str) -> list[str]:
    stages: list[str] = []
    for raw in dockerfile.splitlines():
        parts = raw.strip().split()
        if len(parts) < 2 or parts[0].upper() != "FROM":
            continue
        idx = 1
        while idx < len(parts) and parts[idx].startswith("--"):
            idx += 1
        if idx < len(parts):
            stages.append(parts[idx])
    return stages


def _has_word(text: str, word: str) -> bool:
    start = 0
    while True:
        idx = text.find(word, start)
        if idx == -1:
            return False
        before_ok = idx == 0 or not (text[idx - 1].isalnum() or text[idx - 1] == "_")
        end = idx + len(word)
        after_ok = end == len(text) or not (text[end].isalnum() or text[end] == "_")
        if before_ok and after_ok:
            return True
        start = idx + 1

WRAPPER = Path(__file__).resolve().parents[2] / "bin" / "symple-mago"
IMAGE = "local/symple-mago:trial"
DIGEST = "sha256:" + "a" * 64
SCOPES = ["formatter", "linter", "analyzer"]
CHECKS = [["format", "--check"], ["lint"], ["analyze"]]


class MagoCommandTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.directory = Path(temporary.name).resolve()
        self.project = self.directory / 'project, with "quotes"'
        self.project.mkdir()
        (self.project / "composer.json").write_text("{}\n")
        (self.project / "mago.toml").write_text('version = "1"\n[source]\npaths = ["src"]\n')
        (self.project / "src").mkdir()
        (self.project / "src/Example.php").write_text("<?php\n")
        self.native_calls = self.directory / "mago.jsonl"
        self.log = self.directory / "docker.jsonl"
        docker = self.directory / "docker"
        docker.write_text(f"#!{sys.executable}\n" + """
import json, os, sys
from pathlib import Path
inspect = sys.argv[1:3] == ["image", "inspect"]
with open(os.environ["DOCKER_CALLS"], "a") as log:
    print(json.dumps({"args": sys.argv[1:], "stdin": "" if inspect else sys.stdin.read()}), file=log)
state = os.environ.get("DOCKER_IMAGE_STATE")
if state:
    cache = Path(state)
    images = set(cache.read_text().splitlines()) if cache.exists() else set()
    if inspect and sys.argv[-1] not in images:
        sys.exit(1)
    if sys.argv[1] in ("build", "buildx", "pull"):
        print("preparing image")
        if os.environ.get("FAIL_PREPARATION"):
            sys.exit(17)
        image = sys.argv[-1] if sys.argv[1] == "pull" else sys.argv[sys.argv.index("--tag") + 1]
        images.add(image)
        cache.write_text(chr(10).join(sorted(images)))
    if sys.argv[1] == "run" and not any(image in sys.argv or os.environ["DOCKER_IMAGE_ID"] in sys.argv for image in images):
        sys.exit(18)
if inspect:
    print(os.environ.get("DOCKER_IMAGE_ID", "sha256:" + "a" * 64))
    sys.exit(int(os.environ.get("DOCKER_INSPECT_STATUS", "0")))
if "NATIVE_CALLS" in os.environ:
    command = sys.argv[sys.argv.index(os.environ["SYMPLE_MAGO_IMAGE"]) + 1:]
    os.execvp(command[0], command)
sys.exit(int(os.environ.get("DOCKER_STATUS", "0")))
""")
        docker.chmod(0o755)
        mago = self.directory / "mago"
        mago.write_text(f"#!{sys.executable}\n" + """
import json, os, sys
with open(os.environ["NATIVE_CALLS"], "a") as log:
    print(json.dumps(sys.argv[1:]), file=log)
args = sys.argv[1:]
if args[:1] == ["--config"]:
    args = args[2:]
if args[0] == "list-files":
    if args[1:2] != ["--command"] or len(args) != 3:
        sys.exit(2)
    if args[2] != os.environ.get("EMPTY_SCOPE"):
        print("src/Example.php")
sys.exit(23 if args[0] == os.environ.get("FAIL_STEP") else 0)
""")
        mago.chmod(0o755)

    def invoke(self, *arguments, cwd=None, stdin="", executable=WRAPPER, **env):
        self.log.unlink(missing_ok=True)
        return subprocess.run(
            [str(executable), *arguments], cwd=cwd or self.project, input=stdin,
            capture_output=True, text=True, timeout=10,
            env={"PATH": os.pathsep.join((str(self.directory), os.defpath)),
                 "DOCKER_CALLS": str(self.log), **env},
        )

    def docker_call(self):
        calls = [json.loads(line) for line in self.log.read_text().splitlines()]
        if len(calls) == 2:
            self.assertEqual(["image", "inspect"], calls[0]["args"][:2])
            self.assertEqual("run", calls[1]["args"][0])
        else:
            self.assertEqual(1, len(calls), calls)
        return calls[-1]

    def assert_container(self, args):
        self.assertEqual("run", args[0])
        options = []
        for arg in args:
            options.extend(arg.split("=", 1) if arg.startswith("--") and "=" in arg else [arg])
        pairs = list(zip(options, options[1:]))
        self.assertIn(("--user", f"{os.getuid()}:{os.getgid()}"), pairs)
        expected_groups = {str(group) for group in os.getgroups() if group != os.getgid()}
        self.assertEqual(expected_groups, {value for option, value in pairs if option == "--group-add"})
        self.assertIn(("--pull", "never"), pairs)
        self.assertIn(("--network", "none"), pairs)
        self.assertNotIn("--read-only", options)
        self.assertIn(("--cap-drop", "ALL"), pairs)
        self.assertIn(("--security-opt", "no-new-privileges"), pairs)
        self.assertTrue(any(option in ("-w", "--workdir") and value == "/app" for option, value in pairs), args)
        for option, value in pairs:
            if option == "--mount":
                fields = set(next(csv.reader([value])))
                if ("type=bind" in fields
                    and fields.intersection((f"source={self.project}", f"src={self.project}"))
                    and fields.intersection(("dst=/app", "target=/app", "destination=/app"))):
                    self.assertFalse(fields.intersection(("ro", "readonly")), value)
                    return
        self.fail(f"No correctly scoped writable application mount at /app in {args}")

    def test_project_commands_require_execution_trust_before_any_docker_invocation(self):
        commands = ("check", "format", "lint", "analyze", "extension", "guard", "cst", "fix", "twig:fmt", "twig:lint", "symfony-check", "serena")
        for command in commands:
            with self.subTest(command=command):
                result = self.invoke(command)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertIn("--trust-project-code", result.stderr)
                self.assertFalse(self.log.exists())

    def test_write_and_indirect_configuration_do_not_grant_execution_trust(self):
        inherited = self.project / "inherited.toml"
        inherited.write_text('[extension-hosts.project]\ncommand = ["php", "worker.php"]\n')
        for configuration in (
            'version = "1.68.0"\n[extension-hosts.project]\ncommand = ["php", "worker.php"]\n',
            'version = "1.68.0"\nextends = "inherited.toml"\n',
        ):
            (self.project / "mago.toml").write_text(configuration)
            for arguments in (
                ("analyze",), ("analyze", "--config", "inherited.toml"),
                ("--write", "analyze"), ("--write", "serena"),
                ("serena", "--trust-project-code"), ("analyze", "--trust-project-code"),
                ("--trust-project", "serena"), ("--trust-project-code=true", "analyze"),
            ):
                with self.subTest(configuration=configuration, arguments=arguments):
                    result = self.invoke(*arguments)
                    self.assertEqual(2, result.returncode, result.stderr)
                    self.assertFalse(self.log.exists())

    def test_verify_requires_trust_configuration_and_a_tracked_php_file(self):
        arguments = ("verify", "src/Example.php", "Example/run")
        refused = self.invoke(*arguments)
        self.assertEqual(2, refused.returncode)
        self.assertIn("--trust-project-code", refused.stderr)
        self.assertFalse(self.log.exists())
        for invalid in (("--write", *arguments), ("verify",), ("verify", "../Example.php", "Example/run"),
                        ("verify", "composer.json", "Example/run"), arguments):
            with self.subTest(argv=invalid):
                self.assertEqual(2, self.invoke("--trust-project-code", *invalid).returncode)
                self.assertFalse(self.log.exists())
        (self.project / "mago.toml").unlink()
        missing = self.invoke("--trust-project-code", *arguments)
        self.assertIn("mago.toml", missing.stderr)
        self.assertIn("setup --apply", missing.stderr)
        self.assertFalse(self.log.exists())

    def test_verify_uses_temporary_serena_state_and_the_package_script(self):
        source = "src/Example.php"
        subprocess.run(["git", "init", "--quiet"], cwd=self.project, check=True)
        subprocess.run(["git", "add", "--", source], cwd=self.project, check=True)
        result = self.invoke("--trust-project-code", "verify", source, "Example/run", stdin="unrelated input",
                             SYMPLE_MAGO_IMAGE=IMAGE, DOCKER_STATUS="2")
        self.assertEqual(2, result.returncode)
        call = self.docker_call()
        self.assert_container(call["args"])
        self.assertIn("/state:mode=1777", call["args"])
        self.assertEqual(["python", "-I", "-", "--trust-project-code", str(self.project), "mago.toml", source, "Example/run"],
                         call["args"][call["args"].index(DIGEST) + 1:])
        self.assertEqual((WRAPPER.parents[1] / "resources/mago/serena/verify.py").read_text(), call["stdin"])

    def test_explicit_trust_mounts_writable_workspace_for_analysis_and_serena(self):
        for arguments in (("analyze", "src/Example.php"), ("serena",)):
            with self.subTest(arguments=arguments):
                result = self.invoke("--trust-project-code", *arguments, SYMPLE_MAGO_IMAGE=IMAGE)
                self.assertEqual(0, result.returncode, result.stderr)
                call = self.docker_call()["args"]
                selected = DIGEST if arguments[0] == "serena" else IMAGE
                self.assert_container(call[:call.index(selected)])
                if arguments[0] == "serena":
                    self.assertEqual(["python", "/opt/provider/start.py", "--trust-project-code"],
                                     call[call.index(selected) + 1:])

    def test_default_cli_uses_the_release_image_and_reports_the_installed_version(self):
        selected = self.invoke("image", cwd=self.directory)
        self.assertEqual(0, selected.returncode, selected.stderr)
        image = selected.stdout.strip()
        self.assertFalse(self.log.exists())
        result = self.invoke("pull", "cli", cwd=self.directory)
        self.assertEqual(0, result.returncode, result.stderr)
        build = self.docker_call()
        self.assertEqual(["build", "--tag", image, "-"], build["args"])
        mago_arg = next(
            (line.strip() for line in build["stdin"].splitlines() if "MAGO_RELEASE=" in line),
            "",
        )
        mago_ver = json.loads((Path(__file__).resolve().parents[2] / "composer.json").read_text())["require"]["carthage-software/mago"]
        self.assertIn(f"MAGO_RELEASE=ghcr.io/carthage-software/mago:{mago_ver}@sha256:", mago_arg)
        mago_digest = mago_arg.rsplit("@sha256:", 1)[1]
        self.assertTrue(_is_sha256_hex(mago_digest), mago_arg)

        stages = _dockerfile_from_stages(build["stdin"])
        self.assertTrue(stages, "The CLI Dockerfile has no FROM instruction")
        final_stage = stages[-1]
        self.assertIn("@sha256:", final_stage)
        stage_ref, stage_digest = final_stage.split("@sha256:", 1)
        self.assertTrue(_is_sha256_hex(stage_digest), final_stage)
        image_ref = stage_ref.removeprefix("docker.io/").removeprefix("library/")
        self.assertTrue(image_ref.startswith("php:8.6."), final_stage)
        tag = image_ref.removeprefix("php:8.6.")
        patch_num, sep, suffix = tag.partition("-cli")
        self.assertTrue(patch_num.isdigit() and sep == "-cli", final_stage)
        if suffix:
            self.assertTrue(suffix.startswith("-"), final_stage)
        result = self.invoke("version", cwd=self.directory)
        self.assertEqual(0, result.returncode, result.stderr)
        arguments = self.docker_call()["args"]
        self.assertIn("--network", arguments)
        self.assertIn("none", arguments)
        self.assertEqual(["--entrypoint", "mago", image, "--version"], arguments[-4:])

    def test_serena_build_uses_the_recipe_shipped_with_the_launcher(self):
        result = self.invoke("pull", "serena", cwd=self.directory)
        self.assertEqual(0, result.returncode, result.stderr)
        args = self.docker_call()["args"]
        self.assertEqual(["buildx", "build"], args[:2])
        self.assertIn("--load", args)
        self.assertIn("--build-context", args, "The image build needs the package's preparation source")
        name, directory = args[args.index("--build-context") + 1].split("=", 1)
        self.assertEqual("preparation", name)
        self.assertEqual(WRAPPER.parents[1] / "src/Preparation", Path(directory).resolve())
        self.assertTrue((Path(directory) / "PreparationSnapshot.php").is_file())
        context = Path(args[-1]).resolve()
        self.assertEqual(WRAPPER.parents[1] / "resources" / "mago" / "serena", context)
        self.assertTrue((context / "Dockerfile").is_file())
        self.assertTrue((context / "uv.lock").is_file())
        image = self.invoke("image", "serena").stdout.strip()
        self.assertEqual(image, args[args.index("--tag") + 1])
        self.assertNotEqual(self.invoke("image").stdout.strip(), image)
        result = self.invoke("version", "serena")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(["mago", image, "--version"], self.docker_call()["args"][-3:])

    def test_first_command_prepares_only_its_provider_and_repeated_command_reuses_it(self):
        message = '{"jsonrpc":"2.0","method":"initialize","id":1}\n'
        for command, builder in (("lint", "build"), ("serena", "buildx")):
            with self.subTest(command=command):
                cache = self.directory / (command + "-images")
                env = {"DOCKER_IMAGE_STATE": str(cache), "DOCKER_IMAGE_ID": DIGEST}
                provider = "serena" if command == "serena" else "cli"
                expected = self.invoke("image", provider).stdout.strip()
                for cold in (True, False):
                    result = self.invoke("--trust-project-code", command, stdin=message, **env)
                    self.assertEqual(0, result.returncode, result.stderr)
                    calls = [json.loads(line) for line in self.log.read_text().splitlines()]
                    preparation = [c for c in calls if c["args"][0] in ("build", "buildx", "pull")]
                    self.assertEqual([builder] if cold else [], [c["args"][0] for c in preparation])
                    self.assertEqual([expected], cache.read_text().splitlines())
                    self.assertEqual("run", calls[-1]["args"][0])
                    self.assert_container(calls[-1]["args"])
                    self.assertEqual(message, calls[-1]["stdin"])
                    if command == "serena":
                        self.assertEqual(["python", "/opt/provider/start.py", "--trust-project-code"], calls[-1]["args"][-3:])
                        self.assertEqual("", result.stdout, "Provider preparation must leave MCP stdout free for its protocol")

    def test_failed_custom_provider_pull_stops_before_project_execution_and_retries(self):
        cache = self.directory / "custom-images"
        env = {"DOCKER_IMAGE_STATE": str(cache), "DOCKER_IMAGE_ID": DIGEST, "SYMPLE_MAGO_IMAGE": IMAGE}
        result = self.invoke("--trust-project-code", "analyze", FAIL_PREPARATION="yes", **env)
        self.assertNotEqual(0, result.returncode)
        calls = [json.loads(line)["args"] for line in self.log.read_text().splitlines()]
        self.assertEqual([["pull", IMAGE]], [args for args in calls if args[0] != "image"])
        self.assertFalse(cache.exists())
        result = self.invoke("--trust-project-code", "analyze", **env)
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual([IMAGE], cache.read_text().splitlines())
        calls = [json.loads(line)["args"] for line in self.log.read_text().splitlines()]
        self.assertIn(["pull", IMAGE], calls)
        self.assertEqual("run", calls[-1][0])

    def test_single_commands_use_the_selected_image_and_preserve_native_arguments(self):
        for command in ("format", "lint", "analyze", "extension", "guard", "cst", "fix", "twig:fmt", "twig:lint"):
            with self.subTest(command=command):
                native = ["test files/example.php"]
                if command in ("lint", "analyze"):
                    native = ["--reporting-format", "json", *native]
                elif command == "extension":
                    native = ["list", "--json"]
                result = self.invoke("--trust-project-code", "--project-root", self.project.name, command, *native,
                                     cwd=self.directory, SYMPLE_MAGO_IMAGE=IMAGE)
                self.assertEqual(0, result.returncode, result.stderr)
                args = self.docker_call()["args"]
                self.assert_container(args[:args.index(IMAGE)])
                self.assertEqual(["mago", command, *native], args[args.index(IMAGE) + 1:])

    def test_custom_mago_config_option_and_env_are_validated_and_forwarded(self):
        custom = self.project / "tools/mago.toml"
        custom.parent.mkdir()
        custom.write_text('version = "1"\n[source]\npaths = ["src"]\n')
        (self.project / "mago.toml").unlink()

        for bad in ("../escape.toml", "/etc/mago.toml", "a\\b.toml", "./mago.toml"):
            with self.subTest(bad=bad):
                result = self.invoke("--config", bad, "--trust-project-code", "analyze", SYMPLE_MAGO_IMAGE=IMAGE)
                self.assertEqual(2, result.returncode, result.stderr)
                self.assertFalse(self.log.exists())

        result = self.invoke("--config", "tools/mago.toml", "--trust-project-code", "analyze", "src/Example.php",
                             SYMPLE_MAGO_IMAGE=IMAGE)
        self.assertEqual(0, result.returncode, result.stderr)
        call = self.docker_call()["args"]
        self.assertEqual(["mago", "--config", "tools/mago.toml", "analyze", "src/Example.php"], call[call.index(IMAGE) + 1:])

        result = self.invoke("--trust-project-code", "lint", "src/Example.php",
                             SYMPLE_MAGO_IMAGE=IMAGE, SYMPLE_MAGO_CONFIG="tools/mago.toml")
        self.assertEqual(0, result.returncode, result.stderr)
        call = self.docker_call()["args"]
        self.assertEqual(["mago", "--config", "tools/mago.toml", "lint", "src/Example.php"], call[call.index(IMAGE) + 1:])

    def aggregate(self, **env):
        self.native_calls.unlink(missing_ok=True)
        result = self.invoke("--trust-project-code", "check", SYMPLE_MAGO_IMAGE=IMAGE, NATIVE_CALLS=str(self.native_calls), **env)
        calls = [json.loads(line) for line in self.native_calls.read_text().splitlines()]
        scopes = [args[2] for args in calls if args[0] == "list-files"]
        checks = [args for args in calls if args[0] != "list-files"]
        return result, scopes, checks

    def test_check_validates_each_scope_then_runs_the_checks_in_order(self):
        result, scopes, checks = self.aggregate()
        self.assertEqual(0, result.returncode, result.stderr)
        args = self.docker_call()["args"]
        self.assert_container(args[:args.index(IMAGE)])
        self.assertCountEqual(SCOPES, scopes)
        self.assertEqual(CHECKS, checks)

    def test_check_stops_when_a_source_scope_is_empty(self):
        for scope in SCOPES:
            with self.subTest(scope=scope):
                result, scopes, checks = self.aggregate(EMPTY_SCOPE=scope)
                self.assertNotEqual(0, result.returncode)
                self.assertIn(scope, scopes)
                self.assertEqual([], checks)

    def test_check_propagates_the_first_failed_checks_status(self):
        for index, command in enumerate(CHECKS):
            with self.subTest(command=command):
                result, scopes, checks = self.aggregate(FAIL_STEP=command[0])
                self.assertEqual(23, result.returncode, result.stderr)
                self.assertCountEqual(SCOPES, scopes)
                self.assertEqual(CHECKS[:index + 1], checks)

    def test_serena_keeps_standard_input_and_propagates_the_container_status(self):
        message = '{"jsonrpc":"2.0","method":"initialize","id":1}\n'
        result = self.invoke("--trust-project-code", "serena", stdin=message, DOCKER_STATUS="37")
        self.assertEqual(37, result.returncode, result.stderr)
        call = self.docker_call()
        self.assertEqual(message, call["stdin"])
        self.assertTrue(any(arg in ("-i", "--interactive") for arg in call["args"]), call)
        self.assert_container(call["args"])
        self.assertIn(DIGEST, call["args"])
        self.assertEqual(["python", "/opt/provider/start.py", "--trust-project-code"], call["args"][call["args"].index(DIGEST) + 1:])

    def test_symfony_check_uses_serena_image_with_tmpfs_state_and_works_without_mago_config(self):
        (self.project / "mago.toml").unlink()
        result = self.invoke(
            "--trust-project-code", "symfony-check", "--format=json", "templates/",
            SYMPLE_MAGO_IMAGE=IMAGE, DOCKER_STATUS="10",
        )
        self.assertEqual(10, result.returncode, result.stderr)
        call = self.docker_call()["args"]
        self.assert_container(call[:call.index(DIGEST)])
        self.assertIn("/state:mode=1777", call)
        self.assertEqual(["symfony-lsp", "check", "--format=json", "templates/"], call[call.index(DIGEST) + 1:])

    def test_each_command_requires_the_project_configuration_before_docker(self):
        (self.project / "mago.toml").unlink()
        for command in ("check", "format", "lint", "analyze", "serena"):
            with self.subTest(command=command):
                result = self.invoke("--trust-project-code", command)
                self.assertNotEqual(0, result.returncode)
                self.assertIn("mago.toml", result.stderr)
                self.assertFalse(self.log.exists())

    def test_bad_requests_stop_before_docker(self):
        for arguments, cwd in [
            ([], self.project),
            (["unknown"], self.project),
            (["check", "file.php"], self.project),
            (["serena", "file.php"], self.project),
            (["--project-root"], self.project),
            (["--project-root", "missing", "check"], self.directory),
            (["check"], self.directory),
        ]:
            with self.subTest(arguments=arguments, cwd=cwd):
                result = self.invoke("--trust-project-code", *arguments, cwd=cwd)
                self.assertNotEqual(0, result.returncode)
                self.assertTrue((result.stdout + result.stderr).strip())
                self.assertFalse(self.log.exists())

    def test_help_works_outside_a_project_without_docker(self):
        result = self.invoke("--help", cwd=self.directory)
        self.assertEqual(0, result.returncode, result.stderr)
        help_text = result.stdout + result.stderr
        for command in ("check", "format", "lint", "analyze", "serena"):
            self.assertTrue(_has_word(help_text, command), f"Missing command {command!r} in help text")
        self.assertFalse(self.log.exists())

    def test_native_editing_and_preview_modes_forward_directly_without_write_flag(self):
        for arguments in [
            ("format", "src/Example.php"),
            ("format", "--check", "src/Example.php"),
            ("format", "--diff", "src/Example.php"),
            ("format", "--staged"),
            ("lint", "--fix", "src/Example.php"),
            ("lint", "--fix", "--dry-run", "src/Example.php"),
            ("lint", "--remove-outdated-baseline-entries"),
            ("analyze", "--fix", "src/Example.php"),
            ("analyze", "--backup-baseline"),
            ("guard", "--generate-baseline"),
            ("fix", "src/Example.php"),
            ("twig:fmt", "templates/example.html.twig"),
            ("twig:fmt", "--dry-run", "templates/example.html.twig"),
            ("twig:lint", "--fix", "templates/example.html.twig"),
        ]:
            with self.subTest(arguments=arguments):
                result = self.invoke("--trust-project-code", "--project-root", str(self.project), *arguments, SYMPLE_MAGO_IMAGE=IMAGE)
                self.assertEqual(0, result.returncode, result.stderr)
                call = self.docker_call()["args"]
                self.assert_container(call[:call.index(IMAGE)])
                self.assertEqual(["mago", *arguments], call[call.index(IMAGE) + 1:])

    def test_removed_write_flag_is_rejected_before_docker(self):
        for command in ("pull", "image", "version", "check", "cst", "format", "fix", "serena"):
            with self.subTest(command=command):
                result = self.invoke("--trust-project-code", "--write", command)
                self.assertNotEqual(0, result.returncode)
                self.assertFalse(self.log.exists())

    def state_volume(self, call):
        mounts = [next(csv.reader([value])) for option, value in zip(call, call[1:]) if option == "--mount"]
        state = [fields for fields in mounts if "type=volume" in fields and "target=/state" in fields]
        self.assertEqual(1, len(state), mounts)
        name = next(field.split("=", 1)[1] for field in state[0] if field.startswith("source="))
        self.assertTrue(name.startswith("symple-mago-serena-"), name)
        self.assertTrue(_is_sha256_hex(name.removeprefix("symple-mago-serena-")), name)
        return name

    @unittest.skipUnless(shutil.which("shasum"), "Requires the host shasum utility")
    def test_serena_reuses_existing_volume_with_only_shasum_on_path(self):
        for command in ("id", "sed", "shasum"):
            (self.directory / command).symlink_to(shutil.which(command))

        result = self.invoke("--trust-project-code", "serena", PATH=str(self.directory))
        self.assertEqual(0, result.returncode, result.stderr)
        identity = b"\0".join((os.fsencode(self.project), f"{os.getuid()}:{os.getgid()}".encode(),
                               DIGEST.encode(), b""))
        expected = "symple-mago-serena-" + hashlib.sha256(identity).hexdigest()
        self.assertEqual(expected, self.state_volume(self.docker_call()["args"]))

    def test_serena_reuses_state_for_canonical_root_and_separates_images_and_projects(self):
        self.invoke("--trust-project-code", "serena", SYMPLE_MAGO_IMAGE=IMAGE)
        first = self.docker_call()["args"]
        self.assertIn(DIGEST, first)
        original = self.state_volume(first)
        alias = self.directory / "same-project"
        alias.symlink_to(self.project, target_is_directory=True)
        self.invoke("--trust-project-code", "--project-root", str(alias), "serena", SYMPLE_MAGO_IMAGE=IMAGE)
        self.assertEqual(original, self.state_volume(self.docker_call()["args"]))
        self.assert_container(first[:first.index(DIGEST)])
        self.assertEqual(["python", "/opt/provider/start.py", "--trust-project-code"], first[first.index(DIGEST) + 1:])

        changed_image = "sha256:" + "b" * 64
        self.invoke("--trust-project-code", "serena", SYMPLE_MAGO_IMAGE=IMAGE, DOCKER_IMAGE_ID=changed_image)
        changed = self.docker_call()["args"]
        self.assertIn(changed_image, changed)
        self.assertNotEqual(original, self.state_volume(changed))
        other = self.directory / "other-project"
        other.mkdir()
        (other / "composer.json").write_text("{}\n")
        (other / "mago.toml").write_text((self.project / "mago.toml").read_text())
        self.invoke("--trust-project-code", "--project-root", str(other), "serena", SYMPLE_MAGO_IMAGE=IMAGE)
        self.assertNotEqual(original, self.state_volume(self.docker_call()["args"]))

    def test_serena_requires_a_real_prepared_image_identity_before_mounting_the_project(self):
        for environment in [
            {"DOCKER_IMAGE_ID": ""},
            {"DOCKER_IMAGE_ID": "local/tag:latest"}, {"DOCKER_IMAGE_ID": "sha256:" + "z" * 64},
            {"DOCKER_IMAGE_ID": "sha256:" + "a" * 63},
        ]:
            with self.subTest(environment=environment):
                result = self.invoke("--trust-project-code", "serena", **environment)
                self.assertNotEqual(0, result.returncode)
                calls = [json.loads(line) for line in self.log.read_text().splitlines()]
                self.assertEqual(1, len(calls))
                self.assertEqual(["image", "inspect"], calls[0]["args"][:2])


if __name__ == "__main__":
    unittest.main()
