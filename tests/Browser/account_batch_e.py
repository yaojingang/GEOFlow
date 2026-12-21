"""Compare Web forms, account API and a signed installation of the Skill and CLI on isolated fixtures."""

import argparse
import base64
import hashlib
import io
import json
import re
import secrets
import subprocess
import sys
import tempfile
import zipfile
from contextlib import nullcontext
from pathlib import Path

import requests
from account_direct import client
from account_batch_a import ADMIN, DisposablePostgres, isolated_postgres, verify
from account_task_pilot import FIXTURE
from bs4 import BeautifulSoup


def fields(values, prefix=""):
    for key, value in values.items() if isinstance(values, dict) else enumerate(values):
        name = f"{prefix}[{key}]" if prefix else str(key)
        if isinstance(value, (list, dict)):
            yield from fields(value, name)
        else:
            yield name, str(value)


def matrix(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    web_root = base + "/" + ADMIN
    api = base + "/api/v1/management/account"
    source = empty / "action.json"

    fixture = data["site"]
    specs = fixture["routes"]
    assert len(specs) == 58

    def worker(step):
        return run("php", FIXTURE, "site", step)

    source.touch(mode=0o600)

    def exercise(user, actor, transport, expected):
        superuser = user == "pilot_super_admin"
        manager = user not in ("pilot_staff", "pilot_client")
        operator = user != "pilot_client"
        reset()
        session = requests.Session()
        session.trust_env = False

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
            if operator:
                assert skill("describe", "--operation", "content.analytics.content")["mode"] == "read"

        specs = dict(fixture["routes"])
        if superuser:
            specs["url-changes.show"] = [
                "GET",
                "/" + ADMIN + "/url-changes/{urlChange}",
                ["urlChange"],
                ["admin.super"],
            ]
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
            if "admin.permission:dashboard.view" in guards:
                return operator
            return True

        def snapshot():
            tables = {
                "site_settings where setting_key in ('site_name','analytics_code','active_theme','friend_links','ai_workspace_runtime_enabled','homepage_modules','article_detail_ads','article_detail_text_ads','theme_library_state')": "setting_key,setting_value",
                "sensitive_words": "word,severity,is_enabled",
                "url_change_requests": "operation,status,new_value",
                "ai_visibility_topics": "name,description",
                "ai_visibility_runs": "keyword,status,ai_visibility_topic_id",
                "ai_visibility_competitors": "name,is_active",
                "site_theme_replications": "theme_id,status,current_version,generated_files_json is null as draft_missing",
                "jobs": "queue,attempts",
            }
            if isinstance(db, DisposablePostgres):
                with db.connect("batch_a") as conn:
                    with conn.pipeline():
                        queries = {
                            t: conn.execute(f"select {cols} from {t} order by 1,2") for t, cols in tables.items()
                        }
                    result = {t: query.fetchall() for t, query in queries.items()}
            else:
                result = {t: rows(f"select {cols} from {t} order by 1,2") for t, cols in tables.items()}
            for table, records in result.items():
                if table.startswith("site_settings"):
                    for record in records:
                        if record["setting_key"] == "homepage_modules":
                            modules = json.loads(record["setting_value"])
                            for module in modules:
                                module.pop("id", None)
                            record["setting_value"] = modules
            return result

        def action(
            op, target=None, form=None, upload=None, contains=None, hidden=None, reject=None, label=None, query=None
        ):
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
                    p: {"token": "a" * 40, "page": "home", "themeId": "fixture-theme"}.get(p, 1)
                    for p in params
                    if p != "sitePath"
                }
                if op == "theme-packages.imports.create":
                    upload = empty / "test.zip"
                    upload.write_bytes(b"unauthorized")
                reject = 403
            target = dict(target or {})
            for p in params:
                path = path.replace("{" + p + "?}", str(target.get(p, ""))).replace(
                    "{" + p + "}", str(target.get(p, ""))
                )
            path = path.rstrip("/")
            if "token" in target:
                target["request_id"] = target.pop("token")
            body = {"target": target, "query": query or {}}
            if write:
                body["form"] = form or {}
            parts = [(upload.name, upload.read_bytes())] if upload else []
            download = op in (
                "site.permalinks.migration-map",
                "theme-packages.exports.download",
                "theme-replications.package.download",
                "themes.builtin.preview-frame",
                "themes.installed.preview-frame",
                "theme-replications.preview",
            )
            rid = secrets.token_hex(12)
            value = {}
            before = snapshot() if reject and write else None
            if transport == "web":
                kwargs = {"headers": {"Accept": "application/json"}, "timeout": 25, "allow_redirects": False}
                if write:
                    kwargs["data"] = dict(fields(body["form"]), _token=csrf_token, _method=method)
                    if op.startswith("site.themes."):
                        kwargs["data"]["library_action"] = op.split(".")[-1].replace("-", "_")
                kwargs["params"] = query
                if parts:
                    kwargs["files"] = [("package_file", part) for part in parts]
                response = session.request("POST" if write else "GET", base + path, **kwargs)
                if op == "site.permalinks.migration-map" and not reject:
                    assert response.status_code == 302 and response.headers["Location"].startswith(web_root + "/")
                    response = session.get(response.headers["Location"], timeout=25, allow_redirects=False)
                status = response.status_code
                if status == 302:
                    assert "login" not in response.headers["Location"]
                if response.headers.get("Content-Type", "").startswith("application/json"):
                    value = response.json()
                    value = value.get("data", value)
                blob = response.content
                if op == "url-changes.show":
                    page = BeautifulSoup(blob, "html.parser")
                    value = {
                        "credential": page.select_one("input[name=credential]")["value"],
                        "phrase": page.select_one(".url-risk-dialog__phrase").get_text(strip=True),
                    }
                if not reject and op == "theme-packages.imports.create":
                    value = {"token": response.headers["Location"].split("/")[-1]}
                if not reject and op == "theme-packages.exports.create":
                    value = {"token": re.search(rb"exports/([a-zA-Z0-9]{40})", blob).group(1).decode()}
            elif transport == "api":

                def call(mode, **extra):
                    envelope = dict(action=name, mode=mode, input=body, **extra)
                    kwargs = {"json": envelope}
                    if parts:
                        files = [{"name": n, "sha256": hashlib.sha256(b).hexdigest()} for n, b in parts]
                        body["upload"] = files[0]
                        kwargs = {
                            "data": {"envelope": json.dumps(envelope)},
                            "files": [("image", p) for p in parts],
                        }
                    return session.post(api + "/actions", headers={"X-Client-Request-Id": rid}, timeout=25, **kwargs)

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
                if upload:
                    args += ["--upload", upload]
                if download:
                    args += ["--output", output]
                preview_deny = deny or reject in (403, 404)
                value = skill("plan" if write else "query", *args, deny=preview_deny)
                if write and not preview_deny:
                    receipt = skill("commit", *args, "--plan", value["plan"], "--request-id", rid, deny=bool(reject))
                    value = receipt.get("result", receipt)
                    if not reject:
                        assert receipt["state"] == "succeeded"
                        replay = skill("receipt", "--request-id", rid)
                        assert replay["operation_id"] == receipt["operation_id"]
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
            assert status in ([reject] if reject else [200, 201, 202, 302]), (
                user,
                transport,
                key,
                status,
                blob[:300],
            )
            if not reject and query and "project_id" in query:
                metrics_key = key + "-metrics"
                if transport == "web":
                    metrics = empty.parent / "storage/web-metrics.json"
                    path, counts = json.loads(metrics.read_text())
                    metrics.unlink()
                    assert counts, (op, path)
                    expected[metrics_key] = (path, counts)
                else:
                    path, counts = expected[metrics_key]
                    actual = value
                    for field in path.split("."):
                        actual = actual[field]
                    assert actual == counts, (op, path, actual, counts)
            if transport != "web" and not reject and query and "project_id" in query:
                scope = value["projectScope"]
                assert scope["project_id"] == str(query["project_id"])
                visible = {p["id"] for p in scope["projects"]}
                assert data["a"] in visible and (data["b"] in visible) == (user in ("pilot_super_admin", "pilot_owner"))
                if op == "analytics.traffic":
                    assert value["logSummary"]["kpis"]["pv"] == (1 if query["project_id"] == data["a"] else 0)
                if op == "analytics.distribution":
                    assert value["summary"]["kpis"]["total"] == (1 if query["project_id"] == data["a"] else 0)
                if op == "analytics.leads":
                    assert value["filters"]["lead_preset"] == "7d"
                    assert value["summary"]["kpis"]["submissions"] == (52 if query["project_id"] == data["a"] else 0)
            if contains:
                assert contains.encode() in blob, (op, transport, contains)
            if hidden:
                assert hidden.encode() not in blob, (op, transport, hidden)
            if (
                transport != "web"
                and not reject
                and op in ("theme-packages.imports.create", "theme-packages.exports.create")
            ):
                assert b"package_handle" not in blob and b'"token"' not in blob
                value = {"token": rid}
            if not reject and transport != "web":
                assert all(
                    path.encode() not in blob
                    for path in (
                        str(Path(__file__).resolve().parents[2]),
                        "geoflow-workflow-browser-",
                        "views_path",
                        "assets_path",
                    )
                ), op
            if download and not reject:
                assert blob
                if op.endswith("download"):
                    archive = zipfile.ZipFile(io.BytesIO(blob))
                    assert archive.testzip() is None
                    signature = sorted(archive.namelist())
                elif op.endswith("migration-map"):
                    signature = blob
                else:
                    signature = BeautifulSoup(blob, "html.parser").title
                    signature = signature.get_text() if signature else len(blob) > 20
                if transport == "web":
                    expected[key + "-file"] = signature
                else:
                    assert signature == expected[key + "-file"], op
            if before is not None:
                assert before == snapshot(), key
            result = "denied" if deny else str(reject) if reject else "ok"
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
            seen[key] = result
            return value

        for op in specs:
            if not allowed(op):
                action(op)
        for op in (
            "analytics.overview",
            "analytics.content",
            "analytics.leads",
            "analytics.traffic",
            "analytics.distribution",
            "visibility.overview",
            "dashboard.list",
        ):
            if allowed(op):
                filters = {"lead_preset": "7d"} if op == "analytics.leads" else {}
                action(
                    op,
                    query=dict(filters, project_id=data["a"]),
                    hidden="ScopeBeta",
                    contains={"analytics.content": "ScopeAlpha", "analytics.leads": "Fixture "}.get(op),
                )
                scoped = user not in ("pilot_super_admin", "pilot_owner")
                action(
                    op,
                    query=dict(filters, project_id=data["b"]),
                    label=op + "-beta",
                    reject=403 if scoped else None,
                    hidden="Fixture " if op == "analytics.leads" else "ScopeAlpha",
                    contains="ScopeBeta" if not scoped and op == "analytics.content" else None,
                )
            if op == "analytics.content":
                action(
                    op,
                    query={"project_id": "all"},
                    label=op + "-all",
                    contains="ScopeAlpha" if scoped else "ScopeBeta",
                    hidden="ScopeBeta" if scoped else None,
                )
        if manager:
            action("site.settings.show", contains="OldTrackingTag")
            action(
                "site.settings.update",
                form={
                    "site_name": "PilotSite",
                    "admin_base_path": ADMIN,
                    "analytics_code": "<script>NewTrackingTag()</script>",
                },
            )
            assert "PilotSite" == scalar("select setting_value from site_settings where setting_key='site_name'")
            assert ("NewTrackingTag" if superuser else "OldTrackingTag") in scalar(
                "select setting_value from site_settings where setting_key='analytics_code'"
            )
            action("site.friend-links.show")
            link = {
                "name": "Partner",
                "url": "https://example.com",
                "sort_order": 0,
                "enabled": 1,
                "target": "_blank",
                "relationship": "regular",
            }
            action(
                "site.friend-links.update",
                form={
                    "friend_links": {
                        "expected_revision": fixture["revision"],
                        "enabled": 1,
                        "link_count": 1,
                        "links": [link],
                    }
                },
            )
            action("site.homepage.show")
            action(
                "site.homepage.update",
                form={
                    "homepage_modules": [
                        {
                            "type": "custom_html",
                            "enabled": 1,
                            "sort_order": 10,
                            "title": "Sample",
                            "custom_html": "<p>Sample</p>",
                        }
                    ]
                },
            )
            action("site.homepage.preset.apply", form={"homepage_preset": "enterprise_brand", "preset_mode": "replace"})
            design = {"modules": [{"kind": "hero", "headline": "PilotHero", "copy": "PilotSite", "order": 10}]}
            action("site.homepage.import", form={"homepage_design_json": json.dumps(design), "import_mode": "replace"})
            ad = {
                "id": "sample",
                "name": "PilotAd",
                "badge": "Demo",
                "title": "Demo",
                "copy": "Read",
                "button_text": "Open",
                "button_url": "/demo",
                "enabled": 1,
            }
            action("site.ads.update", form={"ads": [ad]})
            module = {
                "id": "bottom",
                "name": "PilotText",
                "enabled": 1,
                "placement": "content_bottom",
                "sort_order": 1,
                "links": [{"id": "link", "text": "Open", "url": "/offers"}],
            }
            action("site.text-ads.update", form={"text_ad_modules": [module]})
            action("site.settings.show", contains="PilotText", label="check-ads")
            action("security.sensitive-words.list")
            builtin = "geoflow-template-08-section-blue"
            action("site.theme.bind", form={"active_theme": builtin})
            assert scalar("select setting_value from site_settings where setting_key='active_theme'") == builtin
            if not superuser:
                assert worker("install") == "done"
                action("site.theme.bind", form={"active_theme": "fixture-theme"}, reject=403, label="installed-bind")
        if superuser:
            action("workspace.runtime.update", form={"enabled": 1})
            word = {"severity": "warning", "category": "pilot", "is_enabled": 1, "applies_to": ["title"]}
            action("security.sensitive-words.create", form=dict(word, words="PilotWord"))
            target = {"wordId": scalar("select id from sensitive_words where word='PilotWord'")}
            action("security.sensitive-words.update", target, dict(word, word="PilotWordTwo", severity="blocked"))
            action("security.sensitive-words.delete", target)
            action("visibility.search", form={"query": "VisibilityQuery"})
            run_id = scalar("select id from ai_visibility_runs where keyword='VisibilityQuery'")
            action("visibility.terms.assign-topic", form={"run_id": run_id, "topic_id": fixture["topic"]})
            action(
                "visibility.overview",
                query={"ai_run": run_id, "project_id": "all"},
                contains="VisibilityQuery",
                label="selected-run",
            )
            action("visibility.terms.refresh")
            action("visibility.collect", form={"keyword_ids": [fixture["keyword"]]})
            action("visibility.competitors.create", form={"name": "PeerBrand", "aliases": "Partner"})
            competitor = scalar("select id from ai_visibility_competitors where name='PeerBrand'")
            action("visibility.competitors.detect")
            action("visibility.competitors.delete", {"competitor": competitor})
            action("site.permalinks.preview", form={"pattern": "/news/{id}-{slug}.html"})
            change_id = worker("change")
            report = action("url-changes.show", {"urlChange": change_id})
            change = {"change_id": change_id, "confirmation": report["phrase"], "credential": report["credential"]}
            action("site.permalinks.migration-map", query={"change_id": change["change_id"]})
            action("site.permalinks.activate", form=change)
            action("themes.builtin.preview", {"themeId": builtin, "page": "home"})
            action("themes.builtin.preview-frame", {"themeId": builtin})
            for mode in ("archive", "restore"):
                action("site.themes." + mode, form={"theme_ids": ["geoflow-template-20-research-journal"]})
            action("theme-packages.imports.create-schema")
            package = empty / "theme.zip"
            package.write_bytes(base64.b64decode(worker("sample")))
            token = action("theme-packages.imports.create", upload=package)
            action("theme-packages.imports.inspect", token, contains="fixture-theme")
            reviewed = action("theme-packages.imports.file", dict(token, fileIndex=0))
            if transport != "web":
                assert reviewed["file"]["path"] and (reviewed["source"] or reviewed["image"])
            action("theme-packages.imports.install", token, {"trusted_source": 1}, contains="fixture-theme")
            installed = {"themeId": "fixture-theme"}
            action(
                "site.settings.show",
                query={"theme_source": "installed", "theme_tab": "personal"},
                label="installed-library",
                contains="fixture-theme",
            )
            action("themes.installed.preview", dict(installed, page="home"))
            action("themes.installed.preview-frame", installed)
            action("site.theme.bind", form={"active_theme": "fixture-theme"}, label="installed-bind")
            assert scalar("select setting_value from site_settings where setting_key='active_theme'") == "fixture-theme"
            action("site.theme.bind", form={"active_theme": builtin}, label="builtin-restore")
            assert scalar("select setting_value from site_settings where setting_key='active_theme'") == builtin
            export = action("theme-packages.exports.create", form={"theme_id": "fixture-theme"})
            action("theme-packages.exports.download", export)
            action("theme-replications.create-schema")
            action(
                "theme-replications.create",
                form={
                    "name": "PilotDesign",
                    "theme_id": "pilot-design",
                    "ai_model_id": fixture["model"],
                    "home_url": "https://example.com/",
                    "category_url": "https://example.com/blog",
                    "article_url": "https://example.com/blog/demo",
                    "style_preference": "content_site",
                    "compliance_ack": 1,
                },
            )

            def replication(theme):
                return {"replicationId": scalar("select id from site_theme_replications where theme_id=?", theme)}

            item = replication("pilot-design")
            assert worker("generate") == "done"
            action("theme-replications.show", item, contains="pilot-design")
            action("theme-replications.status", item, contains="ready")
            action("theme-replications.preview", dict(item, page="home"))
            action("theme-replications.copy", item, {"name": "PilotCopy", "theme_id": "pilot-copy"})
            assert worker("fail") == "done"
            action("theme-replications.retry", replication("pilot-copy"))
            action("theme-replications.iterate", item, {"feedback": "Larger spacing"})
            assert worker("generate") == "done"
            assert (
                scalar(
                    "select current_version from site_theme_replications where theme_id='pilot-design' and status='ready'"
                )
                == 2
            )
            assert scalar("select status from site_theme_replications where theme_id='pilot-copy'") == "queued"
            action("theme-replications.package.build", item)
            action("theme-replications.package.download", item)
            action("theme-replications.archive", item)
            action("theme-replications.drafts.delete", item)
            assert (
                scalar(
                    "select count(*) from site_theme_replications where theme_id='pilot-design' and status='archived' and generated_files_json is null and preview_snapshot_json is null"
                )
                == 1
            )
        assert set(specs) <= set(seen), set(specs) - set(seen)
        if transport == "skill":
            print(json.dumps({"user": user, "checks": seen}), flush=True)

        print(user, client() if transport == "skill" else transport, len(seen), flush=True)

    for user, actor in data["actors"].items():
        if getattr(matrix, "roles", None) and user not in matrix.roles:
            continue
        expected = {}
        for transport in ["web", "api", "skill"]:
            exercise(user, actor, transport, expected)


ROLES = ("pilot_super_admin", "pilot_owner", "pilot_member", "pilot_staff", "pilot_client")


def check_results(paths):
    catalog = json.loads(
        subprocess.check_output(
            [
                "php",
                "-r",
                r"require 'vendor/autoload.php'; echo json_encode(App\Support\Api\SiteCatalog::ROUTES);",
            ],
            cwd=Path(__file__).resolve().parents[2],
        )
    )
    actions = {action for _, _, _, ids in catalog.values() for action in ids.split()}
    assert len(catalog) == 57 and len(actions) == 58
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
            assert set(checks.values()) <= {"ok", "denied", "403", "404", "422"}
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
matrix.site_test = True

if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires Python assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("--postgres", action="store_true")
    group = parser.add_mutually_exclusive_group()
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
    matrix.roles = args.roles
    with (
        tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as folder,
        isolated_postgres() if args.postgres else nullcontext() as pg,
    ):
        verify(Path(folder).resolve(), matrix, pg)
