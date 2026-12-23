// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';

// Which source file imports which, resolved the way the bundler resolves them (the alias `@/`, relative paths, a
// directory with an index file, a missing extension) and not read off one spelling. Two guards stand on it: the
// one that asks for a keyboard case for every dialog, search and combobox (keyboard-surfaces.ts) and the one that
// fails for a component nobody uses (e2e/source-guards.spec.ts).
//
// What it reads is text, not meaning: an import that is built at run time, or a component that is chosen by name
// (`<svelte:component this={…}>`), is not an edge. Pages are loaded by Inertia through `import.meta.glob`, so every
// file under resources/js/pages and every file of resources/js itself is an entry.

export const JS_ROOT = 'resources/js';

const SOURCE_SUFFIX = /\.(svelte|ts|js)$/;
const TEST_FILE = /\.(test|spec)\.ts$|\.test-support\.[a-z.]+$/;

export type SourceFile = {
    /** Path relative to the repository root, with forward slashes. */
    file: string;
    source: string;
};

/** Every source file under resources/js, tests and their support files left out. */
export function readSources(root: string): SourceFile[] {
    const found: SourceFile[] = [];
    const walk = (dir: string): void => {
        for (const name of readdirSync(join(root, dir))) {
            const path = `${dir}/${name}`;
            if (statSync(join(root, path)).isDirectory()) {
                // Pages for tests only and the test fixtures are not part of the interface.
                if (name !== 'test') {
                    walk(path);
                }
            } else if (SOURCE_SUFFIX.test(name) && !TEST_FILE.test(name)) {
                found.push({
                    file: path,
                    source: readFileSync(join(root, path), 'utf8'),
                });
            }
        }
    };
    walk(JS_ROOT);

    return found;
}

/** One import: what is named, where from, and how (default, namespace or a named binding). */
export type ImportBinding = {
    local: string;
    kind: 'default' | 'namespace' | 'named' | 'side-effect';
};
export type Import = { from: string; bindings: ImportBinding[] };

const IMPORT_RE =
    /\b(?:import|export)\s+(?:type\s+)?(?:([\w$*{},\s]+?)\s+from\s+)?(['"])([^'"\n]+)\2/g;
const DYNAMIC_RE =
    /\b(?:import|import\.meta\.glob)\s*\(\s*(['"`])([^'"`\n]+)\1/g;

function parseBindings(clause: string | undefined): ImportBinding[] {
    if (clause === undefined) {
        return [{ local: '', kind: 'side-effect' }];
    }
    const bindings: ImportBinding[] = [];
    const named = /\{([^}]*)\}/.exec(clause);
    const rest = clause.replace(/\{[^}]*\}/, '');
    for (const part of (named?.[1] ?? '').split(',')) {
        const piece = part.trim().replace(/^type\s+/, '');
        if (piece !== '') {
            bindings.push({
                local: piece
                    .split(/\s+as\s+/)
                    .pop()!
                    .trim(),
                kind: 'named',
            });
        }
    }
    const namespace = /\*\s*as\s+([\w$]+)/.exec(rest);
    if (namespace) {
        bindings.push({ local: namespace[1], kind: 'namespace' });
    }
    const first = rest
        .replace(/\*\s*as\s+[\w$]+/, '')
        .split(',')[0]
        ?.trim();
    if (first && /^[\w$]+$/.test(first)) {
        bindings.push({ local: first, kind: 'default' });
    }

    return bindings;
}

/** Every import, re-export and dynamic import of a source, in any spelling of the quotes. */
export function parseImports(source: string): Import[] {
    const imports: Import[] = [];
    for (const match of source.matchAll(IMPORT_RE)) {
        imports.push({ from: match[3], bindings: parseBindings(match[1]) });
    }
    for (const match of source.matchAll(DYNAMIC_RE)) {
        imports.push({
            from: match[2],
            bindings: [{ local: '', kind: 'side-effect' }],
        });
    }

    return imports;
}

const SUFFIXES = [
    '',
    '.svelte',
    '.ts',
    '.js',
    '/index.ts',
    '/index.js',
    '/index.svelte',
];

/**
 * The file an import points at, repo-relative, or the package name for something from node_modules, or null when
 * nothing under resources/js matches (a glob, a generated module such as `@/routes/…`).
 */
export function resolveImport(
    root: string,
    from: string,
    spec: string,
): string | null {
    let base: string;
    if (spec.startsWith('@/')) {
        base = `${JS_ROOT}/${spec.slice(2)}`;
    } else if (spec.startsWith('./') || spec.startsWith('../')) {
        base = join(dirname(from), spec).split('\\').join('/');
    } else {
        return spec.startsWith('@')
            ? spec.split('/').slice(0, 2).join('/')
            : spec.split('/')[0];
    }
    for (const suffix of SUFFIXES) {
        const candidate = `${base}${suffix}`;
        if (
            existsSync(join(root, candidate)) &&
            statSync(join(root, candidate)).isFile()
        ) {
            return candidate;
        }
    }

    return null;
}

export type Graph = {
    sources: Map<string, string>;
    /** file -> the imports of that file, each resolved (a repo path, a package name or null). */
    imports: Map<string, { import: Import; target: string | null }[]>;
};

export function buildGraph(root: string): Graph {
    const sources = new Map<string, string>();
    const imports: Graph['imports'] = new Map();
    for (const { file, source } of readSources(root)) {
        sources.set(file, source);
    }
    for (const [file, source] of sources) {
        imports.set(
            file,
            parseImports(source).map((one) => ({
                import: one,
                target: resolveImport(root, file, one.from),
            })),
        );
    }

    return { sources, imports };
}

/** The files the application starts from: the pages and everything that sits directly in resources/js. */
export function entries(graph: Graph): string[] {
    return [...graph.sources.keys()].filter(
        (file) =>
            file.startsWith(`${JS_ROOT}/pages/`) || dirname(file) === JS_ROOT,
    );
}

/** Every file reachable from the entries along imports (re-exports of a barrel included). */
export function reachable(graph: Graph): Set<string> {
    const seen = new Set<string>(entries(graph));
    const queue = [...seen];
    while (queue.length > 0) {
        const file = queue.pop()!;
        for (const { target } of graph.imports.get(file) ?? []) {
            if (
                target !== null &&
                graph.sources.has(target) &&
                !seen.has(target)
            ) {
                seen.add(target);
                queue.push(target);
            }
        }
    }

    return seen;
}
