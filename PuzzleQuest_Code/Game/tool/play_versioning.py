#!/usr/bin/env python3
"""Allocate a never-reused Google Play version from the publisher floor and signed-build tags."""
import argparse
import json
import os
import re
import subprocess
from pathlib import Path

SEMVER = re.compile(r"^(\d+)\.(\d+)\.(\d+)$")
PUBSPEC_VERSION = re.compile(r"^version:\s*(\d+)\.(\d+)\.(\d+)\+(\d+)\s*$", re.MULTILINE)


def allocate(state, pubspec, tag_names, requested_name="", requested_code=""):
    match = PUBSPEC_VERSION.search(pubspec)
    if not match:
        raise ValueError("pubspec.yaml must have version: MAJOR.MINOR.PATCH+CODE")
    major, minor, patch, base_code = map(int, match.groups())
    if state["package_id"] != "com.puzzlequest50sols.com":
        raise ValueError("Unexpected Play package identity")
    floor = int(state["play_console_confirmed"]["version_code_at_least"])
    minimum = int(state["minimum_next_version_code"])
    if minimum <= floor or base_code < minimum:
        raise ValueError("Publisher floor must be lower than both the next code and pubspec baseline")
    prefix = state["reservation_tag_prefix"]
    if prefix != "play-aab-code-":
        raise ValueError("Unexpected reservation tag prefix")
    reserved = []
    for name in tag_names:
        if name.startswith(prefix):
            suffix = name[len(prefix):]
            if not suffix.isdecimal():
                raise ValueError("Malformed Play reservation tag: " + name)
            reserved.append(int(suffix))
    required = max([floor + 1, minimum, base_code] + [c + 1 for c in reserved])
    code = int(requested_code) if requested_code else required
    if code < required or code >= 2100000000:
        raise ValueError(f"Play versionCode {code} is already used/reserved or invalid; next is at least {required}")
    auto_name = f"{major}.{minor}.{patch + (code - base_code)}"
    version_name = requested_name or auto_name
    proposed = SEMVER.fullmatch(version_name)
    if not proposed:
        raise ValueError("Play versionName must use MAJOR.MINOR.PATCH")
    if tuple(map(int, proposed.groups())) < (major, minor, patch + (code - base_code)):
        raise ValueError("Play versionName cannot go backwards from the source baseline")
    return {"version_name": version_name, "version_code": code, "next_minimum_code": required}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--state", default="release/play-store-version.json")
    parser.add_argument("--pubspec", default="pubspec.yaml")
    parser.add_argument("--version-name", default="")
    parser.add_argument("--version-code", default="")
    parser.add_argument("--github-env", default="")
    args = parser.parse_args()
    state = json.loads(Path(args.state).read_text(encoding="utf-8"))
    pubspec = Path(args.pubspec).read_text(encoding="utf-8")
    tags = subprocess.check_output(
        ["git", "tag", "--list", state["reservation_tag_prefix"] + "*"], text=True
    ).splitlines()
    result = allocate(state, pubspec, tags, args.version_name, args.version_code)
    if args.github_env:
        with open(args.github_env, "a", encoding="utf-8") as env_file:
            env_file.write(f"PLAY_VERSION_NAME={result['version_name']}\n")
            env_file.write(f"PLAY_VERSION_CODE={result['version_code']}\n")
    print(json.dumps(result, sort_keys=True))


if __name__ == "__main__":
    main()
