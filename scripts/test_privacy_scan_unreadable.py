# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""A file the privacy scan cannot read as UTF-8 text is still scanned, never skipped.

The scan used to `continue` on a file that is not UTF-8 ("images and fonts"). A file with a private address, a
NUL byte and a byte 0xFF was therefore read by no check and published with the site (review of #274, N11). Now
every file is read as bytes; only a real image or font, named by suffix AND by its first bytes, is left out.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import io
import os
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import privacy_scan as ps

# Put together at run time: the repository-wide scan reads this file like any other.
ADDRESS = ".".join(str(o) for o in (100, 64, 0, 1))
MAILBOX = "someone" + "@gmail.com"


def run_scan(directory: Path) -> tuple[int, str]:
    err = io.StringIO()
    with redirect_stdout(io.StringIO()), redirect_stderr(err):
        code = ps.main([str(directory)])
    return code, err.getvalue()


class UnreadableFileTest(unittest.TestCase):
    def scan_file(self, name: str, content: bytes) -> tuple[int, str]:
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / name).write_bytes(content)
            return run_scan(Path(tmp))

    def test_a_file_with_a_nul_byte_and_an_invalid_utf8_byte_is_still_scanned(self) -> None:
        # The case of the review: address, NUL and 0xFF in one file.
        code, err = self.scan_file("x.txt", f"see {ADDRESS} and {MAILBOX}\x00\n".encode() + b"\xff")
        self.assertEqual(code, 1)
        self.assertIn(f"x.txt:1: private address {ADDRESS}", err)
        self.assertIn(MAILBOX, err)

    def test_invalid_utf8_alone_does_not_hide_a_finding(self) -> None:
        code, err = self.scan_file("y.txt", b"junk \xff\xfe\n" + f"at {ADDRESS}\n".encode())
        self.assertEqual(code, 1)
        self.assertIn(ADDRESS, err)

    def test_nul_bytes_inside_the_value_do_not_hide_it(self) -> None:
        text = f"at {ADDRESS}".replace("0", "0\x00")
        code, err = self.scan_file("z.txt", text.encode())
        self.assertEqual(code, 1)
        self.assertIn(ADDRESS, err)

    def test_a_utf16_file_is_read_as_utf16(self) -> None:
        code, err = self.scan_file("w.txt", f"at {ADDRESS}\n".encode("utf-16"))
        self.assertEqual(code, 1)
        self.assertIn(ADDRESS, err)

    def test_a_clean_file_with_odd_bytes_passes(self) -> None:
        code, _ = self.scan_file("clean.bin", b"\x00\x01\x02 media.example.org \xff\xfe\n")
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


class NamedBinaryFormatTest(unittest.TestCase):
    PNG = b"\x89PNG\r\n\x1a\n"

    def scan_file(self, name: str, content: bytes) -> int:
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / name).write_bytes(content)
            return run_scan(Path(tmp))[0]

    def test_a_real_image_and_a_real_font_are_left_out(self) -> None:
        # Their bytes are not text; a stray byte sequence in them is no finding.
        self.assertEqual(self.scan_file("logo.png", self.PNG + f"{ADDRESS}".encode() + b"\x00\xff"), 0)
        self.assertEqual(self.scan_file("face.woff2", b"wOF2" + f"{ADDRESS}".encode() + b"\x00\xff"), 0)

    def test_a_text_file_named_like_an_image_is_scanned(self) -> None:
        # The suffix alone is no reason to skip: the first bytes must be the format's.
        self.assertEqual(self.scan_file("logo.png", f"see {ADDRESS}\n".encode()), 1)

    def test_a_suffix_that_is_not_on_the_list_is_scanned(self) -> None:
        self.assertEqual(self.scan_file("data.bin", self.PNG + ADDRESS.encode()), 1)

    def test_the_list_is_narrow_and_named(self) -> None:
        self.assertEqual(
            sorted(ps.BINARY_FORMATS),
            [".gif", ".ico", ".jpeg", ".jpg", ".otf", ".png", ".ttf", ".webp", ".woff", ".woff2"],
        )


if __name__ == "__main__":
    unittest.main()
