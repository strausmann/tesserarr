// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { appRequest } from './app-api';

/**
 * Satellites in the interface (Satellites.dc.html). The page lists them from
 * its Inertia props; registering, probing and revoking go through the session
 * API. A new satellite's token arrives in one JSON answer and lives only in the
 * page's memory until the page is left: never in the URL, history or storage.
 */

export type SatelliteState =
    | 'online'
    | 'stale'
    | 'offline'
    | 'revoked'
    | 'waiting';

export type SatelliteJob = {
    id: number;
    type: string;
    status: string;
    at: string | null;
};

export type SatelliteRow = {
    id: number;
    name: string;
    state: SatelliteState;
    version: string | null;
    protocol: number | null;
    capabilities: string[];
    roots: string[];
    active_job_ids: number[];
    finished_job_ids: number[];
    registered_at: string | null;
    last_seen_at: string | null;
    token_last_used_at: string | null;
    last_job: SatelliteJob | null;
    shares: string[];
};

export const REGISTER_URL = '/api/v1/app/satellites';

export type RegisterResult =
    | { ok: true; satellite: SatelliteRow; plainText: string }
    | { ok: false; reason: 'validation'; errors: Record<string, string> }
    | {
          ok: false;
          reason: 'confirmation' | 'signed_out' | 'throttled' | 'failed';
      };

/** Registers a satellite. Never throws. */
export async function registerSatellite(
    name: string,
    send?: typeof fetch,
): Promise<RegisterResult> {
    let response: Response;
    try {
        response = await appRequest(REGISTER_URL, 'POST', { name }, send);
    } catch {
        return { ok: false, reason: 'failed' };
    }
    const body = (await response.json().catch(() => ({}))) as Record<
        string,
        unknown
    >;

    if (response.status === 201 && typeof body.plain_text === 'string') {
        return {
            ok: true,
            satellite: body.satellite as SatelliteRow,
            plainText: body.plain_text,
        };
    }
    if (response.status === 422) {
        const errors: Record<string, string> = {};
        for (const [field, messages] of Object.entries(
            (body.errors ?? {}) as Record<string, string[]>,
        )) {
            errors[field.split('.')[0]] = Array.isArray(messages)
                ? String(messages[0])
                : String(messages);
        }

        return { ok: false, reason: 'validation', errors };
    }
    if (response.status === 403 && body.error === 'confirmation_required') {
        return { ok: false, reason: 'confirmation' };
    }
    if (response.status === 401) {
        return { ok: false, reason: 'signed_out' };
    }
    // The rate limit (throttle): the toast of appFetch says so, with the wait; the page reports no fault.
    if (response.status === 429) {
        return { ok: false, reason: 'throttled' };
    }

    return { ok: false, reason: 'failed' };
}

export type ProbeResult = 'sent' | 'revoked' | 'throttled' | 'failed';

/** Sends a probe job: harmless, it only asks the satellite to answer. */
export async function probeSatellite(
    id: number,
    send?: typeof fetch,
): Promise<ProbeResult> {
    try {
        const response = await appRequest(
            `${REGISTER_URL}/${id}/probe`,
            'POST',
            undefined,
            send,
        );
        if (response.status === 202) {
            return 'sent';
        }
        if (response.status === 429) {
            return 'throttled';
        }

        return response.status === 409 ? 'revoked' : 'failed';
    } catch {
        return 'failed';
    }
}

/** Revokes a satellite. Resolves true when it is gone (also when it was gone already), 'throttled' at the rate limit. */
export async function revokeSatellite(
    id: number,
    send?: typeof fetch,
): Promise<boolean | 'throttled'> {
    try {
        const response = await appRequest(
            `${REGISTER_URL}/${id}`,
            'DELETE',
            undefined,
            send,
        );

        if (response.status === 429) {
            return 'throttled';
        }

        return response.status === 204 || response.status === 404;
    } catch {
        return false;
    }
}

/** How the state is drawn: a shape and a colour (never colour alone). */
export type Kind = 'ok' | 'warn' | 'bad' | 'none';

export function kindOf(state: SatelliteState): Kind {
    return {
        online: 'ok',
        stale: 'warn',
        offline: 'bad',
        revoked: 'none',
        waiting: 'none',
    }[state] as Kind;
}

const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60],
    ['second', 1],
];

/** "3 s ago" / "vor 3 s" in the given language; "–" for no time. */
export function ago(iso: string | null, now: Date, locale: string): string {
    if (!iso) {
        return '–';
    }
    const seconds = Math.max(
        0,
        Math.round((now.getTime() - new Date(iso).getTime()) / 1000),
    );
    const format = new Intl.RelativeTimeFormat(locale, {
        numeric: 'always',
        style: 'narrow',
    });
    const [unit, size] =
        UNITS.find(([, s]) => seconds >= s) ?? UNITS[UNITS.length - 1];

    return format.format(-Math.floor(seconds / size), unit);
}

/**
 * The compose file for the machine with the media. The token is not in it: it
 * goes into a file next to it, which the container reads as a Docker secret
 * (an environment variable shows in every container listing).
 */
export function composeFor(opts: {
    centralUrl: string;
    version: string;
    roots: string;
}): string {
    return [
        'services:',
        '  tesserarr-satellite:',
        `    image: docker.io/bstrausmann/tesserarr:${opts.version}`,
        '    command: ["satellite"]',
        '    restart: unless-stopped',
        // The satellite only reads media and calls the central instance: it needs
        // no capability and writes only its health file below /tmp.
        '    security_opt:',
        '      - no-new-privileges:true',
        '    cap_drop:',
        '      - ALL',
        '    read_only: true',
        '    tmpfs:',
        '      - /tmp',
        '    environment:',
        '      TESSERARR_ROLE: satellite',
        `      TESSERARR_CENTRAL_URL: ${opts.centralUrl}`,
        '      TESSERARR_SATELLITE_TOKEN_FILE: /run/secrets/tesserarr_satellite_token',
        `      TESSERARR_SATELLITE_ROOTS: ${opts.roots}`,
        '    secrets:',
        '      - tesserarr_satellite_token',
        '    volumes:',
        '      - /srv/media:/media:ro',
        'secrets:',
        '  tesserarr_satellite_token:',
        '    file: ./tesserarr_satellite_token',
    ].join('\n');
}
