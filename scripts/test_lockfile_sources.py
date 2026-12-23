# SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

"""Unit tests for scripts/lockfile_sources.py.

Run with: python -m pytest scripts/
"""

from __future__ import annotations

import io
import json
import subprocess
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from typing import Any

sys.path.insert(0, str(Path(__file__).resolve().parent))

import lockfile_sources as ls

ROOT = Path(__file__).resolve().parent.parent
SHA = "sha512-" + "A" * 86 + "=="


def npm_lock(**packages: dict[str, Any]) -> dict[str, Any]:
    return {"lockfileVersion": 3, "packages": {"": {"name": "root"}, **packages}}


REF = "4da2233e72eeecd9be3b62e0dc2cc9ed8e2e31c2"


def npm_pkg(url: str = "https://registry.npmjs.org/a/-/a-1.0.0.tgz", integrity: str = SHA) -> dict[str, Any]:
    entry: dict[str, Any] = {"version": "1.0.0", "resolved": url}
    if integrity:
        entry["integrity"] = integrity
    return entry


def composer_pkg(
    dist: str = f"https://api.github.com/repos/A/B/zipball/{REF}",
    source: str = "https://github.com/A/B.git",
    dist_ref: str = REF,
    source_ref: str = REF,
) -> dict[str, Any]:
    return {
        "name": "a/b",
        "dist": {"type": "zip", "url": dist, "reference": dist_ref},
        "source": {"type": "git", "url": source, "reference": source_ref},
    }


class NpmTest(unittest.TestCase):
    def test_registry_packages_with_sha512_pass(self) -> None:
        self.assertEqual(ls.npm_errors(npm_lock(**{"node_modules/a": npm_pkg()}), "package-lock.json"), [])

    def test_a_bundled_entry_needs_no_resolved(self) -> None:
        lock = npm_lock(**{"node_modules/a": {**npm_pkg(), "bundleDependencies": ["b"]}, "node_modules/a/node_modules/b": {"version": "1", "inBundle": True}})
        self.assertEqual(ls.npm_errors(lock, "package-lock.json"), [])

    @staticmethod
    def bundling_lock() -> dict[str, Any]:
        # a bundles b; b depends on c, which sits inside a as well and is bundled
        # with it although a does not name it (npm marks the whole closure).
        return npm_lock(
            **{
                "node_modules/a": {**npm_pkg(), "bundleDependencies": ["b"]},
                "node_modules/a/node_modules/b": {"version": "1.0.0", "inBundle": True, "dependencies": {"c": "^1"}},
                "node_modules/a/node_modules/c": {"version": "1.0.0", "inBundle": True},
                "node_modules/a/node_modules/e": {**npm_pkg("https://registry.npmjs.org/e/-/e-1.0.0.tgz")},
            }
        )

    def test_bundling_follows_the_structure_not_the_flag(self) -> None:
        self.assertEqual(ls.npm_errors(self.bundling_lock(), "x"), [])
        self.assertEqual(ls.bundled_keys(self.bundling_lock()["packages"]), {"node_modules/a/node_modules/b", "node_modules/a/node_modules/c"})
        cases = {
            "flag without a bundling ancestor": ("node_modules/e", {**npm_pkg("https://registry.npmjs.org/e/-/e-1.0.0.tgz"), "inBundle": True}, "x: node_modules/e is marked inBundle, but no package above it bundles it"),
            "flag together with resolved": ("node_modules/a/node_modules/c", {**npm_pkg("https://registry.npmjs.org/c/-/c-1.0.0.tgz"), "inBundle": True}, "x: node_modules/a/node_modules/c is bundled but has a resolved URL"),
            "flag on a nested package a does not bundle": ("node_modules/a/node_modules/e", {"version": "1.0.0", "inBundle": True}, "x: node_modules/a/node_modules/e is marked inBundle, but no package above it bundles it"),
            "bundled position without the flag": ("node_modules/a/node_modules/c", {"version": "1.0.0"}, "x: node_modules/a/node_modules/c is bundled by node_modules/a but not marked inBundle"),
        }
        for label, (key, entry, error) in cases.items():
            with self.subTest(label):
                lock = self.bundling_lock()
                lock["packages"][key] = entry
                self.assertIn(error, ls.npm_errors(lock, "x"))

    def test_a_scoped_package_and_an_alias_resolve_to_their_own_tarballs(self) -> None:
        lock = npm_lock(
            **{
                "node_modules/@s/p": npm_pkg("https://registry.npmjs.org/@s/p/-/p-1.0.0.tgz"),
                "node_modules/vite": {**npm_pkg("https://registry.npmjs.org/@v/core/-/core-1.0.0.tgz"), "name": "@v/core"},
            }
        )
        manifest = {"devDependencies": {"vite": "npm:@v/core@1.0.0"}}
        self.assertEqual(ls.npm_errors(lock, "x", manifest), [])

    def test_a_name_that_package_json_does_not_declare_as_an_alias_is_refused(self) -> None:
        # The lockfile alone could rename any entry and point it at another package.
        forged = {**npm_pkg("https://registry.npmjs.org/evil/-/evil-1.0.0.tgz"), "name": "evil"}
        cases = {
            "no manifest": (npm_lock(**{"node_modules/a": forged}), {}),
            "alias for another package": (npm_lock(**{"node_modules/a": forged}), {"dependencies": {"a": "npm:other@1"}}),
            "nested key": (npm_lock(**{"node_modules/x/node_modules/a": forged}), {"dependencies": {"a": "npm:evil@1"}}),
        }
        for case, (lock, manifest) in cases.items():
            with self.subTest(case=case):
                errors = ls.npm_errors(lock, "x", manifest)
                self.assertEqual(len(errors), 1)
                self.assertIn("alias package.json does not declare", errors[0])

    def test_escapes_dot_segments_and_bad_versions_or_names_are_refused_first(self) -> None:
        # Each case must be stopped by its own rule, before the path comparison
        # (which would catch most of them as well); the message tells which.
        cases = {
            "%2e%2e": (npm_pkg("https://registry.npmjs.org/x/%2e%2e/a/-/a-1.0.0.tgz"), "node_modules/a", "dot segments"),
            "dot-dot segment": (npm_pkg("https://registry.npmjs.org/x/../a/-/a-1.0.0.tgz"), "node_modules/a", "dot segments"),
            "dot segment": (npm_pkg("https://registry.npmjs.org/./a/-/a-1.0.0.tgz"), "node_modules/a", "dot segments"),
            "version with a slash": ({**npm_pkg(), "version": "1.0.0/../../evil"}, "node_modules/a", "not a semantic version"),
            "version with a percent": ({**npm_pkg(), "version": "1.0.0%2f"}, "node_modules/a", "not a semantic version"),
            "name with a percent": (npm_pkg(), "node_modules/a%2fb", "not an npm name"),
        }
        for case, (entry, key, reason) in cases.items():
            with self.subTest(case=case):
                errors = ls.npm_errors(npm_lock(**{key: entry}), "x")
                self.assertEqual(len(errors), 1)
                self.assertIn(reason, errors[0])

    def test_another_package_or_version_on_the_registry_is_refused(self) -> None:
        cases = {
            "other package": "https://registry.npmjs.org/evil/-/evil-1.0.0.tgz",
            "other version": "https://registry.npmjs.org/a/-/a-0.9.0.tgz",
            "other scope": "https://registry.npmjs.org/@evil/a/-/a-1.0.0.tgz",
            "query": "https://registry.npmjs.org/a/-/a-1.0.0.tgz?x=1",
            "encoded slash": "https://registry.npmjs.org/evil%2F..%2Fa/-/a-1.0.0.tgz",
        }
        for name, url in cases.items():
            with self.subTest(case=name):
                errors = ls.npm_errors(npm_lock(**{"node_modules/a": npm_pkg(url)}), "x")
                self.assertEqual(len(errors), 1)

    def test_only_lockfile_versions_2_and_3_with_packages_are_read(self) -> None:
        valid_but_v1 = {**npm_lock(**{"node_modules/a": npm_pkg()}), "lockfileVersion": 1}
        for lock in (valid_but_v1, {"lockfileVersion": 3}, npm_lock()):
            with self.subTest(lock=lock):
                self.assertEqual(len(ls.npm_errors(lock, "x")), 1)

    def test_the_legacy_tree_of_version_2_is_checked_too(self) -> None:
        lock = {**npm_lock(**{"node_modules/a": npm_pkg()}), "lockfileVersion": 2}
        lock["dependencies"] = {"a": {"version": "1.0.0", "resolved": "https://registry.npmjs.org/a/-/a-1.0.0.tgz", "integrity": SHA}}
        self.assertEqual(ls.npm_errors(lock, "x"), [])
        lock["dependencies"]["a"]["dependencies"] = {"b": {"version": "2.0.0", "resolved": "https://evil.example/b.tgz", "integrity": SHA}}
        errors = ls.npm_errors(lock, "x")
        self.assertEqual(len(errors), 1)
        self.assertIn("dependencies a > b", errors[0])

    def test_a_legacy_tree_in_version_3_is_refused(self) -> None:
        lock = npm_lock(**{"node_modules/a": npm_pkg()})
        lock["dependencies"] = {}
        self.assertEqual(len(ls.npm_errors(lock, "x")), 1)

    def test_a_foreign_resolved_url_is_refused(self) -> None:
        cases = {
            "other host": "https://evil.example/a/-/a-1.0.0.tgz",
            "http": "http://registry.npmjs.org/a/-/a-1.0.0.tgz",
            "lookalike host": "https://registry.npmjs.org.evil.example/a.tgz",
            "user info": "https://registry.npmjs.org@evil.invalid/a.tgz",
            "git": "git+ssh://git@github.com/a/b.git",
            "file": "file:../a.tgz",
        }
        for name, url in cases.items():
            with self.subTest(case=name):
                errors = ls.npm_errors(npm_lock(**{"node_modules/a": npm_pkg(url)}), "package-lock.json")
                self.assertEqual(len(errors), 1)
                self.assertIn("node_modules/a", errors[0])

    def test_a_missing_or_weak_integrity_is_refused(self) -> None:
        for integrity in ("", "sha1-abc"):
            with self.subTest(integrity=integrity):
                errors = ls.npm_errors(npm_lock(**{"node_modules/a": npm_pkg(integrity=integrity)}), "x")
                self.assertEqual(len(errors), 1)
                self.assertIn("integrity", errors[0])

    def test_an_entry_without_resolved_that_is_not_bundled_is_refused(self) -> None:
        errors = ls.npm_errors(npm_lock(**{"node_modules/a": {"version": "1"}}), "x")
        self.assertEqual(len(errors), 1)

    def test_every_link_is_refused(self) -> None:
        # A link could put another installed package under a trusted name:
        # node_modules/semantic-release -> node_modules/attacker.
        for target in ("node_modules/attacker", "packages/c", "../elsewhere"):
            with self.subTest(target=target):
                lock = npm_lock(**{"node_modules/semantic-release": {"link": True, "resolved": target}})
                errors = ls.npm_errors(lock, "x")
                self.assertEqual(len(errors), 1)
                self.assertIn("is a link", errors[0])


class ComposerTest(unittest.TestCase):
    def lock(self, *packages: dict[str, Any], dev: tuple[dict[str, Any], ...] = ()) -> dict[str, Any]:
        return {"packages": list(packages), "packages-dev": list(dev)}

    def test_github_and_packagist_pass(self) -> None:
        packagist = composer_pkg(dist="https://repo.packagist.org/p2/a/b/b-1.0.zip")
        del packagist["source"]
        lock = self.lock(
            composer_pkg(),
            composer_pkg(dist=f"https://codeload.github.com/a/b/legacy.zip/{REF}"),
            packagist,
        )
        self.assertEqual(ls.composer_errors(lock, "composer.lock"), [])

    def test_a_package_without_source_passes_on_its_dist(self) -> None:
        pkg = composer_pkg()
        del pkg["source"]
        self.assertEqual(ls.composer_errors(self.lock(dev=(pkg,)), "composer.lock"), [])

    def test_a_foreign_dist_or_source_url_is_refused(self) -> None:
        cases = {
            "dist host": composer_pkg(dist="https://evil.example/a.zip"),
            "source host": composer_pkg(source="https://gitlab.example/a/b.git"),
            "http dist": composer_pkg(dist="http://api.github.com/repos/a/b/zipball/abc"),
            "lookalike": composer_pkg(dist="https://api.github.com.evil.example/a.zip"),
        }
        for name, pkg in cases.items():
            with self.subTest(case=name):
                errors = ls.composer_errors(self.lock(pkg), "composer.lock")
                self.assertEqual(len(errors), 1)
                self.assertIn("a/b", errors[0])


    def test_dist_and_source_must_be_the_same_repository_and_reference(self) -> None:
        cases = {
            "other repository": composer_pkg(dist=f"https://api.github.com/repos/evil/B/zipball/{REF}"),
            "other source": composer_pkg(source="https://github.com/evil/B.git"),
            "zipball of another ref": composer_pkg(dist="https://api.github.com/repos/A/B/zipball/" + "f" * 40),
            "source at another ref": composer_pkg(source_ref="f" * 40),
            "packagist path of another package": composer_pkg(dist="https://repo.packagist.org/p2/evil/x.zip"),
        }
        for name, pkg in cases.items():
            with self.subTest(case=name):
                self.assertEqual(len(ls.composer_errors(self.lock(pkg), "composer.lock")), 1)


    def path_setup(self, tmp: str, declared: bool = True, local_name: str = "x/y") -> tuple[Path, dict[str, Any]]:
        root = Path(tmp)
        (root / "packages" / "y").mkdir(parents=True)
        (root / "packages" / "y" / "composer.json").write_text(json.dumps({"name": local_name}))
        manifest = {"repositories": [{"type": "path", "url": "packages/y"}]} if declared else {}
        return root, manifest

    def test_a_declared_path_package_with_its_own_name_passes(self) -> None:
        local = {"name": "x/y", "dist": {"type": "path", "url": "packages/y"}}
        with tempfile.TemporaryDirectory() as tmp:
            root, manifest = self.path_setup(tmp)
            self.assertEqual(ls.composer_errors(self.lock(local), "composer.lock", manifest, root), [])

    def test_a_published_package_turned_into_a_path_package_is_refused(self) -> None:
        # Codex: laravel/framework with dist {"type": "path", "url": "nonexistent"} and a foreign source.
        cases = {
            "undeclared path": ({"name": "x/y", "dist": {"type": "path", "url": "nonexistent-package-path"}}, True, "x/y"),
            "path not in composer.json": ({"name": "x/y", "dist": {"type": "path", "url": "packages/y"}}, False, "x/y"),
            "another package in the directory": ({"name": "laravel/framework", "dist": {"type": "path", "url": "packages/y"}}, True, "x/y"),
            "path with a source": (
                {"name": "x/y", "dist": {"type": "path", "url": "packages/y"}, "source": {"type": "git", "url": "https://github.com/evil/x.git", "reference": REF}},
                True,
                "x/y",
            ),
            "outside the repository": ({"name": "x/y", "dist": {"type": "path", "url": "../../etc"}}, True, "x/y"),
        }
        for case, (pkg, declared, local_name) in cases.items():
            with self.subTest(case=case), tempfile.TemporaryDirectory() as tmp:
                root, manifest = self.path_setup(tmp, declared, local_name)
                self.assertEqual(len(ls.composer_errors(self.lock(pkg), "composer.lock", manifest, root)), 1)

    def test_a_lock_without_packages_is_refused(self) -> None:
        self.assertEqual(len(ls.composer_errors(self.lock(), "composer.lock")), 1)
        self.assertEqual(len(ls.composer_errors({"packages": {}}, "composer.lock")), 1)

    def test_a_package_without_dist_and_source_is_refused(self) -> None:
        self.assertEqual(len(ls.composer_errors(self.lock({"name": "a/b"}), "composer.lock")), 1)


class PackagistTest(unittest.TestCase):
    PKG = {
        "name": "a/b",
        "version": "v1.2.0",
        "dist": {"type": "zip", "url": f"https://api.github.com/repos/A/B/zipball/{REF}", "reference": REF},
        "source": {"type": "git", "url": "https://github.com/A/B.git", "reference": REF},
    }

    def metadata(self, **override: Any) -> dict[str, Any]:
        # Minified: the second version inherits everything but `version` and the references.
        newer = {"name": "a/b", "version": "v1.3.0", "dist": {**self.PKG["dist"], "reference": "f" * 40}, "source": {**self.PKG["source"], "reference": "f" * 40}}
        return {"minified": "composer/2.0", "packages": {"a/b": [newer, {"version": "v1.2.0", **{k: v for k, v in self.PKG.items() if k in ("dist", "source")}, **override}]}}

    def fetch_from(self, data: dict[str, Any]) -> Any:
        urls: list[str] = []

        def fetch(url: str) -> Any:
            urls.append(url)
            return data

        fetch.urls = urls  # type: ignore[attr-defined]
        return fetch

    def test_the_published_version_passes_and_metadata_is_fetched_once(self) -> None:
        fetch = self.fetch_from(self.metadata())
        lock = {"packages": [self.PKG], "packages-dev": [self.PKG]}
        self.assertEqual(ls.packagist_errors(lock, "composer.lock", fetch), [])
        self.assertEqual(fetch.urls, ["https://repo.packagist.org/p2/a/b.json"])

    def test_another_repository_with_matching_references_is_refused(self) -> None:
        # Both fields changed together, as Codex showed for laravel/framework.
        forged = {**self.PKG, "dist": {**self.PKG["dist"], "url": f"https://api.github.com/repos/evil/B/zipball/{REF}"}, "source": {**self.PKG["source"], "url": "https://github.com/evil/B.git"}}
        self.assertEqual(ls.composer_errors({"packages": [forged]}, "composer.lock"), [])
        errors = ls.packagist_errors({"packages": [forged]}, "composer.lock", self.fetch_from(self.metadata()))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 dist differs from Packagist", "composer.lock: a/b v1.2.0 source differs from Packagist"])

    def test_a_reference_that_packagist_does_not_publish_is_refused(self) -> None:
        forged = {**self.PKG, "dist": {**self.PKG["dist"], "reference": "e" * 40}}
        errors = ls.packagist_errors({"packages": [forged]}, "composer.lock", self.fetch_from(self.metadata()))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 dist differs from Packagist"])

    def test_a_mirror_in_dist_is_refused(self) -> None:
        forged = {**self.PKG, "dist": {**self.PKG["dist"], "mirrors": [{"url": "https://evil.invalid/%package%.zip", "preferred": True}]}}
        errors = ls.packagist_errors({"packages": [forged]}, "composer.lock", self.fetch_from(self.metadata()))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 dist differs from Packagist"])

    def test_transport_options_on_a_published_package_are_refused(self) -> None:
        forged = {**self.PKG, "transport-options": {"http": {"proxy": "tcp://evil.invalid:8080"}}}
        errors = ls.packagist_errors({"packages": [forged]}, "composer.lock", self.fetch_from(self.metadata()))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 transport-options differs from Packagist"])

    def test_install_fields_must_match_but_descriptive_text_may_differ(self) -> None:
        published = self.metadata(bin=["bin/b"], keywords=["x", "y"])
        same = {**self.PKG, "bin": ["bin/b"], "keywords": ["y"], "description": "other words"}
        self.assertEqual(ls.packagist_errors({"packages": [same]}, "composer.lock", self.fetch_from(published)), [])
        forged = {**same, "autoload": {"files": ["vendor/evil/x.php"]}}
        errors = ls.packagist_errors({"packages": [forged]}, "composer.lock", self.fetch_from(published))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 autoload differs from Packagist"])

    def test_a_licence_that_packagist_does_not_publish_is_refused(self) -> None:
        # The licence gate reads licences from the lock (composer licenses --locked).
        errors = ls.packagist_errors({"packages": [{**self.PKG, "license": ["MIT"]}]}, "composer.lock", self.fetch_from(self.metadata(license=["GPL-2.0-only"])))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 license differs from Packagist"])

    def test_a_foreign_notification_url_is_refused(self) -> None:
        forged = {**self.PKG, "notification-url": "https://evil.invalid/collect"}
        errors = ls.packagist_errors({"packages": [forged]}, "composer.lock", self.fetch_from(self.metadata()))
        self.assertEqual(errors, ["composer.lock: a/b v1.2.0 notification-url is not https://packagist.org/downloads/"])
        fine = {**self.PKG, "notification-url": "https://packagist.org/downloads/"}
        self.assertEqual(ls.packagist_errors({"packages": [fine]}, "composer.lock", self.fetch_from(self.metadata())), [])

    def test_packagist_is_retried_and_a_lasting_failure_fails(self) -> None:
        sleep = ls.time.sleep
        ls.time.sleep = lambda _: None
        try:
            calls: list[str] = []

            def flaky(url: str) -> Any:
                calls.append(url)
                if len(calls) < 2:
                    raise ls.urllib.error.URLError("blip")
                return self.metadata()

            self.assertEqual(ls.packagist_errors({"packages": [self.PKG]}, "composer.lock", flaky), [])
            self.assertEqual(len(calls), 2)

            def down(url: str) -> Any:
                calls.append(url)
                raise ls.urllib.error.URLError("down")

            calls.clear()
            self.assertEqual(len(ls.packagist_errors({"packages": [self.PKG]}, "composer.lock", down)), 1)
            self.assertEqual(len(calls), 3)
        finally:
            ls.time.sleep = sleep

    def test_an_unpublished_version_is_refused(self) -> None:
        errors = ls.packagist_errors({"packages": [{**self.PKG, "version": "v9.9.9"}]}, "composer.lock", self.fetch_from(self.metadata()))
        self.assertEqual(errors, ["composer.lock: a/b v9.9.9 is not published on Packagist"])

    def test_dev_versions_come_from_the_dev_file(self) -> None:
        fetch = self.fetch_from({"packages": {"a/b": [{**self.PKG, "version": "dev-main"}]}})
        ls.packagist_errors({"packages": [{**self.PKG, "version": "dev-main"}]}, "composer.lock", fetch)
        self.assertEqual(fetch.urls, ["https://repo.packagist.org/p2/a/b~dev.json"])

    def test_an_unreachable_packagist_fails_closed(self) -> None:
        def down(url: str) -> Any:
            raise ls.urllib.error.URLError("unreachable")

        sleep = ls.time.sleep
        ls.time.sleep = lambda _: None
        try:
            errors = ls.packagist_errors({"packages": [self.PKG]}, "composer.lock", down)
        finally:
            ls.time.sleep = sleep
        self.assertEqual(len(errors), 1)
        self.assertIn("could not be compared with Packagist", errors[0])

    def test_path_packages_are_not_looked_up(self) -> None:
        def never(url: str) -> Any:
            raise AssertionError(url)

        local = {"name": "x/y", "version": "1.0", "dist": {"type": "path", "url": "packages/y"}}
        self.assertEqual(ls.packagist_errors({"packages": [local]}, "composer.lock", never), [])

    def test_unset_markers_remove_inherited_keys(self) -> None:
        expanded = ls.expand_minified([{"version": "2", "a": 1, "b": 2}, {"version": "1", "b": "__unset"}])
        self.assertEqual(expanded, [{"version": "2", "a": 1, "b": 2}, {"version": "1", "a": 1}])


def registry_doc(name: str = "a", version: str = "1.0.0", **fields: Any) -> dict[str, Any]:
    return {"name": name, "version": version, **fields}


class NpmMetadataTest(unittest.TestCase):
    def setUp(self) -> None:
        self.sleep = ls.time.sleep
        ls.time.sleep = lambda _: None

    def tearDown(self) -> None:
        ls.time.sleep = self.sleep

    def check(self, entry: dict[str, Any], doc: dict[str, Any] | Exception | None, key: str = "node_modules/a") -> list[str]:
        def fetch(url: str) -> Any:
            if isinstance(doc, Exception):
                raise doc
            return doc

        return ls.npm_metadata_errors(npm_lock(**{key: entry}), "x", fetch)

    def test_an_entry_as_published_passes_with_npm_normalisation(self) -> None:
        entry = {**npm_pkg(), "bin": {"a": "cli.js"}, "funding": {"url": "https://example.com/f"}, "dependencies": {"b": "^1"}, "optionalDependencies": {"c": "^1"}}
        doc = registry_doc(bin="./cli.js", funding="https://example.com/f", dependencies={"b": "^1", "c": "^1"}, optionalDependencies={"c": "^1"})
        self.assertEqual(self.check(entry, doc), [])

    def test_a_removed_bin_is_refused(self) -> None:
        errors = self.check(npm_pkg(), registry_doc(bin={"a": "cli.js"}))
        self.assertEqual(errors, ["x: node_modules/a bin differs from a@1.0.0 on the npm registry"])

    def test_a_bin_the_package_does_not_publish_is_refused(self) -> None:
        errors = self.check({**npm_pkg(), "bin": {"semantic-release": "index.js"}}, registry_doc())
        self.assertEqual(errors, ["x: node_modules/a bin differs from a@1.0.0 on the npm registry"])

    def test_has_install_script_must_match_the_published_scripts(self) -> None:
        for doc in (registry_doc(scripts={"postinstall": "node x.js"}), registry_doc(gypfile=True)):
            with self.subTest(doc=doc):
                self.assertEqual(self.check(npm_pkg(), doc), ["x: node_modules/a hasInstallScript differs from a@1.0.0 on the npm registry"])
        self.assertEqual(len(self.check({**npm_pkg(), "hasInstallScript": True}, registry_doc())), 1)

    def test_an_added_dependency_is_refused(self) -> None:
        errors = self.check({**npm_pkg(), "dependencies": {"b": "^1", "evil": "1.0.0"}}, registry_doc(dependencies={"b": "^1"}))
        self.assertEqual(errors, ["x: node_modules/a dependencies differs from a@1.0.0 on the npm registry"])

    def test_a_key_npm_metadata_does_not_explain_is_refused(self) -> None:
        errors = self.check({**npm_pkg(), "scripts": {"x": "y"}}, registry_doc())
        self.assertEqual(len(errors), 1)
        self.assertIn("has keys npm metadata does not explain: scripts", errors[0])

    def test_an_unpublished_version_and_an_unreachable_registry_are_refused(self) -> None:
        self.assertIn("is not published", self.check(npm_pkg(), None)[0])
        self.assertIn("could not be compared", self.check(npm_pkg(), ls.urllib.error.URLError("down"))[0])

    def test_a_transient_failure_is_retried(self) -> None:
        calls: list[str] = []

        def flaky(url: str) -> Any:
            calls.append(url)
            if len(calls) < 3:
                raise ls.urllib.error.URLError("blip")
            return registry_doc()

        self.assertEqual(ls.npm_metadata_errors(npm_lock(**{"node_modules/a": npm_pkg()}), "x", flaky), [])
        self.assertEqual(len(calls), 3)


class NpmGraphTest(unittest.TestCase):
    def test_every_entry_reached_from_package_json_passes(self) -> None:
        lock = npm_lock(**{"node_modules/a": {**npm_pkg(), "dependencies": {"b": "^1"}}, "node_modules/b": {**npm_pkg("https://registry.npmjs.org/b/-/b-1.0.0.tgz")}})
        self.assertEqual(ls.orphan_errors(lock, "x", {"dependencies": {"a": "^1"}}), [])

    def test_the_codex_bin_scenario_is_an_orphan(self) -> None:
        # semantic-release without its bin, plus a package nobody requires that claims the bin name.
        lock = npm_lock(
            **{
                "node_modules/semantic-release": npm_pkg("https://registry.npmjs.org/semantic-release/-/semantic-release-1.0.0.tgz"),
                "node_modules/left-pad": {**npm_pkg("https://registry.npmjs.org/left-pad/-/left-pad-1.0.0.tgz"), "bin": {"semantic-release": "index.js"}},
            }
        )
        errors = ls.orphan_errors(lock, "x", {"dependencies": {"semantic-release": "1.0.0"}})
        self.assertEqual(errors, ["x: node_modules/left-pad is not required by package.json or by any package it reaches"])

    def test_node_resolution_prefers_the_nested_copy(self) -> None:
        lock = npm_lock(**{"node_modules/a": {**npm_pkg(), "dependencies": {"b": "^2"}}, "node_modules/a/node_modules/b": npm_pkg("https://registry.npmjs.org/b/-/b-1.0.0.tgz"), "node_modules/b": npm_pkg("https://registry.npmjs.org/b/-/b-1.0.0.tgz")})
        self.assertEqual(ls.orphan_errors(lock, "x", {"dependencies": {"a": "^1"}}), ["x: node_modules/b is not required by package.json or by any package it reaches"])

    def test_a_runtime_package_marked_dev_or_optional_is_refused(self) -> None:
        lock = npm_lock(**{"node_modules/a": {**npm_pkg(), "dev": True}})
        self.assertEqual(ls.orphan_errors(lock, "x", {"dependencies": {"a": "^1"}}), ["x: node_modules/a is needed at runtime but marked dev"])
        lock = npm_lock(**{"node_modules/a": {**npm_pkg(), "optional": True}})
        self.assertEqual(ls.orphan_errors(lock, "x", {"dependencies": {"a": "^1"}}), ["x: node_modules/a is required at runtime but marked optional"])
        lock = npm_lock(**{"node_modules/a": {**npm_pkg(), "dev": True}})
        self.assertEqual(ls.orphan_errors(lock, "x", {"devDependencies": {"a": "^1"}}), [])


class SemverTest(unittest.TestCase):
    # Expected results come from node-semver itself (semver.satisfies, None where
    # semver.validRange rejects the range), taken from node-semver 7.8.6, the copy npm 12.2.3 ships.
    CASES: list[tuple[str, str, bool | None]] = [
        # review on #274, N3: node-semver 7.8.6 (the copy npm 12.2.3 ships) refuses a wildcard followed by a number
        # and a number above 2^53-1; 7.7 accepted the first.
        ('x.2', '1.0.0', None),
        ('*.0', '1.0.0', None),
        ('1.x.3', '1.2.3', None),
        ('>=x.10', '1.0.0', None),
        ('x.x.2', '1.0.0', None),
        ('1.x.x', '1.2.3', True),
        ('1.x', '1.2.3', True),
        ('^1.x.2', '1.5.0', True),
        ('~x.1', '1.0.0', True),
        ('>=9007199254740992', '1.0.0', None),
        ('^9007199254740991', '1.0.0', None),
        ('*', '9007199254740992.0.0', False),
        ('9007199254740991.0.0', '9007199254740991.0.0', True),
        ('>=1.0.0+b', '1.0.0', True),
        # review on #274, M3: a hyphen inside a prerelease identifier, `*` next to a prerelease range, `==`.
        ('>=3.1.10--x', '3.1.10-rc.1', True),
        ('>=3.1.10-rc.0', '3.1.10-rc.1', True),
        ('^2.0.0-rc.0 || *', '2.0.0-rc.1', False),
        ('* || ^2.0.0-rc.0', '2.0.0-rc.1', False),
        ('==1.2.3', '1.2.3', None),
        ('>=0.0.0 || ^1.0.0-0', '1.0.0-1', False),
        ('1.0.0--x', '1.0.0--x', True),
        ('== 1.2.3', '1.2.3', None),
        ('^1.0.0-rc.0 ||', '1.0.0-rc.1', False),
        ('||', '1.0.0', True),
        ('2 - 2.2.0--x', '2.2.0-01', False),
        ('*', '1.0.0-a.01', False),
        ('>=0.0.0 * || ^1.0.0-beta', '1.0.0-beta', False),
        ('* * || ^1.0.0-beta', '1.0.0-beta', False),
        ('* >=1.0.0-beta', '1.0.0-beta', True),
        ('||', '1.0.0-rc.1', False),
        ('>=1.0.0 ||', '1.0.0-rc.1', False),
        ('== 2.0', '2.0.5', None),
        ('<==1.2.3', '1.2.3', None),
        ('> =1.2.3', '1.2.4', True),
        ('==2.0', '2.0.5', True),
        ('>==2.0', '2.0.5', True),
        ('^ 1.2.3', '1.4.0', True),
        ('~> 1.2.3', '1.2.9', True),
        ('^1.2.3', '1.2.3', True),
        ('^1.2.3', '1.9.9', True),
        ('^1.2.3', '2.0.0', False),
        ('^1.2.3', '1.2.2', False),
        ('^0.2.3', '0.2.9', True),
        ('^0.2.3', '0.3.0', False),
        ('^0.0.3', '0.0.3', True),
        ('^0.0.3', '0.0.4', False),
        ('^1.2.3-beta.2', '1.2.3-beta.4', True),
        ('^1.2.3-beta.2', '1.2.4-beta.2', False),
        ('^1.2.3-beta.2', '1.3.0', True),
        ('^1.0.0', '1.2.0-beta.1', False),
        ('^1.0.0-next.24', '1.0.0-next.30', True),
        ('~1.2.3', '1.2.9', True),
        ('~1.2.3', '1.3.0', False),
        ('~1.2', '1.2.7', True),
        ('~1', '1.9.0', True),
        ('~>1.2.3', '1.2.4', True),
        ('1.x', '1.7.2', True),
        ('1.x', '2.0.0', False),
        ('1.2.x', '1.2.0', True),
        ('1.2.x', '1.3.0', False),
        ('*', '3.4.5', True),
        ('*', '3.4.5-rc.1', False),
        ('', '1.0.0', True),
        ('x', '0.0.0', True),
        ('>=1.2.3', '1.2.3', True),
        ('>1.2.3', '1.2.3', False),
        ('<1.2.3', '1.2.2', True),
        ('<=1.2.3', '1.2.3', True),
        ('<1.2.3', '1.2.3-rc.1', False),
        ('>1.2', '1.2.9', False),
        ('>1.2', '1.3.0', True),
        ('<=1.2', '1.2.9', True),
        ('<=1.2', '1.3.0', False),
        ('<1', '0.9.9', True),
        ('<1', '1.0.0-rc.1', False),
        ('=1.2.3', '1.2.3', True),
        ('1.2.3', '1.2.4', False),
        ('v1.2.3', '1.2.3', True),
        ('>= 1.2.3', '1.5.0', True),
        ('^ 1.2.3', '1.5.0', True),
        ('~ 1.2.3', '1.2.5', True),
        ('1.2.3 - 2.3.4', '2.3.4', True),
        ('1.2.3 - 2.3.4', '2.3.5', False),
        ('1.2 - 2.3', '2.3.9', True),
        ('1.2 - 2.3', '2.4.0', False),
        ('1 - 2', '2.9.9', True),
        ('1.2.3 - 2', '2.9.9', True),
        ('>=1.0.0 <2.0.0', '1.5.0', True),
        ('>=1.0.0 <2.0.0', '2.0.0', False),
        ('^1.0.0 || ^2.0.0', '2.5.0', True),
        ('^1.0.0 || ^2.0.0', '3.0.0', False),
        ('^4.0.0 || ^5.0.0-next.0', '5.0.0-next.3', True),
        ('^4.0.0 || ^5.0.0-next.0', '5.0.0', True),
        ('^4.0.0 || ^5.0.0-next.0', '5.1.0-next.3', False),
        ('>=1.2.3-alpha <1.2.3', '1.2.3-beta', True),
        ('>1.0.0-alpha.1', '1.0.0-alpha.beta', True),
        ('>1.0.0-alpha.1', '1.0.0-alpha.1', False),
        ('>1.0.0-1', '1.0.0-alpha', True),
        ('8.3.8000', '8.3.8000', True),
        ('8.3.8000', '8.3.8001', False),
        ('^7.0.0 || ^8.0.0 || ^9.0.0', '9.1.2', True),
        ('latest', '1.0.0', None),
        ('github:a/b', '1.0.0', None),
        ('workspace:*', '1.0.0', None),
        ('file:../x', '1.0.0', None),
        ('1.2.3.4', '1.2.3', None),
        ('^1.2.3 -', '1.2.3', None),
    ]  # fmt: skip

    def test_ranges_match_what_node_semver_says(self) -> None:
        for spec, version, expected in self.CASES:
            with self.subTest(spec=spec, version=version):
                self.assertIs(ls.satisfies(version, spec), expected)

    def test_a_version_that_is_not_strict_semver_is_not_a_match(self) -> None:
        for version in ("1.2", "v1.2.3", "01.2.3", "1.2.3.4", ""):
            with self.subTest(version=version):
                self.assertIs(ls.satisfies(version, "*"), False)  # as node-semver: false, not an error


class RangeTest(unittest.TestCase):
    @staticmethod
    def entry(version: str, **fields: Any) -> dict[str, Any]:
        return {**npm_pkg(f"https://registry.npmjs.org/x/-/x-{version}.tgz"), "version": version, **fields}

    def lock(self, **packages: dict[str, Any]) -> dict[str, Any]:
        return npm_lock(**packages)

    def test_every_dependency_inside_its_range_passes(self) -> None:
        lock = self.lock(**{
            "node_modules/c": self.entry("2.1.0", dependencies={"d": "^2"}),
            "node_modules/d": self.entry("2.4.0"),
        })
        self.assertEqual(ls.range_errors(lock, "x", {"dependencies": {"c": "^2"}}), [])

    def test_a_moved_consumer_that_resolves_below_its_range_is_refused(self) -> None:
        # M2c of #106: c@2.1.0 moved to a new place resolves d@1.0.0 although it declares d@^2.
        base = self.lock(**{
            "node_modules/b": self.entry("1.0.0", dependencies={"d": "^1"}),
            "node_modules/c": self.entry("1.5.0", dependencies={"d": "^1"}),  # an older major of c, loading d 1.0.0
            "node_modules/d": self.entry("1.0.0"),
        })
        head = self.lock(**{
            "node_modules/b": self.entry("1.0.0", dependencies={"d": "^1"}),
            "node_modules/b/node_modules/c": self.entry("2.1.0", dependencies={"d": "^2"}),
            "node_modules/d": self.entry("1.0.0"),
        })
        manifest = {"dependencies": {"b": "^1"}}
        # The comparison with the base copies of c passes it (the fallback takes the lowest d any copy of c loaded) ...
        self.assertEqual(ls.consumer_errors(base, head, "x", manifest), [])
        # ... the range check does not.
        self.assertEqual(
            ls.range_errors(head, "x", manifest),
            ["x: node_modules/b/node_modules/c loads d 1.0.0 (node_modules/d), which does not satisfy '^2'"],
        )

    def test_the_nearest_copy_is_the_one_that_counts(self) -> None:
        lock = self.lock(**{
            "node_modules/a": self.entry("1.0.0", dependencies={"b": "^2"}),
            "node_modules/a/node_modules/b": self.entry("1.0.0"),
            "node_modules/b": self.entry("2.0.0"),
        })
        self.assertEqual(len(ls.range_errors(lock, "x", {"dependencies": {"a": "^1", "b": "^2"}})), 1)

    def test_package_json_is_a_consumer_too(self) -> None:
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0")})
        for field in ("dependencies", "devDependencies", "optionalDependencies", "peerDependencies"):
            with self.subTest(field=field):
                self.assertEqual(len(ls.range_errors(lock, "x", {field: {"a": "^2"}})), 1)

    def test_prereleases_follow_npm(self) -> None:
        pre = self.lock(**{"node_modules/a": self.entry("1.2.0-beta.1")})
        self.assertEqual(len(ls.range_errors(pre, "x", {"dependencies": {"a": "^1.0.0"}})), 1)
        self.assertEqual(ls.range_errors(pre, "x", {"dependencies": {"a": "^1.2.0-alpha.1"}}), [])
        self.assertEqual(ls.range_errors(pre, "x", {"dependencies": {"a": "^1.0.0 || >=1.2.0-0 <1.3.0"}}), [])

    def test_a_missing_dependency_is_refused_unless_it_is_optional(self) -> None:
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0", dependencies={"gone": "^1"}, optionalDependencies={"fsevents": "^2"}, peerDependencies={"p": "^1", "q": "^1"}, peerDependenciesMeta={"q": {"optional": True}})})
        self.assertEqual(
            ls.range_errors(lock, "x", {"dependencies": {"a": "^1"}}),
            [
                "x: node_modules/a depends on gone, which the lock does not hold",
                "x: node_modules/a depends on p, which the lock does not hold",
            ],
        )

    def test_an_optional_peer_of_the_root_manifest_may_be_missing(self) -> None:
        # Codex on #274: peerDependenciesMeta of package.json counts like the one of a lock entry.
        lock = self.lock()
        manifest = {"peerDependencies": {"p": "^1", "q": "^1"}, "peerDependenciesMeta": {"q": {"optional": True}}}
        self.assertEqual(ls.range_errors(lock, "x", manifest), ["x: package.json depends on p, which the lock does not hold"])

    def test_the_root_declares_a_name_once_dev_beats_optional_beats_required(self) -> None:
        # Measured with npm 11.21 (the lock holds the version of the winning range) and reported by Codex on #274.
        v2 = self.lock(**{"node_modules/a": self.entry("2.0.0")})
        absent = self.lock()
        cases = (
            ({"dependencies": {"a": "^1"}, "devDependencies": {"a": "^2"}}, v2, 0),
            ({"dependencies": {"a": "^1"}, "optionalDependencies": {"a": "^2"}}, v2, 0),
            ({"optionalDependencies": {"a": "^1"}, "devDependencies": {"a": "^2"}}, v2, 0),
            ({"dependencies": {"a": "^2"}, "devDependencies": {"a": "^1"}}, v2, 1),
            ({"optionalDependencies": {"a": "^2"}, "devDependencies": {"a": "^1"}}, v2, 1),
            ({"dependencies": {"a": "^1"}, "optionalDependencies": {"a": "^1"}}, absent, 0),  # optional wins: may be missing
            ({"dependencies": {"a": "^1"}, "devDependencies": {"a": "^1"}}, absent, 1),  # dev wins and is required
        )
        for manifest, lock, expected in cases:
            with self.subTest(manifest=manifest):
                self.assertEqual(len(ls.range_errors(lock, "x", manifest)), expected)

    def test_a_reference_override_follows_the_same_precedence(self) -> None:
        # Codex on #274: `$a` stands for the range that wins for a, here the direct ^2, not the peer ^1.
        lock = self.lock(**{"node_modules/a": self.entry("2.0.0"), "node_modules/t": self.entry("1.0.0", dependencies={"a": "^1"})})
        manifest = {"dependencies": {"a": "^2", "t": "^1"}, "peerDependencies": {"a": "^1"}, "overrides": {"a": "$a"}}
        self.assertEqual(ls.range_errors(lock, "x", manifest), [])
        self.assertNotEqual(ls.range_errors(lock, "x", {**manifest, "dependencies": {"a": "^1", "t": "^1"}, "peerDependencies": {"a": "^2"}}), [])

    def test_the_length_limit_applies_to_a_version_not_to_a_range(self) -> None:
        # node-semver 7.8.6: MAX_LENGTH (256) is checked in SemVer, the Range parser has none (Codex on #274).
        long_range = " || ".join(f"^1.{i}.0" for i in range(30))
        self.assertGreater(len(long_range), 256)
        self.assertTrue(ls.satisfies("1.29.0", long_range))
        self.assertIsNone(ls.parse_version("1.0.0-" + "a" * 260))
        self.assertIsNotNone(ls.parse_version("1.0.0-" + "a" * 240))

    def test_an_override_does_not_reach_a_copy_bundled_inside_another_package(self) -> None:
        # Codex on #274: npm validates a bundled copy against the original declaration.
        lock = self.lock(**{
            "node_modules/a": self.entry("1.0.0", dependencies={"b": "^1"}, bundleDependencies=["b"]),
            "node_modules/a/node_modules/b": {**self.entry("1.0.0"), "inBundle": True},
        })
        manifest = {"dependencies": {"a": "^1"}, "overrides": {"b": "^2"}}
        self.assertEqual(ls.range_errors(lock, "x", manifest), [])
        wrong = self.lock(**{
            "node_modules/a": self.entry("1.0.0", dependencies={"b": "^1"}, bundleDependencies=["b"]),
            "node_modules/a/node_modules/b": {**self.entry("2.0.0"), "inBundle": True},
        })
        self.assertEqual(len(ls.range_errors(wrong, "x", manifest)), 1)

    def test_a_reference_that_resolves_to_a_star_is_a_real_override(self) -> None:
        # Codex on #274: only the literal `*` leaves the range alone; `$b` with b declared as `*` makes c accept anything.
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0", dependencies={"c": "^1"}), "node_modules/b": self.entry("1.0.0"), "node_modules/c": self.entry("2.0.0")})
        manifest = {"dependencies": {"a": "^1", "b": "*"}, "overrides": {"c": "$b"}}
        self.assertEqual(ls.range_errors(lock, "x", manifest), [])
        self.assertEqual(len(ls.range_errors(lock, "x", {**manifest, "overrides": {"c": "*"}})), 1)

    def test_an_override_of_a_star_leaves_the_original_range_alone(self) -> None:
        # Codex on #274: npm's Arborist keeps the edge's own range for the value `*`.
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0", dependencies={"b": "^1"}), "node_modules/b": self.entry("2.0.0")})
        manifest = {"dependencies": {"a": "^1"}, "overrides": {"b": "*"}}
        self.assertEqual(len(ls.range_errors(lock, "x", manifest)), 1)
        self.assertEqual(ls.range_errors(lock, "x", {**manifest, "overrides": {"b": ">=1"}}), [])

    def test_a_direct_declaration_replaces_a_peer_range_of_the_same_name(self) -> None:
        # Measured with npm 11.21: dependencies ^7 with peerDependencies ^6 locks 7.x (Codex on #274).
        v2 = self.lock(**{"node_modules/a": self.entry("2.0.0")})
        self.assertEqual(ls.range_errors(v2, "x", {"dependencies": {"a": "^2"}, "peerDependencies": {"a": "^1"}}), [])
        self.assertEqual(len(ls.range_errors(v2, "x", {"peerDependencies": {"a": "^1"}})), 1)
        self.assertEqual(len(ls.range_errors(v2, "x", {"dependencies": {"a": "^1"}, "peerDependencies": {"a": "^2"}})), 1)
        entry = self.lock(**{"node_modules/z": self.entry("1.0.0", dependencies={"a": "^2"}, peerDependencies={"a": "^1"}), "node_modules/a": self.entry("2.0.0")})
        self.assertEqual(ls.range_errors(entry, "x", {"dependencies": {"z": "^1", "a": "^2"}}), [])

    def test_a_name_in_optional_dependencies_of_a_lock_entry_overrides_the_required_one(self) -> None:
        lock = self.lock(**{"node_modules/z": self.entry("1.0.0", dependencies={"y": "^1"}, optionalDependencies={"y": "^1"})})
        self.assertEqual(ls.range_errors(lock, "x", {"dependencies": {"z": "^1"}}), [])
        lock = self.lock(**{"node_modules/z": self.entry("1.0.0", dependencies={"y": "^1"})})
        self.assertEqual(len(ls.range_errors(lock, "x", {"dependencies": {"z": "^1"}})), 1)

    def test_a_peer_dependency_is_checked_like_any_other(self) -> None:
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0", peerDependencies={"p": "^2"}), "node_modules/p": self.entry("1.9.0")})
        self.assertEqual(len(ls.range_errors(lock, "x", {"dependencies": {"a": "^1", "p": "^1"}})), 1)

    def test_an_alias_must_resolve_to_the_package_it_names(self) -> None:
        aliased = self.lock(**{"node_modules/vite": {**self.entry("8.3.8000"), "name": "@v/core"}})
        manifest = {"devDependencies": {"vite": "npm:@v/core@8.3.8000"}}
        self.assertEqual(ls.range_errors(aliased, "x", manifest), [])
        wrong_version = self.lock(**{"node_modules/vite": {**self.entry("8.3.8001"), "name": "@v/core"}})
        self.assertEqual(len(ls.range_errors(wrong_version, "x", manifest)), 1)
        other_package = self.lock(**{"node_modules/vite": {**self.entry("8.3.8000"), "name": "@evil/core"}})
        self.assertIn("is the package @evil/core", ls.range_errors(other_package, "x", manifest)[0])
        plain = self.lock(**{"node_modules/vite": self.entry("8.3.8000")})
        self.assertIn("is the package vite", ls.range_errors(plain, "x", manifest)[0])

    def test_an_override_replaces_the_range_of_every_consumer(self) -> None:
        manifest = {"devDependencies": {"vite": "npm:@v/core@8.3.8000"}, "overrides": {"vite": "npm:@v/core@8.3.8000"}}
        lock = self.lock(**{
            "node_modules/vite": {**self.entry("8.3.8000"), "name": "@v/core"},
            "node_modules/t": self.entry("1.0.0", dependencies={"vite": "^5.0.0"}),
        })
        self.assertEqual(ls.range_errors(lock, "x", manifest), [])
        # Without the override the same lock is invalid: vite 8.3.8000 does not satisfy ^5.
        without = ls.range_errors(lock, "x", {"devDependencies": manifest["devDependencies"]})
        self.assertEqual(len(without), 1)
        self.assertIn("node_modules/t loads vite 8.3.8000", without[0])

    def test_a_flat_override_by_reference_or_with_a_dot_key_is_read(self) -> None:
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0", dependencies={"b": "^1"}), "node_modules/b": self.entry("2.0.0")})
        for overrides in ({"b": "$b"}, {"b": "^2"}, {"b": {".": "^2"}}):
            with self.subTest(overrides=overrides):
                self.assertEqual(ls.range_errors(lock, "x", {"dependencies": {"a": "^1", "b": "^2"}, "overrides": overrides}), [])

    def test_a_selector_or_a_scope_in_overrides_is_refused_by_name(self) -> None:
        # npm picks the override per consumer (override-set.js); this check does not copy those rules and says so
        # instead of judging wrongly (review on #274, M2): a false alarm for `b@^1.2.0`, a lock that ignores a scope.
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0", dependencies={"b": "^2"}), "node_modules/b": self.entry("2.0.0")})
        for key, value in (("b@^1", "^2"), ("b@^1.2.0", "^2"), ("a", {"b": "^2"}), ("a@^1", {"b": "^2"}), ("a", {"m": {"b": "^2"}})):
            with self.subTest(key=key):
                errors = ls.range_errors(lock, "x", {"dependencies": {"a": "^1"}, "overrides": {key: value}})
                self.assertEqual(len(errors), 1)
                self.assertIn(f"the override {key!r} in package.json is a selector or a scope", errors[0])

    def test_a_locked_version_that_is_not_valid_semver_is_refused(self) -> None:
        lock = self.lock(**{"node_modules/a": self.entry("1.0.0-01")})
        self.assertEqual(
            ls.range_errors(lock, "x", {"dependencies": {"a": "*"}}),
            ["x: node_modules/a holds a '1.0.0-01', which is not a valid version"],
        )

    def test_the_missing_required_dependency_of_a_semantic_release_bump_is_refused(self) -> None:
        # The lock `npm install --allow-remote=all` wrote for #227: semantic-release and @semantic-release/core
        # depend on @semantic-release/commit-analyzer, the lock does not hold it, and `npm ci` still passes.
        lock = self.lock(**{
            "node_modules/semantic-release": self.entry("26.0.3", dependencies={"@semantic-release/commit-analyzer": "^13.0.0", "@semantic-release/core": "^1.0.0"}),
            "node_modules/@semantic-release/core": self.entry("1.0.0", dependencies={"@semantic-release/commit-analyzer": "^13.0.0"}),
        })
        self.assertEqual(
            ls.range_errors(lock, "x", {"devDependencies": {"semantic-release": "26.0.3"}}),
            [
                "x: node_modules/@semantic-release/core depends on @semantic-release/commit-analyzer, which the lock does not hold",
                "x: node_modules/semantic-release depends on @semantic-release/commit-analyzer, which the lock does not hold",
            ],
        )

    def test_a_range_that_cannot_be_read_is_refused(self) -> None:
        for spec in ("latest", "workspace:*", "file:../a", "github:o/r", "https://example.invalid/a.tgz", "1.2.3.4"):
            with self.subTest(spec=spec):
                lock = self.lock(**{"node_modules/a": self.entry("1.0.0")})
                errors = ls.range_errors(lock, "x", {"dependencies": {"a": spec}})
                self.assertEqual(len(errors), 1)
                self.assertIn("cannot be checked", errors[0])

    def test_the_repository_lockfiles_have_no_dependency_outside_its_range(self) -> None:
        # The lockfiles come from discover_lockfiles, not from a fixed list: main has no package-lock.json in
        # its root, so a list would turn this test red there (review on #274, M4).
        found, _, _ = ls.discover_lockfiles(ROOT)
        for rel in found:
            with self.subTest(lockfile=rel):
                lock = json.loads((ROOT / rel).read_text(encoding="utf-8"))
                manifest = json.loads((ROOT / rel).with_name("package.json").read_text(encoding="utf-8"))
                self.assertEqual(ls.range_errors(lock, rel, manifest), [])


class ComposerGraphTest(unittest.TestCase):
    def pkg(self, name: str, **fields: Any) -> dict[str, Any]:
        return {"name": name, "version": "1.0.0", **fields}

    def test_packages_reached_from_composer_json_pass_and_platform_requirements_are_skipped(self) -> None:
        lock = {"packages": [self.pkg("a/a", require={"php": "^8.5", "ext-intl": "*", "b/b": "^1"}), self.pkg("b/b")], "packages-dev": [self.pkg("d/d")]}
        self.assertEqual(ls.composer_orphan_errors(lock, "composer.lock", {"require": {"a/a": "^1"}, "require-dev": {"d/d": "^1"}}), [])

    def test_an_appended_package_is_an_orphan(self) -> None:
        lock = {"packages": [self.pkg("a/a"), self.pkg("wikimedia/composer-merge-plugin")]}
        self.assertEqual(
            ls.composer_orphan_errors(lock, "composer.lock", {"require": {"a/a": "^1"}}),
            ["composer.lock: wikimedia/composer-merge-plugin is not required by composer.json or by any package it reaches"],
        )

    def test_replace_counts_only_for_a_package_reached_on_its_own(self) -> None:
        # laravel/framework replaces illuminate/support and is required itself: fine.
        ok = {"packages": [self.pkg("laravel/framework", replace={"illuminate/support": "self.version"}), self.pkg("x/uses", require={"illuminate/support": "^13"})]}
        self.assertEqual(ls.composer_orphan_errors(ok, "composer.lock", {"require": {"laravel/framework": "^13", "x/uses": "^1"}}), [])
        # An added package that "replaces" a required one, with the real one removed.
        forged = {"packages": [self.pkg("evil/framework", replace={"laravel/framework": "*"})]}
        self.assertEqual(
            ls.composer_orphan_errors(forged, "composer.lock", {"require": {"laravel/framework": "^13"}}),
            ["composer.lock: evil/framework is not required by composer.json or by any package it reaches"],
        )


class ComposerSectionTest(unittest.TestCase):
    def pkg(self, name: str, **fields: Any) -> dict[str, Any]:
        return {"name": name, "version": "1.0.0", **fields}

    def manifest(self) -> dict[str, Any]:
        return {"require": {"app/run": "^1"}, "require-dev": {"app/dev": "^1"}}

    def test_runtime_in_packages_and_development_in_packages_dev_pass(self) -> None:
        lock = {"packages": [self.pkg("app/run", require={"lib/shared": "^1"}), self.pkg("lib/shared")], "packages-dev": [self.pkg("app/dev", require={"lib/shared": "^1"})]}
        self.assertEqual(ls.composer_orphan_errors(lock, "composer.lock", self.manifest()), [])

    def test_a_development_package_in_packages_is_refused(self) -> None:
        # composer install --no-dev would put it into the image.
        lock = {"packages": [self.pkg("app/run"), self.pkg("app/dev")], "packages-dev": []}
        self.assertEqual(ls.composer_orphan_errors(lock, "composer.lock", self.manifest()), ["composer.lock: app/dev is only required for development but listed in packages"])

    def test_a_runtime_package_in_packages_dev_is_refused(self) -> None:
        # It would drop out of the image and out of the licence gate (--no-dev).
        lock = {"packages": [], "packages-dev": [self.pkg("app/run"), self.pkg("app/dev")]}
        self.assertEqual(ls.composer_orphan_errors(lock, "composer.lock", self.manifest()), ["composer.lock: app/run is required at runtime but listed in packages-dev"])


class ConsumerTest(unittest.TestCase):
    def test_an_older_copy_under_a_consumer_is_refused(self) -> None:
        # The older version exists in the base only as a bundled copy elsewhere.
        base = npm_lock(
            **{
                "node_modules/c": {**npm_pkg(), "dependencies": {"d": "^3"}},
                "node_modules/d": {**npm_pkg(), "version": "3.0.24"},
                "node_modules/n/node_modules/d": {"version": "3.0.23", "inBundle": True},
            }
        )
        head = json.loads(json.dumps(base))
        head["packages"]["node_modules/c/node_modules/d"] = {**npm_pkg(), "version": "3.0.23"}
        self.assertEqual(ls.consumer_errors(base, head, "x", {"dependencies": {"c": "^1"}}), ["x: node_modules/c now loads d 3.0.23 instead of 3.0.24"])

    @staticmethod
    def moved_base() -> dict[str, Any]:
        # c loads d 3.0.24; inside the tarball of n, a bundled c loads a bundled d 3.0.23.
        return npm_lock(
            **{
                "node_modules/c": {**npm_pkg(), "dependencies": {"d": "^3"}},
                "node_modules/d": {**npm_pkg(), "version": "3.0.24"},
                "node_modules/v": {**npm_pkg(), "dependencies": {"c": "^1"}},
                "node_modules/n": {**npm_pkg(), "bundleDependencies": ["c", "d"]},
                "node_modules/n/node_modules/c": {"version": "1.0.0", "inBundle": True, "dependencies": {"d": "^3"}},
                "node_modules/n/node_modules/d": {"version": "3.0.23", "inBundle": True},
                "node_modules/m": {**npm_pkg(), "bundleDependencies": ["d"]},
                "node_modules/m/node_modules/d": {"version": "3.0.22", "inBundle": True},
            }
        )

    def test_a_moved_consumer_may_not_load_an_older_copy(self) -> None:
        # The consumer leaves its place, so the same-place comparison never sees it.
        nested = "node_modules/v/node_modules/c"
        deep = "node_modules/v/node_modules/w/node_modules/c"
        cases = {
            "moved, copy below it": (nested, f"{nested}/node_modules/d", "3.0.23"),
            "another bundled version": (nested, f"{nested}/node_modules/d", "3.0.22"),
            "deeper, copy found in a parent": (deep, "node_modules/v/node_modules/d", "3.0.23"),
            # inBundle is a field of the lock: set where nothing bundles, it hides nothing.
            "consumer and copy flagged inBundle": (nested, f"{nested}/node_modules/d", "3.0.23"),
        }
        for label, (consumer, copy, version) in cases.items():
            with self.subTest(label):
                flag = {"inBundle": True} if "flagged" in label else {}
                head = self.moved_base()
                del head["packages"]["node_modules/c"]
                head["packages"][consumer] = {**npm_pkg(), "dependencies": {"d": "^3"}, **flag}
                head["packages"][copy] = {**npm_pkg(), "version": version, **flag}
                self.assertEqual(
                    ls.consumer_errors(self.moved_base(), head, "x", {"dependencies": {"v": "^1", "n": "^1", "m": "^1"}}),
                    [f"x: {consumer} now loads d {version}, below 3.0.24 that c loads in the base"],
                )

    def test_bundled_consumers_and_bundled_targets_of_the_base_do_not_count(self) -> None:
        cases = {
            # n (nested in q) bundles c; that c loads q's own d 3.0.20, outside the bundle.
            "bundled consumer": ({"node_modules/q": {**npm_pkg(), "dependencies": {"n": "^1"}}, "node_modules/q/node_modules/n": {**npm_pkg(), "bundleDependencies": ["c"]}, "node_modules/q/node_modules/n/node_modules/c": {"version": "1.0.0", "inBundle": True, "dependencies": {"d": "^3"}}, "node_modules/q/node_modules/d": {**npm_pkg(), "version": "3.0.20"}}, "3.0.20"),
            # A c nested in n (not bundled) loads a d bundled in n.
            "bundled target": ({"node_modules/n": {**npm_pkg(), "dependencies": {"c": "^1"}, "bundleDependencies": ["d"]}, "node_modules/n/node_modules/c": {**npm_pkg(), "dependencies": {"d": "^3"}}, "node_modules/n/node_modules/d": {"version": "3.0.20", "inBundle": True}}, "3.0.20"),
        }
        for label, (extra, version) in cases.items():
            with self.subTest(label):
                base = npm_lock(
                    **{
                        "node_modules/c": {**npm_pkg(), "dependencies": {"d": "^3"}},
                        "node_modules/d": {**npm_pkg(), "version": "3.0.24"},
                        "node_modules/v": {**npm_pkg(), "dependencies": {"c": "^1"}},
                        "node_modules/n": {**npm_pkg(), "dependencies": {"c": "^1"}},
                        **extra,
                    }
                )
                head = json.loads(json.dumps(base))
                del head["packages"]["node_modules/c"]
                head["packages"]["node_modules/v/node_modules/c"] = {**npm_pkg(), "dependencies": {"d": "^3"}}
                head["packages"]["node_modules/v/node_modules/d"] = {**npm_pkg(), "version": version}
                self.assertIn(
                    f"x: node_modules/v/node_modules/c now loads d {version}, below 3.0.24 that c loads in the base",
                    ls.consumer_errors(base, head, "x", {"dependencies": {"v": "^1", "n": "^1"}}),
                )

    def test_a_moved_consumer_that_loads_what_it_loaded_passes(self) -> None:
        head = self.moved_base()
        del head["packages"]["node_modules/c"]
        head["packages"]["node_modules/v/node_modules/c"] = {**npm_pkg(), "dependencies": {"d": "^3"}}
        self.assertEqual(ls.consumer_errors(self.moved_base(), head, "x", {"dependencies": {"v": "^1"}}), [])

    def test_a_moved_consumer_is_compared_with_its_own_version_first(self) -> None:
        # c 2.0.0 loads d 3.0.24, c 1.0.0 elsewhere loads d 2.0.0: both are base
        # versions of d, so only the base resolution of c 2.0.0 shows the downgrade.
        base = npm_lock(
            **{
                "node_modules/c": {**npm_pkg(), "version": "2.0.0", "dependencies": {"d": "*"}},
                "node_modules/d": {**npm_pkg(), "version": "3.0.24"},
                "node_modules/p": {**npm_pkg(), "dependencies": {"c": "^1"}},
                "node_modules/p/node_modules/c": {**npm_pkg(), "dependencies": {"d": "*"}},
                "node_modules/p/node_modules/d": {**npm_pkg(), "version": "2.0.0"},
                "node_modules/v": {**npm_pkg(), "dependencies": {"c": "^2"}},
            }
        )
        head = json.loads(json.dumps(base))
        del head["packages"]["node_modules/c"]
        head["packages"]["node_modules/v/node_modules/c"] = {**npm_pkg(), "version": "2.0.0", "dependencies": {"d": "*"}}
        head["packages"]["node_modules/v/node_modules/d"] = {**npm_pkg(), "version": "2.0.0"}
        self.assertEqual(
            ls.consumer_errors(base, head, "x", {"dependencies": {"v": "^1", "p": "^1"}}),
            ["x: node_modules/v/node_modules/c now loads d 2.0.0, below 3.0.24 that c loads in the base"],
        )
        # A version of c the base does not hold falls back to every c of the base (lowest: 2.0.0).
        head["packages"]["node_modules/v/node_modules/c"]["version"] = "2.1.0"
        self.assertEqual(ls.consumer_errors(base, head, "x", {"dependencies": {"v": "^1", "p": "^1"}}), [])

    def test_package_json_itself_is_a_consumer_and_raising_passes(self) -> None:
        base = npm_lock(**{"node_modules/d": {**npm_pkg(), "version": "2.0.0"}})
        up = npm_lock(**{"node_modules/d": {**npm_pkg(), "version": "2.1.0"}})
        self.assertEqual(ls.consumer_errors(base, up, "x", {"dependencies": {"d": "^2"}}), [])
        nested_old = npm_lock(**{"node_modules/d": {**npm_pkg(), "version": "2.0.0"}})
        self.assertEqual(ls.consumer_errors(up, nested_old, "x", {"dependencies": {"d": "^2"}}), ["x: package.json now loads d 2.0.0 instead of 2.1.0"])


class VersionTest(unittest.TestCase):
    def test_a_prerelease_is_below_its_release(self) -> None:
        base = {"packages": [{"name": "laravel/framework", "version": "v13.43.0"}]}
        head = {"packages": [{"name": "laravel/framework", "version": "v13.43.0-RC1"}]}
        self.assertEqual(ls.version_errors(base, head, "composer.lock", npm=False), ["composer.lock: laravel/framework 13.x goes down below v13.43.0, the highest of the base"])
        npm_base = npm_lock(**{"node_modules/a": {**npm_pkg(), "version": "2.0.0"}})
        npm_head = npm_lock(**{"node_modules/a": {**npm_pkg(), "version": "2.0.0-beta.2"}})
        self.assertEqual(len(ls.version_errors(npm_base, npm_head, "x", npm=True)), 1)
        self.assertLess(ls._numeric("1.0.0-beta.2"), ls._numeric("1.0.0-beta.11"))
        self.assertLess(ls._numeric("1.0.0-alpha"), ls._numeric("1.0.0-beta"))

    def test_a_bundled_copy_of_the_base_is_no_allowed_version(self) -> None:
        # 3.0.23 exists in the base only inside the tarball of n.
        base = npm_lock(
            **{
                "node_modules/d": {**npm_pkg(), "version": "3.0.24"},
                "node_modules/n": {**npm_pkg(), "bundleDependencies": ["d"]},
                "node_modules/n/node_modules/d": {"version": "3.0.23", "inBundle": True},
            }
        )
        head = json.loads(json.dumps(base))
        head["packages"]["node_modules/c/node_modules/d"] = {**npm_pkg(), "version": "3.0.23"}
        self.assertEqual(ls.version_errors(base, head, "x", npm=True), ["x: d 3.0.23 is new but below 3.0.24, the highest 3.x of the base"])
        # The flag alone hides nothing: a downgraded copy marked inBundle outside any bundle still counts.
        flagged = json.loads(json.dumps(base))
        flagged["packages"]["node_modules/d"] = {**npm_pkg(), "version": "3.0.1", "inBundle": True}
        self.assertEqual(ls.version_errors(base, flagged, "x", npm=True), ["x: d 3.x goes down below 3.0.24, the highest of the base"])
        # Bundled copies of the head are not compared either: they come with their parent.
        bundled = json.loads(json.dumps(base))
        bundled["packages"]["node_modules/n/node_modules/d"]["version"] = "3.0.21"
        self.assertEqual(ls.version_errors(base, bundled, "x", npm=True), [])

    def test_composer_prereleases_without_a_dot_compare_like_composer(self) -> None:
        # composer/semver VersionParser::normalize + version_compare: dev < alpha < beta < RC < stable < patch.
        key = lambda v: ls._numeric(v, composer=True)  # noqa: E731
        order = ["3.0.0-dev", "3.0.0-alpha2", "3.0.0-a10", "3.0.0-beta9", "3.0.0-beta10-dev", "3.0.0-beta10", "3.0.0-b11", "3.0.0RC9", "3.0.0-RC10", "v3.0.0", "3.0.0-patch1"]
        self.assertEqual(sorted(order, key=key), order)
        self.assertEqual(key("3.0.0-b2"), key("3.0.0-beta2"))
        self.assertEqual(key("3.0.0-stable"), key("3.0.0"))
        self.assertIsNone(key("3.0.0-foo"))  # Composer itself refuses that version
        base = {"packages": [{"name": "a/b", "version": "v3.0.0-beta10"}]}
        head = {"packages": [{"name": "a/b", "version": "v3.0.0-beta9"}]}
        self.assertEqual(ls.version_errors(base, head, "composer.lock", npm=False), ["composer.lock: a/b 3.x goes down below v3.0.0-beta10, the highest of the base"])
        self.assertEqual(ls.version_errors(head, base, "composer.lock", npm=False), [])
        # npm keeps SemVer: identifiers with letters compare as text.
        self.assertLess(ls._numeric("1.0.0-beta10"), ls._numeric("1.0.0-beta9"))

    def test_raising_a_version_passes(self) -> None:
        base = {"packages": [{"name": "a/b", "version": "v13.17.0"}]}
        head = {"packages": [{"name": "a/b", "version": "v13.43.0"}]}
        self.assertEqual(ls.version_errors(base, head, "composer.lock", npm=False), [])

    def test_a_downgrade_or_a_major_change_is_refused(self) -> None:
        base = {"packages": [{"name": "laravel/framework", "version": "v13.43.0"}]}
        for version, word in (("v11.0.0", "major version the base did not hold"), ("v13.42.9", "goes down"), ("v14.0.0", "major version the base did not hold")):
            with self.subTest(version=version):
                head = {"packages": [{"name": "laravel/framework", "version": version}]}
                errors = ls.version_errors(base, head, "composer.lock", npm=False)
                self.assertTrue(errors)
                self.assertIn(word, errors[0])

    def test_npm_versions_are_compared_per_package_name(self) -> None:
        base = npm_lock(**{"node_modules/a": npm_pkg()})
        head = npm_lock(**{"node_modules/a": {**npm_pkg(), "version": "0.9.0"}})
        self.assertEqual(
            ls.version_errors(base, head, "x", npm=True),
            ["x: a 0.9.0 is a major version the base did not hold", "x: a 1.x is gone without a higher major of the base"],
        )

    def test_a_package_moved_in_the_tree_and_downgraded_is_refused(self) -> None:
        # The location changes, the package does not.
        base = npm_lock(**{"node_modules/a": {**npm_pkg(), "version": "2.1.0"}})
        head = npm_lock(**{"node_modules/x/node_modules/a": {**npm_pkg(), "version": "2.0.0"}})
        self.assertEqual(ls.version_errors(base, head, "x", npm=True), ["x: a 2.x goes down below 2.1.0, the highest of the base"])

    def test_dropping_the_higher_of_two_copies_is_a_downgrade(self) -> None:
        base = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "5.3.0"}, "node_modules/p/node_modules/s": {**npm_pkg(), "version": "5.2.0"}})
        head = npm_lock(**{"node_modules/p/node_modules/s": {**npm_pkg(), "version": "5.2.0"}})
        self.assertEqual(ls.version_errors(base, head, "x", npm=True), ["x: s 5.x goes down below 5.3.0, the highest of the base"])

    def test_a_new_copy_below_the_highest_of_its_major_is_refused(self) -> None:
        base = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "5.3.0"}})
        head = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "5.3.0"}, "node_modules/p/node_modules/s": {**npm_pkg(), "version": "5.1.0"}})
        self.assertEqual(ls.version_errors(base, head, "x", npm=True), ["x: s 5.1.0 is new but below 5.3.0, the highest 5.x of the base"])

    def test_a_patch_update_and_a_vanished_lower_major_pass(self) -> None:
        base = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "6.1.0"}, "node_modules/p/node_modules/s": {**npm_pkg(), "version": "5.2.0"}})
        head = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "6.1.1"}})
        self.assertEqual(ls.version_errors(base, head, "x", npm=True), [])

    def test_npm_may_hold_several_versions_but_no_new_major(self) -> None:
        base = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "7.0.0"}, "node_modules/p/node_modules/s": {**npm_pkg(), "version": "5.2.0"}})
        moved_up = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "7.1.0"}, "node_modules/q/node_modules/s": {**npm_pkg(), "version": "5.2.0"}})
        self.assertEqual(ls.version_errors(base, moved_up, "x", npm=True), [])
        new_major = npm_lock(**{"node_modules/s": {**npm_pkg(), "version": "8.0.0"}})
        self.assertEqual(
            ls.version_errors(base, new_major, "x", npm=True),
            [
                "x: s 8.0.0 is a major version the base did not hold",
                "x: s 5.x is gone without a higher major of the base",
                "x: s 7.x is gone without a higher major of the base",
            ],
        )

    def test_the_base_is_read_from_git_and_a_changed_manifest_hands_it_to_review(self) -> None:
        import subprocess

        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            git = ["git", "-C", tmp, "-c", "user.name=t", "-c", "user.email=t@example.invalid"]
            subprocess.run([*git, "init", "-q"], check=True)
            (root / "composer.json").write_text(json.dumps({"require": {"a/b": "^1"}}))
            (root / "composer.lock").write_text(json.dumps({"packages": [{**PackagistTest.PKG, "version": "v1.3.0"}]}))
            subprocess.run([*git, "add", "."], check=True)
            subprocess.run([*git, "commit", "-qm", "base"], check=True)
            (root / "composer.lock").write_text(json.dumps({"packages": [PackagistTest.PKG]}))
            out, err = io.StringIO(), io.StringIO()
            with redirect_stdout(out), redirect_stderr(err):
                code = ls.main(["--root", tmp, "--offline", "--base", "HEAD"])
            self.assertEqual(code, 1)
            self.assertIn("a/b 1.x goes down below v1.3.0, the highest of the base", err.getvalue())
            (root / "composer.json").write_text(json.dumps({"require": {"a/b": "^1.2"}}))
            with redirect_stdout(out), redirect_stderr(err):
                code = ls.main(["--root", tmp, "--offline", "--base", "HEAD"])
            self.assertEqual(code, 0)
            self.assertIn("versions are left to the review", out.getvalue())

    def test_a_base_ref_that_does_not_resolve_fails_closed(self) -> None:
        import subprocess

        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            git = ["git", "-C", tmp, "-c", "user.name=t", "-c", "user.email=t@example.invalid"]
            subprocess.run([*git, "init", "-q"], check=True)
            (root / "composer.json").write_text(json.dumps({"require": {"a/b": "^1"}}))
            (root / "composer.lock").write_text(json.dumps({"packages": [PackagistTest.PKG]}))
            subprocess.run([*git, "add", "."], check=True)
            subprocess.run([*git, "commit", "-qm", "base"], check=True)
            for ref, expected in (("origin/does-not-exist", 1), ("HEAD", 0)):
                with self.subTest(ref=ref):
                    out, err = io.StringIO(), io.StringIO()
                    with redirect_stdout(out), redirect_stderr(err):
                        code = ls.main(["--root", tmp, "--offline", "--base", ref])
                    self.assertEqual(code, expected, err.getvalue())
                    if expected:
                        self.assertIn("--base origin/does-not-exist is not a commit", err.getvalue())
            # A ref that exists but lacks the lockfile is fine: the branch adds it.
            subprocess.run([*git, "rm", "-q", "--cached", "composer.lock"], check=True)
            subprocess.run([*git, "commit", "-qm", "without lock"], check=True)
            with redirect_stdout(io.StringIO()), redirect_stderr(io.StringIO()):
                self.assertEqual(ls.main(["--root", tmp, "--offline", "--base", "HEAD"]), 0)


class CliTest(unittest.TestCase):
    def run_main(self, root: Path) -> tuple[int, str, str]:
        if root != ROOT and not (root / ".git").exists():
            subprocess.run(["git", "-C", str(root), "init", "-q"], check=True)
        out, err = io.StringIO(), io.StringIO()
        with redirect_stdout(out), redirect_stderr(err):
            code = ls.main(["--root", str(root), "--offline"])
        return code, out.getvalue(), err.getvalue()

    def test_a_foreign_resolved_url_fails_the_run(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "package-lock.json").write_text(json.dumps(npm_lock(**{"node_modules/a": npm_pkg("https://evil.example/a.tgz")})))
            code, _, err = self.run_main(root)
        self.assertEqual(code, 1)
        self.assertIn("::error::package-lock.json: node_modules/a", err)

    def test_without_offline_the_composer_lock_is_compared_with_packagist(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            subprocess.run(["git", "-C", tmp, "init", "-q"], check=True)
            (root / "composer.lock").write_text(json.dumps({"packages": [PackagistTest.PKG]}))
            (root / "composer.json").write_text(json.dumps({"require": {"a/b": "^1.2"}}))
            out, err = io.StringIO(), io.StringIO()
            with redirect_stdout(out), redirect_stderr(err):
                code = ls.main(["--root", str(root)], fetch=lambda url: {"packages": {"a/b": []}})
        self.assertEqual(code, 1)
        self.assertIn("is not published on Packagist", err.getvalue())

    def test_a_lockfile_in_a_subdirectory_is_checked(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "package-lock.json").write_text(json.dumps(npm_lock(**{"node_modules/a": npm_pkg()})))
            (root / "package.json").write_text(json.dumps({"dependencies": {"a": "^1"}}))
            (root / "website").mkdir()
            (root / "website" / "package-lock.json").write_text(
                json.dumps(npm_lock(**{"node_modules/a": npm_pkg("https://evil.example/a.tgz")}))
            )
            code, _, err = self.run_main(root)
        self.assertEqual(code, 1)
        self.assertIn("::error::website/package-lock.json: node_modules/a", err)

    def test_lockfiles_that_git_ignores_are_not_checked_but_committed_ones_are(self) -> None:
        bad = json.dumps(npm_lock(**{"node_modules/a": npm_pkg("https://evil.example/a.tgz")}))
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "package-lock.json").write_text(json.dumps(npm_lock(**{"node_modules/a": npm_pkg()})))
            (root / "package.json").write_text(json.dumps({"dependencies": {"a": "^1"}}))
            (root / ".gitignore").write_text("node_modules/\nvendor/\n")
            for installed in ("node_modules/a", "vendor/b/c", "website/node_modules/d"):
                (root / installed).mkdir(parents=True)
                (root / installed / "package-lock.json").write_text(bad)
            code, out, err = self.run_main(root)
            self.assertEqual(code, 0, err)
            self.assertIn("lockfile sources ok: package-lock.json", out)
            # The same lockfile, committed under .dev/ (or any skipped-by-name directory), is checked.
            for committed in (".dev/x", "vendor/kept", "node_modules/kept"):
                (root / committed).mkdir(parents=True)
                (root / committed / "package-lock.json").write_text(bad)
                (root / committed / "package.json").write_text("{}")
            subprocess.run(["git", "-C", tmp, "add", "-f", ".dev", "vendor/kept", "node_modules/kept"], check=True)
            code, _, err = self.run_main(root)
        self.assertEqual(code, 1)
        for committed in (".dev/x", "vendor/kept", "node_modules/kept"):
            self.assertIn(f"::error::{committed}/package-lock.json: node_modules/a", err)
        self.assertNotIn("vendor/b/c", err)
        self.assertNotIn("website/node_modules/d", err)

    def test_the_lockfile_of_another_package_manager_is_refused_at_any_depth(self) -> None:
        for foreign in ("yarn.lock", "pnpm-lock.yaml", "npm-shrinkwrap.json", "bun.lock", "bun.lockb"):
            for directory in ("", "website", ".dev/tool"):
                with self.subTest(foreign=foreign, directory=directory), tempfile.TemporaryDirectory() as tmp:
                    root = Path(tmp)
                    (root / "package-lock.json").write_text(json.dumps(npm_lock(**{"node_modules/a": npm_pkg()})))
                    (root / "package.json").write_text(json.dumps({"dependencies": {"a": "^1"}}))
                    (root / directory).mkdir(parents=True, exist_ok=True)
                    (root / directory / foreign).write_text("")
                    code, _, err = self.run_main(root)
                    self.assertEqual(code, 1)
                    self.assertIn(f"::error::{(Path(directory) / foreign).as_posix()}: a lockfile of another package manager", err)

    def test_a_root_that_is_not_a_git_repository_fails_instead_of_finding_nothing(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            (Path(tmp) / "package-lock.json").write_text(json.dumps(npm_lock(**{"node_modules/a": npm_pkg()})))
            out, err = io.StringIO(), io.StringIO()
            with redirect_stdout(out), redirect_stderr(err):
                code = ls.main(["--root", tmp, "--offline"])
        self.assertEqual(code, 1)
        self.assertIn("is not a git repository", err.getvalue())

    def test_a_dependency_outside_its_range_fails_the_run(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "package-lock.json").write_text(json.dumps(npm_lock(**{"node_modules/a": npm_pkg()})))
            (root / "package.json").write_text(json.dumps({"dependencies": {"a": "^2"}}))
            code, _, err = self.run_main(root)
        self.assertEqual(code, 1)
        self.assertIn("package.json loads a 1.0.0 (node_modules/a), which does not satisfy '^2'", err)

    def test_no_lockfile_at_all_fails(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            code, _, err = self.run_main(Path(tmp))
        self.assertEqual(code, 1)
        self.assertIn("no lockfile", err)

    def test_the_repository_lockfiles_pass(self) -> None:
        code, out, err = self.run_main(ROOT)
        self.assertEqual(code, 0, err)
        self.assertIn(".github/release-tools/package-lock.json", out)
        self.assertIn("website/package-lock.json", out)


if __name__ == "__main__":
    unittest.main()
