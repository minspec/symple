"""Accept a real tmux lifecycle from another process, or run an opt-in live consumer observation."""
import json
import os
from pathlib import Path
import subprocess
import sys
import time
import unittest


HARNESS = Path(__file__).resolve().parents[1] / "lifecycle-tmux.py"
RUN_TIMEOUT = 1200


def control(*args, timeout=30):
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
        raise ValueError("No operation was observed while the real suite was running")
    rows = receipt["timeline"]
    final = next((row for row in rows if row["operation_id"] == observed["operation_id"]), None)
    if (not final or final["state"] != "succeeded" or final["name"] != observed["name"]
            or final["started_at"] != observed["started_at"] or observed["elapsed_seconds"] < 0):
        raise ValueError("Terminal timeline did not confirm the independently observed operation")

    names = [row["name"] for row in rows if row["state"] == "succeeded"]
    if not all(name in names for name in ("consumer.agent-handoff", "consumer.update", "consumer.remove")):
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
            print(f"Observer diagnostic: {observation_error}", file=sys.stderr)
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
        names = ("consumer.agent-handoff", "consumer.update", "consumer.remove")
        rows = [{"name": name, "operation_id": i, "state": "succeeded", "started_at": i}
                for i, name in enumerate(names, 1)]
        receipt = {"state": "passed", "exit_code": 0, "story": "lifecycle", "timeline": rows}
        observed = rows[0] | {"state": "running", "elapsed_seconds": 0.1}
        verify(receipt, observed)
        with self.assertRaisesRegex(ValueError, "No operation was observed"):
            verify(receipt, None)
        with self.assertRaisesRegex(ValueError, "full lifecycle lacks"):
            verify(receipt | {"timeline": rows[:-1]}, observed)
        with self.assertRaisesRegex(ValueError, "passing verdict"):
            verify(receipt | {"telemetry_error": "damaged"}, observed)


@unittest.skipUnless(os.environ.get("SYMFONY_DEV_TEST_LIVE_CONSUMER") == "1",
                     "Set SYMFONY_DEV_TEST_LIVE_CONSUMER=1 to observe a real Composer lifecycle through tmux")
class LiveConsumerTest(unittest.TestCase):
    def test_observe_real_consumer_lifecycle(self):
        run_timeout = 600
        start = control("start", "--story", "lifecycle", "--timeout", run_timeout, timeout=run_timeout + 15)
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
