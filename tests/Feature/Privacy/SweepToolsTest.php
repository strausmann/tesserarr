<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Sweep\Ledger;
use Tests\Support\Sweep\LogSweeper;
use Tests\Support\Sweep\SessionDecoder;
use Tests\Support\Sweep\TableSweeper;

/*
| The tools of the plain-text sweep (task 23a) against data they have to find:
| a sweep that cannot find a planted needle passes on any application.
*/

const SWEEP_TOOLS_ADDRESS = 'sweep-tools0123@example.invalid';

beforeEach(function () {
    LogSweeper::reset();
    Schema::create('sweep_probe', function ($table) {
        $table->id();
        $table->text('note')->nullable();
        $table->string('label')->nullable();
        $table->jsonb('data')->nullable();
        $table->binary('blob')->nullable();
        $table->integer('count')->default(0);
    });
});

afterEach(fn () => LogSweeper::reset());

it('finds a needle in text, varchar, jsonb and bytea columns, in every form', function (string $column, Closure $value, string $form) {
    $stored = $value(SWEEP_TOOLS_ADDRESS);
    $column === 'blob'
        ? DB::statement("insert into sweep_probe (blob) values (convert_to(?, 'UTF8'))", [$stored])
        : DB::table('sweep_probe')->insert([$column => $stored]);

    $hits = TableSweeper::find(SWEEP_TOOLS_ADDRESS, ['sweep_probe']);

    expect($hits)->toHaveCount(1)->and($hits[0])->toStartWith("sweep_probe.{$column} ({$form}, 1 row)");
})->with([
    'plain in text' => ['note', fn (string $a) => "contact {$a} today", 'plain'],
    'upper case in varchar' => ['label', fn (string $a) => strtoupper($a), 'plain'],
    'url-encoded in text' => ['note', fn (string $a) => 'https://x.example.org/?q='.rawurlencode($a), 'url-encoded'],
    'in jsonb' => ['data', fn (string $a) => json_encode(['_old_input' => ['email' => $a]]), 'plain'],
    'in bytea' => ['blob', fn (string $a) => "raw {$a} raw", 'plain'],
    'base64 in text' => ['note', fn (string $a) => base64_encode('{"email":"'.$a.'"}'), 'base64+1'],
]);

it('finds nothing where the needle is not, and ignores columns of other types', function () {
    DB::table('sweep_probe')->insert(['note' => 'sweep-tools0124@example.invalid', 'count' => 5, 'data' => json_encode(['k' => 'other'])]);

    expect(TableSweeper::find(SWEEP_TOOLS_ADDRESS, ['sweep_probe']))->toBe([])
        ->and(array_column(TableSweeper::columns(['sweep_probe']), 1))->toBe(['note', 'label', 'data', 'blob']);
});

it('takes a percent sign and an underscore of a needle literally', function () {
    DB::table('sweep_probe')->insert(['note' => 'sweepXtools0123@example.invalid']);

    expect(TableSweeper::find('sweep_tools0123@example.invalid', ['sweep_probe']))->toBe([]);
});

it('searches several needles in one pass and names the needle of each hit', function () {
    DB::table('sweep_probe')->insert([['note' => 'one-aaaa1111@example.invalid'], ['note' => 'two-bbbb2222@example.invalid']]);

    $hits = TableSweeper::scan(['one-aaaa1111@example.invalid', 'two-bbbb2222@example.invalid', 'three-cccc3333@example.invalid'], ['sweep_probe']);

    expect(array_keys($hits))->toBe(['one-aaaa1111@example.invalid', 'two-bbbb2222@example.invalid']);
});

it('sees every table of the schema, with no list to keep', function () {
    $tables = array_unique(array_column(TableSweeper::columns(), 0));

    expect($tables)->toContain('users', 'identities', 'jobs', 'failed_jobs', 'sessions', 'cache', 'audit_entries', 'sweep_probe');
});

it('decodes stored sessions, encrypted or not, and finds a needle by path or by value', function (bool $encrypt) {
    config(['session.encrypt' => $encrypt]);
    $session = json_encode(['_token' => 'x', '_old_input' => ['email' => SWEEP_TOOLS_ADDRESS], 'nested' => ['a' => ['b' => 'see '.rawurlencode(SWEEP_TOOLS_ADDRESS)]]]);
    $stored = $encrypt ? app('encrypter')->encrypt($session) : $session;
    DB::table('sessions')->insert(['id' => str_repeat('a', 40), 'payload' => base64_encode($stored), 'last_activity' => time()]);

    expect(SessionDecoder::find(SWEEP_TOOLS_ADDRESS))->toBe(['session aaaaaaaa: _old_input.email', 'session aaaaaaaa: nested.a.b'])
        ->and(SessionDecoder::find('nothing-here@example.invalid'))->toBe([]);
})->with(['encrypted' => true, 'unencrypted' => false]);

it('refuses to pass over a session it cannot read', function () {
    DB::table('sessions')->insert(['id' => str_repeat('b', 40), 'payload' => 'not base64!', 'last_activity' => time()]);

    expect(fn () => SessionDecoder::find(SWEEP_TOOLS_ADDRESS))->toThrow(RuntimeException::class, 'not Base64');
});

it('searches log files below storage/logs, watched files and captured output', function () {
    $dir = sys_get_temp_dir().'/t-sweep-tools-'.bin2hex(random_bytes(3));
    mkdir($dir);
    file_put_contents($dir.'/channel.log', 'warning '.rawurlencode(SWEEP_TOOLS_ADDRESS));
    LogSweeper::watchFile('watched channel', $dir.'/channel.log');
    LogSweeper::capture('worker', 'FAIL for '.SWEEP_TOOLS_ADDRESS);
    LogSweeper::capture('worker', ' and more');

    expect(LogSweeper::find(SWEEP_TOOLS_ADDRESS))->toBe(['watched channel (url-encoded)', 'worker (plain)'])
        ->and(LogSweeper::find('nothing-here@example.invalid'))->toBe([])
        ->and(LogSweeper::bytes())->toBeGreaterThan(30);

    unlink($dir.'/channel.log');
    rmdir($dir);
});

it('records each finding once, with the step it first showed up at, and keeps display names to the transient tables', function () {
    $ledger = new Ledger;
    $address = $ledger->address('flow one');
    $name = $ledger->displayName('flow two');
    DB::table('sweep_probe')->insert(['note' => "{$address} {$name}"]);
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => "x {$name} x", 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);

    $ledger->check('first');
    $ledger->check('second');

    expect($ledger->hits())->toHaveCount(2)->and($ledger->hits()[0])->toStartWith('[first] address of "flow one" in table sweep_probe.note')
        ->and($ledger->hits()[1])->toStartWith('[first] display name of "flow two" in table jobs.payload')
        ->and($ledger->checkpoints())->toBe(2);
});
