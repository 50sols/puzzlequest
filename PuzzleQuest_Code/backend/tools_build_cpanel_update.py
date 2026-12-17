#!/usr/bin/env python3
"""Build the signed Admin ZIP Update accepted by app/Services/Updates.php.

Never ship a private signing key or a live server file. This is intentionally
limited to an explicit reviewed file allowlist and a single supported upgrade.
"""
from __future__ import annotations

import argparse
import base64
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import stat
import zipfile

from nacl.signing import SigningKey, VerifyKey
from tools_bundle_game_art import collect_bundled_art, MANIFEST

ROOT = Path(__file__).resolve().parent
SPEC = ROOT / "release" / "update-files.json"
BRIDGE_SPEC = ROOT / "release" / "update-bridge.json"
VENDOR_STORAGE_ALLOWLIST = ["vendor/symfony/http-foundation/Session/Storage/Handler/MarshallingSessionHandler.php","vendor/symfony/http-foundation/Session/Storage/Handler/MemcachedSessionHandler.php","vendor/symfony/http-foundation/Session/Storage/Handler/MongoDbSessionHandler.php","vendor/symfony/http-foundation/Session/Storage/Handler/PdoSessionHandler.php","vendor/symfony/http-foundation/Session/Storage/Handler/RedisSessionHandler.php"]
ALLOWED = re.compile(
    r"^(?:app/|bootstrap/(?!cache/)|config/|database/migrations/|"
    r"resources/|routes/|vendor/|public/(?!install/)|artisan$|composer\.(?:json|lock)$)"
)
VERSION = re.compile(r"^[0-9]+\.[0-9]+\.[0-9]+$")
SHA = re.compile(r"^[0-9a-f]{40}$")
PROTECTED = re.compile(r"(^|/)(?:\.env(?:\..*)?|storage|install\.key)(?:/|$)", re.I)


def safe_file(relative: str) -> Path:
    if not relative or "\\" in relative or not re.fullmatch(r"[A-Za-z0-9_./@+-]+", relative):
        raise ValueError(f"Unsafe payload name: {relative!r}")
    posix = PurePosixPath(relative)
    if (posix.is_absolute() or any(part in ("", ".", "..") for part in relative.split("/"))
            or not ALLOWED.match(relative) or (PROTECTED.search(relative) and relative not in VENDOR_STORAGE_ALLOWLIST)):
        raise ValueError(f"Protected update target: {relative!r}")
    root = ROOT.resolve()
    file = ROOT / relative
    if any(part.is_symlink() for part in [file, *file.parents] if part != root and root in part.parents):
        raise ValueError(f"Symlink in source path: {relative}")
    resolved = file.resolve(strict=True)
    if root not in resolved.parents or not resolved.is_file():
        raise ValueError(f"Invalid update source file: {relative}")
    return resolved


def decode_b64(name: str) -> bytes:
    text = os.environ.get(name, "").strip()
    if not text:
        raise ValueError(f"{name} is required; refusing to publish an unsigned ZIP")
    try:
        return base64.b64decode(text, validate=True)
    except (ValueError, base64.binascii.Error) as exc:
        raise ValueError(f"{name} is not valid base64") from exc


def build(output: Path, from_version: str | None = None, bridge: bool = False) -> Path:
    spec = json.loads((BRIDGE_SPEC if bridge else SPEC).read_text(encoding="utf-8"))
    old = from_version or spec["from_version"]
    new = spec["version"]
    supported = spec.get("supported_from_versions", [spec["from_version"]])
    if old not in supported:
        raise ValueError("Unsupported source version for this signed release: " + old)
    if not VERSION.fullmatch(old) or not VERSION.fullmatch(new):
        raise ValueError("Invalid semantic version")
    if tuple(map(int, new.split("."))) <= tuple(map(int, old.split("."))):
        raise ValueError("Target version must be greater than installed version")
    if spec["deployment_layout"] != "cpanel_fixed_subdomain_v1":
        raise ValueError("Unsupported deployment layout")
    files = spec["files"]
    if not isinstance(files, list) or not files or len(set(files)) != len(files):
        raise ValueError("File allowlist is empty or has duplicate members")
    if "config/puzzlequest.php" not in files:
        raise ValueError("Include version-bearing config/puzzlequest.php")
    version_config = (ROOT / "config" / "puzzlequest.php").read_text(encoding="utf-8")
    if bridge:
        target = json.loads(SPEC.read_text(encoding='utf-8'))['version']
        if (old, new, target) != ('1.0.38', '1.0.39', '1.0.40') or set(files) != {'app/Services/Updates.php','config/puzzlequest.php'}:
            raise ValueError('Unexpected bridge contract')
        version_config = version_config.replace("'version' => '"+target+"'", "'version' => '"+new+"'", 1)
    if not re.search(r"'version'\s*=>\s*'" + re.escape(new) + r"'", version_config):
        raise ValueError("Source config version differs from signed target version")

    key = decode_b64("PUZZLEQUEST_UPDATE_SIGNING_KEY_B64")
    public = decode_b64("PUZZLEQUEST_UPDATE_PUBLIC_KEY_B64")
    if len(key) not in (32, 64) or len(public) != 32:
        raise ValueError("Ed25519 private key must be 32-byte seed or 64-byte libsodium secret; public key must be 32 bytes")
    signer = SigningKey(key[:32])
    if bytes(signer.verify_key) != public:
        raise ValueError("Release private/public key mismatch: not trusted by target admin")
    git_sha = os.environ.get("GITHUB_SHA", "")
    if not SHA.fullmatch(git_sha):
        raise ValueError("Build requires an exact Git SHA from GitHub Actions")

    names = {}
    checksums = {}
    for name in sorted(files):
        content = safe_file(name).read_bytes()
        if bridge and name == 'config/puzzlequest.php':
            content = version_config.encode('utf-8')
        if len(content) > 20 * 1024 * 1024:
            raise ValueError(f"Update file too large: {name}")
        names["payload/" + name] = content
        checksums[name] = hashlib.sha256(content).hexdigest()

    # Ship all changed Guzzle, PSR-7 and Laravel package files plus Composer autoload
    # metadata, not unrelated libraries. The installed 1.0.30 update verifier
    # rejects any path component named "Storage": a full Symfony vendor copy
    # would be incompatible. Laravel's v13.46.0 tree has no such directory.
    # Production never runs Composer; the signed 1.0.31 ZIP is self-contained.
    if spec.get("include_production_vendor", False):
        vendor_dir = ROOT / "vendor"
        if not (vendor_dir / "composer" / "installed.php").is_file():
            raise ValueError("Production vendor not installed; run Composer during CI build")
        updated_packages = (
            "vendor/guzzlehttp/guzzle/",
            "vendor/guzzlehttp/psr7/",
            "vendor/laravel/framework/",
            "vendor/composer/",
        )
        selected = []
        for artifact in sorted(vendor_dir.rglob("*")):
            if not artifact.is_file():
                continue
            relative = artifact.relative_to(ROOT).as_posix()
            if relative != "vendor/autoload.php" and not relative.startswith(updated_packages):
                continue
            if any(part.startswith(".") for part in PurePosixPath(relative).parts):
                continue
            if artifact.is_symlink():
                raise ValueError(f"Updated vendor path is a symlink: {artifact}")
            body = safe_file(relative).read_bytes()
            if len(body) > 20 * 1024 * 1024:
                raise ValueError(f"Vendor file too large: {relative}")
            names["payload/" + relative] = body
            checksums[relative] = hashlib.sha256(body).hexdigest()
            selected.append(relative)
        for required in (
            "vendor/autoload.php",
            "vendor/guzzlehttp/guzzle/composer.json",
            "vendor/guzzlehttp/psr7/composer.json",
            "vendor/laravel/framework/composer.json",
            "vendor/composer/installed.php",
            "vendor/composer/installed.json",
        ):
            if required not in selected:
                raise ValueError(f"Updated dependency missing in signed ZIP: {required}")
        installed = json.loads((vendor_dir / "composer" / "installed.json").read_text(encoding="utf-8"))
        installed_list = installed["packages"] if isinstance(installed, dict) else installed
        versions = {package["name"]: package["version"] for package in installed_list}
        for package, accepted in (
            ("guzzlehttp/guzzle", {"8.6.5", "v8.6.5"}),
            ("guzzlehttp/psr7", {"3.6.1", "v3.6.1"}),
            ("laravel/framework", {"13.46.0", "v13.46.0"}),
        ):
            if versions.get(package) not in accepted:
                raise ValueError(f"Production vendor version mismatch: {package}")

    # Source images are tracked via Git LFS only under Game/assets. Build
    # signed public payloads from the same checked-out commit, without copying
    # 349 binary duplicates into the repository.
    include_bundled_art = spec.get("include_bundled_art", True)
    art_files = {}
    if include_bundled_art:
        art_files, art_manifest = collect_bundled_art()
        art_files["payload/" + MANIFEST] = art_manifest
        for destination, content in sorted(art_files.items()):
            if destination.startswith("payload/"):
                bundle_name = destination
                logical_name = destination[len("payload/"):]
            else:
                bundle_name = "payload/" + destination
                logical_name = destination
            if logical_name in checksums:
                raise ValueError(f"Conflicting release payload: {logical_name}")
            names[bundle_name] = content
            checksums[logical_name] = hashlib.sha256(content).hexdigest()

    notes_path = ROOT / "release" / ("RELEASE_NOTES_" + new
        + ("_FROM_" + old if old != spec["from_version"] else "") + ".md")
    notes = notes_path.read_text(encoding="utf-8")
    manifest = {
        "product": "PuzzleQuest",
        "schema_version": 1,
        "deployment_layout": spec["deployment_layout"],
        "version": new,
        "from_version": old,
        "min_supported_version": old,
        "php_min": spec["php_min"],
        "git_sha": git_sha,
        "dependencies": {"composer": "bundled_exact_vendor_delta" if spec.get('vendor_delta',False) else ("bundled_affected_vendor" if spec.get("include_production_vendor", False) else "unchanged"), "frontend_assets": "updated" if include_bundled_art else "unchanged",
                         "flutter_bundled_art": max(0, len(art_files)-1)},
        "migrations": spec.get("migrations", []),
        "release_notes": notes,
        "files": checksums,
        "built_at_utc": datetime.now(timezone.utc).isoformat(),
    }
    signed_bytes = (json.dumps(manifest, ensure_ascii=False,
                               sort_keys=True, separators=(",", ":")) + "\n").encode("utf-8")
    signature = signer.sign(signed_bytes).signature
    VerifyKey(public).verify(signed_bytes, signature)
    names["release.json"] = signed_bytes
    names["release.sig"] = base64.b64encode(signature) + b"\n"

    output.mkdir(parents=True, exist_ok=True)
    package_name = ("PuzzleQuest-Update-v" + new
        + ("-from-v" + old if old != spec["from_version"] else "") + ".zip")
    target = output / package_name
    with zipfile.ZipFile(target, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=7) as archive:
        for name, body in sorted(names.items()):
            item = zipfile.ZipInfo(name)
            item.create_system = 3
            item.external_attr = (stat.S_IFREG | 0o644) << 16
            item.compress_type = zipfile.ZIP_DEFLATED
            archive.writestr(item, body, compress_type=zipfile.ZIP_DEFLATED, compresslevel=7)
    with zipfile.ZipFile(target, "r") as archive:
        assert archive.testzip() is None, "Bad ZIP member CRC"
        assert set(archive.namelist()) == set(names), "Unknown or missing release file"
        assert archive.read("release.json") == signed_bytes
        VerifyKey(public).verify(archive.read("release.json"),
                                 base64.b64decode(archive.read("release.sig").strip(), validate=True))
        for file, digest in checksums.items():
            assert hashlib.sha256(archive.read("payload/" + file)).hexdigest() == digest

    notes_out = output / "RELEASE_NOTES.md"
    notes_out.write_text(notes, encoding="utf-8")
    build_info = output / "BUILD_INFO.json"
    build_info.write_text(json.dumps({
        "product": "PuzzleQuest",
        "from_version": old,
        "version": new,
        "git_sha": git_sha,
        "artifact": target.name,
        "update_zip_sha256": hashlib.sha256(target.read_bytes()).hexdigest(),
        "payload_sha256": checksums,
        "signature_algorithm": "Ed25519",
        "public_key_b64": base64.b64encode(public).decode(),
        "verification": "ZIP CRC, manifest signature and all payload SHA-256 validated",
        "production_verified": False,
        "staging_upgrade_verified": False,
    }, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    sums = output / "SHA256SUMS.txt"
    sums.write_text("".join(
        hashlib.sha256(item.read_bytes()).hexdigest() + "  " + item.name + "\n"
        for item in (target, notes_out, build_info)
    ), encoding="utf-8")
    print("Signed, byte-verified update:", target)
    print("Upgrade:", old, "->", new, "SHA:", git_sha)
    print("This package is not production-certified without a staging upgrade test.")
    return target


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--out", type=Path, default=ROOT / "dist")
    parser.add_argument("--from-version", default=None,
                        help="Explicit previously shipped version, restricted by release/update-files.json")
    parser.add_argument('--bridge', action='store_true', help='Build the required signed updater-only bridge, separate output directory')
    args = parser.parse_args()
    build(args.out.resolve(), args.from_version, args.bridge)
