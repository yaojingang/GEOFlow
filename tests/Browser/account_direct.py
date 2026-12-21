"""Independent argv adapter for replaying the same browser cases without loading Skill code."""

import json
import os
import subprocess
from pathlib import Path


def client():
    mode = os.environ.get("GEOFLOW_PARITY_CLIENT", "skill")
    if mode not in ("skill", "cli"):
        raise ValueError("Unknown account client")
    return mode


def invoke(args, directory, env, reject):
    action, *params = map(str, args)
    assert len(params) % 2 == 0
    options = dict(zip(params[::2], params[1::2]))
    binary = options.pop("--cli")
    profile = options.pop("--profile")
    operation = options.pop("--operation", None)
    rid = options.pop("--request-id", None)
    prefixes = {
        "identity": ["whoami"],
        "projects": ["project", "list"],
        "list": ["task", "list"],
        "logout": ["logout"],
        "regions": ["region", "search"],
        "export": ["leads", "export"],
    }
    if action in prefixes:
        command = prefixes[action]
    elif action == "receipt":
        command = ["receipt", rid]
    elif action == "describe":
        command = ["describe", operation]
    elif action in ("query", "plan", "commit"):
        command = ["manage", operation]
    elif action == "review":
        command = ["auth", "can-i", "tasks.enqueue"]
    else:
        command = [
            "task",
            {"enqueue": "enqueue", "preview": "update", "apply": "update", "show": "get"}[action],
            options.pop("--task"),
        ]
    if action in ("plan", "preview"):
        command.append("--dry-run")
    if action in ("commit", "apply", "enqueue"):
        command += ["--client-request-id", rid]
    for k, v in options.items():
        command.extend([k, v])
    result = subprocess.run(
        [binary, "account", *command, "--profile", profile, "--no-interaction", "--timeout", "300"],
        cwd=directory,
        env=env,
        capture_output=True,
        text=True,
        stdin=subprocess.DEVNULL,
        check=False,
        timeout=315,
    )
    assert bool(result.returncode) == reject, (action, operation, profile, result.returncode, result.stderr[:150])
    if not result.stdout:
        assert reject and result.returncode and result.stderr
        try:
            reason = json.loads(result.stderr)["error"]["code"]
        except (ValueError, KeyError, TypeError):
            reason = "operation_unavailable" if "未开放" in result.stderr else "cli_rejected"
        error = {"state": "unverified", "reason": reason}
        if action == "enqueue":
            journal = Path(env["HOME"]) / ".config/geoflow/operations"
            records = [json.loads(p.read_text()) for p in journal.glob("*.json")]
            saved = [entry for entry in records if entry["client_request_id"] == rid and entry["state"] == "prepared"]
            assert len(saved) == 1
            error["client_request_id"] = saved[0]["client_request_id"]
        return json.dumps(error)
    payload = json.loads(result.stdout)
    data = payload.get("data", payload)
    assert not {"one_time_secret", "one_time_file"}.intersection(data.get("result") or {})
    if action == "apply" and not reject:
        actual = json.loads(
            invoke(
                [
                    "show",
                    "--task",
                    command[2],
                    "--project",
                    options["--project"],
                    "--profile",
                    profile,
                    "--cli",
                    binary,
                ],
                directory,
                env,
                False,
            )
        )
        assert (
            data["state"] == "succeeded" and data["result"] and all(actual[k] == v for k, v in data["result"].items())
        )
        data["readback_verified"] = True
    return json.dumps(data, ensure_ascii=False)
