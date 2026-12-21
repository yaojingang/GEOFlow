"""Compare Web forms, account API and a signed installation of the Skill and CLI on isolated fixtures."""

import argparse
import base64
import hashlib
import json
import secrets
import subprocess
import sys
import tempfile
from contextlib import nullcontext
from pathlib import Path
from uuid import uuid4

import requests
from account_direct import client
from account_batch_a import ADMIN, DisposablePostgres, isolated_postgres, verify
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
    png = empty / "pixel.png"
    png.write_bytes(
        base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=")
    )
    fixture = data["intelligence"]
    specs = fixture["routes"]
    assert len(specs) == 98
    doc = empty / "sample.txt"
    doc.write_text("GEO reference 2020")
    source.touch(mode=0o600)
    for user, actor in data["actors"].items():
        if getattr(matrix, "roles", None) and user not in matrix.roles:
            continue
        superuser = user == "pilot_super_admin"
        manager = user not in ("pilot_staff", "pilot_client")
        operator = user != "pilot_client"
        expected = {}
        for transport in ["web", "api", "skill"]:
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
                token = csrf("/projects/" + str(data["a"]))
            elif transport == "api":
                login = session.post(
                    api + "/sessions", json=dict(username=user, password=password, permission_set="account"), timeout=20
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
                    assert skill("describe", "--operation", "content.knowledge-bases.list")["mode"] == "read"

            seen = {}
            if transport != "web":
                identity = (
                    skill("identity")
                    if transport == "skill"
                    else session.get(api + "/session", timeout=15).json()["data"]
                )

            def scalar(sql, *params):
                result = rows(sql, *params)
                assert result, (user, transport, sql)
                return next(iter(result[0].values()))

            def allowed(op):
                guards = specs[op][3]
                if (
                    "admin.super" in guards
                    or op.startswith("knowledge-media.")
                    or op in ("knowledge-bases.official.adopt", "knowledge-bases.revisions.restore")
                ):
                    return superuser
                if (
                    "admin.permission:materials.manage" in guards
                    and "admin.permission:materials.delete_library" not in guards
                ):
                    return operator
                return manager

            def snapshot():
                tables = {
                    "knowledge_bases": "name,description,review_status,chunk_sync_status,character_count",
                    "knowledge_facts": "stable_key,label,review_status,lock_version,is_enabled",
                    "knowledge_fact_values": "canonical_answer,review_status,lock_version",
                    "knowledge_fact_libraries": "working_version,workflow_status,active_fact_count",
                    "knowledge_fact_evidences": "excerpt,is_primary",
                    "knowledge_fact_generation_runs": "mode,status,target_count",
                    "enterprise_knowledge_projects": "name,status,draft_content",
                    "enterprise_knowledge_revisions": "source,content",
                    "prompts": "name,content,type",
                    "ai_models": "name,status,model_id,model_type,owner_admin_id",
                    "ai_source_providers": "name,status",
                    "agent_conversations": "title,participant_id,archived_at is not null as archived",
                    "ai_butler_interactions": "kind,status",
                    "ai_butler_attachments": "original_name,size_bytes",
                    "knowledge_media_assets": "asset_key,asset_version,title",
                    "admin_ai_settings": "default_chat_model_id,default_embedding_model_id",
                }
                if isinstance(db, DisposablePostgres):
                    with db.connect("batch_a") as conn:
                        with conn.pipeline():
                            queries = {
                                t: conn.execute(f"select {cols} from {t} order by 1,2") for t, cols in tables.items()
                            }
                        return {t: query.fetchall() for t, query in queries.items()}
                return {t: rows(f"select {cols} from {t} order by 1,2") for t, cols in tables.items()}

            def action(op, target=None, form=None, upload=None, contains=None, hidden=None, reject=None, label=None):
                method, path, params, guards = specs[op]
                write = method != "GET"
                name = "content." + op
                deny = not allowed(op)
                key = label or op
                if transport != "web":
                    assert identity["catalog"].get(name) == (
                        None if deny else "preview_required" if write else "read"
                    ), (user, op)
                if deny:
                    target = {
                        p: str(uuid4())
                        if p in ("interaction", "conversation", "attachment")
                        or (p == "runId" and op.startswith("prompt-"))
                        else 999999
                        for p in params
                    }
                    reject = 403
                body = {"target": target or {}}
                assert set(params) == set(body["target"]), (op, params, target)
                for p, v in body["target"].items():
                    path = path.replace("{" + p + "}", str(v))
                if write:
                    body["form"] = form or {}
                field = {
                    "knowledge-bases.files.upload": "knowledge_files[]",
                    "enterprise-knowledge.create": "enterprise_files[]",
                    "workspace.attachments.upload": "file",
                }.get(op, "image")
                if deny and op in (
                    "knowledge-media.create",
                    "knowledge-media.replace",
                    "workspace.attachments.upload",
                    "enterprise-knowledge.images.upload",
                ):
                    upload = png
                many = isinstance(upload, list)
                parts = [(p.name, p.read_bytes()) for p in (upload if many else [upload] if upload else [])]
                download = op.endswith(".download")
                rid = secrets.token_hex(12)
                value = {}
                before = snapshot() if reject and write else None
                if transport == "web":
                    kwargs = {"headers": {"Accept": "application/json"}, "timeout": 25, "allow_redirects": False}
                    if write:
                        kwargs["data"] = dict(fields(body["form"]), _token=token, _method=method)
                    if parts:
                        kwargs["files"] = [(field, part) for part in parts]
                    response = session.request("POST" if write else "GET", base + path, **kwargs)
                    status = response.status_code
                    if status == 302:
                        assert "login" not in response.headers["Location"]
                    if response.headers.get("Content-Type", "").startswith("application/json"):
                        value = response.json()
                        value = value.get("data", value)
                    blob = response.content
                elif transport == "api":

                    def call(mode, **extra):
                        envelope = dict(action=name, mode=mode, input=body, **extra)
                        kwargs = {"json": envelope}
                        if parts:
                            files = [dict(name=n, sha256=hashlib.sha256(b).hexdigest()) for n, b in parts]
                            body["upload"] = files if many else files[0]
                            kwargs = {
                                "data": {"envelope": json.dumps(envelope)},
                                "files": [("image[]" if many else "image", p) for p in parts],
                            }
                        return session.post(
                            api + "/actions", headers={"X-Client-Request-Id": rid}, timeout=25, **kwargs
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
                            if op == "workspace.protected-actions.execute" and not reject:
                                receipt = session.get(api + "/receipts/" + rid, timeout=20).json()["data"]
                                assert value["one_time_secret"] and "one_time_secret" not in receipt["result"]
                        blob = (
                            base64.b64decode(value["bytes"])
                            if download
                            else json.dumps(value, ensure_ascii=False).encode()
                        )
                    else:
                        blob = response.content
                else:
                    source.write_text(json.dumps(body))
                    args = ["--operation", name, "--input", source]
                    output = empty / (rid + ".bin")
                    if many:
                        manifest = empty / "manifest.json"
                        manifest.write_text(json.dumps(dict(files=list(map(str, upload)))))
                        args += ["--upload-list", manifest]
                    elif upload:
                        args += ["--upload", upload]
                    if download:
                        args += ["--output", output]
                    preview_deny = deny or reject == 404 or key == "system-write" or key == "foreign-project"
                    value = skill("plan" if write else "query", *args, deny=preview_deny)
                    if write and not preview_deny:
                        if op == "workspace.protected-actions.execute":
                            args += ["--output", output]
                        receipt = skill(
                            "commit", *args, "--plan", value["plan"], "--request-id", rid, deny=bool(reject)
                        )
                        value = receipt.get("result", receipt)
                        if not reject:
                            assert receipt["state"] == "succeeded"
                            replay = skill("receipt", "--request-id", rid)
                            assert replay["operation_id"] == receipt["operation_id"]
                            if op == "workspace.protected-actions.execute":
                                assert "one_time_secret" not in replay["result"] and "one_time_secret" not in value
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
                        output.read_bytes()
                        if download and not reject
                        else json.dumps(value, ensure_ascii=False).encode()
                    )
                assert status in ([reject] if reject else [200, 201, 202, 302]), (
                    user,
                    transport,
                    key,
                    status,
                    blob[:220] if op != "workspace.protected-actions.execute" else "",
                )
                if not reject and key == "workspace.conversations.steer":
                    assert value["delivered"] is False
                if not reject and key in ("workspace.messages.create", "prompt-tests.create") and transport != "web":
                    assert value["events"][-1]["type"] == contains
                if contains:
                    assert contains.encode() in blob, (op, transport, contains)
                if hidden:
                    assert hidden.encode() not in blob, (op, transport, hidden)
                assert b"test-private-C" not in blob
                if download and not reject:
                    assert blob == (doc if op.startswith("workspace.attachments") else png).read_bytes()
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
            person = fixture["people"][user]
            other = "pilot_member" if user == "pilot_owner" else "pilot_owner"
            own = {"conversation": person["conversation"]}
            kb = dict(knowledgeBaseId=fixture["base"])
            system = dict(knowledgeBaseId=fixture["system"])
            if operator:
                model = actor["form"]["ai_model_id"]
                for op in (
                    "knowledge-bases.list",
                    "knowledge-bases.create-schema",
                    "enterprise-knowledge.list",
                    "enterprise-knowledge.create-schema",
                ):
                    action(op)
                baseform = dict(name="Sample C", file_type="text", content="Knowledge text")
                action("knowledge-bases.create", form=baseform)
                target = dict(knowledgeBaseId=scalar("select id from knowledge_bases where name='Sample C'"))
                for op in (
                    "knowledge-bases.show",
                    "knowledge-bases.edit-context",
                    "knowledge-bases.edit-schema",
                    "knowledge-bases.chunks.list",
                ):
                    action(op, target)
                action("knowledge-bases.update", target, {**baseform, "description": "Version C"})
                action("knowledge-bases.detail-update", target, {**baseform, "content": "New content"})
                action("knowledge-bases.chunks.refresh", target)
                action("knowledge-bases.files.upload", form=dict(name="File C"), upload=[doc])
                if not superuser:
                    action("knowledge-bases.update", system, baseform, reject=403, label="system-write")
                if manager:
                    action("knowledge-bases.delete", target)
                action("enterprise-knowledge.create", form=dict(name="Draft C", content="C workflow"), upload=[doc])
                project = dict(projectId=scalar("select id from enterprise_knowledge_projects where name='Draft C'"))
                for op in ("enterprise-knowledge.show", "enterprise-knowledge.status"):
                    action(op, project)
                action("enterprise-knowledge.images.upload", project, {}, png)
                action("enterprise-knowledge.draft.update", project, dict(content="# GEO draft"))
                action("enterprise-knowledge.draft.validate", project)
                revision = scalar("select max(id) from enterprise_knowledge_revisions")
                action("enterprise-knowledge.revisions.restore", dict(project, revisionId=revision))
                action("enterprise-knowledge.publish", project)
                if manager:
                    action("enterprise-knowledge.delete", project)

                action("knowledge-facts.list", kb)
                factform = dict(
                    stable_key="company.year", label="Year", subject="GEO", predicate="Created", value_type="integer"
                )
                action("knowledge-facts.create", kb, factform)
                fact = dict(kb, factId=scalar("select id from knowledge_facts where stable_key='company.year'"))
                action("knowledge-facts.update", fact, dict(lock_version=1, label="Founded"))
                action("knowledge-facts.review", fact, dict(lock_version=2, review_status="reviewed"))
                valueform = dict(
                    canonical_value_json=dict(value="2020"), canonical_answer="2020", review_status="reviewed"
                )
                action("knowledge-facts.values.create", fact, valueform)
                val = dict(kb, valueId=scalar("select max(id) from knowledge_fact_values"))
                action(
                    "knowledge-facts.values.update",
                    val,
                    dict(lock_version=1, canonical_answer="Founded in 2020", review_status="reviewed"),
                )
                action(
                    "knowledge-facts.evidence.create",
                    val,
                    dict(knowledge_chunk_id=fixture["chunk"], is_primary=1, excerpt="公司成立于 2020 年。"),
                )
                action(
                    "knowledge-facts.values.update",
                    val,
                    dict(lock_version=2, review_status="reviewed"),
                    label="review-value",
                )
                action("knowledge-facts.list", kb, contains="Founded", label="reviewed-facts")
                action("knowledge-facts.publish", kb)
                action(
                    "knowledge-facts.revisions.restore",
                    dict(kb, revisionId=scalar("select max(id) from knowledge_fact_library_revisions")),
                )
                action("knowledge-facts.create", kb, {**factform, "stable_key": "company.other"}, label="extra")
                new = dict(kb, factId=scalar("select max(id) from knowledge_facts"))
                action("knowledge-facts.values.create", new, valueform, label="extra-value")
                vid = scalar("select max(id) from knowledge_fact_values")
                action("knowledge-facts.split", new, dict(stable_key="company.split", label="New", value_ids=[vid]))
                split = dict(kb, factId=scalar("select max(id) from knowledge_facts"))
                action("knowledge-facts.merge", split, dict(target_fact_id=new["factId"]))
                action(
                    "knowledge-facts.values.archive",
                    dict(kb, valueId=vid),
                    dict(lock_version=scalar("select lock_version from knowledge_fact_values where id=?", vid)),
                )
                action(
                    "knowledge-facts.archive",
                    new,
                    dict(lock_version=scalar("select lock_version from knowledge_facts where id=?", new["factId"])),
                )
                action(
                    "knowledge-generations.create",
                    kb,
                    dict(mode="supplement", target_count=2, ai_model_id=model, request_key=str(uuid4())),
                )
                gen = dict(kb, runId=scalar("select max(id) from knowledge_fact_generation_runs"))
                action("knowledge-generations.show", gen)
                action("knowledge-generations.cancel", gen)
                # Inject a deterministic worker conflict after confirming queue cancellation.
                db.execute(
                    "update knowledge_fact_generation_runs set result_json=? where id=?",
                    (
                        json.dumps(dict(conflicts=[dict(_candidate_key="a" * 64, stable_key="company.year")])),
                        gen["runId"],
                    ),
                )
                action("knowledge-generations.resolve", gen, dict(action="discard", candidate_key="a" * 64))
            if superuser:
                action("knowledge-bases.revisions.restore", dict(system, revisionId=fixture["revision"]))
                action("knowledge-bases.official.adopt", system)
                meta = dict(
                    asset_key="task.c",
                    section_key="任务创建",
                    route_name="admin.tasks.create",
                    title="Task",
                    alt_text="Task image",
                )
                action("knowledge-media.create", system, meta, png)
                media = scalar("select max(id) from knowledge_media_assets")
                asset = dict(system, mediaAsset=media)
                action("knowledge-media.update", asset, {**meta, "title": "Edited"})
                action("workspace.media.download", dict(mediaAsset=media))
                action("knowledge-media.status.update", asset, dict(active=0))
                action("knowledge-media.replace", asset, {}, png)

            if manager:
                for op in (
                    "ai.configuration-overview",
                    "ai-models.list",
                    "ai-models.create-schema",
                    "prompts.list",
                    "prompts.create-schema",
                    "special-prompts.show",
                    "workspace.overview",
                ):
                    action(op)
                action("prompts.create", form=dict(name="C prompt", content="Write {{title}}"))
                prompt = dict(promptId=scalar("select id from prompts where name='C prompt'"))
                action("prompts.show", prompt, contains="C prompt")
                action("prompts.edit-schema", prompt)
                action("prompts.update", prompt, dict(name="C prompt", content="Write facts {{title}}"))
                action("prompts.copy", prompt)
                action("prompt-tests.options", prompt)
                trial = dict(prompt, runId=str(uuid4()))
                action(
                    "prompt-tests.create",
                    prompt,
                    dict(
                        request_id=trial["runId"],
                        prompt_content="请写事实 {{title}} {{knowledge}}",
                        knowledge_base_ids=[fixture["base"]],
                        title_source="manual",
                        title="测试文章",
                        keyword="GEO",
                        ai_model_id=model,
                    ),
                    contains="article_complete",
                )
                action("prompt-tests.show", trial)
                action("prompt-tests.diagnose", trial, dict(request_id=str(uuid4())))
                action("prompt-tests.cancel", trial)
                action("prompts.delete", prompt)
                action("special-prompts.description.update", form=dict(description_content="Describe {{title}}"))
                action("special-prompts.keyword.update", form=dict(keyword_content="Extract {{title}}"))
                cfg = dict(
                    name="Config C",
                    model_id="test-chat",
                    model_type="chat",
                    api_url="https://ai.test/v1",
                    api_key="test-private-C",
                )
                action("ai-models.create", form=cfg)
                action("ai-models.list", contains="Config C", label="config-readback")
                mt = dict(modelId=scalar("select id from ai_models where name='Config C'"))
                foreign = dict(modelId=data["actors"][other]["form"]["ai_model_id"])
                action("ai-models.show", foreign, reject=404, label="foreign-model")
                action("ai-models.update", foreign, cfg, reject=404, label="foreign-model-write")
                action("ai-models.show", mt, contains="Config C")
                action("ai-models.edit-schema", mt)
                action("ai-models.update", mt, {**cfg, "name": "Changed C"})
                action("ai-models.test", mt)
                action("ai-models.personal-defaults.update", form=dict(default_chat_model_id=model))
                action("ai-models.delete", mt)
                action("workspace.conversations.list", contains="Private " + user, hidden="Private " + other)
                action(
                    "workspace.conversations.show",
                    dict(conversation=fixture["people"][other]["conversation"]),
                    reject=404,
                    label="foreign-read",
                )
                action(
                    "workspace.conversations.update",
                    dict(conversation=fixture["people"][other]["conversation"]),
                    dict(title="denied"),
                    reject=404,
                    label="foreign-write",
                )
                action("workspace.conversations.create", form=dict(title="C chat"))
                action("workspace.conversations.update", own, dict(title="Renamed"))
                action("workspace.conversations.show", own, contains="Renamed")
                action("workspace.attachments.upload", own, {}, doc)
                action(
                    "workspace.attachments.download",
                    dict(attachment=str(scalar("select id from ai_butler_attachments"))),
                )
                action(
                    "workspace.interactions.resolve", dict(own, interaction=person["approval"]), dict(decision="reject")
                )
                action(
                    "workspace.protected-actions.execute",
                    dict(own, interaction=person["protected_action"]),
                    dict(current_password=password),
                    reject=None if superuser else 403,
                )
                action("workspace.messages.create", own, dict(prompt="帮我创建一个普通任务"), contains="done")
                action("workspace.conversations.steer", own, dict(message="more"))
                action("workspace.conversations.archive", own)
                if not superuser:
                    action("workspace.media.download", dict(mediaAsset=fixture["asset"]))
            if superuser:
                action("ai-models.embedding-default.update", form=dict(default_embedding_model_id=0))
                action("ai-models.chunking.update", form=dict(knowledge_chunk_strategy="rule"))
                action("ai-sources.list")
                action("ai-sources.create-schema")
                provider = dict(
                    name="C search",
                    api_key="test-private-C",
                    endpoint_url="https://open.feedcoopapi.com/search_api/web_search",
                )
                action("ai-sources.create", form=provider)
                st = dict(providerId=scalar("select id from ai_source_providers where name='C search'"))
                action("ai-sources.show", st, contains="C search")
                action("ai-sources.edit-schema", st)
                action("ai-sources.update", st, {**provider, "name": "Edited search"})
                action("ai-sources.test", st)
                action("ai-sources.delete", st)
                action(
                    "ai-sources.bindings.upsert-model",
                    form=dict(
                        binding_type="deepseek",
                        name="C Deep",
                        model_id="deepseek-v4-flash",
                        api_url="https://api.deepseek.com",
                        api_key="test-private-C",
                    ),
                )
                binding = scalar("select id from ai_models where name='C Deep'")
                action("ai-sources.bindings.update", form=dict(deepseek_model_id=binding))
                action("ai-sources.bindings.test", form=dict(binding_type="deepseek", model_id=binding))
            assert set(specs) <= set(seen), set(specs) - set(seen)
            if transport == "skill":
                print(json.dumps(dict(user=user, checks=seen)), flush=True)

            print(user, client() if transport == "skill" else transport, len(seen), flush=True)


ROLES = ("pilot_super_admin", "pilot_owner", "pilot_member", "pilot_staff", "pilot_client")


def check_results(paths):
    catalog = json.loads(
        subprocess.check_output(
            [
                "php",
                "-r",
                r"require 'vendor/autoload.php'; echo json_encode(App\Support\Api\IntelligenceCatalog::ROUTES);",
            ],
            cwd=Path(__file__).resolve().parents[2],
        )
    )
    actions = {action for _, _, _, ids in catalog.values() for action in ids.split()}
    assert len(catalog) == 94 and len(actions) == 98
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
            assert set(checks.values()) <= {"ok", "denied", "403", "404"}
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
matrix.intelligence_test = True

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
    with tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as folder:
        with isolated_postgres() if args.postgres else nullcontext() as pg:
            verify(Path(folder).resolve(), matrix, pg)
