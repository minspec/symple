"""Accept a real tmux lifecycle from another process, or run an opt-in live consumer observation."""
import json
import os
from pathlib import Path
import subprocess
import sys
import time
import unittest
from unittest.mock import Mock, patch

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = Path(__file__).resolve().parents[1]
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402

_RUNTIME_CONF = load_config_graph(REPO_ROOT).data("conf.harness.runtime")
HARNESS = REPO_ROOT / str(_RUNTIME_CONF["paths"]["lifecycle_harness"])
RUN_TIMEOUT = int(_RUNTIME_CONF["timeouts"]["lifecycle_default_seconds"])
LIVE_CONSUMER_TIMEOUT = int(_RUNTIME_CONF["timeouts"]["live_consumer_seconds"])
CONTROL_TIMEOUT = int(_RUNTIME_CONF["timeouts"]["control_seconds"])
REQUIRED_OPERATIONS = tuple(_RUNTIME_CONF["lifecycle"]["required_operations"])


def control(*args, timeout=CONTROL_TIMEOUT):
    return subprocess.run([sys.executable, str(HARNESS), *map(str, args)], stdout=subprocess.PIPE,
                          text=True, timeout=timeout)


def report(command, run):
    result = control(command, run)
    result.check_returncode()
    return json.loads(result.stdout)


def verify(receipt, observed):
    if receipt["state"] != "passed" or receipt["exit_code"] != 0 or "telemetry_error" in receipt:
        raise ValueError("Successful lifecycle must have a passing verdict and valid operation journal")
    if observed is None:
        raise ValueError("LIVE_OBSERVATION_MISSING: No operation was observed while the real suite was running")
    rows = receipt["timeline"]
    final = next((row for row in rows if row["operation_id"] == observed["operation_id"]), None)
    if (not final or final["state"] != "succeeded" or final["name"] != observed["name"]
            or final["started_at"] != observed["started_at"] or observed["elapsed_seconds"] < 0):
        raise ValueError("Terminal timeline did not confirm the independently observed operation")

    names = [row["name"] for row in rows if row["state"] == "succeeded"]
    if not all(name in names for name in REQUIRED_OPERATIONS):
        raise ValueError("The full lifecycle lacks its successful install, update or removal operation")


def observe(run):
    """Stream the public watch command; a failing suite always keeps its own exit code."""
    print(f"Observing live Composer lifecycle: {run}", flush=True)
    watcher = subprocess.Popen([sys.executable, str(HARNESS), "watch", str(run)])
    deadline = time.monotonic() + RUN_TIMEOUT + 15
    observed = None
    observation_error = None
    try:
        try:
            remaining_budget = report("collect", run)["timeout_seconds"]
            if type(remaining_budget) is not int or remaining_budget <= 0:
                raise ValueError("The run has an invalid timeout")
            deadline = time.monotonic() + remaining_budget + 15
            while watcher.poll() is None and time.monotonic() < deadline:
                status = report("status", run)
                if status["state"] != "running":
                    break
                observed = status["current_operation"]
                if observed is not None:
                    last = status["last_successful_operation"]
                    print(f"Live operation {observed['operation_id']} {observed['name']} after {last['name'] if last else 'launch'}", flush=True)
                    break
                time.sleep(0.1)
        except (OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError) as error:
            observation_error = error
        code = watcher.wait(timeout=max(0.1, deadline - time.monotonic()))
    finally:
        if watcher.poll() is None:
            watcher.kill()
            watcher.wait()

    if code:
        if observation_error is not None:
            print(f"Observer diagnostic while consumer exited {code}: {observation_error}", file=sys.stderr)
        return code
    if observation_error is not None:
        raise observation_error
    control("wait", run).check_returncode()
    receipt = report("collect", run)
    verify(receipt, observed)
    print(f"Verified live observation against {len(receipt['timeline'])} recorded operations.", flush=True)
    return 0


class ObserverContractTest(unittest.TestCase):
    def test_verify_requires_observed_operation_and_full_lifecycle_stages(self):
        rows = [{"name": name, "operation_id": i, "state": "succeeded", "started_at": i}
                for i, name in enumerate(REQUIRED_OPERATIONS, 1)]
        receipt = {"state": "passed", "exit_code": 0, "story": "lifecycle", "timeline": rows}
        observed = rows[0] | {"state": "running", "elapsed_seconds": 0.1}
        verify(receipt, observed)

        with self.assertRaises(ValueError) as missing_obs:
            verify(receipt, None)
        self.assertIn("LIVE_OBSERVATION_MISSING", str(missing_obs.exception))
        self.assertIn("No operation was observed", str(missing_obs.exception))

        with self.assertRaises(ValueError) as missing_stage:
            verify(receipt | {"timeline": rows[:-1]}, observed)
        self.assertIn("full lifecycle lacks", str(missing_stage.exception))

        with self.assertRaises(ValueError) as bad_verdict:
            verify(receipt | {"telemetry_error": "damaged"}, observed)
        self.assertIn("passing verdict", str(bad_verdict.exception))

    def test_observe_distinguishes_consumer_failure_from_missing_observation(self):
        # 1. Consumer fails (watch exit 1): observe() returns exact consumer exit code 1 (never masks as observation failure).
        failing_watcher = Mock()
        failing_watcher.poll.return_value = 1
        failing_watcher.wait.return_value = 1
        with patch.object(subprocess, "Popen", return_value=failing_watcher), \
                patch.object(sys.modules[__name__], "report", return_value={"timeout_seconds": 60}):
            self.assertEqual(1, observe(Path("/tmp/fake-run-fail")))

        # 2. Consumer passes (watch exit 0) but NO live operation was observed: raises explicit LIVE_OBSERVATION_MISSING!
        passing_watcher = Mock()
        passing_watcher.poll.side_effect = [None, 0, 0]
        passing_watcher.wait.return_value = 0
        rows = [{"name": name, "operation_id": i, "state": "succeeded", "started_at": i}
                for i, name in enumerate(REQUIRED_OPERATIONS, 1)]
        final_receipt = {"state": "passed", "exit_code": 0, "timeout_seconds": 60, "timeline": rows}

        def fake_report(cmd, _run):
            if cmd == "status":
                return {"state": "passed", "current_operation": None, "last_successful_operation": None}
            return final_receipt

        with patch.object(subprocess, "Popen", return_value=passing_watcher), \
                patch.object(sys.modules[__name__], "report", side_effect=fake_report), \
                patch.object(sys.modules[__name__], "control", return_value=Mock(check_returncode=Mock())):
            with self.assertRaises(ValueError) as ctx:
                observe(Path("/tmp/fake-run-missing-obs"))
            self.assertIn("LIVE_OBSERVATION_MISSING", str(ctx.exception))


@unittest.skipUnless(os.environ.get("SYMPLE_TEST_LIVE_CONSUMER") == "1",
                     "Set SYMPLE_TEST_LIVE_CONSUMER=1 to observe a real Composer lifecycle through tmux")
class LiveConsumerTest(unittest.TestCase):
    def test_observe_real_consumer_lifecycle(self):
        start = control("start", "--story", "lifecycle", "--timeout", LIVE_CONSUMER_TIMEOUT,
                        timeout=LIVE_CONSUMER_TIMEOUT + 15)
        self.assertEqual(start.returncode, 0, start.stdout)
        run = Path(start.stdout.strip())
        try:
            code = observe(run)
        except BaseException:
            control("stop", run)
            raise
        self.assertEqual(0, code, run)


if __name__ == "__main__":
    if len(sys.argv) == 3 and sys.argv[1] == "--observe":
        try:
            sys.exit(observe(Path(sys.argv[2])))
        except (OSError, KeyError, ValueError, TypeError, subprocess.SubprocessError) as error:
            sys.exit(f"Live lifecycle observer failed: {error}")
    unittest.main()
