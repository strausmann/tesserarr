// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** The backups before migrations as the status page gets them (App\Database\Backup\BackupInventory). */
export type BackupInventory = {
    files: {
        name: string;
        created_at: string;
        app_version: string;
        bytes: number;
    }[];
    total_bytes: number;
    keep: number;
    free_bytes: number | null;
    writable: boolean;
    warning: 'not_writable' | 'low_space' | null;
};

const UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

/** "3.2 MB" / "3,2 MB": decimal units, one decimal from KB up. */
export function bytesText(bytes: number, locale: string): string {
    let value = Math.max(0, bytes);
    let unit = 0;
    while (value >= 1000 && unit < UNITS.length - 1) {
        value /= 1000;
        unit++;
    }

    return `${new Intl.NumberFormat(locale, { maximumFractionDigits: unit === 0 ? 0 : 1 }).format(value)} ${UNITS[unit]}`;
}
