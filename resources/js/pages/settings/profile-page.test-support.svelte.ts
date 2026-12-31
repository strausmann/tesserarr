// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** A reactive page of Inertia: the server answers with new props, as after a refused save. */
export const page = $state({
    props: {} as Record<string, unknown>,
    url: '/settings/profile',
});
