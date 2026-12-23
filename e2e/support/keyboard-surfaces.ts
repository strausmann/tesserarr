// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { buildGraph, reachable, type Graph } from './source-graph';

// Which dialogs, search fields and comboboxes the interface has: the places the keyboard cases of
// e2e/keyboard.spec.ts must cover (issue #11, "every dialog, search field and combobox gets a case"). The guard of the
// spec fails when a usage shows up here that no case names, so a new one cannot arrive without its case.
//
// It works on the import graph and per usage, not per file and not per spelling of an import:
// - a dialog is a tag of a component that comes from `components/ui/Dialog.svelte`, `ui/SearchDialog.svelte`, the
//   shadcn `components/ui/dialog/` directory (or `bits-ui`, should it ever come back), whichever way the import is
//   written (alias, relative path, either quote, a barrel, a re-export through any number of modules); a dynamic
//   import of such a source is a usage named `dynamic`; a native `<dialog>` and `role="dialog"` are dialogs too;
// - a search field is a tag with `type="search"`, `role="search…"` or a `Field` with `purpose="search"`;
// - a combobox is a tag with `role="combobox"` or `role="listbox"`, a native `<select>`, `<datalist>` or an
//   `<input list=…>`.
// A usage has the id `<file>#<kind>:<key>`; the key is the first translation key in its label, title or aria-label
// (`title={t('roles.create')}` -> `roles.create`), or `n1`, `n2` … by order when it has none. Only files the
// application can reach count (a file nobody imports is the business of the guard for unused components).
//
// A guard that reads source text. It does not see a dialog built from a component of its own that wraps one of the
// above in another file (that file is the usage), a surface that code creates at run time, or a comment that looks
// like a tag (comments are removed first). The browser cases themselves are the real checks.

export type Usage = { id: string; file: string; kind: string };

const DIALOG_SOURCES = [
    'resources/js/components/ui/Dialog.svelte',
    'resources/js/components/ui/SearchDialog.svelte',
];
const DIALOG_DIR = 'resources/js/components/ui/dialog/';
const PACKAGE_SURFACES = new Set(['bits-ui']);
const LABEL_ATTRIBUTES = ['title', 'aria-label', 'label'];

/** Cuts out every part of a source from `open` to the next `close`; an unterminated part runs to the end. */
function without(source: string, open: string, close: string): string {
    let kept = '';
    let from = 0;
    for (;;) {
        const start = source.indexOf(open, from);
        if (start === -1) {
            return kept + source.slice(from);
        }
        kept += source.slice(from, start);
        const end = source.indexOf(close, start + open.length);
        if (end === -1) {
            return kept;
        }
        from = end + close.length;
    }
}

/**
 * Removes comments, script and style blocks, so only markup is left to scan. By position and not by pattern: a pattern
 * for "everything up to the closing tag" is the shape of the incomplete sanitization CodeQL warns about, and this is a
 * reading aid for a test, not a sanitizer, so it says what it does.
 */
export function markupOf(source: string): string {
    return without(
        without(without(source, '<!--', '-->'), '<script', '</script>'),
        '<style',
        '</style>',
    );
}

export type Tag = { name: string; attributes: string };

/** The opening tags of a markup with their attribute text; braces and quotes keep a `>` inside a value from ending a tag. */
export function tagsOf(markup: string): Tag[] {
    const tags: Tag[] = [];
    const start = /<([A-Za-z][\w.:-]*)/g;
    for (let match = start.exec(markup); match; match = start.exec(markup)) {
        let depth = 0;
        let quote = '';
        let i = match.index + match[0].length;
        for (; i < markup.length; i++) {
            const char = markup[i];
            if (quote !== '') {
                if (char === quote && markup[i - 1] !== '\\') {
                    quote = '';
                }
            } else if (char === '{') {
                depth++;
            } else if (char === '}') {
                depth--;
            } else if (depth === 0 && (char === '"' || char === "'")) {
                quote = char;
            } else if (depth === 0 && char === '>') {
                break;
            }
        }
        tags.push({
            name: match[1],
            attributes: markup.slice(match.index + match[0].length, i),
        });
        start.lastIndex = Math.max(
            start.lastIndex,
            match.index + match[0].length,
        );
    }

    return tags;
}

/** The first translation key in a label, title or aria-label attribute of a tag, or null. */
export function keyOf(attributes: string): string | null {
    for (const attribute of LABEL_ATTRIBUTES) {
        const found = new RegExp(
            `(?:^|\\s)${attribute}=(?:\\{|")[^]*?\\bt\\(\\s*['"]([\\w.]+)['"]`,
        ).exec(attributes);
        if (found) {
            return found[1];
        }
    }

    return null;
}

function nativeKind(tag: Tag): string | null {
    const attributes = tag.attributes;
    const role = /\brole=["']([\w]+)["']/.exec(attributes)?.[1];
    if (tag.name === 'dialog' || role === 'dialog' || role === 'alertdialog') {
        return 'dialog';
    }
    if (
        tag.name === 'select' ||
        tag.name === 'datalist' ||
        role === 'combobox' ||
        role === 'listbox' ||
        (tag.name === 'input' && /(?:^|\s)list=/.test(attributes))
    ) {
        return 'combobox';
    }
    if (
        /\btype=["']search["']/.test(attributes) ||
        role === 'search' ||
        role === 'searchbox' ||
        /\bpurpose=["']search["']/.test(attributes)
    ) {
        return 'search';
    }

    return null;
}

function surfaceKind(local: string): string {
    const lower = local.toLowerCase();
    for (const kind of [
        'popover',
        'select',
        'combobox',
        'command',
        'dropdown',
        'sheet',
        'dialog',
    ]) {
        if (lower.includes(kind)) {
            return kind === 'sheet' || kind === 'dropdown' ? 'dialog' : kind;
        }
    }

    return 'dialog';
}

/**
 * What a module hands on of the dialog sources: the export names that are one component (`default` of a dialog source,
 * or a name a re-export gave it), and whether it passes on a kit whose parts are used as `<Name.Root>`.
 */
type Surface = { singles: Set<string>; kit: boolean };

/**
 * Whether a file is a dialog source, or re-exports one (`export { default as Modal } from '…/Dialog.svelte'`, also
 * through further modules), and what it hands on. null for any other file.
 */
function surfaceOf(
    graph: Graph,
    file: string,
    trail: Set<string> = new Set(),
): Surface | null {
    if (DIALOG_SOURCES.includes(file)) {
        return { singles: new Set(['default']), kit: false };
    }
    if (file.startsWith(DIALOG_DIR) || PACKAGE_SURFACES.has(file)) {
        return { singles: new Set(), kit: true };
    }
    if (trail.has(file)) {
        return null;
    }
    trail.add(file);
    let result: Surface | null = null;
    for (const { import: one, target } of graph.imports.get(file) ?? []) {
        if (!one.reexport || target === null) {
            continue;
        }
        const from = surfaceOf(graph, target, trail);
        if (from === null) {
            continue;
        }
        result ??= { singles: new Set(), kit: false };
        result.kit ||= from.kit;
        if (one.bindings.length === 0) {
            // export * from '…': the names come along, a default does not.
            for (const name of from.singles) {
                if (name !== 'default') {
                    result.singles.add(name);
                }
            }
        }
        for (const binding of one.bindings) {
            if (
                binding.kind === 'named' &&
                from.singles.has(binding.imported)
            ) {
                result.singles.add(binding.local);
            }
        }
    }

    return result;
}

/** The usages of one file: its surface tags, with their ids. */
export function usagesIn(graph: Graph, file: string): Usage[] {
    const source = graph.sources.get(file);
    // The dialog sources are what the usages are made of, not usages.
    if (
        source === undefined ||
        DIALOG_SOURCES.includes(file) ||
        file.startsWith(DIALOG_DIR)
    ) {
        return [];
    }
    const tags = tagsOf(markupOf(source));
    // Component names this file got from a dialog source (also through a re-export), and the kind each one is.
    const components = new Map<string, { kind: string; root: boolean }>();
    const dynamic: string[] = [];
    for (const { import: one, target } of graph.imports.get(file) ?? []) {
        if (target === null || one.reexport) {
            continue;
        }
        const surface = surfaceOf(graph, target);
        if (surface === null) {
            continue;
        }
        if (one.dynamic) {
            dynamic.push(one.from);
            continue;
        }
        for (const binding of one.bindings) {
            if (binding.local === '' || binding.kind === 'side-effect') {
                continue;
            }
            // A default import of a dialog source is the component, and so is a name a re-export gave one; the
            // part of a kit or a namespace is used as `<Name.Root`.
            const single =
                (binding.kind === 'default' &&
                    surface.singles.has('default')) ||
                (binding.kind === 'named' &&
                    surface.singles.has(binding.imported));
            components.set(binding.local, {
                kind: surfaceKind(binding.local),
                root: !single,
            });
        }
    }

    const found: { kind: string; key: string | null }[] = [];
    for (const tag of tags) {
        const [name] = tag.name.split('.');
        const component = components.get(name);
        if (component) {
            const isRoot = tag.name.includes('.')
                ? tag.name.endsWith('.Root')
                : !component.root || name.endsWith('Root');
            if (isRoot) {
                found.push({
                    kind: component.kind,
                    key: keyOf(tag.attributes),
                });
            }
            continue;
        }
        const kind = nativeKind(tag);
        if (kind) {
            found.push({ kind, key: keyOf(tag.attributes) });
        }
    }
    // A dynamic import is loaded when something asks for it; which tag then shows it is not in the source. The usage is
    // the file's, named `dynamic`, and a case has to cover it.
    for (const _ of dynamic) {
        found.push({ kind: 'dialog', key: 'dynamic' });
    }

    const counts = new Map<string, number>();
    const usages: Usage[] = [];
    let index = 0;
    for (const { kind, key } of found) {
        index++;
        const base = `${file}#${kind}:${key ?? `n${index}`}`;
        const seen = (counts.get(base) ?? 0) + 1;
        counts.set(base, seen);
        usages.push({ id: seen === 1 ? base : `${base}~${seen}`, file, kind });
    }

    return usages;
}

/** Every dialog, search field and combobox of the files the application can reach. */
export function findUsages(root: string): Usage[] {
    const graph = buildGraph(root);

    return [...reachable(graph)]
        .sort()
        .flatMap((file) => usagesIn(graph, file));
}

/**
 * What is wrong with the list of covered usages: usages without a case, and covered ids that name no usage (a
 * rename, a dialog that went away). An empty list means the cases cover every usage.
 */
export function problems(root: string, covered: string[]): string[] {
    const usages = findUsages(root);
    const known = new Set(usages.map((usage) => usage.id));
    const found: string[] = [];
    for (const usage of usages) {
        if (!covered.includes(usage.id)) {
            found.push(
                `${usage.id} is a ${usage.kind} and no keyboard case names it in \`covers\` (e2e/support/keyboard-cases.ts)${
                    usage.id.includes(':dynamic')
                        ? '; it is loaded with a dynamic import, so the guard cannot tell which tag shows it'
                        : ''
                }`,
            );
        }
    }
    for (const id of covered) {
        if (!known.has(id)) {
            found.push(
                `a keyboard case covers ${id}, which is no dialog, search field or combobox of the source`,
            );
        }
    }

    return found;
}
