"""Cold restore of synthetic account receipts, a pending Redis job and private files on a second host."""

import argparse
import hashlib
import json
import platform
import secrets
import subprocess
import sys
import tempfile
import time
from contextlib import ExitStack
from pathlib import Path

import requests
from account_cluster import ADMIN, Cluster, docker, isolated_postgres, verify
from bs4 import BeautifulSoup

# A moving major tag can leave the restore host unable to load newer snapshots.
REDIS_IMAGE = "redis:8.12.2-alpine"


def digest(p):
    return hashlib.sha256(p.read_bytes()).hexdigest()


class Recovery(Cluster):
    def __init__(self, pg, stack, args, backup):
        super().__init__(pg, stack, args.image, 0)
        self.backup = backup
        self.state = None
        if args.restore:
            self.state = json.loads((backup / "state.json").read_text())
            for filename in ("database.dump", "queue.rdb", "files.tar"):
                if digest(backup / filename) != self.state["files"][filename]:
                    raise ValueError("Backup digest mismatch")
        self.started = time.monotonic()

    def container(self, name, image, entry, cmd, options=(), env=None):
        if name == "redis":
            image = REDIS_IMAGE
        if name == "redis" and self.state:
            options = ["-v", str(self.backup / "queue.rdb") + ":/restore.rdb:ro"]
            entry = "sh"
            cmd = [
                "-ec",
                "cp /restore.rdb /data/dump.rdb; exec redis-server --appendonly no",
            ]
        if name == "proxy":
            # Keep Nginx's log inside the container. Its master changes the
            # owner of bind-mounted logs on Linux, including the runner's file.
            options = list(options)
            index = options.index(str(self.trace) + ":/tmp/requests.jsonl")
            del options[index - 1 : index + 1]
        cid = super().container(name, image, entry, cmd, options, env)
        if name == "redis":
            self.redis = cid
        return cid

    def start(self, env, port):
        self.key = env["APP_KEY"]
        if self.state:
            # Validate the RDB before replacing even the disposable database.
            subprocess.run(
                [
                    "docker",
                    "run",
                    "--rm",
                    "--pull=never",
                    "--network",
                    "none",
                    "-v",
                    str(self.backup / "queue.rdb") + ":/restore.rdb:ro",
                    "--entrypoint",
                    "redis-check-rdb",
                    REDIS_IMAGE,
                    "/restore.rdb",
                ],
                stdout=subprocess.DEVNULL,
                check=True,
            )
            self.key = env["APP_KEY"] = self.state["key"]
            self.pg.admin.execute("drop database batch_a")
            self.pg.admin.execute("create database batch_a")
            with (self.backup / "database.dump").open("rb") as sql:
                subprocess.run(
                    [
                        "docker",
                        "exec",
                        "-i",
                        self.pg.container_id,
                        "pg_restore",
                        "--exit-on-error",
                        "--no-owner",
                        "-U",
                        "fixture",
                        "-d",
                        "batch_a",
                    ],
                    stdin=sql,
                    check=True,
                )
        # Only the empty marker is mounted. Configuration is injected via env.
        marker = Path(env["GEOFLOW_BROWSER_TEST_ROOT"]) / ".env"
        marker.touch(mode=0o644, exist_ok=False)
        marker.chmod(0o644)
        try:
            super().start(env, port)
        except Exception as exc:
            print("startup", type(exc).__name__)
            for cid in [*getattr(self, "apps", []), getattr(self, "proxy", None)]:
                if not cid:
                    continue
                print(
                    "state",
                    docker(
                        "inspect", "-f", "{{.State.Status}} {{.State.ExitCode}}", cid
                    ),
                )
                logs = subprocess.run(
                    ["docker", "logs", "--tail", "120", cid],
                    capture_output=True,
                    check=False,
                )
                messages = (logs.stdout + logs.stderr).lower()
                for term in [
                    b"permission denied",
                    b"waiting for postgres",
                    b"connection refused",
                    b"ready to handle connections",
                    b"sqlstate",
                    b"emerg",
                    b"not found",
                    b"exception",
                    b"error",
                    b"upstream",
                ]:
                    if term in messages:
                        print("diagnostic", term.decode())
            raise
        if self.state:
            with (self.backup / "files.tar").open("rb") as store:
                subprocess.run(
                    [
                        "docker",
                        "exec",
                        "-i",
                        self.apps[0],
                        "tar",
                        "-xf",
                        "-",
                        "-C",
                        "storage/app",
                    ],
                    stdin=store,
                    check=True,
                )
            assert (
                docker(
                    "exec",
                    self.redis,
                    "redis-cli",
                    "config",
                    "set",
                    "appendonly",
                    "yes",
                )
                == "OK"
            )

    def artisan(self, script):
        return docker(
            "exec",
            self.apps[0],
            "php",
            "-r",
            r"""require 'vendor/autoload.php'; $app=require 'bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();"""
            + script,
        )

    def persist(self, state):
        self.artisan(r"""Illuminate\Support\Facades\Cache::forget('topics:sitemap:primary');
            App\Jobs\BuildTopicSitemapManifest::dispatch('primary')->onQueue('recovery-check');""")
        assert self.artisan("echo app('queue')->size('recovery-check');") == "1"
        docker("stop", *self.workers, *self.apps)
        assert docker("exec", self.redis, "redis-cli", "save") == "OK"
        docker("cp", self.redis + ":/data/dump.rdb", str(self.backup / "queue.rdb"))
        with (self.backup / "database.dump").open("wb") as file:
            subprocess.run(
                [
                    "docker",
                    "exec",
                    self.pg.container_id,
                    "pg_dump",
                    "-U",
                    "fixture",
                    "-Fc",
                    "batch_a",
                ],
                stdout=file,
                check=True,
            )
        with (self.backup / "files.tar").open("wb") as file:
            subprocess.run(
                [
                    "docker",
                    "cp",
                    self.apps[0] + ":/var/www/html/storage/app/private",
                    "-",
                ],
                stdout=file,
                check=True,
            )
        state["files"] = {
            name: digest(self.backup / name)
            for name in ["database.dump", "queue.rdb", "files.tar"]
        }
        (self.backup / "state.json").write_text(json.dumps(state))

    def consume(self):
        size = "echo app('queue')->size('recovery-check');"
        assert self.artisan(size) == "1"
        assert (
            self.artisan("echo (int)app('cache')->has('topics:sitemap:primary');")
            == "0"
        )
        docker(
            "exec",
            self.apps[1],
            "php",
            "artisan",
            "queue:work",
            "redis",
            "--once",
            "--queue=recovery-check",
            "--tries=1",
            "--timeout=60",
        )
        assert self.artisan(size) == "0"
        assert (
            self.artisan("echo (int)app('cache')->has('topics:sitemap:primary');")
            == "1"
        )
        assert not self.pg.execute("select id from failed_jobs")


def exercise(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    h = db.replicas
    api = base + "/api/v1/management/account"
    admin = base + "/" + ADMIN
    state = h.state or {
        "data": data,
        "key": h.key,
        "password": password,
        "profiles": {},
        "phar": digest(binary),
        "skill": digest(helper),
        "machine": platform.machine(),
        "system": platform.system(),
    }
    data = state["data"]
    assert (
        len(data["actors"]) == 5
        and digest(binary) == state["phar"]
        and digest(helper) == state["skill"]
    )

    def send(s, mode, rid, **kw):
        response = s.post(
            api + "/actions",
            headers={"X-Client-Request-Id": rid},
            json=dict(action="account.welcome.dismiss", mode=mode, input={}, **kw),
            timeout=18,
        )
        assert response.status_code == 200, (mode, response.status_code)
        return response.json()["data"]

    for user, actor in data["actors"].items():
        w, s = requests.Session(), requests.Session()
        w.trust_env = s.trust_env = False
        if not h.state:
            csrf = BeautifulSoup(
                w.get(admin + "/login", timeout=10).content, "html.parser"
            ).select_one("input[name=_token]")["value"]
            auth = {"username": user, "password": password}
            assert (
                w.post(
                    admin + "/login",
                    data=dict(auth, _token=csrf),
                    timeout=10,
                    allow_redirects=False,
                ).status_code
                == 302
            )
            login = s.post(
                api + "/sessions", json=dict(auth, permission_set="account"), timeout=15
            )
            assert login.status_code == 200
            token = login.json()["data"]["token"]
            s.headers["Authorization"] = "Bearer " + token
            rid = secrets.token_hex(12)
            plan = send(s, "preview", secrets.token_hex(12))["plan"]
            rec = send(s, "apply", rid, plan=plan)
            assert rec["state"] == "succeeded"
            marker = secrets.token_hex(20)
            docker(
                "exec",
                h.apps[0],
                "sh",
                "-ec",
                'mkdir -p storage/app/private; printf %s "$1" > "storage/app/private/$2"',
                "qa",
                marker,
                user,
            )
            state["profiles"][user] = {
                "cookies": w.cookies.get_dict(),
                "token": token,
                "rid": rid,
                "plan": plan,
                "receipt": rec,
                "marker": marker,
            }
        profile = state["profiles"][user]
        if h.state:
            w.cookies.update(profile["cookies"])
            s.headers["Authorization"] = "Bearer " + profile["token"]
        assert (
            docker("exec", h.apps[1], "cat", "storage/app/private/" + user)
            == profile["marker"]
        )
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
            stdin=state["password"] + "\n",
        )
        rid, rec = profile["rid"], profile["receipt"]
        expected = (
            sorted([data["a"], data["b"]])
            if user in ("pilot_owner", "pilot_super_admin")
            else [data["a"]]
        )
        for project in [data["a"], data["b"]]:
            status = w.get(
                admin + "/projects/" + str(project), allow_redirects=False, timeout=12
            ).status_code
            assert status == (200 if project in expected else 403), (user, status)

        def cli(*a, user=user):
            result = json.loads(
                run(
                    binary,
                    "account",
                    *a,
                    "--profile",
                    user,
                    "--no-interaction",
                    isolated=True,
                )
            )
            return result.get("data", result)

        def skill(*a, user=user):
            return json.loads(
                run(
                    sys.executable,
                    helper,
                    *a,
                    "--cli",
                    binary,
                    "--profile",
                    user,
                    "--cli-sha256",
                    state["phar"],
                    isolated=True,
                )
            )

        for view in [
            s.get(api + "/projects", timeout=10).json()["data"],
            cli("project", "list"),
            skill("projects"),
        ]:
            assert sorted(v["id"] for v in view["items"]) == expected
        repeated = send(s, "apply", rid, plan=profile["plan"])
        assert repeated["replayed"]
        for checked in [
            repeated,
            s.get(api + "/receipts/" + rid, timeout=10).json()["data"],
            cli("receipt", rid),
            skill("receipt", "--request-id", rid),
        ]:
            assert (
                checked["operation_id"] == rec["operation_id"]
                and checked["state"] == "succeeded"
                and checked["result"] == rec["result"]
            )
        assert (
            len(
                db.execute(
                    "select id from management_operations where client_request_id=?",
                    (rid,),
                )
            )
            == 1
        )
        assert (
            db.execute(
                "select welcome_seen_version from admins where id=?", (actor["actor"],)
            )[0]["welcome_seen_version"]
            == rec["result"]["version"]
        )
        if h.state:
            second = secrets.token_hex(12)
            fresh = send(
                s,
                "apply",
                second,
                plan=send(s, "preview", secrets.token_hex(12))["plan"],
            )
            assert (
                fresh["state"] == "succeeded"
                and fresh["operation_id"] != rec["operation_id"]
            )
            assert (
                skill("receipt", "--request-id", second)["operation_id"]
                == fresh["operation_id"]
            )
        print(
            json.dumps(
                {
                    "role": user,
                    "projects": expected,
                    "receipt_hash": hashlib.sha256(
                        rec["operation_id"].encode()
                    ).hexdigest(),
                    "replayed": True,
                    "records": 1,
                    "new_write": bool(h.state),
                }
            ),
            flush=True,
        )
    if h.state:
        h.consume()
    else:
        h.persist(state)
    print(
        json.dumps(
            {
                "source": [state["system"], state["machine"]],
                "host": [platform.system(), platform.machine()],
                "restored": bool(h.state),
                "phar": state["phar"],
                "skill": state["skill"],
                "seconds": round(time.monotonic() - h.started, 2),
                "files": state["files"],
            }
        ),
        flush=True,
    )


exercise.content_test = exercise.release_test = True
if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Assertions required")
    p = argparse.ArgumentParser()
    p.add_argument("--image", required=True)
    p.add_argument("--restore", action="store_true")
    p.add_argument("--folder", type=Path, required=True)
    args = p.parse_args()
    with (
        tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as tmp,
        isolated_postgres() as db,
        ExitStack() as stack,
    ):
        if not args.restore:
            args.folder.mkdir(mode=0o700)
        db.replicas = Recovery(db, stack, args, args.folder.resolve())
        verify(Path(tmp).resolve(), exercise, db)
