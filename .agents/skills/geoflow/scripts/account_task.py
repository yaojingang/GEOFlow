#!/usr/bin/env python3
"""Manage GEOFlow site settings, theme packages and replications, dashboards, analytics, AI visibility, channels, hosted sites, city subsites, link pools, knowledge, AI settings, workspace, articles, topics, libraries, projects, tasks, leads, optimization and personal settings exclusively through one installed CLI."""

import argparse
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys

CONTRACT = "account-g-1"


class Stopped(Exception):
    pass


def digest(binary):
    return hashlib.sha256(binary.read_bytes()).digest()


def run(args):
    path = shutil.which(args.cli)
    if not path:
        raise Stopped("cli_not_found")
    binary = Path(path).resolve(strict=True)
    pinned = digest(binary)
    if getattr(args, "cli_sha256", None) and pinned.hex() != args.cli_sha256:
        raise Stopped("cli_digest_mismatch")

    def call(*command):
        if digest(binary) != pinned:
            raise Stopped("cli_changed")
        long_run = command[0] == "manage" and command[1] in (
            "content.updater.plan", "content.updater.operations.create", "content.updater.bootstrap.prepare",
            "content.updater.bootstrap.verify", "content.updater.bootstrap.download", "content.system-updates.check",
            "content.visibility.search", "content.visibility.terms.refresh", "content.theme-replications.package.build",
            "content.theme-packages.imports.install", "content.theme-packages.exports.create",
            "content.channels.settings-sync.apply", "content.channels.settings-sync.all.apply",
            "content.channels.settings-sync.selected.apply", "content.channels.package.download", "content.hosted-sites.preflight",
            "content.workspace.messages.create", "content.prompt-tests.create", "content.prompt-tests.diagnose",
            "content.ai-sources.test", "content.ai-models.test", "content.ai-sources.bindings.test")
        if long_run:
            command += ("--timeout", "300")
        result = subprocess.run(
            [str(binary), "account", *command, "--profile", args.profile, "--no-interaction"],
            stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=315 if long_run else 90, check=False,
        )
        if result.returncode and not result.stdout:
            try:
                error = json.loads(result.stderr)["error"]["code"]
            except (ValueError, TypeError, KeyError):
                error = "cli_failed_reconcile_before_retry"
            raise Stopped(error)
        payload = json.loads(result.stdout)
        if not isinstance(payload, dict) or payload.get("success") is False:
            raise Stopped("invalid_response")
        data = payload.get("data", payload)
        if result.returncode and data.get("state") not in ("failed", "cancelled", "unavailable"):
            raise Stopped("cli_error")
        if isinstance(data.get("result"), dict) and {"one_time_secret", "one_time_file", "package_handle"}.intersection(data["result"]):
            raise Stopped("unexpected_secret_response")
        return data

    info = call("info")
    if info.get("account_contract") != CONTRACT:
        raise Stopped("incompatible_cli")
    session = call("whoami")
    if session.get("account_contract") != CONTRACT:
        raise Stopped("incompatible_core")
    if args.action == "logout":
        return call("logout")
    if args.action == "catalog":
        return call("catalog")
    if args.action == "describe":
        if not args.operation.startswith("content."):
            return call("describe", args.operation)
        details = session.get("content_inputs", {})
        if args.operation not in session.get("catalog", {}) or args.operation not in details:
            raise Stopped("operation_unavailable")
        return details[args.operation]
    if args.action == "identity":
        return session
    if args.action == "export":
        return call("leads", "export", "--input", args.input, "--output", args.output)
    if args.action in ("query", "plan", "commit"):
        expected = "read" if args.action == "query" else "preview_required"
        if session.get("catalog", {}).get(args.operation) != expected:
            raise Stopped("operation_unavailable")
        command = ["manage", args.operation, "--input", args.input]
        if getattr(args, "output", None):
            command += ["--output", args.output]
        if getattr(args, "credentials_file", None):
            command += ["--credentials-file", args.credentials_file]
        if getattr(args, "upload", None):
            command += ["--upload", args.upload]
        if getattr(args, "upload_list", None):
            command += ["--upload-list", args.upload_list]
        if args.action == "plan":
            command.append("--dry-run")
        if args.action == "commit":
            command += ["--plan", args.plan, "--client-request-id", args.request_id]
        result = call(*command)
        if args.action == "commit" and (result.get("operation") != args.operation or
                result.get("client_request_id") != args.request_id or result.get("state") not in
                (("succeeded", "failed", "running") if args.operation.startswith("content.") else ("succeeded",))):
            raise Stopped("unexpected_receipt")
        return result
    if args.action == "projects":
        return call("project", "list")
    if args.action == "receipt":
        return call("receipt", args.request_id)
    project = ["--project", str(args.project)]
    if args.action == "regions":
        return call("region", "search", *project, "--search", args.search)
    if args.action == "list":
        return call("task", "list", *project, "--page", str(args.page))
    task = str(args.task)

    def read():
        return call("task", "get", task, *project)

    if args.action == "show":
        return read()
    if args.action == "review":
        return call("auth", "can-i", "tasks.enqueue", "--task", task, *project)
    if args.action == "preview":
        return call("task", "update", task, *project, "--input", args.input, "--dry-run")
    submit = ["--plan", args.plan, "--client-request-id", args.request_id]
    if args.action == "enqueue":
        return call("task", "enqueue", task, *project, *submit)
    receipt = call("task", "update", task, *project, "--input", args.input, *submit)
    if receipt.get("state") != "succeeded":
        return receipt
    actual = read()
    if receipt.get("operation") != "tasks.update" or receipt.get("client_request_id") != args.request_id:
        raise Stopped("unexpected_receipt")
    fields = receipt["result"]
    if not fields or fields.get("id") != args.task or any(actual.get(k) != v for k, v in fields.items()):
        raise Stopped("readback_mismatch")
    return dict(receipt, readback_verified=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("action", choices=("identity", "catalog", "describe", "logout", "export", "query", "plan", "commit", "projects", "regions", "list", "show", "preview", "apply", "review", "enqueue", "receipt"))
    parser.add_argument("--profile", required=True)
    parser.add_argument("--cli-sha256", help="Expected SHA-256 of the installed CLI file")
    parser.add_argument("--cli", default="geoflow")
    parser.add_argument("--project", type=int)
    parser.add_argument("--search")
    parser.add_argument("--page", type=int, default=1)
    parser.add_argument("--task", type=int)
    parser.add_argument("--operation")
    parser.add_argument("--input")
    parser.add_argument("--plan")
    parser.add_argument("--request-id")
    parser.add_argument("--output")
    parser.add_argument("--credentials-file")
    uploads = parser.add_mutually_exclusive_group()
    uploads.add_argument("--upload")
    uploads.add_argument("--upload-list")
    args = parser.parse_args()
    required = []
    if args.action == "describe":
        required.append("operation")
    elif args.action == "export":
        required.extend(["input", "output"])
    elif args.action in ("query", "plan", "commit"):
        required.extend(["operation", "input"])
        if args.action == "commit":
            required.extend(["plan", "request_id"])
    elif args.action not in ("identity", "catalog", "logout", "projects", "receipt"):
        required.append("project")
        if args.action not in ("list", "regions"):
            required.append("task")
    if args.action in ("preview", "apply"):
        required.append("input")
    if args.action in ("apply", "enqueue"):
        required.append("plan")
    if args.action in ("apply", "enqueue", "receipt"):
        required.append("request_id")
    if args.action == "regions":
        required.append("search")
    if args.action in ("plan", "commit") and (args.operation in (
        "content.admins.create", "content.tokens.create", "content.security-settings.password.update",
        "content.updater.operations.create") or (args.operation == "content.admins.update" and args.credentials_file)):
        required.append("credentials_file")
    if args.action == "commit" and args.operation in (
        "content.tokens.create",
        "content.workspace.protected-actions.execute", "content.channels.create", "content.channels.secret.rotate",
        "content.channels.secret.reveal", "content.channels.package.download", "content.link-pool.imports.errors",
    ):
        required.append("output")
    if args.action == "query" and args.operation in (
        "content.updater.bootstrap.download", "content.site.permalinks.migration-map", "content.theme-packages.exports.download",
        "content.theme-replications.package.download", "content.theme-replications.preview",
        "content.themes.installed.preview-frame", "content.themes.builtin.preview-frame",
        "content.hosted-sites.permalinks.migration-map", "content.link-pool.dashboard.export", "content.workspace.attachments.download", "content.workspace.media.download", "content.articles.exports.download", "content.manual-publications.export", "content.url-changes.download"):
        required.append("output")
    documents = ("content.knowledge-bases.create", "content.knowledge-bases.files.upload", "content.enterprise-knowledge.create")
    images = ("content.image-libraries.items.upload", "content.articles.editor.images.upload",
              "content.enterprise-knowledge.images.upload", "content.knowledge-media.create", "content.knowledge-media.replace")
    if args.action in ("plan", "commit") and (args.operation in images or args.operation in ("content.workspace.attachments.upload", "content.theme-packages.imports.create")
            or (args.operation in documents and (args.upload or args.upload_list))
            or (args.operation in ("content.topic-batches.preview", "content.link-pool.imports.preflight", "content.link-pool.imports.errors", "content.link-pool.imports.create") and args.upload)):
        multiple = args.operation in documents or args.operation == "content.image-libraries.items.upload"
        required.append("upload_list" if args.upload_list and multiple else "upload")
    for key in ("credentials_file", "upload_list", "upload", "output", "operation", "search", "project", "task", "input", "plan", "request_id"):
        if bool(getattr(args, key)) != (key in required):
            parser.error(f"unexpected or missing --{key.replace('_','-')} for {args.action}")
    try:
        result = run(args)
    except (Stopped, OSError, ValueError, KeyError, TypeError, AttributeError, subprocess.TimeoutExpired) as exc:
        print(json.dumps({"state": "unverified", "reason": str(exc) if isinstance(exc, Stopped) else type(exc).__name__,
                          "client_request_id": args.request_id}, ensure_ascii=False))
        return 1
    print(json.dumps(result, ensure_ascii=False))
    return int(result.get("state") in ("failed", "cancelled", "unavailable"))


if __name__ == "__main__":
    sys.exit(main())
