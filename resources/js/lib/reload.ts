// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** Loads the current page anew (a function of its own, so a test can watch it). */
export function reload(): void {
    window.location.reload();
}
