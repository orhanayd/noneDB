<?php

namespace noneDB\Tests\Concurrency;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * STORAGE_FORMAT.md §6.4: "A new `e` for a segment that was there … comes with a new lock epoch … within a lock
 * epoch a segment has one epoch: every process drops what it holds of the database before it sees another."
 *
 * A checkpoint is a derived file, and a derived file moves no generation. But the epoch in it is new each time it is
 * made without a predecessor, so a process that kept the lock state it knew went on with the epoch that was gone: in
 * what it remembered of the segment, and in the key index it held. The files it wrote and the entries of the global
 * indexes it compared then named an epoch no other process had.
 *
 * Found by CacheTransitionsFuzzTest (seed 4 of a run with seeds 1 to 6, 2026-11-27): "the cached epoch of s6 is
 * b1df491d, its key index says fbe7f4ba". No answer was wrong for it (an index describes the bytes it covers under
 * any epoch); the process read shards it could have skipped and made index files again that were there.
 */
class SegmentEpochTest extends RegressionTestCase
{
    private const WAYS = [
        'the checkpoint is lost and another process writes to the segment',
        'the checkpoint and the field index are lost and a lookup of another process makes them again',
        'the checkpoint does not fit the data and a read of another process rebuilds it',
        'another process calls rebuildIndex()',
    ];

    public static function ways(): array
    {
        $cases = [];
        foreach (self::WAYS as $way) {
            foreach (['shards' => true, 'one file' => false] as $layout => $sharded) {
                $cases["$layout: $way; seen by a process that keeps what it loads"] = [$way, $sharded, ['cacheMemoryLimit' => 0]];
                $cases["$layout: $way; seen by a process that keeps nothing it does not use"] = [$way, $sharded, ['cacheMemoryLimit' => 1]];
            }
        }
        return $cases;
    }

    /**
     * @test
     * @dataProvider ways
     */
    public function aNewEpochOfASegmentThatWasThereComesUnderANewLockEpoch(string $way, bool $sharded, array $limit): void
    {
        $this->withoutCacheCheck('removes and damages derived files under the engine and asks the check itself');
        $config = ['shardingEnabled' => $sharded, 'shardSize' => 3, 'autoCompactThreshold' => 1000]; // no compaction of its own
        $db = $this->db($config + $limit);
        $this->assertSame(7, $db->insert('ep', array_map(function ($i) {
            return ['n' => $i, 'g' => $i % 2];
        }, range(0, 6)))['n']);
        $this->assertTrue($db->createFieldIndex('ep', 'g')['success']);
        // A compaction gives every segment a new epoch, and the process remembers the one of the segment it
        // compacted last (the segment of key 6: shard 2, or the one file)
        $this->assertTrue($db->compact('ep')['success']);
        $this->assertSame(6, $db->find('ep', ['key' => 6])[0]['n'] ?? null);
        $kix = $sharded ? $this->dbPath('ep', 'kix', 2) : $this->dbPath('ep', 'kix');
        $data = $sharded ? $this->dbPath('ep', 'data', 2) : $this->dbPath('ep', 'data');
        $fx = $sharded ? $this->dbPath('ep', 'fx', 'g', 2) : $this->dbPath('ep', 'fx', 'g');
        clearstatcache();
        $old = $this->readKeyIndexFile($kix)['header']['e'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', (string)$old);
        $this->assertSame($old, Testing::getOf($db, 'dataEpochs')[$data] ?? null, 'the state of the test: this process remembers the epoch of the segment');
        if ($limit === []) {
            $this->assertSame($old, Testing::getOf($db, 'indexCache')[$kix]['e'] ?? null, 'the state of the test: and holds its key index');
        }
        $lockEpoch = $this->lockState('ep')['epoch'];

        // Another process gives the segment a new epoch
        $call = 'echo json_encode(array_column($db->find("ep", ["g" => 0]), "n"));';
        $answer = '[0,2,4,6]';
        if ($way === self::WAYS[0]) {
            $this->assertTrue(unlink($kix));
            $call = 'echo json_encode($db->update("ep", [["key" => 6], ["set" => ["w" => 1]]]));';
            $answer = '{"n":1}';
        } elseif ($way === self::WAYS[1]) {
            $this->assertTrue(unlink($kix));
            $this->assertFileExists($fx);
            $this->assertTrue(unlink($fx));
        } elseif ($way === self::WAYS[2]) {
            $file = $this->readKeyIndexFile($kix);
            $h = $file['header']['h'];
            $wrong = is_int($h) ? $h ^ 1 : ($h[0] === '0' ? '1' : '0') . substr((string)$h, 1);
            Formats::writeKeyIndexFile($kix, ['h' => $wrong] + $file['header'], $file['entries'], $sharded ? 6 : 0);
            $call = 'echo json_encode(array_column($db->find("ep", ["key" => 6]), "n"));';
            $answer = '[6]';
        } else {
            $call = 'echo json_encode($db->rebuildIndex("ep")["success"] ?? null);';
            $answer = 'true';
        }
        $this->assertSame($answer, $this->runChild('$db = ' . $this->childDb($config) . ';' . $call), $way);
        clearstatcache();
        $this->assertFileExists($kix, $way);
        $new = $this->readKeyIndexFile($kix)['header']['e'];
        $this->assertNotSame($old, $new, 'the state of the test: the checkpoint that was made again has an epoch of its own');

        // §6.4: it came under a new lock epoch
        $this->assertNotSame($lockEpoch, $this->lockState('ep')['epoch'], 'the lock epoch');

        // ... so this process does not go on with the epoch that is gone: not in what it remembers of the segment,
        // not in a key index it holds, and nothing it holds differs from the files
        $this->assertSame(7, $db->count('ep'));
        $this->assertContains(Testing::getOf($db, 'dataEpochs')[$data] ?? null, [null, $new], 'the epoch it remembers of the segment');
        $this->assertContains(Testing::getOf($db, 'indexCache')[$kix]['e'] ?? null, [null, $new], 'the epoch of the key index it holds');
        $this->assertSame([], CacheCoherence::check($this->dbPath('ep', 'lock')));
        $this->assertSame([0, 2, 4, 6], array_column($db->find('ep', ['g' => 0]), 'n'));
        $this->assertSame([6], array_column($db->find('ep', ['key' => 6]), 'n'));
        $this->assertContains(Testing::getOf($db, 'indexCache')[$kix]['e'] ?? null, [null, $new], 'the epoch of the key index it holds after it read the segment');
        $this->assertSame([], CacheCoherence::check($this->dbPath('ep', 'lock')));
    }

    public static function reports(): array
    {
        $cases = [];
        foreach (['checkIntegrity', 'getMetrics', 'explain', 'backup'] as $report) {
            $cases["shards: $report()"] = [$report, true];
            $cases["one file: $report()"] = [$report, false];
        }
        return $cases;
    }

    /**
     * @test The calls that write nothing (checkIntegrity(), getMetrics(), explain(), and backup(), which writes its
     * own directory only) write nothing when they meet a checkpoint that does not fit its data: the index they need
     * is made in memory, from the lines and not from that checkpoint (here it lacks key 6: what they report is what
     * the data holds), no file of the database changes, and no lock epoch is taken (there is no new checkpoint for
     * another process to see). A session that may write and has to load the segment rebuilds the checkpoint, under a
     * new lock epoch: here the read of another process.
     * @dataProvider reports
     */
    public function aCallThatWritesNothingTakesNoLockEpochForACheckpointThatDoesNotFit(string $report, bool $sharded): void
    {
        $this->withoutCacheCheck('damages a derived file under the engine');
        $config = ['shardingEnabled' => $sharded, 'shardSize' => 3, 'autoCompactThreshold' => 1000];
        $db = $this->db($config);
        $this->assertSame(7, $db->insert('ep', array_map(function ($i) {
            return ['n' => $i, 'g' => $i % 2];
        }, range(0, 6)))['n']);
        $this->assertTrue($db->createFieldIndex('ep', 'g')['success']);
        $this->assertTrue($db->compact('ep')['success']); // every segment has a checkpoint of all its lines
        unset($db);
        \noneDB::clearStaticCache();
        $kix = $sharded ? $this->dbPath('ep', 'kix', 2) : $this->dbPath('ep', 'kix');
        $file = $this->readKeyIndexFile($kix);
        $h = $file['header']['h'];
        $this->assertArrayHasKey(6, $file['entries']);
        // another checksum of the bytes before `s`, and without key 6: the checkpoint of other data
        Formats::writeKeyIndexFile(
            $kix,
            ['h' => is_int($h) ? $h ^ 1 : ($h[0] === '0' ? '1' : '0') . substr((string)$h, 1), 'live' => $file['header']['live'] - 1] + $file['header'],
            array_diff_key($file['entries'], [6 => true]),
            $sharded ? 6 : 0
        );
        $tree = function (): array {
            clearstatcache();
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dbPath('ep', 'home'), \FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry->isFile()) {
                    $files[substr($entry->getPathname(), strlen($this->dbPath('ep', 'home')))] = hash_file('sha256', $entry->getPathname());
                }
            }
            ksort($files);
            return $files;
        };
        $before = $tree();
        $epoch = $this->lockState('ep')['epoch'];

        $db = $this->db($config);
        if ($report === 'checkIntegrity') {
            $this->assertIsArray($db->checkIntegrity('ep'));
        } elseif ($report === 'getMetrics') {
            $this->assertSame(7, $db->getMetrics('ep')['database']['records']);
        } elseif ($report === 'explain') {
            $this->assertIsArray($db->query('ep')->where(['key' => 6])->explain());
            $this->assertIsArray($db->query('ep')->where(['g' => 0])->explain());
        } else {
            $this->assertSame(7, $db->backup('ep', $this->testDbDir . '../segment-epoch-backup-' . getmypid())['records']);
            $this->removeDirectoryTree($this->testDbDir . '../segment-epoch-backup-' . getmypid());
        }
        $this->assertSame($before, $tree(), "$report() changed no file of the database");
        $this->assertSame($epoch, $this->lockState('ep')['epoch'], "$report() took no lock epoch");

        // ... and a session that may write, and has to load the segment, makes the checkpoint again (§6.4)
        $this->assertSame('[6]', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode(array_column($db->find("ep", ["key" => 6]), "n"));'));
        $this->assertNotSame($epoch, $this->lockState('ep')['epoch'], 'the read that rebuilt the checkpoint took a lock epoch');
        $this->assertNotSame($file['header']['e'], $this->readKeyIndexFile($kix)['header']['e']);
        $this->assertSame([6], array_column($db->find('ep', ['key' => 6]), 'n'));
        $this->assertSame([0, 2, 4, 6], array_column($db->find('ep', ['g' => 0]), 'n'));
        $this->assertSame([], CacheCoherence::check($this->dbPath('ep', 'lock')));
    }
}
