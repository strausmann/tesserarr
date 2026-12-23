#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""A bot's change to THIRD_PARTY_NOTICES waits for a code owner's approval.

THIRD_PARTY_NOTICES changes when a production package comes or goes or a
licence text changes. That is a decision for the maintainer, not for a bot:
the ruleset of `milestone/**` asks for no review, and Renovate merges a pull
request by itself once the checks are green. So the licence gate, a required
check on `main` and `milestone/**`, turns red for a pull request that

  * is opened by a bot (the user type GitHub sets, not anything in the pull request), and
  * changes THIRD_PARTY_NOTICES,

until a code owner of that file has approved exactly the head commit the
check runs for. A new commit makes the approval void; an approval that was
withdrawn or replaced by a request for changes counts no more. A pull request of
a person is not affected. `.github/workflows/licence-gate-review.yml` runs the
gate again when a review comes or goes.

The owners are read from .github/CODEOWNERS on the base branch (the file that
decides on GitHub, not the one of the pull request). Only owners that are users
count; a team or an address is ignored, and no usable owner is an error, not an
approval nobody can give.

Usage: notices_approval.py --repo OWNER/NAME --pull N --run-sha SHA
GH_TOKEN must hold a token that may read pull requests and contents.
"""

from __future__ import annotations

import argparse
import fnmatch
import json
import subprocess
import sys
from typing import Any

NOTICES = "THIRD_PARTY_NOTICES"
CODEOWNERS = ".github/CODEOWNERS"
DECISIVE = {"APPROVED", "CHANGES_REQUESTED", "DISMISSED"}
# What the decision reads of a file and of a review; the rest (above all the review text) is not asked for.
FILE_FIELDS = "{filename, previous_filename}"
REVIEW_FIELDS = "{user: {login: .user.login}, state, commit_id, submitted_at}"
FILES_LIMIT = 3000  # the most the files endpoint lists; a pull request that reaches it is not read to the end


def owners_of(codeowners: str, path: str) -> list[str]:
    """The user owners of path: the last matching pattern wins; teams and addresses are not users."""
    owners: list[str] = []
    for raw in codeowners.split("\n"):  # not splitlines(): U+2028 and friends are no line ends of this file
        line = raw.split("#", 1)[0].strip()
        if not line:
            continue
        pattern, *who = line.split()
        if _matches(pattern, path):
            owners = [w[1:] for w in who if w.startswith("@") and "/" not in w]
    return owners


def _matches(pattern: str, path: str) -> bool:
    anchored = pattern.startswith("/")
    pattern = pattern.lstrip("/")
    if pattern.endswith("/"):  # a directory: everything below it, never the file of that name
        return path.startswith(pattern) if anchored or "/" in pattern.rstrip("/") else ("/" + path).find("/" + pattern) >= 0
    if "/" in pattern or anchored:
        return fnmatch.fnmatchcase(path, pattern)
    return fnmatch.fnmatchcase(path.rsplit("/", 1)[-1], pattern)


def approved_by(reviews: list[dict[str, Any]], owners: list[str], head: str) -> list[str]:
    """The owners whose latest decisive review is an approval of exactly head."""
    wanted = {o.lower() for o in owners}
    latest: dict[str, dict[str, Any]] = {}
    for review in sorted(reviews, key=lambda r: str(r.get("submitted_at") or "")):
        user = str((review.get("user") or {}).get("login") or "").lower()
        if user in wanted and review.get("state") in DECISIVE:
            latest[user] = review
    return sorted(u for u, r in latest.items() if r.get("state") == "APPROVED" and r.get("commit_id") == head)


def decide(pull: dict[str, Any], files: list[str], reviews: list[dict[str, Any]], codeowners: str, run_sha: str) -> tuple[bool, str]:
    """Whether the gate may pass, and why."""
    if (pull.get("user") or {}).get("type") != "Bot":
        return True, "the pull request is not from a bot"
    if NOTICES not in files:
        return True, f"the bot's pull request does not change {NOTICES}"
    head = str((pull.get("head") or {}).get("sha") or "")
    if head != run_sha:
        return False, f"this run is for {run_sha[:12]}, the pull request is at {head[:12]} now; the run for the new head decides"
    owners = owners_of(codeowners, NOTICES)
    if not owners:
        return False, f"no user owns {NOTICES} in {CODEOWNERS} on the base branch, so nobody can approve this change"
    approvals = approved_by(reviews, owners, head)
    if approvals:
        return True, f"{NOTICES} changed by a bot; approved by {', '.join('@' + a for a in approvals)} at {head[:12]}"
    return False, (
        f"a bot changed {NOTICES}: a package comes or goes, or a licence text changed. "
        f"A code owner ({', '.join('@' + o for o in owners)}) has to approve the pull request at {head[:12]}; "
        "a new commit voids the approval. The gate runs again by itself when the review is submitted."
    )


class Api:
    """The GitHub REST API through the gh CLI (GH_TOKEN)."""

    def get(self, path: str) -> Any:
        return json.loads(self._run(path))

    def pages(self, path: str, fields: str = ".") -> list[Any]:
        """Every item of a paginated list, reduced by the jq expression `fields` to what the decision reads.

        One compact JSON object per line, whatever the page size: no `--slurp` (gh 2.48 and later only). The text
        of a review or a comment never arrives, so what a stranger writes there cannot break the parsing; and the
        output is cut at "\n" only, because str.splitlines() also cuts at U+2028, U+2029, U+0085 and others, which
        jq prints unescaped inside a string (a file name can hold one).
        """
        out = self._run("--paginate", "--jq", f".[] | ({fields}) | tojson", path)
        return [json.loads(line) for line in out.split("\n") if line.strip()]

    def raw(self, path: str) -> str:
        return self._run("-H", "Accept: application/vnd.github.raw", path)

    @staticmethod
    def _run(*args: str) -> str:
        return subprocess.run(["gh", "api", *args], check=True, capture_output=True, text=True).stdout


def main(argv: list[str] | None = None, api: Any = None) -> int:
    parser = argparse.ArgumentParser(description=(__doc__ or "").splitlines()[0])
    parser.add_argument("--repo", required=True)
    parser.add_argument("--pull", required=True)
    parser.add_argument("--run-sha", required=True)
    args = parser.parse_args(argv)
    api = api or Api()
    base = f"repos/{args.repo}"
    pull = api.get(f"{base}/pulls/{args.pull}")
    if (pull.get("user") or {}).get("type") != "Bot":
        print("notices approval: not a bot's pull request, nothing to check")
        return 0
    listed = api.pages(f"{base}/pulls/{args.pull}/files?per_page=100", FILE_FIELDS)
    files = [str(f.get("filename")) for f in listed] + [str(f["previous_filename"]) for f in listed if f.get("previous_filename")]
    if len(listed) >= FILES_LIMIT and NOTICES not in files:
        files.append(NOTICES)  # not read to the end: assume it changed
    reviews = api.pages(f"{base}/pulls/{args.pull}/reviews?per_page=100", REVIEW_FIELDS)
    try:
        codeowners = api.raw(f"{base}/contents/{CODEOWNERS}?ref={(pull.get('base') or {}).get('ref')}")
    except subprocess.CalledProcessError as error:
        detail = str(error.stderr or "").strip().splitlines()
        if "HTTP 404" not in " ".join(detail):
            # Not "there is no file": the file could not be read (rate limit, server error, permission). Say so.
            print(f"::error title=CODEOWNERS unreadable::Could not read {CODEOWNERS} on the base branch ({detail[-1] if detail else 'no message'}); the approval cannot be checked.")
            return 1
        codeowners = ""  # no CODEOWNERS on the base branch: decide() says nobody can approve
    ok, why = decide(pull, files, reviews, codeowners, args.run_sha)
    print(f"notices approval: {why}")
    if not ok:
        print(f"::error title=Approval needed::{why}")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
