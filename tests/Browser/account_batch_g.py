"""Exercise four independent clients, staged enablement, withdrawal and recovery on clean copies."""

import argparse
import hashlib
import json
import secrets
import sys
import tempfile
from contextlib import nullcontext
from pathlib import Path

import requests
from account_batch_a import ADMIN, isolated_postgres, verify
from bs4 import BeautifulSoup


def matrix(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    api = base + "/api/v1/management/account"
    admin = base + "/" + ADMIN
    policy = empty.parent / "storage/release.json"
    source = empty / "input.json"
    source.touch(mode=0o600)
    index = json.loads((helper.parents[1] / "references/account-index.json").read_text())
    contract = index["contract"]
    fingerprint = hashlib.sha256(binary.read_bytes()).hexdigest()
    assert json.loads(run(binary, "account", "info", isolated=True))["account_contract"] == contract

    def exercise(user, aid, expected, channel, reference):
        policy.unlink(missing_ok=True)
        reset()
        s = requests.Session()
        s.trust_env = False
        profile = user + "-" + channel

        def cli(*args, fail=False):
            output = run(binary, "account", *args, "--profile", profile, "--no-interaction", isolated=True, reject=fail)
            if not fail:
                result = json.loads(output)
                return result.get("data", result)

        def skill(*args, fail=False, pin=fingerprint):
            return json.loads(
                run(
                    sys.executable,
                    helper,
                    *args,
                    "--cli",
                    binary,
                    "--profile",
                    profile,
                    "--cli-sha256",
                    pin,
                    isolated=True,
                    reject=fail,
                )
            )

        def login(fail=False):
            if channel == "api":
                result = s.post(
                    api + "/sessions",
                    json={"username": user, "password": password, "permission_set": "account"},
                    timeout=30,
                )
                assert result.status_code == (403 if fail else 200), result.status_code
                if not fail:
                    s.headers["Authorization"] = "Bearer " + result.json()["data"]["token"]
            else:
                run(
                    binary,
                    "login",
                    "--force",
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
                    reject=fail,
                )

        def identity(stale=False):
            if channel == "api":
                result = s.get(api + "/session", timeout=30)
                assert result.status_code == (401 if stale else 200)
                if not stale:
                    return result.json()["data"]
            elif channel == "cli":
                return cli("whoami", fail=stale)
            else:
                return skill("identity", fail=stale)

        def configure(rev, modes):
            next_policy = policy.with_suffix(".next")
            next_policy.write_text(
                json.dumps({"instance_id": instance, "revision": rev, "accounts": {str(aid): modes}})
            )
            next_policy.replace(policy)
            if replicas:
                replicas.sync_policy(rev)

        def action(op, payload, mode="read", plan=None, deny=False):
            rid = secrets.token_hex(12)
            if channel == "api":
                body = {"action": op, "input": payload, "mode": mode}
                if plan:
                    body.update(plan=plan)
                result = s.post(api + "/actions", json=body, headers={"X-Client-Request-Id": rid}, timeout=30)
                assert result.status_code == (403 if deny else 200), (channel, op, result.status_code)
                if not deny:
                    return result.json()["data"]
            else:
                source.write_text(json.dumps(payload))
                args = ["--input", source]
                if channel == "cli":
                    flags = (
                        ["--dry-run"]
                        if mode == "preview"
                        else ["--plan", plan, "--client-request-id", rid]
                        if plan
                        else []
                    )
                    return cli("manage", op, *args, *flags, fail=deny)
                flags = ["--plan", plan, "--request-id", rid] if plan else []
                result = skill(
                    {"read": "query", "preview": "plan", "apply": "commit"}[mode],
                    "--operation",
                    op,
                    *args,
                    *flags,
                    fail=deny,
                )
                if deny:
                    if op == "projects.get":
                        assert result["reason"] in ("forbidden", "http_403", "authorization_denied"), result
                    else:
                        assert result["reason"] == "operation_unavailable", (op, result)
                return result

        def snapshot():
            row = rows("select welcome_seen_version from admins where id=?", aid)[0]
            return row["welcome_seen_version"]

        replicas = getattr(db, "replicas", None)
        if replicas:
            replicas.begin()
            allowed_task = user != "pilot_client"
            actor = data["actors"][user if allowed_task else "pilot_owner"]
            task = actor["task"]
            project = data["a"]
        before = snapshot()
        if channel == "web":

            def page(path):
                result = s.get(admin + path, timeout=30, allow_redirects=False)
                assert result.status_code == 200
                return BeautifulSoup(result.content, "html.parser")

            def csrf(path):
                return page(path).select_one("input[name=_token]")["value"]

            assert (
                s.post(
                    admin + "/login",
                    data={"_token": csrf("/login"), "username": user, "password": password},
                    timeout=30,
                    allow_redirects=False,
                ).status_code
                == 302
            )
            visible = {
                i
                for i in (data["a"], data["b"])
                if s.get(admin + "/projects/" + str(i), allow_redirects=False, timeout=30).status_code == 200
            }
            assert visible == expected
            if replicas:
                response = s.post(
                    admin + f"/distribution/{data['channel']}/health",
                    data={"_token": csrf("/projects/" + str(data["a"]))},
                    allow_redirects=False,
                    timeout=30,
                )
                assert response.status_code == (302 if user == "pilot_super_admin" else 403), response.status_code
                replicas.health(user)
                replicas.probe(
                    user,
                    actor,
                    reference,
                    web=lambda mid: s.post(
                        admin + f"/ai-models/{mid}/test",
                        data={"_token": csrf("/projects/" + str(project))},
                        headers={"Accept": "application/json"},
                        timeout=55,
                        allow_redirects=False,
                    ),
                )
                response = s.post(
                    admin + "/tasks/batch/start",
                    data={"task_id": task, "action": "start", "_token": csrf("/projects/" + str(project))},
                    headers={"Accept": "application/json"},
                    allow_redirects=False,
                    timeout=30,
                )
                assert response.status_code == (200 if allowed_task else 403), (user, response.status_code)
                if allowed_task:
                    assert response.json()["success"]
                reference["delivery"] = replicas.delivery(actor, allowed_task)
                replicas.export(
                    user,
                    channel,
                    project,
                    reference,
                    web=lambda: s.get(admin + f"/leads/export?project_id={project}", timeout=60, allow_redirects=False),
                )
            response = s.post(
                admin + "/welcome/dismiss",
                headers={"Accept": "application/json"},
                data={"_token": csrf("/projects/" + str(data["a"]))},
                timeout=30,
            )
            assert response.status_code == 200 and snapshot() and before != snapshot()
            reference.update(projects=sorted(visible), welcome=snapshot())
        else:
            login()
            session = identity()
            assert session["admin"]["id"] == aid and session["account_contract"] == contract
            instance = session["instance_id"]
            if replicas:
                if channel == "api":
                    replicas.failover(s, api, expected)
                name = "content.channels.health"
                payload = {"target": {"channelId": data["channel"]}, "query": {}, "form": {}}
                allowed = user == "pilot_super_admin"
                draft = action(name, payload, "preview", deny=not allowed)
                if allowed:
                    checked = action(name, payload, "apply", draft["plan"])
                    assert checked["state"] == "succeeded", checked["state"]
                replicas.health(user)
                replicas.probe(user, actor, reference, action=action)
                rid = secrets.token_hex(12)
                target = ["--project", project, "--task", task]
                if channel == "api":
                    path = api + f"/tasks/{task}/"
                    review = s.post(
                        path + "access-review", json={"project_id": project, "action": "tasks.enqueue"}, timeout=30
                    )
                    assert review.status_code == (200 if allowed_task else 403), review.status_code
                    if allowed_task:
                        body = {"project_id": project, "plan": review.json()["data"]["plan"]}
                        submit = s.post(path + "enqueue", json=body, headers={"X-Client-Request-Id": rid}, timeout=30)
                        assert submit.status_code == 200, submit.status_code
                elif channel == "cli":
                    review = cli("auth", "can-i", "tasks.enqueue", *target, fail=not allowed_task)
                    if allowed_task:
                        cli(
                            "task",
                            "enqueue",
                            task,
                            "--project",
                            project,
                            "--plan",
                            review["plan"],
                            "--client-request-id",
                            rid,
                        )
                else:
                    review = skill("review", *target, fail=not allowed_task)
                    if allowed_task:
                        skill("enqueue", *target, "--plan", review["plan"], "--request-id", rid)
                assert replicas.delivery(actor, allowed_task) == reference["delivery"]
                if allowed_task:
                    if channel == "api":
                        result = s.get(api + "/receipts/" + rid, timeout=30).json()["data"]
                    elif channel == "cli":
                        result = cli("receipt", rid)
                    else:
                        result = skill("receipt", "--request-id", rid)
                    assert result["state"] == "succeeded" and result["result"]["article_id"] == actor["article"]
                    assert result["result"]["article_status"] == "published" and result["result"][
                        "delivery_counts"
                    ] == {"synced": 2}
                replicas.export(user, channel, project, reference, action=action, cli=cli, skill=skill, source=source)
            entries = {
                **session["catalog"],
                **{
                    k: ("preview_required" if k in ["tasks.update", "tasks.enqueue"] else "read")
                    for k, v in session["actions"].items()
                    if v != "denied"
                },
            }
            assert set(entries) <= index["operations"].keys()
            for op, mode in entries.items():
                assert index["operations"][op]["mode"] == mode, op
            if channel != "api":
                catalog = cli("catalog") if channel == "cli" else skill("catalog")
                assert catalog["operations"] == entries and catalog["catalog_sha256"] == session["catalog_sha256"]
                description = (
                    cli("describe", "projects.get")
                    if channel == "cli"
                    else skill("describe", "--operation", "projects.get")
                )
                assert description["mode"] == "read" and description["target_check_required"]
            if channel == "skill":
                assert skill("identity", pin="0" * 64, fail=True)["reason"] == "cli_digest_mismatch"
            domains = {op["domain"] for op in index["operations"].values()}
            assert len(domains) == 18
            configure(1, dict.fromkeys(domains, "write"))
            identity(stale=True)
            login()
            open_session = identity()
            assert open_session["catalog"] == session["catalog"] and open_session["actions"] == session["actions"]
            configure(2, dict.fromkeys(domains, "read"))
            login()
            readonly = identity()
            assert set(readonly["catalog"]) <= set(session["catalog"])
            assert set(readonly["catalog"].values()) == {"read"} and "leads.export" not in readonly["catalog"]
            assert not readonly["editable_fields"]
            for op in ("tasks.enqueue", "tasks.update"):
                assert readonly["actions"].get(op, "denied") == "denied"
            audit = {"available": sorted(entries), "read_only": sorted(readonly["catalog"])}
            assert audit == reference.setdefault("catalog", audit)
            configure(3, {"projects": "read", "personal": "read"})
            identity(stale=True)
            login()
            cap = identity()
            assert "tasks.list" not in cap["actions"] and set(cap["catalog"].values()) == {"read"}
            if channel == "api":
                visible = s.get(api + "/projects", timeout=30).json()["data"]
                assert s.get(api + "/tasks", params={"project_id": data["a"]}, timeout=30).status_code == 403
            elif channel == "cli":
                visible = cli("project", "list")
                cli("task", "list", "--project", data["a"], fail=True)
            else:
                visible = skill("projects")
                skill("list", "--project", data["a"], fail=True)
            assert sorted(p["id"] for p in visible["items"]) == reference["projects"]
            action("projects.get", {"project_id": data["b"]}, deny=data["b"] not in expected)
            action("account.welcome.dismiss", {}, "preview", deny=True)
            assert before == snapshot()
            configure(4, {"personal": "write"})
            login()
            action("projects.index", {}, deny=True)
            preview = action("account.welcome.dismiss", {}, "preview")
            receipt = action("account.welcome.dismiss", {}, "apply", preview["plan"])
            assert receipt["state"] == "succeeded" and snapshot() == reference["welcome"]
            configure(5, {"personal": "off"})
            identity(stale=True)
            login(fail=True)
            assert snapshot() == reference["welcome"]
            configure(6, {"personal": "write", "projects": "read"})
            login()
            rid = receipt["client_request_id"]
            if channel == "api":
                checked = s.get(api + "/receipts/" + rid, timeout=30).json()["data"]
            elif channel == "cli":
                checked = cli("receipt", rid)
            else:
                checked = skill("receipt", "--request-id", rid)
            assert checked["operation_id"] == receipt["operation_id"] and checked["result"] == receipt["result"]
        if replicas:
            replicas.finish(user, channel)
        return {
            "projects": sorted(visible) if channel == "web" else sorted(p["id"] for p in visible["items"]),
            "welcome": snapshot(),
        }

    for user, actor in data["actors"].items():
        aid = actor["actor"]
        expected = {data["a"], data["b"]} if user in ("pilot_owner", "pilot_super_admin") else {data["a"]}
        reference = {}
        stages = {}
        for channel in ("web", "api", "cli", "skill"):
            stages[channel] = exercise(user, aid, expected, channel, reference)
        print(
            json.dumps(
                {
                    "user": user,
                    "channels": stages,
                    "catalog": reference["catalog"],
                    "contract": contract,
                    "cli_sha256": fingerprint,
                    "skill_sha256": hashlib.sha256(helper.read_bytes()).hexdigest(),
                }
            ),
            flush=True,
        )

    group = getattr(db, "replicas", None)
    if group and group.mixed_seconds:
        from account_mixed import exercise_load

        policy.unlink(missing_ok=True)
        reset()
        exercise_load(group, base, data, password, run, binary, helper, fingerprint)


matrix.release_test = True
matrix.content_test = True
if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires Python assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("--postgres", action="store_true")
    args = parser.parse_args()
    with (
        tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as folder,
        isolated_postgres() if args.postgres else nullcontext() as pg,
    ):
        verify(Path(folder).resolve(), matrix, pg)
