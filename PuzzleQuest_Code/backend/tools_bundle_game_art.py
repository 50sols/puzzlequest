#!/usr/bin/env python3
"""Inventory and checksum-pin original Flutter images without committing duplicates.

Only run this during developer CI/release packaging with Git LFS materialized.
A Git LFS pointer is not an image; fail closed rather than ship broken assets.
"""
from __future__ import annotations

import hashlib
import json
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parent
GAME = (ROOT.parent / "Game" / "assets").resolve()
INDEX = ROOT / "resources/product/bundled_art_index.json"
MANIFEST = "resources/product/bundled_art_manifest.json"
PUBLIC_PREFIX = "public/bundled-art/"


def collect_bundled_art() -> tuple[dict[str, bytes], bytes]:
    source = json.loads(INDEX.read_text(encoding="utf-8"))
    if source.get("schema_version") != 1 or not isinstance(source.get("items"), list):
        raise ValueError("Invalid approved bundled-art inventory")
    payload: dict[str, bytes] = {}
    records: dict[str, dict] = {}
    names: set[str] = set()
    for row in source["items"]:
        path = row["path"]
        asset_id = row["id"]
        if not isinstance(path, str) or not re.fullmatch(r"[A-Za-z0-9_./-]{1,150}", path):
            raise ValueError("Unsafe bundled-art path")
        if path.startswith("/") or any(x in ("", ".", "..") for x in path.split("/")):
            raise ValueError("Bundled-art traversal rejected")
        if asset_id != "bundled/" + path or asset_id in names:
            raise ValueError("Conflicting bundled-art identity")
        names.add(asset_id)
        if Path(path).suffix.lower() not in (".png", ".jpg", ".jpeg", ".webp"):
            raise ValueError("Not a supported bundled image")
        candidate = GAME / path
        if candidate.is_symlink() or not candidate.is_file() or GAME not in candidate.resolve().parents:
            raise ValueError(f"Missing or unsafe Flutter asset: {path}")
        blob = candidate.read_bytes()
        if blob.startswith(b"version https://git-lfs.github.com/spec"):
            raise ValueError(f"Materialize Git LFS files first: {path}")
        extension = candidate.suffix.lower()
        is_png = extension == ".png" and blob.startswith(b"\x89PNG\r\n\x1a\n")
        is_jpeg = extension in (".jpg", ".jpeg") and blob.startswith(b"\xff\xd8\xff")
        is_webp = extension == ".webp" and blob.startswith(b"RIFF") and blob[8:12] == b"WEBP"
        if not (is_png or is_jpeg or is_webp):
            raise ValueError(f"Image signature mismatch: {path}")
        if len(blob) < 32 or len(blob) > 20*1024*1024:
            raise ValueError(f"Invalid bundled image size: {path}")
        sha256 = hashlib.sha256(blob).hexdigest()
        mime = "image/png" if is_png else "image/jpeg" if is_jpeg else "image/webp"
        records[asset_id] = {
            "path": path, "sha256": sha256, "mime": mime,
            "bytes": len(blob), "group": row.get("group", ""),
        }
        payload[PUBLIC_PREFIX + path] = blob
    manifest = (json.dumps({"schema_version": 1, "items": records},
        ensure_ascii=False, sort_keys=True, separators=(",", ":"))+"\n").encode("utf-8")
    return payload, manifest
