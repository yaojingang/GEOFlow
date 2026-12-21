"""Regression checks for signed acceptance and scale evidence. No network or private keys."""

import json
import os
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import account_scale
import account_signed as gate


class PreflightTest(unittest.TestCase):
    def setUp(self):
        work = tempfile.TemporaryDirectory()
        self.addCleanup(work.cleanup)
        self.root = Path(work.name)
        self.output = self.root / "stage"
        self.output.mkdir()
        self.commit = "b" * 40
        self.args = SimpleNamespace(signed=self.root, sha256="a" * 64, trust_version=1, trust_commit="c" * 40)
        (self.root / "release.json").write_text(
            json.dumps({"version": "1.0.0", "source_commit": self.commit, "archive_sha256": self.args.sha256})
        )

    def test_ordinary_linux_cannot_count_as_wsl(self):
        with (
            patch.object(gate.platform, "system", return_value="Linux"),
            patch.object(gate.platform, "release", return_value="6.1-linux"),
            patch.dict(os.environ, WSL_DISTRO_NAME="test"),
            self.assertRaisesRegex(ValueError, "observed linux"),
        ):
            gate.runtime("wsl")

    def test_wsl_kernel_without_distribution_is_insufficient(self):
        with (
            patch.object(gate.platform, "system", return_value="Linux"),
            patch.object(gate.platform, "release", return_value="6.1-microsoft-standard-WSL2"),
            patch.dict(os.environ, WSL_DISTRO_NAME=""),
            self.assertRaises(ValueError),
        ):
            gate.runtime("wsl")

    def test_preview_without_signed_metadata_rejected(self):
        (self.root / "release.json").unlink()
        (self.root / "build").mkdir()
        with self.assertRaises(FileNotFoundError):
            gate.stage(self.args, self.output, self.commit)

    def test_missing_attestation_stops_before_extract(self):
        with (
            patch.object(gate.distribution, "verify_attestation", side_effect=ValueError("unverified")),
            patch.object(gate.distribution, "extract") as extract,
            self.assertRaisesRegex(ValueError, "unverified"),
        ):
            gate.stage(self.args, self.output, self.commit)
            extract.assert_not_called()

    def test_other_checkout_is_rejected(self):
        with (
            patch.object(gate.distribution, "verify_attestation"),
            self.assertRaisesRegex(ValueError, "approved revision"),
        ):
            gate.stage(self.args, self.output, "d" * 40)

    def test_expired_artifact_cannot_be_reused(self):
        with (
            patch.object(gate.distribution, "verify_attestation"),
            patch.object(gate.release, "verify_candidate_evidence", side_effect=ValueError("expired")),
            self.assertRaisesRegex(ValueError, "expired"),
        ):
            gate.stage(self.args, self.output, self.commit)

    def test_archive_changed_after_approval(self):
        (self.root / "geoflow-cli-1.0.0.tar").write_bytes(b"unexpected")
        with (
            patch.object(gate.distribution, "verify_attestation"),
            patch.object(gate.release, "verify_candidate_evidence"),
            self.assertRaisesRegex(ValueError, "digest mismatch"),
        ):
            gate.stage(self.args, self.output, self.commit)

    def test_missing_client_and_scope_drift_block_signed_acceptance(self):
        roles = [{"user": name, "cli_sha256": "a", "channels": {"web": {"projects": [1]}}} for name in "ABCDE"]
        requests = [
            {"user": name, "transport": transport} for name in "ABCDE" for transport in ("web", "api", "cli", "skill")
        ]

        def write(path, rows):
            path.write_text("".join(json.dumps(row) + "\n" for row in rows))

        write(self.root / "skill-rollpg.log", roles)
        log = self.root / "replicas.jsonl"
        mixed = {
            name: {
                "seconds": 300,
                "cycles": 5,
                "projects": [1],
                "p95_ms": dict.fromkeys(["web", "api", "cli", "skill", "write_receipt"], 10),
            }
            for name in "ABCDE"
        }
        rows = roles + [{"mixed_load": mixed}] + requests + [{"replicas": {"first": 25, "second": 24}}]
        write(log, rows)
        gate.compare_replicas(self.root, log, "a")
        mixed["A"]["seconds"] = 299
        write(log, rows)
        with self.assertRaisesRegex(ValueError, "Insufficient"):
            gate.compare_replicas(self.root, log, "a")
        mixed["A"]["seconds"] = 300
        write(log, rows[:-2] + rows[-1:])
        with self.assertRaisesRegex(ValueError, "Incomplete"):
            gate.compare_replicas(self.root, log, "a")
        roles[0]["channels"]["web"]["projects"].append(2)
        write(log, rows)
        with self.assertRaisesRegex(ValueError, "scopes"):
            gate.compare_replicas(self.root, log, "a")

    def test_scale_skips_are_not_success(self):
        with self.assertRaisesRegex(ValueError, "Incomplete"):
            account_scale.metrics(["OK (2 tests)"])


if __name__ == "__main__":
    unittest.main()
