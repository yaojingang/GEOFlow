"""Compare Web forms, account API and a signed installation of the Skill and CLI on isolated fixtures."""

import argparse
import base64
import hashlib
import io
import json
import secrets
import subprocess
import sys
import tempfile
import zipfile
from contextlib import nullcontext
from pathlib import Path
from uuid import uuid4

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

    fixture = data["distribution"]
    specs = fixture["routes"]
    assert len(specs) == 108

    def worker(step):
        return run("php", FIXTURE, "distribution", step)

    csv = empty / "sample.csv"
    csv.write_text("https://example.org/guide,ExternalGuide\n")
    source.touch(mode=0o600)

    def exercise(user, actor, transport, expected):
        superuser = user == "pilot_super_admin"
        manager = user not in ("pilot_staff", "pilot_client")
        operator = user != "pilot_client"
        reset()
        worker("reset")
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
            token = csrf("/projects/" + str(data["a"]))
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
                assert skill("describe", "--operation", "content.city-regions.list")["mode"] == "read"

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
            if "admin.permission:articles.manage" in guards:
                return operator
            if "admin.permission:link_pool.view" in guards:
                return manager
            return True

        def snapshot():
            tables = {
                "distribution_channels": "name,status,domain,last_health_status,description",
                "distribution_channel_secrets": "distribution_channel_id,status",
                "article_distributions": "article_id,status,action,attempt_count",
                "articles": "slug,title,status",
                "hosted_site_profiles": "hostname,serving_status,indexing_status,topic,settings_version",
                "hosted_site_article_assignments": "article_id,status",
                "url_change_requests": "operation,status,new_value",
                "city_subsite_configs": "root_domain,rollout_paused,daily_rollout_limit",
                "city_subsites": "region_adcode,status,slug,indexing_status,custom_theme_key,custom_site_name,intro_title",
                "city_subsite_articles": "city_subsite_id,article_id,status,custom_title,deleted_at is not null as removed",
                "topics": "site_key,title,draft_version",
                "link_pool_targets": "display_title,status,priority,health_status",
                "link_pool_import_batches": "created_by,undone_at is not null as undone",
                "link_campaigns": "name,status,revision",
                "site_settings where setting_key in ('article_recommendations','link_pool_emergency_disabled')": "setting_key,setting_value",
                "link_pool_theme_adaptations": "site_key,status,phase",
            }
            if isinstance(db, DisposablePostgres):
                with db.connect("batch_a") as conn:
                    with conn.pipeline():
                        queries = {
                            t: conn.execute(f"select {cols} from {t} order by 1,2") for t, cols in tables.items()
                        }
                    return {t: query.fetchall() for t, query in queries.items()}
            return {t: rows(f"select {cols} from {t} order by 1,2") for t, cols in tables.items()}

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
            if "action" in params:
                params = [p for p in params if p != "action"]
                path = path.replace("{action}", op.split(".")[-1])
            if deny:
                target = {
                    p: {
                        "item": fixture["item"],
                        "citySubsite": fixture["city"],
                        "subsite": fixture["city"],
                        "hostedSite": data["channel"],
                    }.get(p, str(uuid4()) if p in ("batchId", "adaptationId") else 1)
                    for p in params
                }
                reject = 403
            body = {"target": target or {}, "query": query or {}}
            assert set(params) == set(body["target"]), (op, params, target)
            for p, v in body["target"].items():
                path = path.replace("{" + p + "}", str(v))
            if write:
                body["form"] = form or {}
            parts = [(upload.name, upload.read_bytes())] if upload else []
            download = op in ("hosted-sites.permalinks.migration-map", "link-pool.dashboard.export")
            private = op in (
                "channels.create",
                "channels.secret.reveal",
                "channels.secret.rotate",
                "channels.package.download",
                "link-pool.imports.errors",
            )
            binary_file = op in ("channels.package.download", "link-pool.imports.errors")
            rid = secrets.token_hex(12)
            value = {}
            before = snapshot() if reject and write else None
            if transport == "web":
                kwargs = {"headers": {"Accept": "application/json"}, "timeout": 25, "allow_redirects": False}
                if write:
                    kwargs["data"] = dict(fields(body["form"]), _token=token, _method=method)
                    if ".batch." in op:
                        kwargs["data"]["action"] = op.split(".")[-1].replace("-", "_")
                kwargs["params"] = query
                if parts:
                    kwargs["files"] = [("file", part) for part in parts]
                response = session.request("POST" if write else "GET", base + path, **kwargs)
                if op == "hosted-sites.permalinks.migration-map" and not reject:
                    assert response.status_code == 302 and response.headers["Location"].startswith(web_root + "/")
                    response = session.get(response.headers["Location"], timeout=25, allow_redirects=False)
                status = response.status_code
                if status == 302:
                    assert "login" not in response.headers["Location"]
                if response.headers.get("Content-Type", "").startswith("application/json"):
                    value = response.json()
                    value = value.get("data", value)
                blob = response.content
                if not reject and op == "channels.deletion.preview":
                    tag = BeautifulSoup(blob, "html.parser").select_one("input[name=impact_fingerprint]")
                    if tag:
                        value = {"impact": {"impact_fingerprint": tag["value"]}}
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
                        if private and not reject:
                            receipt = session.get(api + "/receipts/" + rid, timeout=20).json()["data"]
                            assert value["one_time_file" if binary_file else "one_time_secret"]
                            assert not {"one_time_file", "one_time_secret"}.intersection(receipt["result"])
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
                preview_deny = deny or reject == 404
                value = skill("plan" if write else "query", *args, deny=preview_deny)
                if write and not preview_deny:
                    if private:
                        args += ["--output", output]
                    receipt = skill("commit", *args, "--plan", value["plan"], "--request-id", rid, deny=bool(reject))
                    value = receipt.get("result", receipt)
                    if not reject:
                        assert receipt["state"] == "succeeded"
                        replay = skill("receipt", "--request-id", rid)
                        assert replay["operation_id"] == receipt["operation_id"]
                        if private:
                            assert not {"one_time_file", "one_time_secret"}.intersection(
                                set(value) | set(replay["result"])
                            )
                            assert output.stat().st_mode & 0o077 == 0 and output.stat().st_size > 0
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
            assert status in ([reject] if reject else [200, 201, 202, 302]), (
                user,
                transport,
                key,
                status,
                blob[:200] if not private else "",
            )
            if contains:
                assert contains.encode() in blob, (op, transport, contains)
            if hidden:
                assert hidden.encode() not in blob, (op, transport, hidden)
            if (download or binary_file) and not reject:
                if binary_file and transport != "web":
                    blob = output.read_bytes() if transport == "skill" else base64.b64decode(value["one_time_file"])
                    assert hashlib.sha256(blob).hexdigest() == value["sha256"]
                assert blob
                if op == "channels.package.download":
                    assert zipfile.ZipFile(io.BytesIO(blob)).testzip() is None
                elif transport == "web":
                    expected[key + "-file"] = blob
                else:
                    assert expected[key + "-file"] == blob, op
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
        city = fixture["city"]
        other = fixture["other"]
        article = fixture["article"]
        action("city-regions.list")
        action("subsite-contents.list", contains="CityProof", hidden="PrivateBody")
        action("subsite-contents.list", query={"subsite_id": other}, hidden="CityProof", label="filtered")
        if operator:
            item = {"item": fixture["item"]}
            intro = {"subsite": city}
            for suffix in ["edit-context", "edit-schema"]:
                action("subsite-contents.articles." + suffix, item, contains="PrivateBody")
                action("subsite-contents.intros." + suffix, intro)
            action("subsite-contents.articles.update", item, {"status": "draft", "custom_title": "Revised"})
            action(
                "subsite-contents.intros.update",
                intro,
                {"intro_title": "GuideIntro", "intro_summary": "Summary", "intro_content": "Body"},
            )
            action("subsite-contents.articles.manual-assign", form={"article_id": article + 1, "adcodes": ["110100"]})
            action("subsite-contents.topics.copy", form={"source_topic_id": fixture["topic"], "adcodes": ["110100"]})
            action("subsite-contents.list", query={"tab": "topics"}, contains="GuideD", label="topics")
            action("subsite-contents.list", query={"tab": "intros"}, contains="GuideIntro", label="intros")
            for verb in ["publish", "hide", "transfer", "delete"]:
                action(
                    "subsite-contents.articles.batch." + verb,
                    form={"item_ids": [item["item"]], "target_subsite_id": other},
                )
        if manager:
            for suffix in [
                "overview",
                "targets.list",
                "imports.schema",
                "campaigns.list",
                "campaigns.create-schema",
                "preview",
                "dashboard",
                "dashboard.export",
                "settings.show",
            ]:
                action("link-pool." + suffix, query={"site": "primary"})
            if not superuser:
                for suffix in ["show", "edit-schema"]:
                    action("link-pool.campaigns." + suffix, {"campaignId": fixture["campaign"]}, contains="DraftD")
                action("link-pool.theme-adaptations.show", {"adaptationId": fixture["sample"]}, contains="failed")
        if superuser:
            action("link-pool.imports.preflight", upload=csv, contains="ExternalGuide")
            action("link-pool.imports.errors", form={"links": "not-a-url,Bad"})
            action("link-pool.imports.create", upload=csv, form={"ack_titles": 1})
            tid = scalar("select id from link_pool_targets")
            target = {"targetId": tid}
            action(
                "link-pool.targets.update", target, {"display_title": "RevisedLink", "priority": 5, "status": "active"}
            )
            action("link-pool.targets.check", target)
            action(
                "link-pool.settings.update",
                form={
                    "site_key": "primary",
                    "heading": "Links",
                    "default_limit": 4,
                    "rotation_hours": 24,
                    "revision": 0,
                    "enabled": 1,
                },
            )
            action(
                "link-pool.campaigns.draft.save",
                form={
                    "source_site_key": "primary",
                    "name": "CampaignD",
                    "mode": "manual",
                    "priority": 10,
                    "limit": 4,
                    "scope": "all",
                    "target_ids": [tid],
                    "base_revision": 0,
                },
            )
            campaign = {"campaignId": scalar("select max(id) from link_campaigns")}
            for suffix in ["show", "edit-schema", "publish", "pause"]:
                action("link-pool.campaigns." + suffix, campaign)
            action("link-pool.imports.undo", {"batchId": str(scalar("select id from link_pool_import_batches"))})
            action("link-pool.emergency.update", form={"disabled": 1})
            action("link-pool.emergency.update", form={"disabled": 0}, label="restore")
            for suffix in ["list", "settings.show"]:
                action("city-subsites." + suffix)
            action(
                "city-subsites.settings.update",
                form={
                    "root_domain": "pilot.test",
                    "scheme": "https",
                    "enabled": 1,
                    "rollout_mode": "immediate",
                    "daily_rollout_limit": 7,
                    "rollout_order": "adcode_asc",
                    "min_articles_before_index": 1,
                    "theme_mode": "inherit_primary",
                },
            )
            action("city-subsites.wildcard.check", form={"sample_slug": "local"})
            action("city-subsites.bind", form={"adcodes": ["320100", "330100"]})
            action("city-subsites.rollout.run", form={"action": "toggle_pause"})
            first = scalar("select id from city_subsites where region_adcode='320100'")
            second = scalar("select id from city_subsites where region_adcode='330100'")
            single = {"citySubsite": first}
            action("city-subsites.show", single)
            action(
                "city-subsites.update",
                single,
                {"slug": "city-d", "custom_site_name": "NewCity", "indexing_status": "noindex"},
            )
            for verb in ["pause", "launch", "index", "noindex", "offline", "set-theme", "remove"]:
                if verb != "set-theme":
                    action("city-subsites." + verb, single)
                action("city-subsites.batch." + verb, form={"subsite_ids": [second], "theme_key": "default"})
            action("hosted-sites.create-schema")
            host = {
                "name": "SiteD",
                "hostname": "alpha.sites.test",
                "topic": "GEO",
                "locale": "zh_CN",
                "timezone": "Asia/Shanghai",
                "daily_publish_limit": 3,
                "min_publish_interval_minutes": 0,
                "min_articles_before_index": 1,
                "template_key": "default",
                "site_description": "Description",
                "about_title": "About",
                "about_content": "Site information",
                "contact_email": "alpha@example.test",
            }
            action("hosted-sites.create", form=host)
            site = {"hostedSite": scalar("select distribution_channel_id from hosted_site_profiles")}
            for suffix in ["show", "edit-context", "edit-schema"]:
                action("hosted-sites." + suffix, site, contains="SiteD")
            action("hosted-sites.list", contains="SiteD")
            action("hosted-sites.update", site, dict(host, topic="Revised"))
            action("hosted-sites.preflight", site)
            action("hosted-sites.activate", site)
            assert scalar("select serving_status from hosted_site_profiles") == "online"
            action(
                "link-pool.campaigns.copy",
                campaign,
                {"site_key": "hosted:" + str(scalar("select id from hosted_site_profiles"))},
            )
            worker("bind")
            action("hosted-sites.articles.assign", site, {"article_id": actor["article"]})
            assert scalar("select count(*) from hosted_site_article_assignments") == 1
            action("hosted-sites.indexing", site, {"indexing_status": "noindex"})
            action("hosted-sites.permalinks.preview", site, {"pattern": "/news/{id}-{slug}.html"})
            change = json.loads(worker("change"))
            action("hosted-sites.permalinks.migration-map", site, query={"change_id": change["change_id"]})
            action("hosted-sites.permalinks.activate", site, change)
            for suffix in ["maintenance", "pause"]:
                action("hosted-sites." + suffix, site)
            action("hosted-sites.archive", site, {"hostname": host["hostname"]})
            assert scalar("select serving_status from hosted_site_profiles") == "archived"
            for suffix in ["list", "create-schema", "jobs.list"]:
                action("channels." + suffix)
            job = {"distributionId": fixture["job"]}
            for suffix in ["show", "edit-schema", "retry"]:
                action("channels.jobs." + suffix, job)
            action("channels.jobs.update", job, {"title": "RevisionD", "content": "New text"})
            action("channels.jobs.delete", job)
            channel_form = {
                "name": "AgentD",
                "domain": "https://example.com",
                "endpoint_url": "https://example.com",
                "template_key": "default",
                "status": "active",
            }
            action("channels.create", form=channel_form)
            cid = scalar("select id from distribution_channels where name='AgentD'")
            channel = {"channelId": cid}
            for suffix in ["show", "edit-context", "edit-schema", "pause", "activate"]:
                action("channels." + suffix, channel)
            action(
                "channels.update",
                {"channelId": data["channel"]},
                dict(
                    channel_form,
                    name="Pilot receiver",
                    domain="https://receiver.invalid",
                    endpoint_url="https://receiver.invalid",
                    description="updated",
                    status="paused",
                ),
            )
            assert scalar("select description from distribution_channels where name='Pilot receiver'") == "updated"
            action("channels.secret.rotate", channel)
            action("channels.secret.reveal", channel, {"password": password})
            action("channels.package.download", channel, {"package_password": password})
            action("channels.health", channel)
            assert scalar("select last_health_status from distribution_channels where name='AgentD'") == "ok"
            action("channels.frontend.refresh", channel)
            for scope in ["", "selected.", "all."]:
                for verb in ["preview", "apply"]:
                    payload = {} if verb == "preview" else {"frontend_sync_confirmed": 1}
                    if scope == "selected.":
                        payload["channel_ids"] = [cid]
                    action("channels.settings-sync." + scope + verb, None if scope else channel, payload)
            action("channels.deletion.preview", channel)
            action("channels.deletion.prepare", channel)
            action("channels.deletion.cancel", channel)
            action("channels.deletion.prepare", channel, label="prepare-again")
            impact = action("channels.deletion.preview", channel, label="locked-preview")["impact"]
            deletion = {
                "impact_fingerprint": impact["impact_fingerprint"],
                "current_password": password,
                "confirmation_name": "AgentD",
                "ack_remote_content": 1,
                "ack_history": 1,
                "ack_credentials": 1,
                "ack_task_changes": 1,
            }
            action(
                "channels.delete",
                channel,
                dict(deletion, impact_fingerprint="0" * 64),
                reject=422,
                label="stale-impact",
            )
            action("channels.delete", channel, deletion)
            assert not scalar("select count(*) from distribution_channels where name='AgentD'")
            worker("theme")
            action("link-pool.theme-adaptations.create", form={"site_key": "primary"})
            adaptation = {
                "adaptationId": str(scalar("select id from link_pool_theme_adaptations where status='queued'"))
            }
            worker("run")
            action("link-pool.theme-adaptations.show", adaptation, contains="completed")
            action("link-pool.theme-adaptations.rollback", adaptation)
            assert scalar("select count(*) from link_pool_theme_adaptations where status='rolled_back'") == 1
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
                r"require 'vendor/autoload.php'; echo json_encode(App\Support\Api\DistributionCatalog::ROUTES);",
            ],
            cwd=Path(__file__).resolve().parents[2],
        )
    )
    actions = {action for _, _, _, ids in catalog.values() for action in ids.split()}
    assert len(catalog) == 88 and len(actions) == 108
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
matrix.distribution_test = True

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
