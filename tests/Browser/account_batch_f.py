"""Compare Web forms, account API and a signed installation of the Skill and CLI on isolated fixtures."""

import argparse
import base64
import gzip
import hashlib
import json
import os
import secrets
import subprocess
import sys
import tempfile
import time
from contextlib import contextmanager, nullcontext
from pathlib import Path

import requests
from account_direct import client
from account_batch_a import ADMIN, isolated_postgres, verify
from bs4 import BeautifulSoup


def fields(values, prefix=""):
    for key, value in values.items() if isinstance(values, dict) else enumerate(values):
        name = f"{prefix}[{key}]" if prefix else str(key)
        if isinstance(value, (list, dict)):
            yield from fields(value, name)
        else:
            yield name, str(value)


@contextmanager
def protocol_fixture(binary, control):
    """Run only the companion project's temporary protocol-5 Go test server."""
    with tempfile.TemporaryDirectory(dir="/tmp", prefix="gf-agent-") as tmp:
        root = Path(tmp)
        env = dict(os.environ, GEOFLOW_COORDINATION_FIXTURE_DIR=tmp)
        child = subprocess.Popen(
            [str(binary.resolve()), "-test.run=^TestCoordinatedSocketFixture$"], env=env, stdout=subprocess.DEVNULL
        )
        try:
            for _ in range(100):
                if (root / "fixture.json").exists() and (root / "agent.sock").is_socket():
                    break
                assert child.poll() is None
                time.sleep(0.1)
            descriptor = json.loads((root / "fixture.json").read_text())
            for k in ("socket", "control_token_file"):
                assert Path(descriptor[k]).resolve().is_relative_to(root.resolve())
            state = json.loads((control / "state.json").read_text())
            state.update(epoch=descriptor["epoch"], host_id=descriptor["host_id"])
            (control / "state.json").write_text(json.dumps(state))
            (control / "test-agent.json").write_text(
                json.dumps({k: descriptor[k] for k in ("socket", "control_token_file")})
            )
            yield root
        finally:
            (root / "stop").touch()
            try:
                assert child.wait(timeout=10) == 0
            finally:
                if child.poll() is None:
                    child.kill()
                    child.wait()


def matrix(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    web_root = base + "/" + ADMIN
    api = base + "/api/v1/management/account"
    source = empty / "action.json"

    fixture = data["governance"]
    specs = fixture["routes"]
    assert len(specs) == 26

    source.touch(mode=0o600)

    def exercise(user, actor, transport, expected, agent):
        superuser = user == "pilot_super_admin"
        manager = user not in ("pilot_staff", "pilot_client")

        reset()
        session = requests.Session()
        session.trust_env = False
        epoch = json.loads((empty.parent / "storage/control/state.json").read_text())["epoch"]
        session.headers["X-GEOFlow-Recovery-Epoch"] = epoch

        def skill(*args, deny=False):
            return json.loads(
                run(sys.executable, helper, *args, "--cli", binary, "--profile", user, isolated=True, reject=deny)
            )

        if transport == "web":

            def csrf(path):
                page = session.get(web_root + path, timeout=20)
                return BeautifulSoup(page.content, "html.parser").select_one("input[name=_token]")["value"]

            session.post(
                web_root + "/login",
                data={"_token": csrf("/login"), "username": user, "password": password},
                timeout=20,
                allow_redirects=False,
            ).raise_for_status()
            csrf_token = csrf("/projects/" + str(data["a"]))
        elif transport == "api":
            login = session.post(
                api + "/sessions",
                json={"username": user, "password": password, "permission_set": "account"},
                timeout=20,
            ).json()["data"]
            session.headers["Authorization"] = "Bearer " + login["token"]
            assert session.get(api + "/session", timeout=20).json()["data"]["admin"]["id"] == actor["actor"]
        else:
            run(
                binary,
                "login",
                "--base-url",
                base,
                "--username",
                user,
                "--password-stdin",
                "--permission-set",
                "account",
                "--profile",
                user,
                "--no-interaction",
                isolated=True,
                stdin=password + "\n",
            )
            assert skill("identity")["admin"]["id"] == actor["actor"]
        seen = {}
        if transport != "web":
            identity = (
                skill("identity") if transport == "skill" else session.get(api + "/session", timeout=15).json()["data"]
            )

        def scalar(sql, *params):
            result = rows(sql, *params)
            assert result, (user, transport, sql)
            return next(iter(result[0].values()))

        def allowed(op):
            guards = specs[op][3]
            if "admin.super" in guards:
                return superuser
            if "admin.permission:site_settings.manage" in guards:
                return manager
            return True

        host = empty.parent / "storage/fake-host"

        def snapshot():
            trace = host / "trace"
            return {
                "admins": rows(
                    "select username,role,project_scope_mode,status,display_name,auth_version from admins order by id"
                ),
                "projects": rows("select admin_id,project_id from project_members order by admin_id,project_id"),
                "grants": rows("select name,abilities from personal_access_tokens where name='PilotGrant'"),
                "words": rows("select word,severity,category from sensitive_words order by id"),
                "host": trace.read_text() if trace.exists() else "",
            }

        def action(op, target=None, form=None, credentials=None, contains=None, reject=None, label=None, query=None):
            method, path, params, _guards = specs[op]
            write = method != "GET"
            name = "content." + op
            deny = not allowed(op)
            key = label or op
            if transport != "web":
                assert identity["catalog"].get(name) == (None if deny else "preview_required" if write else "read"), (
                    user,
                    op,
                )
            if deny:
                target = {
                    p: {"runUuid": "phase-c-history-run", "backupUuid": "phase-c-history-backup"}.get(p, 1)
                    for p in params
                }
                reject = 403
                if op in ("admins.create", "tokens.create", "updater.operations.create"):
                    credentials = {}
            for p in params:
                path = path.replace("{" + p + "}", str(target[p]))
            body = {"target": target or {}, "query": query or {}}
            if write:
                body["form"] = dict(form or {})
                if transport != "skill" and credentials and (transport != "web" or op != "tokens.create"):
                    body["form"].update(credentials)
            download = op == "updater.bootstrap.download"
            rid = secrets.token_hex(12)
            value = {}
            before = snapshot() if reject else None
            if transport == "web":
                kwargs = {"headers": {"Accept": "application/json"}, "timeout": 25, "allow_redirects": False}
                if write:
                    kwargs["data"] = dict(fields(body["form"]), _token=csrf_token, _method=method)
                (host / "redirect").unlink(missing_ok=True)
                response = session.request(method, base + path, params=query, **kwargs)
                status = response.status_code
                if status == 302:
                    assert "login" not in response.headers["Location"] or op == "security-settings.password.update"
                    assert (host / "redirect").read_text() == ("error" if reject == 422 else "ok"), key
                    if reject == 422:
                        status = 422
                    elif op in ("tokens.create", "updater.plan", "security-settings.open"):
                        response = session.get(response.headers["Location"], timeout=20)
                        response.raise_for_status()
                blob = response.content
                if not reject and op in ("tokens.create", "tokens.list", "updater.plan"):
                    page = BeautifulSoup(blob, "html.parser")
                    if op == "tokens.create":
                        value["one_time_secret"] = page.select_one("#new-api-token").get_text(strip=True)
                    elif op == "tokens.list":
                        value["submissionToken"] = page.select_one("input[name=submission_token]")["value"]
                    else:
                        value["plan"] = {
                            field: page.select_one("input[name=" + field + "]")["value"] for field in plan_fields
                        }
            elif transport == "api":

                def call(mode, **extra):
                    return session.post(
                        api + "/actions",
                        headers={"X-Client-Request-Id": rid},
                        timeout=25,
                        json=dict(action=name, mode=mode, input=body, **extra),
                    )

                response = call("preview" if write else "read")
                applied = write and response.ok
                if applied:
                    response = call("apply", plan=response.json()["data"]["plan"])
                status = response.status_code
                if response.ok:
                    value = response.json()["data"]
                    if applied:
                        assert value["operation"] == name
                        if value["state"] == "failed":
                            status = value["result"].get("http_status", 422)
                        value = value["result"]
                    blob = (
                        base64.b64decode(value["bytes"]) if download else json.dumps(value, ensure_ascii=False).encode()
                    )
                else:
                    blob = response.content
            else:
                source.write_text(json.dumps(body))
                args = ["--operation", name, "--input", source]
                output = empty / (rid + ".bin")
                if credentials is not None:
                    private = empty / "credentials.json"
                    private.touch(mode=0o600)
                    private.write_text(json.dumps(credentials))
                    args += ["--credentials-file", private]
                if download:
                    args += ["--output", output]
                preview_deny = deny or reject in (403, 404)
                value = skill("plan" if write else "query", *args, deny=preview_deny)
                if write and not preview_deny:
                    if op == "tokens.create":
                        args += ["--output", output]
                    receipt = skill("commit", *args, "--plan", value["plan"], "--request-id", rid, deny=bool(reject))
                    value = receipt.get("result", receipt)
                    if not reject:
                        assert receipt["state"] == "succeeded"
                        if op != "security-settings.password.update":
                            replay = skill("receipt", "--request-id", rid)
                            assert replay["operation_id"] == receipt["operation_id"]
                            if op == "tokens.create":
                                assert output.stat().st_mode & 0o777 == 0o600
                                secret = output.read_text()
                                assert (
                                    secret
                                    and secret not in json.dumps([receipt, replay])
                                    and "secret_file" not in replay["result"]
                                )
                                value["one_time_secret"] = secret
                            else:
                                assert replay["result"] == value
                if reject:
                    reason = value.get("reason")
                    assert (
                        (deny and reason == "operation_unavailable")
                        or reason
                        in {
                            403: ("forbidden", "http_403", "authorization_denied"),
                            404: ("not_found", "http_404", "resource_not_found"),
                            422: ("validation_failed", "http_422", "validation_error", "action_rejected"),
                        }.get(reject, ())
                        or value.get("outcome") == "rejected"
                    ), (op, reason)
                status = reject or 200
                blob = (
                    output.read_bytes() if download and not reject else json.dumps(value, ensure_ascii=False).encode()
                )
            assert status in ([reject] if reject else [200, 201, 202, 302]), (user, transport, key, status, blob[:260])
            if not reject and op in ("admins.show", "admins.edit-schema"):
                selected = (
                    json.loads((host / "view.json").read_text())["projects"]
                    if transport == "web"
                    else value["selectedProjectIds"]
                )
                assert selected == [data["b" if key == "reassigned" else "a"]]
            if op == "system-updates.history.run.show" and not reject:
                assert b"FinishedPilotRun" in blob and b"hidden-payload" not in blob
            if op == "audit.list" and not reject:
                assert b"FixtureSearchHit" in blob and b"FixtureSearchMiss" not in blob
            if op == "updater.operations.create" and transport != "web" and not deny:
                assert value["host_receipt_required"] and value["parameters"]["request"] == form["client_request_id"]
            if contains:
                assert contains.encode() in blob, (key, contains, blob[:240])
            if download and not reject:
                assert gzip.decompress(blob) == b"isolated updater"
            if before is not None and key != "switch-back.updater.operations.create":
                assert before == snapshot(), key
            if write and not reject:
                current = snapshot()
                if transport == "web":
                    expected[key] = current
                else:
                    assert expected[key] == current, (
                        op,
                        transport,
                        [t for t in current if current[t] != expected[key][t]],
                    )
            result = "denied" if deny else str(reject) if reject else "ok"
            if key == "switch-back.updater.operations.create":
                result = "response_lost"
            if transport == "web":
                expected["status-" + key] = result
            else:
                assert result == expected["status-" + key]
            seen[key] = result
            return value

        if agent:
            action("updater.status", contains=epoch)
            plan_fields = ["plan_id", "plan_sha256", "expected_epoch", "client_request_id", "action"]
            inputs = {"instance_id": fixture["instance"], "expected_epoch": epoch, "action": "backup"}
            plan = action("updater.plan", form=inputs)["plan"]
            assert plan["expected_epoch"] == epoch and plan["action"] == "backup"
            submit = {k: plan[k] for k in plan_fields}
            submit.update(instance_id=fixture["instance"], allow_maintenance=1, confirm_host_access=1)
            for i in range(30):
                descriptor = json.loads((agent / "fixture.json").read_text())
                if descriptor["otp_counter"] == int(time.time() // 30) and time.time() % 30 < 25:
                    break
                time.sleep(0.4)
            credentials = {"password": password, "authorization_code": descriptor["otp"]}
            action("updater.operations.create", form=submit, credentials=credentials)
            action("updater.operations.create", form=submit, credentials=credentials, label="host-replay")
            for i in range(15):
                receipt = action(
                    "updater.status",
                    query={"request": plan["client_request_id"]},
                    label="receipt",
                    contains=plan["client_request_id"],
                )
                state = (
                    json.loads((host / "view.json").read_text())["state"]
                    if transport == "web"
                    else receipt["receipt"]["state"]
                )
                if state == "succeeded":
                    break
                time.sleep(0.3)
            assert state == "succeeded" and (agent / "executions").read_text() == "1", state
            print(user, client() if transport == "skill" else transport, "protocol-5 backup replay succeeded once", flush=True)
            return

        for op in specs:
            if not allowed(op):
                action(op)
        if manager:
            action("security-settings.open")
        if superuser:
            action("admins.list", contains="fixture_guard")
            action("admins.create-schema")
            action("admins.show", {"adminId": fixture["guard"]}, reject=403, label="protect-other-super")
            action(
                "admins.status.update",
                {"adminId": fixture["guard"]},
                {"next_status": "inactive"},
                reject=422,
                label="protect-super-status",
            )
            new_pass = secrets.token_hex(12)
            create = {
                "username": "pilot_created",
                "display_name": "Pilot Created",
                "role": "admin",
                "project_scope_mode": "assigned",
                "project_ids": [data["a"]],
                "ai_config_mode": "independent",
            }
            if transport == "skill":
                unsafe = empty / "unprotected.json"
                unsafe.write_text(json.dumps({"password": "dummy-value", "confirm_password": "dummy-value"}))
                unsafe.chmod(0o644)
                args = ["plan", "--operation", "content.admins.create", "--input", source, "--credentials-file", unsafe]
                source.write_text(json.dumps({"form": create}))
                assert skill(*args, deny=True)["state"] == "unverified"
                unsafe.chmod(0o600)
                source.write_text(json.dumps({"form": dict(create, password="dummy-value")}))
                assert skill(*args, deny=True)["state"] == "unverified"
            action("admins.create", form=create, credentials={"password": new_pass, "confirm_password": new_pass})
            admin_id = scalar("select id from admins where username='pilot_created'")
            target = {"adminId": admin_id}
            action("admins.show", target, contains="pilot_created")
            action("admins.edit-schema", target, contains="pilot_created")
            version = scalar("select ai_config_access_version from admins where id=?", admin_id)
            edit = dict(
                create,
                display_name="Revised",
                project_ids=[data["b"]],
                project_ids_submitted=1,
                status="active",
                expected_ai_config_access_version=version,
                expected_shared_ai_config_owner_id="" if transport == "web" else None,
            )
            action(
                "admins.update",
                target,
                dict(edit, expected_ai_config_access_version=version + 1),
                reject=422,
                label="stale-ai-access",
            )
            action("admins.update", target, edit)
            action("admins.show", target, label="reassigned")
            assert scalar("select project_id from project_members where admin_id=?", admin_id) == data["b"]
            action("admins.status.update", target, {"next_status": "inactive"})
            assert scalar("select status from admins where id=?", admin_id) == "inactive"
            action("admins.status.update", target, {"next_status": "active"}, label="reactivate")
            action("admins.delete", target)
            assert not rows("select id from admins where id=?", admin_id)
            action("admins.delete", {"adminId": actor["actor"]}, reject=422, label="protect-self")
            action(
                "audit.list",
                query={"search": "GovernanceSearchHit", "admin_id": fixture["guard"]},
                contains="GovernanceSearchHit",
            )
            grant = action("tokens.list")
            issue = {"name": "PilotGrant", "scopes": ["articles:read"], "submission_token": grant["submissionToken"]}
            secret = action("tokens.create", form=issue, credentials={"current_password": password})["one_time_secret"]
            tid, plain = secret.split("|", 1)
            assert (
                scalar("select token from personal_access_tokens where id=?", int(tid))
                == hashlib.sha256(plain.encode()).hexdigest()
            )
            assert (
                action(
                    "tokens.create", form=issue, credentials={"current_password": password}, label="duplicate-grant"
                )["one_time_secret"]
                == secret
            )
            assert len(snapshot()["grants"]) == 1
            action("tokens.list", contains="PilotGrant", label="list-grant")
            action("tokens.revoke", {"tokenId": int(tid)})
            assert not snapshot()["grants"]
            action(
                "security-settings.words.create",
                form={
                    "words": "PilotWord",
                    "severity": "warning",
                    "category": "test",
                    "is_enabled": 1,
                    "applies_to": ["title"],
                },
            )
            word = scalar("select id from sensitive_words where word='PilotWord'")
            action("security-settings.words.delete", {"wordId": word})
            assert not rows("select id from sensitive_words where id=?", word)
            action("system-updates.list")
            action("system-updates.list", query={"history": "archived"}, label="archives")
            action("system-updates.history.run.show", {"runUuid": "phase-c-history-run"}, contains="2.4.0")
            action("system-updates.history.backup.show", {"backupUuid": "phase-c-history-backup"}, contains="2.3.0")
            action("system-updates.check")
            action("updater.bootstrap.prepare")
            action("updater.bootstrap.download")
            action("updater.bootstrap.verify")
            action("updater.status", contains="20260916T120000Z-abcdef12")
            plan_fields = ["plan_id", "plan_sha256", "expected_epoch", "client_request_id", "action"]
            for kind in ["backup", "restore", "update", "switch-back"]:
                prefix = "" if kind == "backup" else kind + "."
                inputs = {"instance_id": fixture["instance"], "expected_epoch": "a" * 32, "action": kind}
                if kind == "restore":
                    inputs["recovery_point_id"] = "20260916T120000Z-abcdef12"
                plan = action("updater.plan", form=inputs, label=prefix + "updater.plan")["plan"]
                submit = {field: plan[field] for field in plan_fields}
                submit.update(instance_id=fixture["instance"], allow_maintenance=1, confirm_host_access=1)
                auth = {"password": password, "authorization_code": "123456"}
                if kind == "switch-back":
                    action(
                        "updater.operations.create",
                        form=dict(submit, confirm_host_access=0),
                        credentials=auth,
                        reject=422,
                        label="require-host",
                    )
                if kind == "backup":
                    action(
                        "updater.operations.create",
                        form=dict(submit, allow_maintenance=0),
                        credentials=auth,
                        reject=422,
                        label="require-maintenance",
                    )
                action(
                    "updater.operations.create",
                    form=submit,
                    credentials=auth,
                    label=prefix + "updater.operations.create",
                    reject=422 if kind == "switch-back" else None,
                )
                receipt = action(
                    "updater.status",
                    query={"request": plan["client_request_id"]},
                    label=kind + ".receipt",
                    contains=plan["client_request_id"],
                )
                state = (
                    json.loads((host / "view.json").read_text())["state"]
                    if transport == "web"
                    else receipt["receipt"]["state"]
                )
                assert state == ("recovery_required" if kind == "restore" else "succeeded")
            trace = [json.loads(line) for line in snapshot()["host"].splitlines()]
            assert [r[0] for r in trace] == ["backup", "restore", "update", "switch-back"]
            assert all(r[1] == actor["actor"] for r in trace)
            if transport == "web":
                expected["trace"] = trace
            else:
                assert expected["trace"] == trace
        assert len(fixture["retired"]) == 5
        for name, path in fixture["retired"].items():
            before = snapshot()
            if transport == "web":
                response = session.post(base + path, data={"_token": csrf_token}, timeout=20, allow_redirects=False)
                assert response.status_code == (302 if superuser else 403)
            elif transport == "api":
                denied = session.post(
                    api + "/actions", json={"action": "content." + name, "mode": "preview", "input": {}}, timeout=20
                )
                assert denied.status_code == 403
            else:
                source.write_text("{}")
                assert (
                    skill("plan", "--operation", "content." + name, "--input", source, deny=True)["reason"]
                    == "operation_unavailable"
                )
            assert before == snapshot()
            seen["retired." + name] = "denied"
        updated = secrets.token_hex(20)
        action(
            "security-settings.password.update",
            credentials={"current_password": password, "new_password": updated, "confirm_password": updated},
        )
        if transport == "web":
            assert (
                "/login"
                in session.get(web_root + "/projects/" + str(data["a"]), timeout=20, allow_redirects=False).headers[
                    "Location"
                ]
            )
        elif transport == "api":
            assert session.get(api + "/session", timeout=20).status_code == 401
        else:
            skill("identity", deny=True)
        for challenge, ok in [(password, False), (updated, True)]:
            login = session.post(
                api + "/sessions",
                json={"username": user, "password": challenge, "permission_set": "account"},
                timeout=20,
            )
            assert login.ok == ok
        seen["password-session-rotation"] = "ok"
        assert set(specs) <= set(seen), set(specs) - set(seen)
        if transport == "skill":
            print(json.dumps({"user": user, "checks": seen}), flush=True)

        print(user, client() if transport == "skill" else transport, len(seen), flush=True)

    for user, actor in data["actors"].items():
        if getattr(matrix, "roles", None) and user not in matrix.roles:
            continue
        expected = {}
        for transport in ["web", "api", "skill"]:
            with (
                protocol_fixture(matrix.agent, empty.parent / "storage/control") if matrix.agent else nullcontext()
            ) as agent:
                exercise(user, actor, transport, expected, agent)


ROLES = ("pilot_super_admin", "pilot_owner", "pilot_member", "pilot_staff", "pilot_client")


def check_results(paths):
    catalog = json.loads(
        subprocess.check_output(
            [
                "php",
                "-r",
                r"require 'vendor/autoload.php'; echo json_encode(App\Support\Api\GovernanceCatalog::ROUTES);",
            ],
            cwd=Path(__file__).resolve().parents[2],
        )
    )
    actions = {action for _, _, _, ids in catalog.values() for action in ids.split()}
    assert len(catalog) == 25 and len(actions) == 26
    results = {}
    for path in paths:
        evidence = {}
        for line in Path(path).read_text().splitlines():
            if not line.startswith("{"):
                user, transport, count = line.split()
                assert user in ROLES and transport in {"web", "api", client()}
                evidence.setdefault(user, {})[transport] = int(count)
                continue
            row = json.loads(line)
            user, checks = row["user"], row["checks"]
            assert user in ROLES and user not in results and actions <= checks.keys()
            assert set(checks.values()) <= {"ok", "denied", "403", "404", "422", "response_lost"}
            results[user] = checks
        for user, counts in evidence.items():
            assert counts == {k: len(results[user]) for k in ("web", "api", client())}
        assert evidence and set(evidence) == {
            json.loads(line)["user"] for line in Path(path).read_text().splitlines() if line.startswith("{")
        }
    assert set(results) == set(ROLES)
    return {
        user: {
            "actions": {op: checks[op] for op in sorted(actions)},
            "additional": {op: checks[op] for op in sorted(checks.keys() - actions)},
        }
        for user, checks in results.items()
    }


matrix.content_test = True
matrix.governance_test = True

if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires Python assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("--postgres", action="store_true")
    group = parser.add_mutually_exclusive_group()
    group.add_argument(
        "--agent-test-binary",
        type=Path,
        help="Trusted geoflow-updater Go internal/agent test binary for the socket backup rehearsal",
    )
    group.add_argument("--check-results", nargs="+", metavar="LOG")
    group.add_argument(
        "--roles",
        nargs="+",
        choices=ROLES,
    )
    args = parser.parse_args()
    if args.check_results:
        print(json.dumps(check_results(args.check_results), sort_keys=True))
        sys.exit(0)
    matrix.agent = args.agent_test_binary
    matrix.roles = ["pilot_super_admin"] if matrix.agent else args.roles
    with (
        tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as folder,
        isolated_postgres() if args.postgres else nullcontext() as pg,
    ):
        verify(Path(folder).resolve(), matrix, pg)
