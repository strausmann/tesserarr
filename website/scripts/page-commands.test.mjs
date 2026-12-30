// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Every documentation page shows a command a reader can run and what it answers: a ```bash block followed, before the
// next "## " heading, by a ```text block. Pages that have nothing to run are listed here with the reason.
import { strict as assert } from "node:assert";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join, relative, sep } from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const DOCS = join(dirname(fileURLToPath(import.meta.url)), "..", "src", "content", "docs");

/** Slug (without language) or prefix ending in "/" -> why the page needs no command. */
export const EXEMPT = {
  index: "start page",
  "install/index": "overview of the install pages",
  "admin/index": "overview of the admin pages",
  "integrations/index": "overview of the integration pages",
  "developers/index": "overview of the developer pages",
  "developers/architecture": "explains the parts, nothing to operate",
  "reference/index": "overview of the reference pages",
  "reference/cli": "generated reference of every command",
  "using/": "describes the web interface for a signed-in user, who has no shell on the server",
};

export function exempt(slug) {
  return Object.keys(EXEMPT).some((key) => (key.endsWith("/") ? slug.startsWith(key) : slug === key));
}

export function hasCheckedCommand(text) {
  let fence = null;
  let waiting = false;
  for (const line of text.split("\n")) {
    const mark = /^\s*```(\S*)/.exec(line);
    if (mark) {
      if (fence === null) {
        fence = mark[1];
        if (waiting && fence === "text") return true;
      } else {
        if (fence === "bash") waiting = true;
        fence = null;
      }
    } else if (fence === null && line.startsWith("## ")) {
      waiting = false;
    }
  }
  return false;
}

/** `docker compose exec <service> artisan` fails: artisan is not on the PATH of the image. */
export function hasBrokenExec(text) {
  return /compose exec (-T )?[a-z-]+ artisan\b/.test(text);
}

function pages(dir = DOCS) {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) return pages(path);
    return /\.(md|mdx)$/.test(entry.name) ? [path] : [];
  });
}

const slugOf = (file) =>
  relative(DOCS, file).split(sep).join("/").replace(/\.(md|mdx)$/, "").replace(/^de\//, "");

test("a command without its expected answer does not count", () => {
  assert.equal(hasCheckedCommand("```bash\ntrue\n```\n"), false);
  assert.equal(hasCheckedCommand("```text\nok\n```\n```bash\ntrue\n```\n"), false);
  assert.equal(hasCheckedCommand("```bash\ntrue\n```\n## Next\n```text\nok\n```\n"), false);
  assert.equal(hasCheckedCommand("```bash\ntrue\n```\nIt answers:\n\n```text\nok\n```\n"), true);
});

test("exec without php is found", () => {
  assert.equal(hasBrokenExec("docker compose exec web artisan tesserarr:selftest"), true);
  assert.equal(hasBrokenExec("docker compose exec web php artisan tesserarr:selftest"), false);
  assert.equal(hasBrokenExec("docker compose run --rm web artisan tesserarr:selftest"), false);
});

test("every page that is not exempt has a command with its expected answer", () => {
  const missing = pages()
    .filter((file) => !exempt(slugOf(file)) && !hasCheckedCommand(readFileSync(file, "utf8")))
    .map((file) => relative(DOCS, file));
  assert.deepEqual(missing.sort(), []);
});

test("every exemption still names a page", () => {
  const slugs = pages().map(slugOf);
  const unused = Object.keys(EXEMPT).filter((key) =>
    key.endsWith("/") ? !slugs.some((slug) => slug.startsWith(key)) : !slugs.includes(key),
  );
  assert.deepEqual(unused, []);
});

test("no page runs artisan through exec without php", () => {
  const broken = pages().filter((file) => hasBrokenExec(readFileSync(file, "utf8")));
  assert.deepEqual(broken.map((file) => relative(DOCS, file)), []);
});
