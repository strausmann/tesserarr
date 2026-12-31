<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Console\Commands\StartCommand;
use App\Runtime\RequiredMailer;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;

/** @param array<string, string> $env */
function artisanWith(array $env, string ...$command): Process
{
    $process = new Process([PHP_BINARY, 'artisan', ...$command], base_path(), [
        'APP_ENV' => 'local',
        'DB_PASSWORD' => (string) config('database.connections.pgsql.password'),
        'QUEUE_CONNECTION' => 'database',
        ...$env,
    ], null, 60);
    $process->run();

    return $process;
}

it('takes the three supported mailers and, on a developer machine, log and array', function (mixed $mailer, string $environment, bool $allowed) {
    $problem = RequiredMailer::problem(new Repository(['mail' => ['default' => $mailer]]), $environment);

    $allowed ? expect($problem)->toBeNull() : expect($problem)->toContain('MAIL_MAILER must be tesserarr, jmap or smtp');
})->with([
    ['tesserarr', 'production', true],
    ['jmap', 'production', true],
    ['smtp', 'production', true],
    ['log', 'local', true],
    ['array', 'testing', true],
    ['log', 'production', false],
    ['array', 'production', false],
    ['failover', 'production', false],
    ['roundrobin', 'local', false],
    ['sendmail', 'local', false],
    ['ses', 'production', false],
    ['postmark', 'production', false],
    ['resend', 'production', false],
    ['SMTP', 'production', false],
    [null, 'production', false],
]);

it('takes a MAIL_URL only when it still means SMTP', function (string $url, bool $allowed) {
    $config = new Repository(['mail' => ['default' => 'smtp', 'mailers' => ['smtp' => ['transport' => 'smtp', 'url' => $url]]]]);
    $problem = RequiredMailer::problem($config, 'production');

    $allowed ? expect($problem)->toBeNull() : expect($problem)->toContain('MAIL_URL must start with smtp://')->not->toContain('secret');
})->with([
    ['', true],
    ['smtp://user:secret@relay.example.invalid:465', true],
    ['sendmail://user:secret@relay.example.invalid', false],
    ['log://user:secret@relay.example.invalid', false],
    ['failover://user:secret@relay.example.invalid', false],
    ['smtp://user:secret@relay.example.invalid?driver=log', false],
    ['relay.example.invalid', false],
]);

it('leaves no other mailer of the framework in the configuration', function (string $environment, array $mailers) {
    $show = artisanWith(['APP_ENV' => $environment, 'XDG_CONFIG_HOME' => sys_get_temp_dir()], 'tinker', '--execute', 'echo implode(",", array_keys(config("mail.mailers")));');

    $names = explode(',', trim($show->getOutput()));
    sort($names);
    expect($names)->toBe($mailers);
})->with([
    'production' => ['production', ['jmap', 'smtp', 'tesserarr']],
    'local' => ['local', ['array', 'jmap', 'log', 'smtp', 'tesserarr']],
]);

it('cannot be asked for failover or sendmail', function (string $mailer) {
    expect(fn () => Mail::mailer($mailer))->toThrow(InvalidArgumentException::class, "Mailer [{$mailer}] is not defined.");
})->with(['failover', 'roundrobin', 'sendmail', 'ses', 'postmark', 'resend']);

it('ends the start, its check and the migration with the exit code of a bad configuration', function (string $mailer, string ...$command) {
    $process = artisanWith(['MAIL_MAILER' => $mailer, 'DB_HOST' => 'nowhere.invalid'], ...$command);

    expect($process->getExitCode())->toBe(StartCommand::BAD_CONFIGURATION)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('MAIL_MAILER must be tesserarr, jmap or smtp');
})->with([
    ['failover', 'tesserarr:start', '--check'],
    ['sendmail', 'tesserarr:start', '--check'],
    ['sendmail', 'tesserarr:start'],
    ['failover', 'tesserarr:migrate'],
]);

it('does not start a worker with an unsupported mailer', function () {
    $process = artisanWith(['MAIL_MAILER' => 'sendmail'], 'queue:work', '--once', '--stop-when-empty', '--sleep=0');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('MAIL_MAILER must be tesserarr, jmap or smtp');
});

it('starts with each supported value, and with an empty one', function (string $mailer) {
    expect(artisanWith(['MAIL_MAILER' => $mailer, 'DB_HOST' => 'nowhere.invalid'], 'tesserarr:start', '--check')->getExitCode())->toBe(0);
})->with(['tesserarr', 'jmap', 'smtp', 'log', 'array', '']);
