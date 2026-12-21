"""Validate a protected cli-sign artifact, then run the full account matrix on that exact PHAR."""

import argparse
import json
import os
import platform
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
PACKAGE = ROOT / "packages/geoflow-cli"
sys.path.insert(0, str(PACKAGE))
import release

import bootstrap as distribution


def runtime(target):
    kernel = platform.release()
    wsl = platform.system() == "Linux" and "microsoft" in kernel.lower() and bool(os.environ.get("WSL_DISTRO_NAME"))
    actual = "wsl" if wsl else platform.system().lower()
    if actual != target:
        raise ValueError(f"Requested {target}, observed {actual}")
    return {"os": actual, "kernel": kernel, "architecture": platform.machine()}


def checkout():
    def git(*args):
        return subprocess.check_output(["git", *args], cwd=ROOT, text=True).strip()

    if git("status", "--porcelain", "--untracked-files=all"):
        raise ValueError("Signed acceptance needs a clean checkout")
    return git("rev-parse", "HEAD")


def stage(args, folder, commit):
    if not distribution.COMMIT.fullmatch(args.trust_commit) or args.trust_version < 1:
        raise ValueError("Pin a trust publication commit and version")
    if not distribution.DIGEST.fullmatch(args.sha256):
        raise ValueError("Pin the approved archive digest")
    record = folder / "release.json"
    shutil.copyfile(args.signed / "release.json", record)
    distribution.verify_attestation(record, "cli-sign.yml", commit)
    metadata = json.loads(record.read_text())
    if (
        metadata["source_commit"] != commit
        or metadata["archive_sha256"] != args.sha256
        or not distribution.VERSION.fullmatch(metadata["version"])
    ):
        raise ValueError("Signed build differs from the approved revision or archive")
    release.verify_candidate_evidence(metadata)
    archive = folder / f"geoflow-cli-{metadata['version']}.tar"
    shutil.copyfile(args.signed / archive.name, archive)
    if distribution.digest(archive) != args.sha256:
        raise ValueError("Signed archive digest mismatch")
    distribution.verify_attestation(archive, "cli-sign.yml", commit)
    tag = f"cli-trust-v{args.trust_version}"
    distribution.verify_tag(tag, args.trust_commit)
    subprocess.run(
        [
            "gh",
            "release",
            "download",
            tag,
            "--repo",
            distribution.REPOSITORY,
            "--pattern",
            "trust.json",
            "--dir",
            folder,
        ],
        check=True,
    )
    trust = folder / "trust.json"
    distribution.verify_attestation(trust, "cli-trust.yml", args.trust_commit)
    if distribution.trust_document(trust)["version"] != args.trust_version:
        raise ValueError("Unexpected trust version")
    manifest = json.loads(
        subprocess.check_output(
            [sys.executable, "-B", PACKAGE / "release.py", "verify", "--archive", archive, "--trust", trust]
        )
    )
    if any(manifest[key] != metadata[key] for key in ("version", "source_commit", "release_sequence")):
        raise ValueError("Release manifest and signed metadata differ")
    payload = distribution.extract(archive, folder / "build")
    if (payload / "trust.json").read_bytes() != trust.read_bytes():
        raise ValueError("Embedded and published trust differ")
    return metadata, manifest["sha256"]


def compare_replicas(folder, replicas, phar):
    rows = [json.loads(line) for line in replicas.read_text().splitlines()]
    reference = [json.loads(line) for line in (folder / "skill-rollpg.log").read_text().splitlines()]
    if [row for row in rows if "channels" in row] != reference or any(row["cli_sha256"] != phar for row in reference):
        raise ValueError("Replica policies, scopes or signed client differ from the original matrix")
    users = {row["user"] for row in reference}
    pairs = [(row["user"], row["transport"]) for row in rows if "transport" in row]
    if (
        len(users) != 5
        or len(pairs) != 20
        or set(pairs) != {(user, client) for user in users for client in ("web", "api", "cli", "skill")}
    ):
        raise ValueError("Incomplete role or client coverage")
    mixed = [row["mixed_load"] for row in rows if "mixed_load" in row]
    if len(mixed) != 1 or set(mixed[0]) != users:
        raise ValueError("Missing mixed load coverage")
    for row in reference:
        result = mixed[0][row["user"]]
        if (
            result["seconds"] < 300
            or result["cycles"] < 2
            or set(result["p95_ms"]) != {"web", "api", "cli", "skill", "write_receipt"}
            or result["projects"] != row["channels"]["web"]["projects"]
        ):
            raise ValueError("Insufficient mixed load or inconsistent scope")
    if set(rows[-1].get("replicas", {})) != {"first", "second"}:
        raise ValueError("Missing replica evidence")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--target", choices=["wsl", "linux", "darwin"], required=True)
    parser.add_argument("--signed", type=Path, required=True, help="Directory from cli-signed-<run_id>")
    parser.add_argument("--sha256", required=True)
    parser.add_argument("--trust-version", required=True, type=int)
    parser.add_argument("--trust-commit", required=True)
    parser.add_argument("--image", required=True, help="Local FPM runtime for the replica test")
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--model", required=True, type=Path)
    args = parser.parse_args()
    host = runtime(args.target)
    output = args.output.resolve()
    if output.is_relative_to(ROOT):
        raise ValueError("Use a new evidence directory outside the checkout")
    commit = checkout()
    with tempfile.TemporaryDirectory() as folder:
        candidate = Path(folder)
        record, phar = stage(args, candidate, commit)
        output.mkdir(mode=0o700)
        env = dict(os.environ, GEOFLOW_TEST_CANDIDATE=folder, GEOFLOW_PARITY_CLIENT="skill")
        subprocess.run(
            [sys.executable, "-B", HERE / "account_acceptance.py", candidate, "--run", output / "cases"],
            env=env,
            check=True,
        )
        matrix = output / "cases/matrix.json"
        if json.loads(matrix.read_text())["cli_sha256"] != phar:
            raise ValueError("Wrong CLI in matrix")
        replicas = output / "replicas.jsonl"
        with replicas.open("x") as log:
            subprocess.run(
                [
                    sys.executable,
                    "-B",
                    HERE / "account_replicas.py",
                    "--image",
                    args.image,
                    "--model",
                    args.model,
                    "--mixed-seconds",
                    "300",
                ],
                env=env,
                stdout=log,
                check=True,
            )
        compare_replicas(output / "cases", replicas, phar)
        cluster = output / "cluster.jsonl"
        with cluster.open("x") as log:
            subprocess.run(
                [sys.executable, "-B", HERE / "account_cluster.py", "--image", args.image],
                env=env,
                stdout=log,
                check=True,
            )
        load = output / "load.jsonl"
        scale = output / "scale.json"
        for path, script, flags in [(load, "account_load.py", ["--postgres"]), (scale, "account_scale.py", [])]:
            with path.open("x") as log:
                subprocess.run([sys.executable, "-B", HERE / script, *flags], env=env, stdout=log, check=True)
        if checkout() != commit:
            raise ValueError("Checkout changed during acceptance")
        release.verify_candidate_evidence(record)
        distribution.trust_document(candidate / "trust.json")
        evidence = {
            "runtime": host,
            "source_commit": commit,
            "cli_sha256": phar,
            "archive_sha256": args.sha256,
            "candidate": record["candidate"],
            "trust_commit": args.trust_commit,
            "trust_version": args.trust_version,
            "trust_sha256": distribution.digest(candidate / "trust.json"),
            "matrix_sha256": distribution.digest(matrix),
            "replicas_sha256": distribution.digest(replicas),
            "load_sha256": distribution.digest(load),
            "cluster_sha256": distribution.digest(cluster),
            "scale_sha256": distribution.digest(scale),
        }
        (output / "signed-acceptance.json").write_text(json.dumps(evidence, indent=2, sort_keys=True) + "\n")


if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires assertions")
    main()
