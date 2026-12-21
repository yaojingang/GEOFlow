"""Reproduce or verify the release matrix. Write only fixture outcomes, never credentials."""

import argparse
import hashlib
import json
import os
import subprocess
import sys
from pathlib import Path

from account_batch_f import ROLES

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
B_RUNS = ["b", "b-additional", "b-denials", "b-visibility", "b-files"]
A_RUNS = ["a", "finish", "finish-sessions-only"]


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def scenarios():
    for client in ("cli", "skill"):
        yield client + "-pilot", client, "task_pilot", []
        for variant in [*A_RUNS, *B_RUNS, "c", "d", "e", "f"]:
            batch, _, flag = variant.partition("-")
            flags = ["--" + flag] if flag else []
            if client == "skill":
                flags.append("--postgres")
            yield client + "-" + variant, client, "batch_" + batch, flags
    for variant in A_RUNS:
        batch, _, flag = variant.partition("-")
        yield "api-" + ("sessions" if flag else variant), "api", "batch_" + batch, ["--" + flag] if flag else []
    yield "skill-roll", "skill", "batch_g", []
    yield "skill-rollpg", "skill", "batch_g", ["--postgres"]


def replay(folder, candidate, shard=0, total=1):
    if not 0 <= shard < total:
        raise ValueError("Invalid matrix shard")
    folder.mkdir(mode=0o700)
    for number, (name, client, script, flags) in enumerate(scenarios()):
        if number % total != shard:
            continue
        print(name, flush=True)
        env = dict(os.environ, GEOFLOW_PARITY_CLIENT=client, GEOFLOW_TEST_CANDIDATE=str(candidate.resolve()))
        with (folder / (name + ".log")).open("x") as output:
            proc = subprocess.run(
                [sys.executable, "-B", HERE / ("account_" + script + ".py"), *flags],
                env=env,
                stdout=output,
                check=False,
            )
        (folder / (name + ".status")).write_text(str(proc.returncode))
        proc.check_returncode()


def check(folder, candidate):
    def log(key):
        path = folder / (key + ".log")
        assert path.with_suffix(".status").read_text().strip() == "0", key
        return path

    def rows(key, actor="user", roles=ROLES):
        data = list(map(json.loads, log(key).read_text().splitlines()))
        result = {row[actor]: row for row in data}
        assert len(data) == len(result) and set(result) == set(roles), key
        return result

    def batch(client, group):
        files = [log(client + "-" + variant) for variant in (B_RUNS if group == "b" else [group])]
        flags = ["--postgres"] if group == "b" and client == "skill" else []
        return json.loads(
            subprocess.check_output(
                [sys.executable, "-B", HERE / f"account_batch_{group}.py", *flags, "--check-results", *files],
                env=dict(os.environ, GEOFLOW_PARITY_CLIENT=client),
            )
        )

    pointer = candidate / "build/current.json"
    bundle = pointer.parent / json.loads(pointer.read_text())["bundle"] if pointer.exists() else pointer.parent
    phar = bundle / "geoflow.phar"
    cli, helper = digest(phar), digest(ROOT / ".agents/skills/geoflow/scripts/account_task.py")
    results = {user: {} for user in ROLES}
    for variant in A_RUNS:
        reference = rows("api-" + ("sessions" if variant.endswith("-only") else variant))
        for client in ["cli", "skill"]:
            for user, row in rows(client + "-" + variant).items():
                assert row["engine"] == ("sqlite" if client == "cli" else "postgresql")
                assert (row["cli_digest"], row["helper_digest"]) == (cli, helper)
                for field in ("comparisons", "permissions"):
                    assert row[field] == reference[user][field], (variant, user, field)
                assert row["comparisons"] and row["permissions"] > 0
                results[user][variant] = row["comparisons"]
                results[user]["permission_count"] = row["permissions"]
    for client in ["cli", "skill"]:
        for key in B_RUNS:
            for row in rows(client + "-" + key).values():
                assert (row["cli_digest"], row["helper_digest"]) == (cli, helper)
    for group in "bcdef":
        direct, installed = batch("cli", group), batch("skill", group)
        for user in ROLES:
            assert direct[user] == installed[user], (group, user)
            results[user][group] = direct[user]
    pair = ["pilot_owner", "pilot_member"]
    pilot = rows("cli-pilot", "actor", pair)
    assert pilot == rows("skill-pilot", "actor", pair)
    for user, row in pilot.items():
        assert (row["cli_sha256"], row["skill_sha256"]) == (cli, helper)
        results[user]["task_pilot"] = {
            key: row[key] for key in ("state", "fields", "other_project", "lost_response_recovered", "revoked_run")
        }
    stages = rows("skill-roll")
    assert stages == rows("skill-rollpg")
    for user, row in stages.items():
        assert row["contract"] == "account-g-1" and (row["cli_sha256"], row["skill_sha256"]) == (cli, helper)
        assert set(row["channels"]) == {"web", "api", "cli", "skill"}
        assert all(value == row["channels"]["web"] for value in row["channels"].values())
        results[user]["g"] = row["channels"]
        results[user]["catalog"] = row["catalog"]
    return {
        "cli_sha256": cli,
        "helper_sha256": helper,
        "logs": {key: digest(log(key)) for key, *_ in scenarios()},
        "roles": results,
    }


if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires Python assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("candidate", type=Path)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--check-results", type=Path)
    mode.add_argument("--run", type=Path)
    args = parser.parse_args()
    if args.run:
        replay(args.run, args.candidate)
    location = args.run or args.check_results
    evidence = check(location, args.candidate)
    (location / "matrix.json").write_text(json.dumps(evidence, sort_keys=True, indent=2) + "\n")
    print("Verified", len(evidence["logs"]), "runs across", len(evidence["roles"]), "roles")
