"""Pack the exact test PHAR, public test key, installer and allowlisted Skill assets for offline QA."""

import argparse
import hashlib
import json
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SKILL = ROOT / ".agents/skills/geoflow"


def pack(candidate, destination):
    trust = json.loads((candidate / "trust.json").read_text())
    if list(trust["keys"]) != ["smoke-test-only"]:
        raise ValueError("Only ephemeral test keys are supported")
    pointer = candidate / "build/current.json"
    bundle = pointer.parent / json.loads(pointer.read_text())["bundle"]
    if bundle.resolve().parent != (pointer.parent / "bundles").resolve():
        raise ValueError("Unexpected bundle location")
    files = {"LICENSE": ROOT / "LICENSE", "trust.json": candidate / "trust.json", "build/current.json": pointer}
    for name in ("manifest.json", "manifest.sig", "geoflow.phar"):
        files[str((bundle / name).relative_to(candidate))] = bundle / name
    for name in ("install", "StandaloneInstaller", "StandaloneBundle", "StandaloneFiles", "StandaloneArguments"):
        files[f"installer/{name}.php"] = ROOT / f"packages/geoflow-cli/{name}.php"
    for name in json.loads((SKILL / "evals/expected_artifacts.json").read_text())["required_package_files"]:
        if not (SKILL / name).resolve().is_relative_to(SKILL) or ".." in Path(name).parts:
            raise ValueError(name)
        files["geoflow/" + name] = SKILL / name
    expires = trust["expires_at"]
    info = f"""# GEOFlow account-g-1 隔离测试包

测试公钥到期时间为 {expires}。同包信任根仅用于本地演练。禁止用于生产、全局安装、长期信任或真实客户数据。请先通过外部验收记录核对 ZIP 摘要。
在解压根目录使用 PHP 8.3+、Python 3.12+、Bash 执行以下命令。只会写入新建的临时目录。

    shasum -a 256 -c SHA256SUMS
    dest=$(mktemp -d)
    php installer/install.php --bundle="$PWD/build" --trusted-keys="$PWD/trust.json" --bin-dir="$dest/bin"
    GEOFLOW_CODEX_SKILLS_ROOT="$dest/skills" GEOFLOW_SKILL_BACKUP_ROOT="$dest/backups" bash geoflow/scripts/install_codex_skill.sh
    "$dest/bin/geoflow" account info

账号使用说明见 geoflow/references/account-task.md。CLI 必须与同契约测试实例配合。安装程序验证签名和有效期，公钥过期后应从受信源码重新构建测试发行集。"""
    hashes = []
    with zipfile.ZipFile(destination, "x", compression=zipfile.ZIP_DEFLATED) as out:
        for key, path in sorted(files.items()):
            content = path.read_bytes()
            out.writestr(key, content)
            hashes.append(f"{hashlib.sha256(content).hexdigest()}  {key}")
        out.writestr("README.md", info)
        hashes.append(f"{hashlib.sha256(info.encode()).hexdigest()}  README.md")
        out.writestr("SHA256SUMS", "\n".join(hashes) + "\n")
    print(hashlib.sha256(destination.read_bytes()).hexdigest())


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("candidate", type=Path)
    parser.add_argument("destination", type=Path)
    args = parser.parse_args()
    pack(args.candidate, args.destination)
