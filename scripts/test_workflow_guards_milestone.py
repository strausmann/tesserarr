# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Structural guards for the workflows and files that exist on the milestone branch only.

`test_workflow_guards.py` is the same file on `main` and on the milestone branch, so merging `main` into the
milestone never conflicts there. What only the milestone has (THIRD_PARTY_NOTICES, the licence gate's approval
step, `renovate-notices.yml`) is guarded here, in a file `main` does not have.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import json
import re
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import test_workflow_guards as shared
from test_workflow_guards import ROOT, WORKFLOWS, code_lines, run_blocks, steps_of, with_keys


class ThirdPartyNoticesTest(unittest.TestCase):
    """THIRD_PARTY_NOTICES is generated, shipped and checked in three places; each hook is a command line."""

    CHECK = (
        'php scripts/third_party_notices.php check "$RUNNER_TEMP/composer-licences.json" '
        '"$RUNNER_TEMP/npm-licences.json" licence-policy.yml THIRD_PARTY_NOTICES'
    )

    def test_the_licence_gate_checks_the_file_after_it_made_the_lists_from_installed_trees(self) -> None:
        text = (WORKFLOWS / "licence-gate.yml").read_text()
        commands = [line.strip() for line in text.splitlines() if not line.strip().startswith("#")]
        positions = {
            "composer": next(i for i, c in enumerate(commands) if c.startswith("run: composer install --no-dev")),
            "npm": next(i for i, c in enumerate(commands) if c.startswith("run: npm ci --omit=dev")),
            "lists": next(i for i, c in enumerate(commands) if c.startswith("composer licenses ")),
            "check": next(i for i, c in enumerate(commands) if c == f"run: {self.CHECK}"),
        }
        self.assertLess(positions["composer"], positions["lists"])
        self.assertLess(positions["npm"], positions["lists"])
        self.assertLess(positions["lists"], positions["check"])

    def test_the_docker_job_reads_the_file_inside_the_built_image(self) -> None:
        blocks = run_blocks((WORKFLOWS / "ci.yml").read_text())
        step = [b for b in blocks if "third_party_notices.php verify-image" in b]
        self.assertEqual(len(step), 1, "ci.yml: no verification of THIRD_PARTY_NOTICES in the image")
        self.assertIn('--entrypoint php "$IMAGE"', step[0])
        self.assertIn("/app/THIRD_PARTY_NOTICES /app/vendor/composer/installed.json", step[0])

    def test_the_docker_job_proves_the_base_image_licence_locations_the_file_names(self) -> None:
        blocks = run_blocks((WORKFLOWS / "ci.yml").read_text())
        step = [b for b in blocks if "/usr/share/doc/" in b and "test -s" in b]
        self.assertEqual(len(step), 1, "ci.yml: the Debian copyright files named by THIRD_PARTY_NOTICES are not checked")
        self.assertIn("/usr/share/doc/libc6/copyright", step[0])
        self.assertIn("/usr/share/doc/postgresql-client-*/copyright", step[0])
        self.assertIn("usr/share/doc/<package>/copyright", (ROOT / "THIRD_PARTY_NOTICES").read_text())

    def test_the_docker_job_holds_the_base_image_texts_against_upstream(self) -> None:
        blocks = run_blocks((WORKFLOWS / "ci.yml").read_text())
        step = [b for b in blocks if "third_party_notices.php verify-upstream" in b]
        self.assertEqual(len(step), 1, "ci.yml: the base image texts are not compared with their upstream")
        self.assertIn("frankenphp version", step[0])
        self.assertIn("/repo/package-lock.json", step[0])

    def test_the_scripts_job_runs_the_self_test(self) -> None:
        self.assertIn("run: php scripts/third_party_notices.php --self-test", (WORKFLOWS / "ci.yml").read_text())

    def test_nothing_keeps_the_file_out_of_the_image(self) -> None:
        dockerfile = (ROOT / "docker" / "Dockerfile").read_text()
        removal = next(line for line in dockerfile.splitlines() if line.startswith("RUN rm -rf tests"))
        self.assertNotIn("THIRD_PARTY_NOTICES", removal)
        ignored = [line.strip() for line in (ROOT / ".dockerignore").read_text().splitlines()]
        self.assertNotIn("THIRD_PARTY_NOTICES", ignored)
        self.assertTrue((ROOT / "THIRD_PARTY_NOTICES").read_text().startswith("Third-party notices of Tesserarr"))


class RenovateNoticesAppCredentialsTest(shared.RenovateAppCredentialsTest):
    """The token rules of `renovate.yml` (client ID, no owner or repositories, mode) hold for `renovate-notices.yml` too."""

    WORKFLOW_FILES = ("renovate-notices.yml",)

    def test_the_token_of_the_notices_job_can_only_write_contents(self) -> None:
        text = (WORKFLOWS / "renovate-notices.yml").read_text()
        steps = [step for step in text.split("\n      - ") if "actions/create-github-app-token@" in step]
        self.assertEqual(len(steps), 2)
        for step in steps:
            self.assertEqual({k for k in with_keys(step) if k.startswith("permission-")}, {"permission-contents", "permission-metadata"})


class RenovateNoticesWorkflowTest(unittest.TestCase):
    """A Renovate pull request that changes the production tree gets THIRD_PARTY_NOTICES regenerated.

    The workflow runs the repository's scripts on a pull request, so the guards are about what may meet what: no secret
    in the job that runs pull request code, no checkout in the job that has the token, no `pull_request_target`.
    """

    TEXT = (WORKFLOWS / "renovate-notices.yml").read_text()

    def jobs(self) -> tuple[str, str]:
        generate = self.TEXT[self.TEXT.index("\n  generate:\n") : self.TEXT.index("\n  push:\n")]
        push = self.TEXT[self.TEXT.index("\n  push:\n") :]
        return generate, push

    def test_it_runs_on_pull_request_and_never_on_pull_request_target(self) -> None:
        lines = code_lines(self.TEXT)
        self.assertIn("pull_request:", lines)
        self.assertNotIn("pull_request_target:", lines)
        self.assertNotIn("workflow_run:", lines)
        self.assertIn("permissions: {}", lines)

    def test_only_a_branch_of_this_repository_from_the_renovate_app_gets_in(self) -> None:
        generate, _ = self.jobs()
        for condition in (
            "github.event.pull_request.head.repo.full_name == github.repository",
            "github.event.pull_request.user.login == 'strausmann-renovate[bot]'",
            "startsWith(github.event.pull_request.head.ref, 'renovate/')",
        ):
            self.assertIn(condition, generate)

    def test_the_job_that_runs_pull_request_code_has_no_secret_and_a_read_only_token(self) -> None:
        generate, _ = self.jobs()
        self.assertNotIn("secrets.", generate)
        self.assertNotIn("vars.", generate)
        self.assertNotIn("create-github-app-token", generate)
        self.assertIn("permissions:\n      contents: read", generate)
        self.assertEqual(generate.count("persist-credentials: false"), 1)
        self.assertIn("uses: actions/checkout@", generate)

    def test_no_install_script_of_a_package_runs(self) -> None:
        generate, _ = self.jobs()
        lines = code_lines(generate)
        self.assertIn("run: npm ci --omit=dev --ignore-scripts --no-audit --no-fund", lines)
        self.assertIn("run: composer install --no-dev --no-scripts --no-plugins --no-autoloader --no-interaction --ignore-platform-reqs", lines)
        self.assertNotIn("npm install", generate.replace("npm ci", ""))

    def test_generation_is_the_gates_command_and_the_result_is_compared_with_the_branch(self) -> None:
        generate, _ = self.jobs()
        self.assertIn(
            'php scripts/third_party_notices.php generate "$RUNNER_TEMP/composer-licences.json" "$RUNNER_TEMP/npm-licences.json" licence-policy.yml > "$RUNNER_TEMP/THIRD_PARTY_NOTICES"',
            generate,
        )
        self.assertIn('cmp -s "$RUNNER_TEMP/THIRD_PARTY_NOTICES" THIRD_PARTY_NOTICES', generate)
        gate = (WORKFLOWS / "licence-gate.yml").read_text()
        for command in ("composer licenses --no-plugins --format=json --no-dev --locked", "npx --yes license-checker-rseidelsohn@5.0.1 --production --excludePrivatePackages --json"):
            self.assertIn(command, generate)
            self.assertIn(command, gate, "the lists must be made like the licence gate makes them")

    def test_the_job_with_the_token_checks_out_nothing_and_writes_one_file_to_the_branch_it_was_generated_for(self) -> None:
        _, push = self.jobs()
        self.assertNotIn("actions/checkout", push)
        self.assertNotIn("actions/setup-", push)
        self.assertNotIn("composer ", push)
        self.assertIn("permissions: {}", push)
        self.assertEqual(push.count("permission-contents: write"), 2)
        self.assertNotIn("permission-workflows", push)
        self.assertIn("needs.generate.outputs.changed == 'true'", push)
        self.assertIn("^renovate/[A-Za-z0-9._/-]+$", push)
        # One atomic commit, written only if the branch still ends at the commit the file was generated for (M5).
        self.assertEqual(push.count("createCommitOnBranch"), 2)
        self.assertIn("expectedHeadOid: $head", push)
        self.assertIn('--arg head "$HEAD_SHA"', push)
        self.assertIn("Expected branch to point to", push)
        self.assertNotIn("--method PUT", push)
        self.assertNotIn("contents/THIRD_PARTY_NOTICES", push)
        self.assertIn('[ -L "$FILE" ]', push)  # a handed-over symlink is refused

    def test_no_composer_plugin_runs_in_either_job_or_in_the_gate(self) -> None:
        # --no-scripts does not stop a plugin; php-http/discovery is one and is allowed in composer.json (M1).
        for name in ("renovate-notices.yml", "licence-gate.yml"):
            with self.subTest(workflow=name):
                composer = [line for line in code_lines((WORKFLOWS / name).read_text()) if re.search(r"\bcomposer (install|licenses|audit)\b", line) and not line.startswith("- name:")]
                self.assertTrue(composer)
                for line in composer:
                    self.assertIn("--no-plugins", line)

    def test_the_node_step_says_the_version_it_installs(self) -> None:
        for name in ("renovate-notices.yml", "licence-gate.yml"):
            text = (WORKFLOWS / name).read_text()
            with self.subTest(workflow=name):
                version = re.search(r"name: Set up Node (\d+)\n(?:.*\n)*?\s+node-version: '(\d+)'", text)
                assert version is not None
                self.assertEqual(version.group(1), version.group(2))

    def test_nothing_of_the_pull_request_is_interpolated_into_a_script(self) -> None:
        for block in run_blocks(self.TEXT):
            self.assertNotIn("${{", block)

    def test_the_commit_message_is_a_conventional_commit(self) -> None:
        self.assertIn("chore(deps): regenerate THIRD_PARTY_NOTICES", self.TEXT)

    def test_the_file_stays_owned(self) -> None:
        lines = code_lines((ROOT / ".github" / "CODEOWNERS").read_text())
        unowned = [line for line in lines if "@" not in line]
        self.assertTrue(unowned)  # the lockfiles and docker/base-images.env
        self.assertNotIn("THIRD_PARTY_NOTICES", unowned)
        self.assertIn("*                       @strausmann", lines)

    def test_the_approval_is_asked_for_by_the_licence_gate_not_by_the_ruleset(self) -> None:
        # The ruleset of milestone/** asks for no review, and Renovate merges by itself: the file having an owner
        # stops nothing there (review on #274, I1). So the required check itself is red until an owner approves.
        text = (WORKFLOWS / "renovate-notices.yml").read_text()
        self.assertNotIn("code owner, so", text)
        self.assertNotIn("the update does not merge by itself", text)


class LicenceGateApprovalTest(unittest.TestCase):
    """I1: a bot's change to THIRD_PARTY_NOTICES needs a code owner's approval of the head, in the required check."""

    GATE = (WORKFLOWS / "licence-gate.yml").read_text()
    REVIEW = (WORKFLOWS / "licence-gate-review.yml").read_text()
    STEP = "A bot's change to THIRD_PARTY_NOTICES needs a code owner's approval"

    def test_the_required_job_keeps_its_name_and_its_one_job(self) -> None:
        self.assertIn("    name: Licence gate (composer, npm)\n", self.GATE)
        self.assertEqual(len(re.findall(r"^  [a-z][a-z-]*:$", self.GATE.split("\njobs:\n", 1)[1], re.M)), 1)
        # No other workflow job carries the name: a second run of the same name could leave an old result standing.
        for path in WORKFLOWS.glob("*.yml"):
            if path.name != "licence-gate.yml":
                self.assertNotIn("name: Licence gate (composer, npm)", path.read_text(), path.name)

    def test_the_gate_asks_on_pull_requests_with_the_scripts_command_and_the_head_of_the_event(self) -> None:
        step = next(s for s in steps_of(self.GATE, "licence-gate") if s.startswith(f"name: {self.STEP}"))
        self.assertIn("if: github.event_name == 'pull_request'", step)
        self.assertIn('run: python3 scripts/notices_approval.py --repo "$REPO" --pull "$PULL" --run-sha "$RUN_SHA"', step)
        self.assertIn("RUN_SHA: ${{ github.event.pull_request.head.sha }}", step)
        self.assertIn("GH_TOKEN: ${{ github.token }}", step)

    def test_the_gate_has_read_access_only_and_runs_no_pull_request_target(self) -> None:
        job = self.GATE[self.GATE.index("\n  licence-gate:\n") :]
        self.assertIn("    permissions:\n      contents: read\n      pull-requests: read\n", job)
        self.assertNotIn("write", "\n".join(code_lines(self.GATE)))
        self.assertNotIn("pull_request_target", "\n".join(code_lines(self.GATE)))
        self.assertNotIn("pull_request_review", "\n".join(code_lines(self.GATE)))  # one run per head, re-run instead of a second run

    def test_a_review_runs_the_gate_again_as_a_new_attempt_of_the_same_run(self) -> None:
        lines = code_lines(self.REVIEW)
        self.assertIn("pull_request_review:", lines)
        self.assertIn("types: [submitted, dismissed]", lines)
        for forbidden in ("pull_request_target:", "pull_request:", "workflow_run:", "workflow_dispatch:"):
            self.assertNotIn(forbidden, lines)
        self.assertIn('gh run rerun "$run" --repo "$REPO"', self.REVIEW)
        self.assertIn('gh run watch "$run" --repo "$REPO"', self.REVIEW)  # a run that goes cannot be re-run
        self.assertIn("workflows/licence-gate.yml/runs?head_sha=$HEAD_SHA&event=pull_request", self.REVIEW)

    def test_the_review_workflow_has_one_permission_checks_out_nothing_and_is_for_bots_only(self) -> None:
        self.assertIn("permissions: {}", code_lines(self.REVIEW))
        job = self.REVIEW[self.REVIEW.index("\n  rerun:\n") :]
        self.assertIn("    permissions:\n      actions: write\n", job)
        self.assertEqual(len(re.findall(r"^\s+[a-z-]+: (read|write)$", job, re.M)), 1)
        self.assertNotIn("actions/checkout", job)
        self.assertNotIn("uses:", "\n".join(code_lines(job)))
        self.assertIn("github.event.pull_request.user.type == 'Bot'", job)
        for block in run_blocks(self.REVIEW):
            self.assertNotIn("${{", block)

    def test_the_review_workflow_acts_on_decisive_reviews_only(self) -> None:
        self.assertIn("github.event.action == 'dismissed'", self.REVIEW)
        self.assertIn("github.event.review.state == 'approved'", self.REVIEW)
        self.assertIn("github.event.review.state == 'changes_requested'", self.REVIEW)

    def test_only_a_review_of_the_owner_a_member_or_a_collaborator_starts_the_rerun(self) -> None:
        # Anybody with an account can review a public pull request (review on #274, N1).
        job = self.REVIEW[self.REVIEW.index("\n  rerun:\n") :]
        self.assertIn("""contains(fromJSON('["OWNER", "MEMBER", "COLLABORATOR"]'), github.event.review.author_association)""", job)

    def test_the_run_is_found_by_pull_request_and_head_not_by_the_commit_alone(self) -> None:
        # The commit hash is public: a pull request from a fork can carry it (N2).
        self.assertIn('PULL: ${{ github.event.pull_request.number }}', self.REVIEW)
        self.assertIn('jq -r --argjson pull "$PULL"', self.REVIEW)
        self.assertIn("select(any(.pull_requests[]?; .number == $pull))", self.REVIEW)
        self.assertIn('select(.conclusion != "action_required")', self.REVIEW)

    def test_the_owner_texts_say_what_the_rulesets_ask_for(self) -> None:
        # The ruleset of milestone/** asks for no review; the code owner rule is main's (N5).
        owners = (ROOT / ".github" / "CODEOWNERS").read_text()
        self.assertNotIn("main and milestone/** requires a code owner", owners)
        self.assertIn("ruleset on milestone/**", owners)
        contributing = (ROOT / "CONTRIBUTING.md").read_text()
        self.assertNotIn("changes nothing but files without a code owner", contributing)
        self.assertNotIn("without a code owner on the pin file", contributing)

    def test_the_texts_name_the_real_condition(self) -> None:
        contributing = (ROOT / "CONTRIBUTING.md").read_text()
        self.assertIn("scripts/notices_approval.py", contributing)
        self.assertNotIn("has a code owner, so the maintainer's approval", contributing)


class ToolingAdvisoriesTest(unittest.TestCase):
    """The release tools and the website have their own lockfiles; the gate audits them like the application."""

    PROJECTS = (".github/release-tools", "website")

    def commands(self) -> list[str]:
        return code_lines((WORKFLOWS / "licence-gate.yml").read_text())

    def test_every_tooling_lockfile_is_audited_with_the_threshold_of_the_application(self) -> None:
        commands = self.commands()
        self.assertIn("run: npm audit --omit=dev --audit-level=high", commands)
        for project in self.PROJECTS:
            with self.subTest(project=project):
                self.assertIn(f"run: npm --prefix {project} audit --package-lock-only --omit=dev --audit-level=high", commands)

    def test_the_audits_of_the_tooling_run_on_every_branch(self) -> None:
        # main runs without the application, never without the release tools and the website.
        text = (WORKFLOWS / "licence-gate.yml").read_text()
        steps = [s for s in text.split("\n      - ") if " audit --package-lock-only " in s]
        self.assertEqual(len(steps), len(self.PROJECTS))
        for step in steps:
            self.assertNotRegex(step, r"(?m)^\s*(if|continue-on-error):")

    def test_the_release_tools_do_not_install_the_unused_npm_plugin(self) -> None:
        # semantic-release loads it only as a default plugin; it brings the whole npm CLI as a bundle
        # that no override can patch. The stand-in is harmless and fails loudly if it is ever loaded.
        tools = ROOT / ".github" / "release-tools"
        manifest = json.loads((tools / "package.json").read_text())
        self.assertEqual(manifest["overrides"]["@semantic-release/npm"], "npm:@semantic-release/error@4.0.0")
        lock = json.loads((tools / "package-lock.json").read_text())
        self.assertEqual([k for k in lock["packages"] if k.endswith("node_modules/npm")], [])

    def test_the_release_names_its_plugins_so_the_default_list_is_never_used(self) -> None:
        # Without "plugins", semantic-release loads its default list, which holds @semantic-release/npm.
        plugins = json.loads((ROOT / ".releaserc.json").read_text())["plugins"]
        names = [p[0] if isinstance(p, list) else p for p in plugins]
        self.assertIn("@semantic-release/github", names)
        self.assertNotIn("@semantic-release/npm", names)

    def test_a_pull_request_loads_the_release_configuration_with_the_locked_toolchain(self) -> None:
        commands = code_lines((WORKFLOWS / "ci.yml").read_text())
        install = "run: npm --prefix .github/release-tools ci --ignore-scripts --no-audit --no-fund"
        load = "run: node .github/release-tools/check-config.mjs"
        self.assertIn(install, commands)
        self.assertIn(load, commands)
        self.assertLess(commands.index(install), commands.index(load))

    def test_a_pull_request_tries_the_website_dependencies_under_their_overrides(self) -> None:
        commands = code_lines((WORKFLOWS / "website.yml").read_text())
        self.assertIn("run: node --test website/scripts/dependencies/overrides.test.mjs", commands)


if __name__ == "__main__":
    unittest.main()
