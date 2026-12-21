"""Use two trusted local source snapshots and two signed test bundles, without changing global installations."""

import argparse
import hashlib
import json
import os
import shutil
import sys
import tempfile
from pathlib import Path

import account_task_pilot as pilot


def verify_pair(base, data, password, run, rows, reset, binary, helper, empty, db, work):
    user = "pilot_owner"
    expected = json.loads((pilot.ROOT / ".agents/skills/geoflow/manifest.json").read_text())["account_contract"]
    prefix = empty.parent / "switch"
    trust = prefix / "trust.json"
    prefix.mkdir()
    docs = [json.loads((p / "trust.json").read_text()) for p in candidates]
    assert not docs[0]["keys"].keys() & docs[1]["keys"].keys()
    trust.write_text(json.dumps({**docs[0], "keys": {**docs[0]["keys"], **docs[1]["keys"]}}))
    installer = roots[1] / "packages/geoflow-cli/install.php"
    exe = prefix / "geoflow"

    def install(bundle, *flags, fail=False):
        output = run(
            "php",
            installer,
            f"--bundle={bundle}/build",
            f"--trusted-keys={trust}",
            f"--bin-dir={prefix}",
            *flags,
            isolated=True,
            reject=fail,
        )
        if not fail:
            assert json.loads(output)["signature_verified"]

    def info():
        return json.loads(run(exe, "account", "info", isolated=True))["account_contract"]

    helpers = []
    for i, root in enumerate(roots):
        # Preserve the selected package tree independently of the next installation.
        run("bash", root / ".agents/skills/geoflow/scripts/install_codex_skill.sh")
        dest = prefix / f"package-{i}"
        shutil.copytree(helper.parents[1], dest)
        helpers.append(dest / "scripts/account_task.py")
    for i, bundle in enumerate(candidates):
        install(bundle, *(["--update"] if i else []))
        version = info()
        assert version == json.loads((helpers[i].parents[1] / "manifest.json").read_text())["account_contract"]
        profile = f"pair-{i}"
        match = version == expected
        run(
            exe,
            "login",
            "--base-url",
            base,
            "--username",
            user,
            "--password-stdin",
            "--permission-set",
            "account",
            "--profile",
            profile,
            "--no-interaction",
            isolated=True,
            stdin=password + "\n",
            reject=not match,
        )
        for j, adapter in enumerate(helpers):
            good = match and i == j
            payload = json.loads(
                run(
                    sys.executable,
                    adapter,
                    "identity",
                    "--cli",
                    exe,
                    "--profile",
                    profile,
                    isolated=True,
                    reject=not good,
                )
            )
            if good:
                assert payload["admin"]["id"] == data["actors"][user]["actor"]
            elif i != j:
                assert payload["reason"] == "incompatible_cli"
            else:
                assert payload["state"] == "unverified"
            print(
                json.dumps(
                    {
                        "core": expected,
                        "cli": version,
                        "skill": json.loads((adapter.parents[1] / "manifest.json").read_text())["account_contract"],
                        "access": "allowed" if good else "blocked",
                    }
                ),
                flush=True,
            )
        if match:
            out = json.loads(run(exe, "account", "logout", "--profile", profile, "--no-interaction", isolated=True))
            assert out["revoked"] and out["local_credentials_cleared"]
    digest = hashlib.sha256(exe.read_bytes()).digest()
    install(candidates[0], "--update", fail=True)
    altered = empty.parent / "altered"
    shutil.copytree(candidates[1], altered)
    archive = next((altered / "build/bundles").glob("*/geoflow.phar"))
    with archive.open("ab") as stream:
        stream.write(b"tampered")
    install(altered, "--update", fail=True)
    assert hashlib.sha256(exe.read_bytes()).digest() == digest
    install(candidates[0], "--rollback")
    assert info() != json.loads((helpers[1].parents[1] / "manifest.json").read_text())["account_contract"]
    run("bash", roots[0] / ".agents/skills/geoflow/scripts/install_codex_skill.sh")
    assert helper.read_bytes() == helpers[0].read_bytes()
    install(candidates[1], "--update")
    run("bash", roots[1] / ".agents/skills/geoflow/scripts/install_codex_skill.sh")
    assert helper.read_bytes() == helpers[1].read_bytes() and hashlib.sha256(exe.read_bytes()).digest() == digest
    print(
        json.dumps(
            {"core": expected, "upgrade": True, "rollback": True, "reinstall": True, "tampered_package_rejected": True}
        ),
        flush=True,
    )


if __name__ == "__main__":
    if not __debug__:
        raise RuntimeError("Requires assertions")
    parser = argparse.ArgumentParser()
    parser.add_argument("previous_core", type=Path)
    parser.add_argument("previous_bundle", type=Path)
    parser.add_argument("current_bundle", type=Path)
    args = parser.parse_args()
    roots = [args.previous_core.resolve(), pilot.ROOT]
    candidates = [args.previous_bundle.resolve(), args.current_bundle.resolve()]
    for root, bundle in zip(roots, candidates):
        pilot.ROOT = root
        pilot.FIXTURE = root / "tests/Browser/account_task_pilot.php"
        os.environ["GEOFLOW_TEST_CANDIDATE"] = str(bundle)
        with tempfile.TemporaryDirectory(prefix="geoflow-workflow-browser-") as tmp:
            pilot.verify(Path(tmp).resolve(), verify_pair)
