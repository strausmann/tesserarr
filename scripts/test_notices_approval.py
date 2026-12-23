# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Unit tests for scripts/notices_approval.py.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import contextlib
import io
import json
import re
import shutil
import subprocess
import sys
import unittest
from pathlib import Path
from typing import Any

sys.path.insert(0, str(Path(__file__).resolve().parent))

import notices_approval as na

HEAD = "a" * 40
OLD = "b" * 40
CODEOWNERS = """
# Default
*                @maintainer
/docker/         @maintainer
/package-lock.json
/composer.lock
"""


def pull(kind: str = "Bot", head: str = HEAD) -> dict[str, Any]:
    return {"user": {"login": "x", "type": kind}, "head": {"sha": head}, "base": {"ref": "milestone/1"}}


def review(user: str, state: str, commit: str = HEAD, at: str = "2026-01-01T00:00:00Z") -> dict[str, Any]:
    return {"user": {"login": user}, "state": state, "commit_id": commit, "submitted_at": at}


class OwnersTest(unittest.TestCase):
    def test_the_last_matching_pattern_wins(self) -> None:
        self.assertEqual(na.owners_of(CODEOWNERS, "THIRD_PARTY_NOTICES"), ["maintainer"])
        explicit = CODEOWNERS + "/THIRD_PARTY_NOTICES @other @org/team someone@example.org\n"
        self.assertEqual(na.owners_of(explicit, "THIRD_PARTY_NOTICES"), ["other"])

    def test_a_pattern_without_owner_clears_the_owners(self) -> None:
        self.assertEqual(na.owners_of(CODEOWNERS + "/THIRD_PARTY_NOTICES\n", "THIRD_PARTY_NOTICES"), [])

    def test_a_directory_pattern_does_not_own_a_file_of_that_name(self) -> None:
        self.assertEqual(na.owners_of("* @a\n/THIRD_PARTY_NOTICES/ @b\n", "THIRD_PARTY_NOTICES"), ["a"])

    def test_a_teams_only_entry_leaves_nobody(self) -> None:
        self.assertEqual(na.owners_of("* @org/team\n", "THIRD_PARTY_NOTICES"), [])

    def test_comments_do_not_count(self) -> None:
        self.assertEqual(na.owners_of("* @a # @b\n# * @c\n", "THIRD_PARTY_NOTICES"), ["a"])


class ApprovalTest(unittest.TestCase):
    def test_an_approval_of_the_head_by_an_owner_counts(self) -> None:
        self.assertEqual(na.approved_by([review("Maintainer", "APPROVED")], ["maintainer"], HEAD), ["maintainer"])

    def test_an_approval_of_an_older_commit_does_not(self) -> None:
        self.assertEqual(na.approved_by([review("maintainer", "APPROVED", OLD)], ["maintainer"], HEAD), [])

    def test_a_later_request_for_changes_or_a_dismissal_voids_it(self) -> None:
        for state in ("CHANGES_REQUESTED", "DISMISSED"):
            with self.subTest(state=state):
                reviews = [review("maintainer", "APPROVED", at="2026-01-01T00:00:00Z"), review("maintainer", state, at="2026-01-02T00:00:00Z")]
                self.assertEqual(na.approved_by(reviews, ["maintainer"], HEAD), [])

    def test_a_comment_after_the_approval_does_not_void_it(self) -> None:
        reviews = [review("maintainer", "APPROVED"), review("maintainer", "COMMENTED", at="2026-01-02T00:00:00Z")]
        self.assertEqual(na.approved_by(reviews, ["maintainer"], HEAD), ["maintainer"])

    def test_an_approval_by_somebody_else_does_not_count(self) -> None:
        self.assertEqual(na.approved_by([review("bystander", "APPROVED")], ["maintainer"], HEAD), [])


class DecisionTest(unittest.TestCase):
    def decide(self, **overrides: Any) -> tuple[bool, str]:
        args: dict[str, Any] = {"pull": pull(), "files": ["THIRD_PARTY_NOTICES", "composer.lock"], "reviews": [], "codeowners": CODEOWNERS, "run_sha": HEAD}
        args.update(overrides)
        return na.decide(**args)

    def test_a_pull_request_of_a_person_is_not_asked(self) -> None:
        self.assertTrue(self.decide(pull=pull("User"))[0])

    def test_a_bot_that_leaves_the_notices_alone_is_not_asked(self) -> None:
        self.assertTrue(self.decide(files=["composer.lock"])[0])

    def test_a_bot_that_changes_the_notices_needs_an_approval(self) -> None:
        ok, why = self.decide()
        self.assertFalse(ok)
        self.assertIn("A code owner (@maintainer) has to approve the pull request at " + HEAD[:12], why)

    def test_the_approval_of_the_current_head_lets_it_pass(self) -> None:
        self.assertTrue(self.decide(reviews=[review("maintainer", "APPROVED")])[0])

    def test_a_new_commit_voids_the_approval(self) -> None:
        ok, _ = self.decide(pull=pull(head=OLD), run_sha=OLD, reviews=[review("maintainer", "APPROVED", HEAD)])
        self.assertFalse(ok)

    def test_a_run_for_an_old_head_does_not_decide(self) -> None:
        ok, why = self.decide(pull=pull(head=OLD), reviews=[review("maintainer", "APPROVED", HEAD)])
        self.assertFalse(ok)
        self.assertIn("the run for the new head decides", why)

    def test_no_owner_is_an_error_not_a_pass(self) -> None:
        ok, why = self.decide(codeowners="/package-lock.json\n")
        self.assertFalse(ok)
        self.assertIn("nobody can approve", why)

    def test_a_rename_of_the_notices_counts_as_a_change(self) -> None:
        listed = [{"filename": "docs/notices.txt", "previous_filename": "THIRD_PARTY_NOTICES"}]
        api = FakeApi(pull(), listed, [])
        self.assertEqual(run_main(api)[0], 1)


class FakeApi:
    def __init__(self, pr: dict[str, Any], files: list[dict[str, Any]], reviews: list[dict[str, Any]], codeowners: str = CODEOWNERS, fail_owners: bool | str = False) -> None:
        self.pr, self.files, self.reviews, self.codeowners, self.fail_owners = pr, files, reviews, codeowners, fail_owners
        self.paths: list[str] = []

    def get(self, path: str) -> Any:
        self.paths.append(path)
        return self.pr

    def pages(self, path: str, fields: str = ".") -> list[Any]:
        self.paths.append(path)
        return self.files if "/files" in path else self.reviews

    def raw(self, path: str) -> str:
        self.paths.append(path)
        if self.fail_owners:
            raise subprocess.CalledProcessError(1, "gh", stderr=self.fail_owners if isinstance(self.fail_owners, str) else "gh: Not Found (HTTP 404)")
        return self.codeowners


def run_main(api: FakeApi, sha: str = HEAD) -> tuple[int, str]:
    out = io.StringIO()
    with contextlib.redirect_stdout(out):
        code = na.main(["--repo", "o/r", "--pull", "7", "--run-sha", sha], api)
    return code, out.getvalue()


class MainTest(unittest.TestCase):
    NOTICES = [{"filename": "THIRD_PARTY_NOTICES"}]

    def test_a_person_costs_one_request(self) -> None:
        api = FakeApi(pull("User"), self.NOTICES, [])
        self.assertEqual(run_main(api)[0], 0)
        self.assertEqual(api.paths, ["repos/o/r/pulls/7"])

    def test_the_gate_is_red_with_a_message_until_the_owner_approves(self) -> None:
        code, out = run_main(FakeApi(pull(), self.NOTICES, []))
        self.assertEqual(code, 1)
        self.assertIn("::error title=Approval needed::", out)
        self.assertEqual(run_main(FakeApi(pull(), self.NOTICES, [review("maintainer", "APPROVED")]))[0], 0)

    def test_the_owners_come_from_the_base_branch(self) -> None:
        api = FakeApi(pull(), self.NOTICES, [])
        run_main(api)
        self.assertIn("repos/o/r/contents/.github/CODEOWNERS?ref=milestone/1", api.paths)

    def test_a_base_branch_without_codeowners_is_red(self) -> None:
        code, out = run_main(FakeApi(pull(), self.NOTICES, [], fail_owners=True))
        self.assertEqual(code, 1)
        self.assertIn("nobody can approve", out)

    def test_a_codeowners_file_that_cannot_be_read_is_its_own_message_and_red(self) -> None:
        for detail in ("gh: Server Error (HTTP 502)", "gh: API rate limit exceeded (HTTP 403)", "gh: dial tcp: i/o timeout"):
            with self.subTest(detail=detail):
                code, out = run_main(FakeApi(pull(), self.NOTICES, [], fail_owners=detail))
                self.assertEqual(code, 1)
                self.assertIn("::error title=CODEOWNERS unreadable::", out)
                self.assertIn(detail.split("gh: ")[1], out)
                self.assertNotIn("nobody can approve", out)

    def test_a_listing_that_reaches_the_limit_counts_as_a_change(self) -> None:
        many = [{"filename": f"f{i}"} for i in range(na.FILES_LIMIT)]
        self.assertEqual(run_main(FakeApi(pull(), many, []))[0], 1)
        self.assertEqual(run_main(FakeApi(pull(), many[:-1], []))[0], 0)



class ApiTest(unittest.TestCase):
    """Api talks to gh: the call forms are what the runner's gh has to understand (no --slurp, which needs gh 2.48)."""

    def run_api(self, stdout: str) -> tuple[list[Any], list[list[str]]]:
        calls: list[list[str]] = []

        def fake(cmd: list[str], **kwargs: Any) -> subprocess.CompletedProcess[str]:
            calls.append(cmd)
            return subprocess.CompletedProcess(cmd, 0, stdout=stdout, stderr="")

        original = subprocess.run
        subprocess.run = fake  # type: ignore[assignment]
        try:
            return na.Api().pages("repos/o/r/pulls/7/files?per_page=100"), calls
        finally:
            subprocess.run = original

    def test_pages_reads_one_json_object_per_line_across_pages(self) -> None:
        items, calls = self.run_api('{"filename":"a"}\n{"filename":"b"}\n\n{"filename":"c"}\n')
        self.assertEqual([i["filename"] for i in items], ["a", "b", "c"])
        self.assertEqual(calls, [["gh", "api", "--paginate", "--jq", ".[] | (.) | tojson", "repos/o/r/pulls/7/files?per_page=100"]])
        self.assertNotIn("--slurp", calls[0])

    def test_line_separators_inside_a_value_do_not_cut_a_record(self) -> None:
        # jq prints U+2028, U+2029 and U+0085 unescaped inside a string (the control characters U+000B, U+000C and
        # U+001C to U+001E come escaped); str.splitlines() cuts at all of them, a file name can hold one (N7).
        names = ["a\u2028b", "a\u2029b", "a\u0085b", "a\u000bb", "a\u000cb", "a\u001cb", "a\u001db", "a\u001eb"]
        out = "".join(json.dumps({"filename": n}, ensure_ascii=False) + "\n" for n in names)
        out = out.replace("\\u000b", "\\u000b")  # json.dumps escapes the control characters, as jq does
        items, _ = self.run_api(out)
        self.assertEqual([i["filename"] for i in items], names)

    def test_the_review_text_is_not_asked_for(self) -> None:
        _, calls = self.run_api("")
        self.assertEqual(calls, [["gh", "api", "--paginate", "--jq", ".[] | (.) | tojson", "repos/o/r/pulls/7/files?per_page=100"]])
        self.assertNotIn("body", na.REVIEW_FIELDS)
        self.assertNotIn("body", na.FILE_FIELDS)
        self.assertEqual(sorted(re.findall(r"[a-z_]+", na.REVIEW_FIELDS.replace("user", "").replace("login", ""))), ["commit_id", "state", "submitted_at"])

    @unittest.skipUnless(shutil.which("jq"), "jq is not installed")
    def test_the_expressions_drop_the_review_text_and_keep_what_the_decision_reads(self) -> None:
        reviews = [{"user": {"login": "o", "id": 1}, "body": "text with \u2028 and \u0085", "state": "APPROVED", "commit_id": HEAD, "submitted_at": "t", "html_url": "u"}]
        files = [{"filename": "THIRD_PARTY_NOTICES", "previous_filename": "x", "patch": "@@ big @@", "sha": "s"}]
        for fields, data, keep in ((na.REVIEW_FIELDS, reviews, {"user", "state", "commit_id", "submitted_at"}), (na.FILE_FIELDS, files, {"filename", "previous_filename"})):
            with self.subTest(fields=fields):
                out = subprocess.run(["jq", "-c", f".[] | ({fields}) | tojson", "-r"], input=json.dumps(data), capture_output=True, text=True, check=True).stdout
                item = json.loads(out.strip())
                self.assertEqual(set(item), keep)
                self.assertNotIn("body", out)
                self.assertNotIn("patch", out)

    def test_an_empty_listing_is_an_empty_list(self) -> None:
        self.assertEqual(self.run_api("")[0], [])


if __name__ == "__main__":
    unittest.main()
