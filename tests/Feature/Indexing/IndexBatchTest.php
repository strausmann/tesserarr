<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Indexing\FolderIndex;
use App\Models\User;
use App\Satellites\JobStatus;
use App\Satellites\JobType;
use App\Satellites\SatelliteJobs;
use Illuminate\Support\Facades\DB;

/*
| The batch route of a satellite's scan (task 18a): POST
| /api/v1/satellite/jobs/{id}/index-batch. The only API route with a body
| limit of 1 MiB; idempotent per (job, batch number); the final batch removes
| what the scan did not report.
*/

it('stores the folders of a batch with parent, name and depth derived from the path', function () {
    $ctx = claimedIndexJob();

    postBatch($ctx, 1, [wireEntry('tv/Season 1', 4096, 3), wireEntry('tv', 4096, 0, 1), wireEntry('', 4096, 0, 1)], final: true)->assertNoContent();

    $row = FolderIndex::query()->where('media_share_id', $ctx['share']->id)->where('path', 'tv/Season 1')->sole();
    $root = FolderIndex::query()->where('media_share_id', $ctx['share']->id)->where('path', '')->sole();
    expect($row->parent_path)->toBe('tv')->and($row->name)->toBe('Season 1')->and($row->depth)->toBe(2)
        ->and($row->entry_count)->toBe(3)->and($row->size_bytes)->toBe(4096)
        ->and($root->parent_path)->toBeNull()->and($root->depth)->toBe(0);
});

it('accepts a repeated batch number without duplicating entries', function () {
    $ctx = claimedIndexJob();

    postBatch($ctx, 1, [wireEntry('a', 10), wireEntry('b', 20)])->assertNoContent();
    // The same batch again, even with other numbers in it: the number was taken once.
    postBatch($ctx, 1, [wireEntry('a', 999), wireEntry('c', 30)])->assertNoContent();

    expect(indexedPaths($ctx['share']->id))->toBe(['a', 'b'])
        ->and(FolderIndex::query()->where('path', 'a')->sole()->size_bytes)->toBe(10)
        ->and(DB::table('satellite_index_batches')->where('satellite_job_id', $ctx['job']->id)->count())->toBe(1);
});

it('removes index entries that disappeared after a final batch', function () {
    $first = claimedIndexJob(name: 'First NAS');
    postBatch($first, 1, [wireEntry('keep'), wireEntry('gone'), wireEntry('gone/deeper'), wireEntry('')], final: true)->assertNoContent();
    expect(indexedPaths($first['share']->id))->toBe(['', 'gone', 'gone/deeper', 'keep']);

    // The next scan of the same share reports only what is still there.
    $jobs = app(SatelliteJobs::class);
    $second = $jobs->enqueue($first['satellite'], JobType::IndexScan, ['share_id' => $first['share']->id, 'root' => 'tv', 'path' => '', 'mode' => 'full']);
    $jobs->claim($first['satellite']);
    $ctx = [...$first, 'job' => $second];
    // A batch that is not the last removes nothing yet.
    postBatch($ctx, 1, [wireEntry('keep')])->assertNoContent();
    expect(indexedPaths($first['share']->id))->toBe(['', 'gone', 'gone/deeper', 'keep']);

    postBatch($ctx, 2, [wireEntry('')], final: true)->assertNoContent();

    expect(indexedPaths($first['share']->id))->toBe(['', 'keep']);
});

it('removes only inside the scanned folder after a final batch of a subtree scan, and carries the size change up', function () {
    $full = claimedIndexJob(name: 'Tree NAS');
    postBatch($full, 1, [wireEntry('a/x', 100), wireEntry('a/y', 50), wireEntry('a', 150, 0, 2), wireEntry('b', 7), wireEntry('', 157, 0, 2)], final: true)->assertNoContent();

    $jobs = app(SatelliteJobs::class);
    $job = $jobs->enqueue($full['satellite'], JobType::IndexScan, ['share_id' => $full['share']->id, 'root' => 'tv', 'path' => 'a', 'mode' => 'full']);
    $jobs->claim($full['satellite']);
    $ctx = [...$full, 'job' => $job];

    // "a/y" is gone, "a/x" grew by 400 bytes; "b" is outside the scan and stays.
    postBatch($ctx, 1, [wireEntry('a/x', 500), wireEntry('a', 500, 0, 1)], final: true)->assertNoContent();

    $sizes = FolderIndex::query()->where('media_share_id', $full['share']->id)->orderBy('path')->pluck('size_bytes', 'path')->all();
    expect(array_keys($sizes))->toBe(['', 'a', 'a/x', 'b'])
        // 157 + (500 - 150): the ancestors of the scanned folder are summed again.
        ->and($sizes)->toBe(['' => 507, 'a' => 500, 'a/x' => 500, 'b' => 7]);
});

it('refuses a final batch while an earlier batch is missing, and removes nothing', function () {
    $ctx = claimedIndexJob();
    postBatch($ctx, 1, [wireEntry('keep'), wireEntry('other')], final: true)->assertNoContent();

    $jobs = app(SatelliteJobs::class);
    $job = $jobs->enqueue($ctx['satellite'], JobType::IndexScan, ['share_id' => $ctx['share']->id, 'root' => 'tv', 'path' => '', 'mode' => 'full']);
    $jobs->claim($ctx['satellite']);
    $second = [...$ctx, 'job' => $job];

    // Batch 1 never arrived: the final batch 2 must not be taken for the whole scan.
    postBatch($second, 2, [wireEntry('')], final: true)->assertStatus(409)->assertJson(['message' => 'missing_batches']);

    expect(indexedPaths($ctx['share']->id))->toBe(['keep', 'other'])
        // The refused batch left no row behind, so it may be sent again.
        ->and(DB::table('satellite_index_batches')->where('satellite_job_id', $job->id)->count())->toBe(0);
});

it('refuses an entry outside the scanned folder', function () {
    $ctx = claimedIndexJob(path: 'a');

    postBatch($ctx, 1, [wireEntry('a/x'), wireEntry('elsewhere')])->assertStatus(422);

    expect(indexedPaths($ctx['share']->id))->toBe([]);
});

it('refuses entries that are not clean paths or numbers, or more than 500 of them', function (array $entries) {
    $ctx = claimedIndexJob();

    postBatch($ctx, 1, $entries)->assertStatus(422);

    expect(indexedPaths($ctx['share']->id))->toBe([]);
})->with([
    'a parent segment' => [[['path' => 'a/../b', 'entry_count' => 0, 'child_folder_count' => 0, 'size_bytes' => 0, 'mtime' => 1]]],
    'a negative size' => [[['path' => 'a', 'entry_count' => 0, 'child_folder_count' => 0, 'size_bytes' => -1, 'mtime' => 1]]],
    'a missing field' => [[['path' => 'a']]],
    '501 entries' => [fn () => array_map(fn (int $i) => wireEntry("f{$i}"), range(1, 501))],
]);

it('answers 404 for a job of another satellite, 409 for a job that is not claimed or not an index scan', function () {
    $ours = claimedIndexJob(name: 'Our NAS');
    $theirs = claimedIndexJob(name: 'Their NAS');

    postBatch($ours, 1, [wireEntry('a')], jobId: $theirs['job']->id)->assertNotFound();
    postBatch($ours, 1, [wireEntry('a')], jobId: 999_999)->assertNotFound();

    $ours['job']->forceFill(['status' => JobStatus::Done])->save();
    postBatch($ours, 1, [wireEntry('a')])->assertStatus(409)->assertJson(['message' => 'job_not_claimed']);

    $probe = app(SatelliteJobs::class)->enqueue($ours['satellite'], JobType::Probe, []);
    app(SatelliteJobs::class)->claim($ours['satellite']);
    postBatch($ours, 1, [wireEntry('a')], jobId: $probe->id)->assertStatus(409);

    expect(FolderIndex::query()->count())->toBe(0);
});

it('refuses a job whose share belongs to another satellite', function () {
    $ctx = claimedIndexJob(name: 'Mine NAS');
    $other = claimedIndexJob(name: 'Other NAS');
    DB::table('media_shares')->where('id', $ctx['share']->id)->update(['satellite_id' => $other['satellite']->id]);

    postBatch($ctx, 1, [wireEntry('a')])->assertStatus(409)->assertJson(['message' => 'share_mismatch']);
});

it('counts a batch as a sign of life of the job and of the satellite', function () {
    $ctx = claimedIndexJob();
    DB::table('satellite_jobs')->where('id', $ctx['job']->id)->update(['claimed_at' => now()->subMinutes(4)]);
    DB::table('satellites')->where('id', $ctx['satellite']->id)->update(['last_seen_at' => now()->subMinutes(10)]);

    postBatch($ctx, 1, [wireEntry('a')])->assertNoContent();

    expect($ctx['job']->fresh()->claimed_at->isAfter(now()->subMinute()))->toBeTrue()
        ->and($ctx['satellite']->fresh()->last_seen_at->isAfter(now()->subMinute()))->toBeTrue();
});

it('needs the satellite token: a user token or none does not reach the route', function () {
    $ctx = claimedIndexJob();

    $this->postJson("/api/v1/satellite/jobs/{$ctx['job']->id}/index-batch", ['batch_no' => 1, 'final' => false, 'entries' => []])->assertUnauthorized();
    $operator = User::factory()->operator()->create();
    $this->withToken($operator->createToken('script', ['invitations.create'])->plainTextToken)->postJson("/api/v1/satellite/jobs/{$ctx['job']->id}/index-batch", ['batch_no' => 1, 'final' => false, 'entries' => []])->assertForbidden();
});

it('accepts a 500-entry batch on the index-batch route and rejects 64 KiB+ bodies elsewhere', function () {
    $ctx = claimedIndexJob();
    $entries = array_map(fn (int $i) => wireEntry(sprintf('Series/Season %03d/Episode folder with a long name %03d', intdiv($i, 20), $i), 123_456_789, 4), range(1, 500));
    $body = json_encode(['batch_no' => 1, 'final' => false, 'entries' => $entries]);
    expect(strlen($body))->toBeGreaterThan(65_536)->toBeLessThan(1_048_576);

    $post = fn (string $uri, string $content) => $this->call('POST', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$ctx['token'], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($content)], content: $content);

    // 500 entries on the batch route; the same weight on the claim route (64 KiB) is refused.
    $post("/api/v1/satellite/jobs/{$ctx['job']->id}/index-batch", $body)->assertNoContent();
    $post('/api/v1/satellite/jobs/claim', $body)->assertStatus(413)->assertJson(['error' => 'payload_too_large']);

    expect(FolderIndex::query()->count())->toBe(500);
});

it('rejects a body over 1 MiB on the index-batch route', function () {
    $ctx = claimedIndexJob();
    $body = json_encode(['batch_no' => 1, 'final' => false, 'entries' => [], 'padding' => str_repeat('x', 1_048_576)]);

    $this->call('POST', "/api/v1/satellite/jobs/{$ctx['job']->id}/index-batch", server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$ctx['token'], 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($body)], content: $body)
        ->assertStatus(413)->assertJson(['error' => 'payload_too_large']);
});
