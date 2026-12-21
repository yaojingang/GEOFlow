"""Run the installed release clients through two isolated PHP-FPM replicas with shared PostgreSQL and Redis."""

import argparse
import base64
import csv
import hashlib
import io
import json
import os
import secrets
import shutil
import subprocess
import tempfile
import time
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from contextlib import ExitStack
from pathlib import Path

import requests
from account_batch_a import ADMIN, isolated_postgres, verify
from account_batch_g import matrix
from account_task_pilot import ROOT

APP = "/var/www/html"
LLAMA = "ghcr.io/ggml-org/llama.cpp@sha256:2819eb6e66a3748779389ee00ad9fa3b70671db6f066fa259931b732b5e72c10"
MODEL_SHA = "74a4da8c9fdbcd15bd1f6d01d621410d31c6fc00986f5eb687824e7b93d7a9db"
TEMP = "/tmp/geoflow-workflow-browser-replica"


def docker(*args, env=None):
    return subprocess.check_output(["docker", *args], env=env, text=True).strip()


class Replicas:
    def __init__(self, pg, image, resources, model):
        self.model = model.resolve(strict=True)
        with self.model.open("rb") as stream:
            if hashlib.file_digest(stream, "sha256").hexdigest() != MODEL_SHA:
                raise ValueError("Expected Qwen2.5-0.5B-Instruct Q4_K_M")
        self.pg = pg
        self.image = docker("image", "inspect", "--format", "{{.Id}}", image)
        self.resources = resources
        self.network = "gfqa-" + secrets.token_hex(7)
        self.secret = secrets.token_hex(32)

    def prepare(self, env):
        docker("network", "create", "--internal", self.network)
        self.resources.callback(docker, "network", "rm", self.network)
        from account_wordpress import WordPress

        self.wp = WordPress(self.container, docker)
        env["GEOFLOW_TEST_WP_PASSWORD"] = self.wp.install()
        env["GEOFLOW_TEST_RECEIVER_SECRET"] = self.secret

    def export(self, user, channel, project, reference, web=None, action=None, cli=None, skill=None, source=None):
        allowed = user in ("pilot_owner", "pilot_super_admin", "pilot_staff")
        start = time.monotonic()
        self.pages = 0
        content = b""
        payload = {"project_id": project}
        if channel == "web":
            response = web()
            assert response.status_code == (200 if allowed else 403), response.status_code
            if allowed:
                content = response.content
        elif channel == "api":
            cursor = 0
            while cursor is not None:
                page = action("leads.export", dict(payload, after_id=cursor), deny=not allowed)
                if not allowed:
                    break
                self.pages += 1
                content += base64.b64decode(page["csv_base64"], validate=True)
                assert page["next_id"] is None or page["next_id"] > cursor
                cursor = page["next_id"]
        else:
            source.write_text(json.dumps(payload))
            target = source.with_name(f"{user}-{channel}.csv")
            args = ["--input", source, "--output", target]
            result = (
                cli("leads", "export", *args, fail=not allowed)
                if channel == "cli"
                else skill("export", *args, fail=not allowed)
            )
            assert target.exists() == allowed
            if allowed:
                assert result["count"] == 5002 and target.stat().st_mode & 0o077 == 0
                content = target.read_bytes()
        if allowed and channel == "api":
            assert self.pages == 6
        self.export_ms = round((time.monotonic() - start) * 1000, 1)
        if allowed:
            records = list(csv.reader(io.StringIO(content.decode("utf-8-sig"))))
            assert [int(row[0]) for row in records[1:]] == list(range(1, 5003)), (user, channel, len(records))
            assert b"outside-alpha" not in content
        self.export_result = {
            "rows": 5002 if allowed else 0,
            "sha256": hashlib.sha256(content).hexdigest() if allowed else None,
        }
        assert self.export_result == reference.setdefault("export", self.export_result)

    def container(self, name, image, entry, cmd, options=(), env=None):
        env = env or {}
        networks = ["--network", f"name={self.network},alias={name}"]
        if name == "proxy":
            ingress = docker("network", "create", self.network + "-front")
            self.resources.callback(docker, "network", "rm", ingress)
            networks.extend(["--network", self.network + "-front"])
        cid = docker(
            "run",
            "--pull=never",
            "-d",
            *networks,
            "--entrypoint",
            entry,
            *options,
            *[v for k in env for v in ("-e", k)],
            image,
            *cmd,
            env={**os.environ, **env},
        )
        self.resources.callback(docker, "rm", "-fv", cid)
        return cid

    def start(self, environment, port):
        self.base = Path(environment["GEOFLOW_BROWSER_TEST_ROOT"])
        store = self.base / "storage"
        self.trace = store / "replicas.jsonl"
        self.trace.touch(mode=0o600)
        docker("network", "connect", "--alias", "database", self.network, self.pg.container_id)
        self.resources.callback(docker, "network", "disconnect", self.network, self.pg.container_id)
        # The image supplies the production autoloader and application. Only mount the isolated test router.
        files = ["composer.lock", "version.json", "bootstrap/app.php", "bootstrap/providers.php"]
        for folder in ("app", "config", "routes"):
            files.extend(str(path.relative_to(ROOT)) for path in (ROOT / folder).rglob("*.php"))
        checksums = "".join(f"{hashlib.sha256((ROOT / path).read_bytes()).hexdigest()}  {path}\n" for path in files)
        subprocess.run(
            [
                "docker",
                "run",
                "--pull=never",
                "--rm",
                "--network",
                "none",
                "-i",
                "-w",
                APP,
                "--entrypoint",
                "sha256sum",
                self.image,
                "--quiet",
                "-c",
                "-",
            ],
            input=checksums,
            text=True,
            check=True,
        )
        self.inference = self.container(
            "inference.test",
            LLAMA,
            "/app/llama-server",
            [
                "-m",
                "/model.gguf",
                "--host",
                "0.0.0.0",
                "--port",
                "8080",
                "--alias",
                "qwen-local",
                "-c",
                "2048",
                "-np",
                "1",
                "-t",
                "2",
                "--seed",
                "7",
                "--temp",
                "0",
                "--no-warmup",
            ],
            ["-v", str(self.model) + ":/model.gguf:ro", "--memory", "2g", "--cpus", "2"],
        )
        self.redis = self.container("redis", "redis:8-alpine", "redis-server", ["--save", "", "--appendonly", "no"])
        self.receiver = self.container(
            "receiver.test",
            self.image,
            "php",
            ["-S", "0.0.0.0:8787", APP + "/docs/distribution/agent-sample/php/geoflow-agent.php"],
            ["--user", "65534:65534"],
            {
                "GEOFLOW_KEY_ID": "qa-agent",
                "GEOFLOW_SECRET": self.secret,
                "GEOFLOW_STORAGE_DIR": "/tmp/received",
                "GEOFLOW_PUBLIC_BASE_URL": "http://receiver.test:8787",
            },
        )
        for name in ("build", "assets"):
            path = store / "app/public" / name
            if path.is_symlink():
                path.unlink()
                shutil.copytree(ROOT / "public" / name, path)
        env = {
            k: v.replace(str(self.base), TEMP)
            for k, v in environment.items()
            if k not in ("PATH", "HOME", "GEOFLOW_TEST_RECEIVER_SECRET", "GEOFLOW_TEST_WP_PASSWORD")
        }
        env.update(
            CACHE_STORE="redis",
            REDIS_HOST="redis",
            REDIS_CLIENT="phpredis",
            SESSION_DRIVER="database",
            QUEUE_CONNECTION="redis",
            REDIS_QUEUE_RETRY_AFTER="960",
            GEOFLOW_OUTBOUND_PRIVATE_TARGETS="receiver.test:8787,inference.test:8080,wordpress.test:80",
        )
        self.apps = []
        shared = self.base / "shared"
        shared.mkdir()
        (shared / "test.sqlite").touch()
        (shared / ".browser-test-only").touch()
        for name in ("first", "second"):
            cid = self.container(
                name,
                self.image,
                "sh",
                ["-ec", "exec php-fpm -F -O"],
                [
                    "--user",
                    f"{os.getuid()}:{os.getgid()}",
                    "-v",
                    str(ROOT / "tests/Browser") + ":" + APP + "/tests/Browser:ro",
                    "-v",
                    str(shared) + ":" + TEMP,
                    "-v",
                    str(store) + ":" + TEMP + "/storage",
                    "--memory",
                    "768m",
                ],
                dict(env, GEOFLOW_TEST_REPLICA=name),
            )
            self.apps.append(cid)
        for _ in range(80):
            if (
                subprocess.call(
                    [
                        "docker",
                        "exec",
                        self.apps[0],
                        "php",
                        "-r",
                        "exit(@file_get_contents('http://inference.test:8080/health')?0:1);",
                    ],
                    stdout=subprocess.DEVNULL,
                )
                == 0
            ):
                break
            time.sleep(0.25)
        else:
            raise RuntimeError("Local model did not start")
        conf = self.base / "nginx.conf"
        conf.write_text("""worker_processes 1;
events { worker_connections 256; }
http {
    upstream replicas { server first:9000; server second:9000; }
    server {
        listen 80;
        client_max_body_size 64m;
        location / {
            include fastcgi_params;
            fastcgi_param SCRIPT_FILENAME /var/www/html/tests/Browser/account_task_pilot.php;
            fastcgi_param SCRIPT_NAME /index.php;
            fastcgi_param HTTP_AUTHORIZATION $http_authorization;
            fastcgi_connect_timeout 1s;
            fastcgi_next_upstream error timeout;
            fastcgi_next_upstream_tries 2;
            fastcgi_pass replicas;
        }
    }
}
""")
        self.proxy = self.container(
            "proxy",
            "nginx:1.27-alpine",
            "nginx",
            ["-g", "daemon off;"],
            ["-v", str(conf) + ":/etc/nginx/nginx.conf:ro", "-p", f"127.0.0.1:{port}:80"],
        )
        for _ in range(60):
            try:
                response = requests.get(f"http://127.0.0.1:{port}/{ADMIN}/login", timeout=3, proxies={"http": ""})
                if response.status_code == 200:
                    return
                if response.status_code == 500:
                    break
            except requests.RequestException:
                pass
            time.sleep(0.25)
        raise RuntimeError("Replica readiness failed")

    def failover(self, session, api, expected):
        # Read with the original token while one replica is offline. Never retry a mutation.
        headers = {"Authorization": session.headers["Authorization"]}

        def read(_):
            started = time.monotonic()
            with requests.Session() as client:
                client.trust_env = False
                response = client.get(api + "/projects", headers=headers, timeout=20)
            assert response.status_code == 200, response.status_code
            rows = response.json()["data"]["items"]
            assert sorted(row["id"] for row in rows) == sorted(expected)
            return (time.monotonic() - started) * 1000

        def burst():
            with ThreadPoolExecutor(max_workers=6) as pool:
                points = sorted(pool.map(read, range(24)))
            return {"requests": len(points), "p95_ms": round(points[22], 1)}

        offset = len(self.trace.read_text().splitlines())
        docker("stop", "-t", "8", self.apps[0])
        single = burst()
        log = self.trace.read_text().splitlines()[offset:]
        assert len(log) == 24 and all(json.loads(line)[0] == "second" for line in log)
        docker("start", self.apps[0])
        for _ in range(60):
            if (
                subprocess.call(
                    ["docker", "exec", self.apps[0], "php", "-r", "exit(@fsockopen('127.0.0.1',9000)?0:1);"],
                    stdout=subprocess.DEVNULL,
                )
                == 0
            ):
                break
            time.sleep(0.25)
        else:
            raise RuntimeError("Restarted FPM did not become ready")
        docker("exec", self.proxy, "nginx", "-e", "/dev/null", "-s", "reload")
        for _ in range(40):
            read(0)
            if json.loads(self.trace.read_text().splitlines()[-1])[0] == "first":
                break
        else:
            raise RuntimeError("Restarted replica was not selected")
        offset = len(self.trace.read_text().splitlines())
        recovered = burst()
        assert {json.loads(line)[0] for line in self.trace.read_text().splitlines()[offset:]} == {"first", "second"}
        self.failover_result = {"single": single, "recovered": recovered}

    def sync_policy(self, revision):
        # Wait for both bind mounts to observe the new policy before testing session invalidation.
        for cid in self.apps:
            current = json.loads(docker("exec", cid, "cat", TEMP + "/storage/release.json"))
            assert current["revision"] == revision, (revision, current["revision"])

    def probe(self, user, actor, reference, web=None, action=None):
        model = self.pg.execute("select ai_model_id as id from tasks where id=?", (actor["task"],))[0]["id"]
        self.pg.execute(
            "update ai_models set api_url='http://inference.test:8080/v1',model_id='qwen-local' where id=?", (model,)
        )
        allowed = user not in ("pilot_client", "pilot_staff")
        if web:
            result = web(model)
            assert result.status_code == (200 if allowed else 403), (user, result.status_code)
            if allowed:
                response = result.json()
                assert response["success"] and response["meta"]["http_status"] == 200, (
                    user,
                    response["meta"].get("diagnosis", {}).get("code"),
                )
        else:
            name = "content.ai-models.test"
            payload = {"target": {"modelId": model}, "query": {}, "form": {}}
            draft = action(name, payload, "preview", deny=not allowed)
            if allowed:
                receipt = action(name, payload, "apply", draft["plan"])
                assert receipt["state"] == "succeeded", receipt["state"]
        events = self.pg.execute(
            "select ai_model_id, execution_admin_id, status, operation from ai_model_usage_events order by id"
        )
        if allowed:
            assert events and all(
                e["ai_model_id"] == model and e["execution_admin_id"] == actor["actor"] for e in events
            ), events
            assert any(e["status"] == "succeeded" for e in events), events
        else:
            assert not events and not self.pg.execute("select id from ai_model_usage_attempt_starts")
        assert events == reference.setdefault("ai", events), events
        self.ai_events = events

    def begin(self):
        self.failover_result = None
        self.start_at = len(self.trace.read_text().splitlines())

    def finish(self, user, channel):
        log = [json.loads(line) for line in self.trace.read_text().splitlines()[self.start_at :]]
        assert {row[0] for row in log} == {"first", "second"}
        print(
            json.dumps(
                {
                    "user": user,
                    "transport": channel,
                    "outcome": self.outcome,
                    "ai_events": self.ai_events,
                    "export": self.export_result,
                    "api_pages": self.pages if channel == "api" else None,
                    "export_ms": self.export_ms,
                    "failover": self.failover_result,
                    "replica_requests": Counter(row[0] for row in log),
                    "agent_health": "ok" if user == "pilot_super_admin" else "forbidden",
                }
            ),
            flush=True,
        )

    def health(self, user):
        row = self.pg.execute("select last_health_status from distribution_channels where name='Pilot receiver'")[0]
        if user == "pilot_super_admin":
            assert row["last_health_status"] == "ok", row
        else:
            assert row["last_health_status"] != "ok", row

    def delivery(self, actor, allowed):
        def drain(cid):
            docker("exec", cid, "php", APP + "/tests/Browser/account_task_pilot.php", "replica-worker")

        with ThreadPoolExecutor(2) as pool:
            list(pool.map(drain, self.apps))
        result = {
            "wordpress": self.wp.posts(),
            "runs": self.pg.execute("select task_id,article_id,status from task_runs order by id"),
            "deliveries": self.pg.execute(
                "select article_id,distribution_channel_id,status from article_distributions order by distribution_channel_id"
            ),
            "articles": self.pg.execute("select id,status from articles where task_id=?", (actor["task"],)),
            "received": json.loads(
                docker(
                    "exec",
                    self.receiver,
                    "php",
                    "-r",
                    """$rows=[];foreach(glob('/tmp/received/articles/*.json') as $file){
            $v=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
            $rows[]=[$v['payload']['article']['id'],$v['response']['remote_id']];} echo json_encode($rows);""",
                )
            ),
        }
        assert not self.pg.execute("select id from failed_jobs")
        assert result["articles"] == [{"id": actor["article"], "status": "published" if allowed else "draft"}], result
        if allowed:
            assert result["runs"] and result["runs"][0]["status"] == "completed", result
            assert len(result["runs"]) == 1 and len(result["deliveries"]) == 2, result
            assert all(d["status"] == "synced" and d["article_id"] == actor["article"] for d in result["deliveries"]), (
                result
            )
            assert result["wordpress"] == [
                [f"approved-{actor['actor']}", f"Approved article {actor['actor']}", "publish", True]
            ], result
            assert (
                result["runs"][0]["task_id"] == actor["task"] and result["runs"][0]["article_id"] == actor["article"]
            ), result
            assert (
                result["deliveries"][0]["status"] == "synced"
                and result["deliveries"][0]["article_id"] == actor["article"]
            ), result
            assert result["received"] == [[actor["article"], "geoflow-" + str(actor["article"])]], result
        else:
            assert not any(result[k] for k in ("runs", "deliveries", "received", "wordpress")), result
        self.outcome = result
        return result

    def reset(self):
        self.wp.reset()
        docker(
            "exec",
            self.receiver,
            "php",
            "-r",
            "foreach(glob('/tmp/received/articles/*.json') as $file){unlink($file);}",
        )
        assert docker("exec", self.redis, "redis-cli", "FLUSHALL") == "OK"


if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires assertions")
    if os.environ.get("GEOFLOW_PARITY_CLIENT", "skill") != "skill":
        raise RuntimeError("Requires the installed Skill")
    parser = argparse.ArgumentParser()
    parser.add_argument("--image", required=True, help="Local GEOFlow image built from docker/Dockerfile.prod")
    parser.add_argument("--model", required=True, type=Path, help="Pinned local Qwen2.5-0.5B-Instruct Q4_K_M GGUF")
    parser.add_argument("--mixed-seconds", type=int, default=0)
    args = parser.parse_args()
    with (
        tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as tmp,
        isolated_postgres() as pg,
        ExitStack() as resources,
    ):
        group = Replicas(pg, args.image, resources, args.model)
        group.mixed_seconds = args.mixed_seconds
        pg.replicas = group
        verify(Path(tmp).resolve(), matrix, pg)
        rows = [json.loads(line) for line in group.trace.read_text().splitlines()]
        totals = Counter(row[0] for row in rows)
        assert set(totals) == {"first", "second"} and not any(row[2] >= 500 for row in rows)
        print(
            json.dumps(
                {"replicas": totals, "fpm_image": group.image, "model_sha256": MODEL_SHA, "inference_image": LLAMA}
            )
        )
