// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

// Which source files hold a dialog, a search field or a combobox: the places the keyboard cases of
// e2e/keyboard.spec.ts must cover (issue #11, "every dialog, search and combobox gets a case"). The guard in the spec
// fails when a file shows up here that no case names in `covers`, so a new dialog cannot arrive without its case.
//
// A guard that reads source text. It finds the spellings below and nothing else: a dialog built another way (no
// import of ui/Dialog.svelte) or a search field created in code goes unseen, and a comment that contains the text is
// taken for the thing itself. It exists because the interface has no other list of its dialogs; the cases themselves
// are real browser checks. Files in components/test/ are test pages and not part of the interface.

export type Surface = { file: string; kinds: string[] };

/** What makes a file a surface: a pattern in its source and the name it is reported under. */
export const SURFACE_PATTERNS: { kind: string; pattern: RegExp }[] = [
    {
        kind: 'dialog',
        pattern: /from\s+'@\/components\/ui\/(?:Dialog|SearchDialog)\.svelte'/,
    },
    { kind: 'search field', pattern: /type="search"|role="search(?:box)?"/ },
    { kind: 'combobox', pattern: /role="combobox"|<datalist\b|<Combobox\b/ },
];

/**
 * Surfaces no case can open, each with the reason. The guard checks that the reason still holds: such a file must
 * not be imported anywhere (it is a component no page uses yet), otherwise it is a real surface and needs a case.
 */
export const UNREACHABLE: Record<string, string> = {
    'resources/js/components/ui/SearchDialog.svelte':
        'the phone search dialog; no page imports it yet, so no route shows it. The first page that does needs a case',
};

function files(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) {
            return name === 'test' ? [] : files(path);
        }

        return name.endsWith('.svelte') ? [path] : [];
    });
}

/** The kinds of surface in one source, none when it holds no dialog, search or combobox. */
export function kindsOf(source: string): string[] {
    return SURFACE_PATTERNS.filter(({ pattern }) => pattern.test(source)).map(
        ({ kind }) => kind,
    );
}

/** Every .svelte file under resources/js (without components/test) that holds a surface. */
export function findSurfaces(root: string): Surface[] {
    return files(join(root, 'resources/js')).flatMap((path) => {
        const kinds = kindsOf(readFileSync(path, 'utf8'));

        return kinds.length > 0 ? [{ file: relative(root, path), kinds }] : [];
    });
}

/** Files that import the given component (`ui/SearchDialog.svelte` -> every page that uses it). */
export function importersOf(root: string, component: string): string[] {
    const name = component.split('/').pop()!.replace('.svelte', '');
    const pattern = new RegExp(`from\\s+'@/components/ui/${name}\\.svelte'`);

    return files(join(root, 'resources/js'))
        .filter((path) => pattern.test(readFileSync(path, 'utf8')))
        .map((path) => relative(root, path));
}

/**
 * What is wrong with the list of cases: surfaces without a case, `covers` entries that name no file (a rename), and
 * unreachable entries that stopped being unreachable. An empty list means the cases cover every surface.
 */
export function problems(root: string, covered: string[]): string[] {
    const found: string[] = [];
    for (const { file, kinds } of findSurfaces(root)) {
        if (covered.includes(file)) {
            continue;
        }
        if (file in UNREACHABLE) {
            const users = importersOf(root, file).filter(
                (user) => user !== file,
            );
            if (users.length > 0) {
                found.push(
                    `${file} is listed as unreachable but ${users.join(', ')} import it: add a keyboard case for it`,
                );
            }
            continue;
        }
        found.push(
            `${file} holds a ${kinds.join(' and ')} and no keyboard case names it in \`covers\` (e2e/support/keyboard-cases.ts)`,
        );
    }
    for (const file of covered) {
        if (!existsSync(join(root, file))) {
            found.push(`a keyboard case covers ${file}, which does not exist`);
        }
    }
    for (const file of Object.keys(UNREACHABLE)) {
        if (!existsSync(join(root, file))) {
            found.push(`UNREACHABLE lists ${file}, which does not exist`);
        }
    }

    return found;
}
