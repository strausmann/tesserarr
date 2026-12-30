# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Structural guards for the release workflows and the script tests.

These read files as text; a behaviour test is not possible for a workflow
outside GitHub Actions. They cannot tell a comment from a command, which is why
each check looks for the exact command line, not for a word.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import ast
import json
import os
import re
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
WORKFLOWS = ROOT / ".github" / "workflows"
SIGNED_REFS = r"signed_refs='^refs/(heads/main|heads/milestone/[0-9]+\.[0-9]+\.(0|x))$'"


def run_blocks(text: str) -> list[str]:
    """The `run: |` bodies of a workflow, without comment lines."""
    blocks, current, indent = [], None, 0
    for line in text.splitlines():
        if current is not None:
            if line.strip() and (len(line) - len(line.lstrip())) <= indent:
                blocks.append("\n".join(current))
                current = None
            else:
                if not line.strip().startswith("#"):
                    current.append(line.strip())
                continue
        match = re.match(r"^(\s*)run: \|\s*$", line)
        if match:
            current, indent = [], len(match.group(1))
    if current is not None:
        blocks.append("\n".join(current))
    return blocks


class SignedPreviewTest(unittest.TestCase):
    def test_preview_refuses_branches_whose_images_are_not_signed(self) -> None:
        blocks = run_blocks((WORKFLOWS / "preview-image.yml").read_text())
        guard = [b for b in blocks if SIGNED_REFS in b]
        self.assertEqual(len(guard), 1, "preview-image.yml: no ref guard before the build")
        self.assertIn('if ! [[ "$REF" =~ $signed_refs ]]; then', guard[0])
        self.assertIn("exit 1", guard[0])

    def test_docker_publish_refuses_an_unsigned_release_or_preview(self) -> None:
        blocks = run_blocks((WORKFLOWS / "docker-publish.yml").read_text())
        guard = [b for b in blocks if SIGNED_REFS in b and '[ -n "$INPUT_TAG" ]' in b]
        self.assertEqual(len(guard), 1, "docker-publish.yml: no ref guard for tagged images")
        self.assertIn("exit 1", guard[0])

    def test_the_guards_use_the_same_refs_as_the_signing_step(self) -> None:
        text = (WORKFLOWS / "docker-publish.yml").read_text()
        self.assertEqual(text.count(SIGNED_REFS), 2, "guard and signing step must list the same refs")


class FloatingTagsTest(unittest.TestCase):
    """x.y, x and latest move only through scripts/floating_tags.py."""

    def test_the_merge_job_asks_floating_tags_and_fetches_every_tag(self) -> None:
        text = (WORKFLOWS / "docker-publish.yml").read_text()
        blocks = run_blocks(text)
        self.assertTrue(
            any('python3 scripts/floating_tags.py --version "$TAG"' in b for b in blocks),
            "docker-publish.yml: floating_tags.py is not called",
        )
        merge = text[text.index("  merge:\n") :]
        self.assertIn("fetch-depth: 0", merge[: merge.index("- name: Resolve built revision")])

    def test_each_floating_tag_is_gated_by_its_answer(self) -> None:
        text = (WORKFLOWS / "docker-publish.yml").read_text()
        for pattern, key in (
            ("type=semver,pattern={{major}}.{{minor}},", "minor"),
            ("type=semver,pattern={{major}},", "major"),
            ("type=raw,value=latest,", "latest"),
        ):
            lines = [line for line in text.splitlines() if pattern in line]
            with self.subTest(tag=key):
                self.assertEqual(len(lines), 1)
                self.assertIn(f"steps.floating.outputs.{key} == 'true'", lines[0])


class DockerHubRequestTest(unittest.TestCase):
    """Request bodies never travel inside a curl config (a 401 at login was traced there)."""

    def step(self) -> str:
        blocks = run_blocks((WORKFLOWS / "dockerhub-description.yml").read_text())
        found = [b for b in blocks if "https://hub.docker.com/v2/auth/token" in b]
        self.assertEqual(len(found), 1)
        return found[0]

    def test_no_body_inside_a_curl_config(self) -> None:
        self.assertNotRegex(self.step(), r"data\s*=")

    def test_login_body_comes_from_stdin(self) -> None:
        step = self.step()
        self.assertIn("jq -nc '{identifier: env.DOCKERHUB_ADMIN_USERNAME, secret: env.DOCKERHUB_TOKEN_ADMIN}'", step)
        self.assertIn("--data-binary @- https://hub.docker.com/v2/auth/token", step)

    def test_patch_body_comes_from_a_private_file(self) -> None:
        step = self.step()
        self.assertIn("umask 077", step)
        self.assertIn('--data-binary @"$patch"', step)

    def test_no_secret_is_a_command_argument(self) -> None:
        # Only the shell builtin `[ -z … ]` may expand the token; it starts no process.
        for line in self.step().splitlines():
            if re.search(r"\$\{?DOCKERHUB_TOKEN_ADMIN", line):
                self.assertRegex(line, r'^if \[ -z "\$DOCKERHUB_ADMIN_USERNAME" \] \|\| \[ -z "\$DOCKERHUB_TOKEN_ADMIN" \]; then$')


class CosignVerifyDocsTest(unittest.TestCase):
    """cosign v2 cannot see the v3 signature bundles, so every documented verify says v3."""

    DOCS = ["CONTRIBUTING.md", "SECURITY.md", "README.md", "docs/dockerhub/README.md"]

    def test_every_documented_verify_names_cosign_v3_and_a_container_command(self) -> None:
        checked = 0
        for name in self.DOCS:
            path = ROOT / name
            if not path.exists():
                continue
            text = path.read_text()
            if "cosign verify" not in text and "cosign/cosign:" not in text:
                continue
            checked += 1
            with self.subTest(file=name):
                self.assertIn("cosign v3 or newer", text)
                self.assertRegex(text, r"docker run --rm ghcr\.io/sigstore/cosign/cosign:v3\.[0-9]+\.[0-9]+ verify ")
                self.assertNotRegex(text, r"cosign/cosign:v[0-2]\.")
        self.assertGreaterEqual(checked, 2, "no document with a cosign verify command found")

    # What a signature of a published image names: the publishing workflow on main or on a
    # milestone branch. A looser expression accepts a signature from any workflow of any
    # branch of the repository.
    IDENTITY = (
        r"^https://github\.com/strausmann/tesserarr/\.github/workflows/docker-publish\.yml"
        r"@refs/heads/(main|milestone/[0-9]+\.[0-9]+\.(0|x))$"
    )

    def test_every_documented_verify_accepts_the_publishing_workflow_only(self) -> None:
        found = []
        documents = [ROOT / name for name in self.DOCS] + sorted((ROOT / "website" / "src" / "content").rglob("*.md*"))
        for path in documents:
            if path.exists():
                found += [(path, value) for value in re.findall(r"--certificate-identity(?:-regexp)?[ =]+(\S+)", path.read_text())]
        self.assertGreaterEqual(len(found), 5, "documented verify commands are missing")
        for path, value in found:
            with self.subTest(file=str(path.relative_to(ROOT))):
                self.assertEqual(value, f"'{self.IDENTITY}'")

    def test_the_identity_expression_names_the_signing_refs(self) -> None:
        base = "https://github.com/strausmann/tesserarr/.github/workflows/"
        accepted = ["main", "milestone/0.1.0", "milestone/1.5.x", "milestone/10.12.0"]
        refused = ["dev", "feat/x", "main-2", "milestone/0.1.1", "milestone/0.1.0-x"]
        for ref in accepted:
            self.assertRegex(f"{base}docker-publish.yml@refs/heads/{ref}", self.IDENTITY)
        for ref in refused:
            self.assertNotRegex(f"{base}docker-publish.yml@refs/heads/{ref}", self.IDENTITY)
        self.assertNotRegex(f"{base}preview-image.yml@refs/heads/main", self.IDENTITY)
        self.assertNotRegex(f"{base}docker-publish.yml@refs/tags/v0.1.0", self.IDENTITY)


class ScriptTestLayoutTest(unittest.TestCase):
    """`python scripts/test_x.py` and pytest must run the same tests."""

    def test_the_main_block_is_the_last_statement(self) -> None:
        for path in sorted(Path(__file__).resolve().parent.glob("test_*.py")):
            body = ast.parse(path.read_text()).body
            mains = [
                i
                for i, node in enumerate(body)
                if isinstance(node, ast.If) and "__main__" in ast.unparse(node.test)
            ]
            with self.subTest(file=path.name):
                for index in mains:
                    self.assertEqual(index, len(body) - 1, f"{path.name}: code after the __main__ block")


class PreviewRedeployTest(unittest.TestCase):
    """The test instance webhook: URL and token are secrets and never reach a command line.

    Source-text guards (no behaviour test outside GitHub Actions); they see characters, not
    meaning, so each looks for the exact line.
    """

    def text(self) -> str:
        return (WORKFLOWS / "preview-image.yml").read_text()

    def step(self) -> str:
        found = [b for b in run_blocks(self.text()) if "curl" in b]
        self.assertEqual(len(found), 1, "preview-image.yml: expected one curl step")
        return found[0]

    def test_the_header_and_the_url_come_from_a_curl_config_on_stdin(self) -> None:
        step = self.step()
        self.assertIn("curl -sS -K -", step)
        self.assertIn('header = "X-Gitlab-Token: %s"', step)
        self.assertNotIn("-H ", step)
        self.assertNotIn("--header", step)

    def test_url_and_token_are_secrets_not_literals(self) -> None:
        text = self.text()
        self.assertIn("${{ secrets.TESTSTACK_WEBHOOK_URL }}", text)
        self.assertIn("${{ secrets.TESTSTACK_WEBHOOK_TOKEN }}", text)
        self.assertNotRegex(text, r"https?://[^\s]*strausmann\.(cloud|de|net)")

    def test_missing_secrets_end_the_job_green(self) -> None:
        step = self.step()
        self.assertIn('if [ -z "$WEBHOOK_URL" ] || [ -z "$WEBHOOK_TOKEN" ]; then', step)
        self.assertIn("exit 0", step)

    def test_redeploy_runs_only_after_a_successful_publish(self) -> None:
        text = self.text()
        job = text[text.index("  redeploy:\n") :]
        self.assertIn("needs: publish", job)
        self.assertIn("needs.publish.result == 'success' && needs.publish.outputs.rolling-applied == 'true'", job)

    def test_rolling_tag_is_gated_and_validated(self) -> None:
        text = (WORKFLOWS / "docker-publish.yml").read_text()
        lines = [line for line in text.splitlines() if "inputs.rolling-tag ||" in line]
        self.assertEqual(len(lines), 1)
        self.assertIn("steps.tag.outputs.flavor == 'release' && inputs.rolling-tag != '' && steps.rolling.outputs.apply == 'true'", lines[0])
        self.assertTrue(any('"$ROLLING_TAG" == "${INPUT_TAG%-rc.*}-preview"' in b for b in run_blocks(text)))


class PrMetadataWorkflowTest(unittest.TestCase):
    """The metadata check runs on `pull_request` and never touches code of the pull request.

    GitHub blocks `pull_request_target` in public repositories by default since 2 December 2026 (every run
    ended in `startup_failure`). A text guard: it cannot tell a comment from a command, so each check looks
    for the exact line.
    """

    def text(self) -> str:
        return (WORKFLOWS / "pr-metadata.yml").read_text()

    def test_it_runs_on_pull_request_without_checking_out_code(self) -> None:
        text = self.text()
        self.assertRegex(text, r"(?m)^  pull_request:$")
        self.assertNotRegex(text, r"(?m)^  pull_request_target:")
        self.assertNotRegex(text, r"(?m)^\s*-?\s*uses: actions/checkout@")

    def test_no_workflow_of_the_repository_uses_pull_request_target(self) -> None:
        # A trigger line only: a comment may name it (this file's own header does).
        for path in sorted(WORKFLOWS.glob("*.yml")):
            self.assertNotRegex(path.read_text(), r"(?m)^\s*-?\s*pull_request_target\s*:", path.name)

    def test_a_read_only_token_writes_nothing_and_says_what_to_set(self) -> None:
        # A fork's token (and Dependabot's) is read-only: the milestone and label writes are skipped, the
        # maintainer's to-do goes to the job summary, and the check still fails.
        text = self.text()
        self.assertIn("WRITABLE: ${{ github.event.pull_request.head.repo.full_name == github.repository && github.actor != 'dependabot[bot]' }}", text)
        step = next(b for b in run_blocks(text) if "final=$(" in b)
        self.assertEqual(step.count('if [ "$WRITABLE" = true ]; then'), 2)
        self.assertIn('>> "$GITHUB_STEP_SUMMARY"', step)
        self.assertIn("the maintainer has to set this by hand", step)
        self.assertRegex(text, r"(?m)^        if: .*head\.repo\.full_name == github\.repository")

    def test_no_pull_request_text_is_interpolated_into_a_script(self) -> None:
        for block in run_blocks(self.text()):
            self.assertNotIn("${{", block)

    def test_a_milestone_change_reruns_the_check(self) -> None:
        # Without these types a milestone set by hand leaves the check red, and a removed one leaves it green.
        types = re.search(r"(?m)^    types: \[(.*)\]$", self.text())
        assert types is not None
        for name in ("milestoned", "demilestoned", "labeled", "unlabeled", "synchronize", "edited"):
            self.assertIn(name, [t.strip() for t in types.group(1).split(",")])

    def test_the_labeler_is_pinned_to_a_commit(self) -> None:
        self.assertRegex(self.text(), r"uses: actions/labeler@[0-9a-f]{40} # v\d+\.\d+\.\d+")

    def test_labels_are_only_added_never_removed(self) -> None:
        self.assertIn("sync-labels: false", self.text())

    def test_the_check_fails_on_a_missing_milestone_and_a_missing_type_label(self) -> None:
        step = next(b for b in run_blocks(self.text()) if "final=$(" in b)
        self.assertIn("has no milestone", step)
        self.assertIn("has no type:* label", step)
        self.assertTrue(step.rstrip().endswith('exit "$failed"'))

    def test_every_label_it_can_set_exists_in_the_label_file(self) -> None:
        labels = (ROOT / ".github" / "labels.yml").read_text()
        for name in re.findall(r'"(type:[a-z]+|status:needs-triage|dependencies)"', self.text()):
            self.assertIn(f'name: "{name}"', labels)
        mapped = re.findall(r'^"(area:[a-z]+)":', (ROOT / ".github" / "labeler.yml").read_text(), re.M)
        self.assertTrue(mapped)
        for name in mapped:
            self.assertIn(f'name: "{name}"', labels)



def code_lines(text: str) -> list[str]:
    """The lines of a workflow without comments, stripped."""
    return [line.strip() for line in text.splitlines() if line.strip() and not line.strip().startswith("#")]


def steps_of(text: str, job: str) -> list[str]:
    """The steps of one job as text blocks (a step starts with `      - ` at the indent of the steps)."""
    body = text[text.index(f"\n  {job}:\n") + 1 :]
    following = re.search(r"\n  [a-z][a-z-]*:\n", body[len(job) + 4 :])
    if following:
        body = body[: len(job) + 4 + following.start()]
    return [b for b in re.split(r"\n      - ", body)[1:]]


# The inputs of actions/create-github-app-token v3 (its action.yml, read for #129 at v3.4.0 and again at v3.5.0):
# `app-id` is deprecated in favour of `client-id`; main.js reads `client-id` first and falls back to `app-id`.
# `owner`, `repositories` and `enterprise` are declared too but must stay unused here (test_no_token_step_names_an_owner_or_repositories).
APP_TOKEN_INPUTS = {"client-id", "app-id", "private-key", "owner", "repositories", "enterprise", "skip-token-revoke", "github-api-url"}
# Any commit of major 3, so that a minor or patch update passes; a new major fails until the inputs are read again.
APP_TOKEN_PIN = re.compile(r"actions/create-github-app-token@[0-9a-f]{40} # v3\.[0-9]+\.[0-9]+")


def with_keys(step: str) -> set[str]:
    block = step.split("\n        with:\n", 1)
    if len(block) < 2:
        return set()
    return set(re.findall(r"^          ([a-z][a-z-]*):", block[1].split("\n        env:")[0], re.M))


class RenovateAppCredentialsTest(unittest.TestCase):
    """#129: the client ID is a repository variable; the app ID keeps working while the variable is empty."""

    WORKFLOW_FILES = ("renovate.yml",)

    def token_steps(self, name: str) -> dict[str, str]:
        text = (WORKFLOWS / name).read_text()
        found: dict[str, str] = {}
        for job in re.findall(r"^  ([a-z][a-z-]*):$", text.split("\njobs:\n", 1)[1], re.M):
            for step in steps_of(text, job):
                if APP_TOKEN_PIN.search(step):
                    found["client" if "client-id:" in step else "legacy"] = step
        return found

    def test_there_is_one_step_per_way_and_each_runs_only_in_its_mode(self) -> None:
        for name in self.WORKFLOW_FILES:
            with self.subTest(workflow=name):
                steps = self.token_steps(name)
                self.assertEqual(sorted(steps), ["client", "legacy"])
                self.assertIn("if: steps.app.outputs.mode == 'client'", steps["client"])
                self.assertIn("if: steps.app.outputs.mode == 'legacy'", steps["legacy"])
                self.assertIn("client-id: ${{ vars.RENOVATE_APP_CLIENT_ID }}", steps["client"])
                self.assertNotIn("app-id:", steps["client"].replace("client-id:", ""))
                self.assertIn("app-id: ${{ secrets.RENOVATE_APP_ID }}", steps["legacy"])
                self.assertNotIn("client-id:", steps["legacy"])

    def test_every_input_is_one_the_pinned_action_declares(self) -> None:
        for name in self.WORKFLOW_FILES:
            for way, step in self.token_steps(name).items():
                with self.subTest(workflow=name, way=way):
                    unknown = {k for k in with_keys(step) if k not in APP_TOKEN_INPUTS and not k.startswith("permission-")}
                    self.assertEqual(unknown, set())
                    self.assertIn("private-key: ${{ secrets.RENOVATE_APP_PRIVATE_KEY }}", step)

    def test_no_token_step_names_an_owner_or_repositories(self) -> None:
        # With `owner` and no (or an empty) `repositories` the pinned action creates a token for ALL repositories of
        # the owner (lib/main.js, "Creating token for all repositories owned by ..."), and the event object of a
        # `schedule` run is not reliably filled, so `repositories: ${{ github.event.repository.name }}` can be empty
        # (N8). Without both inputs the action takes GITHUB_REPOSITORY, which is always set.
        seen = 0
        for path in sorted(WORKFLOWS.glob("*.yml")):
            text = path.read_text()
            for step in re.split(r"\n      - ", text):
                if "actions/create-github-app-token@" not in step:
                    continue
                seen += 1
                with self.subTest(workflow=path.name):
                    self.assertTrue({"owner", "repositories", "enterprise"}.isdisjoint(with_keys(step)), step)
                    self.assertNotIn("github.event.repository", step)
        self.assertGreaterEqual(seen, 2)

    def test_the_mode_prefers_the_client_id_and_needs_the_key(self) -> None:
        for name in self.WORKFLOW_FILES:
            blocks = [b for b in run_blocks((WORKFLOWS / name).read_text()) if "mode=" in b]
            with self.subTest(workflow=name):
                self.assertEqual(len(blocks), 1)
                self.assertIn('if [ -n "$APP_KEY" ]; then', blocks[0])
                self.assertIn('if [ -n "$CLIENT_ID" ]; then mode=client; elif [ -n "$APP_ID" ]; then mode=legacy; fi', blocks[0])
                self.assertIn('echo "mode=$mode" >> "$GITHUB_OUTPUT"', blocks[0])

    def test_renovate_takes_the_token_of_whichever_step_ran(self) -> None:
        text = (WORKFLOWS / "renovate.yml").read_text()
        self.assertIn("token: ${{ steps.token.outputs.token || steps.token-legacy.outputs.token }}", text)
        self.assertIn("CLIENT_ID: ${{ vars.RENOVATE_APP_CLIENT_ID }}", text)

    def test_renovate_does_not_open_npm_to_remote_tarballs(self) -> None:
        # `npm_config_allow_remote=all` made npm 12 write a lockfile for #227, and that lockfile lacks a required
        # dependency of semantic-release (review on #274, I2).
        text = (WORKFLOWS / "renovate.yml").read_text()
        self.assertNotIn("allow_remote", "\n".join(code_lines(text)))
        self.assertNotIn("allow-remote", "\n".join(code_lines(text)))
        self.assertNotIn("RENOVATE_CUSTOM_ENV_VARIABLES", "\n".join(code_lines(text)))


class NoUnlockedToolTest(unittest.TestCase):
    """A tool a workflow runs comes from a lockfile, never from a download at run time."""

    def test_no_workflow_fetches_a_package_with_npx(self) -> None:
        fetch = re.compile(r"\b(npx\b.*\s(--yes|-y|--package|-p)\b|npm (exec|x)\b.*\s(--yes|-y|--package)\b)")
        for path in sorted(WORKFLOWS.glob("*.yml")):
            with self.subTest(workflow=path.name):
                lines = [line for line in code_lines(path.read_text()) if fetch.search(line)]
                self.assertEqual(lines, [])

    def test_the_licence_checker_is_installed_from_its_lockfile(self) -> None:
        commands = code_lines((WORKFLOWS / "licence-gate.yml").read_text())
        self.assertIn("run: npm --prefix .github/licence-tools ci --ignore-scripts --no-audit --no-fund", commands)
        self.assertTrue(any(c.startswith(".github/licence-tools/node_modules/.bin/license-checker-rseidelsohn ") for c in commands))


class ToolingAdvisoriesTest(unittest.TestCase):
    """The licence checker, the release tools and the website have their own lockfiles; the gate audits them like the application."""

    PROJECTS = (".github/licence-tools", ".github/release-tools", "website")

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

    def test_the_release_tools_lock_holds_no_pre_release_of_semantic_release(self) -> None:
        # npm (12.2.3) cannot move the lockfile from the beta plugins (peer `semantic-release`) to the stable
        # ones (peer `@semantic-release/core`): an incremental update then drops `commit-analyzer` (#227).
        lock = json.loads((ROOT / ".github" / "release-tools" / "package-lock.json").read_text())
        pre_releases = {
            path: entry["version"]
            for path, entry in lock["packages"].items()
            if "node_modules/@semantic-release/" in path and "-" in entry.get("version", "")
        }
        self.assertEqual(pre_releases, {})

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


class RenovateWebsiteCommitTypeTest(unittest.TestCase):
    def test_a_website_update_does_not_release_the_application(self) -> None:
        # config:recommended titles updates of `dependencies` `fix(deps)`; a `fix` releases a patch of the image,
        # which the website is not part of (#198).
        rules = json.loads((ROOT / "renovate.json").read_text())["packageRules"]
        website = [r for r in rules if r.get("matchFileNames") == ["website/package.json"] and r.get("groupName") == "website"]
        self.assertEqual(len(website), 1)
        self.assertEqual(website[0].get("semanticCommitType"), "chore")


class RenovateNpmLockfileTest(unittest.TestCase):
    def test_npm_install_runs_a_second_time(self) -> None:
        # Before `npm install`, Renovate deletes the lock entries of the packages it updates. One run of npm 11 or 12
        # then drops a package whose peer points at them (@semantic-release/github in #227, commit-analyzer before);
        # a second run adds it again.
        config = json.loads((ROOT / "renovate.json").read_text())
        self.assertIn("npmInstallTwice", config.get("postUpdateOptions", []))


class RenovateVitePlusGroupTest(unittest.TestCase):
    def test_a_security_update_stays_in_the_vite_plus_group(self) -> None:
        # Renovate clears `groupName` for a security update, so vite-plus came without vite and vitest (#302).
        config = json.loads((ROOT / "renovate.json").read_text())
        group = next(r for r in config["packageRules"] if r.get("groupName") == "vite-plus")
        template = config["vulnerabilityAlerts"].get("groupName", "")
        # The core package is only installed as the alias `vite`; an alert names it by that.
        names = set(group["matchPackageNames"]) - {"@voidzero-dev/vite-plus-core"}
        self.assertEqual(set(re.findall(r'\(equals depName "([^"]+)"\)', template)), names)
        # Every other package keeps the branch name Renovate gives a security update.
        self.assertIn("}}vite-plus{{else}}{{{datasource}}}-{{{depNameSanitized}}}-vulnerability{{/if}}", template)


# A `gh` that answers the calls of pr-metadata.yml from a state file and writes into it.
FAKE_GH = """#!/usr/bin/env python3
import json, os, sys
path = os.environ["FAKE_GH_STATE"]
state = json.load(open(path))
args = sys.argv[1:]
url = next(a for a in args if a.startswith("repos/"))
if "/contents/" in url:
    print(open(os.environ["LABEL_FILE"]).read())
elif "/milestones" in url:
    print("\\n".join(f"{number}\\t{title}" for number, title in state["milestones"]))
elif "PATCH" in args:
    number = int(next(a for a in args if a.startswith("milestone=")).split("=")[1])
    state["milestone"] = dict(state["milestones"])[number]
elif "POST" in args:
    state["labels"] += json.load(sys.stdin)["labels"]
else:
    title = state["milestone"]
    print(json.dumps({"milestone": {"title": title} if title else None, "labels": [{"name": n} for n in state["labels"]]}))
json.dump(state, open(path, "w"))
"""


class PrMetadataMilestoneTest(unittest.TestCase):
    """Runs the script of pr-metadata.yml against a fake `gh`; needs bash and jq."""

    MINORS = ((1, "0.2.0"), (2, "0.1.0"))

    def run_check(self, title: str, head: str, milestones=MINORS, writable: str = "true", labels: tuple[str, ...] = ()) -> tuple[int, str | None]:
        text = (WORKFLOWS / "pr-metadata.yml").read_text()
        script = next(b for b in run_blocks(text) if "final=$(" in b)
        with tempfile.TemporaryDirectory() as tmp:
            gh = Path(tmp) / "gh"
            gh.write_text(FAKE_GH)
            gh.chmod(0o755)
            state = Path(tmp) / "state.json"
            state.write_text(json.dumps({"milestones": list(milestones), "milestone": "", "labels": list(labels)}))
            env = {
                "PATH": f"{tmp}{os.pathsep}{os.environ['PATH']}",
                "FAKE_GH_STATE": str(state),
                "LABEL_FILE": str(ROOT / ".github" / "labels.yml"),
                "REPO": "owner/repo",
                "PR": "1",
                "TITLE": title,
                "BODY": "",
                "BASE_REF": "main",
                "HEAD_REF": head,
                "AUTHOR": "app",
                "WRITABLE": writable,
                "GITHUB_STEP_SUMMARY": str(Path(tmp) / "summary.md"),
            }
            done = subprocess.run(["bash", "-c", script], env=env, capture_output=True, text=True, check=False)
            return done.returncode, json.loads(state.read_text())["milestone"] or None

    def test_a_renovate_fix_takes_the_lowest_minor_milestone_when_no_patch_milestone_is_open(self) -> None:
        self.assertEqual(self.run_check("fix(deps): update dependency x", "renovate/main-x"), (0, "0.1.0"))

    def test_an_open_patch_milestone_still_wins(self) -> None:
        milestones = (*self.MINORS, (3, "0.1.x"))
        self.assertEqual(self.run_check("fix(deps): update dependency x", "renovate/main-x", milestones), (0, "0.1.x"))

    def test_several_patch_milestones_are_left_to_a_person(self) -> None:
        milestones = (*self.MINORS, (3, "0.1.x"), (4, "0.2.x"))
        self.assertEqual(self.run_check("fix(deps): update dependency x", "renovate/main-x", milestones), (1, None))

    def test_a_fix_of_a_person_without_an_issue_is_left_to_a_person(self) -> None:
        self.assertEqual(self.run_check("fix: x", "fix/x"), (1, None))

    def test_a_label_the_label_file_does_not_list_fails_the_check(self) -> None:
        for label in ("type:ci", "bug", "enhancement"):
            with self.subTest(label):
                self.assertEqual(self.run_check("ci: x", "ci/x", labels=(label,))[0], 1)

    def test_listed_labels_pass_the_check(self) -> None:
        self.assertEqual(self.run_check("ci: x", "ci/x", labels=("type:chore", "area:ci", "status:released"))[0], 0)

    def test_a_fork_cannot_use_the_branch_name(self) -> None:
        code, milestone = self.run_check("fix(deps): x", "renovate/main-x", writable="false")
        self.assertEqual((code, milestone), (1, None))


class LabelFileTest(unittest.TestCase):
    """#12: the labels sync deletes every label that labels.yml does not list."""

    def listed(self) -> set[str]:
        return set(re.findall(r'^- name: "(.*)"$', (ROOT / ".github" / "labels.yml").read_text(), re.M))

    def test_every_label_the_automation_names_is_listed(self) -> None:
        named: set[str] = set()
        for form in (ROOT / ".github" / "ISSUE_TEMPLATE").glob("*.yml"):
            block = re.search(r'(?m)^labels:\n((?:  - .*\n)+)', form.read_text())
            if block:
                named.update(re.findall(r'"([^"]+)"', block.group(1)))
        for match in re.findall(r'"(?:add)?[Ll]abels": \[([^\]]*)\]', (ROOT / "renovate.json").read_text()):
            named.update(re.findall(r'"([^"]+)"', match))
        for match in re.findall(r'"(?:labels|releasedLabels)": \[([^\]]*)\]', (ROOT / ".releaserc.json").read_text()):
            named.update(re.findall(r'"([^"]+)"', match))
        for match in re.findall(r'(?m)^    labels: \[(.*)\]$', (ROOT / ".github" / "dependabot.yml").read_text()):
            named.update(name.strip() for name in match.split(","))
        for workflow in WORKFLOWS.glob("*.yml"):
            named.update(re.findall(r'--label ([a-z][a-z:-]*)', workflow.read_text()))
        # One of each source, so that a pattern that stops matching is noticed.
        self.assertLessEqual({"type:feature", "type:security", "php", "status:released", "github-actions"}, named)
        self.assertEqual(named - self.listed(), set())


if __name__ == "__main__":
    unittest.main()
