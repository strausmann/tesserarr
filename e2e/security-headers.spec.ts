// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { signInAs } from './support/gate';
import { expect, test } from './support/test';

// The security headers and the enforced Content Security Policy (ADR-0023,
// App\Http\Security\SecurityHeaders, docker/Caddyfile), checked against the
// built image in a real browser. What the headers say is pinned in
// tests/Feature/Security/SecurityHeadersTest.php; here the browser has the
// say: whether an injected script runs, whether another origin can frame the
// interface, whether a link leaks the address of the page, whether a file the
// web server answers itself carries the set.
//
// The other specs need none of this: the `test` of ./support/test fails every
// one of them when the browser reports a violation on a page it visits.

const ATTACKER = 'http://attacker.example.invalid';

const base = new URL(process.env.E2E_BASE_URL ?? 'http://127.0.0.1:8080');

/** The value of a directive in a policy: its sources, split on spaces. */
function sources(policy: string, directive: string): string[] {
    const part = policy.split('; ').find((d) => d.startsWith(`${directive} `));

    return part === undefined ? [] : part.split(' ').slice(1);
}

test('a page carries the enforced policy: no unsafe script rule, no framing, no sniffing, a private referrer', async ({
    request,
}) => {
    const response = await request.get('/login');
    const headers = response.headers();
    const policy = headers['content-security-policy'] ?? '';

    expect(headers['content-security-policy-report-only']).toBeUndefined();
    expect(sources(policy, 'script-src')).toEqual(["'self'"]);
    expect(policy).not.toContain('unsafe-inline');
    expect(policy).not.toContain('unsafe-eval');
    expect(sources(policy, 'frame-ancestors')).toEqual(["'none'"]);
    expect(sources(policy, 'object-src')).toEqual(["'none'"]);
    expect(sources(policy, 'base-uri')).toEqual(["'none'"]);
    expect(headers['x-content-type-options']).toBe('nosniff');
    expect(headers['x-frame-options']).toBe('DENY');
    expect(headers['referrer-policy']).toBe('same-origin');
    expect(headers['permissions-policy']).toContain(
        'publickey-credentials-get=(self)',
    );
    // The test instance speaks plain http: nothing may claim https for it.
    expect(headers['strict-transport-security']).toBeUndefined();
    // A page that names a nonce is never kept for somebody else.
    expect(headers['cache-control']).toMatch(/private/);

    // The header block of the built page stays under the 4 KiB buffer of a default nginx in front: a Link
    // header with an entry (and the nonce) per asset made it answer 502, "upstream sent too big header".
    expect(headers.link).toBeUndefined();
    const size = Object.entries(headers).reduce(
        (sum, [name, value]) => sum + name.length + value.length + 4,
        0,
    );
    expect(size).toBeLessThan(3072);
});

test('the one inline element of a page carries the nonce of its own answer, and every answer a new one', async ({
    page,
    request,
}) => {
    const response = await page.goto('/login');
    const nonce =
        /'nonce-([^']+)'/.exec(
            response?.headers()['content-security-policy'] ?? '',
        )?.[1] ?? '';
    expect(nonce).not.toBe('');

    const inline = await page.evaluate(() => ({
        styles: [...document.querySelectorAll('style')].map((e) => e.nonce),
        scripts: [...document.querySelectorAll('script:not([src])')].map((e) =>
            e.getAttribute('type'),
        ),
    }));
    expect(inline.styles.length).toBeGreaterThan(0);
    for (const styleNonce of inline.styles) {
        expect(styleNonce).toBe(nonce);
    }
    // No inline script on a page: the only script without a source is the JSON of Inertia, which is no script.
    for (const type of inline.scripts) {
        expect(type).toBe('application/json');
    }

    const again = await request.get('/login');
    const second = /'nonce-([^']+)'/.exec(
        again.headers()['content-security-policy'] ?? '',
    )?.[1];
    expect(second).toBeDefined();
    expect(second).not.toBe(nonce);
});

test('a script, a handler, an eval and a style attribute injected into the page do not run', async ({
    page,
    policyViolations,
}) => {
    const reached: string[] = [];
    await page.route(`${ATTACKER}/**`, (route) => {
        reached.push(route.request().url());

        return route.fulfill({ contentType: 'text/javascript', body: '' });
    });
    // A script of the page's own origin: allowed to run, but eval and new Function inside it are not.
    await page.route('**/_probe/eval.js', (route) =>
        route.fulfill({
            contentType: 'text/javascript',
            body: [
                "try { window.__eval = String(eval('1 + 1')); } catch { window.__eval = 'blocked'; }",
                "try { window.__newFunction = String(new Function('return 2')()); } catch { window.__newFunction = 'blocked'; }",
            ].join('\n'),
        }),
    );
    await page.goto('/login');

    const outcome = await page.evaluate(async () => {
        const w = window as unknown as Record<string, unknown>;

        const script = document.createElement('script');
        script.textContent = 'window.__inlineScript = "ran"';
        document.head.append(script);

        const foreign = document.createElement('script');
        foreign.src = 'http://attacker.example.invalid/steal.js';
        document.head.append(foreign);

        const link = document.createElement('a');
        link.id = 'injected';
        link.setAttribute('onclick', 'window.__handler = "ran"');
        link.textContent = 'injected';
        document.body.append(link);
        link.click();

        // A script of this origin is allowed; what it does with eval is not (served below).
        const ownScript = document.createElement('script');
        ownScript.src = '/_probe/eval.js';
        document.head.append(ownScript);

        const styled = document.createElement('div');
        styled.id = 'styled';
        styled.setAttribute('style', 'color: red');
        document.body.append(styled);

        // Violations are events: give them their turn before reading.
        await new Promise((resolve) => setTimeout(resolve, 300));

        return {
            inlineScript: w.__inlineScript ?? 'blocked',
            handler: w.__handler ?? 'blocked',
            eval: w.__eval ?? 'no answer',
            newFunction: w.__newFunction ?? 'no answer',
            styleApplied: getComputedStyle(styled).color === 'rgb(255, 0, 0)',
        };
    });

    expect(outcome).toEqual({
        inlineScript: 'blocked',
        handler: 'blocked',
        eval: 'blocked',
        newFunction: 'blocked',
        styleApplied: false,
    });
    expect(reached).toEqual([]);

    // Each one was refused by its own rule: the browser said so.
    const refused = policyViolations.take().join('\n');
    for (const directive of [
        'script-src-elem refused inline',
        'script-src-elem refused http://attacker.example.invalid/steal.js',
        'script-src-attr refused inline',
        'style-src-attr refused inline',
        // eval and new Function: the policy has no 'unsafe-eval'.
        'script-src refused eval',
    ]) {
        expect(refused, directive).toContain(directive);
    }
});

test('another origin cannot show the interface in a frame, by frame-ancestors alone', async ({
    page,
    policyViolations,
}) => {
    // X-Frame-Options catches the same case; it is taken off the answer so that only the policy can refuse.
    await page.route(`${base.origin}/login`, async (route) => {
        const response = await route.fetch();
        const headers = { ...response.headers() };
        delete headers['x-frame-options'];
        await route.fulfill({ response, headers });
    });
    await page.route(`${ATTACKER}/**`, (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><iframe id="trap" src="${base.origin}/login" width="600" height="400"></iframe>`,
        }),
    );
    await page.goto(`${ATTACKER}/`);

    await expect
        .poll(
            () =>
                page
                    .frames()
                    .filter((frame) => frame !== page.mainFrame())
                    .map((frame) => frame.url()),
            { message: 'the frame must end on the browser error page' },
        )
        .toEqual(['chrome-error://chromewebdata/']);
    // The browser says which rule refused it; anything else is another defect.
    await expect
        .poll(() => policyViolations.peek().join('\n'))
        .toContain("frame-ancestors 'none'");
    // Expected: the refusal by frame-ancestors, and nothing else. Anything the browser reported besides it is a
    // defect and makes the test red (the violation guard of ./support/test).
    const reported = policyViolations.take();
    const others = reported.filter((line) => !line.includes('frame-ancestors'));
    expect(
        others,
        'violations other than the expected frame-ancestors',
    ).toEqual([]);
});

test('a link to another origin sends no Referer, from a page of the interface; without the header it would', async ({
    page,
    context,
}) => {
    const referers: Array<string | undefined> = [];
    await context.route(`${ATTACKER}/**`, (route) => {
        referers.push(route.request().headers()['referer']);

        return route.fulfill({
            contentType: 'text/html',
            body: '<p>landed</p>',
        });
    });
    const clickOut = async (): Promise<void> => {
        await page.evaluate(() => {
            const link = document.createElement('a');
            link.id = 'out';
            link.href = 'http://attacker.example.invalid/landing';
            link.textContent = 'out';
            document.body.append(link);
        });
        await page.locator('#out').click();
        await page.waitForURL(`${ATTACKER}/landing`);
    };

    // An invitation link of the interface (the token in the fragment).
    await page.goto('/invite#invitation-token-for-test');
    await clickOut();

    // The control: a document of the same origin without the header sends the origin at least.
    await page.route('**/_probe/no-referrer-policy**', (route) =>
        route.fulfill({ contentType: 'text/html', body: '<p>probe</p>' }),
    );
    await page.goto('/_probe/no-referrer-policy?token=secret-in-the-query');
    await clickOut();

    expect(referers).toEqual([undefined, `${base.origin}/`]);
});

test('the browser holds the permissions the interface needs and none it does not', async ({
    page,
}) => {
    await page.goto('/login');

    const allowed = await page.evaluate(() => {
        // Chromium still names it `featurePolicy`; the answer is that of the Permissions-Policy header.
        const policy = (
            document as unknown as {
                featurePolicy: { allowsFeature: (name: string) => boolean };
            }
        ).featurePolicy;

        return Object.fromEntries(
            [
                'publickey-credentials-get',
                'publickey-credentials-create',
                'clipboard-write',
                'camera',
                'microphone',
                'geolocation',
                'payment',
                'usb',
            ].map((name) => [name, policy.allowsFeature(name)]),
        );
    });

    expect(allowed).toEqual({
        'publickey-credentials-get': true,
        'publickey-credentials-create': true,
        'clipboard-write': true,
        camera: false,
        microphone: false,
        geolocation: false,
        payment: false,
        usb: false,
    });
});

test('a file Caddy serves carries nosniff and the defaults, also on a 304', async ({
    page,
    request,
}) => {
    await page.goto('/login');
    const href = await page
        .locator('link[rel="stylesheet"]')
        .first()
        .getAttribute('href');
    expect(href).toMatch(/\/build\/assets\/.+\.css$/);

    const file = await request.get(href ?? '');
    expect(file.status()).toBe(200);
    expect(file.headers()['x-content-type-options']).toBe('nosniff');
    expect(file.headers()['x-frame-options']).toBe('DENY');
    expect(file.headers()['referrer-policy']).toBe('same-origin');
    expect(file.headers()['content-security-policy']).toContain(
        "default-src 'none'",
    );

    const etag = file.headers()['etag'];
    expect(etag, 'Caddy sends an ETag for a file').toBeDefined();
    const notModified = await request.get(href ?? '', {
        headers: { 'If-None-Match': etag ?? '' },
    });
    expect(notModified.status()).toBe(304);
    expect(notModified.headers()['x-content-type-options']).toBe('nosniff');
});

test('what Caddy refuses itself carries nosniff, and a missing file answers with the page rules of PHP', async ({
    request,
}) => {
    const tooLarge = await request.post('/api/v1/ping', {
        data: 'x'.repeat(2 * 1024 * 1024 + 1),
        headers: { 'Content-Type': 'text/plain' },
    });
    expect(tooLarge.status()).toBe(413);
    expect(tooLarge.headers()['x-content-type-options']).toBe('nosniff');
    expect(tooLarge.headers()['content-security-policy']).toContain(
        'frame-ancestors',
    );

    const missing = await request.get('/build/assets/missing-file.js');
    expect(missing.status()).toBe(404);
    expect(missing.headers()['x-content-type-options']).toBe('nosniff');
    const policy = missing.headers()['content-security-policy'] ?? '';
    const nonce = /'nonce-([^']+)'/.exec(policy)?.[1] ?? '';
    expect(nonce).not.toBe('');
    // The error page paints with a stylesheet of this origin and no inline style at all.
    const body = await missing.text();
    expect(body).toContain('error-page.css');
    expect(body).not.toContain('<style');
});

test('the API reference has its own policy; no other page shares its relaxed style rule', async ({
    page,
}) => {
    await signInAs(page, 'operator');

    const reference = await page.goto('/docs/api');
    const policy = reference?.headers()['content-security-policy'] ?? '';
    const nonce = /script-src [^;]*'nonce-([^']+)'/.exec(policy)?.[1] ?? '';
    expect(nonce).not.toBe('');
    expect(sources(policy, 'script-src')).toEqual([
        "'self'",
        `'nonce-${nonce}'`,
    ]);
    expect(sources(policy, 'style-src')).toEqual(["'self'", "'unsafe-inline'"]);
    expect(sources(policy, 'connect-src')).toEqual(["'self'"]);
    // The start script is the one inline script, with this nonce.
    expect(
        await page.evaluate(() =>
            [
                ...document.querySelectorAll<HTMLScriptElement>(
                    'script:not([src])',
                ),
            ].map((e) => e.nonce),
        ),
    ).toContain(nonce);

    for (const path of ['/dashboard', '/account', '/tokens']) {
        const other = await page.goto(path);
        expect(other?.headers()['content-security-policy'], path).not.toContain(
            'unsafe-inline',
        );
    }
});

test('an error answer to a visit is shown whole and styled, in the frame Inertia opens, without a violation', async ({
    page,
    request,
}) => {
    // The page of a real 404, as the instance writes it; handed back as the answer to one visit.
    const errorPage = await (await request.get('/_p10-no-such-page')).text();
    expect(errorPage).toContain('error-page.css');
    await page.setViewportSize({ width: 1440, height: 900 });
    await signInAs(page, 'operator');
    await page.goto('/dashboard');
    await page.route('**/tokens', (route) =>
        route.request().headers()['x-inertia'] === undefined
            ? route.continue()
            : route.fulfill({
                  status: 500,
                  contentType: 'text/html; charset=utf-8',
                  body: errorPage,
              }),
    );

    await page.locator('a[href$="/tokens"]').first().click();

    // Inertia shows the answer in an iframe that inherits the policy of the page: a nonce of the answer
    // would not match there, a stylesheet of this origin does.
    const frame = page.frameLocator('iframe');
    await expect(frame.locator('h1')).toHaveText('404');
    await expect
        .poll(() =>
            frame
                .locator('h1')
                .evaluate((h) => getComputedStyle(h).borderRightWidth),
        )
        .not.toBe('0px');
});

test('the 400 of a refused host is styled by the stylesheet of the origin it is shown from', async ({
    page,
    request,
}) => {
    // The page the instance writes for a host it does not know (TrustedHosts, 400): its stylesheet link has no
    // host to build from. As "http:/error-page.css" an https page reads it as the host "error-page.css".
    const refused = await request.get('/login', {
        headers: { Host: 'refused.example.invalid' },
    });
    expect(refused.status()).toBe(400);
    const html = await refused.text();
    expect(html).toContain('<link rel="stylesheet" href="/error-page.css">');
    const css = await (await request.get('/error-page.css')).text();
    const policy = refused.headers()['content-security-policy'] ?? '';

    // Shown as a browser sees it behind a proxy with the wrong APP_URL: an https origin of that host.
    await page.route('https://refused.example.invalid/**', async (route) => {
        const path = new URL(route.request().url()).pathname;
        await (path === '/error-page.css'
            ? route.fulfill({
                  status: 200,
                  contentType: 'text/css',
                  body: css,
              })
            : route.fulfill({
                  status: 400,
                  contentType: 'text/html; charset=utf-8',
                  headers: { 'content-security-policy': policy },
                  body: html,
              }));
    });
    await page.goto('https://refused.example.invalid/login');

    await expect(page.locator('h1')).toHaveText('400');
    await expect
        .poll(() =>
            page
                .locator('h1')
                .evaluate((h) => getComputedStyle(h).borderRightWidth),
        )
        .not.toBe('0px');
});

test('the fixture of the suite sees a violation on a page of a context the test made itself (self-test)', async ({
    browser,
    policyViolations,
}) => {
    // What the fixture sees, it fails the test for at the end (support/test.ts); here the test takes it and
    // shows that it was seen, in a context from `browser.newContext()` as the specs make them. A fixture that
    // watched nothing would leave this list empty, and every other test would pass without a guard.
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto('/login');
    await page.evaluate(async () => {
        const script = document.createElement('script');
        script.textContent = 'void 0';
        document.head.append(script);
        await new Promise((resolve) => setTimeout(resolve, 300));
    });
    await context.close();

    expect(policyViolations.take().join('\n')).toContain(
        'script-src-elem refused inline',
    );
});

test('every spec takes its test from ./support/test, so the violation guard cannot be skipped', () => {
    // A source scan, because there is no behaviour to test: a spec that takes `test` from Playwright runs
    // without the guard and nothing at run time says so. It reads the whole text, not line by line, so a
    // wrapped import is seen; comments are cut first, so one cannot hide or fake an import. Strings and
    // template literals are not told apart from code; the message names the file.
    const dir = fileURLToPath(new URL('.', import.meta.url));
    const imports = /import\s+(type\s+)?([^'";]*?)\s+from\s+['"]([^'"]+)['"]/g;
    const offenders: string[] = [];
    for (const name of readdirSync(dir).filter((f) => f.endsWith('.spec.ts'))) {
        const source = readFileSync(`${dir}${name}`, 'utf8')
            .replace(/\/\*[\s\S]*?\*\//g, '')
            .replace(/(^|[^:])\/\/.*$/gm, '$1');
        let sharedTest = false;
        for (const [, typeOnly, names, from] of source.matchAll(imports)) {
            const takesTest =
                typeOnly === undefined && /\btest\b|\*/.test(names);
            if (
                from === '@playwright/test' &&
                typeOnly === undefined &&
                /\btest\b|\bdefault\b|\*/.test(names)
            ) {
                offenders.push(`e2e/${name}: takes test from Playwright`);
            }
            if (from === './support/test' && takesTest) {
                sharedTest = true;
            }
        }
        // Not importing a `test` at all is fine for a file without tests; a spec has some.
        if (!sharedTest && /\btest(\.describe)?\(/.test(source)) {
            offenders.push(
                `e2e/${name}: does not take test from ./support/test`,
            );
        }
        if (/require\(\s*['"]@playwright\/test['"]\s*\)/.test(source)) {
            offenders.push(`e2e/${name}: requires Playwright directly`);
        }
    }

    expect(offenders, "import { test } from './support/test'").toEqual([]);
});
