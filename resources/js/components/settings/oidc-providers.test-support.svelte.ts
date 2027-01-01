// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { OidcProviderRow } from '@/lib/oidc-providers';

// A later answer of the server (new props) must reach the component the way it does in the app.
export const listed = $state({
    providers: [] as OidcProviderRow[],
    errors: {} as Record<string, unknown>,
});
