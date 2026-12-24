<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
| A source test, and what it can and cannot do. Every way that gives a SIGNED-IN account a new access (a passkey, a
| secret, a link, a token, an address, new codes, a password) must lock the account row and check the session's epoch
| under it: App\Mfa\LiveSession::lockAccount (I3 of the review of #276). The tests in
| tests/Feature/Mfa/LiveSessionTest.php show that each known way does it; this one keeps NEW ways of the same kind
| from being forgotten: a file in app/ that writes one of the access markers below must name the step, or be on the list
| of exemptions with its reason.
|
| Two things it checks: that each such file calls the step, and that the step still does what its name promises (locks the
| row AND reads the epoch under it). A call that exists but whose helper lost the epoch check would otherwise pass. It does
| not see WHICH function of a file calls the step: a file with two ways and one call passes (the behavioural test names
| each way).
|
| It reads text, not behaviour: a comment that mentions a marker counts as a write, and a way that is written in other
| words escapes it. No behavioural test is possible here (there is no single place every such write goes through), which
| is why a source test is the second-best choice and the markers are listed openly. The failure names the file.
*/

/** @var array<string, string> a marker of a write that gives an access, with what it is */
const LIVE_SESSION_MARKERS = [
    '/->createToken\(/' => 'an API token',
    '/passkeys\(\)->create\(/' => 'a passkey',
    '/parent::createPasskey\(/' => 'a passkey',
    '/[\'"]two_factor_secret[\'"]\s*=>/' => 'an authenticator secret',
    '/[\'"]two_factor_pending_secret[\'"]\s*=>/' => 'an authenticator secret',
    '/[\'"]pending_email_bidx[\'"]\s*=>/' => 'an address change',
    '/[\'"]code_hash[\'"]\s*=>/' => 'recovery codes',
    '/[\'"]password[\'"]\s*=>\s*\$request->password/' => 'a password',
    '/Identity::query\(\)->create\(|AttachReason::Linked/' => 'a link of an identity',
];

/** @var array<string, string> files that write such a marker without a signed-in account, with the reason */
const LIVE_SESSION_EXEMPT = [
    'app/Invitations/FirstFactor.php' => 'the redemption of an invitation: the account is not signed in, nobody holds a session',
    'app/Testing/E2eLoginController.php' => 'a route that exists only in the end-to-end environment',
    'app/Testing/E2eWorstCaseController.php' => 'a route that exists only in the end-to-end environment: it seeds tokens for accounts nobody is signed in as',
    'app/Satellites/SatelliteRegistrar.php' => 'tokens of a satellite, issued by a registration code, not by an account session',
    'app/Mfa/TotpSecrets.php' => 'the removal by an operator or by the account itself (revoke), not the giving of an access',
    'app/Mfa/FactorReset.php' => 'the operator side of the reset',
    'app/Identity/IdentityLinker.php' => 'link() uses the step; attach() is the redemption and sign-in side',
];

it('keeps every way that gives a signed-in account an access on the live-session step', function () {
    $root = dirname(__DIR__, 3);
    $missing = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        $source = (string) file_get_contents($file->getPathname());
        $kinds = [];
        foreach (LIVE_SESSION_MARKERS as $pattern => $kind) {
            if (preg_match($pattern, $source) === 1) {
                $kinds[] = $kind;
            }
        }
        if ($kinds === [] || str_contains($source, 'LiveSession::lockAccount(') || isset(LIVE_SESSION_EXEMPT[$relative])) {
            continue;
        }
        $missing[] = $relative.' writes '.implode(', ', array_unique($kinds)).' without LiveSession::lockAccount()';
    }

    expect($missing)->toBe([], "Use App\\Mfa\\LiveSession::lockAccount() in the transaction of the write, or list the file with its reason in this test:\n".implode("\n", $missing));
});

it('lists no exemption for a file that is gone', function () {
    $root = dirname(__DIR__, 3);

    foreach (array_keys(LIVE_SESSION_EXEMPT) as $relative) {
        expect(is_file($root.'/'.$relative))->toBeTrue("exempt file {$relative} no longer exists");
    }
});

it('keeps the epoch check inside the step, not only the row lock', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Mfa/LiveSession.php');

    expect($source)->toContain('lockForUpdate()')
        ->and($source)->toContain('SignInEpoch::outdated(')
        ->and($source)->toContain('throw new AuthenticationException');
});
