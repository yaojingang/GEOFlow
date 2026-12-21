"""Run the mixed workload through the production entrypoint and Nginx template on an internal Docker network."""

import argparse
import hashlib
import json
import secrets
import tempfile
import time
from collections import Counter
from contextlib import ExitStack
from pathlib import Path
from string import Template

import requests
from account_batch_a import ADMIN, isolated_postgres, verify
from account_mixed import exercise_load
from account_replicas import APP, ROOT, Replicas, docker


class Cluster:
    container = Replicas.container

    def __init__(self, db, resources, image, seconds):
        self.pg = db
        self.resources = resources
        self.network = "gf-prod-qa-" + secrets.token_hex(7)
        self.image = docker("image", "inspect", "--format", "{{.Id}}", image)
        self.mixed_seconds = seconds

    def prepare(self, env):
        docker("network", "create", "--internal", self.network)
        self.resources.callback(docker, "network", "rm", self.network)
        docker("network", "connect", "--alias", "database", self.network, self.pg.container_id)
        self.resources.callback(docker, "network", "disconnect", self.network, self.pg.container_id)

    def start(self, env, port):
        folder = Path(env["GEOFLOW_BROWSER_TEST_ROOT"])
        dot = folder / ".env"
        dot.touch(mode=0o600)
        self.trace = folder / "requests.jsonl"
        self.trace.touch()
        volume = docker("volume", "create")
        self.resources.callback(docker, "volume", "rm", volume)
        self.container("redis", "redis:8-alpine", "redis-server", ["--appendonly", "yes"])
        settings = {
            k: v
            for k, v in env.items()
            if k.startswith(
                (
                    "SESSION_",
                    "GEOFLOW_ACCOUNT_",
                    "ADMIN_BASE",
                    "GEOFLOW_SECURITY_",
                    "GEOFLOW_ADMIN_UI_",
                    "APP_KEY",
                    "APP_URL",
                    "APP_LOCALE",
                )
            )
        }
        settings.update(
            APP_ENV="production",
            APP_DEBUG="false",
            DB_CONNECTION="pgsql",
            DB_HOST="database",
            DB_DATABASE="batch_a",
            DB_USERNAME="fixture",
            DB_PASSWORD=env["GEOFLOW_TEST_PG_SECRET"],
            DB_PORT="5432",
            CACHE_STORE="redis",
            REDIS_HOST="redis",
            REDIS_CLIENT="phpredis",
            SESSION_DRIVER="database",
            QUEUE_CONNECTION="redis",
            REDIS_QUEUE_RETRY_AFTER="960",
            AUTO_CACHE_VIEWS="false",
            BROADCAST_CONNECTION="null",
            MAIL_MAILER="array",
            LOG_CHANNEL="stderr",
            GEOFLOW_UPDATE_CHECK_ENABLED="false",
        )
        self.apps = []
        self.workers = []
        for role in ("app", "app", "worker", "worker"):
            command = (
                ["php-fpm", "-F"]
                if role == "app"
                else [
                    "php",
                    "-d",
                    "memory_limit=256M",
                    "artisan",
                    "queue:work",
                    "redis",
                    "--queue=system-updates,geoflow,distribution,theme-replication,default",
                    "--sleep=1",
                    "--tries=1",
                    "--timeout=930",
                    "--memory=128",
                    "--max-jobs=100",
                    "--max-time=3600",
                ]
            )
            cid = self.container(
                role,
                self.image,
                "/usr/local/bin/geoflow-entrypoint-prod",
                command,
                ["-v", str(dot) + ":" + APP + "/.env:ro", "-v", volume + ":" + APP + "/storage", "--memory", "768m"],
                settings,
            )
            (self.apps if role == "app" else self.workers).append(cid)
        source = ROOT / "docker/nginx"
        template = (source / "default.conf.template").read_text()
        conf = Template(template).safe_substitute(
            GEOFLOW_NGINX_PUBLIC_SCHEME="http",
            GEOFLOW_NGINX_PUBLIC_PORT=str(port),
            GEOFLOW_NGINX_PRIMARY_HOST="127.0.0.1",
            GEOFLOW_NGINX_PRIMARY_ALIASES="localhost",
            GEOFLOW_NGINX_HOSTED_ROOT_DOMAIN="hosted.test",
            GEOFLOW_NGINX_CITY_SUBSITE_WILDCARDS="*.city.test",
        )
        proxy = folder / "default.conf"
        proxy.write_text("""log_format evidence '["$upstream_addr","$request_method",$status]';\n""" + conf)
        snippet = folder / "app.conf"
        snippet.write_text(
            (source / "geoflow-app.conf")
            .read_text()
            .replace("access_log /var/log/nginx/access.log;", "access_log /tmp/requests.jsonl evidence;")
        )
        self.proxy = self.container(
            "proxy",
            "nginx:1.27-alpine",
            "nginx",
            ["-g", "daemon off;"],
            [
                "-v",
                str(proxy) + ":/etc/nginx/conf.d/default.conf:ro",
                "-v",
                str(snippet) + ":/etc/nginx/snippets/geoflow-app.conf:ro",
                "-v",
                str(self.trace) + ":/tmp/requests.jsonl",
                "-p",
                f"127.0.0.1:{port}:80",
            ],
        )
        with requests.Session() as client:
            client.trust_env = False
            for _ in range(100):
                try:
                    reply = client.get(env["APP_URL"] + "/" + ADMIN + "/login", allow_redirects=False, timeout=3)
                    if reply.status_code == 200:
                        break
                    if reply.status_code not in (502, 504):
                        raise RuntimeError(f"Cluster login returned {reply.status_code}")
                except requests.RequestException:
                    pass
                time.sleep(0.5)
            else:
                raise RuntimeError("Production entrypoint did not start")
        self.trace.write_text("")


def load(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    group = db.replicas
    exercise_load(group, base, data, password, run, binary, helper, hashlib.sha256(binary.read_bytes()).hexdigest())
    totals = Counter(json.loads(line)[0] for line in group.trace.read_text().splitlines())
    assert len(totals) == 2 and all(addr.endswith(":9000") and "," not in addr for addr in totals)
    assert all(docker("inspect", "-f", "{{.State.Running}}", cid) == "true" for cid in group.apps + group.workers)
    print(
        json.dumps(
            {
                "image": group.image,
                "entrypoint": "production",
                "fpm_requests": sorted(totals.values()),
                "workers": len(group.workers),
            }
        )
    )


load.release_test = True
load.content_test = True

if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("--image", required=True)
    parser.add_argument("--seconds", type=int, default=300)
    args = parser.parse_args()
    with (
        tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as tmp,
        isolated_postgres() as db,
        ExitStack() as resources,
    ):
        db.replicas = Cluster(db, resources, args.image, args.seconds)
        verify(Path(tmp).resolve(), load, db)
