<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Indexing\FolderIndexEntry;
use App\Satellites\Agent\AgentSettings;
use App\Satellites\Agent\CentralClient;
use App\Satellites\Agent\IndexUplink;
use App\Satellites\Agent\JobRunner;
use App\Satellites\Agent\LocalRoots;
use App\Satellites\Agent\UplinkFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| The satellite's side of the folder index (task 18a): the index_scan job reads
| the tree with the FolderScanner and sends it to the central instance in
| numbered batches; incremental mode remembers the last scan of a whole root.
| The central instance is a scripted Http factory; no database, no waiting.
*/

/**
 * A client whose answers come from $answers (status per call, the last repeats)
 * and which keeps every request it was sent.
 *
 * @param  list<int>  $answers
 * @return array{client: CentralClient, sent: ArrayObject<int, array{path: string, body: array<string, mixed>, raw: string}>}
 */
function scriptedCentral(array $answers = [204]): array
{
    $sent = new ArrayObject;
    $http = new Factory;
    $http->preventStrayRequests();
    $http->fake(function (Request $request) use ($answers, $sent) {
        $call = count($sent);
        $sent[] = ['path' => (string) parse_url($request->url(), PHP_URL_PATH), 'body' => $request->data(), 'raw' => $request->body()];
        $status = $answers[min($call, count($answers) - 1)];
        if ($status === 0) {
            throw new ConnectionException('timed out');
        }

        return Http::response('', $status);
    });
    $settings = AgentSettings::fromConfig(['central_url' => 'https://central.example.org', 'token' => 'tsr_token-for-tests', 'roots' => 'tv=/srv/tv', 'health_file' => sys_get_temp_dir().'/t18a-health-'.getmypid()]);

    return ['client' => new CentralClient($http, $settings, '0.1.0-test'), 'sent' => $sent];
}

function indexRunner(string $root, CentralClient $client, ?Closure $sleep = null): JobRunner
{
    return new JobRunner(LocalRoots::of(['tv' => $root]), '0.1.0-test', $client, $sleep ?? static fn (int $seconds) => null);
}

it('sends the tree in numbered batches, children before the folder that holds them, and says final once', function () {
    $root = indexTree(['a/' => ['b/' => ['clip-title.mkv' => 'xxxx']], 'c/' => []]);
    ['client' => $client, 'sent' => $sent] = scriptedCentral();

    $outcome = indexRunner($root, $client)->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 77);

    expect($outcome->status)->toBe('done')
        ->and($outcome->result)->toMatchArray(['folders' => 4, 'batches' => 1, 'skipped' => 0])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]['path'])->toBe('/api/v1/satellite/jobs/77/index-batch')
        ->and($sent[0]['body']['batch_no'])->toBe(1)
        ->and($sent[0]['body']['final'])->toBeTrue()
        ->and(array_column($sent[0]['body']['entries'], 'path'))->toBe(['a/b', 'a', 'c', ''])
        // The root, with the sum of the file sizes below it, comes last.
        ->and(end($sent[0]['body']['entries']))->toMatchArray(['path' => '', 'entry_count' => 2, 'child_folder_count' => 2, 'size_bytes' => 4])
        ->and($sent[0]['raw'])->not->toContain('clip-title');
});

it('puts the scanned folder in the final batch, also when it is the 500th entry', function () {
    // 499 folders and the root make exactly one full batch: the root must be in it, and it must say final.
    $root = mediaShareRoot();
    foreach (range(1, IndexUplink::MAX_ENTRIES - 1) as $i) {
        mkdir(sprintf('%s/d%03d', $root, $i));
    }
    ['client' => $client, 'sent' => $sent] = scriptedCentral();

    $outcome = indexRunner($root, $client)->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 1);

    expect($outcome->status)->toBe('done')
        ->and($sent)->toHaveCount(1)
        ->and([$sent[0]['body']['batch_no'], $sent[0]['body']['final'], count($sent[0]['body']['entries'])])->toBe([1, true, 500])
        ->and(end($sent[0]['body']['entries'])['path'])->toBe('');
});

it('starts a second batch when the first is full, and the scanned folder is the last entry of the final one', function () {
    $root = mediaShareRoot();
    foreach (range(1, IndexUplink::MAX_ENTRIES) as $i) {
        mkdir(sprintf('%s/d%03d', $root, $i));
    }
    ['client' => $client, 'sent' => $sent] = scriptedCentral();

    $outcome = indexRunner($root, $client)->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 1);

    expect($outcome->status)->toBe('done')
        ->and($sent)->toHaveCount(2)
        ->and([$sent[0]['body']['batch_no'], $sent[0]['body']['final'], count($sent[0]['body']['entries'])])->toBe([1, false, 500])
        ->and([$sent[1]['body']['batch_no'], $sent[1]['body']['final']])->toBe([2, true])
        ->and(array_column($sent[1]['body']['entries'], 'path'))->toBe(['']);
});

it('closes a batch before it outgrows what the route takes', function () {
    ['client' => $client, 'sent' => $sent] = scriptedCentral();
    $uplink = new IndexUplink($client, 5);
    $deep = implode('/', array_fill(0, 40, str_repeat('n', 100)));

    foreach (range(1, 250) as $i) {
        $uplink->add(new FolderIndexEntry(sprintf('%s/%03d', $deep, $i), 0, 0, 0, 1_700_000_000));
    }
    $uplink->finish();

    expect(count($sent))->toBeGreaterThan(1);
    foreach ($sent as $call) {
        expect(strlen($call['raw']))->toBeLessThan(1_048_576)->and(count($call['body']['entries']))->toBeLessThanOrEqual(500);
    }
    expect(array_sum(array_map(fn ($call) => count($call['body']['entries']), $sent->getArrayCopy())))->toBe(250);
});

it('sends a batch the central instance did not answer again with the same number, after 1, 2 and 4 seconds', function () {
    $root = indexTree(['a/' => []]);
    ['client' => $client, 'sent' => $sent] = scriptedCentral([503, 0, 429, 204]);
    $waits = [];

    $outcome = indexRunner($root, $client, function (int $seconds) use (&$waits): void {
        $waits[] = $seconds;
    })->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 5);

    expect($outcome->status)->toBe('done')
        ->and($waits)->toBe([1, 2, 4])
        ->and(array_map(fn ($call) => $call['body']['batch_no'], $sent->getArrayCopy()))->toBe([1, 1, 1, 1]);
});

it('gives up with central_unavailable when no try is answered', function () {
    $root = indexTree(['a/' => []]);
    ['client' => $client, 'sent' => $sent] = scriptedCentral([0]);

    $outcome = indexRunner($root, $client)->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 5);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'central_unavailable', 'status' => 0])
        ->and($sent)->toHaveCount(4);
});

it('stops at once when the central instance refuses a batch, without a second try', function (int $status) {
    $root = indexTree(['a/' => []]);
    ['client' => $client, 'sent' => $sent] = scriptedCentral([$status]);
    $waits = [];

    $outcome = indexRunner($root, $client, function (int $seconds) use (&$waits): void {
        $waits[] = $seconds;
    })->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 5);

    expect($outcome->result)->toBe(['error' => 'central_refused', 'status' => $status])
        ->and($sent)->toHaveCount(1)->and($waits)->toBe([]);
})->with([409, 422, 413, 401]);

it('fails a scan that has nowhere to send its batches', function () {
    $root = indexTree(['a/' => []]);

    $outcome = (new JobRunner(LocalRoots::of(['tv' => $root]), '0.1.0'))->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 5);

    expect($outcome->status)->toBe('failed')->and($outcome->result)->toBe(['error' => 'no_uplink']);
});

it('tells the loop it is alive after every batch', function () {
    $root = mediaShareRoot();
    foreach (range(1, 600) as $i) {
        mkdir(sprintf('%s/d%03d', $root, $i));
    }
    ['client' => $client] = scriptedCentral();
    $alive = 0;

    indexRunner($root, $client)->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 5, function () use (&$alive): void {
        $alive++;
    });

    expect($alive)->toBe(2);
});

it('reads only the changed folders in an incremental scan after a scan of the whole root, and still sends the whole tree', function () {
    $root = indexTree(['a/' => ['b/' => [], 'c/' => []], 'd/' => []]);
    ageFolders($root);
    ['client' => $client, 'sent' => $sent] = scriptedCentral();
    $runner = indexRunner($root, $client);

    $first = $runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'incremental'], 1);
    // Nothing is remembered yet: everything is read.
    expect($first->result['read'])->toBe(5);

    $second = $runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'incremental'], 2);
    expect($second->result['read'])->toBe(0)
        // The whole tree is still reported: the final batch removes what is not in it.
        ->and($second->result['folders'])->toBe(5);

    mkdir("{$root}/a/b/new");
    $third = $runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'incremental'], 3);
    $paths = array_column($sent[count($sent) - 1]['body']['entries'], 'path');
    expect($third->result['read'])->toBe(2)->and($paths)->toContain('a/b/new')->and($third->result['folders'])->toBe(6);

    // A full scan reads everything, whatever it remembers.
    $full = $runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'full'], 4);
    expect($full->result['read'])->toBe(6);
});

it('does not take a scan of a subtree for a picture of the whole root', function () {
    $root = indexTree(['a/' => ['b/' => []], 'z/' => []]);
    ageFolders($root);
    ['client' => $client] = scriptedCentral();
    $runner = indexRunner($root, $client);

    $runner->run('index_scan', ['root' => 'tv', 'path' => 'a', 'mode' => 'incremental'], 1);
    $second = $runner->run('index_scan', ['root' => 'tv', 'path' => '', 'mode' => 'incremental'], 2);

    // Nothing of the root was remembered after the subtree scan: it all had to be read.
    expect($second->result['read'])->toBe(4);
});

it('throws UplinkFailed with a code and the status, never with the answer', function () {
    ['client' => $client] = scriptedCentral([422]);
    $uplink = new IndexUplink($client, 1);

    try {
        $uplink->finish();
    } catch (UplinkFailed $failed) {
        expect($failed->reason)->toBe('central_refused')->and($failed->status)->toBe(422);

        return;
    }
    $this->fail('the refusal was not raised');
});
