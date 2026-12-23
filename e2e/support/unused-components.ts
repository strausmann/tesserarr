// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { buildGraph, reachable } from './source-graph';

// A component under resources/js/components or resources/js/layouts that no page reaches along imports is dead
// weight: it is shipped in the kit, scanned by every guard and, when it holds a dialog, asks for a case that no
// route can show (issue #15: "remove the unused starter files"). This guard fails for such a file.
//
// A component that is built ahead of its first page is listed in PLANNED with the place the plan names for it; the
// guard fails for a listed file that a page uses by now (the entry has to go) and for one that no longer exists.
// Reads imports as text (source-graph.ts): a component chosen by name at run time is not seen as used.

export const PLANNED: Record<string, string> = {
    'resources/js/components/ui/Collapsible.svelte':
        'task 7 of the 0.1.0 plan: sections the user can fold, stored per user; the first page that folds one imports it',
    'resources/js/components/ui/SearchDialog.svelte':
        'task 7 of the 0.1.0 plan and the Catalog-Phone artboard ("Suche öffnen"): the phone search as a dialog; no page uses it yet',
};

const KIT_DIRECTORIES = ['resources/js/components/', 'resources/js/layouts/'];

/** What is wrong: components nobody reaches, and entries of PLANNED that are used already or gone. */
export function problems(
    root: string,
    planned: Record<string, string> = PLANNED,
): string[] {
    const graph = buildGraph(root);
    const used = reachable(graph);
    const found: string[] = [];
    for (const file of [...graph.sources.keys()].sort()) {
        if (
            file.endsWith('.svelte') &&
            KIT_DIRECTORIES.some((directory) => file.startsWith(directory)) &&
            !used.has(file) &&
            !(file in planned)
        ) {
            found.push(
                `${file} is imported by no page (directly or through another component): use it or remove it`,
            );
        }
    }
    for (const file of Object.keys(planned)) {
        if (!graph.sources.has(file)) {
            found.push(
                `PLANNED lists ${file}, which does not exist: take the entry out`,
            );
        } else if (used.has(file)) {
            found.push(
                `PLANNED lists ${file}, which a page uses by now: take the entry out`,
            );
        }
    }

    return found;
}
