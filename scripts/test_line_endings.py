# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""A line ends at "\\n" only, in every script that reads text it does not own (review of #274, N7 and N12).

`str.splitlines()` also cuts at U+000B, U+000C, U+001C to U+001E, U+0085, U+2028 and U+2029. A branch name, a tag
or a comment in a file a fork can change may carry one of them, and the cut turns one line into two: a comment
becomes a line that is no pin, a tag becomes two versions, a subject of a merge commit ends where it does not.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import io
import sys
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent))

import base_images as bi
import floating_tags as ft
import ghcr_rules as gr
import privacy_scan as ps
import release_impact as ri
import test_release_impact as tri

# Put together at run time: the repository-wide scan reads this file like any other.
BREAKERS = {
    "form feed": "\x0c",
    "vertical tab": "\x0b",
    "file separator": "\x1c",
    "next line": "\x85",
    "line separator": " ",
    "paragraph separator": " ",
}
DIGEST = "sha256:" + "a" * 64
PIN = f"COMPOSER_IMAGE=composer:2.10.3@{DIGEST}"


class BaseImagesTest(unittest.TestCase):
    def test_a_separator_in_a_comment_does_not_make_a_second_line(self) -> None:
        for name, char in BREAKERS.items():
            with self.subTest(char=name):
                pins = bi.parse_pins(f"# a comment{char}with a break\n{PIN}\n")
                self.assertEqual(pins, {"COMPOSER_IMAGE": f"composer:2.10.3@{DIGEST}"})

    def test_a_line_number_is_the_number_of_the_newline_separated_line(self) -> None:
        with self.assertRaises(bi.PinError) as caught:
            bi.parse_pins(f"# one{BREAKERS['line separator']}two\nnot a pin\n")
        self.assertIn("line 2:", str(caught.exception))

    def test_a_windows_line_end_is_still_a_line_end(self) -> None:
        self.assertEqual(bi.parse_pins(f"# c\r\n{PIN}\r\n"), {"COMPOSER_IMAGE": f"composer:2.10.3@{DIGEST}"})


class TagReadersTest(unittest.TestCase):
    def test_floating_tags_reads_one_tag_per_newline(self) -> None:
        # With splitlines() the tag below is read as the two versions v1.0.0 and v9.0.0.
        for name, char in BREAKERS.items():
            with self.subTest(char=name), redirect_stdout(io.StringIO()) as out:
                code = ft.main(["--version", "1.0.0", "--tags-from", "-"], stdin=io.StringIO(f"v1.0.0{char}v9.0.0\n"))
                self.assertEqual(code, 0)
                self.assertIn("latest=true", out.getvalue())

    def test_the_registry_tag_list_reads_one_tag_per_newline(self) -> None:
        self.assertEqual(gr._read_tags(io.StringIO(f"v1.0.0\nv1.1.0{BREAKERS['line separator']}v9.9.9\n")), ["v1.0.0", f"v1.1.0{BREAKERS['line separator']}v9.9.9"])

    def test_the_last_release_comes_from_whole_tag_lines(self) -> None:
        for name, char in BREAKERS.items():
            with self.subTest(char=name), mock.patch.object(ri, "git", return_value=f"v0.9.0\nv1.0.0{char}v9.0.0\n"):
                self.assertEqual(ri.git_last_release("HEAD"), "0.9.0")


class MilestoneSubjectTest(tri.TempRepoCase):
    def test_a_subject_that_ends_in_a_separator_is_no_milestone_merge(self) -> None:
        # The branch name of a fork may end in U+2028; the merge subject then does not end where the pattern needs it to.
        self.git("tag", "v1.5.0")
        self.git("switch", "-q", "-c", "milestone/1.6.0")
        self.commit("feat: inside")
        self.git("switch", "-q", "main")
        self.git("merge", "-q", "--no-ff", "milestone/1.6.0", "-m", f"Merge pull request #7 from o/milestone/1.6.0{BREAKERS['line separator']}")
        self.assertEqual(ri.milestone_merges("v1.5.0..HEAD", cwd=self.repo), [])
        self.assertIn("no merge of milestone/1.6.0", ri.provenance_violation("1.6.0", "1.5.0", tri.RULES, cwd=self.repo) or "")


class PrivacyScanLineTest(unittest.TestCase):
    def test_a_finding_is_reported_on_the_newline_separated_line(self) -> None:
        address = ".".join(str(o) for o in (100, 64, 0, 1))
        found = ps.findings_in(f"one{BREAKERS['line separator']}two\nat {address}\n", "p.md")
        self.assertEqual(found, [f"p.md:2: private address {address}"])


if __name__ == "__main__":
    unittest.main()
