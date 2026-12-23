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
import re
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


# The inputs of actions/create-github-app-token at the pinned commit (its action.yml, read for #129):
# `app-id` is deprecated in favour of `client-id`; main.js reads `client-id` first and falls back to `app-id`.
# `owner`, `repositories` and `enterprise` are declared too but must stay unused here (test_no_token_step_names_an_owner_or_repositories).
APP_TOKEN_INPUTS = {"client-id", "app-id", "private-key", "owner", "repositories", "enterprise", "skip-token-revoke", "github-api-url"}
APP_TOKEN_PIN = "actions/create-github-app-token@f418cff399f7aef4c2f0ad47e25ca7a6abbdd6fc"


def with_keys(step: str) -> set[str]:
    block = step.split("\n        with:\n", 1)
    if len(block) < 2:
        return set()
    return set(re.findall(r"^          ([a-z][a-z-]*):", block[1].split("\n        env:")[0], re.M))


class RenovateAppCredentialsTest(unittest.TestCase):
    """#129: the client ID is a repository variable; the app ID keeps working while the variable is empty."""

    WORKFLOW_FILES = ("renovate.yml", "renovate-notices.yml")

    def token_steps(self, name: str) -> dict[str, str]:
        text = (WORKFLOWS / name).read_text()
        found: dict[str, str] = {}
        for job in re.findall(r"^  ([a-z][a-z-]*):$", text.split("\njobs:\n", 1)[1], re.M):
            for step in steps_of(text, job):
                if APP_TOKEN_PIN in step:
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

    def test_the_token_of_the_notices_job_can_only_write_contents(self) -> None:
        text = (WORKFLOWS / "renovate-notices.yml").read_text()
        for step in text.split("\n      - "):
            if "actions/create-github-app-token@" in step:
                self.assertEqual({k for k in with_keys(step) if k.startswith("permission-")}, {"permission-contents", "permission-metadata"})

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
        # dependency of semantic-release (review on #274, I2). The npm 12 error EALLOWREMOTE for the release tools
        # is a hand step instead (CONTRIBUTING.md, "The release tools lockfile").
        text = (WORKFLOWS / "renovate.yml").read_text()
        self.assertNotIn("allow_remote", "\n".join(code_lines(text)))
        self.assertNotIn("allow-remote", "\n".join(code_lines(text)))
        self.assertNotIn("RENOVATE_CUSTOM_ENV_VARIABLES", "\n".join(code_lines(text)))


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


class CiPrivacyScanTest(unittest.TestCase):
    """#136 L8: the scan reads the tests of the privacy scan too (their examples are built at run time)."""

    def test_no_test_file_is_exempt_from_the_repository_scan(self) -> None:
        text = (WORKFLOWS / "ci.yml").read_text()
        exempt = text[text.index("          exempt=(") :].split(")\n", 1)[0]
        self.assertNotIn("scripts/test_", exempt)
        self.assertIn(":!scripts/privacy_scan.py", exempt)


if __name__ == "__main__":
    unittest.main()
