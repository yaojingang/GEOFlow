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
    for user, actor in data["actors"].items():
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
                assert skill("describe", "--operation", "content.articles.list")["mode"] == "read"

            calls = {}

            def compare(label, value):
                calls[label] = calls.get(label, 0) + 1
                if calls[label] > 1:
                    label += "." + str(calls[label])
                if transport == "web":
                    expected[label] = value
                else:
                    assert expected[label] == value, (user, transport, label)

            def action(
                op,
                path,
                target=None,
                form=None,
                method="POST",
                query=None,
                deny=False,
                contains=None,
                output=None,
                upload=None,
                hidden=None,
            ):
                payload = {}
                if target:
                    payload["target"] = target
                if query:
                    payload["query"] = query
                if form is not None:
                    payload["form"] = form
                write = form is not None
                name = "content." + op
                if op == "tasks.from-batch":
                    name = "topics.create"
                    payload["project_id"] = data["a"]
                request_id = secrets.token_hex(12)
                multiple = isinstance(upload, list)
                parts = upload if multiple else ([upload] if upload else [])
                attachments = [(item.name, item.read_bytes()) for item in parts]
                if upload and transport == "api":
                    manifest = [
                        dict(name=filename, sha256=hashlib.sha256(body).hexdigest()) for filename, body in attachments
                    ]
                    payload["upload"] = manifest if multiple else manifest[0]
                if transport == "web":
                    kwargs = dict(timeout=30, params=query, allow_redirects=False)
                    if write:
                        values = dict(fields(form))
                        if op.startswith("browser-authorizations."):
                            values["decision"] = op.split(".")[-1]
                        if op.startswith("topics.batch."):
                            values["action"] = op.split(".")[-1].replace("-", "_")
                        values.update(_method=method, _token=token)
                        if upload:
                            field = (
                                "image"
                                if op.startswith("articles.")
                                else "csv"
                                if op.startswith("topic-batches.")
                                else "images[]"
                            )
                            kwargs["files"] = [(field, item) for item in attachments]
                        result = session.post(
                            web_root + path, data=values, headers={"Accept": "application/json"}, **kwargs
                        )
                    else:
                        result = session.get(web_root + path, **kwargs)
                    assert result.status_code in ([403] if deny else [200, 201, 202, 302]), (
                        user,
                        op,
                        result.status_code,
                        result.text[:180],
                    )
                    value = result.content if output else result.text
                elif transport == "api":

                    def call(mode, **extra):
                        envelope = dict(action=name, mode=mode, input=payload, **extra)
                        kwargs = (
                            dict(json=envelope)
                            if not upload
                            else dict(
                                data={"envelope": json.dumps(envelope)},
                                files=[("image[]" if multiple else "image", item) for item in attachments],
                            )
                        )
                        return session.post(
                            api + "/actions", **kwargs, headers={"X-Client-Request-Id": request_id}, timeout=30
                        )

                    result = call("preview" if write else "read")
                    if write and not deny:
                        assert result.ok, (user, op, result.status_code, result.text[:220])
                        result = call("apply", plan=result.json()["data"]["plan"])
                    assert result.status_code == (403 if deny else 200), (
                        user,
                        op,
                        result.status_code,
                        result.text[:220],
                    )
                    if write and not deny:
                        assert result.json()["data"]["state"] == "succeeded", (
                            user,
                            op,
                            result.json()["data"]["result"],
                        )
                    value = result.text
                    if output and not deny:
                        import base64

                        value = base64.b64decode(result.json()["data"]["bytes"])
                else:
                    source.write_text(json.dumps(payload))
                    source.chmod(0o600)
                    args = ["--operation", name, "--input", source]
                    if multiple:
                        upload_manifest = empty / "paths.json"
                        upload_manifest.write_text(json.dumps({"files": list(map(str, parts))}))
                        args.extend(["--upload-list", upload_manifest])
                    elif upload:
                        args.extend(["--upload", upload])
                    if output:
                        args.extend(["--output", empty / output])
                    result = skill("plan" if write else "query", *args, deny=deny)
                    if deny:
                        assert result["state"] == "unverified" and result["reason"] in (
                            "operation_unavailable",
                            "forbidden",
                            "http_403",
                            "authorization_denied",
                        ), (op, result)
                    elif write:
                        receipt = skill("commit", *args, "--plan", result["plan"], "--request-id", request_id)
                        assert receipt["state"] == "succeeded" and receipt["operation"] == name
                    value = (
                        (empty / output).read_bytes() if output and not deny else json.dumps(result, ensure_ascii=False)
                    )
                if hidden and not deny:
                    assert hidden not in value, (user, transport, op, hidden)
                if contains and not deny:
                    assert contains in value, (transport, op, contains)
                if output and not deny:
                    if output.endswith(".zip"):
                        with zipfile.ZipFile(io.BytesIO(value)) as archive:
                            assert archive.namelist()
                            compare(
                                op + ".bytes",
                                {key: hashlib.sha256(archive.read(key)).hexdigest() for key in archive.namelist()},
                            )
                    else:
                        compare(op + ".bytes", hashlib.sha256(value).hexdigest())
                if write:
                    snapshot = [
                        rows("select id,name,bio from authors order by id"),
                        rows("select id,name,slug from categories order by id"),
                        rows(
                            "select id,title,content,status,review_status,project_id,deleted_at is not null as deleted from articles order by id"
                        ),
                        rows(
                            "select id,title,draft_version,public_revision_id,deleted_at is not null as deleted from topics order by id"
                        ),
                        rows(
                            "select id,content,revision,status,assigned_admin_id from manual_publications order by id"
                        ),
                        rows("select id,library_id,tags from images order by id"),
                        rows("select status,operation from url_change_requests order by created_at"),
                        rows("select id,keyword,library_id from keywords order by id"),
                        rows("select id,title,library_id from titles order by id"),
                        *[
                            rows("select id,name,description from " + kind + "_libraries order by id")
                            for kind in ["title", "keyword", "image"]
                        ],
                    ]
                    if matrix.extra:
                        snapshot.extend(
                            [
                                rows("select status,phase,topic_id from topic_build_runs order by id"),
                                rows("select id,status,generation from topic_import_batches order by id"),
                                rows("select id,status from title_generation_runs order by id"),
                                rows("select id,status from url_import_jobs order by id"),
                                rows("select site_key,lock_version from site_theme_bindings order by site_key"),
                                rows("select id,status,decision from article_ai_quality_checks order by id"),
                                rows("select id,name from manual_publication_personas order by id"),
                                rows("select id,account_name from manual_publication_accounts order by id"),
                            ]
                        )
                    compare(op + (".denied" if deny else ""), snapshot)
                else:
                    compare(op + (".denied" if deny else ""), True)
                if not deny:
                    if transport == "web":
                        return result
                    if op == "topics.paths.preview":
                        return (receipt if transport == "skill" else result.json()["data"])["result"]["preview"][
                            "token"
                        ]
                    if op == "url-changes.show":
                        return result if transport == "skill" else result.json()["data"]
                    return request_id

            if matrix.files:
                gif = empty / "second.gif"
                gif.write_bytes(base64.b64decode("R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=="))
                csv = empty / "titles.csv"
                csv.write_text("title\nTopic one\nTopic two\n")
                action("image-libraries.create", "/image-libraries/create", form={"name": "Multi"}, deny=not operator)
                lib = rows("select id from image_libraries where name='Multi'")[0]["id"] if operator else 1
                action(
                    "image-libraries.items.upload",
                    f"/image-libraries/{lib}/images/upload",
                    dict(libraryId=lib),
                    {},
                    upload=[png, gif],
                    deny=not operator,
                )
                if operator:
                    assert len(rows("select id from images where library_id=?", lib)) == 2
                    action(
                        "articles.editor.images.upload",
                        f"/articles/{actor['article']}/editor/images/upload",
                        dict(articleId=actor["article"]),
                        {},
                        upload=png,
                    )
                settings = dict(
                    site="primary", mode="draft", template_key="default", after="draft_only", target_count=3
                )
                action("topic-batches.preview", "/topics/batches/preview", form=settings, upload=csv, deny=not operator)
                continue
            if matrix.visibility:
                scope = json.loads(
                    run("php", Path(__file__).resolve().parent / "account_task_pilot.php", "visibility", actor["actor"])
                )
                tid = scope["topic"]
                title = "WorkingGuide" if operator else "VisibleGuide"
                action(
                    "topics.list",
                    "/topics",
                    query={"site": "primary", "search": title},
                    contains=title,
                    hidden=None if operator else "WorkingGuide",
                )
                action(
                    "topics.preview",
                    f"/topics/{tid}/preview",
                    dict(topic=tid),
                    contains="PrivateIntro" if operator else "PublishedIntro",
                    hidden=None if operator else "PrivateIntro",
                )
                pid = scope["publication"]
                target = dict(manualPublicationId=pid)
                path = f"/manual-publications/{pid}"
                action("manual-publications.show", path, target, contains="Assigned only", deny=not operator)
                for revision, status in enumerate(["ready", "in_progress", "completed"], 1):
                    form = dict(revision=revision, target_status=status)
                    if status == "completed":
                        form["completion_url"] = "https://example.test/comment"
                    action("manual-publications.transition", path + "/transition", target, form, deny=not operator)
                    if not operator:
                        break
                    assert rows("select status from manual_publications where id=?", pid)[0]["status"] == status
                continue
            if matrix.denials:
                scenario = json.loads(
                    run(
                        "php",
                        Path(__file__).resolve().parent / "account_task_pilot.php",
                        "denials",
                        actor["actor"],
                        data["b"],
                    )
                )
                for key, (route, method) in dict(scenario["denied"]).items():
                    file = (
                        user + "-no-file"
                        if key in ("articles.exports.download", "manual-publications.export", "url-changes.download")
                        else None
                    )
                    image = png if key in ("articles.editor.images.upload", "image-libraries.items.upload") else None
                    action(
                        key,
                        route,
                        form=None if method == "GET" else {},
                        method=method,
                        deny=True,
                        output=file,
                        upload=image,
                    )
                scoped = user not in ("pilot_owner", "pilot_super_admin")
                outside = scenario["article"]
                action(
                    "articles.show",
                    f"/articles/{outside}/edit",
                    dict(articleId=outside),
                    deny=scoped,
                    contains="BetaOnlyArticle",
                )
                action("articles.batch.trash", "/articles/batch/delete", form=dict(article_ids=[outside]), deny=scoped)
                assert bool(rows("select id from articles where id=? and deleted_at is null", outside)) == scoped
                publication = scenario["publication"]
                action(
                    "manual-publications.show",
                    f"/manual-publications/{publication}",
                    dict(manualPublicationId=publication),
                    deny=not superuser,
                    contains="Assigned only",
                )
                continue
            if matrix.extra:

                def fixture(kind, *args):
                    return json.loads(
                        run(
                            "php",
                            Path(__file__).resolve().parent / "account_task_pilot.php",
                            "content-fixture",
                            actor["actor"],
                            kind,
                            *args,
                        )
                    )

                additional(action, fixture, rows, user, actor, data, transport)
                continue

            action("articles.list", "/articles", query={"project_id": data["a"]})
            action("topics.list", "/topics", query={"site": "primary"})
            action("materials.summary", "/materials", deny=not operator)
            action("manual-publications.list", "/manual-publications", deny=not operator)
            action("manual-publication-settings.show", "/manual-publications/settings", deny=not superuser)
            action("url-imports.list", "/url-import", deny=not superuser)
            action("authors.create", "/authors/create", form={"name": "Batch B Writer"}, deny=not operator)
            if not operator:
                action("articles.create", "/articles/create", form={}, deny=True)
                action("topics.create", "/topics", form={}, deny=True)
                continue
            author = rows("select id from authors where name='Batch B Writer'")[0]["id"]
            action("authors.create-schema", "/authors/create")
            action("authors.edit-schema", f"/authors/{author}/edit", {"authorId": author})
            action("authors.edit-context", f"/authors/{author}/edit", {"authorId": author})
            action("authors.list", "/authors", contains="Batch B Writer")
            action("authors.show", f"/authors/{author}/detail", {"authorId": author}, contains="Batch B Writer")
            action(
                "authors.update",
                f"/authors/{author}",
                {"authorId": author},
                dict(name="Revised Writer", bio="Notes"),
                "PUT",
            )
            action("authors.delete", f"/authors/{author}/delete", {"authorId": author}, {}, deny=not manager)
            action("categories.create", "/categories/create", form=dict(name="B Category", slug="b-cat"))
            cid = rows("select id from categories where slug='b-cat'")[0]["id"]
            action("categories.create-schema", "/categories/create")
            action("categories.edit-schema", f"/categories/{cid}/edit", {"categoryId": cid})
            action("categories.show", f"/categories/{cid}/edit", {"categoryId": cid})
            action("categories.list", "/categories", contains="B Category")
            action(
                "categories.update",
                f"/categories/{cid}",
                {"categoryId": cid},
                dict(name="Updated Category", slug="b-cat"),
                "PUT",
            )
            action("categories.delete", f"/categories/{cid}/delete", {"categoryId": cid}, {}, deny=not manager)
            for kind in ["keyword", "title", "image"]:
                group = kind + "-libraries"
                label = "B " + kind
                action(group + ".create", "/" + group + "/create", form={"name": label})
                lib = rows("select id from " + kind + "_libraries where name=?", label)[0]["id"]
                path = f"/{group}/{lib}"
                target = {"libraryId": lib}
                action(group + ".list", "/" + group, contains=label)
                action(group + ".update", path, target, dict(name=label, description="Changed"), "PUT")
                action(group + ".show", path + "/detail", target)
                action(group + ".create-schema", "/" + group + "/create")
                action(group + ".edit-context", path + "/edit", target)
                action(group + ".edit-schema", path + "/edit", target)
                if kind == "title":
                    action(group + ".generations.schema", path + "/ai-generate", target)
                else:
                    action(
                        group + ".detail-update",
                        path + "/detail",
                        target,
                        dict(name=label, description="Detail"),
                        "PUT",
                    )
                if kind == "image":
                    action(group + ".items.create-schema", path + "/images/upload", target)
                    action(group + ".items.upload", path + "/images/upload", target, {}, upload=png)
                    image = rows("select id from images where library_id=?", lib)[0]["id"]
                    action(
                        group + ".items.tags.update",
                        path + f"/images/{image}/tags",
                        dict(target, imageId=image),
                        dict(tags="one,two"),
                        "PUT",
                    )
                    action(group + ".items.delete", path + "/images/delete", target, {"image_ids": [image]})
                else:
                    action(group + ".imports.create-schema", path + "/import", target)
                    action(group + ".items.create-schema", path + "/" + kind + "s/create", target)
                    action(group + ".items.create", path + "/" + kind + "s", target, {kind: "Test item"})
                    action(
                        group + ".imports.create",
                        path + "/import",
                        target,
                        {kind + "s_text": "First item\nSecond item"},
                    )
                    items = rows("select id from " + kind + "s where library_id=? order by id", lib)
                    assert len(items) == 3, (kind, items)
                    action(
                        group + ".items.delete",
                        path + "/" + kind + "s/delete",
                        target,
                        {kind + "_ids": [x["id"] for x in items]},
                    )
                action(group + ".delete", path + "/delete", target, {}, deny=not manager)
            action("articles.create-schema", "/articles/create")
            article = dict(
                title="Batch B Draft",
                content="Example draft content.",
                status="draft",
                review_status="pending",
                project_id=data["a"],
                category_id=1,
                author_id=1,
            )
            action("articles.create", "/articles/create", form=article)
            aid = rows("select id from articles where title='Batch B Draft'")[0]["id"]
            target = {"articleId": aid}
            action("articles.edit-schema", f"/articles/{aid}/edit", target, contains="Batch B Draft")
            action("articles.show", f"/articles/{aid}/edit", target, contains="Batch B Draft")
            action(
                "articles.update",
                f"/articles/{aid}",
                target,
                dict(
                    article,
                    title="Edited Draft",
                    workflow_version=rows("select workflow_version from articles where id=?", aid)[0][
                        "workflow_version"
                    ],
                ),
                "PUT",
            )
            batch = {"article_ids": [aid]}
            action("articles.editor.titles", "/articles/editor/titles")
            action("articles.editor.wechat-export", "/articles/editor/wechat-html", form={"content": "Hello **world**"})
            action("articles.editor.images.upload", f"/articles/{aid}/editor/images/upload", target, {}, upload=png)
            action("articles.risk-scan", f"/articles/{aid}/risk-scan", target, {})
            action("articles.quality.status", f"/articles/{aid}/ai-quality/status", target)
            export = action(
                "articles.exports.create",
                "/articles/batch/export-markdown/prepare",
                form={"article_ids": [actor["article"]]},
            )
            download = export.json()["data"]["download_url"].split("/" + ADMIN)[-1] if transport == "web" else ""
            action("articles.exports.download", download, {"request_id": export}, output=user + ".zip")
            action("articles.batch.review", "/articles/batch/update-review", form=dict(batch, review_status="approved"))
            action("articles.batch.status", "/articles/batch/update-status", form=dict(batch, new_status="private"))
            action("articles.batch.trash", "/articles/batch/delete", form=batch)
            action("articles.restore", f"/articles/{aid}/restore", target, {})
            action("articles.batch.trash", "/articles/batch/delete", form=batch)
            action("articles.batch.restore", "/articles/batch/restore", form=batch)
            action("articles.batch.trash", "/articles/batch/delete", form=batch)
            action("articles.force-delete", f"/articles/{aid}/force-delete", target, {})
            action("topics.create-schema", "/topics/create", query={"site": "primary"})
            topic = dict(site="primary", title="Batch B Topic", template_key="default", action="save")
            action("topics.create", "/topics", form=topic)
            tid = rows("select id from topics where title='Batch B Topic'")[0]["id"]
            target = {"topic": tid}
            action("topics.edit-schema", f"/topics/{tid}/edit", target, contains="Batch B Topic")
            action("topics.show", f"/topics/{tid}/edit", target, contains="Batch B Topic")
            action(
                "topics.update", f"/topics/{tid}", target, dict(topic, expected_version=1, intro="Updated intro"), "PUT"
            )
            action("topics.preview", f"/topics/{tid}/preview", target, contains="Batch B Topic")
            action("topics.revisions.list", f"/topics/{tid}/history", target)
            action("topics.source-articles.list", "/topics/articles", query={"site": "primary"})
            action("topics.paths.show", f"/topics/{tid}/path", target)
            preview = action("topics.paths.preview", f"/topics/{tid}/path/preview", target, dict(path="new-guide"))
            path_token = (
                BeautifulSoup(preview.content, "html.parser").select_one("input[name=token]")["value"]
                if transport == "web"
                else preview
            )
            action("topics.paths.confirm", f"/topics/{tid}/path/confirm", target, dict(token=path_token))
            assert rows("select id from topics where slug='new-guide'")
            action("topics.trash", f"/topics/{tid}/trash", target, {})
            action("topics.restore", f"/topics/{tid}/restore", target, {})
            version = rows("select draft_version from topics where id=?", tid)[0]["draft_version"]
            action(
                "topics.batch.trash",
                "/topics/bulk",
                form=dict(
                    site="primary", topic_ids=[tid], versions={str(tid): {"draft": version}}, request_id=str(uuid4())
                ),
            )
            assert rows("select id from topics where id=? and deleted_at is not null", tid)
            action("topic-settings.show", "/topics/settings", query={"site": "primary"})
            action("topic-batches.create-schema", "/topics/batches/create", query={"site": "primary"})
            settings = dict(site="primary", mode="draft", template_key="default", after="draft_only", target_count=3)
            action(
                "topic-batches.preview", "/topics/batches/preview", form=dict(settings, titles_text="Topic A\nTopic B")
            )
            action(
                "topic-batches.create",
                "/topics/batches",
                form=dict(settings, titles=["Topic A", "Topic B"], request_key=str(uuid4())),
            )
            batch_id = rows("select id from topic_import_batches order by id desc")[0]["id"]
            action("topic-batches.show", f"/topics/batches/{batch_id}", {"batch": batch_id})
            action("topic-batches.status", f"/topics/batches/{batch_id}/status", {"batch": batch_id})
            transfer = action(
                "topic-batches.preview",
                "/topics/batches/preview",
                form=dict(settings, titles_text="Transferred A\nTransferred B", intent="task"),
            )
            task = dict(
                name="Transferred topic task",
                target_site_key="primary",
                interval_value=1,
                interval_unit="hour",
                status="paused",
                topic_limit=2,
                ai_model_id=actor["form"]["ai_model_id"],
                topic_settings={"after": "draft_only"},
            )
            if transport == "web":
                from urllib.parse import parse_qs, urlparse

                task.update(
                    content_type="topic",
                    project_id=data["a"],
                    batch_snapshot_key=parse_qs(urlparse(transfer.headers["Location"]).query)["fromBatch"][0],
                )
            else:
                task["batch_request_id"] = transfer
            action("tasks.from-batch", "/tasks/create", form=task)
            assert rows("select id from tasks where name='Transferred topic task'")
            assert len(rows("select title from titles where title like ?", "Transferred %")) == 2
            action("manual-publications.export", "/manual-publications/export", output=user + ".csv")
            if superuser:
                change = action(
                    "url-changes.create", "/url-changes", form={"operation": "primary", "value": "/{category}/{slug}"}
                )
                change = str(rows("select id from url_change_requests order by created_at desc")[0]["id"])
                action("url-changes.show", f"/url-changes/{change}", {"urlChange": change})
                action("url-changes.status", f"/url-changes/{change}/status", {"urlChange": change})
                action("url-changes.cancel", f"/url-changes/{change}/cancel", {"urlChange": change}, {})
                action("url-imports.history", "/url-import/history")
                action(
                    "manual-publication-settings.personas.create",
                    "/manual-publications/settings/personas",
                    form=dict(name="Writer", is_active=1),
                )
                persona = rows("select id from manual_publication_personas where name='Writer'")[0]["id"]
                action(
                    "manual-publication-settings.accounts.create",
                    "/manual-publications/settings/accounts",
                    form=dict(persona_id=persona, platform="zhihu", account_name="Fixture", is_active=1),
                )
                publication = dict(
                    type="comment",
                    platform="zhihu",
                    target_url="https://example.test/post",
                    target_context="Example",
                    persona_id=persona,
                    content="Local fixture comment",
                    assigned_admin_id=actor["actor"],
                    status="draft",
                )
                action("manual-publications.create-schema", "/manual-publications/create")
                action("manual-publications.create", "/manual-publications", form=publication)
                pid = rows("select id from manual_publications order by id desc")[0]["id"]
                target = {"manualPublicationId": pid}
                action(
                    "manual-publications.show", f"/manual-publications/{pid}", target, contains="Local fixture comment"
                )
                action("manual-publications.edit-context", f"/manual-publications/{pid}/edit", target)
                action("manual-publications.edit-schema", f"/manual-publications/{pid}/edit", target)
                action(
                    "manual-publications.update",
                    f"/manual-publications/{pid}",
                    target,
                    dict(publication, revision=1, content="Changed"),
                    "PUT",
                )
                action(
                    "manual-publications.transition",
                    f"/manual-publications/{pid}/transition",
                    target,
                    dict(target_status="ready", revision=2),
                )
        print(
            json.dumps(
                dict(
                    user=user,
                    checks=list(expected),
                    engine="postgresql" if isinstance(db, DisposablePostgres) else "sqlite",
                    helper_digest=hashlib.sha256(helper.read_bytes()).hexdigest(),
                    cli_digest=hashlib.sha256(binary.read_bytes()).hexdigest(),
                )
            ),
            flush=True,
        )


def additional(action, fixture, rows, user, actor, data, transport):
    superuser = user == "pilot_super_admin"
    operator = user != "pilot_client"
    action(
        "topic-settings.update",
        "/topics/settings",
        form=dict(site="primary", enabled=1, channel_name="Guides", home_limit=3, default_template="default"),
        deny=not superuser,
    )
    action(
        "url-imports.create",
        "/url-import",
        form=dict(url="https://93.184.216.34/fixture", outputs=["keywords"]),
        deny=not superuser,
    )
    if superuser:
        job = rows("select id from url_import_jobs")[0]["id"]
        path = f"/url-import/{job}"
        target = dict(jobId=job)
        action("url-imports.show", path, target)
        action("url-imports.status", path + "/status", target)
        fixture("url-result")
        action("url-imports.run", path + "/run", target, {})
        action("url-imports.commit", path + "/commit", target, {})
        action(
            "manual-publication-settings.personas.create",
            "/manual-publications/settings/personas",
            form=dict(name="Persona", is_active=1),
        )
        pid = rows("select id from manual_publication_personas")[0]["id"]
        action(
            "manual-publication-settings.personas.update",
            f"/manual-publications/settings/personas/{pid}",
            dict(personaId=pid),
            dict(name="Changed", is_active=1),
            "PUT",
        )
        profile = dict(persona_id=pid, platform="zhihu", account_name="Fixture", is_active=1)
        action("manual-publication-settings.accounts.create", "/manual-publications/settings/accounts", form=profile)
        acc = rows("select id from manual_publication_accounts")[0]["id"]
        action(
            "manual-publication-settings.accounts.update",
            f"/manual-publications/settings/accounts/{acc}",
            dict(accountId=acc),
            dict(profile, account_name="Changed"),
            "PUT",
        )
        action("url-changes.create", "/url-changes", form={"operation": "primary", "value": "/{category}/{slug}"})
        change = str(rows("select id from url_change_requests")[0]["id"])
        assert fixture("report") == "ready"
        path = f"/url-changes/{change}"
        target = dict(urlChange=change)
        report = action("url-changes.show", path, target)
        action("url-changes.articles.list", path + "/articles", target)
        action("url-changes.download", path + "/download", target, output=user + "-change.csv")
        if transport == "web":
            page = BeautifulSoup(report.content, "html.parser")
            report = dict(
                credential=page.select_one("input[name=credential]")["value"],
                phrase=page.select_one(".url-risk-dialog__phrase").get_text(strip=True),
            )
        action(
            "url-changes.confirm",
            path + "/confirm",
            target,
            dict(credential=report["credential"], confirmation=report["phrase"]),
        )
    for decision in ["approve", "deny"]:
        code = fixture("device")
        action(
            "browser-authorizations.show",
            "/manual-publications/browser-connect",
            query=dict(user_code=code),
            deny=not operator,
        )
        action(
            "browser-authorizations." + decision,
            "/manual-publications/browser-connect/decision",
            form=dict(user_code=code),
            deny=not operator,
        )
    if not operator:
        return
    model = actor["form"]["ai_model_id"]
    action(
        "articles.editor.generate",
        "/articles/editor/generate",
        form=dict(
            title="GEO", knowledge_base_id=fixture("ai"), prompt_id=actor["form"]["prompt_id"], ai_model_id=model
        ),
    )
    action("keyword-libraries.create", "/keyword-libraries/create", form=dict(name="Generate"))
    kid = rows("select id from keyword_libraries where name='Generate'")[0]["id"]
    action(
        "keyword-libraries.items.create", f"/keyword-libraries/{kid}/keywords", dict(libraryId=kid), dict(keyword="GEO")
    )
    lib = data["topic_library"]
    action(
        "title-libraries.generations.create",
        f"/title-libraries/{lib}/ai-generate",
        dict(libraryId=lib),
        dict(keyword_library_id=kid, ai_model_id=model, title_count=1, title_style="professional"),
    )
    rid = rows("select id from title_generation_runs")[0]["id"]
    path = f"/title-libraries/{lib}/ai-generation-runs/{rid}"
    target = dict(libraryId=lib, runId=rid)
    action("title-libraries.generations.show", path + "/status", target)
    for step in ["cancel", "retry"]:
        action("title-libraries.generations." + step, path + "/" + step, target, {})
    source = [
        dict(article_id=x["id"], group="Guide", reason="Source")
        for x in rows("select id from articles where slug in ('geo-first','geo-second') order by id")
    ]
    topic = dict(
        title="GEO guide", template_key="default", site="primary", intro="Guide", articles=source, action="save"
    )
    action("topics.create", "/topics", form=topic)
    tid = rows("select id from topics")[0]["id"]
    target = dict(topic=tid)
    path = f"/topics/{tid}"

    def state():
        return rows("select draft_version,public_revision_id from topics where id=?", tid)[0]

    def bulk(step, **kwargs):
        item = state()
        action(
            "topics.batch." + step,
            "/topics/bulk",
            form=dict(
                site="primary",
                topic_ids=[tid],
                request_id=str(uuid4()),
                versions={str(tid): {"draft": item["draft_version"], "public": item["public_revision_id"] or 0}},
                **kwargs,
            ),
        )

    action("topics.publish", path + "/publish", target, dict(expected_version=1, request_id=str(uuid4())))
    rev = state()["public_revision_id"]
    history = dict(target, revision=rev)
    action("topics.revisions.show", path + f"/history/{rev}", history)
    action(
        "topics.revisions.restore",
        path + f"/history/{rev}/restore",
        history,
        dict(expected_version=state()["draft_version"]),
    )
    action("topics.withdraw", path + "/withdraw", target, dict(expected_revision_id=rev, request_id=str(uuid4())))
    bulk("publish")
    bulk("withdraw")
    version = fixture("theme") if superuser else 1
    action(
        "topic-settings.rollback",
        "/topics/settings/template-rollback",
        form=dict(site="primary", binding_version=version),
        deny=not superuser,
    )
    pending = fixture("pending", tid)
    action("topics.approve", path + "/approve", target, dict(expected_revision_id=pending))
    for step, status in [
        ("adopt", "needs_adoption"),
        ("ignore", "needs_adoption"),
        ("cancel", "pending"),
        ("retry", "failed"),
    ]:
        run = fixture("run", tid, model, status)
        route = f"/topics/runs/{run}"
        if step == "adopt":
            action("topic-runs.show", route, dict(run=run))
            action("topic-runs.status", route + "/status", dict(run=run))
        form = dict(expected_version=state()["draft_version"], fields=["intro"]) if step == "adopt" else {}
        action("topic-runs." + step, route + "/" + step, dict(run=run), form)
    fixture("run", tid, model, "failed")
    bulk("retry-generation")
    bulk("generate", model_id=model)
    bid = rows("select id from topic_import_batches order by id desc")[0]["id"]
    for step in ["cancel", "continue", "retry"]:
        if step == "retry":
            fixture("failed-batch", bid)
        action("topic-batches." + step, f"/topics/batches/{bid}/" + step, dict(batch=bid), {})
    fixture("reset-fixture-cache")
    article = fixture("quality", data["a"])
    for step, url, body in [
        ("override", "override", {"ai_quality_override_reason": "Checked by editor"}),
        ("retry", "workflow-retry", {}),
        ("recheck", "recheck", {}),
    ]:
        action("articles.quality." + step, f"/articles/{article}/ai-quality/" + url, dict(articleId=article), body)
    fixture("reset-fixture-cache")
    batch = dict(article_ids=[actor["article"]])
    action("articles.batch.trash", "/articles/batch/delete", form=batch)
    action("articles.batch.force-delete", "/articles/batch/force-delete", form=batch)
    action("articles.trash.empty", "/articles/trash/empty", form={})


def check_results(logs, postgres):
    """Require a terminal allow or deny checkpoint for each named action and each role."""
    engine = "postgresql" if postgres else "sqlite"
    root = Path(__file__).resolve().parents[2]
    definitions = json.loads(
        subprocess.check_output(
            [
                "php",
                "-r",
                r"require 'vendor/autoload.php'; use App\Support\Api\ContentCatalog; echo json_encode(array_filter(ContentCatalog::definitions(),fn($s)=>isset(ContentCatalog::ROUTES[$s['name']])));",
            ],
            cwd=root,
        )
    )
    roles = ("pilot_super_admin", "pilot_owner", "pilot_member", "pilot_staff", "pilot_client")
    all_actions = {key.removeprefix("content.") for key in definitions}
    matrix = {role: {} for role in roles}
    assert len(all_actions) == 158
    for path in logs:
        seen = set()
        for line in Path(path).read_text().splitlines():
            row = json.loads(line)
            role = row["user"]
            assert role not in seen and role in roles and row["engine"] == engine
            assert len(row["cli_digest"]) == 64 and len(row["helper_digest"]) == 64
            seen.add(role)
            for key in row["checks"]:
                if key.rsplit(".", 1)[-1].isdigit():
                    key = key.rsplit(".", 1)[0]
                action = key.removesuffix(".denied")
                if action not in all_actions:
                    assert action == "tasks.from-batch" or action.endswith(".bytes"), action
                    continue
                matrix[role].setdefault(action, set()).add("denied" if key.endswith(".denied") else "allowed")
        assert seen == set(roles), path
    result = {}
    for role, outcomes in matrix.items():
        assert set(outcomes) == all_actions, (role, sorted(all_actions - set(outcomes)))
        result[role] = {key: sorted(outcomes[key]) for key in sorted(outcomes)}
    assert all("allowed" in values for values in result["pilot_super_admin"].values())
    assert {op for op, values in result["pilot_client"].items() if "allowed" in values} == {
        "articles.list",
        "topics.list",
        "topics.preview",
    }
    for role in roles[1:4]:
        assert result[role]["manual-publications.show"] == ["allowed", "denied"]
    for role in ["pilot_member", "pilot_staff"]:
        for key in ["articles.show", "articles.batch.trash"]:
            assert result[role][key] == ["allowed", "denied"]
    return result


matrix.content_test = True

if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires Python assertions")
    parser = argparse.ArgumentParser()
    group = parser.add_mutually_exclusive_group()
    group.add_argument(
        "--check-results", nargs="+", metavar="JSONL", help="Verify the five scenario logs for one database"
    )
    group.add_argument("--additional", action="store_true")
    group.add_argument("--denials", action="store_true")
    group.add_argument("--visibility", action="store_true")
    group.add_argument("--files", action="store_true")
    parser.add_argument("--postgres", action="store_true")
    args = parser.parse_args()
    if args.check_results:
        print(json.dumps(check_results(args.check_results, args.postgres), sort_keys=True))
        sys.exit(0)
    matrix.files = args.files
    matrix.extra = args.additional
    matrix.denials = args.denials
    matrix.visibility = args.visibility
    with tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as folder:
        with isolated_postgres() if args.postgres else nullcontext() as pg:
            verify(Path(folder).resolve(), matrix, pg)
