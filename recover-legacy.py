#!/usr/bin/env python3
"""Verify an OCA Backup Bridge 0.1.0 ZIP chain and optionally unpack it offline.

    python3 recover-legacy.py path/to/latest.zip
    python3 recover-legacy.py path/to/latest.zip --output /private/recovery/run-001

Keep all files in a private local directory. --output must be a NEW directory.
Supply --checksums with independently preserved "SHA256  filename" lines to compare
all chain members against trusted fingerprints. No PHP or SQL is executed.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import sys
import zipfile


NAME = re.compile(r"oca-(?:full|incremental)-[0-9]{8}-[0-9]{6}-[A-Za-z0-9]{6}\.zip")
CRITICAL = {"database.sql", "manifest.json"}


def fail(message):
    raise ValueError(message)


def original_name(path):
    name = path.name.removeprefix("incoming-")
    if not NAME.fullmatch(name):
        fail("Unexpected 0.1.0 archive name")
    return name


def store_path(name):
    parts = name.split("/")
    if ("\\" in name or ":" in name or any(part in {"", ".", ".."} for part in parts)
            or (name != "wp-config.php" and (len(parts) < 2 or parts[0] != "wp-content"))):
        fail(f"Invalid store file path: {name!r}")
    return Path(*parts)


def inspect(path):
    logical = original_name(path)
    with zipfile.ZipFile(path) as archive:
        members = archive.infolist()
        names = {m.filename for m in members}
        if len(names) != len(members) or not CRITICAL <= names:
            fail(f"Duplicate or missing ZIP member in {logical}")
        if archive.getinfo("manifest.json").file_size > 16 * 1024**2:
            fail(f"Oversize manifest in {logical}")
        manifest = json.loads(archive.read("manifest.json"))
        for member in members:
            mode = stat.S_IFMT(member.external_attr >> 16)
            if member.is_dir() or mode not in (0, stat.S_IFREG) or member.flag_bits & 1:
                fail(f"Unsupported member type in {logical}")
            if member.filename not in CRITICAL:
                if not member.filename.startswith("files/"):
                    fail(f"Unknown member in {logical}")
                store_path(member.filename[6:])
        if (not isinstance(manifest, dict) or manifest.get("version") != 1
                or manifest.get("db_export") != "full"
                or manifest.get("type") not in {"full", "incremental"}
                or not logical.startswith("oca-" + manifest["type"] + "-")
                or not isinstance(manifest.get("site"), str) or not manifest["site"]
                or not isinstance(manifest.get("baseline"), str)
                or not isinstance(manifest.get("deleted_files"), list)
                or manifest.get("changed_files") != len(names - CRITICAL)):
            fail(f"Incompatible 0.1.0 manifest in {logical}")
        for deleted in manifest["deleted_files"]:
            if not isinstance(deleted, str):
                fail("Invalid deleted path")
            store_path(deleted)
        return manifest, sum(member.file_size for member in members)


def chain(tip, limit):
    accumulated = 0
    newest_first = []
    visited = set()
    reference = None
    current = tip
    while True:
        name = original_name(current)
        if name in visited or len(visited) >= 7:
            fail("Invalid or cyclic 0.1.0 chain")
        visited.add(name)
        manifest, size = inspect(current)
        accumulated += size
        if accumulated > limit:
            fail("Chain exceeds the uncompressed size limit; review the data and set --max-gib if needed")
        identity = (manifest["site"], manifest["baseline"])
        if reference is None:
            reference = identity
        if identity != reference:
            fail("Archive chain mixes sites or baseline IDs")
        newest_first.append((current, manifest))
        parent = manifest.get("parent")
        if manifest["type"] == "full":
            if parent is not None or name != reference[1]:
                fail("Incorrect full backup baseline")
            return list(reversed(newest_first))
        if not isinstance(parent, str) or not NAME.fullmatch(parent):
            fail("Invalid incremental parent name")
        matches = [p for p in (tip.parent / parent, tip.parent / ("incoming-" + parent)) if p.is_file()]
        if len(matches) != 1:
            fail(f"Expected exactly one local copy of {parent}")
        current = matches[0]


def checksums(path):
    if path is None:
        return None
    values = {}
    for line in path.read_text().splitlines():
        if line.strip():
            digest, name = line.split(maxsplit=1)
            key = original_name(Path(name.lstrip("*")))
            if key in values or not re.fullmatch(r"[a-fA-F0-9]{64}", digest):
                fail("Invalid or duplicate trusted checksum")
            values[key] = digest.lower()
    return values


def fingerprint(path):
    h = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def write_member(archive, name, file):
    file.parent.mkdir(parents=True, exist_ok=True)
    with archive.open(name) as src, file.open("wb") as target:
        shutil.copyfileobj(src, target, 1024 * 1024)


def reconstruct(entries, destination):
    destination.mkdir(mode=0o700, parents=False, exist_ok=False)
    try:
        for index, (path, manifest) in enumerate(entries):
            with zipfile.ZipFile(path) as archive:
                if index:
                    for name in manifest["deleted_files"]:
                        file = destination / store_path(name)
                        if file.is_file():
                            file.unlink()
                            parent = file.parent
                            while parent != destination and not any(parent.iterdir()):
                                parent.rmdir()
                                parent = parent.parent
                for member in archive.infolist():
                    if member.filename.startswith("files/"):
                        write_member(archive, member, destination / store_path(member.filename[6:]))
                if index == len(entries) - 1:
                    write_member(archive, "database.sql", destination / "database.sql")
    except BaseException:
        shutil.rmtree(destination)
        raise


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("archive", type=Path, help="Newest full or incremental 0.1.0 ZIP")
    parser.add_argument("--output", type=Path, help="New directory inside an existing private parent")
    parser.add_argument("--checksums", type=Path, help="Trusted SHA-256 text file")
    parser.add_argument("--max-gib", type=int, default=32, help="Max total uncompressed chain size (default 32 GiB)")
    args = parser.parse_args()
    if args.max_gib < 1:
        parser.error("--max-gib must be positive")
    os.umask(0o077)
    expected = checksums(args.checksums)
    entries = chain(args.archive, args.max_gib * 1024**3)
    for path, _ in entries:
        digest = fingerprint(path)
        key = original_name(path)
        if expected is not None and digest != expected.get(key):
            fail(f"Trusted checksum missing or incorrect for {key}")
        with zipfile.ZipFile(path) as archive:
            invalid = archive.testzip()
            if invalid:
                fail(f"CRC mismatch in {key}, member {invalid!r}")
        print(f"{digest}  {key}")
    if args.output is not None:
        reconstruct(entries, args.output)
        print(f"Recovered files and latest SQL dump in {args.output}")
    elif expected is None:
        print("Structure and CRC verified. Compare the printed SHA-256 values with your original records.")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, zipfile.BadZipFile, RuntimeError) as error:
        print(f"Recovery stopped: {error}", file=sys.stderr)
        sys.exit(1)
