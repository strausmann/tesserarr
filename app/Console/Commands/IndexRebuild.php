<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\AuditAction;
use App\Audit\AuditLogger;
use App\Console\Support\TerminalText;
use App\Execution\PathOutsideShare;
use App\Indexing\IndexRunner;
use App\Indexing\IndexScanFailed;
use App\Indexing\InvalidIndexEntry;
use App\Indexing\ScanAlreadyRunning;
use App\Indexing\ScanMode;
use App\MediaShares\MediaShare;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

final class IndexRebuild extends Command
{
    protected $signature = 'tesserarr:index:rebuild
        {share? : the name or the id of a media share; leave it out to read all of them}
        {--full : read every folder, not only the ones that changed}
        {--path= : read only this folder and the ones below it (with a share)}';

    protected $description = 'Read the folder index of one media share, or of all, again; the scheduler runs this every 6 hours (incremental) and weekly (--full)';

    public function handle(IndexRunner $runner, AuditLogger $audit): int
    {
        $name = $this->argument('share');
        $path = $this->option('path');
        $mode = $this->option('full') ? ScanMode::Full : ScanMode::Incremental;

        if ($path !== null && ! is_string($name)) {
            $this->error('--path needs a media share.');

            return self::FAILURE;
        }

        /** @var Collection<int, MediaShare> $shares */
        $shares = is_string($name) ? $this->find($name) : MediaShare::query()->orderBy('id')->get();
        if ($shares->isEmpty()) {
            if (is_string($name)) {
                $this->error(sprintf('No media share "%s".', TerminalText::safe($name)));

                return self::FAILURE;
            }
            $this->info('There is no media share.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($shares as $share) {
            $label = TerminalText::safe($share->name);
            try {
                $delta = $runner->run($share, $mode, is_string($path) ? $path : '');
            } catch (ScanAlreadyRunning) {
                $this->warn(sprintf('"%s": a scan is running already, skipped.', $label));
                // Asked for one share by name, the operator wants to know it did not happen.
                $failed = $failed || is_string($name);

                continue;
            } catch (InvalidIndexEntry) {
                $this->error(sprintf('"%s": the --path is not a clean path (no ".", "..", empty part, or slash at either end).', $label));
                $failed = true;

                continue;
            } catch (PathOutsideShare $refused) {
                $this->error(sprintf('"%s": the folder is not inside the share (%s).', $label, $refused->reason));
                $failed = true;

                continue;
            } catch (IndexScanFailed $scanFailed) {
                $this->error(sprintf('"%s": the scan did not complete (%s).', $label, $scanFailed->reason));
                $failed = true;

                continue;
            }

            $this->info(sprintf('"%s": %s scan done, %d folders written, %d removed.', $label, $mode->value, $delta->upserted, $delta->removed));

            // A routine run of all shares is not logged (like a heartbeat); a share named by hand is.
            if (is_string($name)) {
                $audit->record(AuditAction::MediaShareReindexed, Actor::console(), $share, [
                    'share' => $share->name,
                    'mode' => $mode->value,
                    'subtree' => is_string($path) && trim($path, '/') !== '',
                ]);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return Collection<int, MediaShare> */
    private function find(string $name): Collection
    {
        $query = MediaShare::query();
        if (ctype_digit($name)) {
            $query->whereKey((int) $name);
        } else {
            $query->whereRaw('lower(name) = ?', [mb_strtolower($name)]);
        }

        return $query->get();
    }
}
