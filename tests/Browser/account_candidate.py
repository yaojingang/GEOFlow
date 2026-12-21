"""Build one disposable signed CLI candidate. The test private key is never distributed."""

import json
import os
import subprocess
import sys
from pathlib import Path
from tempfile import TemporaryDirectory


def build(folder, key_id="smoke-test-only"):
    folder = Path(folder).resolve()
    folder.mkdir(mode=0o700)
    with TemporaryDirectory() as sec:
        key = Path(sec) / "key"
        subprocess.run(
            [
                "php",
                "-r",
                r"""
            umask(0077);
            $pair=sodium_crypto_sign_keypair();
            file_put_contents($argv[1],base64_encode(sodium_crypto_sign_secretkey($pair)));
            file_put_contents($argv[2],json_encode(['schema_version'=>1,'version'=>1,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+86400),
                'keys'=>[$argv[3]=>['public_key'=>base64_encode(sodium_crypto_sign_publickey($pair)),'status'=>'active']]]));
        """,
                key,
                folder / "trust.json",
                key_id,
            ],
            check=True,
        )
        if os.environ.get("PREVIEW_RUN"):
            from account_signed import distribution, release

            run = int(os.environ["PREVIEW_RUN"])
            digest = os.environ["PREVIEW_DIGEST"]
            commit = os.environ["PREVIEW_SOURCE"]
            evidence = release.candidate_lifetime(run, digest, commit)
            subprocess.run(
                [
                    "gh",
                    "run",
                    "download",
                    str(run),
                    "--repo",
                    distribution.REPOSITORY,
                    "--name",
                    f"cli-candidate-{run}",
                    "--dir",
                    sec + "/input",
                ],
                check=True,
            )
            archive = Path(sec) / "input/candidate.tar"
            distribution.verify_attestation(archive, "cli-candidate.yml", commit)
            signed = Path(sec) / "preview.tar"
            release.sign(
                archive, digest, key, key_id, folder / "trust.json", signed, evidence
            )
            distribution.extract(signed, folder / "build")
            print(
                "Temporary test key only. PHAR",
                distribution.digest(folder / "build/geoflow.phar"),
            )
            return folder / "build/geoflow.phar"
        result = json.loads(
            subprocess.check_output(
                [
                    "php",
                    "-d",
                    "phar.readonly=0",
                    "scripts/build-geoflow-cli.php",
                    f"--output={folder}/build",
                    f"--signing-key-file={key}",
                    f"--key-id={key_id}",
                ]
            )
        )
        assert result["signed"]
        return Path(result["archive"])


if __name__ == "__main__":
    print(build(*sys.argv[1:]))
