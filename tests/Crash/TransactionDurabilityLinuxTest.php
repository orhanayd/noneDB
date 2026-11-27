<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;

/**
 * Transactions in durable mode on Linux with the real fsync() of files and directories (no hook, no platform
 * override): the number of syncs docs/DURABILITY.md §3.1 gives, counted by getDurability()['syncs'], and every
 * commit with its syncs done. The order of the syncs and the failure of each are in TransactionDurabilityTest.
 */
class TransactionDurabilityLinuxTest extends RegressionTestCase
{
    /** No automatic compaction (it has syncs of its own); room for every cache whatever the runner holds */
    private const CONFIG = ['durability' => 'durable', 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('durable mode is supported on Linux only (UNSUPPORTED_DURABILITY elsewhere: DurabilityConfigTest)');
        }
    }

    /** The syncs $fn made: [files, directories, failed] */
    private function syncsOf(\noneDB $db, callable $fn): array
    {
        $before = $db->getDurability()['syncs'];
        $fn();
        $after = $db->getDurability()['syncs'];
        return [$after['file'] - $before['file'], $after['dir'] - $before['dir'], $after['failed'] - $before['failed']];
    }

    private function committed(\noneDB $db, string $op, array $required): void
    {
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame([$op, 'committed'], [$last['op'], $last['outcome']], json_encode($last));
        $this->assertSame($required, $last['required'], $op);
        $this->assertSame($last['required'], $last['completed'], $op);
    }

    private static function records(int $count): array
    {
        $records = [];
        for ($i = 0; $i < $count; $i++) {
            $records[] = ['v' => "v$i", 'n' => $i];
        }
        return $records;
    }

    /** Records as a process that holds nothing reads them (and its checkIntegrity() verdict) */
    private function elsewhere(array $config, string $name): array
    {
        $out = $this->runChild('$db = ' . $this->childDb(['durability' => 'performance'] + $config) . ';
            $records = $db->find(' . var_export($name, true) . ', 0);
            usort($records, function ($a, $b) { return $a["key"] <=> $b["key"]; });
            foreach ($records as &$record) { unset($record["key"]); }
            echo json_encode([$records, $db->checkIntegrity(' . var_export($name, true) . ')["ok"]]);');
        $answer = json_decode($out, true);
        $this->assertIsArray($answer, $out);
        $this->assertTrue($answer[1], "$name: checkIntegrity()");
        return $answer[0];
    }

    /**
     * @test §3.1: 2F + 1 syncs for one database, however many records were written: a transaction of several writes
     * to one file, a bulkWrite() of one entry and one of 1200 take three; a single update takes one
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function oneFileTakesThreeSyncsHoweverMuchIsWritten(): void
    {
        $config = self::CONFIG + ['shardingEnabled' => false];
        $db = $this->db($config);
        $model = self::records(1200);
        $db->insert('lx', $model);

        $this->assertSame([1, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->update('lx', [['key' => 0], ['set' => ['w' => 'single']]]);
        }), 'a single update');
        $model[0]['w'] = 'single';

        $this->assertSame([3, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->transaction(['lx'], function (\noneDB $t) {
                $t->update('lx', [['key' => 1], ['set' => ['w' => 'txn']]]);
                $t->update('lx', [['key' => 2], ['set' => ['w' => 'txn']]]);
                $t->increment('lx', ['key' => 3], 'n', 10);
            });
        }), 'a transaction of three writes to one file');
        $this->committed($db, 'transaction', ['file']);
        $model[1]['w'] = 'txn';
        $model[2]['w'] = 'txn';
        $model[3]['n'] = 13;

        $this->assertSame([3, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->bulkWrite('lx', [['update', ['key' => 4], ['set' => ['w' => 'one entry']]]]);
        }), 'a bulkWrite() of one entry');
        $this->committed($db, 'bulkWrite', ['file']);
        $model[4]['w'] = 'one entry';

        $ops = [];
        foreach (array_keys($model) as $key) {
            $ops[] = ['update', ['key' => $key], ['set' => ['bulk' => $key]]];
            $model[$key]['bulk'] = $key;
        }
        $this->assertSame([3, 0, 0], $this->syncsOf($db, function () use ($db, $ops) {
            $result = $db->bulkWrite('lx', $ops);
            $this->assertCount(1200, $result['results'] ?? [], json_encode(array_diff_key($result, ['results' => 1])));
        }), 'a bulkWrite() of 1200 entries');
        $this->committed($db, 'bulkWrite', ['file']);
        $this->assertSame($model, $this->elsewhere($config, 'lx'));
    }

    /** @test §3.1: 2F + 1 syncs for a transaction, and for a bulkWrite(), that append to F shard files of one database */
    public function severalFilesOfOneDatabaseTakeTwoSyncsEachAndOneMore(): void
    {
        $config = self::CONFIG + ['shardingEnabled' => true, 'shardSize' => 4];
        $db = $this->db($config);
        $model = self::records(12);
        $db->insert('lx', $model);
        $this->assertSame(3, $db->getShardInfo('lx')['shards']);

        $this->assertSame([7, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->transaction(['lx'], function (\noneDB $t) {
                foreach ([1, 5, 9, 2] as $key) {
                    $t->update('lx', [['key' => $key], ['set' => ['n' => 100 + $key]]]);
                }
            });
        }), 'three files');
        $this->committed($db, 'transaction', ['file']);
        $this->assertSame([5, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->bulkWrite('lx', [['update', ['key' => 0], ['set' => ['w' => 1]]], ['update', ['key' => 4], ['set' => ['w' => 1]]], ['update', ['key' => 6], ['set' => ['w' => 2]]]]);
        }), 'two files');
        $this->committed($db, 'bulkWrite', ['file']);
        foreach ([1, 5, 9, 2] as $key) {
            $model[$key]['n'] = 100 + $key;
        }
        $model[0]['w'] = 1;
        $model[4]['w'] = 1;
        $model[6]['w'] = 2;
        $this->assertSame($model, $this->elsewhere($config, 'lx'));
    }

    /**
     * @test §3.1: N + 2F + 2 syncs for a transaction over N databases and F files in all, the marker (a file) and its
     * directory among them; one that names several and writes to one takes 2F + 1 and leaves no marker
     */
    public function severalDatabasesTakeTheMarkerAndItsDirectoryToo(): void
    {
        $config = self::CONFIG + ['shardingEnabled' => false];
        $db = $this->db($config);
        $a = self::records(5);
        $b = self::records(3);
        $db->insert('la', $a);
        $db->insert('lb', $b);
        $db->transaction(['la', 'lb'], function (\noneDB $t) { // the first marker ever makes its directory
            $t->update('la', [['key' => 0], ['set' => ['w' => 0]]]);
            $t->update('lb', [['key' => 0], ['set' => ['w' => 0]]]);
        });
        $a[0]['w'] = 0;
        $b[0]['w'] = 0;

        // N = 2, F = 2: 8 syncs, 7 of files (two beginnings, two data files, the marker, two state records) and its directory
        $this->assertSame([7, 1, 0], $this->syncsOf($db, function () use ($db) {
            $this->assertSame('done', $db->transaction(['la', 'lb'], function (\noneDB $t) {
                $t->update('la', [['key' => 1], ['set' => ['n' => 100]]]);
                $t->insert('lb', ['v' => 'new', 'n' => 50]);
                return 'done';
            }));
        }));
        $this->committed($db, 'transaction', ['file', 'dir']);
        $a[1]['n'] = 100;
        $b[] = ['v' => 'new', 'n' => 50];
        clearstatcache();
        $this->assertSame([], array_values(array_diff(scandir($this->testDbDir . '.nonedb-maintenance/txn'), ['.', '..'])), 'the marker is removed');

        $this->assertSame([3, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->transaction(['la', 'lb'], function (\noneDB $t) {
                $t->update('lb', [['key' => 1], ['set' => ['n' => 200]]]);
                $t->count('la');
            });
        }), 'two named, one written');
        $b[1]['n'] = 200;
        $this->assertSame([0, 0, 0], $this->syncsOf($db, function () use ($db) {
            $db->transaction(['la', 'lb'], function (\noneDB $t) {
                return $t->count('la') + $t->count('lb');
            });
        }), 'nothing written');
        $this->assertSame([$a, $b], [$this->elsewhere($config, 'la'), $this->elsewhere($config, 'lb')]);
    }

    /** @test a transaction that is taken back in durable mode: its cuts are synced, nothing of it is there, nothing failed */
    public function aRollbackLeavesNothingAndNoFailedSync(): void
    {
        $config = self::CONFIG + ['shardingEnabled' => false];
        $db = $this->db($config);
        $model = self::records(5);
        $db->insert('lx', $model);
        $failed = $db->getDurability()['syncs']['failed'];
        try {
            $db->transaction(['lx'], function (\noneDB $t) {
                $t->update('lx', [['key' => 1], ['set' => ['n' => 100]]]);
                $t->insert('lx', ['v' => 'new', 'n' => 50]);
                throw new \DomainException('back');
            });
            $this->fail('the transaction returned');
        } catch (\DomainException $e) {
        }
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'rolled_back', false], [$last['op'], $last['outcome'], $last['pendingRecovery'] ?? null]);
        $this->assertSame($failed, $db->getDurability()['syncs']['failed']);
        $this->assertSame($model, $this->plain($db->find('lx', 0)));
        $this->assertSame($model, $this->elsewhere($config, 'lx'));
    }
}
