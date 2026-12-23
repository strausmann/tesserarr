// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

// The interface texts as the browser tests need them: from lang/en.json and lang/de.json, so a case names a control
// by its key and keeps working in both languages (the browser decides which one the page shows). A reworded text
// is changed in one place, and a key that no longer exists fails the case at once instead of matching nothing.

type Texts = Record<string, string>;

const read = (file: string): Texts =>
    JSON.parse(
        readFileSync(
            fileURLToPath(new URL(`../../lang/${file}`, import.meta.url)),
            'utf8',
        ),
    ) as Texts;

const texts = { en: read('en.json'), de: read('de.json') };

const escape = (value: string) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** The text of a key in one language, with its `:placeholders` filled in. */
export function text(
    key: string,
    language: 'en' | 'de',
    params: Record<string, string> = {},
): string {
    const found = texts[language][key];
    if (found === undefined) {
        throw new Error(`lang/${language}.json has no key "${key}"`);
    }

    return Object.entries(params).reduce(
        (result, [name, value]) => result.replaceAll(`:${name}`, value),
        found,
    );
}

/** A name that matches the text of the key exactly, in English or in German. */
export function label(
    key: string,
    params: Record<string, string> = {},
): RegExp {
    return new RegExp(
        `^(?:${escape(text(key, 'en', params))}|${escape(text(key, 'de', params))})$`,
    );
}

/** A name that starts with the text of the key (a label that carries a suffix such as "(optional)"). */
export function labelStart(
    key: string,
    params: Record<string, string> = {},
): RegExp {
    return new RegExp(
        `^(?:${escape(text(key, 'en', params))}|${escape(text(key, 'de', params))})`,
    );
}

/**
 * A name for a label that carries a name of test data: the placeholder `param` is filled with anything that starts
 * with `prefix`, and the text of the key around it (a closing quote, a verb after the name in German) stays. A cleanup
 * that looks for what an interrupted run left needs this: `labelStart` stops at the end of the filled name and misses
 * "Delete role “E2E role 1a2b”" when it is given "E2E role".
 */
export function labelWith(key: string, param: string, prefix: string): RegExp {
    const mark = '\u0001';
    const pattern = (language: 'en' | 'de') =>
        escape(text(key, language, { [param]: mark })).replace(
            mark,
            () => `${escape(prefix)}.*`,
        );

    return new RegExp(`^(?:${pattern('en')}|${pattern('de')})$`);
}

/** A name that contains the text of the key anywhere (a button whose label is built around it). */
export function labelContains(
    key: string,
    params: Record<string, string> = {},
): RegExp {
    return new RegExp(
        `(?:${escape(text(key, 'en', params))}|${escape(text(key, 'de', params))})`,
    );
}
