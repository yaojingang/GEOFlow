"""Run both opt-in PostgreSQL URL scale tests on a fresh, disposable loopback database."""

import json
import os
import secrets
import subprocess
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PORT = "55439"  # Explicit test database allowlist in UrlChangePostgreSqlTest.


def metrics(lines):
    samples = {"URL_CATEGORY_SCALE": [], "URL_SCALE": []}
    for line in lines:
        key, _, value = line.partition(" ")
        if key in samples:
            row = json.loads(value)
            row.pop("query_plan", None)
            samples[key].append(row)
    if [(x["articles"], x["target_articles"], x["hosted_records"]) for x in samples["URL_CATEGORY_SCALE"]] != [
        (100000, 10000, 0),
        (300000, 200000, 50000),
    ] or [(x["articles"], x["rules"], x["slug_histories"]) for x in samples["URL_SCALE"]] != [
        (100000, 1, 0),
        (300000, 10, 0),
        (500000, 30, 2510000),
    ]:
        raise ValueError("Incomplete scale run")
    return samples


def main():
    secret = secrets.token_hex(24)
    cid = subprocess.check_output(
        [
            "docker",
            "run",
            "--rm",
            "--pull=never",
            "-d",
            "--shm-size=512m",
            "-p",
            f"127.0.0.1:{PORT}:5432",
            "-e",
            "POSTGRES_DB=geoflow_hosted_test",
            "-e",
            "POSTGRES_USER=fixture",
            "-e",
            "POSTGRES_PASSWORD",
            "pgvector/pgvector:pg18",
        ],
        env=dict(os.environ, POSTGRES_PASSWORD=secret),
        text=True,
    ).strip()
    try:
        for _ in range(60):
            if not subprocess.call(
                ["docker", "exec", cid, "pg_isready", "-h", "127.0.0.1", "-U", "fixture", "-d", "geoflow_hosted_test"],
                stdout=subprocess.DEVNULL,
            ):
                break
            time.sleep(1)
        else:
            raise RuntimeError("Temporary PostgreSQL startup failed")
        env = {
            "PATH": os.environ["PATH"],
            "HOME": os.environ["HOME"],
            "DB_HOST": "127.0.0.1",
            "DB_PORT": PORT,
            "DB_USERNAME": "fixture",
            "DB_PASSWORD": secret,
            "DB_DATABASE": "geoflow_hosted_test",
            "GEOFLOW_URL_SCALE": "1",
            "GEOFLOW_URL_HISTORY_STRESS": "1",
            "GEOFLOW_URL_SCALE_ONLY": "",
        }
        if (
            (ROOT / "bootstrap/cache/config.php").exists()
            or (ROOT / ".env").exists()
            or (ROOT / ".env.testing").exists()
        ):
            raise RuntimeError("Run on an isolated build without application environment files or cached config")
        report = subprocess.run(
            [
                "vendor/bin/phpunit",
                "--do-not-cache-result",
                "--colors=never",
                "--fail-on-skipped",
                "-c",
                "phpunit.postgresql.xml",
                "--filter",
                "test_large_category_reports|test_real_database_scale",
            ],
            env=env,
            cwd=ROOT,
            text=True,
            stdout=subprocess.PIPE,
        )
        if report.returncode:
            raise RuntimeError("PostgreSQL scale assertions failed\n" + report.stdout[-4000:])
        print(json.dumps(metrics(report.stdout.splitlines()), indent=2))
    finally:
        subprocess.run(["docker", "rm", "-f", cid], check=True, stdout=subprocess.DEVNULL)


if __name__ == "__main__":
    main()
