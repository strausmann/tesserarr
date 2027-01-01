<?php

declare(strict_types=1);

use App\Broadcasting\SatelliteStatusAnnouncer;
use App\Indexing\IndexSchedule;
use App\Invitations\InvitationPruner;
use App\Mail\MailSendLedger;
use App\Runtime\InstanceRole;
use App\Satellites\SatelliteJobs;
use App\Support\ExpiredCacheRows;
use App\Support\SelfTest\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Whether a newer release of Tesserarr exists (App\Updates\ReleaseCheck),
// shown to the operator under "About"; a no-op unless
// TESSERARR_RELEASE_CHECK=true. Central instance only: a satellite has no
// interface to show it and only an array cache to keep it in. The lock is
// released after 10 minutes, so a crashed run does not block the next day.
if (app(InstanceRole::class) === InstanceRole::Central) {
    Schedule::command('tesserarr:release-check')->everySixHours()->withoutOverlapping(10);
    // An unconfirmed account address holds its blind index for 24 hours at
    // most (App\Privacy\EmailConfirmation).
    Schedule::command('tesserarr:email:release-expired')->hourly()->withoutOverlapping(10);
    // Stored PGP keys of which nothing is noted yet (App\Mail\UncheckedKeys), a few per run.
    Schedule::command('tesserarr:pgp:check-keys')->everyFiveMinutes()->withoutOverlapping(10);
    // The audit entries older than audit.retention_days (App\Audit\AuditPruner, ADR-0021), once a day in the night;
    // an unclear period deletes nothing. The lock is released after 60 minutes, so a crashed run does not block the next day.
    Schedule::command('tesserarr:audit:prune')->dailyAt('03:17')->withoutOverlapping(60);
    // Invitations that ended long ago (App\Invitations\InvitationPruner), once a day in the night.
    Schedule::call(fn () => app(InvitationPruner::class)->prune())->name('invitations-prune')->dailyAt('03:27')->withoutOverlapping(10);
    // The database cache keeps an expired row until the same key is read again (App\Support\ExpiredCacheRows): folder names
    // of an instance are meant for 30 seconds, the records of the mails a send began for (MailSendLedger) for 30 days.
    Schedule::call(fn () => app(ExpiredCacheRows::class)->prune())->name('cache-prune-expired')->everyMinute()->withoutOverlapping(10);
    // Expired sessions go on a schedule and not only by the lottery of a request (config/session.php), which may not
    // come for a long time on a quiet instance, or only rarely between many requests.
    Schedule::call(fn () => app('session')->driver()->getHandler()->gc((int) config('session.lifetime') * 60))->name('session-prune-expired')->everyTenMinutes()->withoutOverlapping(10);
    // Failed jobs are pruned before the record of their mail expires: a mail that failed is looked at within
    // that time (the self-test warns for 7 days), and `queue:retry` after it would send without the record of the first attempt.
    // Only where failed jobs are kept: the null driver cannot prune and the command would fail every night.
    if (! in_array(config('queue.failed.driver'), [null, 'null'], true)) {
        Schedule::command('queue:prune-failed', ['--hours' => MailSendLedger::FAILED_JOBS_KEPT_HOURS])->dailyAt('03:47')->withoutOverlapping(10);
    }
    // A job a satellite claimed and never answered expires after 5 minutes
    // (App\Satellites\SatelliteJobs::expireStale); a silent satellite cannot do it itself.
    Schedule::call(fn () => app(SatelliteJobs::class)->expireStale())->name('satellite-jobs-expire')->everyMinute()->withoutOverlapping(10);
    // Folder names a satellite sent and no page read are not kept (App\Satellites\SatelliteJobs::dropUnreadFolders).
    Schedule::call(fn () => app(SatelliteJobs::class)->dropUnreadFolders())->name('satellite-folders-drop')->everyMinute()->withoutOverlapping(10);

    // A satellite that went silent writes nothing: the sweep announces its new state to the open pages (task 22).
    Schedule::call(fn () => app(SatelliteStatusAnnouncer::class)->sweep())->name('satellite-status-sweep')->everyMinute()->withoutOverlapping(10);

    // The scheduler leaves a mark every minute; the self-test fails when it is more than two minutes old (task 23).
    Schedule::call(fn () => app(Heartbeat::class)->beat('scheduler'))->name('heartbeat-scheduler')->everyMinute();

    // The folder index of every media share: incremental every 6 hours, full weekly (task 18a).
    IndexSchedule::register(Schedule::getFacadeRoot());
}
