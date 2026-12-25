// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// package.json overrides three packages below what their consumers declare (svgo: css-select 6 and
// css-what 7; httpsnippet: form-data 4.0.4), because those have advisories and no release of the consumer
// takes the fixed ones. The build of the site does not run all of these paths, so they are run here.
// Needs `npm ci`; the CI job `website / build` runs it.

import assert from "node:assert/strict";
import { createRequire } from "node:module";
import test from "node:test";

import { optimize } from "svgo";

const require = createRequire(import.meta.url);

test("svgo inlines a style rule it has to match with a selector", () => {
  const { data } = optimize(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><style>g > rect.a{fill:#123456}</style><g><rect class="a" width="5" height="5"/></g></svg>',
    { plugins: ["inlineStyles"] },
  );
  assert.match(data, /style="fill:#123456"/);
  assert.doesNotMatch(data, /<style/);
});

test("svgo removes an attribute from the elements a selector names, and only from them", () => {
  const { data } = optimize(
    '<svg xmlns="http://www.w3.org/2000/svg"><rect id="a" data-x="1"/><circle data-x="2"/></svg>',
    { plugins: [{ name: "removeAttributesBySelector", params: { selector: "rect[id='a']", attributes: "data-x" } }] },
  );
  assert.doesNotMatch(data, /data-x="1"/);
  assert.match(data, /data-x="2"/);
});

test("httpsnippet writes a multipart request sample with form-data", () => {
  const { HTTPSnippet } = require("httpsnippet");
  const snippet = new HTTPSnippet({
    method: "POST",
    url: "https://media.example.org/upload",
    headers: [{ name: "content-type", value: "multipart/form-data" }],
    postData: { mimeType: "multipart/form-data", params: [{ name: "title", value: "example" }] },
  });
  const code = String(snippet.convert("shell", "curl"));
  assert.match(code, /--form title=example/);
});
