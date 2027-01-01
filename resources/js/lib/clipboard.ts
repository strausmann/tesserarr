// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { toast } from 'svelte-sonner';
import { t } from '@/lib/i18n';

/**
 * Copies a text. Over plain http the browser has no clipboard object, so the
 * text is then selected in a hidden field and copied by the older copy
 * command. When neither works, the person is told and the promise is
 * rejected: a button must not look as if it had copied.
 */
export async function copyText(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);

        return;
    } catch {
        // No clipboard object, or the browser refused: the older way below.
    }
    if (!copyBySelection(text)) {
        toast.error(t('common.copy_failed'));
        throw new Error('the text could not be copied');
    }
}

function copyBySelection(text: string): boolean {
    const before = document.activeElement as HTMLElement | null;
    const field = document.createElement('textarea');
    field.value = text;
    field.readOnly = true;
    field.setAttribute('aria-hidden', 'true');
    // Off the screen; 16px keeps iOS from zooming to the focused field.
    field.style.cssText =
        'position:fixed;top:0;left:-9999px;font-size:16px;opacity:0';
    // Next to the button: a dialog does not let the focus out of itself.
    (before?.parentElement ?? document.body).appendChild(field);
    field.focus({ preventScroll: true });
    field.select();
    field.setSelectionRange(0, text.length);
    let copied = false;
    try {
        copied = document.execCommand('copy');
    } catch {
        copied = false;
    }
    field.remove();
    before?.focus({ preventScroll: true });

    return copied;
}
