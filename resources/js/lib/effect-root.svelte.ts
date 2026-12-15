// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Runs `fn` as the root of its own effects and returns the function that ends them: what a component does
 * for its lifetime, for a test of a rune-based helper (`$effect.root` only exists in `.svelte.ts` files).
 */
export function effectRoot(fn: () => void): () => void {
    return $effect.root(fn);
}
