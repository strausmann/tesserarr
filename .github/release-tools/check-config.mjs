// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Loads .releaserc.json and every plugin it names with the locked toolchain, as a release does, and stops there:
// no git remote, no token, nothing is verified, written or published. Without this, a plugin that cannot be loaded
// shows only in the nightly release. Run from the repository root after `npm ci` in .github/release-tools.

import { getLogger, resolveConfig, resolveEnvCi } from '@semantic-release/core';

const context = { cwd: process.cwd(), env: process.env, stdout: process.stdout, stderr: process.stderr };
context.envCi = resolveEnvCi({ env: context.env, cwd: context.cwd });
context.logger = getLogger(context);

const { options } = await resolveConfig(context, {}, { baseConfig: {}, buildPlugins: true });

const names = options.plugins.map((plugin) => (Array.isArray(plugin) ? plugin[0] : plugin));
console.log(`release configuration loads ${names.length} plugins: ${names.join(', ')}`);
