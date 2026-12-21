"""Exercise simultaneous signed-in users against the same database and replica pair."""

import json
import math
import secrets
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier

import requests
from account_task_pilot import ADMIN
from bs4 import BeautifulSoup


def exercise_load(group, base, data, password, run, binary, helper, fingerprint):
    admin, api = base + "/" + ADMIN, base + "/api/v1/management/account"
    barrier = Barrier(5, timeout=90)
    offset = len(group.trace.read_text().splitlines())

    def exercise(user):
        web, session = requests.Session(), requests.Session()
        web.trust_env = session.trust_env = False
        profile = "mix-" + user
        expected = sorted([data["a"], data["b"]]) if user in ("pilot_owner", "pilot_super_admin") else [data["a"]]
        credentials = {"username": user, "password": password}
        page = web.get(admin + "/login", timeout=30)
        csrf = BeautifulSoup(page.content, "html.parser").select_one("input[name=_token]")["value"]
        assert (
            web.post(
                admin + "/login", data=dict(credentials, _token=csrf), allow_redirects=False, timeout=30
            ).status_code
            == 302
        )
        login = session.post(api + "/sessions", json=dict(credentials, permission_set="account"), timeout=30)
        assert login.status_code == 200
        session.headers["Authorization"] = "Bearer " + login.json()["data"]["token"]
        run(
            binary,
            "login",
            "--username",
            user,
            "--password-stdin",
            "--base-url",
            base,
            "--permission-set",
            "account",
            "--profile",
            profile,
            "--no-interaction",
            isolated=True,
            stdin=password + "\n",
        )
        samples = {k: [] for k in ("web", "api", "cli", "skill", "write_receipt")}

        def check_list(value):
            assert sorted(p["id"] for p in value["items"]) == expected

        def write():
            request_id = secrets.token_hex(12)

            def send(mode, **attrs):
                reply = session.post(
                    api + "/actions",
                    headers={"X-Client-Request-Id": request_id if mode == "apply" else secrets.token_hex(12)},
                    json=dict(action="account.welcome.dismiss", input={}, mode=mode, **attrs),
                    timeout=30,
                )
                assert reply.status_code == 200, (user, mode, reply.status_code)
                return reply.json()["data"]

            receipt = send("apply", plan=send("preview")["plan"])
            assert receipt["state"] == "succeeded" and receipt["client_request_id"] == request_id
            check = session.get(api + "/receipts/" + request_id, timeout=30).json()["data"]
            assert check["operation_id"] == receipt["operation_id"] and check["result"] == receipt["result"]
            actual = group.pg.execute(
                "select welcome_seen_version from admins where id=?", (data["actors"][user]["actor"],)
            )
            assert actual[0]["welcome_seen_version"] == receipt["result"]["version"]

        barrier.wait()
        start = time.monotonic()
        cycles = 0
        while time.monotonic() - start < group.mixed_seconds:
            for operation in samples:
                now = time.monotonic()
                if operation == "web":
                    for project in [data["a"], data["b"]]:
                        status = web.get(
                            admin + "/projects/" + str(project), timeout=30, allow_redirects=False
                        ).status_code
                        assert status == (200 if project in expected else 403), (user, status)
                elif operation == "api":
                    check_list(session.get(api + "/projects", timeout=30).json()["data"])
                elif operation == "cli":
                    result = json.loads(
                        run(
                            binary,
                            "account",
                            "project",
                            "list",
                            "--profile",
                            profile,
                            "--no-interaction",
                            isolated=True,
                        )
                    )
                    check_list(result.get("data", result))
                elif operation == "skill":
                    check_list(
                        json.loads(
                            run(
                                sys.executable,
                                helper,
                                "projects",
                                "--cli",
                                binary,
                                "--profile",
                                profile,
                                "--cli-sha256",
                                fingerprint,
                                isolated=True,
                            )
                        )
                    )
                else:
                    write()
                samples[operation].append((time.monotonic() - now) * 1000)
                time.sleep(0.12)
            cycles += 1
        return {
            "seconds": round(time.monotonic() - start, 2),
            "cycles": cycles,
            "projects": expected,
            "p95_ms": {k: round(sorted(v)[math.ceil(0.95 * len(v)) - 1], 1) for k, v in samples.items()},
        }

    users = list(data["actors"])
    assert len(users) == 5
    with ThreadPoolExecutor(5) as pool:
        results = dict(zip(users, pool.map(exercise, users)))
    lines = [json.loads(s) for s in group.trace.read_text().splitlines()[offset:]]
    assert {r[0] for r in lines} == {"first", "second"}
    assert all(r[2] in (200, 302, 403) for r in lines)
    print(
        json.dumps({"mixed_load": results, "requests": len(lines), "denied": sum(r[2] == 403 for r in lines)}),
        flush=True,
    )
