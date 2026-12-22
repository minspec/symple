"""Exercise checkout ownership, isolated stacks and image selection without Docker."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

SPEC = importlib.util.spec_from_file_location("symple_runner", Path(__file__).parents[1] / "run.py")
runner = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(runner)

from conf_graph import load_yaml_file  # noqa: E402


class DevelopmentRunnerTest(unittest.TestCase):
    def test_repository_package_and_application_roots_agree(self):
        """The repository root is the package; Composer, Compose and Caddy reach it and the nested consumer."""
        self.assertEqual("minspec/symple", json.loads((runner.ROOT / "composer.json").read_text())["name"])
        application = runner.APP.relative_to(runner.ROOT).as_posix()
        self.assertEqual("dev/app", application)
        manifest = json.loads((runner.APP / "composer.json").read_text())
        self.assertIn("minspec/symple", manifest["require-dev"])
        paths = [repository["url"] for repository in manifest["repositories"] if repository["type"] == "path"]
        self.assertEqual([runner.ROOT], [(runner.APP / url).resolve() for url in paths])
        compose = (runner.DEV / "compose.yaml").read_text()
        self.assertIn("      - ..:/workspace\n", compose)
        self.assertEqual(runner.ROOT, (runner.DEV / "..").resolve())
        self.assertIn("working_dir: /workspace/" + application + "\n", compose)
        self.assertIn("root * /workspace/" + application + "/public\n", (runner.DEV / "Caddyfile").read_text())

    def test_ci_and_consumers_follow_the_package_php_target(self):
        requirement = json.loads((runner.ROOT / "composer.json").read_text())["require"]["php"]
        minimum = requirement.removeprefix(">=")
        minor = minimum.rsplit(".", 1)[0]
        for project in (runner.APP, runner.ROOT / "website"):
            manifest = json.loads((project / "composer.json").read_text())
            self.assertEqual(requirement, manifest["require"]["php"], project)
            self.assertEqual(minimum, manifest["config"]["platform"]["php"], project)
        for workflow in (runner.ROOT / ".github/workflows").glob("*.yml"):
            for job in load_yaml_file(workflow)["jobs"].values():
                for step in job.get("steps", []):
                    if step.get("uses", "").startswith("shivammathur/setup-php@"):
                        self.assertEqual(minor, step["with"]["php-version"], workflow)

    def test_docker_commands_run_in_the_nested_application(self):
        with patch.object(runner, "compose") as compose:
            runner.execute(["php", "bin/console", "about"], {}, False)
        self.assertEqual(["exec", "--no-TTY", "--workdir", "/workspace/dev/app", "php", "php", "bin/console", "about"],
                         compose.call_args.args[0])

    def test_consumer_builds_its_local_recipe_and_runs_as_the_checkout_owner(self):
        compose = (runner.DEV / "compose.yaml").read_text()
        self.assertIn("context: ./images/php", compose)
        self.assertIn('user: "${SYMPLE_UID:-1000}:${SYMPLE_GID:-1000}"', compose)
        self.assertIn("pull_policy: never", compose)
        recipe = (runner.DEV / "images/php/Dockerfile").read_text()
        from_lines = [line.strip() for line in recipe.splitlines() if line.strip().startswith("FROM ")]
        composer_line = next((line for line in from_lines if line.endswith(" AS composer")), "")
        self.assertTrue(composer_line.startswith("FROM composer:"), from_lines)
        composer_ref = composer_line.removeprefix("FROM composer:").removesuffix(" AS composer")
        composer_ver, sep1, composer_sha = composer_ref.partition("@sha256:")
        self.assertEqual("@sha256:", sep1)
        self.assertTrue(all(p.isdigit() for p in composer_ver.split(".")) and len(composer_sha) == 64 and all(c in "0123456789abcdef" for c in composer_sha))

        franken_line = next((line for line in from_lines if line.startswith("FROM dunglas/frankenphp:")), "")
        self.assertTrue(franken_line, from_lines)
        franken_ref, sep2, franken_sha = franken_line.removeprefix("FROM dunglas/frankenphp:").partition("@sha256:")
        self.assertEqual("@sha256:", sep2)
        platform = json.loads((runner.APP / "composer.json").read_text())["config"]["platform"]["php"]
        self.assertIn(f"-php{platform.rsplit('.', 1)[0]}.", franken_ref)
        self.assertTrue(franken_ref.endswith("-trixie"))
        self.assertTrue(len(franken_sha) == 64 and all(c in "0123456789abcdef" for c in franken_sha))
        with patch.object(runner, "require_docker"), patch.object(runner, "compose") as build:
            env = runner.environment()
            runner.prepare_image(env)
            build.assert_called_once_with(["build", "php"], env)

    def test_recipe_changes_select_a_new_local_image(self):
        with tempfile.TemporaryDirectory() as temporary, patch.object(runner, "DEV", Path(temporary)), \
                patch.dict(runner.os.environ, clear=True):
            directory = Path(temporary) / "images/php"
            directory.mkdir(parents=True)
            recipe = directory / "Dockerfile"
            recipe.write_text("first")
            first = runner.environment()["SYMPLE_PHP_IMAGE"]
            recipe.write_text("second")
            self.assertNotEqual(first, runner.environment()["SYMPLE_PHP_IMAGE"])
            self.assertNotIn("SYMPLE_PHP_IMAGE", runner.environment(True))

    def test_worktrees_have_separate_stack_names_and_default_ports(self):
        first = runner.workspace_identity(Path("/work/one"))
        second = runner.workspace_identity(Path("/work/two"))
        self.assertNotEqual(first, second)
        self.assertEqual(first, runner.workspace_identity(Path("/work/one")))
        self.assertTrue(20000 <= first[1] < 30000)

    def test_native_php_and_composer_overrides_keep_arguments_literal(self):
        with patch.dict(runner.os.environ, {"PHP_BIN": "/tools/php", "COMPOSER_BIN": "/tools/composer.phar"}):
            self.assertEqual(["/tools/php", "/tools/composer.phar", "install"], runner.native_command(["composer", "install"]))
            self.assertEqual(["/tools/php", "bin/console", "name;echo secret"], runner.native_command(["bin/console", "name;echo secret"]))

    def test_an_explicit_port_is_bounded(self):
        with patch.dict(runner.os.environ, {"SYMPLE_HTTP_PORT": "1"}):
            with self.assertRaises(ValueError) as ctx:
                runner.environment(True)
            self.assertIn("between", str(ctx.exception))

    def test_secret_is_private_and_repeated_prepare_preserves_it(self):
        with tempfile.TemporaryDirectory() as temporary, patch.object(runner, "APP", Path(temporary)):
            runner.ensure_secret()
            secret = (Path(temporary) / ".env.local").read_bytes()
            runner.ensure_secret()
            self.assertEqual(secret, (Path(temporary) / ".env.local").read_bytes())
            self.assertEqual(0o600, (Path(temporary) / ".env.local").stat().st_mode & 0o777)

    def test_check_and_exec_only_run_commands_against_the_selected_image(self):
        for args in (["check"], ["exec", "php", "--version"]):
            for active in ("sha256:old", "sha256:selected"):
                with self.subTest(args=args, active=active), patch.object(runner, "require_docker"), \
                        patch.object(runner, "compose", return_value=Mock(stdout="container-id\n")), \
                        patch.object(runner, "run", side_effect=[Mock(stdout="sha256:selected\n"), Mock(stdout=active)]), \
                        patch.object(runner, "execute") as execute:
                    if active == "sha256:selected":
                        self.assertEqual(0, runner.main(args))
                        execute.assert_called()
                    else:
                        with self.assertRaises(ValueError) as ctx:
                            runner.main(args)
                        self.assertIn("run ", str(ctx.exception))
                        self.assertIn(" up", str(ctx.exception))
                        execute.assert_not_called()

    def test_native_prepare_never_uses_docker_and_preserves_local_ownership(self):
        with tempfile.TemporaryDirectory() as temporary, patch.object(runner, "APP", Path(temporary)), \
                patch.object(runner, "prepare_image") as image, patch.object(runner, "execute") as execute:
            runner.prepare(runner.environment(True), True)
            image.assert_not_called()
            self.assertTrue((Path(temporary) / ".env.local").is_file())
            self.assertTrue(all(call.args[2] is True for call in execute.call_args_list))

    def test_wrong_application_response_fails_readiness(self):
        response = Mock()
        response.status = 200
        response.read.return_value = b"an unrelated server"
        response.__enter__ = Mock(return_value=response)
        response.__exit__ = Mock(return_value=False)
        opener = Mock()
        opener.open.return_value = response
        with patch.object(runner.urllib.request, "build_opener", return_value=opener):
            with self.assertRaises(ValueError) as ctx:
                runner.readiness({"SYMPLE_HTTP_PORT": "21080"})
            self.assertIn("not valid", str(ctx.exception))


if __name__ == "__main__":
    unittest.main()
