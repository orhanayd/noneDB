<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * Durable mode and transactions: docs/DURABILITY.md §3.1 row by row. The syncs a transaction and a bulkWrite()
 * make are counted and their order checked; then every one of them is made to fail in turn through the sync hook,
 * and the test checks what the caller gets, what getDurability()['lastOperation'] says (docs/API.md "Transactions",
 * the table of outcomes) and the records after a restart against the records the test itself wrote.
 *
 * As in DurabilityContractTest the rules are checked on every platform with the platform set to Linux; the real
 * fsync runs in TransactionDurabilityLinuxTest. Written from the documents before the engine had transaction().
 */
class TransactionDurabilityTest extends RegressionTestCase
{
    /**
     * No automatic compaction: work that follows a commit has syncs of its own. Room for every cache whatever the
     * runner holds: an index the process had to drop is a derived file written again, with a journal line of its own.
     */
    private const QUIET = ['autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];

    /** @var array[] syncs seen by the hook: [kind, path relative to dbDir, succeeded] */
    private $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('durable mode needs directory syncs');
        }
        Testing::set('osFamily', 'Linux');
    }

    protected function tearDown(): void
    {
        foreach (['osFamily', 'syncFn', 'flushFn', 'writeFn', 'renameFn'] as $hook) {
            Testing::set($hook, null);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function durable(array $config = []): \noneDB
    {
        return $this->db(array_merge(['durability' => 'durable'], self::QUIET, $config));
    }

    private function rel(string $path): string
    {
        $dir = rtrim($this->testDbDir, '/');
        if ($path === $dir) {
            return '.';
        }
        return strncmp($path, $dir . '/', strlen($dir) + 1) === 0 ? substr($path, strlen($dir) + 1) : $path;
    }

    /** Sync hook: $fail(number of the sync, kind, relative path) says whether this sync fails; no sync touches the disk */
    private function syncs(callable $fail): void
    {
        $this->calls = [];
        Testing::set('syncFn', function ($handle, string $kind, $path) use ($fail) {
            $ok = !$fail(count($this->calls) + 1, $kind, $this->rel((string)$path));
            $this->calls[] = [$kind, $this->rel((string)$path), $ok];
            return $ok;
        });
    }

    private function recordSyncs(): void
    {
        $this->syncs(function () {
            return false;
        });
    }

    /** Fail the $n-th sync from now on, whatever it is */
    private function failSync(int $n): void
    {
        $this->syncs(function (int $number) use ($n) {
            return $number === $n;
        });
    }

    /**
     * The recorded syncs by what they are of: "ta LOCK", "ta main", "ta s1" (a data file), "marker" (the commit
     * marker of a transaction over several databases), "marker temp" (its record in the temp file the rename makes the
     * marker), "markers" (its directory), "maintenance" (.nonedb-maintenance/, which holds that directory), "store" (the
     * store's directory, which holds .nonedb-maintenance/); anything else as "kind path".
     * A file that is synced as a directory, or the other way round, shows as "kind path" too.
     */
    private function synced(array $names): array
    {
        $labels = [];
        foreach ($this->calls as [$kind, $rel]) {
            $label = "$kind $rel";
            foreach ($names as $name) {
                $home = $this->locatorOf($name) . '.ndb4/';
                if ($kind === 'file' && $rel === $home . 'LOCK') {
                    $label = "$name LOCK";
                } elseif ($kind === 'file' && strncmp($rel, $home, strlen($home)) === 0 && preg_match('~/segments/(main|s\d+)\.jsonl$~', $rel, $m) === 1) {
                    $label = "$name {$m[1]}";
                }
            }
            if ($kind === 'file' && preg_match('~^\.nonedb-maintenance/txn/[0-9a-f]{32}$~', $rel) === 1) {
                $label = 'marker';
            } elseif ($kind === 'file' && preg_match('~^\.nonedb-maintenance/txn/[0-9a-f]{32}\.tmp[0-9a-f]{8}$~', $rel) === 1) {
                $label = 'marker temp';
            } elseif ($kind === 'dir' && $rel === '.nonedb-maintenance/txn') {
                $label = 'markers';
            } elseif ($kind === 'dir' && $rel === '.nonedb-maintenance') {
                $label = 'maintenance';
            } elseif ($kind === 'dir' && $rel === '.') {
                $label = 'store';
            }
            $labels[] = $label;
        }
        return $labels;
    }

    /** Run what has to throw a RuntimeException of $code: the exception */
    private function failing(int $code, callable $fn): \RuntimeException
    {
        try {
            $value = $fn();
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $this->assertSame($code, $e->getCode(), get_class($e) . ': ' . $e->getMessage());
            return $e;
        }
        $this->fail('expected a RuntimeException with code ' . $code . ', got the value ' . json_encode($value));
    }

    /** The $n-th sync was made, it is the one that failed, and it is the sync of one of $oneOf (labels of synced()) */
    private function assertFailedSync(int $n, array $names, array $oneOf): void
    {
        $synced = $this->synced($names);
        $this->assertArrayHasKey($n - 1, $synced, "fewer than $n syncs were made: " . json_encode($synced));
        $this->assertFalse($this->calls[$n - 1][2]);
        $this->assertContains($synced[$n - 1], $oneOf, "sync $n of " . json_encode($synced));
    }

    private function last(\noneDB $db): array
    {
        $last = $db->getDurability()['lastOperation'];
        $this->assertIsArray($last);
        return $last;
    }

    private function hooksOff(): void
    {
        foreach (['syncFn', 'flushFn', 'writeFn', 'renameFn'] as $hook) {
            Testing::set($hook, null);
        }
    }

    /** Records of a database after a restart (hooks off, nothing held, a new instance); checkIntegrity() finds nothing */
    private function afterRestart(string $name, array $config = []): array
    {
        $this->hooksOff();
        \noneDB::clearStaticCache();
        $db = $this->db(self::QUIET + $config);
        $records = $db->find($name, 0);
        $report = $db->checkIntegrity($name);
        $this->assertTrue($report['ok'], $name . ': ' . json_encode(array_diff_key($report, ['recoveryLog' => 1])));
        return $this->plain($records);
    }

    private static function records(int $count): array
    {
        $records = [];
        for ($i = 0; $i < $count; $i++) {
            $records[] = ['v' => "v$i", 'n' => $i];
        }
        return $records;
    }

    /** Every file under the test directory: [relative path => hash of its bytes] */
    private function tree(): array
    {
        clearstatcache();
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($this->testDbDir)))] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    private function markers(): array
    {
        clearstatcache();
        $dir = $this->testDbDir . '.nonedb-maintenance/txn';
        return is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..'])) : [];
    }

    // ------------------------------------------------------------------ §3.1: how many syncs, and in which order

    /**
     * @test §3.1: a transaction that appends to one data file syncs three times: LOCK at its beginning (before the
     * first append), the data file once at the commit, LOCK for the commit. The appends have no sync of their own.
     */
    public function aTransactionOverOneFileSyncsThreeTimes(): void
    {
        $db = $this->durable(['shardingEnabled' => false]);
        $db->insert('ta', self::records(5));
        $this->recordSyncs();
        $seen = null;
        $value = $db->transaction(['ta'], function (\noneDB $t) use (&$seen) {
            $t->update('ta', [['key' => 1], ['set' => ['n' => 100]]]);
            $seen = $this->synced(['ta']);
            $t->insert('ta', ['v' => 'new', 'n' => 50]);
            $t->delete('ta', ['key' => 3]);
            $t->increment('ta', ['key' => 0], 'n', 7);
            return 'done';
        });
        $this->assertSame('done', $value);
        $this->assertSame(['ta LOCK'], $seen, 'after the first write: the beginning is synced, the append is not');
        $this->assertSame(['ta LOCK', 'ta main', 'ta LOCK'], $this->synced(['ta']));
        $last = $this->last($db);
        $this->assertSame(['transaction', 'ta', 'committed'], [$last['op'], $last['db'], $last['outcome']]);
        $this->assertSame(['file'], $last['required']);
        $this->assertSame($last['required'], $last['completed']);
        $this->assertSame(
            [['v' => 'v0', 'n' => 7], ['v' => 'v1', 'n' => 100], ['v' => 'v2', 'n' => 2], ['v' => 'v4', 'n' => 4], ['v' => 'new', 'n' => 50]],
            $this->afterRestart('ta', ['shardingEnabled' => false])
        );
    }

    /**
     * @test §3.1: "a bulkWrite() of 1200 updates in one segment takes 3 syncs where 1200 single updates take 1200; a
     * bulkWrite() of one entry takes 3 where the single call takes 1"
     * (A process of its own: 1200 records, their model and their entries are not the runner's memory.)
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function aBulkWriteSyncsThreeTimesHoweverManyEntriesItHas(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $model = self::records(1200);
        $db->insert('bw', $model);

        // single calls: one sync each
        $this->recordSyncs();
        for ($key = 0; $key < 3; $key++) {
            $this->assertSame(['n' => 1], $db->update('bw', [['key' => $key], ['set' => ['w' => 'single']]]));
            $model[$key]['w'] = 'single';
        }
        $this->assertSame(['bw main', 'bw main', 'bw main'], $this->synced(['bw']), 'three single updates');

        // one entry
        $this->recordSyncs();
        $this->assertSame(['results' => [['n' => 1]]], $db->bulkWrite('bw', [['update', ['key' => 3], ['set' => ['w' => 'one entry']]]]));
        $model[3]['w'] = 'one entry';
        $this->assertSame(['bw LOCK', 'bw main', 'bw LOCK'], $this->synced(['bw']), 'a bulkWrite() of one entry');

        // 1200 entries
        $ops = [];
        foreach (array_keys($model) as $key) {
            $ops[] = ['update', ['key' => $key], ['set' => ['bulk' => $key]]];
            $model[$key]['bulk'] = $key;
        }
        $this->recordSyncs();
        $result = $db->bulkWrite('bw', $ops);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame(array_fill(0, 1200, ['n' => 1]), $result['results']);
        $this->assertSame(['bw LOCK', 'bw main', 'bw LOCK'], $this->synced(['bw']), 'a bulkWrite() of 1200 entries');
        $last = $this->last($db);
        $this->assertSame(['bulkWrite', 'bw', 'committed'], [$last['op'], $last['db'], $last['outcome']]);
        $this->assertSame($last['required'], $last['completed']);
        $this->assertSame($model, $this->afterRestart('bw', $config));
    }

    /**
     * @test §3.1: 2F + 1 syncs for a transaction that appends to F data files of one database: LOCK at the beginning,
     * LOCK again before the first append to each further file (its journal line), every data file once at the commit,
     * LOCK for the commit. The same for a bulkWrite() over those files.
     */
    public function aTransactionOverSeveralFilesOfOneDatabaseSyncsTwiceForEachAndOnceMore(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 4];
        $db = $this->durable($config);
        $model = self::records(12);
        $db->insert('sh', $model);
        $this->assertSame(3, $db->getShardInfo('sh')['shards'] ?? null, 'three shards of four');

        $this->recordSyncs();
        $steps = [];
        $db->transaction(['sh'], function (\noneDB $t) use (&$steps) {
            foreach ([1, 5, 9, 2] as $key) { // shards 0, 1, 2, and 0 again
                $t->update('sh', [['key' => $key], ['set' => ['n' => 100 + $key]]]);
                $steps[] = $this->synced(['sh']);
            }
        });
        foreach ([1, 5, 9, 2] as $key) {
            $model[$key]['n'] = 100 + $key;
        }
        $lock = 'sh LOCK';
        $this->assertSame([[$lock], [$lock, $lock], [$lock, $lock, $lock], [$lock, $lock, $lock]], $steps, 'one sync of LOCK before the first append to each file, none for a file the journal has');
        $all = $this->synced(['sh']);
        $this->assertCount(7, $all, json_encode($all));
        $data = array_slice($all, 3, 3);
        sort($data);
        $this->assertSame(['sh s0', 'sh s1', 'sh s2'], $data, 'every data file once, at the commit');
        $this->assertSame($lock, $all[6], 'the commit');

        $this->recordSyncs();
        $result = $db->bulkWrite('sh', [['update', ['key' => 0], ['set' => ['w' => 1]]], ['update', ['key' => 4], ['set' => ['w' => 1]]], ['update', ['key' => 6], ['set' => ['w' => 2]]]]);
        $this->assertSame([['n' => 1], ['n' => 1], ['n' => 1]], $result['results'] ?? null, json_encode($result));
        $model[0]['w'] = 1;
        $model[4]['w'] = 1;
        $model[6]['w'] = 2;
        $all = $this->synced(['sh']);
        $this->assertCount(5, $all, 'two files: ' . json_encode($all));
        $this->assertSame([$lock, $lock], array_slice($all, 0, 2));
        $data = array_slice($all, 2, 2);
        sort($data);
        $this->assertSame(['sh s0', 'sh s1', $lock], array_merge($data, [$all[4]]));
        $this->assertSame($model, $this->afterRestart('sh', $config));
    }

    /**
     * @test §3.1: N + 2F + 2 syncs for a transaction that writes to N databases and F data files in all: the beginning
     * of each database, every data file, the marker and its directory (the commit), then the state record of each
     * database. One that names several databases and writes to one of them makes no marker and syncs as for one.
     */
    public function aTransactionOverSeveralDatabasesSyncsTheMarkerAndItsDirectory(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $db->insert('ta', self::records(5));
        $db->insert('tb', self::records(3));
        // the first marker ever makes its directory: not what is counted here
        $db->transaction(['ta', 'tb'], function (\noneDB $t) {
            $t->update('ta', [['key' => 0], ['set' => ['w' => 0]]]);
            $t->update('tb', [['key' => 0], ['set' => ['w' => 0]]]);
        });

        $this->recordSyncs();
        $steps = [];
        $db->transaction(['tb', 'ta'], function (\noneDB $t) use (&$steps) {
            $t->update('ta', [['key' => 1], ['set' => ['n' => 100]]]);
            $steps[] = $this->synced(['ta', 'tb']);
            $t->insert('tb', ['v' => 'new', 'n' => 50]);
            $steps[] = $this->synced(['ta', 'tb']);
            $t->delete('ta', ['key' => 4]);
            $steps[] = $this->synced(['ta', 'tb']);
        });
        $this->assertSame([['ta LOCK'], ['ta LOCK', 'tb LOCK'], ['ta LOCK', 'tb LOCK']], $steps, 'each database begins at its first write');
        $all = $this->synced(['ta', 'tb']);
        $this->assertCount(8, $all, json_encode($all));
        $data = array_slice($all, 2, 2);
        sort($data);
        $this->assertSame(['ta main', 'tb main'], $data, 'every data file before the marker');
        $this->assertSame(['marker temp', 'markers'], array_slice($all, 4, 2), 'the record of the marker before its rename, then its directory');
        $records = array_slice($all, 6, 2);
        sort($records);
        $this->assertSame(['ta LOCK', 'tb LOCK'], $records, 'the state record of each database');
        $this->assertSame([], $this->markers(), 'the marker is removed when every database is done');
        $last = $this->last($db);
        $this->assertSame(['transaction', 'tb', 'committed'], [$last['op'], $last['db'], $last['outcome']]);
        $this->assertSame(['file', 'dir'], $last['required']);
        $this->assertSame($last['required'], $last['completed']);

        // several named, one written: as a transaction of one database
        $this->recordSyncs();
        $db->transaction(['ta', 'tb'], function (\noneDB $t) {
            $t->update('tb', [['key' => 1], ['set' => ['n' => 200]]]);
            $this->assertCount(4, $t->find('ta', 0));
        });
        $this->assertSame(['tb LOCK', 'tb main', 'tb LOCK'], $this->synced(['ta', 'tb']));

        $this->assertSame(
            [['v' => 'v0', 'n' => 0, 'w' => 0], ['v' => 'v1', 'n' => 100], ['v' => 'v2', 'n' => 2], ['v' => 'v3', 'n' => 3]],
            $this->afterRestart('ta', $config)
        );
        $this->assertSame(
            [['v' => 'v0', 'n' => 0, 'w' => 0], ['v' => 'v1', 'n' => 200], ['v' => 'v2', 'n' => 2], ['v' => 'new', 'n' => 50]],
            $this->afterRestart('tb', $config)
        );
    }

    /** @test §3.1: a transaction that wrote nothing syncs nothing, and performance mode syncs none of this */
    public function nothingIsSyncedForNothingAndNothingInPerformanceMode(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $db->insert('ta', self::records(3));
        $this->recordSyncs();
        $this->assertSame(3, $db->transaction(['ta'], function (\noneDB $t) {
            return $t->count('ta');
        }));
        $this->assertSame([], $this->calls, 'a transaction that only read');

        \noneDB::clearStaticCache();
        $plain = $this->db(self::QUIET + $config);
        $this->recordSyncs();
        $plain->transaction(['ta'], function (\noneDB $t) {
            $t->update('ta', [['key' => 0], ['set' => ['n' => 9]]]);
            $t->insert('ta', ['v' => 'p', 'n' => 1]);
        });
        $plain->bulkWrite('ta', [['update', ['key' => 1], ['set' => ['n' => 8]]], ['delete', ['key' => 2]]]);
        $this->assertSame([], $this->calls, 'performance mode');
        $this->assertSame([], $this->last($plain)['required']);
        $this->assertSame([['v' => 'v0', 'n' => 9], ['v' => 'v1', 'n' => 8], ['v' => 'p', 'n' => 1]], $this->afterRestart('ta', $config));
    }

    // ------------------------------------------------------------------ every sync fails in turn: one database

    public static function syncsOfOneDatabase(): array
    {
        $cases = [];
        foreach (['one file' => 1, 'two shards' => 2] as $layout => $files) {
            for ($n = 1; $n <= 2 * $files + 1; $n++) {
                $cases["$layout, sync $n of " . (2 * $files + 1)] = [$files, $n];
            }
        }
        return $cases;
    }

    /**
     * @test §3.1 and the table of outcomes: of the 2F + 1 syncs of a transaction over one database, the first F (the
     * beginning, a line for each further file) fail the write that needed them, and the F of the data files fail the
     * commit: DURABILITY_FAILED, rolled back, nothing applied. The last one is the commit's own: OUTCOME_UNKNOWN,
     * and what the commit wrote is what every reader finds.
     * @dataProvider syncsOfOneDatabase
     */
    public function everySyncOfATransactionOverOneDatabaseFailsInTurn(int $files, int $n): void
    {
        $config = $files === 1 ? ['shardingEnabled' => false] : ['shardingEnabled' => true, 'shardSize' => 4];
        $db = $this->durable($config);
        $before = self::records(12);
        $db->insert('fa', $before);
        $after = $before;
        $after[1]['n'] = 100;
        $after[5]['n'] = 500;
        $after[2]['w'] = 'x';

        $this->failSync($n);
        $returned = false;
        $run = function () use ($db, &$returned) {
            return $db->transaction(['fa'], function (\noneDB $t) use (&$returned) {
                $t->update('fa', [['key' => 1], ['set' => ['n' => 100]]]); // one file: main; shards: s0
                $t->update('fa', [['key' => 5], ['set' => ['n' => 500]]]); // shards: s1
                $t->update('fa', [['key' => 2], ['set' => ['w' => 'x']]]); // s0 again
                $returned = true;
                return 'done';
            });
        };
        if ($n <= 2 * $files) {
            $this->failing(\noneDB::DURABILITY_FAILED, $run);
            $this->assertSame($n > $files, $returned, $n > $files ? 'the sync of a data file belongs to the commit: the callback had returned' : 'the write that needed the sync threw: the callback did not go on');
            $last = $this->last($db);
            $this->assertSame(['transaction', 'fa', 'rolled_back', false], [$last['op'], $last['db'], $last['outcome'], $last['pendingRecovery'] ?? null]);
            $expected = $before;
        } else {
            $this->failing(\noneDB::OUTCOME_UNKNOWN, $run);
            $this->assertTrue($returned);
            $last = $this->last($db);
            $this->assertSame(['transaction', 'fa', 'unknown'], [$last['op'], $last['db'], $last['outcome']]);
            $expected = $after; // the record of the commit was written; only its sync is not confirmed
        }
        $this->assertFailedSync($n, ['fa'], $n <= $files || $n === 2 * $files + 1 ? ['fa LOCK'] : ['fa main', 'fa s0', 'fa s1']);
        $this->hooksOff();
        $this->assertSame($expected, $this->plain($db->find('fa', 0)), 'this process, which holds caches');
        $this->assertSame($expected, $this->afterRestart('fa', $config));

        // nothing is carried over: the next transaction commits with every sync done
        $db = $this->durable($config);
        $this->recordSyncs();
        $db->transaction(['fa'], function (\noneDB $t) {
            $t->update('fa', [['key' => 0], ['set' => ['again' => true]]]);
        });
        $last = $this->last($db);
        $this->assertSame(['committed', $last['required']], [$last['outcome'], $last['completed']]);
        $expected[0]['again'] = true;
        $this->assertSame($expected, $this->afterRestart('fa', $config));
    }

    // ------------------------------------------------------------------ every sync fails in turn: several databases

    public static function syncsOfTwoDatabases(): array
    {
        $cases = [];
        foreach ([1 => 'the beginning of the first database', 2 => 'the beginning of the second', 3 => 'a data file', 4 => 'the other data file',
            5 => 'the marker', 6 => "the marker's directory", 7 => 'the state record of a database', 8 => 'the state record of the other'] as $n => $what) {
            $cases["sync $n: $what"] = [$n];
        }
        return $cases;
    }

    /**
     * @test §3.1 and the table of outcomes, a transaction over two databases (N + 2F + 2 = 8 syncs): a sync before the
     * marker fails the transaction for both (DURABILITY_FAILED, rolled back), the sync of the marker's record among
     * them (it comes before the rename). The rename is the commit: when the sync of the marker's directory can't be
     * confirmed the outcome is unknown, the databases stay pending and their next sessions complete them. A sync
     * after that is cleanup: the caller gets the callback's value.
     * @dataProvider syncsOfTwoDatabases
     */
    public function everySyncOfATransactionOverTwoDatabasesFailsInTurn(int $n): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $beforeA = self::records(5);
        $beforeB = self::records(3);
        $db->insert('ta', $beforeA);
        $db->insert('tb', $beforeB);
        $db->transaction(['ta', 'tb'], function (\noneDB $t) { // the directory of the markers is there
            $t->update('ta', [['key' => 0], ['set' => ['w' => 0]]]);
            $t->update('tb', [['key' => 0], ['set' => ['w' => 0]]]);
        });
        $beforeA[0]['w'] = 0;
        $beforeB[0]['w'] = 0;
        $afterA = $beforeA;
        $afterA[1]['n'] = 100;
        $afterB = array_merge($beforeB, [['v' => 'new', 'n' => 50]]);

        $this->failSync($n);
        $returned = false;
        $run = function () use ($db, &$returned) {
            return $db->transaction(['ta', 'tb'], function (\noneDB $t) use (&$returned) {
                $t->update('ta', [['key' => 1], ['set' => ['n' => 100]]]);
                $t->insert('tb', ['v' => 'new', 'n' => 50]);
                $returned = true;
                return 'done';
            });
        };
        if ($n <= 5) {
            $this->failing(\noneDB::DURABILITY_FAILED, $run);
            $this->assertSame($n > 2, $returned);
            $last = $this->last($db);
            $this->assertSame(['transaction', 'rolled_back', false], [$last['op'], $last['outcome'], $last['pendingRecovery'] ?? null]);
            $this->assertSame([], $this->markers(), 'no marker: nothing was committed');
            [$expectedA, $expectedB] = [$beforeA, $beforeB];
        } elseif ($n === 6) {
            $this->failing(\noneDB::OUTCOME_UNKNOWN, $run);
            $this->assertSame('unknown', $this->last($db)['outcome']);
            $this->assertCount(1, $this->markers(), 'the marker was made: that was the commit');
            [$expectedA, $expectedB] = [$afterA, $afterB];
            // the databases are pending until their next sessions (a report is none: it changes nothing)
            $this->hooksOff();
            $tree = $this->tree();
            foreach (['ta', 'tb'] as $name) {
                $report = $db->checkIntegrity($name);
                $this->assertSame([false, true, 'pending'], [$report['ok'], $report['pendingRecovery'], $report['transaction']['state'] ?? null], $name);
            }
            $this->assertSame($tree, $this->tree(), 'checkIntegrity() changed nothing');
        } else {
            $this->assertSame('done', $run());
            $this->assertSame('committed', $this->last($db)['outcome']);
            $this->assertCount(1, $this->markers(), 'the record of a database is not on the disk: the marker stays (§3.1: each record synced, then the marker goes)');
            [$expectedA, $expectedB] = [$afterA, $afterB];
        }
        $this->assertFailedSync($n, ['ta', 'tb'], [1 => ['ta LOCK'], 2 => ['tb LOCK'], 3 => ['ta main', 'tb main'], 4 => ['ta main', 'tb main'],
            5 => ['marker temp'], 6 => ['markers'], 7 => ['ta LOCK', 'tb LOCK'], 8 => ['ta LOCK', 'tb LOCK']][$n]);
        $this->hooksOff();
        $this->assertSame([$expectedA, $expectedB], [$this->plain($db->find('ta', 0)), $this->plain($db->find('tb', 0))], 'this process: both databases, or neither');
        $this->assertSame([$expectedA, $expectedB], [$this->afterRestart('ta', $config), $this->afterRestart('tb', $config)], 'after a restart');
        if ($n === 6) {
            $db = $this->db(self::QUIET + $config);
            foreach (['ta', 'tb'] as $name) {
                $this->assertContains('transaction-completed', array_column($db->getRecoveryLog($name, 50), 'action'), "$name was completed by its next session, not undone");
            }
            $this->assertSame([], $this->markers(), 'the marker goes when no database names it any more');
        }
    }

    // ------------------------------------------------------------------ the completion of a committed transaction

    /**
     * Leave a transaction over "ta" and "tb" as a process leaves it that is killed right after it made the marker
     * (STORAGE_FORMAT.md §7.4: the rename, the commit point) and before the sync of the marker's directory: both
     * databases are pending, the marker is there (its record was synced under its temp name), and nothing has synced
     * the marker by its name or its directory
     * @return array [the records of ta before, of tb before, of ta after, of tb after]
     */
    private function killedRightAfterItsMarker(array $config): array
    {
        if (!function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('needs POSIX signals and proc_open');
        }
        $db = $this->durable($config);
        $beforeA = self::records(5);
        $beforeB = self::records(3);
        $db->insert('ta', $beforeA);
        $db->insert('tb', $beforeB);
        $db->transaction(['ta', 'tb'], function (\noneDB $t) { // the directory of the markers is there
            $t->update('ta', [['key' => 0], ['set' => ['w' => 0]]]);
            $t->update('tb', [['key' => 0], ['set' => ['w' => 0]]]);
        });
        $beforeA[0]['w'] = $beforeB[0]['w'] = 0;
        $afterA = $beforeA;
        $afterA[1]['n'] = 100;
        $afterB = array_merge($beforeB, [['v' => 'new', 'n' => 50]]);
        unset($db);
        \noneDB::clearStaticCache();

        $synced = sys_get_temp_dir() . '/nonedb_txn_synced_' . bin2hex(random_bytes(6)) . '.log';
        $script = $this->childScript('
            noneDB\Tests\Support\Testing::set("osFamily", "Linux");
            noneDB\Tests\Support\Testing::set("syncFn", function ($fp, $kind, $path) {
                file_put_contents(' . var_export($synced, true) . ', $path . "\n", FILE_APPEND);
                return true;
            });
            noneDB\Tests\Support\Testing::setFaultHook(function ($point) {
                if ($point === "txn:marked") {
                    posix_kill(getmypid(), 9);
                }
            });
            $db = ' . $this->childDb(array_merge(['durability' => 'durable'], self::QUIET, $config)) . ';
            $db->transaction(["ta", "tb"], function ($t) {
                $t->update("ta", [["key" => 1], ["set" => ["n" => 100]]]);
                $t->insert("tb", ["v" => "new", "n" => 50]);
            });
            echo "the transaction returned";');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // no shell: the kill reaches PHP
        $printed = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $paths = (string)@file_get_contents($synced);
        @unlink($synced);
        $this->assertSame('', $printed, 'the process was killed inside its commit');
        $this->assertCount(1, $this->markers(), 'the marker was made');
        $this->assertMatchesRegularExpression('~/\.nonedb-maintenance/txn/[0-9a-f]{32}\.tmp[0-9a-f]{8}\n~', $paths, 'the record was synced before the rename');
        $this->assertDoesNotMatchRegularExpression('~/\.nonedb-maintenance/txn(/[0-9a-f]{32})?\n~', $paths, 'the state of the test: nothing has synced the marker or its directory');
        foreach (['ta', 'tb'] as $name) {
            $this->assertTrue($this->pendingUnder($name, $this->markers()[0]), "$name is pending: " . json_encode(Formats::transactionArea($this->dbPath($name, 'lock'))));
        }
        return [$beforeA, $beforeB, $afterA, $afterB];
    }

    /** The lock file of a database says: pending, under the transaction of this id (§4.2.1) */
    private function pendingUnder(string $name, string $id): bool
    {
        clearstatcache();
        $area = Formats::transactionArea($this->dbPath($name, 'lock'));
        return in_array('m', $area['flags'], true) && ($area['header']['id'] ?? null) === $id && $area['header']['epoch'] === $area['epoch'];
    }

    /**
     * @test §3.1 "Recovery of a pending database whose marker holds the record of its transaction", STORAGE_FORMAT.md
     * §7.4 steps 2 and 6: the session that completes a database syncs the marker, the marker's directory and the two
     * above it, and only then writes and syncs the record that says "completed" (the process that made the marker
     * was killed right after the rename, before the sync of the marker's directory).
     * The marker stays while the other database names it; the session that completes the last one syncs the lock
     * file of the other before the marker goes.
     */
    public function aCompletionSyncsTheMarkerAndItsDirectoryBeforeTheRecordOfItsDatabase(): void
    {
        $config = ['shardingEnabled' => false];
        [, , $afterA, $afterB] = $this->killedRightAfterItsMarker($config);
        $id = $this->markers()[0];
        $db = $this->durable($config);

        $this->recordSyncs();
        $this->assertSame($afterB, $this->plain($db->find('tb', 0)), 'tb is completed, not undone');
        $synced = $this->synced(['ta', 'tb']);
        $this->assertSame(['marker', 'markers', 'maintenance', 'store', 'tb LOCK'], array_slice($synced, 0, 5), 'the marker, its directories, then the record of tb: ' . json_encode($synced));
        $this->assertSame([$id], $this->markers(), 'ta still names the marker');
        $this->assertTrue($this->pendingUnder('ta', $id));
        $this->assertNotContains('ta LOCK', $synced, 'the lock file of a database that names the marker is left alone');

        $this->recordSyncs();
        $this->assertSame($afterA, $this->plain($db->find('ta', 0)), 'ta is completed, not undone');
        $synced = $this->synced(['ta', 'tb']);
        $this->assertSame(['marker', 'markers', 'maintenance', 'store', 'ta LOCK'], array_slice($synced, 0, 5), 'the marker, its directories, then the record of ta: ' . json_encode($synced));
        $this->assertContains('tb LOCK', array_slice($synced, 5), 'before the marker goes, the lock file of the other database is synced: ' . json_encode($synced));
        $this->assertCount(1, array_keys($synced, 'ta LOCK', true), 'the record of ta is synced once: its session knows that it is on the disk');
        $this->assertSame([], $this->markers(), 'no database names the marker any more');
        foreach ($this->calls as $call) {
            $this->assertTrue($call[2]);
        }
        $this->hooksOff();
        foreach (['ta', 'tb'] as $name) {
            $this->assertContains('transaction-completed', array_column($db->getRecoveryLog($name, 50), 'action'), $name);
        }
        $this->assertSame([$afterA, $afterB], [$this->afterRestart('ta', $config), $this->afterRestart('tb', $config)]);
    }

    public static function syncsOfACompletion(): array
    {
        return ['sync 1: the marker' => [1], "sync 2: the marker's directory" => [2], 'sync 3: the directory above it' => [3],
            "sync 4: the store's directory" => [4], 'sync 5: the record of the database' => [5]];
    }

    /**
     * @test §3.1 "Recovery of a pending database whose marker holds the record of its transaction": every sync of a
     * completion fails in turn. The session fails with DURABILITY_FAILED. While the marker or one of its directories is
     * not synced, nothing on the disk may say that the database is completed: it stays pending, and a power loss that
     * takes the marker (which no sync has made durable) leaves both databases to be undone. Once all four are synced
     * the marker is on the disk: a power loss that takes the record of the database (written, its sync not confirmed)
     * leaves both to be completed. Either
     * way: both databases have the transaction, or neither.
     * @dataProvider syncsOfACompletion
     */
    public function everySyncOfACompletionFailsInTurn(int $n): void
    {
        $config = ['shardingEnabled' => false];
        [$beforeA, $beforeB, $afterA, $afterB] = $this->killedRightAfterItsMarker($config);
        $id = $this->markers()[0];
        $lock = $this->dbPath('tb', 'lock');
        $pending = (string)file_get_contents($lock); // what the disk has of it: the Begin write was synced
        $db = $this->durable($config);

        $this->failSync($n);
        $this->failing(\noneDB::DURABILITY_FAILED, function () use ($db) {
            return $db->find('tb', 0);
        });
        $this->assertFailedSync($n, ['ta', 'tb'], [1 => ['marker'], 2 => ['markers'], 3 => ['maintenance'], 4 => ['store'], 5 => ['tb LOCK']][$n]);
        $this->hooksOff();
        unset($db);
        \noneDB::clearStaticCache();
        $this->assertSame([$id], $this->markers(), 'the marker is there');
        $this->assertTrue($this->pendingUnder('ta', $id), 'ta was not opened');
        if ($n < 5) {
            $this->assertTrue($this->pendingUnder('tb', $id), 'tb stays pending: its marker is not on the disk yet: ' . json_encode(Formats::transactionArea($lock)));
            // The power is lost. No sync has made the name of the marker durable (its directories): it is gone.
            $this->assertTrue(unlink($this->testDbDir . '.nonedb-maintenance/txn/' . $id));
            [$expectedA, $expectedB, $action] = [$beforeA, $beforeB, 'transaction-rolled-back'];
        } else {
            // The power is lost. The marker and its directories were synced; the record of tb was written, and its
            // sync was not confirmed: the lock file is what its last sync left, the Begin write of the transaction.
            file_put_contents($lock, $pending);
            [$expectedA, $expectedB, $action] = [$afterA, $afterB, 'transaction-completed'];
        }
        clearstatcache();
        $this->assertSame([$expectedA, $expectedB], [$this->afterRestart('ta', $config), $this->afterRestart('tb', $config)], 'both databases have the transaction, or neither');
        $db = $this->db(self::QUIET + $config);
        foreach (['ta', 'tb'] as $name) {
            $this->assertContains($action, array_column($db->getRecoveryLog($name, 50), 'action'), $name);
        }
        $this->assertSame([], $this->markers());
    }

    /**
     * @test §3.1 "Recovery of a pending database whose marker holds the record of its transaction", STORAGE_FORMAT.md
     * §7.4 step 2: a marker that is there and can't be read decides nothing, and is not synced either: the session
     * fails before any sync, and the database stays pending until a session can read the marker and make it durable
     */
    public function aMarkerThatCannotBeReadCompletesNothing(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('needs a file an unprivileged process can make unreadable');
        }
        $config = ['shardingEnabled' => false];
        [, , $afterA, $afterB] = $this->killedRightAfterItsMarker($config);
        $id = $this->markers()[0];
        $marker = $this->testDbDir . '.nonedb-maintenance/txn/' . $id;
        $db = $this->durable($config);
        $this->recordSyncs();
        $this->assertTrue(chmod($marker, 0));
        try {
            $thrown = $this->failing(0, function () use ($db) {
                return $db->find('tb', 0);
            });
        } finally {
            chmod($marker, 0640);
        }
        $this->assertStringContainsString('cannot read', $thrown->getMessage());
        $this->assertSame([], $this->calls, 'nothing was synced: the marker comes first');
        $this->assertTrue($this->pendingUnder('tb', $id), 'tb stays pending');
        $this->assertSame([$afterA, $afterB], [$this->plain($db->find('ta', 0)), $this->plain($db->find('tb', 0))], 'the next sessions complete both');
        $this->assertSame([], $this->markers());
    }

    /**
     * @test §3.1 "Performance mode syncs none of this and writes the same bytes": a completion by the marker, and
     * the removal of the marker when the last database is done, make no sync in performance mode
     */
    public function aCompletionInPerformanceModeSyncsNothing(): void
    {
        $config = ['shardingEnabled' => false];
        [, , $afterA, $afterB] = $this->killedRightAfterItsMarker($config);
        $db = $this->db(self::QUIET + $config);
        $this->recordSyncs();
        $this->assertSame([$afterB, $afterA], [$this->plain($db->find('tb', 0)), $this->plain($db->find('ta', 0))], 'both are completed');
        $this->assertSame([], $this->markers(), 'no database names the marker any more');
        $this->assertSame([], $this->calls, 'performance mode');
    }

    public static function lockFilesOfTheOtherDatabase(): array
    {
        return ['it can be synced' => [true], 'it cannot be synced' => [false]];
    }

    /**
     * @test STORAGE_FORMAT.md §7.4 step 6, §3.1: a marker goes only when no database needs it any more, and in durable
     * mode a database needs it until its End write is on the disk. Here the session that completed ta wrote the
     * record and could not sync it. The session that completes tb then finds no open header in the lock file of ta:
     * it syncs that file before it removes the marker, and leaves the marker when it can't. A power loss that takes
     * the record of ta then finds the marker, and ta is completed as tb was.
     * @dataProvider lockFilesOfTheOtherDatabase
     */
    public function aMarkerGoesOnlyWhenTheRecordOfEveryDatabaseIsOnTheDisk(bool $syncable): void
    {
        $config = ['shardingEnabled' => false];
        [, , $afterA, $afterB] = $this->killedRightAfterItsMarker($config);
        $id = $this->markers()[0];
        $lock = $this->dbPath('ta', 'lock');
        $pending = (string)file_get_contents($lock);
        $ofA = function (int $number, string $kind, string $rel): bool {
            return $kind === 'file' && $rel === $this->locatorOf('ta') . '.ndb4/LOCK';
        };
        $db = $this->durable($config);

        // the record of ta is written and not synced
        $this->syncs($ofA);
        $this->failing(\noneDB::DURABILITY_FAILED, function () use ($db) {
            return $db->find('ta', 0);
        });
        $this->assertSame(['marker', 'markers', 'maintenance', 'store', 'ta LOCK'], $this->synced(['ta', 'tb']));
        $area = Formats::transactionArea($lock);
        $this->assertSame([[], null], [$area['flags'], $area['header']], 'the state of the test: the lock file of ta says "completed", and no sync has confirmed it');
        $this->assertSame([$id], $this->markers());

        // the session that completes tb
        if ($syncable) {
            $this->recordSyncs();
        } else {
            $this->syncs($ofA);
        }
        $this->assertSame($afterB, $this->plain($db->find('tb', 0)), 'tb is completed, whatever becomes of the marker');
        $synced = $this->synced(['ta', 'tb']);
        $this->assertSame(['marker', 'markers', 'maintenance', 'store', 'tb LOCK'], array_slice($synced, 0, 5), json_encode($synced));
        $this->assertContains('ta LOCK', array_slice($synced, 5), 'the lock file of ta is synced before anything is decided: ' . json_encode($synced));
        $this->assertSame($syncable ? [] : [$id], $this->markers(), $syncable ? 'every record is on the disk: the marker goes' : 'the record of ta is not on the disk: the marker stays');
        if (!$syncable) {
            $this->assertSame($this->locatorOf('ta') . '.ndb4/LOCK', $db->getDurability()['lastSyncError']['path'] ?? null, 'the sync that failed is reported');
        }
        $this->hooksOff();
        unset($db);
        \noneDB::clearStaticCache();
        if (!$syncable) {
            // The power is lost: the lock file of ta is what its last sync left, the Begin write of the transaction
            file_put_contents($lock, $pending);
            clearstatcache();
        }
        $this->assertSame([$afterA, $afterB], [$this->afterRestart('ta', $config), $this->afterRestart('tb', $config)], 'both databases have the transaction');
        $this->assertSame([], $this->markers());
    }

    // ------------------------------------------------------------------ an undo that can't finish

    public static function undos(): array
    {
        return ['the callback threw' => [true], 'a data file could not be synced at the commit' => [false]];
    }

    /**
     * @test §3.1 "Undo in the process", the table of outcomes: when a file can't be cut back durably the database stays
     * pending. The caller gets the exception that caused the undo, lastOperation says rolled_back with
     * pendingRecovery, the reports show the pending transaction and change nothing, and the next session of any
     * kind finishes the undo before it reads.
     * @dataProvider undos
     */
    public function anUndoThatCannotFinishLeavesTheDatabasePendingForItsNextSession(bool $throws): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $before = self::records(5);
        $db->insert('ta', $before);
        $boom = new \DomainException('no');

        // every sync of the data file fails: the one of the commit (when it comes to that), and the one of the cut
        $this->syncs(function (int $number, string $kind, string $rel) {
            return $kind === 'file' && preg_match('~/segments/main\.jsonl$~', $rel) === 1;
        });
        $thrown = null;
        try {
            $db->transaction(['ta'], function (\noneDB $t) use ($throws, $boom) {
                $t->update('ta', [['key' => 1], ['set' => ['n' => 100]]]);
                $t->insert('ta', ['v' => 'new', 'n' => 50]);
                if ($throws) {
                    throw $boom;
                }
            });
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\Exception $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the transaction did not commit');
        if ($throws) {
            $this->assertSame($boom, $thrown, 'the exception that caused the undo');
        } else {
            $this->assertSame(\noneDB::DURABILITY_FAILED, $thrown->getCode(), get_class($thrown) . ': ' . $thrown->getMessage());
        }
        $last = $this->last($db);
        $this->assertSame(['transaction', 'ta', 'rolled_back', true], [$last['op'], $last['db'], $last['outcome'], $last['pendingRecovery'] ?? null]);

        // the reports: the transaction is shown, nothing is changed
        $this->hooksOff();
        $tree = $this->tree();
        $report = $db->checkIntegrity('ta');
        $this->assertSame([false, true], [$report['ok'], $report['pendingRecovery']]);
        $this->assertSame('pending', $report['transaction']['state'] ?? null, json_encode($report['transaction'] ?? null));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string)($report['transaction']['id'] ?? ''));
        $this->assertTrue($db->getMetrics('ta')['database']['state']['recoveryPending']);
        $this->assertIsArray($db->query('ta')->where(['v' => 'v1'])->explain());
        $this->assertSame($tree, $this->tree(), 'checkIntegrity(), getMetrics() and explain() changed nothing');

        // the next session finishes the undo before it reads. The undo in the process had cut the file and could
        // not sync the cut, so nothing says that the cut is on the disk: the recovery finds the file at its size,
        // cuts nothing, and syncs it all the same before the state record without the mark, which is synced last
        // (§3.1: no record may say "no transaction" durably while a file of it may still come back longer)
        $this->recordSyncs();
        $this->assertSame($before, $this->plain($db->find('ta', 0)));
        $this->assertSame(['ta main', 'ta LOCK'], array_slice($this->synced(['ta']), 0, 2), 'the recovery syncs the file of the journal, then the record (and then what its log needs)');
        $this->hooksOff();
        $report = $db->checkIntegrity('ta');
        $this->assertSame([true, false, null], [$report['ok'], $report['pendingRecovery'], $report['transaction']]);
        $this->assertContains('transaction-rolled-back', array_column($db->getRecoveryLog('ta', 50), 'action'));
        $this->assertSame($before, $this->afterRestart('ta', $config));
        $this->assertSame([5], $this->db(self::QUIET + $config)->insert('ta', ['v' => 'next'])['keys'], 'one file: as before the transaction, the key is given again');
    }

    /**
     * @test §3.1, the commit of one database: "sync every data file (F) and the directory of every file created": a
     * bulkWrite() whose insert begins a new shard syncs the new data file, then the directory it was made in, then
     * the state record that commits
     */
    public function theDirectoryOfADataFileTheWriteMadeIsSyncedBeforeTheCommit(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 4];
        $db = $this->durable($config);
        $model = self::records(4);
        $db->insert('nd', $model); // shard 0 is full
        $segments = 'dir ' . $this->rel(rtrim($this->dbPath('nd', 'gen'), '/') . '/segments');

        $this->recordSyncs();
        $new = [['v' => 'new4', 'n' => 4], ['v' => 'new5', 'n' => 5]];
        $this->assertSame(['results' => [['n' => 2, 'keys' => [4, 5]]]], $db->bulkWrite('nd', [['insert', $new]]));
        $all = $this->synced(['nd']);
        $this->assertSame(['nd s1', $segments, 'nd LOCK'], array_slice($all, -3), 'the new file, its directory, the commit: ' . json_encode($all));
        $this->assertSame([count($all) - 2], array_keys($all, $segments, true), 'the directory once');
        $this->assertSame('nd LOCK', $all[0], 'the beginning');
        $this->assertSame(array_merge($model, $new), $this->afterRestart('nd', $config));

        // a write into files that are there syncs no directory of segments
        $this->recordSyncs();
        $this->assertSame(['results' => [['n' => 1]]], $db->bulkWrite('nd', [['update', ['key' => 5], ['set' => ['n' => 50]]]]));
        $this->assertSame(['nd LOCK', 'nd s1', 'nd LOCK'], $this->synced(['nd']));
    }

    /**
     * @test §3.1 "Undo in the process": "cut every file back (synced) … the state record without `m` (synced)": a
     * bulkWrite() whose second entry is refused has synced the beginning; its undo syncs the file it cut and then
     * the state record. (That record has to be on the disk before anything later is: the journal it closes names
     * the sizes its files had, and a later write that is committed lies beyond them.)
     */
    public function anUndoInTheProcessSyncsWhatItCutAndThenTheRecord(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $model = self::records(3);
        $db->insert('un', $model);

        $this->recordSyncs();
        $answer = $db->bulkWrite('un', [['update', ['key' => 0], ['set' => ['n' => 100]]], ['update', ['key' => 1], ['inc' => ['v' => 1]]]]);
        $this->assertSame([[], 1], [$answer['results'], $answer['op'] ?? null], json_encode($answer));
        $this->assertSame(['un LOCK', 'un main', 'un LOCK'], $this->synced(['un']), 'the beginning; the cut; the record that closes the journal');
        $last = $this->last($db);
        $this->assertSame(['bulkWrite', 'rolled_back'], [$last['op'], $last['outcome']]);
        $this->assertArrayNotHasKey('pendingRecovery', $last);
        $this->assertSame($model, $this->afterRestart('un', $config));
    }

    public static function syncsOfARecovery(): array
    {
        return ['sync 1: the data file of the journal' => [1], 'sync 2: the state record that closes the journal' => [2], 'sync 3: what follows the recovery' => [3]];
    }

    /**
     * @test §3.1, §5: the recovery of a pending database makes the syncs of an undo, and each of them can fail. The
     * session that recovers then fails (before the record that closes the journal is written: nothing is closed;
     * after it: the outcome is unknown), and the database is never left in a state no session can leave: the next
     * session finds a pending transaction and undoes it, or finds it undone. Then the records are those before the
     * transaction, nothing is pending, and the database takes a write.
     * @dataProvider syncsOfARecovery
     */
    public function everySyncOfARecoveryFailsInTurn(int $n): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $before = self::records(5);
        $db->insert('rc', $before);
        // a pending database: the undo in the process could not sync what it cut
        $this->syncs(function (int $number, string $kind, string $rel) {
            return $kind === 'file' && preg_match('~/segments/main\.jsonl$~', $rel) === 1;
        });
        try {
            $db->transaction(['rc'], function (\noneDB $t) {
                $t->update('rc', [['key' => 1], ['set' => ['n' => 100]]]);
                $t->insert('rc', ['v' => 'new', 'n' => 50]);
                throw new \DomainException('no');
            });
            $this->fail('the transaction is undone');
        } catch (\DomainException $e) {
        }
        $this->assertTrue($this->last($db)['pendingRecovery'] ?? false, 'the state of the test: a pending database');

        // the recovery, with its sync $n failing
        $this->failSync($n);
        $thrown = null;
        try {
            $found = $db->find('rc', 0);
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $made = $this->synced(['rc']);
        $this->hooksOff();
        if (count($made) < $n) {
            $this->assertNull($thrown, "the recovery makes fewer than $n syncs: " . json_encode($made));
        } elseif ($thrown !== null) {
            $this->assertContains($thrown->getCode(), [\noneDB::DURABILITY_FAILED, \noneDB::OUTCOME_UNKNOWN], get_class($thrown) . ': ' . $thrown->getMessage());
        }
        if ($thrown === null) {
            $this->assertSame($before, $this->plain($found));
        }

        // whatever that session left, the next one leaves the database as it was before the transaction
        $this->assertSame($before, $this->plain($db->find('rc', 0)), 'the next session, after ' . json_encode($made));
        $report = $db->checkIntegrity('rc');
        $this->assertSame([true, false, null], [$report['ok'], $report['pendingRecovery'], $report['transaction']], json_encode($report));
        $this->assertNotContains('m', $this->lockState('rc')['flags']);
        $this->assertSame($before, $this->afterRestart('rc', $config));
        $this->assertSame([5], $this->db(self::QUIET + $config)->insert('rc', ['v' => 'next'])['keys']);
    }

    // ------------------------------------------------------------------ bulkWrite()

    public static function syncsOfABulkWrite(): array
    {
        return ['sync 1: the beginning' => [1], 'sync 2: the data file' => [2], 'sync 3: the commit' => [3]];
    }

    /**
     * @test §3.1: a bulkWrite() is a transaction of its database. A sync that fails before its commit undoes every
     * entry (DURABILITY_FAILED: thrown, never an error answer); the commit's own sync failing is OUTCOME_UNKNOWN.
     * @dataProvider syncsOfABulkWrite
     */
    public function everySyncOfABulkWriteFailsInTurn(int $n): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->durable($config);
        $before = self::records(6);
        $db->insert('bw', $before);
        $after = $before;
        $after[0]['n'] = 10;
        $after[] = ['v' => 'new', 'n' => 50];
        unset($after[2]);
        $after = array_values($after);

        $this->failSync($n);
        $this->failing($n < 3 ? \noneDB::DURABILITY_FAILED : \noneDB::OUTCOME_UNKNOWN, function () use ($db) {
            return $db->bulkWrite('bw', [['update', ['key' => 0], ['set' => ['n' => 10]]], ['insert', ['v' => 'new', 'n' => 50]], ['delete', ['key' => 2]]]);
        });
        $last = $this->last($db);
        $this->assertSame(['bulkWrite', 'bw', $n < 3 ? 'rolled_back' : 'unknown'], [$last['op'], $last['db'], $last['outcome']]);
        $this->assertFailedSync($n, ['bw'], [$n === 2 ? 'bw main' : 'bw LOCK']);
        $expected = $n < 3 ? $before : $after;
        $this->hooksOff();
        $this->assertSame($expected, $this->plain($db->find('bw', 0)), 'every entry, or none');
        $this->assertSame($expected, $this->afterRestart('bw', $config));
    }
}
