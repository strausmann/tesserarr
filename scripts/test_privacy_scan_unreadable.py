# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Every file is searched, whatever its format; a mark or a magic number switches nothing off.

The scan used to `continue` on a file that is not UTF-8 ("images and fonts"). A file with a private address, a NUL
byte and a byte 0xFF was therefore read by no check and published with the site (review of #274, N11). A first
draft then switched to UTF-16 on a byte order mark and skipped an image by its magic number: text behind the mark
and text after the header of an image stayed unread. Now the bytes are always searched twice, as UTF-8 with
replacement and without NUL bytes, and only a path plus SHA-256 releases a file.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import hashlib
import io
import os
import re
import subprocess
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent))

import privacy_scan as ps

# Put together at run time: the repository-wide scan reads this file like any other.
ADDRESS = ".".join(str(o) for o in (100, 64, 0, 1))
MAILBOX = "someone" + "@gmail.com"
LINE = f"see {ADDRESS} now\n"
PNG_HEAD = b"\x89PNG\r\n\x1a\n" + b"\x00\x00\x00\rIHDR" + b"\x00" * 17


def run_scan(directory: Path) -> tuple[int, str]:
    err = io.StringIO()
    with redirect_stdout(io.StringIO()), redirect_stderr(err):
        code = ps.main([str(directory)])
    return code, err.getvalue()


def scan_file(name: str, content: bytes) -> tuple[int, str]:
    with tempfile.TemporaryDirectory() as tmp:
        (Path(tmp) / name).write_bytes(content)
        return run_scan(Path(tmp))


class EveryFileIsSearchedTest(unittest.TestCase):
    def assert_finds(self, name: str, content: bytes) -> None:
        code, err = scan_file(name, content)
        self.assertEqual(code, 1, name)
        self.assertIn(ADDRESS, err, name)

    def test_the_case_of_the_review_address_nul_and_0xff(self) -> None:
        code, err = scan_file("x.txt", f"see {ADDRESS} and {MAILBOX}\x00\n".encode() + b"\xff")
        self.assertEqual(code, 1)
        self.assertIn(f"x.txt:1: private address {ADDRESS}", err)
        self.assertIn(MAILBOX, err)

    def test_ascii_text_behind_a_utf16_byte_order_mark_is_read(self) -> None:
        # FF FE at the start must not switch the scan to UTF-16: this text is plain ASCII.
        self.assert_finds("a.txt", b"\xff\xfe" + LINE.encode())
        self.assert_finds("b.txt", b"\xfe\xff" + LINE.encode())

    def test_utf16_in_either_byte_order_is_read_with_or_without_a_mark(self) -> None:
        self.assert_finds("le.txt", LINE.encode("utf-16"))  # byte order mark, native order
        self.assert_finds("le2.txt", LINE.encode("utf-16-le"))
        self.assert_finds("be.txt", LINE.encode("utf-16-be"))

    def test_utf32_is_read(self) -> None:
        self.assert_finds("a.txt", LINE.encode("utf-32"))
        self.assert_finds("b.txt", LINE.encode("utf-32-be"))

    def test_invalid_utf8_alone_does_not_hide_a_finding(self) -> None:
        self.assert_finds("y.txt", b"junk \xff\xfe\n" + LINE.encode())

    def test_nul_bytes_inside_the_value_do_not_hide_it(self) -> None:
        self.assert_finds("z.txt", LINE.replace("0", "0\x00").encode())

    def test_an_image_is_read_after_its_header_too(self) -> None:
        # Text in a metadata chunk and text appended to the file: nothing is skipped because of the PNG magic number.
        chunk = b"tEXt" + b"Comment\x00" + f"at {ADDRESS}".encode()
        self.assert_finds("logo.png", PNG_HEAD + b"\x00\x00\x00\x1a" + chunk + b"\x00\x00\x00\x00IEND\xaeB`\x82")
        self.assert_finds("plain.png", PNG_HEAD + b"\x00\x00\x00\x00IEND\xaeB`\x82" + LINE.encode())

    def test_a_font_and_any_suffix_are_read(self) -> None:
        self.assert_finds("face.woff2", b"wOF2" + b"\x00" * 8 + LINE.encode())
        self.assert_finds("data.bin", b"\x00\x01\x02" + LINE.encode())

    def test_the_findings_are_reported_once_not_once_per_view(self) -> None:
        _, err = scan_file("once.txt", LINE.encode() + b"\x00")
        self.assertEqual(err.count(ADDRESS), 1)

    def test_a_clean_file_with_odd_bytes_passes(self) -> None:
        code, _ = scan_file("clean.bin", b"\x00\x01\x02 media.example.org \xff\xfe\n")
        self.assertEqual(code, 0)

    @unittest.skipIf(hasattr(os, "geteuid") and os.geteuid() == 0, "root reads every file")
    def test_a_file_that_cannot_be_read_is_red_with_its_name(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            locked = Path(tmp) / "locked.txt"
            locked.write_text("fine\n")
            locked.chmod(0)
            try:
                code, err = run_scan(Path(tmp))
            finally:
                locked.chmod(0o600)
        self.assertEqual(code, 1)
        self.assertIn("locked.txt", err)
        self.assertIn("cannot be read", err)


class ExemptionTest(unittest.TestCase):
    """A chance match in a real binary is released by path AND SHA-256, never by a suffix or a format."""

    DATA = PNG_HEAD + LINE.encode()

    def exemption(self, path: str, data: bytes) -> mock._patch:  # type: ignore[type-arg]
        return mock.patch.object(ps, "EXEMPT_FILES", {(path, hashlib.sha256(data).hexdigest()): "a chance match in the pixels"})

    def test_the_file_named_by_path_and_hash_is_released(self) -> None:
        with self.exemption("logo.png", self.DATA):
            self.assertEqual(scan_file("logo.png", self.DATA)[0], 0)

    def test_the_same_bytes_under_another_path_are_not(self) -> None:
        with self.exemption("logo.png", self.DATA):
            self.assertEqual(scan_file("other.png", self.DATA)[0], 1)

    def test_the_same_path_with_other_bytes_is_not(self) -> None:
        with self.exemption("logo.png", self.DATA):
            self.assertEqual(scan_file("logo.png", self.DATA + b"changed")[0], 1)

    def test_no_file_is_released_today_and_never_by_a_suffix(self) -> None:
        self.assertEqual(ps.EXEMPT_FILES, {})
        self.assertFalse(hasattr(ps, "BINARY_FORMATS"))
        self.assertEqual(scan_file("logo.png", self.DATA)[0], 1)


class RepositoryScanTest(unittest.TestCase):
    """`--git-files`: the repository-wide job reads every versioned file, the same way (review of #274, N11)."""

    def scan_repo(self, files: dict[str, bytes], untracked: dict[str, bytes] | None = None) -> tuple[int, str]:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            subprocess.run(["git", "init", "-q"], cwd=root, check=True)
            for name, content in {**files, **(untracked or {})}.items():
                target = root / name
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(content)
            subprocess.run(["git", "add", "--", *files], cwd=root, check=True)
            err = io.StringIO()
            with redirect_stdout(io.StringIO()), redirect_stderr(err):
                code = ps.main(["--git-files", "--root", str(root)])
            return code, err.getvalue()

    def test_a_versioned_file_with_a_nul_byte_and_an_invalid_byte_is_read(self) -> None:
        # What `git grep -I` skipped: address, NUL and 0xFF in one file.
        code, err = self.scan_repo({"docs/x.txt": f"see {ADDRESS}\x00\n".encode() + b"\xff"})
        self.assertEqual(code, 1)
        self.assertIn(f"x.txt:1: private address {ADDRESS}", err)

    def test_utf16_text_in_a_versioned_file_is_read(self) -> None:
        self.assertEqual(self.scan_repo({"a.txt": LINE.encode("utf-16")})[0], 1)

    def test_a_test_file_is_scanned_like_any_other(self) -> None:
        self.assertEqual(self.scan_repo({"scripts/test_x.py": LINE.encode()})[0], 1)

    def test_only_the_listed_files_and_directories_are_left_out(self) -> None:
        listed = {"composer.lock": LINE.encode(), "THIRD_PARTY_NOTICES": LINE.encode(), "resources/licenses/base-image/a.txt": LINE.encode()}
        self.assertEqual(self.scan_repo(listed)[0], 0)
        self.assertEqual(self.scan_repo({"resources/licenses/base-image-other/a.txt": LINE.encode()})[0], 1)

    def test_a_file_that_is_not_versioned_is_not_scanned(self) -> None:
        self.assertEqual(self.scan_repo({"ok.txt": b"fine\n"}, untracked={"ignored.txt": LINE.encode()})[0], 0)

    def test_the_addresses_the_old_job_let_through_still_pass(self) -> None:
        # git@github.com and noreply@github.com; a reserved example name, also with a reserved top-level domain.
        ok = f"git@github.com noreply@github.com projects@strausmann.ch a@example.com.evil.example b@x.invalid\n".encode()
        self.assertEqual(self.scan_repo({"ok.txt": ok})[0], 0)

    def test_the_names_are_found_even_when_a_word_character_follows(self) -> None:
        # The old job had no word boundary after the domain.
        self.assertEqual(self.scan_repo({"n.txt": ("media." + "strausmann" + ".networks\n").encode()})[0], 1)

    def test_a_directory_that_is_not_a_repository_is_an_error(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            err = io.StringIO()
            with redirect_stdout(io.StringIO()), redirect_stderr(err):
                code = ps.main(["--git-files", "--root", tmp])
        self.assertEqual(code, 1)
        self.assertIn("git ls-files failed", err.getvalue())


class JobAndLeftoversTest(unittest.TestCase):
    ROOT = Path(__file__).resolve().parent.parent

    def test_the_repository_wide_job_runs_this_scan_and_nothing_else(self) -> None:
        text = (self.ROOT / ".github" / "workflows" / "ci.yml").read_text()
        step = text[text.index("      - name: Scan for private network artefacts") :].split("\n\n", 1)[0]
        self.assertIn("run: python3 scripts/privacy_scan.py --git-files", step)
        self.assertNotIn("git grep", step)

    def test_no_workflow_or_script_skips_binary_files_in_a_search(self) -> None:
        # `grep -I` and `git grep -I` treat a file with a NUL byte as binary and do not search it.
        skipping = re.compile(r"\bgit grep\b[^\n]*\s-[A-Za-z]*I|\bgrep\s+-[A-Za-z]*I\b|--binary-files=without-match")
        for path in [*sorted((self.ROOT / ".github" / "workflows").glob("*.yml")), *sorted((self.ROOT / "scripts").glob("*.sh"))]:
            self.assertIsNone(skipping.search(path.read_text()), path.name)

    def test_no_test_file_or_suffix_is_left_out_of_the_repository_scan(self) -> None:
        for entry in ps.REPO_EXCLUDES:
            self.assertNotIn("test_", entry)
            self.assertNotIn("*", entry)


if __name__ == "__main__":
    unittest.main()
