// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mediaShareFromPlex } from './media-share-from-plex';
import type { ArtboardSpec } from './spec';

// The phone board draws the same servers, folders and controls as the desktop board.
export const mediaShareFromPlexPhone: ArtboardSpec = {
    ...mediaShareFromPlex,
    artboard: 'MediaShare-FromPlex-Phone.dc.html',
    title: 'Medienfreigabe aus Plex übernehmen (Handy)',
    viewport: 'phone',
};
