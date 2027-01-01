// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** Props that change while the component is mounted, as they do when the page reloads. */
export function reactive<T extends object>(props: T): T {
    const state = $state(props);

    return state;
}
