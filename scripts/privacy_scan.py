#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Real-data scan of the published documentation website.

The website is public (GitHub Pages), so the `website` workflow runs this over
its sources: private IPv4 ranges (RFC 1918 and the 100.64.0.0/10 range of
carrier-grade NAT and Tailscale), host names and domains of a real
installation, and e-mail addresses other than the project addresses and the
reserved example domains. An address may end a sentence: a full stop after it
is no version number. The repository-wide `Privacy / secret scan` job in
.github/workflows/ci.yml runs this same scan with ``--git-files`` (every
versioned file, less REPO_EXCLUDES), so there is one list of patterns.
Examples use the documentation ranges 192.0.2.0/24, 198.51.100.0/24 and
203.0.113.0/24 and the domain example.org (CONTRIBUTING.md, "No environment
details, ever").

With ``--suffix`` only files with that ending are read. The built site
(website/dist) is scanned as ``--suffix .html --suffix .xml``: its JavaScript
bundles (_astro/, pagefind/) are third-party code whose credits name their
translators' e-mail addresses, while every page and the sitemap are ours.

Every file is read as bytes, whatever its format, twice: as UTF-8 with replacement and without NUL bytes (which
makes UTF-16 and UTF-32 text readable). Limit: compressed content (zip, gzip, a compressed PNG text chunk) cannot be
seen. A file with a chance match is released by path and SHA-256 in EXEMPT_FILES, never by a suffix.

Standard library only. Prints each finding with file and line, exits 1 when
there is one.
"""

from __future__ import annotations

import argparse
import hashlib
import os
import re
import subprocess
import sys
from pathlib import Path

ADDRESSES = [
    re.compile(r"(?<![0-9.])10\.[0-9]+\.[0-9]+\.[0-9]+(?![0-9]|\.[0-9])"),
    re.compile(r"(?<![0-9.])172\.(?:1[6-9]|2[0-9]|3[01])\.[0-9]+\.[0-9]+(?![0-9]|\.[0-9])"),
    re.compile(r"(?<![0-9.])192\.168\.[0-9]+\.[0-9]+(?![0-9]|\.[0-9])"),
    re.compile(r"(?<![0-9.])100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.[0-9]+\.[0-9]+(?![0-9]|\.[0-9])"),
]
NAMES = [re.compile(p) for p in (r"hhdocker", r"hhplex", r"strausmann\.(?:cloud|de|net)")]
EMAIL = re.compile(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}")
ALLOWED_EMAIL = re.compile(
    r"^(?:(?:projects|security)@strausmann\.ch|(?:git|noreply)@github\.com|.+@(?:[A-Za-z0-9-]+\.)*(?:example\.(?:com|org|net)|example|invalid|test))$",
    re.IGNORECASE,
)
SKIP_DIRS = {"node_modules", ".astro", "dist", ".git"}
# Every file is read, whatever its format: no suffix, mark or magic number decides what it is. A file with a chance
# match in its bytes (a real image or font) may be released by its path AND its SHA-256, with the reason; a suffix
# never releases anything. Empty today: no file of the scanned trees needs it.
EXEMPT_FILES: dict[tuple[str, str], str] = {}
# With --git-files every versioned file is read except these (a file or a directory, by path): the files that list the
# patterns, the lockfiles and THIRD_PARTY_NOTICES with its base image texts, which carry the e-mail addresses of
# package authors. Never a suffix, never a test file: the tests build their examples at run time.
REPO_EXCLUDES = (
    ".github/workflows/ci.yml",
    "scripts/privacy_scan.py",
    "composer.lock",
    "package-lock.json",
    "THIRD_PARTY_NOTICES",
    "resources/licenses/base-image",
)


def findings_in(text: str, name: str) -> list[str]:
    found: list[str] = []
    for number, line in enumerate(text.split("\n"), start=1):
        for pattern in ADDRESSES:
            found += [f"{name}:{number}: private address {m.group(0)}" for m in pattern.finditer(line)]
        for pattern in NAMES:
            found += [f"{name}:{number}: host or domain of an installation {m.group(0)}" for m in pattern.finditer(line)]
        found += [
            f"{name}:{number}: e-mail address {m.group(0)}"
            for m in EMAIL.finditer(line)
            if not ALLOWED_EMAIL.match(m.group(0))
        ]
    return found


def files_under(path: Path, suffixes: tuple[str, ...] = ()) -> list[Path]:
    if path.is_file():
        return [path]
    return sorted(
        p
        for p in path.rglob("*")
        if p.is_file()
        and not SKIP_DIRS.intersection(p.relative_to(path).parts)
        and (not suffixes or p.name.endswith(suffixes))
    )


def tracked_files(root: Path) -> list[Path]:
    """Every versioned file of the repository at `root`, less REPO_EXCLUDES (git ls-files, so a file of git's own)."""
    out = subprocess.run(["git", "ls-files", "-z"], cwd=root, check=True, capture_output=True).stdout
    names = [n.decode("utf-8", errors="surrogateescape") for n in out.split(b"\0") if n]
    skipped = tuple(e.rstrip("/") + "/" for e in REPO_EXCLUDES)
    return [
        root / n
        for n in names
        if n not in REPO_EXCLUDES and not n.startswith(skipped) and not (root / n).is_dir()
    ]


def is_exempt(file: Path, data: bytes) -> bool:
    """Only a file named in EXEMPT_FILES, by path and by the SHA-256 of these very bytes."""
    digest = hashlib.sha256(data).hexdigest()
    posix = file.as_posix()
    return any(digest == sha and (posix == path or posix.endswith("/" + path)) for path, sha in EXEMPT_FILES)


def views_of(data: bytes) -> list[str]:
    """The texts that are searched in the bytes of one file, always all of them: no mark or format switches one off.

    The raw bytes as UTF-8 with replacement (an invalid byte hides nothing), and the same bytes without NUL bytes,
    which turns UTF-16 and UTF-32 text with ASCII characters into plain text, in either byte order. Compressed
    content (zip, gzip, a compressed PNG text chunk) is not visible to either view.
    """
    text = data.decode("utf-8", errors="replace")
    return [text, text.replace("\x00", "")] if "\x00" in text else [text]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("paths", nargs="*", type=Path, help="files or directories to scan")
    parser.add_argument("--git-files", action="store_true", help="scan every versioned file of the repository (repository-wide job)")
    parser.add_argument("--root", type=Path, default=Path("."), help="the repository for --git-files (default: the current directory)")
    parser.add_argument("--suffix", action="append", default=[], help="only files with this ending (repeatable)")
    args = parser.parse_args(argv)

    if not args.paths and not args.git_files:
        parser.error("give paths or --git-files")
    found: list[str] = []
    batches: list[list[Path]] = []
    for path in args.paths:
        if not path.exists():
            print(f"::error::{path} does not exist", file=sys.stderr)
            return 1
        batches.append(files_under(path, tuple(args.suffix)))
    if args.git_files:
        try:
            batches.append(tracked_files(args.root))
        except (OSError, subprocess.CalledProcessError) as error:
            print(f"::error::git ls-files failed: {error}", file=sys.stderr)
            return 1
    for files in batches:
        for file in files:
            try:
                data = os.readlink(file).encode() if file.is_symlink() else file.read_bytes()
            except OSError as error:
                found.append(f"{file}: cannot be read ({error.strerror or error}), so it is not scanned")
                continue
            if is_exempt(file, data):
                continue
            seen: set[str] = set()
            for text in views_of(data):
                for finding in findings_in(text, str(file)):
                    if finding not in seen:
                        seen.add(finding)
                        found.append(finding)
    for finding in found:
        print(f"::error::{finding}", file=sys.stderr)
    if found:
        print("Real data of an installation never belongs in the repository or on the website (CONTRIBUTING.md).", file=sys.stderr)
        return 1
    print("privacy scan: no private addresses, host names or e-mail addresses")
    return 0


if __name__ == "__main__":
    sys.exit(main())
