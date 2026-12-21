"""Project scope sampling on the same disposable server, including CLI process startup."""

import argparse
import json
import math
import sys
import tempfile
import time
from contextlib import nullcontext
from pathlib import Path

import requests
from account_batch_a import ADMIN, isolated_postgres, verify
from bs4 import BeautifulSoup


def measure(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    admin = base + "/" + ADMIN
    api = base + "/api/v1/management/account"
    log = empty.parent / "storage/profile.jsonl"
    expected = {r["id"] for r in rows("select id from projects where status='active'")}
    assert len(expected) == measure.load_projects
    user = "pilot_owner"
    s = requests.Session()
    s.trust_env = False
    token = BeautifulSoup(s.get(admin + "/login", timeout=30).content, "html.parser").select_one("input[name=_token]")[
        "value"
    ]
    assert (
        s.post(
            admin + "/login",
            data={"_token": token, "username": user, "password": password},
            timeout=30,
            allow_redirects=False,
        ).status_code
        == 302
    )
    login = s.post(
        api + "/sessions", json={"username": user, "password": password, "permission_set": "account"}, timeout=30
    )
    headers = {"Authorization": "Bearer " + login.json()["data"]["token"]}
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
        user,
        "--no-interaction",
        isolated=True,
        stdin=password + "\n",
    )

    source = empty / "filter.json"
    source.touch(mode=0o600)
    source.write_text('{"status":"active"}')
    fields = ["published_articles", "today_views", "total_leads", "member_count"]

    def visible(path):
        if path == "web":
            response = s.get(admin + "/projects", timeout=30)
            response.raise_for_status()
            cards = BeautifulSoup(response.content, "html.parser").select("article")
            return {
                int(card.select_one(f'a[href^="{admin}/projects/"]')["href"].split("/")[-1]): [
                    int(value.get_text(strip=True)) for value in card.select("dd")
                ]
                for card in cards
                if card.select_one(f'a[href^="{admin}/projects/"]')
            }
        if path == "api":
            result = s.post(
                api + "/actions",
                json={"action": "projects.index", "mode": "read", "input": {"status": "active"}},
                headers=headers,
                timeout=30,
            ).json()["data"]
        else:
            command = (
                [binary, "account", "manage", "projects.index", "--no-interaction"]
                if path == "cli"
                else [sys.executable, helper, "query", "--operation", "projects.index", "--cli", binary]
            )
            result = json.loads(run(*command, "--profile", user, "--input", source, isolated=True))
        return {item["id"]: [item["snapshot"][key] for key in fields] for item in result.get("data", result)["items"]}

    samples = {path: [] for path in ["web", "api", "cli", "skill"]}
    for index in range(21):
        for path, points in samples.items():
            log.write_text("")
            start = time.perf_counter()
            actual = visible(path)
            duration = (time.perf_counter() - start) * 1000
            assert set(actual) == expected, (path, actual, expected)
            if path == "web":
                reference = actual
            assert actual == reference, (path, actual, reference)
            profile = list(map(json.loads, log.read_text().splitlines()))
            assert profile
            if index:
                points.append((duration, sum(q for q, _ in profile), max(m for _, m in profile)))

    def summarize(points):
        p95 = sorted(x[0] for x in points)[math.ceil(len(points) * 0.95) - 1]
        return {
            "samples": len(points),
            "p95_ms": round(p95, 1),
            "max_queries": max(x[1] for x in points),
            "peak_php_bytes": max(x[2] for x in points),
        }

    for path, points in samples.items():
        assert max(queries for _, queries, _ in points) < 80, (path, "query count regression")
    print(json.dumps({"projects": len(expected), "clients": {k: summarize(v) for k, v in samples.items()}}), flush=True)


measure.release_test = True
if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires Python assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("--postgres", action="store_true")
    args = parser.parse_args()
    for count in (2, 20):
        measure.load_projects = count
        with (
            tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as folder,
            isolated_postgres() if args.postgres else nullcontext() as pg,
        ):
            verify(Path(folder).resolve(), measure, pg)
