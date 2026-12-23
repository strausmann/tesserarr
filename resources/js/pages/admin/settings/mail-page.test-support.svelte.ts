// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// A reactive stand-in for the Inertia page of the mail settings test: a later answer
// of the server (new props) must reach the components the way it does in the app.
export const page = $state({ props: {} as Record<string, unknown>, url: '/' });
