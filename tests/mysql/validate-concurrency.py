#!/usr/bin/env python3
"""Orchestrate independent PHP/WordPress processes against real MySQL/MariaDB.

No MySQL calls are mocked: this process coordinates external php processes
using filesystem barriers. All Woo writes execute in the real WordPress
installation with independent mysqli connections.
"""
import json
import os
import pathlib
import signal
import subprocess
import sys
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parent
WORKER = ROOT / "concurrency-worker.php"
STAGE = sys.argv[1] if len(sys.argv) > 1 else ""
if STAGE not in ("legacy", "current"):
    sys.exit("Usage: validate-concurrency.py legacy|current")
if not os.environ.get("CPC_WP_ROOT"):
    sys.exit("CPC_WP_ROOT required")

PASS = 0


def parse_output(stdout, stderr, command):
    results = [
        line.partition("CPC_MYSQL_RESULT=")[2]
        for line in stdout.splitlines()
        if "CPC_MYSQL_RESULT=" in line
    ]
    if not results:
        raise AssertionError(
            f"{command}: missing JSON result\nstdout:\n{stdout}\nstderr:\n{stderr}"
        )
    try:
        result = json.loads(results[-1])
    except json.JSONDecodeError as exc:
        raise AssertionError(f"{command}: invalid result {results[-1]}") from exc
    if not result.get("ok"):
        raise AssertionError(
            f"{command}: worker failed: {result}\nstdout={stdout}\nstderr={stderr}"
        )
    return result


def run(*args, timeout=100):
    command = ["php", str(WORKER), *map(str, args)]
    result = subprocess.run(
        command, capture_output=True, text=True, timeout=timeout,
        env=os.environ.copy()
    )
    if result.returncode:
        raise AssertionError(
            f"PHP worker failed ({result.returncode}): {' '.join(command)}\n"
            f"stdout:\n{result.stdout}\nstderr:\n{result.stderr}"
        )
    return parse_output(result.stdout, result.stderr, command)


def spawn(args, overrides=None):
    env = os.environ.copy()
    env.update(overrides or {})
    return subprocess.Popen(
        ["php", str(WORKER), *map(str, args)],
        env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True
    )


def finish(proc, title, timeout=75):
    try:
        stdout, stderr = proc.communicate(timeout=timeout)
    except subprocess.TimeoutExpired:
        proc.kill()
        stdout, stderr = proc.communicate()
        raise AssertionError(f"{title} hung: {stdout}\n{stderr}")
    if proc.returncode:
        raise AssertionError(
            f"{title}: return code {proc.returncode}\nstdout={stdout}\nstderr={stderr}"
        )
    return parse_output(stdout, stderr, title)


def wait_ready(files, procs, timeout=35):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if all(path.exists() for path in files):
            return
        failures = [p.poll() for p in procs]
        if any(s is not None for s in failures):
            for p in procs:
                if p.poll() is None:
                    p.kill()
            raise AssertionError(f"Worker exited before barrier: {failures}")
        time.sleep(0.04)
    for p in procs:
        p.kill()
    raise AssertionError("Timed out waiting for independent PHP workers")


def check(condition, message):
    global PASS
    if not condition:
        raise AssertionError(message)
    PASS += 1
    print(f"PASS [{STAGE}] {message}", flush=True)


def hold_locks(order_ids):
    first, other = order_ids[0], order_ids[1]
    with tempfile.TemporaryDirectory(prefix="cpc-mysql-lock-") as tmp:
        folder = pathlib.Path(tmp)
        ready = folder / "ready"
        release = folder / "release"
        owner = spawn(["hold", first], {
            "CPC_READY_FILE": str(ready), "CPC_RELEASE_FILE": str(release),
        })
        try:
            wait_ready([ready], [owner])
            b0 = run("contend", first, 0)
            check(b0["busy"], "same order lock rejects competing process")
            b1 = run("contend", first, 1)
            check(
                b1["busy"] and b1["elapsed_seconds"] >= 0.7,
                "actual server GET_LOCK timeout is respected"
            )
            check(run("different", other)["independent_scope"],
                  "another order can proceed while first lock is held")
            release.touch()
            check(finish(owner, "lock holder")["released"],
                  "RELEASE_LOCK frees real advisory lock")
            check(run("acquire-after", first)["acquired_after"],
                  "subsequent PHP connection can reacquire lock")
        finally:
            if owner.poll() is None:
                owner.kill()
                owner.communicate()
    check(run("reentrant", first)["exception_release"],
          "nested reentrancy and exception-finally release")

    with tempfile.TemporaryDirectory(prefix="cpc-mysql-kill-") as tmp:
        folder = pathlib.Path(tmp)
        ready = folder / "ready"
        owner = spawn(["hold", first], {
            "CPC_READY_FILE": str(ready),
            "CPC_RELEASE_FILE": str(folder / "never-release"),
        })
        try:
            wait_ready([ready], [owner])
            owner.kill()  # SIGKILL: server must free connection-owned GET_LOCK
            owner.communicate(timeout=12)
            deadline = time.monotonic() + 12
            while True:
                try:
                    check(run("acquire-after", first)["acquired_after"],
                          "SIGKILL disconnect releases server-owned lock")
                    break
                except AssertionError:
                    if time.monotonic() >= deadline:
                        raise
                    time.sleep(0.2)
        finally:
            if owner.poll() is None:
                owner.kill()
                owner.communicate()


def race(action, ids):
    with tempfile.TemporaryDirectory(prefix=f"cpc-mysql-{action}-") as tmp:
        folder = pathlib.Path(tmp)
        gate = folder / "go"
        ready = [folder / f"ready-{i}" for i in range(len(ids))]
        workers = [
            spawn([action, order_id], {
                "CPC_READY_FILE": str(marker),
                "CPC_START_GATE": str(gate),
            })
            for order_id, marker in zip(ids, ready)
        ]
        try:
            wait_ready(ready, workers)
            gate.touch()
            return [
                finish(worker, f"{action} worker {i}", timeout=100)
                for i, worker in enumerate(workers)
            ]
        finally:
            for worker in workers:
                if worker.poll() is None:
                    worker.kill()
                    worker.communicate()


def main():
    init = run("init", timeout=90)
    ids = init["orders"]
    check(len(ids) == 4 and len(set(ids)) == 4,
          "real WooCommerce created four distinct database orders")
    if STAGE == "legacy":
        check(not init["core"], "historical plugin has no Core migration bridge")
    else:
        check(init["core"], "upgraded plugin includes Core bridge")
    print(f"Database: {init['db']}; stage={STAGE}; order_ids={ids}", flush=True)
    hold_locks(ids)

    if STAGE == "current":
        concurrent_invoices = race("invoice", [ids[0]] * 3)
        distinct = {entry["invoice_id"] for entry in concurrent_invoices}
        check(len(distinct) == 1 and sum(x["created"] for x in concurrent_invoices) == 1,
              "three simultaneous Core invoice calls create exactly one invoice")
        check(run("seed")["ok"], "two distinct Woo invoices prepared for payment race")
        settled = race("settle", [ids[1], ids[2]])
        check(
            sum(bool(x["settled"]) for x in settled) == 1,
            "identical on-chain hash settles precisely one of two Woo orders"
        )
        check(run("assert-state")["one_woo_order_paid"],
              "MySQL unique index and settled Woo state agree with ledger owner")
    print(
        "CPC_MYSQL_CONCURRENCY=" +
        json.dumps({"ok": True, "stage": STAGE, "assertions": PASS}),
        flush=True
    )


if __name__ == "__main__":
    try:
        main()
    except BaseException as error:
        print(f"FAIL [{STAGE}]: {error}", file=sys.stderr, flush=True)
        sys.exit(1)
