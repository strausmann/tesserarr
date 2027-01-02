// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The refusal of the last change of the PGP key, for the account page. Saving, removing and letting go of held mail
 * stand in two panels but change the same thing, so there is one refusal between them: whatever is begun next, and
 * leaving the page, takes it away.
 */
export const keyRefusal = $state({
    at: null as 'save' | 'remove' | 'release' | null,
    message: '',
});

export function clearKeyRefusal(): void {
    keyRefusal.at = null;
    keyRefusal.message = '';
}
