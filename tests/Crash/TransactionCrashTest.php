<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * A journaled write is all or nothing under SIGKILL (docs/DURABILITY.md §3.1, §5; docs/STORAGE_FORMAT.md §4.2.1,
 * §7.4; v4.1 SPEC §13): a bulkWrite(), and every database of a transaction().
 *
 * The kill points are not listed by hand. Each operation runs once in a process whose fault hook writes down every
 * fault point the engine passes, in order (the recording); then it runs again from the same files once for every
 * recorded point, and is killed there. What the database must hold afterwards follows from where the point lies in
 * the recording, never from what the engine answers: before the commit event (the point the engine passes right
 * after the write that commits: "txn:committed") the database is as before the operation; at it or after it, as
 * after. Both states come from a model of the records the test wrote. A recording that lacks a point of the protocol
 * fails the test.
 */
class TransactionCrashTest extends RegressionTestCase
{
    private const DB = 'tc';

    /** @var array<string, string> name => a copy of the test directory in a state a test goes back to */
    private $templates = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('needs POSIX signals and proc_open');
        }
    }

    protected function tearDown(): void
    {
        Testing::setFaultHook(null);
        foreach ($this->templates as $dir) {
            $this->removeDirectoryTree($dir);
        }
        $this->templates = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the model

    private static function seed(int $n): array
    {
        $records = [];
        for ($i = 0; $i < $n; $i++) {
            $records[] = ['n' => $i, 'g' => $i % 3, 'u' => "u$i", 'loc' => ['type' => 'Point', 'coordinates' => [$i, $i]]];
        }
        return $records;
    }

    private static function record(int $n, string $u): array
    {
        return ['n' => $n, 'g' => 9, 'u' => $u, 'loc' => ['type' => 'Point', 'coordinates' => [$n % 50, 1]]];
    }

    /**
     * The operations: the settings, the calls that build the state before, the entries of the bulkWrite() (model
     * entries: ['insert', records], ['update', equalities, values set], ['delete', equalities]; the equality "key"
     * is the record's key) and the points its recording must have besides those of every journaled write
     */
    private function operations(): array
    {
        return [
            'one file' => [
                'config' => ['shardingEnabled' => false],
                'before' => [['insert', self::seed(12)], ['delete', ['n' => 7]]],
                'bulk' => [
                    ['insert', [self::record(300, 'a'), self::record(301, 'b')]],                              // keys 12, 13
                    ['update', ['g' => 0], ['b' => 1]],                                                        // keys 0, 3, 6, 9
                    ['delete', ['g' => 2]],                                                                    // keys 2, 5, 8, 11
                ],
                'points' => [],
            ],
            'shards, one of them new' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'before' => [['insert', self::seed(8)], ['delete', ['n' => 5]]],
                'bulk' => [
                    ['insert', [self::record(300, 'a'), self::record(301, 'b'), self::record(302, 'c')]],      // keys 8, 9, 10: shard 2
                    ['update', ['g' => 0], ['b' => 1]],                                                        // keys 0, 3, 6: shards 0, 1
                    ['delete', ['g' => 2]],                                                                    // key 2 (5 is gone): shard 0
                    ['delete', ['n' => 4]],                                                                    // key 4: shard 1
                ],
                'points' => ['txn:line', 'txn:lined', 'shard:created'],
            ],
            'shards with a field index and a spatial index' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'before' => [['insert', self::seed(7)], ['fieldIndex', 'g'], ['spatialIndex', 'loc'], ['delete', ['n' => 2]]],
                'bulk' => [
                    ['update', ['n' => 1], ['g' => 7]],                                                        // key 1: shard 0
                    ['insert', [self::record(300, 'a'), self::record(301, 'b'), self::record(302, 'c')]],      // keys 7 (shard 1), 8, 9 (shard 2, new)
                    ['delete', ['g' => 0]],                                                                    // keys 0, 3, 6
                ],
                'points' => ['txn:line', 'txn:lined', 'shard:created'],
                'spatial' => true,
            ],
            'a unique rule whose global index is made inside' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'before' => [['insert', self::seed(8)], ['unique', 'u'], ['lose', 'gfx', 'u']],
                'bulk' => [
                    ['delete', ['n' => 1]],                                                                    // shard 0 has an append ...
                    ['insert', [self::record(400, 'u1')]],                                                     // ... when the check of "u1" makes the index again
                    ['update', ['n' => 6], ['u' => 'moved']],
                ],
                'points' => ['txn:line', 'txn:lined'],
            ],
            'the checkpoints and field indexes of three shards are made again inside' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                // Each of the three is a segment that gets a new epoch, under a new lock epoch (§6.4): the header
                // goes out again with each, and the global index, which is written before each, has one line
                'before' => [['insert', self::seed(12)], ['fieldIndex', 'g'], ['lost', 0, 'g'], ['lost', 1, 'g'], ['lost', 2, 'g']],
                'bulk' => [
                    ['insert', [self::record(300, 'a')]],                                                      // key 12: shard 3, new. The journal is open ...
                    ['delete', ['g' => 0]],                                                                    // ... when the lookup reads the shards 0, 1, 2: keys 0, 3, 6, 9
                ],
                'points' => ['txn:line', 'txn:lined', 'shard:created'],
            ],
            'the database is created by it' => [
                'config' => ['shardingEnabled' => false],
                'before' => [],
                'bulk' => [
                    ['insert', [self::record(1, 'a'), self::record(2, 'b'), self::record(3, 'c')]],
                    ['update', ['n' => 2], ['b' => 1]],
                    ['delete', ['n' => 1]],
                ],
                'points' => [],
            ],
            'the file of a shard nothing lists is moved aside inside' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'before' => [['insert', self::seed(8)], ['leftover', 2]],
                'bulk' => [
                    ['delete', ['n' => 1]],                                                                    // the journal is open ...
                    ['insert', [self::record(300, 'a')]],                                                      // ... when key 8 needs shard 2: a new lock epoch
                ],
                'points' => ['txn:line', 'txn:lined', 'shard:created'],
                'leftover' => true,
            ],
            'the write buffer is flushed first' => [
                'config' => ['shardingEnabled' => false, 'bufferEnabled' => true],
                'verify' => ['shardingEnabled' => false],
                'before' => [['buffered', self::seed(6)]],
                'bulk' => [
                    ['insert', [self::record(300, 'a')]],                                                      // key 6
                    ['update', ['g' => 1], ['b' => 1]],
                    ['delete', ['n' => 0]],
                ],
                'points' => ['independent:run'],
            ],
            'a flush a killed process left is finished first, into shards' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000, 'bufferEnabled' => true],
                'verify' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                // keys 0 … 5 in the shards 0 and 1; then three records in the write buffer, whose flush was killed
                // right after it renamed the buffer (§1: flushing.{K}.jsonl, K the key of its first record)
                'before' => [['buffered', self::seed(6)], ['flushed'], ['buffered', [self::record(200, 'x'), self::record(201, 'y'), self::record(202, 'z')]], ['interrupted', 6]],
                'bulk' => [
                    ['update', ['n' => 1], ['b' => 1]],                                                        // key 1: shard 0
                    ['insert', [self::record(300, 'a')]],                                                      // key 9: shard 2, which the flush made
                    ['delete', ['n' => 4]],                                                                    // key 4: shard 1
                ],
                'points' => ['independent:run', 'txn:line', 'txn:lined', 'shard:created'],
            ],
        ];
    }

    /** Apply a model entry to [records by key, next key, deletes counted] */
    private static function apply(array $state, array $entry): array
    {
        [$records, $next, $deleted] = $state;
        $holds = function (int $key, array $record) use ($entry) {
            foreach ($entry[1] as $field => $value) {
                if (($field === 'key' ? $key : ($record[$field] ?? null)) !== $value) {
                    return false;
                }
            }
            return true;
        };
        if ($entry[0] === 'insert' || $entry[0] === 'buffered') {
            foreach ($entry[1] as $record) {
                $records[$next++] = $record;
            }
        } elseif ($entry[0] === 'update') {
            foreach ($records as $key => $record) {
                if ($holds($key, $record)) {
                    $records[$key] = array_merge($record, $entry[2]);
                }
            }
        } elseif ($entry[0] === 'delete') {
            foreach ($records as $key => $record) {
                if ($holds($key, $record)) {
                    unset($records[$key]);
                    $deleted++;
                }
            }
        }
        return [$records, $next, $deleted];
    }

    private static function applyAll(array $state, array $entries): array
    {
        foreach ($entries as $entry) {
            $state = self::apply($state, $entry);
        }
        return $state;
    }

    /** The entries of a bulkWrite() as the API takes them */
    private static function bulkOps(array $bulk): array
    {
        $ops = [];
        foreach ($bulk as $entry) {
            $ops[] = $entry[0] === 'update' ? ['update', $entry[1], ['set' => $entry[2]]] : $entry;
        }
        return $ops;
    }

    /**
     * The code of a bulkWrite() for a child process; a refusal is printed ("REFUSED:" and the entry's index)
     * @param array $more Entries as the API takes them, after those of the model
     */
    private static function bulkCode(array $bulk, array $more = [], string $db = self::DB): string
    {
        return '$result = $db->bulkWrite(' . var_export($db, true) . ', ' . var_export(array_merge(self::bulkOps($bulk), $more), true) . ');'
            . ' if (isset($result["error"])) { echo "REFUSED:", $result["op"], ";"; }';
    }

    // ------------------------------------------------------------------ states of the test directory

    /**
     * Build the state before an operation (through the API, in this process), keep a copy of the files as the
     * template "before", and return the model: [records by key, next key, deletes counted]
     */
    private function prepare(array $op): array
    {
        $this->cleanTestDirectory();
        $db = $this->db($op['config']);
        $states = [];
        foreach ($op['dbs'] ?? [self::DB => $op['before']] as $name => $calls) {
            $states[$name] = $this->build($db, (string)$name, $calls);
        }
        $this->snapshot('before');
        unset($db);
        \noneDB::clearStaticCache();
        return isset($op['dbs']) ? $states : $states[self::DB];
    }

    /** Make one database by its calls: its model */
    private function build(\noneDB $db, string $name, array $calls): array
    {
        $state = [[], 0, 0];
        foreach ($calls as $call) {
            if ($call[0] === 'insert') {
                $this->assertSame(count($call[1]), $db->insert($name, $call[1])['n']);
            } elseif ($call[0] === 'buffered') {
                foreach ($call[1] as $record) {
                    $this->assertSame(1, $db->insert($name, $record)['n']);
                }
                $this->assertFileExists($this->dbPath($name, 'buffer'), 'the records wait in the write buffer');
            } elseif ($call[0] === 'flushed') {
                $db->flush($name);
                clearstatcache();
                $this->assertFalse(is_file($this->dbPath($name, 'buffer')) && filesize($this->dbPath($name, 'buffer')) > 0, 'the write buffer is flushed');
            } elseif ($call[0] === 'interrupted') {
                // What a flush leaves that is killed right after its first step, the rename of the buffer
                $this->assertSame($state[1] - count(file($this->dbPath($name, 'buffer'))), $call[1], 'the key of the first record in the buffer');
                $this->assertTrue(rename($this->dbPath($name, 'buffer'), $this->dbPath($name, 'flushing', $call[1])));
            } elseif ($call[0] === 'delete') {
                $db->delete($name, $call[1]);
            } elseif ($call[0] === 'unique') {
                $this->assertSame(['ok' => true], $db->setRules($name, ['unique' => [$call[1]]]));
            } elseif ($call[0] === 'fieldIndex') {
                $this->assertTrue($db->createFieldIndex($name, $call[1])['success']);
            } elseif ($call[0] === 'spatialIndex') {
                $this->assertTrue($db->createSpatialIndex($name, $call[1])['success']);
            } elseif ($call[0] === 'lose') {
                $this->assertNotEmpty($db->find($name, [$call[2] => 'u0']), 'the lookup makes the global index');
                $file = $this->dbPath($name, $call[1], $call[2]);
                $this->assertFileExists($file);
                unlink($file);
            } elseif ($call[0] === 'lost') {
                // The checkpoint of a shard and its index of a field are gone (derived files, made again when needed)
                foreach ([$this->dbPath($name, 'kix', $call[1]), $this->dbPath($name, 'fx', $call[2], $call[1])] as $file) {
                    $this->assertFileExists($file);
                    unlink($file);
                }
            } elseif ($call[0] === 'torn') {
                // An append that never completed (§6: an unterminated last line is no record; the next append cuts it)
                file_put_contents($this->dbPath($name, 'data', $call[1]), '{"n":555,"g":0,"u":"torn"', FILE_APPEND);
            } elseif ($call[0] === 'leftover') {
                // A data file of a shard shards.json doesn't list (§6.1: left by a lost update of the list)
                $this->assertFileDoesNotExist($this->dbPath($name, 'data', $call[1]));
                file_put_contents($this->dbPath($name, 'data', $call[1]), '{"n":999,"g":0,"u":"left","key":' . ($call[1] * 4) . "}\n");
            }
            $state = self::apply($state, $call);
        }
        return $state;
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to)) {
            mkdir($to, 0777, true);
        }
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir("$from/$entry")) {
                self::copyTree("$from/$entry", "$to/$entry");
            } else {
                copy("$from/$entry", "$to/$entry");
            }
            chmod("$to/$entry", fileperms("$from/$entry") & 0777);
        }
    }

    /** Keep a copy of the test directory as it is now */
    private function snapshot(string $name): void
    {
        clearstatcache();
        if (isset($this->templates[$name])) {
            $this->removeDirectoryTree($this->templates[$name]);
        }
        $this->templates[$name] = sys_get_temp_dir() . '/nonedb_txn_template_' . bin2hex(random_bytes(6));
        self::copyTree(rtrim($this->testDbDir, '/'), $this->templates[$name]);
    }

    /** Put the test directory back into a kept state; this process holds nothing of the databases afterwards */
    private function restore(string $name): void
    {
        $this->cleanTestDirectory();
        self::copyTree($this->templates[$name], rtrim($this->testDbDir, '/'));
        clearstatcache();
    }

    /** A file of the kept state $name by its path in the test directory now */
    private function kept(string $name, string $path): string
    {
        return $this->templates[$name] . '/' . substr($path, strlen(rtrim($this->testDbDir, '/')) + 1);
    }

    // ------------------------------------------------------------------ processes

    /**
     * Run $body ($db is the instance) in a process of its own after $hooks, and return what it printed, then
     * "COMPLETED" (or "CODE:..." for an exception); a killed process printed nothing. The process is a fork of this
     * one where PHP can fork (it holds no cache of the database, as a new process), else a new PHP process, started
     * without a shell. NONEDB_TEST_NO_FORK=1 takes the second way.
     */
    private function child(array $config, string $hooks, string $body): string
    {
        \noneDB::clearStaticCache();
        clearstatcache();
        if (function_exists('pcntl_fork') && !getenv('NONEDB_TEST_NO_FORK')) {
            $out = sys_get_temp_dir() . '/nonedb_txn_child_' . bin2hex(random_bytes(6)) . '.out';
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'fork');
            if ($pid === 0) {
                // The child. It ends by SIGKILL whatever happens: nothing of the test runner may run in it.
                try {
                    ob_start();
                    try {
                        eval($hooks);
                        $db = eval('return ' . $this->childDb($config) . ';');
                        eval($body);
                        unset($db);
                        echo 'COMPLETED';
                    } catch (\Throwable $e) {
                        echo 'CODE:' . $e->getCode() . ':' . get_class($e) . ':' . $e->getMessage();
                    }
                    file_put_contents($out, (string)ob_get_clean());
                } finally {
                    posix_kill(getmypid(), 9);
                }
            }
            pcntl_waitpid($pid, $status);
            $printed = is_file($out) ? (string)file_get_contents($out) : '';
            @unlink($out);
            return trim($printed);
        }
        $script = $this->childScript('
            ' . $hooks . '
            try {
                $db = ' . $this->childDb($config) . ';
                ' . $body . '
                unset($db);
                echo "COMPLETED";
            } catch (\Throwable $e) {
                echo "CODE:" . $e->getCode() . ":" . get_class($e) . ":" . $e->getMessage();
            }
        ');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $printed = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return trim($printed);
    }

    /** A fault hook that writes every point it is called at into a file: [point, detail, database] per line */
    private function recorder(string $file): string
    {
        return 'noneDB\Tests\Support\Testing::setFaultHook(function ($p, $c = []) {
            $detail = isset($c["line"]) ? trim($c["line"]) : (isset($c["path"]) ? $c["path"] : (isset($c["file"]) ? $c["file"] : ""));
            file_put_contents(' . var_export($file, true) . ', json_encode([$p, $detail, isset($c["db"]) ? $c["db"] : null]) . "\n", FILE_APPEND);
        });';
    }

    /** A fault hook that kills the process at the $nth point it is called at (counted over all points) */
    private static function killer(int $nth): string
    {
        return 'noneDB\Tests\Support\Testing::setFaultHook(function ($p) {
            static $seen = 0;
            if (++$seen === ' . $nth . ') { posix_kill(getmypid(), 9); }
        });';
    }

    /**
     * The points a process passes while it runs $body to its end: [[point, detail], ...]
     * @param string $expect What the process prints
     */
    private function recording(array $config, string $body, string $platform = '', string $expect = 'COMPLETED'): array
    {
        $file = sys_get_temp_dir() . '/nonedb_txn_points_' . bin2hex(random_bytes(6)) . '.log';
        try {
            $this->assertSame($expect, $this->child($config, $platform . $this->recorder($file), $body), 'the recording run');
            return array_map(function ($line) {
                return json_decode($line, true);
            }, array_values(array_filter(explode("\n", (string)@file_get_contents($file)), 'strlen')));
        } finally {
            @unlink($file);
        }
    }

    /** Durable mode needs Linux: the process takes the platform and the syncs from hooks */
    private static function platform(array $mode): string
    {
        return isset($mode['durability'])
            ? 'noneDB\Tests\Support\Testing::set("osFamily", "Linux"); noneDB\Tests\Support\Testing::set("syncFn", function () { return true; });'
            : '';
    }

    public static function modes(): array
    {
        return ['performance' => [[]], 'durable' => [['durability' => 'durable']]];
    }

    // ------------------------------------------------------------------ what a database must be

    /** What the lock file says (the test's own reading, §4.2.1); a database without one has nothing pending */
    private function area(string $db = self::DB): array
    {
        clearstatcache();
        $lock = $this->dbPath($db, 'lock');
        return is_file($lock) ? Formats::transactionArea($lock) : ['record' => '', 'flags' => [], 'epoch' => null, 'header' => null, 'lines' => []];
    }

    /** A transaction is pending: the record has "m", and the header is open with the record's epoch */
    private function pending(string $db = self::DB): bool
    {
        $area = $this->area($db);
        return in_array('m', $area['flags'], true) && $area['header'] !== null && $area['header']['epoch'] === $area['epoch'];
    }

    /**
     * The database holds exactly $state (records, the next key, the counters), nothing is pending, it is clean, and it
     * takes a write
     * @param array $op 'verify' => the settings to look with, 'spatial', 'leftover', 'sample' => look up every nth record
     */
    private function assertState(string $label, array $op, array $state, string $db = self::DB): void
    {
        [$records, $next, $deleted] = $state;
        \noneDB::clearStaticCache();
        $engine = $this->db($op['verify'] ?? $op['config']);
        $found = $engine->find($db, 0);
        ksort($records);
        $this->assertSame(array_values($records), $this->plain($found), "$label: the records");
        $keys = array_column($found, 'key');
        sort($keys);
        $this->assertSame(array_keys($records), $keys, "$label: under their keys");
        $area = $this->area($db);
        $this->assertNotContains('m', $area['flags'], "$label: nothing pending");
        $this->assertNull($area['header'], "$label: no open transaction");
        $info = $engine->getShardInfo($db);
        if ($info['sharded'] ?? false) {
            $this->assertSame(count($records), $info['totalRecords'], "$label: the shard list counts the records");
            $this->assertSame($deleted, $info['deletedCount'], "$label: and the deletes");
        }
        $report = $engine->checkIntegrity($db);
        $this->assertNull($report['transaction'], $label);
        $this->assertFalse($report['pendingRecovery'], $label);
        if (!empty($op['leftover'])) {
            // The file the test left in the directory (and its line, which the shard list doesn't count) is all there
            // is to report while it is still there: the write below moves it aside
            $this->assertSame([], array_merge($report['badLines'], $report['tornTail']), $label);
            $this->assertSame([], array_diff(array_column($report['indexMismatches'], 'index'), ['meta']), "$label: " . json_encode($report['indexMismatches']));
        } elseif (!empty($op['switch'])) {
            // The switch to shards follows the commit. Killed inside its PREPARE it leaves the directory of the new
            // generation, which nothing refers to (§5.2: reported, and removed by the next PREPARE: the write below)
            $this->assertSame([], array_merge($report['badLines'], $report['tornTail']), $label);
            $this->assertSame([], array_diff(array_column($report['indexMismatches'], 'index'), ['generation']), "$label: " . json_encode($report['indexMismatches']));
        } else {
            $this->assertTrue($report['ok'], "$label: " . json_encode($report));
        }
        // Every record is found by its unique value and its group (an index that outlived lines it describes would
        // hide one, or show one that is gone)
        $step = $op['sample'] ?? 1;
        foreach ($records as $key => $record) {
            if ($key % $step === 0) {
                $this->assertSame([$key], array_column($engine->find($db, ['u' => $record['u']]), 'key'), "$label: u {$record['u']}");
            }
        }
        $groups = [];
        foreach ($records as $key => $record) {
            $groups[$record['g']][] = $key;
        }
        foreach ($groups as $g => $members) {
            $byGroup = array_column($engine->find($db, ['g' => $g]), 'key');
            sort($byGroup);
            $this->assertSame($members, $byGroup, "$label: g $g");
        }
        if (!empty($op['spatial'])) {
            $inside = [];
            foreach ($records as $key => $record) {
                if ($record['loc']['coordinates'][0] <= 3 && $record['loc']['coordinates'][1] <= 3) {
                    $inside[] = $key;
                }
            }
            $box = array_column($engine->withinBBox($db, 'loc', -1, -1, 3, 3), 'key');
            sort($box);
            $this->assertSame($inside, $box, "$label: the records in the box");
        }
        $probe = $engine->insert($db, ['probe' => $label, 'g' => 99, 'u' => 'probe-' . bin2hex(random_bytes(4)), 'loc' => ['type' => 'Point', 'coordinates' => [40, 40]]]);
        $this->assertSame(1, $probe['n'] ?? null, "$label: a write works: " . json_encode($probe));
        $this->assertGreaterThanOrEqual($next, $probe['keys'][0], "$label: no key handed out before is used again");
        $this->assertNotContains($probe['keys'][0], $keys, $label);
        if (!($info['sharded'] ?? false)) {
            $this->assertSame($next, $probe['keys'][0], "$label: the next key of a database without shards");
        }
        $this->assertSame(count($records) + 1, $engine->count($db), $label);
        $after = $engine->checkIntegrity($db);
        $this->assertTrue($after['ok'], "$label: after the write: " . json_encode($after));
    }

    /** The temp files of atomic replacements ("*.tmp" and 8 hex digits, STORAGE_FORMAT.md §2) in a database's directory */
    private function temps(string $db = self::DB): array
    {
        clearstatcache();
        return array_values(array_filter($this->dbFiles($db), function (string $file) {
            return preg_match('/\.tmp[0-9a-f]{8}$/', $file) === 1;
        }));
    }

    private function actions(string $db = self::DB): array
    {
        return array_column($this->db()->getRecoveryLog($db), 'action');
    }

    /**
     * What the state record must say of what a kill left (STORAGE_FORMAT.md §4.2), before any other process looks:
     * - "gen grows by one in every exclusive session that writes a file of the database": when a data file, a file of
     *   the write buffer or the shard list is not what it was before, the record has another generation or another
     *   epoch than before (a process that holds the database reads the files again);
     * - "j: these segments' shard counters may be stale": a shard whose count in the shard list is not the number of
     *   records its data file holds is named by "j", or all are by "J", or the journal of the pending transaction
     *   has the line of its file (§6.3: the line stands for "j")
     */
    private function assertTheStateRecordCoversWhatTheKillLeft(string $at, string $db = self::DB): void
    {
        clearstatcache();
        $home = rtrim($this->dbPath($db, 'home'), '/');
        if (!is_file("$home/LOCK")) {
            return;
        }
        $was = $this->kept('before', $home);
        $files = function (string $root): array {
            $found = [];
            if (is_dir("$root/generations")) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/generations", \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->isFile() && preg_match('#/(segments/[^/]+\.jsonl|buffer/[^/]+\.jsonl|shards\.json)$#', $file->getPathname()) === 1) {
                        $found[substr($file->getPathname(), strlen($root))] = sha1_file($file->getPathname());
                    }
                }
            }
            ksort($found);
            return $found;
        };
        $area = $this->area($db);
        $before = is_file("$was/LOCK") ? Formats::transactionArea("$was/LOCK") : ['record' => '0:', 'epoch' => null];
        if ($files($home) !== $files($was)) {
            $this->assertTrue(
                $area['epoch'] !== $before['epoch'] || (int)$area['record'] > (int)$before['record'],
                "$at: a file of $db is not what it was, and the state record is the one before (" . $before['record'] . '): ' . $area['record']
            );
        }
        if (!is_file("$home/CURRENT") || !is_file($this->dbPath($db, 'gen') . 'shards.json')) {
            return;
        }
        $gen = $this->dbPath($db, 'gen');
        $list = json_decode((string)file_get_contents($gen . 'shards.json'), true);
        $named = [];
        foreach ($area['flags'] as $flag) {
            if (strncmp($flag, 'j=', 2) === 0) {
                $named = array_merge($named, explode(',', substr($flag, 2)));
            }
        }
        if ($this->pending($db)) {
            foreach ($area['lines'] as $line) {
                if ($line[0] === 'f') {
                    $named[] = $line[1];
                }
            }
        }
        foreach ($list['shards'] as $shard) {
            $file = $gen . 'segments/s' . $shard['id'] . '.jsonl';
            $live = is_file($file) ? count(Formats::segmentOfData($file, null, $shard['id'] * $list['shardSize'], ($shard['id'] + 1) * $list['shardSize'])['live']) : 0;
            if ($live !== $shard['count']) {
                $this->assertTrue(
                    in_array('J', $area['flags'], true) || in_array('s' . $shard['id'], $named, true),
                    "$at: shard {$shard['id']} of $db holds $live records, the shard list counts {$shard['count']}, and nothing names the shard: " . $area['record'] . ' ' . json_encode($area['lines'])
                );
            }
        }
    }

    private static function names(array $points): array
    {
        return array_column($points, 0);
    }

    // ------------------------------------------------------------------ bulkWrite(): SIGKILL at every point

    /**
     * Record the operation, check the recording against the protocol, then kill it at every recorded point
     * @param callable|null $choose function (array $names): int[], the points to kill at (default: every one)
     * @return array the recording
     */
    private function killAtEveryPoint(string $name, array $op, array $mode, ?callable $choose = null): array
    {
        $config = $op['config'] + $mode;
        $before = $this->prepare($op);
        $after = self::applyAll($before, $op['bulk']);
        $body = self::bulkCode($op['bulk']);
        $points = $this->recording($config, $body, self::platform($mode));
        $this->assertState("$name: the recording run", $op, $after);

        $names = self::names($points);
        foreach (array_merge(['txn:begin', 'txn:begun', 'txn:commit', 'txn:committed', 'append:after', 'scope:commit'], $op['points']) as $required) {
            $this->assertContains($required, $names, "$name: the recording has $required: " . implode(' ', $names));
        }
        foreach (['txn:begin', 'txn:begun', 'txn:commit', 'txn:committed'] as $once) {
            $this->assertCount(1, array_keys($names, $once, true), "$name: $once once");
        }
        $begin = array_search('txn:begin', $names, true);
        $commit = array_search('txn:committed', $names, true);
        $this->assertSame($begin + 1, array_search('txn:begun', $names, true), "$name: the Begin write is one step");
        $this->assertSame($commit - 1, array_search('txn:commit', $names, true), "$name: the End write is one step");
        $appends = array_keys($names, 'append:after', true);
        $journaled = array_values(array_filter($appends, function ($i) use ($begin) {
            return $i > $begin;
        }));
        $this->assertNotEmpty($journaled, $name);
        $this->assertGreaterThan(max($appends), $commit, "$name: every append lies before the commit");
        // Between the Begin write and the first append of the write: nothing in one file; with shards the lines of
        // the other shards an insert reserves keys in, the shard list with those keys, and the file of a new shard
        // (STORAGE_FORMAT.md §4.2.1: a shard's line is in the journal before its counters are written)
        $between = array_values(array_unique(array_slice($names, $begin + 2, $journaled[0] - $begin - 2)));
        $this->assertSame([], array_values(array_diff($between, isset($op['config']['shardSize']) ? ['txn:line', 'txn:lined', 'atomic:renaming', 'shard:created'] : [])), "$name: between the Begin write and the first append: " . implode(' ', $between));
        // (a flush of the write buffer comes first and is work of its own: it writes the list before the journal begins)
        $flush = array_search('independent:run', $names, true);
        $flushed = []; // the shards the flush appended to
        foreach (isset($op['config']['shardSize']) ? $appends : [] as $i) {
            if ($i < $begin) {
                $flushed[] = basename((string)$points[$i][1], '.jsonl');
            }
        }
        foreach ($points as $i => $point) {
            if ($point[0] === 'atomic:renaming' && basename((string)$point[1]) === 'shards.json' && $i < $commit && !($flush !== false && $flush < $i && $i < $begin)) {
                $this->assertGreaterThan($begin + 1, $i, "$name: the shard list is written inside the journal");
            }
        }

        foreach ($choose === null ? array_keys($points) : $choose($names) as $i) {
            $point = $points[$i];
            $at = "$name: killed at #" . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]));
            $this->restore('before');
            $this->assertSame('', $this->child($config, self::platform($mode) . self::killer($i + 1), $body), $at);
            // The Begin write is the step between "txn:begin" and "txn:begun", the End write the one before "txn:committed"
            $pending = $i > $begin && $i < $commit;
            $this->assertSame($pending, $this->pending(), "$at: " . ($pending ? 'pending' : 'nothing pending') . ': ' . json_encode($this->area()));
            $this->assertTheStateRecordCoversWhatTheKillLeft($at);
            if ($pending) {
                // STORAGE_FORMAT.md §7.3: the lines of its journal stand for the flag "j" of the shards it writes to.
                // What the record names are the shards a flush of the write buffer appended to before the journal began.
                $flagged = [];
                foreach ($this->area()['flags'] as $flag) {
                    $flagged = array_merge($flagged, $flag === 'J' ? ['J'] : (strncmp($flag, 'j=', 2) === 0 ? explode(',', substr($flag, 2)) : []));
                }
                $this->assertSame([], array_values(array_diff($flagged, $flushed)), "$at: a journaled write sets no journal flag");
            }
            $this->assertState($at, $op, $i < $commit ? $before : $after);
            if ($pending) {
                // STORAGE_FORMAT.md §2: the undo of a pending transaction removes every temp file of its database
                $this->assertSame([], $this->temps(), "$at: no temp file of a replacement is left");
            }
            $this->assertSame($pending, in_array('transaction-rolled-back', $this->actions(), true), "$at: the recovery log");
            $this->assertNotContains('transaction-completed', $this->actions(), $at);
        }
        return $points;
    }

    /**
     * @test A bulkWrite() killed at every point it passes: before its commit the database is as before, from the
     * commit on as after; never anything in between
     * @dataProvider modes
     */
    public function aBulkWriteKilledAtAnyPointIsAllOrNothing(array $mode): void
    {
        foreach ($this->operations() as $name => $op) {
            if (!empty($op['leftover'])) {
                continue; // aNewLockEpochInsideABulkWriteGoesIntoItsJournal()
            }
            $points = $this->killAtEveryPoint($name, $op, $mode);
            $details = array_map(function ($point) {
                return $point[0] . ' ' . $point[1];
            }, $points);
            if ($name === 'a unique rule whose global index is made inside') {
                $this->assertNotEmpty(preg_grep('#^txn:line [0-9a-f]{8} d indexes/u\.gfx [0-9a-f]{8}$#', $details), "$name: the index made inside has its line: " . implode(' | ', $details));
            }
            if ($name === 'the write buffer is flushed first') {
                $names = self::names($points);
                $this->assertLessThan(array_search('txn:begin', $names, true), array_search('independent:run', $names, true), "$name: the flush is no part of the journaled write");
            }
        }
    }

    /**
     * @test The file of a shard ends in an unterminated line when a bulkWrite() inserts into the shard. The line of
     * the file in the journal says the size the write's first append starts from, which is the size without those
     * bytes (the append puts them into quarantine and cuts them first): a write killed after that append is undone
     * to exactly that size, and the file is the one its line describes.
     * @dataProvider modes
     */
    public function aShardThatEndsInAnUnterminatedLineIsJournaledAtTheSizeItsAppendStartsFrom(array $mode): void
    {
        $this->withoutCacheCheck('leaves an unterminated line at the end of a shard');
        $op = [
            'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
            'before' => [['insert', self::seed(6)], ['torn', 1]],
            'bulk' => [
                ['update', ['n' => 0], ['b' => 1]],                                                            // shard 0: the journal is open
                ['insert', [self::record(300, 'a'), self::record(301, 'b'), self::record(302, 'c')]],          // keys 6, 7 (shard 1), 8 (shard 2, new)
                ['delete', ['n' => 4]],                                                                        // shard 1
            ],
        ];
        $config = $op['config'] + $mode;
        $before = $this->prepare($op);
        $data = $this->dbPath(self::DB, 'data', 1);
        $torn = '{"n":555,"g":0,"u":"torn"';
        $size = filesize($data) - strlen($torn);
        $this->assertSame($torn, substr((string)file_get_contents($data), $size), 'the file ends in the unterminated line');
        $body = self::bulkCode($op['bulk']);
        $points = $this->recording($config, $body, self::platform($mode));
        $this->assertState('the recording run', $op, self::applyAll($before, $op['bulk']));

        $names = self::names($points);
        $commit = array_search('txn:commit', $names, true);
        $first = null; // the first append to the shard
        foreach ($points as $i => $point) {
            if ($first === null && $point[0] === 'append:after' && basename((string)$point[1]) === 's1.jsonl') {
                $first = $i;
            }
        }
        $this->assertNotNull($first, implode(' ', $names));
        $this->assertLessThan($commit, $first);
        foreach (range($first, $commit) as $i) {
            $at = 'killed at #' . ($i + 1) . ' ' . $points[$i][0];
            $this->restore('before');
            $this->assertSame('', $this->child($config, self::platform($mode) . self::killer($i + 1), $body), $at);
            $area = $this->area();
            $this->assertTrue($this->pending(), "$at: " . json_encode($area));
            $lines = array_column(array_filter($area['lines'], function ($line) {
                return $line[0] === 'f';
            }), 2, 1);
            $this->assertSame($size, $lines['s1'] ?? null, "$at: the line of the shard says the size without the unterminated line: " . json_encode($area['lines']));
            $this->assertState($at, $op, $before);
            clearstatcache();
            $this->assertSame($size, filesize($data), "$at: the file is cut back to that size");
            $kept = array_map('file_get_contents', glob($this->dbPath(self::DB, 'quarantine') . 'q.*') ?: []);
            $this->assertContains($torn, $kept, "$at: the unterminated line is in quarantine");
        }
    }

    /**
     * @test A new lock epoch inside a bulkWrite() (the file of a shard no list names is moved aside when the write
     * needs a shard of that number, STORAGE_FORMAT.md §6.3) is written with the journal's header: the header of a
     * pending transaction has the record's epoch (§4.2.1), or the database would read as under maintenance for good
     * @dataProvider modes
     */
    public function aNewLockEpochInsideABulkWriteGoesIntoItsJournal(array $mode): void
    {
        $this->withoutCacheCheck('leaves the data file of a shard that no list names in the directory');
        $name = 'the file of a shard nothing lists is moved aside inside';
        $op = $this->operations()[$name];
        $before = $this->prepare($op);
        $epoch = $this->lockState(self::DB)['epoch'];
        $points = $this->killAtEveryPoint($name, $op, $mode);
        // killed right before the commit write: pending, under another epoch than the one the write began with
        $this->restore('before');
        $commit = array_search('txn:commit', self::names($points), true);
        $this->assertSame('', $this->child($op['config'] + $mode, self::platform($mode) . self::killer($commit + 1), self::bulkCode($op['bulk'])));
        $area = $this->area();
        $this->assertTrue($this->pending(), json_encode($area));
        $this->assertNotSame($epoch, $area['epoch'], 'the write changed the lock epoch');
        $this->assertNotEmpty(glob($this->dbPath(self::DB, 'data', 2) . '.orphan.*'), 'the file was moved aside');
        $this->assertState("$name: pending under the new epoch", $op, $before);
    }

    /**
     * A sharded database whose shard 0 has lost its last line while its checkpoint stayed (what a power loss can
     * leave in performance mode: the append gone, the derived file kept): the checkpoint covers more than the data
     * file has, and whoever reads the shard's key index next makes it again from the data, under a new lock epoch
     * (STORAGE_FORMAT.md §6.4). The write of the operation touches shard 2 only.
     */
    private static function writeBesideAShardWhoseCheckpointDoesNotFit(): array
    {
        return [
            'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
            'before' => [['insert', self::seed(10)]],                                                          // shards 0 (keys 0-3), 1 (4-7), 2 (8, 9)
            'bulk' => [
                ['insert', [self::record(300, 'a')]],                                                          // key 10: shard 2
                ['update', ['key' => 9], ['b' => 1]],                                                          // shard 2
            ],
            'points' => [],
        ];
    }

    /** Cut the last line of shard 0 away (its record: key 3), the checkpoint stays as it is; the model without it */
    private function loseTheLastLineOfShardZero(array $state): array
    {
        $data = $this->dbPath(self::DB, 'data', 0);
        $bytes = (string)file_get_contents($data);
        $cut = strrpos(rtrim($bytes, "\n"), "\n") + 1;
        $this->assertSame(3, json_decode(substr($bytes, $cut), true)['key'] ?? null, 'the last line of shard 0 is the record of key 3');
        $handle = fopen($data, 'r+b');
        ftruncate($handle, $cut);
        fclose($handle);
        clearstatcache();
        $covered = Formats::readKeyIndexFile($this->dbPath(self::DB, 'kix', 0))['header']['s'];
        $this->assertGreaterThan($cut, $covered, 'the state of the test: the checkpoint of shard 0 covers more bytes than its file has');
        unset($state[0][3]);
        return $state;
    }

    /**
     * @test STORAGE_FORMAT.md §4.2.1 ("while a transaction is pending its header names the record's epoch, whoever
     * writes the record"), §7.4 ("every step can be repeated"), DURABILITY.md §2 ("the next session of any process
     * does it"): the undo of a journaled write may need a new lock epoch itself. Here a shard the write never
     * touched has a checkpoint that does not fit its data, and an undo that counts that shard again indexes it again
     * under a new epoch. A process killed at any point of the recovery of such a write, and one killed at any point
     * of the undo of a transaction it takes back, leaves a database that is pending until its End write and that the
     * next session puts back; never one that reads as under maintenance.
     */
    public function anUndoThatNeedsANewLockEpochKilledAtAnyPointLeavesTheDatabasePending(): void
    {
        $this->withoutCacheCheck('cuts a line off a data file and keeps its checkpoint');
        $op = self::writeBesideAShardWhoseCheckpointDoesNotFit();

        // the recovery of a bulkWrite() that was killed before its commit
        $before = $this->leavePending($op);
        $quarantine = $this->expectedQuarantine();
        $before = $this->loseTheLastLineOfShardZero($before);
        $this->snapshot('pending');
        $recover = '$db->find(' . var_export(self::DB, true) . ', 0);';
        $points = $this->recording($op['config'], $recover);
        $this->assertState('recovered', $op, $before);
        $names = self::names($points);
        $ended = array_search('txn-recovery:ended', $names, true);
        $this->assertNotFalse($ended, implode(' ', $names));
        foreach ($points as $i => $point) {
            if ($i > $ended) {
                break; // the recovery is over: what follows is the session itself
            }
            $at = 'the recovery killed at #' . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]));
            $this->restore('pending');
            $this->assertSame('', $this->child($op['config'], self::killer($i + 1), $recover), $at);
            $this->assertSame($i < $ended, $this->pending(), "$at: pending until the End write: " . json_encode($this->area()));
            $this->assertState($at, $op, $before);
            $this->assertSame($quarantine, array_intersect_key($this->quarantine(), $quarantine), "$at: what the write had appended is kept once");
        }

        // the undo, in the process, of a transaction that is taken back
        $this->restore('before');
        $this->loseTheLastLineOfShardZero($before);
        $this->snapshot('cut');
        $db = var_export(self::DB, true);
        $body = 'try { $db->transaction([' . $db . '], function ($t) { $t->update(' . $db . ', [["key" => 9], ["set" => ["b" => 1]]]); throw new \RuntimeException("taken back"); }); }'
            . ' catch (\RuntimeException $e) { echo $e->getMessage(), ";"; }';
        $points = $this->recording($op['config'], $body, '', 'taken back;COMPLETED');
        $this->assertFalse($this->pending(), 'the process closed its journal');
        $this->assertState('taken back', $op, $before);
        $names = self::names($points);
        $begun = array_search('txn:begun', $names, true);
        $close = array_search('txn:close', $names, true);
        $this->assertNotFalse($begun, implode(' ', $names));
        $this->assertNotFalse($close, implode(' ', $names));
        foreach ($points as $i => $point) {
            $at = 'taken back, killed at #' . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]));
            $this->restore('cut');
            $this->assertSame('', $this->child($op['config'], self::killer($i + 1), $body), $at);
            // The Begin write lies between "txn:begin" and "txn:begun", the End write of the undo follows "txn:close"
            $pending = $i >= $begun && $i <= $close;
            $this->assertSame($pending, $this->pending(), "$at: " . ($pending ? 'pending' : 'nothing pending') . ': ' . json_encode($this->area()));
            $this->assertState($at, $op, $before);
        }
    }

    /**
     * @test STORAGE_FORMAT.md §2, §7.4 step 4: a journaled write that is killed inside an atomic replacement (the shard
     * list, which its inserts and deletes replace; a derived file) leaves the temp file of that replacement. The
     * session that undoes the write removes it, as the recovery of "j" does after a write outside a transaction:
     * a journaled write sets no "j", and without this one more file stayed in the directory for every kill.
     */
    public function theUndoOfAKilledJournaledWriteRemovesTheTempFilesItLeft(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $before = $this->prepare($op);
        $body = self::bulkCode($op['bulk']);
        $points = $this->recording($op['config'], $body);
        $names = self::names($points);
        $begun = array_search('txn:begun', $names, true);
        $commit = array_search('txn:commit', $names, true);
        $lists = 0;
        foreach ($points as $i => $point) {
            if ($point[0] !== 'atomic:renaming' || $i < $begun || $i > $commit) {
                continue;
            }
            $file = basename((string)$point[1]);
            $at = 'killed at #' . ($i + 1) . ' when the new ' . $file . ' is written and not yet renamed';
            $this->restore('before');
            $this->assertSame('', $this->child($op['config'], self::killer($i + 1), $body), $at);
            $this->assertTrue($this->pending(), $at);
            $temps = $this->temps();
            $this->assertCount(1, $temps, "$at: the state of the test: the temp file of the replacement is there");
            $this->assertStringStartsWith($file . '.tmp', basename($temps[0]), $at);
            // the next session, of any kind
            $this->assertSame('COMPLETED', $this->child($op['config'], '', '$db->count(' . var_export(self::DB, true) . ');'), $at);
            $this->assertFalse($this->pending(), $at);
            $this->assertSame([], $this->temps(), "$at: the session that undid the write removed it");
            $this->assertState($at, $op, $before);
            $lists += (int)($file === 'shards.json');
        }
        $this->assertGreaterThan(0, $lists, 'the write replaces the shard list inside its journal: ' . implode(' ', $names));
    }

    /**
     * @test STORAGE_FORMAT.md §2, §7.3: outside a transaction the same kill leaves the journal flag of the shard, and
     * the recovery of the next session removes the temp file (the rule the undo of a transaction follows)
     */
    public function theRecoveryOfAJournalFlagRemovesTheTempFilesOfAKilledWrite(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $this->prepare($op);
        $body = '$db->insert(' . var_export(self::DB, true) . ', ' . var_export([self::record(300, 'a'), self::record(301, 'b')], true) . ');';
        $list = null;
        foreach ($this->recording($op['config'], $body) as $i => $point) {
            if ($list === null && $point[0] === 'atomic:renaming' && basename((string)$point[1]) === 'shards.json') {
                $list = $i;
            }
        }
        $this->assertNotNull($list, 'the insert replaces the shard list');
        $this->restore('before');
        $this->assertSame('', $this->child($op['config'], self::killer($list + 1), $body));
        $temps = $this->temps();
        $this->assertCount(1, $temps, 'the state of the test: the temp file of the replacement is there');
        $this->assertStringStartsWith('shards.json.tmp', basename($temps[0]));
        $this->assertNotEmpty(preg_grep('/^(J|j=.+)$/', $this->area()['flags']), 'and the journal flag: ' . $this->area()['record']);
        $this->assertSame('COMPLETED', $this->child($op['config'], '', '$db->count(' . var_export(self::DB, true) . ');'));
        $this->assertSame([], $this->temps(), 'the recovery of the flag removed it');
        $this->assertSame([], preg_grep('/^(J|j=.+)$/', $this->area()['flags']));
    }

    public static function whoNeedsANewLockEpoch(): array
    {
        return [
            'the write itself, before its commit' => ['txn:commit', false],
            'its undo in the process, before the End write' => ['txn:close', true],
            'the recovery of a later session, inside its undo' => ['txn-recovery:checked', false],
        ];
    }

    /**
     * @test STORAGE_FORMAT.md §4.2.1: "A rewrite of the state record that changes the epoch writes the header with
     * it: while a transaction is pending its header names the record's epoch, whoever writes the record". A new
     * lock epoch is asked for at a point where a transaction is pending, by the write, by its undo in the process
     * and by the recovery of a later session, and the process dies right after it: the database is pending under
     * the new epoch, and the next session puts it back.
     * @dataProvider whoNeedsANewLockEpoch
     */
    public function aNewLockEpochWhileATransactionIsPendingGoesOutWithItsHeader(string $point, bool $takenBack): void
    {
        $op = $this->operations()['shards, one of them new'];
        $recovery = strncmp($point, 'txn-recovery:', 13) === 0;
        $before = $recovery ? $this->leavePending($op) : $this->prepare($op);
        $state = $recovery ? 'pending' : 'before';
        $epoch = $this->area()['epoch'];
        $db = var_export(self::DB, true);
        $hooks = 'noneDB\Tests\Support\Testing::setFaultHook(function ($p) use (&$db) {
            if ($p === ' . var_export($point, true) . ') {
                noneDB\Tests\Support\Testing::call($db, "bumpEpoch", ' . $db . ');
                posix_kill(getmypid(), 9);
            }
        });';
        $body = $recovery ? '$db->find(' . $db . ', 0);' : self::bulkCode($op['bulk'], $takenBack ? [['update', ['n' => 0], ['inc' => ['u' => 1]]]] : []); // "u" is a string: refused, and all is undone
        $this->restore($state);
        $this->assertSame('', $this->child($op['config'], $hooks, $body), 'the process was killed');
        $area = $this->area();
        $this->assertNotSame($epoch, $area['epoch'], 'the state record has the new epoch: ' . $area['record']);
        $this->assertContains('m', $area['flags'], $area['record']);
        $this->assertSame($area['epoch'], $area['header']['epoch'] ?? null, 'and the header was written with it: ' . json_encode($area));
        $this->assertState("a new lock epoch at $point", $op, $before);
        $this->assertContains('transaction-rolled-back', $this->actions());

        if (!$recovery) {
            return;
        }
        // The recovery again, and its End write fails after the new epoch: the session that failed holds the epoch
        // the header in the file names (tests/Support/CacheCoherence.php: the state record a session holds over a
        // pending transaction), and the next session of the same process puts the database back
        $this->restore($state);
        \noneDB::clearStaticCache();
        $engine = $this->db($op['config']);
        CacheCoherence::take();
        CacheCoherence::enable();
        Testing::setFaultHook(function ($p) use ($engine, $point) {
            if ($p === $point) {
                Testing::call($engine, 'bumpEpoch', self::DB);
            }
        });
        Testing::set('writeFn', self::failLockWrite('end'));
        $thrown = null;
        try {
            $engine->find(self::DB, 0);
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            Testing::set('writeFn', null);
            Testing::setFaultHook(null);
        }
        $this->assertNotNull($thrown, 'the session whose End write failed fails');
        $this->assertTrue($this->pending(), json_encode($this->area()));
        $this->assertNotSame($epoch, $this->area()['epoch']);
        $this->assertSame([], CacheCoherence::take(), 'what the session held when it ended');
        $this->assertRecords('the next session of the process', $before, $engine);
        $this->assertFalse($this->pending());
        $this->assertSame([], CacheCoherence::take(), 'the sessions after it');
        CacheCoherence::disable();
        unset($engine);
        $this->assertState("a new lock epoch at $point, then an End write that fails", $op, $before);
    }

    /**
     * @test A bulkWrite() of 1200 entries that rewrite 1200 records of one file: one journal line, and all 1200 or
     * none (docs/OPERATIONS.md §9). A kill costs the write up to its point, and the write passes about 2400 points:
     * it is killed at every point that is not one of the 1200 repeats of an entry, and at 12 of each kind of those
     * (the first two, the last two, eight in between). NONEDB_TXN_KILL_ALL=1 kills at every one (about half an hour).
     * In a process of its own: it runs for a while and keeps its model of 1200 records.
     * @dataProvider modes
     * @runInSeparateProcess
     */
    public function aBulkWriteOfTwelveHundredEntriesIsAllOrNothing(array $mode): void
    {
        $bulk = [];
        for ($key = 0; $key < 1200; $key++) {
            $bulk[] = ['update', ['key' => $key], ['b' => $key]];
        }
        $op = ['config' => ['shardingEnabled' => false, 'autoCompactThreshold' => 1000000], 'before' => [['insert', self::seed(1200)]], 'bulk' => $bulk, 'points' => [], 'sample' => 149];
        $chosen = [];
        $points = $this->killAtEveryPoint('1200 entries', $op, $mode, function (array $names) use (&$chosen) {
            if (getenv('NONEDB_TXN_KILL_ALL')) {
                return $chosen = array_keys($names);
            }
            foreach (array_count_values($names) as $name => $times) {
                $at = array_keys($names, $name, true);
                if ($times <= 12) {
                    $chosen = array_merge($chosen, $at);
                    continue;
                }
                $chosen = array_merge($chosen, [$at[0], $at[1], $at[$times - 2], $at[$times - 1]]);
                for ($part = 1; $part <= 8; $part++) {
                    $chosen[] = $at[intdiv($times * $part, 9)];
                }
            }
            sort($chosen);
            return $chosen = array_values(array_unique($chosen));
        });
        $names = self::names($points);
        $this->assertCount(1200, array_keys($names, 'append:after', true), 'an append for every entry');
        $this->assertNotContains('txn:line', $names, 'one file: one line, the one of the Begin write');
        $killed = array_intersect_key($names, array_flip($chosen));
        foreach (array_unique($names) as $point) {
            $this->assertContains($point, $killed, "killed at a point of every kind: $point");
        }
        $this->assertGreaterThanOrEqual(12, count(array_keys($killed, 'append:after', true)));
    }

    // ------------------------------------------------------------------ what the journal holds


    /**
     * The journal lines a recorded write must have written, from the documented rule alone: an "f" line before its
     * first append to a segment (the size, the checksum and the counter the file had before the write), a "d" line
     * before it writes a derived file whose segment it has appended to (a global index: any segment)
     * @param array $points the recording, from "txn:begin" up to the commit
     * @param array $files data file => the bytes it holds when the journaled write begins, where they are not those of
     *                     the state before: '' for a file no shard owned (moved aside before a shard of its number is
     *                     created, §6.3), the lines of the records the write buffer held (flushed first, on their own)
     */
    private function expectedLines(array $points, array $files = []): array
    {
        $gen = $this->dbPath(self::DB, 'gen');
        $meta = is_file($this->kept('before', $gen . 'shards.json')) ? json_decode((string)file_get_contents($this->kept('before', $gen . 'shards.json')), true) : null;
        $deletedOf = array_column($meta['shards'] ?? [], 'deleted', 'id');
        $lines = [];
        $appended = [];
        $derived = [];
        foreach ($points as [$point, $path]) {
            if ($point === 'append:after' && !isset($appended[$path])) {
                $segment = basename($path, '.jsonl');
                $was = $this->kept('before', $path);
                $bytes = $files[$path] ?? (is_file($was) ? (string)file_get_contents($was) : '');
                $lines[] = ['f', $segment, strlen($bytes), hash('crc32b', (string)substr($bytes, -256)), $segment === 'main' ? 0 : (int)($deletedOf[(int)substr($segment, 1)] ?? 0)];
                $appended[$path] = true;
            } elseif ($point === 'atomic:renaming' && strncmp($path, $gen, strlen($gen)) === 0 && !isset($derived[$path])
                && preg_match('#^(?:segments/(main|s\d+)\.kix|(?:indexes|spatial)/(?:(main|s\d+)\.)?[a-z0-9_-]+\.(?:fx|gfx|rx|grx))$#', substr($path, strlen($gen)), $m) === 1) {
                $segment = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
                if ($segment === '' ? $appended !== [] : isset($appended[$gen . 'segments/' . $segment . '.jsonl'])) {
                    $lines[] = ['d', substr($path, strlen($gen))];
                    $derived[$path] = true;
                }
            }
        }
        return $lines;
    }

    /**
     * @test Killed right before its commit write, a bulkWrite() has left in the lock file what STORAGE_FORMAT.md
     * §4.2.1 says: the record with "m", a header with the record's epoch and the active generation, and a line for
     * every file before the write touched it
     */
    public function theJournalHoldsEveryFileBeforeItIsWrittenTo(): void
    {
        $withDerived = 0;
        foreach ($this->operations() as $name => $op) {
            if (!empty($op['leftover'])) {
                $this->withoutCacheCheck('one of its operations leaves the data file of a shard that no list names in the directory');
            }
            $this->prepare($op);
            if (!empty($op['before'])) {
                // The lock file is never cut (§4.2.1): the lines of an earlier, longer transaction lie in it, where
                // the lines of this one are written over them
                $earlier = '0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f';
                $old = '';
                foreach (['main', 's0', 's1', 's2', 's3'] as $segment) {
                    $old .= Formats::transactionFileLine($earlier, $segment, 123456, 'abcdef01', 7) . Formats::transactionDerivedLine($earlier, "segments/$segment.kix");
                }
                $lock = $this->dbPath(self::DB, 'lock');
                file_put_contents($lock, str_pad(rtrim(substr((string)file_get_contents($lock), 0, 128)), 128) . str_repeat(' ', 128) . $old . "\n");
                $this->snapshot('before');
            }
            $body = self::bulkCode($op['bulk']);
            $points = $this->recording($op['config'], $body);
            $names = self::names($points);
            $begin = array_search('txn:begin', $names, true);
            $commit = array_search('txn:commit', $names, true);
            $this->restore('before');
            $this->assertSame('', $this->child($op['config'], self::killer($commit + 1), $body), $name);

            $area = $this->area();
            $this->assertTrue($this->pending(), $name);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $area['header']['id'], $name);
            $this->assertSame(json_decode((string)file_get_contents($this->dbPath(self::DB, 'current')), true)['generation'], $area['header']['generation'], "$name: the active generation");
            $files = empty($op['leftover']) ? [] : [$this->dbPath(self::DB, 'data', 2) => ''];
            // The data files after the flush of what the write buffer held: a line per record, its key last (§6.1)
            $next = 0;
            $waiting = [];
            foreach ($op['before'] as $call) {
                if ($call[0] === 'flushed') {
                    $waiting = [];
                } elseif ($call[0] === 'insert' || $call[0] === 'buffered') {
                    foreach ($call[1] as $record) {
                        if ($call[0] === 'buffered') {
                            $waiting[$next] = $record;
                        }
                        $next++;
                    }
                }
            }
            $sharded = is_file($this->kept('before', $this->dbPath(self::DB, 'gen') . 'shards.json'));
            foreach ($waiting as $key => $record) {
                $file = $sharded ? $this->dbPath(self::DB, 'data', intdiv($key, $op['config']['shardSize'])) : $this->dbPath(self::DB, 'data');
                $was = $this->kept('before', $file);
                $files[$file] = ($files[$file] ?? (is_file($was) ? (string)file_get_contents($was) : '')) . json_encode($record + ['key' => $key]) . "\n";
            }
            $expected = $this->expectedLines(array_slice($points, $begin, $commit - $begin), $files);
            $this->assertSame($expected, $area['lines'], "$name: the lines");
            $this->assertSame('f', $area['lines'][0][0], "$name: the first line is the file the write began with");
            $withDerived += count(array_keys(array_column($expected, 0), 'd', true));
            $held = explode("\n", (string)file_get_contents($this->dbPath(self::DB, 'lock'), false, null, 256));
            $this->assertSame('', $held[count($expected)], "$name: an empty line ends them");
            $this->assertLessThanOrEqual(384, 256 + strlen($held[0]) + 2, "$name: the Begin write stays within 384 bytes");
        }
        $this->assertGreaterThan(2, $withDerived, 'operations that write derived files inside are among them');
    }

    /**
     * @test The reports recover nothing (§7.4: checkIntegrity(), getMetrics() and explain() show a pending database as
     * it is), so they read what the killed write left. The next session of the same process undoes the write before
     * it reads, and nothing the process held of the lines that are cut answers afterwards: not a count, not a
     * lookup, not a record.
     */
    public function whatAReportReadOfAPendingWriteDoesNotOutliveItsUndo(): void
    {
        foreach (['one file', 'shards, one of them new', 'shards with a field index and a spatial index'] as $name) {
            $op = $this->operations()[$name];
            $before = $this->prepare($op);
            $body = self::bulkCode($op['bulk']);
            $names = self::names($this->recording($op['config'], $body));
            $this->restore('before');
            $this->assertSame('', $this->child($op['config'], self::killer(array_search('txn:commit', $names, true) + 1), $body), $name);
            $this->assertTrue($this->pending(), $name);
            $records = $before[0];
            ksort($records);

            foreach (['checkIntegrity', 'getMetrics', 'explain', 'all three'] as $reports) {
                $this->restore('before');
                $this->assertSame('', $this->child($op['config'], self::killer(array_search('txn:commit', $names, true) + 1), $body), $name);
                \noneDB::clearStaticCache();
                $db = $this->db($op['config']);
                if ($reports === 'checkIntegrity' || $reports === 'all three') {
                    $report = $db->checkIntegrity(self::DB);
                    $this->assertSame([false, true, 'pending'], [$report['ok'], $report['pendingRecovery'], $report['transaction']['state'] ?? null], "$name: $reports");
                }
                if ($reports === 'getMetrics' || $reports === 'all three') {
                    $this->assertTrue($db->getMetrics(self::DB)['database']['state']['recoveryPending'], "$name: $reports");
                }
                if ($reports === 'explain' || $reports === 'all three') {
                    $this->assertIsArray($db->query(self::DB)->where(['g' => 0])->explain(), "$name: $reports");
                }
                $this->assertTrue($this->pending(), "$name: $reports recovers nothing");

                $what = "$name, after $reports";
                $this->assertSame(count($records), $db->count(self::DB), "$what: count()");
                $this->assertFalse($this->pending(), "$what: the session undid the write first");
                foreach ([0, 1, 2, 9] as $g) {
                    $expected = array_keys(array_filter($records, function ($record) use ($g) {
                        return $record['g'] === $g;
                    }));
                    $this->assertSame($expected, array_column($db->find(self::DB, ['g' => $g]), 'key'), "$what: the records of g $g");
                    $this->assertSame(count($expected), $db->query(self::DB)->where(['g' => $g])->count(), "$what: the count of g $g");
                }
                $this->assertSame(array_values($records), $this->plain($db->find(self::DB, 0)), "$what: the records");
                $this->assertSame([], $db->find(self::DB, ['key' => $before[1]]), "$what: the key the write gave first");
                unset($db);
                $this->assertState($what, $op, $before);
            }
        }
    }

    // ------------------------------------------------------------------ the undo in the process, and a kill inside it

    /** Operations whose last entry the data refuses, after the entries before it wrote */
    private function refusedOperations(): array
    {
        $all = $this->operations();
        return [
            'one file' => $all['one file'] + ['more' => [['update', ['n' => 3], ['inc' => ['u' => 1]]]]],                 // "u" is a string
            'shards, one of them new' => $all['shards, one of them new'] + ['more' => [['update', ['n' => 6], ['inc' => ['u' => 1]]]]],
            'a unique rule whose global index is made inside' => $all['a unique rule whose global index is made inside'] + ['more' => [['insert', self::record(500, 'u3')]]], // "u3" is taken
        ];
    }

    /**
     * @test A bulkWrite() the data refuses at its last entry is undone by the process itself; killed at any point of
     * that, the next session finishes the undo. Nothing of it is ever committed.
     */
    public function aRefusedBulkWriteKilledAtAnyPointLeavesTheStateBefore(): void
    {
        foreach ($this->refusedOperations() as $name => $op) {
            $before = $this->prepare($op);
            $body = self::bulkCode($op['bulk'], $op['more']);
            $points = $this->recording($op['config'], $body, '', 'REFUSED:' . count($op['bulk']) . ';COMPLETED');
            $names = self::names($points);
            foreach (['txn:begin', 'txn:begun', 'rollback:truncate', 'txn:close'] as $required) {
                $this->assertContains($required, $names, "$name: the recording has $required: " . implode(' ', $names));
            }
            $this->assertSame([], array_values(array_intersect(['txn:commit', 'txn:committed', 'scope:commit', 'checkpoint:written'], $names)), "$name: nothing of a commit");
            $this->assertFalse($this->pending(), "$name: the process closed its journal");
            $this->assertState("$name: refused", $op, $before);
            $this->assertSame([], array_values(array_intersect(['txn-undo', 'transaction-rolled-back'], $this->actions())), "$name: an undo in the process is no recovery");
            $this->assertSame([], $this->quarantine(), "$name: and quarantines nothing");

            $begin = array_search('txn:begin', $names, true);
            foreach ($points as $i => $point) {
                $at = "$name: refused, killed at #" . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]));
                $this->restore('before');
                $this->assertSame('', $this->child($op['config'], self::killer($i + 1), $body), $at);
                // the End write of the undo comes after "txn:close", the last point there is
                $this->assertSame($i > $begin, $this->pending(), $at);
                $this->assertState($at, $op, $before);
                $this->assertSame($i > $begin, in_array('transaction-rolled-back', $this->actions(), true), "$at: the recovery log");
            }
        }
    }

    // ------------------------------------------------------------------ the recovery, and a kill inside it

    /**
     * Leave the database pending: the bulkWrite() of $op killed right before its commit write. Kept as "pending".
     * @return array the model before
     */
    private function leavePending(array $op): array
    {
        $before = $this->prepare($op);
        $body = self::bulkCode($op['bulk']);
        $commit = array_search('txn:commit', self::names($this->recording($op['config'], $body)), true);
        $this->restore('before');
        $this->assertSame('', $this->child($op['config'], self::killer($commit + 1), $body));
        $this->assertTrue($this->pending());
        $this->snapshot('pending');
        return $before;
    }

    /** The quarantine files a recovery must have left: the bytes the transaction had appended to each file, under the name of §7.2 */
    private function expectedQuarantine(): array
    {
        $files = [];
        foreach (glob($this->kept('pending', $this->dbPath(self::DB, 'gen') . 'segments') . '/*.jsonl') ?: [] as $file) {
            $was = $this->kept('before', $this->dbPath(self::DB, 'gen') . 'segments/' . basename($file));
            $size = is_file($was) ? filesize($was) : 0;
            if (filesize($file) > $size) {
                $bytes = (string)file_get_contents($file, false, null, $size);
                $files['q.' . basename($file, '.jsonl') . '.' . $size . '.' . strlen($bytes) . '.' . hash('sha256', $bytes) . '.bin'] = $bytes;
            }
        }
        ksort($files);
        return $files;
    }

    private function quarantine(): array
    {
        $files = [];
        foreach (glob($this->dbPath(self::DB, 'quarantine') . 'q.*') ?: [] as $file) {
            $files[basename($file)] = (string)file_get_contents($file);
        }
        ksort($files);
        return $files;
    }

    /**
     * @test The recovery of a pending database killed at every point it passes: the next session recovers again,
     * and the database is as before the transaction. What was cut is in quarantine once, whole.
     */
    public function aRecoveryKilledAtAnyPointIsFinishedByTheNextSession(): void
    {
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new', 'shards with a field index and a spatial index', 'a unique rule whose global index is made inside'] as $name) {
            $op = $all[$name];
            $before = $this->leavePending($op);
            $quarantine = $this->expectedQuarantine();
            $this->assertNotEmpty($quarantine, $name);
            $epoch = $this->area()['epoch'];
            $recover = '$db->find(' . var_export(self::DB, true) . ', 0);';
            $points = $this->recording($op['config'], $recover);
            $this->assertNotSame($epoch, $this->area()['epoch'], "$name: an undo ends with a new lock epoch (§7.4 step 5)");
            $names = self::names($points);
            $required = ['txn-recovery:read', 'txn-recovery:checked', 'txn-recovery:cut', 'txn-recovery:end', 'txn-recovery:ended'];
            if ($name !== 'one file') {
                $required[] = 'txn-recovery:counted';
            }
            if ($name === 'a unique rule whose global index is made inside') {
                $required[] = 'txn-recovery:derived';
            }
            foreach ($required as $point) {
                $this->assertContains($point, $names, "$name: the recording of the recovery has $point: " . implode(' ', $names));
            }
            $this->assertCount(count($quarantine), array_keys($names, 'txn-recovery:cut', true), "$name: a cut for every file the transaction had appended to");
            $this->assertSame($quarantine, $this->quarantine(), "$name: what was cut is kept");
            $this->assertState("$name: recovered", $op, $before);
            $this->assertSame(1, count(array_keys($this->actions(), 'transaction-rolled-back', true)), $name);
            $this->assertCount(count($quarantine), array_keys($this->actions(), 'txn-undo', true), $name);

            $ended = array_search('txn-recovery:ended', $names, true);
            foreach ($points as $i => $point) {
                if ($i > $ended) {
                    break; // the transaction's recovery is over: what follows is the session itself
                }
                $at = "$name: the recovery killed at #" . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]));
                $this->restore('pending');
                $this->assertSame('', $this->child($op['config'], self::killer($i + 1), $recover), $at);
                $this->assertSame($i < $ended, $this->pending(), "$at: pending until the End write");
                $this->assertState($at, $op, $before);
                $this->assertSame($quarantine, $this->quarantine(), "$at: what was cut is kept once");
                if ($i < $ended) {
                    $this->assertContains('transaction-rolled-back', $this->actions(), $at);
                }
            }
        }
    }

    /**
     * @test The End write of a recovery fails and the process lives on: the session that had to recover fails. The
     * database is then pending as it was (the bytes did not reach the file) or recovered (they did), and the next
     * session of the same process, and one of a new process, read the state before the transaction. What was cut is
     * kept once.
     * (Where the bytes did not reach the file the sessions are checked as they end, tests/Support/CacheCoherence.php:
     * the session that failed holds the state record the file has.)
     */
    public function aRecoveryWhoseEndWriteFailsIsFinishedByTheNextSession(): void
    {
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new', 'shards with a field index and a spatial index'] as $name) {
            $op = $all[$name];
            $before = $this->leavePending($op);
            $quarantine = $this->expectedQuarantine();
            $records = $before[0];
            ksort($records);
            foreach ([false, true] as $lands) {
                $at = "$name: the End write of the recovery fails" . ($lands ? ' after its bytes reached the file' : '');
                $this->restore('pending');
                \noneDB::clearStaticCache();
                $db = $this->db($op['config']);
                CacheCoherence::take();
                if (!$lands) {
                    CacheCoherence::enable();
                }
                Testing::set('writeFn', self::failLockWrite('end', $lands));
                $thrown = null;
                try {
                    $db->find(self::DB, 0);
                } catch (\PHPUnit\Framework\Exception $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    $thrown = $e;
                } finally {
                    Testing::set('writeFn', null);
                }
                $this->assertNotNull($thrown, "$at: the session fails");
                $this->assertSame(!$lands, $this->pending(), "$at: " . json_encode($this->area()));
                if (!$lands) {
                    $this->assertSame([], CacheCoherence::take(), "$at: what the session held when it ended");
                }
                // the same process goes on
                $this->assertSame(count($records), $db->count(self::DB), "$at: count()");
                $this->assertSame(array_values($records), $this->plain($db->find(self::DB, 0)), "$at: the records");
                $this->assertFalse($this->pending(), $at);
                foreach ([0, 9] as $g) {
                    $expected = array_keys(array_filter($records, function ($record) use ($g) {
                        return $record['g'] === $g;
                    }));
                    $this->assertSame($expected, array_column($db->find(self::DB, ['g' => $g]), 'key'), "$at: the records of g $g");
                }
                if (!$lands) {
                    $this->assertSame([], CacheCoherence::take(), "$at: the sessions after it");
                    CacheCoherence::disable();
                }
                unset($db);
                $this->assertState($at, $op, $before);
                $this->assertSame($quarantine, $this->quarantine(), "$at: what was cut is kept once");
                // (the log entry follows the End write, as for a recovery that is killed there: a session that
                // failed after its End write reached the file has not written it, and no later one has an undo to log)
                $this->assertSame($lands ? 0 : 1, count(array_keys($this->actions(), 'transaction-rolled-back', true)), "$at: logged by the session that ended the recovery");
            }
        }
    }

    // ------------------------------------------------------------------ who recovers

    /**
     * @test Every session of a pending database undoes the transaction first, whatever it came for and whichever
     * process it is; the call then works on the state before
     */
    public function everySessionOfAPendingDatabaseUndoesTheTransactionFirst(): void
    {
        $db = var_export(self::DB, true);
        $count = function (array $state) {
            return count($state[0]);
        };
        // name => [the call (prints its answer), the answer by the model before, the entries the call itself applies]
        $sessions = [
            'find' => ['echo count($db->find(' . $db . ', 0));', $count, []],
            'find by key' => ['echo json_encode(array_column($db->find(' . $db . ', ["key" => 0]), "n"));', function () {
                return '[0]';
            }, []],
            'count' => ['echo $db->count(' . $db . ');', $count, []],
            'first' => ['echo $db->first(' . $db . ', ["n" => 3])["u"];', function () {
                return 'u3';
            }, []],
            'a query' => ['echo count($db->query(' . $db . ')->where(["n" => [\'$gte\' => 0]])->get());', $count, []],
            'a cursor' => ['$n = 0; foreach ($db->query(' . $db . ')->cursor() as $record) { $n++; } echo $n;', $count, []],
            // "other" names n 2 and 4, which the transaction deletes, and 300, which it inserts
            'a join' => ['echo json_encode(array_map(function ($r) { return isset($r["tc"]); }, $db->query("other")->join(' . $db . ', "n", "n")->get()));', function () {
                return '[true,true,false]';
            }, []],
            'an aggregation' => ['echo $db->query(' . $db . ')->count();', $count, []],
            'the shard list' => ['echo $db->getShardInfo(' . $db . ')["totalRecords"];', $count, []],
            'insert' => ['echo json_encode($db->insert(' . $db . ', ["n" => 700, "g" => 5, "u" => "new", "loc" => ["type" => "Point", "coordinates" => [9, 9]]])["n"]);', function () {
                return 1;
            }, [['insert', [['n' => 700, 'g' => 5, 'u' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [9, 9]]]]]]],
            'update' => ['echo json_encode($db->update(' . $db . ', [["n" => 3], ["set" => ["b" => 2]]]));', function () {
                return '{"n":1}';
            }, [['update', ['n' => 3], ['b' => 2]]]],
            'delete' => ['echo json_encode($db->delete(' . $db . ', ["n" => 3]));', function () {
                return '{"n":1}';
            }, [['delete', ['n' => 3]]]],
            'another bulkWrite' => ['echo count($db->bulkWrite(' . $db . ', [["delete", ["n" => 3]], ["insert", ["n" => 700, "g" => 5, "u" => "new", "loc" => ["type" => "Point", "coordinates" => [9, 9]]]]])["results"]);', function () {
                return 2;
            }, [['delete', ['n' => 3]], ['insert', [['n' => 700, 'g' => 5, 'u' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [9, 9]]]]]]],
        ];
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new'] as $name) {
            $op = $all[$name];
            $before = $this->prepare($op);
            $this->db($op['config'])->insert('other', [['n' => 2], ['n' => 4], ['n' => 300]]);
            $this->snapshot('before');
            $body = self::bulkCode($op['bulk']);
            $commit = array_search('txn:commit', self::names($this->recording($op['config'], $body)), true);
            $this->restore('before');
            $this->assertSame('', $this->child($op['config'], self::killer($commit + 1), $body));
            $this->snapshot('pending');
            foreach ($sessions as $session => [$call, $answer, $applies]) {
                if ($session === 'the shard list' && $name === 'one file') {
                    continue;
                }
                $this->restore('pending');
                $this->assertTrue($this->pending(), "$name / $session");
                $this->assertSame($answer($before) . 'COMPLETED', $this->child($op['config'], '', $call), "$name / $session: the answer is that of the state before");
                $this->assertFalse($this->pending(), "$name / $session");
                $this->assertContains('transaction-rolled-back', $this->actions(), "$name / $session");
                // In the sharded layout the key of the call's insert follows those the undone inserts had reserved
                $after = self::applyAll($before, $applies);
                if ($name !== 'one file' && isset($after[0][$before[1]])) {
                    $reserved = self::applyAll($before, $op['bulk'])[1];
                    $after[0][$reserved] = $after[0][$before[1]];
                    unset($after[0][$before[1]]);
                    $after[1] = $reserved + 1;
                }
                $this->assertState("$name / $session", $op, $after);
            }
        }
    }

    /**
     * @test A process that had the database open before the transaction and still holds what it read then (key
     * indexes, field indexes, sizes) recovers like any other, and reads the state before: nothing it holds describes
     * the lines the undo cut. The transaction is left by a copy of the process, killed before its commit.
     */
    public function aProcessThatHeldTheDatabaseBeforeReadsTheStateBeforeAfterItsRecovery(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('needs pcntl');
        }
        foreach ($this->operations() as $name => $op) {
            if (isset($op['verify']) || $op['before'] === [] || !empty($op['leftover'])) {
                continue; // read through the engine before the write: no buffer left to flush, no database to create
            }
            $before = $this->prepare($op);
            $body = self::bulkCode($op['bulk']);
            // The state before, read by this process: what it holds then is what its copy starts with
            $read = function () use ($name, $op, $before): \noneDB {
                $this->restore('before');
                $warm = $this->db($op['config']);
                $this->assertRecords($name, $before, $warm);
                foreach ($before[0] as $record) {
                    $this->assertCount(1, $warm->find(self::DB, ['u' => $record['u']]), $name);
                }
                return $warm;
            };
            // The points such a process passes are its own (it need not load or build what it holds): recorded first
            $file = sys_get_temp_dir() . '/nonedb_txn_points_' . bin2hex(random_bytes(6)) . '.log';
            $warm = $read();
            $this->inACopyOfThisProcess($warm, $this->recorder($file) . $body);
            $names = array_map(function ($line) {
                return json_decode($line, true)[0];
            }, array_values(array_filter(explode("\n", (string)file_get_contents($file)), 'strlen')));
            unlink($file);
            $commit = array_search('txn:commit', $names, true);
            $this->assertNotFalse($commit, "$name: " . implode(' ', $names));
            unset($warm);

            $warm = $read();
            $this->inACopyOfThisProcess($warm, self::killer($commit + 1) . $body);
            $this->assertTrue($this->pending(), "$name: left pending by a copy of this process");

            $this->assertRecords("$name: a process with what it held before", $before, $warm);
            $this->assertFalse($this->pending(), $name);
            foreach ($before[0] as $key => $record) {
                $this->assertSame([$key], array_column($warm->find(self::DB, ['u' => $record['u']]), 'key'), "$name: u {$record['u']}");
            }
            foreach (self::applyAll($before, $op['bulk'])[0] as $key => $record) {
                if (!isset($before[0][$key])) {
                    $this->assertSame([], $warm->find(self::DB, ['key' => $key]), "$name: a record the transaction had inserted");
                    $this->assertSame([], $warm->find(self::DB, ['n' => $record['n']]), "$name: a record the transaction had inserted");
                }
            }
            $this->assertSame(count($before[0]), $warm->count(self::DB), $name);
            unset($warm);
            $this->assertState("$name: after a process with caches recovered", $op, $before);
        }
    }

    /**
     * Run $code ($db is $instance) in a fork of this process, which holds everything this process holds of the
     * database, and which dies by SIGKILL (at the kill point of $code, or at its end)
     */
    private function inACopyOfThisProcess(\noneDB $instance, string $code): void
    {
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork');
        if ($pid === 0) {
            try {
                $db = $instance;
                eval($code);
            } finally {
                posix_kill(getmypid(), 9);
            }
        }
        pcntl_waitpid($pid, $status);
        clearstatcache();
    }

    /** Every file of the test directory: path => sha1 */
    private function bytes(): array
    {
        clearstatcache();
        $files = [];
        $walk = function (string $dir) use (&$walk, &$files): void {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (is_dir("$dir/$entry")) {
                    $walk("$dir/$entry");
                } else {
                    $files["$dir/$entry"] = sha1_file("$dir/$entry");
                }
            }
        };
        $walk(rtrim($this->testDbDir, '/'));
        return $files;
    }

    /**
     * @test checkIntegrity(), getMetrics() and explain() recover nothing: they report the pending transaction and
     * leave every byte as it is, in the process and in the files
     */
    public function theReadOnlyChecksReportAPendingTransactionAndChangeNothing(): void
    {
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new'] as $name) {
            $op = $all[$name];
            $before = $this->leavePending($op);
            $bytes = $this->bytes();
            $id = $this->area()['header']['id'];
            \noneDB::clearStaticCache();
            $db = $this->db($op['config']);

            $report = $db->checkIntegrity(self::DB);
            $this->assertFalse($report['ok'], $name);
            $this->assertTrue($report['pendingRecovery'], $name);
            $this->assertSame(['id' => $id, 'state' => 'pending'], $report['transaction'], $name);
            $this->assertTrue($db->getMetrics(self::DB)['database']['state']['recoveryPending'], $name);
            $plan = $db->query(self::DB)->where(['n' => 3])->explain();
            $this->assertIsArray($plan, $name);
            $this->assertSame($bytes, $this->bytes(), "$name: no byte of the store changed");
            $this->assertTrue($this->pending(), $name);

            // ... and the session after them, of the same process, recovers
            $found = $db->find(self::DB, 0);
            ksort($before[0]);
            $this->assertSame(array_values($before[0]), $this->plain($found), $name);
            $this->assertFalse($this->pending(), $name);
            $report = $db->checkIntegrity(self::DB);
            $this->assertTrue($report['ok'], "$name: " . json_encode($report));
            $this->assertNull($report['transaction'], $name);
            $this->assertFalse($db->getMetrics(self::DB)['database']['state']['recoveryPending'], $name);
        }
    }
    // ------------------------------------------------------------------ failures the process lives through

    /**
     * Run the bulkWrite() of $op in this process under a fault hook: [what it threw or null, the instance]
     * @param callable|null $hook function (string $point, int $nth): void, $nth counted over all points from 1
     */
    private function bulkWriteUnder(array $op, ?callable $hook): array
    {
        \noneDB::clearStaticCache();
        $db = $this->db($op['config']);
        $seen = 0;
        Testing::setFaultHook($hook === null ? null : function ($point) use (&$seen, $hook) {
            $hook($point, ++$seen);
        });
        try {
            $db->bulkWrite(self::DB, self::bulkOps($op['bulk']));
            return [null, $db];
        } catch (\Throwable $e) {
            return [$e, $db];
        } finally {
            Testing::setFaultHook(null);
        }
    }

    private function assertRecords(string $label, array $state, \noneDB $db): void
    {
        $records = $state[0];
        ksort($records);
        $this->assertSame(array_values($records), $this->plain($db->find(self::DB, 0)), $label);
    }

    /**
     * @test An exception at any point a bulkWrite() passes before its commit undoes all of it in the process: the
     * caller gets that exception, the journal is closed, the report says rolled back, and the process reads the
     * state before with what it holds. Only the write of a derived file may fail without failing the bulkWrite()
     * (the file is made again when it is needed): then all of it is applied.
     */
    public function anExceptionAtAnyPointBeforeTheCommitUndoesTheWholeWrite(): void
    {
        $all = $this->operations();
        $survived = 0;
        foreach (['one file', 'shards, one of them new', 'shards with a field index and a spatial index', 'a unique rule whose global index is made inside'] as $name) {
            $op = $all[$name];
            $before = $this->prepare($op);
            $points = $this->recording($op['config'], self::bulkCode($op['bulk']));
            $names = self::names($points);
            $begin = array_search('txn:begin', $names, true);
            $commit = array_search('txn:committed', $names, true);
            for ($i = 0; $i < $commit; $i++) {
                $at = "$name: an exception at #" . ($i + 1) . ' ' . $names[$i] . ' ' . basename((string)$points[$i][1]);
                $this->restore('before');
                [$thrown, $db] = $this->bulkWriteUnder($op, function ($point, $nth) use ($i) {
                    if ($nth === $i + 1) {
                        throw new \RuntimeException("injected at $nth");
                    }
                });
                if ($thrown === null) {
                    // the journal line of a derived file, or the file itself
                    $this->assertMatchesRegularExpression('#(^[0-9a-f]{8} d |\.(kix|fx|gfx|rx|grx)$)#', (string)$points[$i][1], "$at: only a derived file may fail without failing the write");
                    $this->assertFalse($this->pending(), $at);
                    $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome'], $at);
                    $this->assertRecords("$at: read by the process", self::applyAll($before, $op['bulk']), $db);
                    unset($db);
                    $this->assertState($at, $op, self::applyAll($before, $op['bulk']));
                    $survived++;
                    continue;
                }
                $this->assertInstanceOf(\RuntimeException::class, $thrown, $at);
                $this->assertSame('injected at ' . ($i + 1), $thrown->getMessage(), $at);
                $area = $this->area();
                $this->assertSame([], array_values(array_intersect(['m', 'J'], $area['flags'])), "$at: nothing is left to recover: " . $area['record']);
                $this->assertNull($area['header'], "$at: the journal is closed");
                if ($i > $begin) {
                    $last = $db->getDurability()['lastOperation'];
                    $this->assertSame(['bulkWrite', self::DB, 'rolled_back', 'injected at ' . ($i + 1)], [$last['op'], $last['db'], $last['outcome'], $last['reason']], $at);
                    $this->assertArrayNotHasKey('pendingRecovery', $last, "$at: the undo finished");
                }
                $this->assertRecords("$at: read by the process that failed", $before, $db);
                unset($db);
                $this->assertState($at, $op, $before);
                $this->assertSame([], array_values(array_intersect(['txn-undo', 'transaction-rolled-back'], $this->actions())), "$at: no recovery was needed");
            }
        }
        $this->assertGreaterThan(0, $survived, 'the failing write of a derived file is among the cases');
    }

    /**
     * @test When the undo in the process can't finish (a file can't be cut back, or the state record can't be
     * written), the caller still gets the exception that caused the undo, the report says rolled back with a
     * recovery pending, and the journal stays: the next session, here of the same process, finishes the undo
     */
    public function anUndoThatCannotFinishLeavesTheDatabasePending(): void
    {
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new'] as $name) {
            $op = $all[$name];
            $before = $this->prepare($op);
            $points = $this->recording($op['config'], self::bulkCode($op['bulk']));
            $names = self::names($points);
            $failing = max(array_keys($names, 'append:after', true)) + 1; // the last append of the write
            $files = array_unique(array_column(array_filter($points, function ($point) {
                return $point[0] === 'append:after';
            }), 1));
            foreach (['rollback:truncate' => count($files), 'txn:close' => 0] as $second => $leftToCut) {
                $at = "$name: a failure at $second";
                $this->restore('before');
                [$thrown, $db] = $this->bulkWriteUnder($op, function ($point, $nth) use ($failing, $second) {
                    if ($nth === $failing) {
                        throw new \RuntimeException('the first failure');
                    }
                    if ($point === $second) {
                        throw new \RuntimeException('a failure in the undo');
                    }
                });
                $this->assertInstanceOf(\RuntimeException::class, $thrown, $at);
                $this->assertSame('the first failure', $thrown->getMessage(), "$at: the exception that caused the undo");
                $this->assertNotSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), $at);
                $this->assertTrue($this->pending(), "$at: the journal stays open");
                $this->assertNotContains('J', $this->area()['flags'], "$at: no full recovery is asked for");
                $last = $db->getDurability()['lastOperation'];
                $this->assertSame(['bulkWrite', self::DB, 'rolled_back', 'the first failure', true], [$last['op'], $last['db'], $last['outcome'], $last['reason'], $last['pendingRecovery'] ?? null], $at);
                $report = $db->checkIntegrity(self::DB);
                $this->assertSame([false, true, 'pending'], [$report['ok'], $report['pendingRecovery'], $report['transaction']['state'] ?? null], $at);

                $this->assertRecords("$at: the next session of the process", $before, $db);
                $this->assertFalse($this->pending(), $at);
                $this->assertContains('transaction-rolled-back', $this->actions(), $at);
                $this->assertCount($leftToCut, $this->quarantine(), "$at: what the process itself had not cut back");
                unset($db);
                $this->assertState($at, $op, $before);
            }
        }
    }

    /**
     * @test A commit write that fails is taken back: the mark and the header are written again before anything is
     * cut, whatever the failed write left in the file. A process that dies in the middle of that undo leaves a
     * database its next session undoes, never one that says "committed" with a part of the write cut away.
     */
    public function aCommitWriteThatFailedIsTakenBackBeforeAnythingIsCut(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $before = $this->prepare($op);
        $lock = var_export($this->dbPath(self::DB, 'lock'), true);
        $hooks = 'noneDB\Tests\Support\Testing::setFaultHook(function ($p) {
            static $cuts = 0;
            if ($p === "txn:commit") {
                // The End write (STORAGE_FORMAT.md §4.2.1) reaches the file, and the process is told that it failed
                $fp = fopen(' . $lock . ', "r+b");
                $record = implode(" ", array_diff(explode(" ", rtrim((string)fread($fp, 128))), ["m"]));
                fseek($fp, 0);
                fwrite($fp, str_pad($record, 128) . str_repeat(" ", 128));
                fclose($fp);
                throw new \RuntimeException("the commit write failed");
            }
            if ($p === "rollback:truncate" && ++$cuts === 2) { posix_kill(getmypid(), 9); }
        });';
        $this->assertSame('', $this->child($op['config'], $hooks, self::bulkCode($op['bulk'])), 'killed while it cut the files back');
        $this->assertTrue($this->pending(), 'the mark and the header are back: ' . json_encode($this->area()));
        $cut = 0;
        $whole = 0;
        foreach (glob($this->dbPath(self::DB, 'gen') . 'segments/*.jsonl') ?: [] as $file) {
            $was = $this->kept('before', $file);
            filesize($file) === (is_file($was) ? filesize($was) : 0) ? $cut++ : $whole++;
        }
        $this->assertGreaterThan(0, $cut, 'the undo had begun');
        $this->assertGreaterThan(0, $whole, 'and was not over');
        $this->assertState('a commit write that failed, the undo killed', $op, $before);

        // Without the kill the process takes everything back itself
        $this->restore('before');
        [$thrown, $db] = $this->bulkWriteUnder($op, function ($point) {
            if ($point === 'txn:commit') {
                throw new \RuntimeException('the commit write failed');
            }
        });
        $this->assertSame('the commit write failed', $thrown->getMessage());
        $this->assertFalse($this->pending());
        $this->assertSame('rolled_back', $db->getDurability()['lastOperation']['outcome']);
        $this->assertRecords('a commit write that failed', $before, $db);
        unset($db);
        $this->assertState('a commit write that failed', $op, $before);
    }

    /**
     * @test A commit write that fails, and a state record that can't be written again either: nothing says what the
     * file holds, so nothing is cut and the outcome is unknown. The next session finds the write pending and undoes
     * it, or finds it committed: never a part of it.
     */
    public function aCommitThatCanNeitherBeWrittenNorTakenBackIsUnknown(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $before = $this->leavePending($op);
        $appended = [];
        foreach (glob($this->dbPath(self::DB, 'gen') . 'segments/*.jsonl') ?: [] as $file) {
            $appended[basename($file)] = sha1_file($file);
        }
        $this->restore('before');
        [$thrown, $db] = $this->bulkWriteUnder($op, function ($point) {
            if ($point === 'txn:commit') {
                throw new \RuntimeException('the commit write failed');
            }
            if ($point === 'txn:rearm') {
                throw new \RuntimeException('the state record cannot be written');
            }
        });
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), $thrown->getMessage());
        $this->assertSame('the commit write failed', $thrown->getPrevious()->getMessage());
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['bulkWrite', 'unknown'], [$last['op'], $last['outcome']]);
        $now = [];
        foreach (glob($this->dbPath(self::DB, 'gen') . 'segments/*.jsonl') ?: [] as $file) {
            $now[basename($file)] = sha1_file($file);
        }
        $this->assertSame($appended, $now, 'no file was cut');
        $this->assertTrue($this->pending(), 'here the commit write never reached the file');
        $this->assertRecords('the next session of the process', $before, $db);
        unset($db);
        $this->assertState('an unknown commit that had not reached the file', $op, $before);
    }

    /**
     * @test A write to a data file that fails in the middle of a bulkWrite() (a short write, a full disk, a flush that
     * fails), at the second file it appends to: the exception of the I/O failure, and the state before
     */
    public function aDataFileThatCannotBeWrittenUndoesTheWholeWrite(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $before = $this->prepare($op);
        // true for the data files after the first the write appends to
        $later = function ($path) {
            static $first = [];
            if (substr((string)$path, -6) !== '.jsonl' || strpos((string)$path, '/segments/') === false) {
                return false;
            }
            $first[0] = $first[0] ?? $path;
            return $path !== $first[0];
        };
        $faults = [
            'a short write' => ['writeFn', function () use ($later) {
                $calls = 0;
                return function ($fp, $bytes, $path) use ($later, &$calls) {
                    if (!$later($path)) {
                        return fwrite($fp, $bytes);
                    }
                    return ++$calls === 1 ? fwrite($fp, substr($bytes, 0, max(1, intdiv(strlen($bytes), 2)))) : false;
                };
            }],
            'a full disk' => ['writeFn', function () use ($later) {
                return function ($fp, $bytes, $path) use ($later) {
                    return $later($path) ? false : fwrite($fp, $bytes);
                };
            }],
            'a flush that fails' => ['flushFn', function () use ($later) {
                return function ($fp, $path) use ($later) {
                    return $later($path) ? false : fflush($fp);
                };
            }],
        ];
        foreach ($faults as $fault => [$seam, $make]) {
            $this->restore('before');
            Testing::set($seam, $make());
            try {
                [$thrown, $db] = $this->bulkWriteUnder($op, null);
            } finally {
                Testing::set($seam, null);
            }
            $this->assertInstanceOf(\RuntimeException::class, $thrown, $fault);
            $this->assertNotSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), "$fault: " . $thrown->getMessage());
            $this->assertFalse($this->pending(), $fault);
            $last = $db->getDurability()['lastOperation'];
            $this->assertSame(['bulkWrite', 'rolled_back'], [$last['op'], $last['outcome']], $fault);
            $this->assertArrayNotHasKey('pendingRecovery', $last, $fault);
            $this->assertRecords("$fault: read by the process that failed", $before, $db);
            unset($db);
            $this->assertState($fault, $op, $before);
        }
    }
    // ------------------------------------------------------------------ the lock file's own writes fail

    /**
     * A write seam that fails the $nth write of a kind to the lock file: "begin" (the record with the header and a
     * line), "line" (a journal line), "end" (the record with a header of spaces), "rearm" (the record with the
     * header alone). $lands: the bytes reach the file and the write is reported as failed; "part": the first half
     * of them reaches the file, and the write says so (it returns their number, as a full disk makes fwrite() do).
     * @param bool|string $lands
     */
    private static function failLockWrite(string $kind, $lands = false, int $nth = 1): callable
    {
        $seen = 0;
        return function ($fp, $bytes, $path) use ($kind, $lands, $nth, &$seen) {
            $is = null;
            if (basename((string)$path) === 'LOCK') {
                $open = substr($bytes, 128, 3) === 'T1 ';
                if (strlen($bytes) > 256 && $open) {
                    $is = 'begin';
                } elseif (strlen($bytes) === 256) {
                    $is = $open ? 'rearm' : 'end';
                } elseif (strlen($bytes) < 128) {
                    $is = 'line';
                }
            }
            if ($is !== $kind || ++$seen !== $nth) {
                return fwrite($fp, $bytes);
            }
            if ($lands === 'part') {
                return fwrite($fp, substr($bytes, 0, intdiv(strlen($bytes), 2)));
            }
            if ($lands) {
                fwrite($fp, $bytes);
            }
            return false;
        };
    }

    /**
     * @test The journal's own writes to the lock file fail (the Begin write, a line, the End write of the commit):
     * the write is undone in the process, whether the failed bytes reached the file, did not, or only a part of
     * them did (a write that says it wrote fewer bytes than it was given has failed), and the caller gets the
     * failure. Nothing is pending afterwards.
     */
    public function aJournalWriteThatFailsUndoesTheWholeWrite(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $before = $this->prepare($op);
        foreach (['begin', 'line', 'end'] as $kind) {
            foreach ([false, true, 'part'] as $lands) {
                $at = "the $kind write fails" . ($lands === 'part' ? ' after half of its bytes reached the file' : ($lands ? ' after its bytes reached the file' : ''));
                $this->restore('before');
                Testing::set('writeFn', self::failLockWrite($kind, $lands));
                try {
                    [$thrown, $db] = $this->bulkWriteUnder($op, null);
                } finally {
                    Testing::set('writeFn', null);
                }
                $this->assertInstanceOf(\RuntimeException::class, $thrown, $at);
                $this->assertNotSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), "$at: " . $thrown->getMessage());
                $area = $this->area();
                $this->assertSame([], array_values(array_intersect(['m', 'J'], $area['flags'])), "$at: " . $area['record']);
                $this->assertNull($area['header'], $at);
                $last = $db->getDurability()['lastOperation'];
                $this->assertSame(['bulkWrite', 'rolled_back'], [$last['op'], $last['outcome']], $at);
                $this->assertArrayNotHasKey('pendingRecovery', $last, $at);
                $this->assertRecords("$at: read by the process that failed", $before, $db);
                unset($db);
                $this->assertState($at, $op, $before);
            }
        }
    }

    /**
     * @test The End write of an undo fails: the journal stays open and says so (`pendingRecovery`). And when neither
     * the End write of the commit nor the record with the mark can be written, the outcome is unknown and no file is
     * cut. Both times the next session finds a pending database and undoes it.
     *
     * The sessions are checked as they end (tests/Support/CacheCoherence.php): a session whose End write did not
     * reach the file still holds the mark it could not take away. Whatever it wrote to its state record after that
     * would otherwise take "m" from a journal that is open in the file, and its lines would be data.
     */
    public function aLockFileThatStaysUnwritableLeavesTheDatabasePending(): void
    {
        $op = $this->operations()['shards, one of them new'];
        $before = $this->prepare($op);
        $names = self::names($this->recording($op['config'], self::bulkCode($op['bulk'])));
        $failing = max(array_keys($names, 'append:after', true)) + 1;
        CacheCoherence::take();
        CacheCoherence::enable();

        // the undo of a failed write can't write its End
        $this->restore('before');
        Testing::set('writeFn', self::failLockWrite('end'));
        try {
            [$thrown, $db] = $this->bulkWriteUnder($op, function ($point, $nth) use ($failing) {
                if ($nth === $failing) {
                    throw new \RuntimeException('the first failure');
                }
            });
        } finally {
            Testing::set('writeFn', null);
        }
        $this->assertSame('the first failure', $thrown->getMessage());
        $this->assertTrue($this->pending(), json_encode($this->area()));
        $this->assertSame([], CacheCoherence::take(), 'what the session held when it ended is what its files say: the mark too');
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['rolled_back', true], [$last['outcome'], $last['pendingRecovery'] ?? null]);
        $this->assertRecords('the next session of the process', $before, $db);
        $this->assertFalse($this->pending());
        unset($db);
        $this->assertState('an undo whose End write failed', $op, $before);

        // the commit can't write its End, and the mark can't be written again
        $this->restore('before');
        $end = self::failLockWrite('end');
        $rearm = self::failLockWrite('rearm');
        Testing::set('writeFn', function ($fp, $bytes, $path) use ($end, $rearm) {
            $n = $end($fp, $bytes, $path);
            return $n === false ? false : (strlen($bytes) === 256 && substr($bytes, 128, 3) === 'T1 ' ? $rearm(null, $bytes, $path) : $n);
        });
        try {
            [$thrown, $db] = $this->bulkWriteUnder($op, null);
        } finally {
            Testing::set('writeFn', null);
        }
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame(\noneDB::OUTCOME_UNKNOWN, $thrown->getCode(), $thrown->getMessage());
        $this->assertSame('unknown', $db->getDurability()['lastOperation']['outcome']);
        $this->assertTrue($this->pending(), 'neither write reached the file: ' . json_encode($this->area()));
        $this->assertSame([], CacheCoherence::take(), 'what the session held when it ended is what its files say');
        $this->assertRecords('the next session of the process', $before, $db);
        unset($db);
        $this->assertState('a commit that could not be written or taken back', $op, $before);
    }

    // ------------------------------------------------------------------ the scope of the journal

    /**
     * @test Only segments of the active generation are written in a journaled write (STORAGE_FORMAT.md §4.2.1): an
     * append to another file of the database from inside it is refused before a byte is written, and the write is
     * undone
     */
    public function aFileThatIsNoSegmentCannotBeAppendedToInAJournaledWrite(): void
    {
        $op = $this->operations()['one file'];
        $before = $this->prepare($op);
        $this->restore('before');
        $buffer = $this->dbPath(self::DB, 'buffer');
        $db = $this->db($op['config']);
        $done = false;
        Testing::setFaultHook(function ($point) use ($db, $buffer, &$done) {
            if ($point === 'append:after' && !$done) {
                $done = true;
                Testing::engine($db)->appendToFile($buffer, '{"n":1}' . "\n", self::DB);
            }
        });
        try {
            $db->bulkWrite(self::DB, self::bulkOps($op['bulk']));
            $this->fail('the append to the buffer file was taken into the journal');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('pending.jsonl', $e->getMessage());
        } finally {
            Testing::setFaultHook(null);
        }
        clearstatcache();
        $this->assertSame(0, is_file($buffer) ? filesize($buffer) : 0, 'no byte was written');
        $this->assertFalse($this->pending());
        $this->assertRecords('after the refusal', $before, $db);
        unset($db);
        $this->assertState('a file that is no segment', $op, $before);
    }

    // ------------------------------------------------------------------ what other processes hold

    /**
     * @test A process that held the database sees what a bulkWrite() of another process committed: the write moves
     * the generation of the lock file (its Begin write carries it), so what the process holds is checked again
     */
    public function aProcessThatHeldTheDatabaseSeesWhatAnotherProcessCommitted(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('needs pcntl');
        }
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new'] as $name) {
            $op = $all[$name];
            $before = $this->prepare($op);
            $this->restore('before');
            $holder = $this->db($op['config']);
            $this->assertRecords($name, $before, $holder);
            $this->inACopyOfThisProcess($this->db($op['config']), self::bulkCode($op['bulk']));
            $this->assertFalse($this->pending(), $name);
            $this->assertRecords("$name: after the bulkWrite() of another process", self::applyAll($before, $op['bulk']), $holder);
            foreach (self::applyAll($before, $op['bulk'])[0] as $key => $record) {
                $this->assertSame([$key], array_column($holder->find(self::DB, ['u' => $record['u']]), 'key'), "$name: u {$record['u']}");
            }
            unset($holder);
        }
    }

    // ------------------------------------------------------------------ durable mode: the commit that cannot be confirmed

    /**
     * @test Durable mode: the End write of the commit is written and its sync fails. The outcome is unknown
     * (DURABILITY.md §3.1), and from that write on nothing is cut and the mark is never set again: the process
     * goes through no step of an undo, and every reader finds the write applied.
     */
    public function aCommitWhoseSyncFailsCutsNothing(): void
    {
        foreach (['one file', 'shards, one of them new'] as $name) {
            $op = $this->operations()[$name];
            $before = $this->prepare($op);
            $after = self::applyAll($before, $op['bulk']);
            $this->restore('before');
            // the sync of the lock file fails once its record has no "m" any more; an undo would pass these points
            $hooks = 'noneDB\Tests\Support\Testing::set("osFamily", "Linux");
                noneDB\Tests\Support\Testing::set("syncFn", function ($fp, $kind, $path) {
                    static $began = false;
                    if ($kind !== "file" || basename((string)$path) !== "LOCK") { return true; }
                    $marked = in_array("m", explode(" ", rtrim((string)file_get_contents($path, false, null, 0, 128))), true);
                    $began = $began || $marked;
                    return !($began && !$marked);
                });
                noneDB\Tests\Support\Testing::setFaultHook(function ($p) {
                    if (in_array($p, ["txn:rearm", "txn:close", "rollback:truncate", "rollback:derived"], true)) { echo "UNDO:$p;"; posix_kill(getmypid(), 9); }
                });';
            $output = $this->child(
                $op['config'] + ['durability' => 'durable'],
                $hooks,
                self::bulkCode($op['bulk']) . ' echo "NO FAILURE;";'
            );
            $this->assertStringStartsWith('CODE:' . \noneDB::OUTCOME_UNKNOWN . ':', $output, $name);
            $this->assertFalse($this->pending(), "$name: " . json_encode($this->area()));
            $this->assertState("$name: a commit whose sync failed", $op, $after);
        }
    }
    // ------------------------------------------------------------------ transaction(): SIGKILL at every point

    /**
     * Transactions: the settings, the databases with the calls that build them, the names in the order the caller
     * gives them, and what the callback does: [database, model entry] or [database, 'read']
     */
    private function transactions(): array
    {
        return [
            'two databases, one file each' => [
                'config' => ['shardingEnabled' => false],
                'dbs' => ['ta' => [['insert', self::seed(6)]], 'tb' => [['insert', self::seed(4)], ['delete', ['n' => 2]]]],
                'declared' => ['tb', 'ta'],
                'steps' => [
                    ['ta', ['insert', [self::record(300, 'a')]]],
                    ['tb', ['update', ['g' => 0], ['b' => 1]]],
                    ['ta', ['delete', ['g' => 2]]],
                    ['tb', ['insert', [self::record(301, 'b'), self::record(302, 'c')]]],
                ],
            ],
            'three databases: shards with a new one, one file, one that is only read' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'dbs' => ['ta' => [['insert', self::seed(7)], ['delete', ['n' => 5]]], 'tb' => [['insert', self::seed(2)]], 'tc' => [['insert', self::seed(3)]]],
                'declared' => ['tc', 'ta', 'tb'],
                'steps' => [
                    ['tb', ['update', ['n' => 1], ['b' => 1]]],
                    ['ta', ['insert', [self::record(300, 'a'), self::record(301, 'b')]]],                          // keys 7 (shard 1), 8 (shard 2, new)
                    ['tc', 'read'],
                    ['ta', ['delete', ['g' => 0]]],                                                                // keys 0, 3, 6
                    ['tb', ['delete', ['n' => 0]]],
                ],
            ],
            'three databases named, one written' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'dbs' => ['ta' => [['insert', self::seed(3)]], 'tb' => [['insert', self::seed(6)]], 'tc' => [['insert', self::seed(2)]]],
                'declared' => ['ta', 'tb', 'tc'],
                'steps' => [
                    ['ta', 'read'],
                    ['tb', ['update', ['g' => 1], ['b' => 1]]],                                                    // keys 1 (shard 0), 4 (shard 1)
                    ['tc', 'read'],
                    ['tb', ['insert', [self::record(300, 'a')]]],                                                  // key 6
                ],
            ],
            'a database that is created inside, indexes on the other' => [
                'config' => ['shardingEnabled' => false],
                'dbs' => ['ta' => [['insert', self::seed(6)], ['fieldIndex', 'g'], ['spatialIndex', 'loc']], 'tn' => []],
                'declared' => ['ta', 'tn'],
                'steps' => [
                    ['tn', ['insert', [self::record(1, 'a'), self::record(2, 'b')]]],
                    ['ta', ['update', ['n' => 1], ['g' => 7]]],
                    ['tn', ['delete', ['n' => 1]]],
                    ['ta', ['insert', [self::record(300, 'x')]]],
                ],
                'spatial' => true,
            ],
            'a unique rule whose global index is made inside, and another database' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'dbs' => ['ta' => [['insert', self::seed(8)], ['unique', 'u'], ['lose', 'gfx', 'u']], 'tb' => [['insert', self::seed(3)]]],
                'declared' => ['ta', 'tb'],
                'steps' => [
                    ['ta', ['delete', ['n' => 1]]],                                                                // shard 0 has an append ...
                    ['ta', ['insert', [self::record(400, 'u1')]]],                                                 // ... when the check of "u1" makes the index again
                    ['tb', ['update', ['n' => 2], ['b' => 1]]],
                    ['ta', ['update', ['n' => 6], ['u' => 'moved']]],
                ],
            ],
            'the write buffers are flushed first' => [
                'config' => ['shardingEnabled' => false, 'bufferEnabled' => true],
                'verify' => ['shardingEnabled' => false],
                'dbs' => ['ta' => [['buffered', self::seed(4)]], 'tb' => [['buffered', self::seed(3)]]],
                'declared' => ['ta', 'tb'],
                'steps' => [
                    ['ta', ['insert', [self::record(300, 'a')]]],
                    ['tb', ['update', ['g' => 1], ['b' => 1]]],
                    ['ta', ['delete', ['n' => 0]]],
                ],
            ],
            'the switch to shards follows the commit' => [
                'config' => ['shardSize' => 4, 'autoCompactThreshold' => 1000],
                'dbs' => ['ta' => [['insert', self::seed(3)]], 'tb' => [['insert', self::seed(2)]]],
                'declared' => ['ta', 'tb'],
                'steps' => [
                    ['ta', ['insert', [self::record(300, 'a'), self::record(301, 'b')]]],                          // keys 3, 4: the fourth key is given
                    ['tb', ['update', ['n' => 0], ['b' => 1]]],
                ],
                'switch' => true,
            ],
        ];
    }

    /**
     * The code of a transaction for a child process
     * @param string $last Code the callback ends with
     */
    private static function transactionCode(array $txn, string $last = ''): string
    {
        $calls = '';
        foreach ($txn['steps'] as [$name, $entry]) {
            $db = var_export($name, true);
            if ($entry === 'read') {
                $calls .= "\$t->find($db, 0);";
            } elseif ($entry[0] === 'insert') {
                $calls .= "\$t->insert($db, " . var_export($entry[1], true) . ');';
            } elseif ($entry[0] === 'update') {
                $calls .= "\$t->update($db, " . var_export([$entry[1], ['set' => $entry[2]]], true) . ');';
            } else {
                $calls .= "\$t->delete($db, " . var_export($entry[1], true) . ');';
            }
        }
        return '$db->transaction(' . var_export($txn['declared'], true) . ', function ($t) {' . $calls . $last . '});';
    }

    /** The models of the databases after the transaction */
    private static function afterTransaction(array $before, array $txn): array
    {
        foreach ($txn['steps'] as [$name, $entry]) {
            if ($entry !== 'read') {
                $before[$name] = self::apply($before[$name], $entry);
            }
        }
        return $before;
    }

    /** The databases a transaction writes to, in the order of their first write */
    private static function writers(array $txn): array
    {
        $writers = [];
        foreach ($txn['steps'] as [$name, $entry]) {
            if ($entry !== 'read' && !in_array($name, $writers, true)) {
                $writers[] = $name;
            }
        }
        return $writers;
    }

    /** The markers of transactions over several databases that are there (§7.4) */
    private function markers(): array
    {
        clearstatcache();
        $dir = $this->testDbDir . '.nonedb-maintenance/txn';
        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    /** The index of the point $name of database $db in a recording (null: none) */
    private static function pointOf(array $points, string $name, ?string $db = null): ?int
    {
        foreach ($points as $i => $point) {
            if ($point[0] === $name && ($db === null || ($point[2] ?? null) === $db)) {
                return $i;
            }
        }
        return null;
    }

    /**
     * What the protocol says of a recording of a transaction (§7.4): where each database begins, where the
     * transaction is committed (the End write of the one database written; the rename that makes the marker of several)
     * and where each database has its End write
     * @return array ['begun' => [db => index], 'commit' => index, 'ended' => [db => index], 'marker' => bool]
     */
    private function protocolOf(string $name, array $txn, array $points): array
    {
        $names = self::names($points);
        $writers = self::writers($txn);
        $begun = [];
        $ended = [];
        foreach ($writers as $db) {
            $begin = self::pointOf($points, 'txn:begin', $db);
            $this->assertNotNull($begin, "$name: $db begins: " . implode(' ', $names));
            $this->assertSame(['txn:begun', $db], [$points[$begin + 1][0], $points[$begin + 1][2]], "$name: the Begin write of $db is one step");
            $begun[$db] = $begin + 1;
        }
        $this->assertCount(count($writers), array_keys($names, 'txn:begin', true), "$name: a database that is only read has no journal");
        if (count($writers) === 1) {
            foreach (['txn:marker', 'txn:marked', 'txn:end', 'txn:ended'] as $none) {
                $this->assertNotContains($none, $names, "$name: one database written: no marker");
            }
            $this->assertCount(1, array_keys($names, 'txn:committed', true), $name);
            $commit = array_search('txn:committed', $names, true);
            $this->assertSame('txn:commit', $names[$commit - 1], "$name: the End write is one step");
            $ended[$writers[0]] = $commit;
        } else {
            foreach (['txn:commit', 'txn:committed'] as $none) {
                $this->assertNotContains($none, $names, "$name: several databases written: the marker commits, not an End write");
            }
            $this->assertCount(1, array_keys($names, 'txn:marker', true), $name);
            $commit = array_search('txn:marked', $names, true);
            // §7.4: the record goes whole into a temp file of its own, which the rename makes the marker
            $this->assertSame(['txn:marker', 'txn:marker-write', 'txn:marker-rename'], array_slice($names, $commit - 3, 3), "$name: the steps of the marker");
            foreach ($writers as $db) {
                $end = self::pointOf($points, 'txn:ended', $db);
                $this->assertNotNull($end, "$name: $db has its End write: " . implode(' ', $names));
                $this->assertSame(['txn:end', $db], [$points[$end - 1][0], $points[$end - 1][2]], "$name: the End write of $db is one step");
                $this->assertGreaterThan($commit, $end, "$name: after the marker");
                $ended[$db] = $end;
            }
        }
        foreach (array_keys($names, 'append:after', true) as $append) {
            $this->assertLessThan($commit, $append, "$name: every append lies before the commit"); // (the jobs that follow a write have their own, after it)
        }
        return ['begun' => $begun, 'commit' => $commit, 'ended' => $ended, 'marker' => count($writers) > 1];
    }

    public static function transactionRuns(): array
    {
        $runs = [];
        foreach (['performance' => [], 'durable' => ['durability' => 'durable']] as $label => $mode) {
            foreach (array_keys((new self())->transactions()) as $name) {
                $runs["$name, $label"] = [$name, $mode];
            }
        }
        return $runs;
    }

    /**
     * @test A transaction killed at every point it passes: before its commit every database is as before, from the
     * commit on every database is as after. Never one before and one after, never a part of a database.
     * @dataProvider transactionRuns
     */
    public function aTransactionKilledAtAnyPointIsAllOrNothingInEveryDatabase(string $name, array $mode): void
    {
        $txn = $this->transactions()[$name];
        $config = $txn['config'] + $mode;
        $before = $this->prepare($txn);
        $after = self::afterTransaction($before, $txn);
        $body = self::transactionCode($txn);
        $points = $this->recording($config, $body, self::platform($mode));
        $protocol = $this->protocolOf($name, $txn, $points);
        foreach ($after as $db => $state) {
            $this->assertState("$name: the recording run, $db", $txn, $state, $db);
        }
        $this->assertSame([], $this->markers(), "$name: the marker is gone when every database is done");
        if (!empty($txn['switch'])) {
            $published = array_search('generation:published', self::names($points), true);
            $this->assertNotFalse($published, "$name: the switch ran: " . implode(' ', self::names($points)));
            $this->assertGreaterThan($protocol['ended']['ta'], $published, "$name: after the End write of its database");
            $this->assertTrue($this->db($txn['config'])->getShardInfo('ta')['sharded']);
        }

        $dbs = array_keys($before);
        foreach ($points as $i => $point) {
            $at = "$name: killed at #" . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]) . ' ' . ($point[2] ?? ''));
            $this->restore('before');
            $this->assertSame('', $this->child($config, self::platform($mode) . self::killer($i + 1), $body), $at);
            // What the kill left, before any other process looks
            $pending = [];
            foreach ($dbs as $db) {
                $pending[$db] = isset($protocol['begun'][$db]) && $i >= $protocol['begun'][$db] && $i < $protocol['ended'][$db];
                $this->assertSame($pending[$db], $this->pending($db), "$at: $db " . ($pending[$db] ? 'is pending' : 'has nothing pending') . ': ' . json_encode($this->area($db)));
                $this->assertTheStateRecordCoversWhatTheKillLeft($at, $db);
            }
            $committed = $i >= $protocol['commit'];
            $marked = $protocol['marker'] && $committed;
            // §7.4: the record is written into a temp file of the marker's directory (killed at the write: nothing is
            // in it yet; at the rename: the whole record), and the rename makes it the marker, which commits
            $files = $this->markers();
            $named = array_values(preg_grep('~^[0-9a-f]{32}$~D', $files));
            $temps = array_values(preg_grep('~^[0-9a-f]{32}\.tmp[0-9a-f]{8}$~D', $files));
            $temp = $protocol['marker'] && $i >= $protocol['commit'] - 2 && $i < $protocol['commit'];
            $this->assertCount($marked ? 1 : 0, $named, "$at: the marker is there from its rename on, and only then");
            $this->assertCount($temp ? 1 : 0, $temps, "$at: the temp file of the marker, while its record is written");
            $this->assertCount(count($named) + count($temps), $files, "$at: nothing else is there: " . json_encode($files));
            if ($temp && $i === $protocol['commit'] - 2) {
                $this->assertSame('', (string)file_get_contents($this->testDbDir . '.nonedb-maintenance/txn/' . $temps[0]), "$at: nothing is written into the temp file yet");
            } elseif ($marked || $temp) {
                // the sealed record: the id, and the locator and databaseId of every database written
                $file = $marked ? $named[0] : $temps[0];
                $id = substr($file, 0, 32);
                $content = (string)file_get_contents($this->testDbDir . '.nonedb-maintenance/txn/' . $file);
                $record = Formats::openSealedRecord($content, 'txn');
                $this->assertNotNull($record, "$at: $file holds a sealed record of the kind txn: $content");
                $written = [];
                foreach (array_keys($protocol['begun']) as $db) {
                    $this->assertSame($id, $this->area($db)['header']['id'] ?? $id, "$at: the id the header of $db names");
                    $written[] = ['locator' => $this->locatorOf($db), 'databaseId' => json_decode((string)file_get_contents($this->dbPath($db, 'format')), true)['databaseId']];
                }
                $listed = $record['databases'] ?? null;
                $this->assertIsArray($listed, $at);
                sort($written);
                sort($listed);
                $this->assertSame([$id, $written], [$record['id'] ?? null, $listed], "$at: the record of $file");
                // every database named in transaction(), sorted; the id is made of them (§7.4)
                $named = array_map([$this, 'locatorOf'], $txn['declared']);
                sort($named);
                $this->assertSame($named, $record['declared'] ?? null, "$at: the named databases in the record of $file");
                $this->assertSame(Formats::transactionId($named, substr($id, 0, 16)), $id, "$at: the id is made of the named databases");
            }
            // The first sessions of another process, the databases in another order from point to point
            foreach ($i % 2 === 0 ? $dbs : array_reverse($dbs) as $db) {
                $this->assertState("$at: $db", $txn, $committed ? $after[$db] : $before[$db], $db);
                $actions = array_values(array_intersect($this->actions($db), ['transaction-rolled-back', 'transaction-completed']));
                $this->assertSame($pending[$db] ? [$committed ? 'transaction-completed' : 'transaction-rolled-back'] : [], $actions, "$at: the recovery log of $db");
            }
            // A marker no database names any more goes with the last database that is completed. One whose
            // databases all had their End write when the process died is left to the store's maintenance (§7.4).
            // (a temp file of the marker goes with the undo of the first database)
            $orphan = $marked && !in_array(true, $pending, true);
            $this->assertCount($orphan ? 1 : 0, $this->markers(), "$at: the markers afterwards");
        }
    }

    /**
     * @test The databases of a committed transaction, found pending (the process died right after it made the
     * marker): each is completed by its own next session, whatever that session is; a process killed at any point
     * of such a session leaves what the next one completes. No database is ever undone.
     */
    public function theCompletionOfACommittedTransactionKilledAtAnyPointIsFinishedByTheNextSession(): void
    {
        $name = 'three databases: shards with a new one, one file, one that is only read';
        $txn = $this->transactions()[$name];
        $before = $this->prepare($txn);
        $after = self::afterTransaction($before, $txn);
        $body = self::transactionCode($txn);
        $marked = array_search('txn:marked', self::names($this->recording($txn['config'], $body)), true);
        $this->restore('before');
        $this->assertSame('', $this->child($txn['config'], self::killer($marked + 1), $body));
        $this->assertSame([true, true, false], [$this->pending('ta'), $this->pending('tb'), $this->pending('tc')]);
        $this->assertCount(1, $this->markers());
        $this->snapshot('marked');

        $sessions = [
            'reads' => '$db->find("ta", 0); $db->count("tb");',
            'writes' => '$db->insert("tb", ["n" => 900, "g" => 9, "u" => "w1"]); $db->delete("ta", ["n" => 900]);',
            'a join of the two' => '$db->query("tb")->join("ta", "n", "n")->get();',
        ];
        foreach ($sessions as $kind => $code) {
            $this->restore('marked');
            $points = $this->recording($txn['config'], $code);
            $names = self::names($points);
            $this->assertCount(2, array_keys($names, 'txn-recovery:ended', true), "$kind: both databases are completed: " . implode(' ', $names));
            foreach (['txn-recovery:checked', 'txn-recovery:cut', 'txn-recovery:derived', 'txn-recovery:counted'] as $none) {
                $this->assertNotContains($none, $names, "$kind: a completion checks, cuts and removes nothing");
            }
            $lastEnded = max(array_keys($names, 'txn-recovery:ended', true));
            // The marker goes once the lock file of the other database was read (§7.4 step 6): the point after that
            $removed = $lastEnded + 1;
            while (($names[$removed] ?? null) === 'lock:read') {
                $removed++;
            }
            $this->assertSame($lastEnded + 2, $removed, "$kind: the lock file of the other database is read before the marker goes: " . implode(' ', $names));
            foreach ($points as $i => $point) {
                if ($i > $removed) {
                    break; // both are completed and the marker is gone: what follows is the session itself
                }
                $at = "$kind: killed at #" . ($i + 1) . ' ' . $point[0] . ' ' . ($point[2] ?? '');
                $this->restore('marked');
                $this->assertSame('', $this->child($txn['config'], self::killer($i + 1), $code), $at);
                foreach ($i % 2 === 0 ? ['ta', 'tb', 'tc'] : ['tc', 'tb', 'ta'] as $db) {
                    $state = $after[$db];
                    if ($kind === 'writes' && $db === 'tb' && $this->db($txn['config'])->exists($db, ['u' => 'w1'])) {
                        $state = self::apply($state, ['insert', [['n' => 900, 'g' => 9, 'u' => 'w1']]]); // the session's own insert, when it got that far
                    }
                    $this->assertState("$at: $db", $txn, $state, $db);
                    $this->assertNotContains('transaction-rolled-back', $this->actions($db), "$at: $db is never undone");
                }
                // (the process died between the last End write and the removal of the marker: left to maintenance)
                $this->assertCount($i >= $lastEnded && $i < $removed ? 1 : 0, $this->markers(), "$at: the markers afterwards");
            }
        }
    }
    // ------------------------------------------------------------------ transaction(): an exception at every point

    /**
     * Run a transaction in this process (which holds nothing of its databases) under a fault hook
     * @param callable|null $hook function (string $point, int $nth): void, may throw
     * @return array [what it threw or null, the instance]
     */
    private function transactionUnder(array $txn, ?callable $hook): array
    {
        \noneDB::clearStaticCache();
        $db = $this->db($txn['config']);
        $seen = 0;
        Testing::setFaultHook($hook === null ? null : function ($point) use (&$seen, $hook) {
            $hook($point, ++$seen);
        });
        try {
            eval(self::transactionCode($txn));
            return [null, $db];
        } catch (\Throwable $e) {
            return [$e, $db];
        } finally {
            Testing::setFaultHook(null);
        }
    }

    /**
     * @test An exception at any point a transaction passes before its commit undoes all of it, in every database, in
     * the process: the caller gets that exception, every journal is closed, no marker is left, the report says rolled
     * back, and the process reads the state before with what it holds. Only the write of a derived file may fail
     * without failing the write it belongs to (the file is made again when it is needed): then all is applied.
     */
    public function anExceptionAtAnyPointBeforeTheCommitUndoesEveryDatabase(): void
    {
        $all = $this->transactions();
        $survived = 0;
        foreach (['two databases, one file each', 'three databases: shards with a new one, one file, one that is only read',
            'a unique rule whose global index is made inside, and another database', 'three databases named, one written'] as $name) {
            $txn = $all[$name];
            $before = $this->prepare($txn);
            $after = self::afterTransaction($before, $txn);
            $points = $this->recording($txn['config'], self::transactionCode($txn));
            $protocol = $this->protocolOf($name, $txn, $points);
            $names = self::names($points);
            $firstBegin = array_search('txn:begin', $names, true);
            // up to the step that commits: the creation of the marker, or the End write of the one database written
            for ($i = 0; $i < $protocol['commit']; $i++) {
                $at = "$name: an exception at #" . ($i + 1) . ' ' . $names[$i] . ' ' . basename((string)$points[$i][1]);
                $this->restore('before');
                [$thrown, $db] = $this->transactionUnder($txn, function ($point, $nth) use ($i) {
                    if ($nth === $i + 1) {
                        throw new \RuntimeException("injected at $nth");
                    }
                });
                $expected = $before;
                if ($thrown === null) {
                    // the journal line of a derived file, or the file itself
                    $this->assertMatchesRegularExpression('#(^[0-9a-f]{8} d |\.(kix|fx|gfx|rx|grx)$)#', (string)$points[$i][1], "$at: only a derived file may fail without failing the write");
                    $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome'], $at);
                    $expected = $after;
                    $survived++;
                } else {
                    $this->assertInstanceOf(\RuntimeException::class, $thrown, $at);
                    $this->assertSame('injected at ' . ($i + 1), $thrown->getMessage(), $at);
                    if ($i >= $firstBegin) {
                        $last = $db->getDurability()['lastOperation'];
                        $this->assertSame(
                            ['transaction', $txn['declared'][0], $txn['declared'], 'rolled_back', false, 'injected at ' . ($i + 1)],
                            [$last['op'], $last['db'], $last['dbs'] ?? null, $last['outcome'], $last['pendingRecovery'] ?? null, $last['reason']],
                            $at
                        );
                    }
                }
                $this->assertSame([], $this->markers(), $at);
                foreach ($expected as $name2 => $state) {
                    $area = $this->area($name2);
                    $this->assertSame([], array_values(array_intersect(['m', 'J'], $area['flags'])), "$at: nothing is left to recover in $name2: " . $area['record']);
                    $this->assertNull($area['header'], "$at: the journal of $name2 is closed");
                    $records = $state[0];
                    ksort($records);
                    $this->assertSame(array_values($records), $this->plain($db->find($name2, 0)), "$at: $name2 read by the process that failed");
                }
                unset($db);
                foreach ($expected as $name2 => $state) {
                    $this->assertState("$at: $name2", $txn, $state, $name2);
                    $this->assertSame([], array_values(array_intersect(['txn-undo', 'transaction-rolled-back', 'transaction-completed'], $this->actions($name2))), "$at: $name2 needed no recovery");
                }
            }
        }
        $this->assertGreaterThan(0, $survived, 'the failing write of a derived file is among the cases');
    }

    public static function takenBackRuns(): array
    {
        $runs = [];
        foreach (['performance' => [], 'durable' => ['durability' => 'durable']] as $label => $mode) {
            foreach (['two databases, one file each', 'three databases: shards with a new one, one file, one that is only read',
                'a database that is created inside, indexes on the other', 'a unique rule whose global index is made inside, and another database'] as $name) {
                $runs["$name, $label"] = [$name, $mode];
            }
        }
        return $runs;
    }

    /**
     * @test A transaction whose callback throws after its writes is undone in the process, one database after the
     * other: each is cut back and then closed by an End write of its own. A process killed at any point of that
     * leaves every database as before: one it had closed is, one it had not is pending and its next session undoes
     * it. Nothing of a commit happens, and no marker is ever made.
     * @dataProvider takenBackRuns
     */
    public function aTransactionThatIsTakenBackKilledAtAnyPointLeavesEveryDatabaseAsBefore(string $name, array $mode): void
    {
        $txn = $this->transactions()[$name];
        $config = $txn['config'] + $mode;
        $before = $this->prepare($txn);
        $body = 'try { ' . self::transactionCode($txn, 'throw new \RuntimeException("taken back");') . ' } catch (\RuntimeException $e) { echo $e->getMessage(), ";"; }';
        $points = $this->recording($config, $body, self::platform($mode), 'taken back;COMPLETED');
        $names = self::names($points);
        $this->assertSame([], array_values(array_intersect(['txn:commit', 'txn:committed', 'txn:marker', 'txn:marked', 'txn:end', 'txn:ended'], $names)), "$name: nothing of a commit: " . implode(' ', $names));
        $this->assertSame([], $this->markers(), $name);
        $begun = [];
        $closing = [];
        foreach (self::writers($txn) as $db) {
            $begin = self::pointOf($points, 'txn:begin', $db);
            $close = self::pointOf($points, 'txn:close', $db);
            $this->assertNotNull($begin, "$name: $db begins: " . implode(' ', $names));
            $this->assertNotNull($close, "$name: the process closes $db: " . implode(' ', $names));
            $this->assertSame(['txn:begun', $db], [$points[$begin + 1][0], $points[$begin + 1][2]], "$name: the Begin write of $db is one step");
            $begun[$db] = $begin + 1; // the Begin write lies between "txn:begin" and "txn:begun"
            $closing[$db] = $close;   // the End write of the undo follows "txn:close"
        }
        $this->assertGreaterThan(1, count($begun), "$name: several databases were written");
        foreach ($before as $db => $state) {
            $this->assertFalse($this->pending($db), "$name: the process closed the journal of $db");
            $this->assertState("$name: the recording run, $db", $txn, $state, $db);
            $this->assertSame([], array_values(array_intersect(['txn-undo', 'transaction-rolled-back', 'transaction-completed'], $this->actions($db))), "$name: an undo in the process is no recovery ($db)");
        }

        $dbs = array_keys($before);
        $both = 0;
        foreach ($points as $i => $point) {
            $at = "$name: taken back, killed at #" . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]) . ' ' . ($point[2] ?? ''));
            $this->restore('before');
            $this->assertSame('', $this->child($config, self::platform($mode) . self::killer($i + 1), $body), $at);
            // What the kill left, before any other process looks
            $pending = [];
            foreach ($dbs as $db) {
                $pending[$db] = isset($begun[$db]) && $i >= $begun[$db] && $i <= $closing[$db];
                $this->assertSame($pending[$db], $this->pending($db), "$at: $db " . ($pending[$db] ? 'is pending' : 'has nothing pending') . ': ' . json_encode($this->area($db)));
                $this->assertTheStateRecordCoversWhatTheKillLeft($at, $db);
            }
            $this->assertSame([], $this->markers(), "$at: no marker");
            $both += (int)(in_array(true, $pending, true) && $i > min($closing));
            // The first sessions of another process, the databases in another order from point to point
            foreach ($i % 2 === 0 ? $dbs : array_reverse($dbs) as $db) {
                $this->assertState("$at: $db", $txn, $before[$db], $db);
                $actions = array_values(array_intersect($this->actions($db), ['transaction-rolled-back', 'transaction-completed']));
                $this->assertSame($pending[$db] ? ['transaction-rolled-back'] : [], $actions, "$at: the recovery log of $db");
            }
            $this->assertSame([], $this->markers(), "$at: no marker afterwards");
        }
        $this->assertGreaterThan(0, $both, "$name: among the points are those where one database was closed by the process and another is left to its next session");
    }

    // ------------------------------------------------------------------ backup, drop, key maintenance and restore over a killed transaction

    /** A directory outside the test directory, removed with the test's templates */
    private function outsideDir(string $what): string
    {
        return $this->templates[] = realpath(sys_get_temp_dir()) . "/nonedb_txn_{$what}_" . bin2hex(random_bytes(6));
    }

    /**
     * @test The databases of a killed transaction are settled by whatever comes first for them (§7.4): a backup(),
     * a dropDB(), a key rotation, a restore(). Killed before its commit, the transaction is undone in each of
     * them; killed after the marker was made, it is completed in each. The call then works on that state.
     */
    public function aKilledTransactionIsSettledByBackupDropKeyMaintenanceAndRestore(): void
    {
        $txn = $this->transactions()['two databases, one file each'];
        $config = $txn['config'];
        $before = $this->prepare($txn);
        $after = self::afterTransaction($before, $txn);
        $backupBefore = $this->outsideDir('backup');
        $this->db($config)->backup('ta', $backupBefore);
        \noneDB::clearStaticCache();
        $body = self::transactionCode($txn);
        $names = self::names($this->recording($config, $body));
        $new = 'a_new_secret_key_for_these_tests';
        $dir = var_export($this->testDbDir, true);
        foreach (['killed before the marker' => [array_search('txn:marker', $names, true), $before, 'transaction-rolled-back'],
            'killed before the rename of the marker, its record written' => [array_search('txn:marker-rename', $names, true), $before, 'transaction-rolled-back'],
            'killed after the marker was made' => [array_search('txn:marked', $names, true), $after, 'transaction-completed']] as $case => [$point, $model, $action]) {
            $this->restore('before');
            $this->assertSame('', $this->child($config, self::killer($point + 1), $body), $case);
            $this->assertSame([true, true], [$this->pending('ta'), $this->pending('tb')], $case);
            $this->snapshot('killed');
            $records = function (array $state): array {
                ksort($state[0]);
                return array_values($state[0]);
            };

            // backup(): of the recovered database
            $this->restore('killed');
            $target = $this->outsideDir('backup');
            $this->assertSame(count($model['ta'][0]) . 'COMPLETED', $this->child($config, '', 'echo $db->backup("ta", ' . var_export($target, true) . ')["records"];'), "$case: backup()");
            $this->assertFalse($this->pending('ta'), "$case: backup() recovered the database first");
            $this->assertContains($action, $this->actions('ta'), "$case: backup()");
            foreach (['ta', 'tb'] as $db) {
                $this->assertState("$case: after backup(), $db", $txn, $model[$db], $db);
            }
            $this->assertSame([], $this->markers(), "$case: backup()");

            // dropDB(): recovers first, then the database is gone; the other one is settled by its own session
            $this->restore('killed');
            $this->assertSame('trueCOMPLETED', $this->child($config, '', 'echo json_encode($db->dropDB("ta")["success"]);'), "$case: dropDB()");
            $area = $this->area('ta');
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: dropDB() leaves no mark and no open header: " . $area['record']);
            $this->assertSame([], $this->db($config)->find('ta', 0), "$case: dropDB()");
            $this->assertState("$case: after dropDB() of the other, tb", $txn, $model['tb'], 'tb');
            $this->assertSame([], $this->markers(), "$case: dropDB()");

            // a key rotation: settles both, then moves them
            $this->restore('killed');
            $this->assertSame('trueCOMPLETED', $this->child($config, '', 'echo json_encode(noneDB::migrateKey(' . $dir . ', ' . var_export(self::SECRET, true) . ', ' . var_export($new, true) . ')["success"]);'), "$case: migrateKey()");
            \noneDB::clearStaticCache();
            $moved = new \noneDB(['secretKey' => $new, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $config);
            foreach (['ta', 'tb'] as $db) {
                $area = Formats::transactionArea($this->testDbDir . $this->locatorOf($db, $new) . '.ndb4/LOCK');
                $this->assertSame([[], null], [$area['flags'], $area['header']], "$case: migrateKey(), $db: " . $area['record']);
                $this->assertSame($records($model[$db]), $this->plain($moved->find($db, 0)), "$case: migrateKey(), $db");
                $this->assertContains($action, array_column($moved->getRecoveryLog($db), 'action'), "$case: migrateKey(), $db");
                $this->assertTrue($moved->checkIntegrity($db)['ok'], "$case: migrateKey(), $db");
            }
            unset($moved);
            $this->assertSame([], $this->markers(), "$case: migrateKey()");

            // restore(): recovers first (the transaction is undone or completed), then makes the backup the content
            $this->restore('killed');
            $this->assertSame('"present"COMPLETED', $this->child($config, '', 'echo json_encode($db->restore(' . var_export($backupBefore, true) . ', "ta")["target"]);'), "$case: restore()");
            $this->assertContains($action, $this->actions('ta'), "$case: restore()");
            $restored = $before['ta'];
            $restored[1] = max($before['ta'][1], $model['ta'][1]); // the keys never go back (§10.3)
            $this->assertState("$case: after restore(), ta", $txn, $restored, 'ta');
            $this->assertState("$case: after restore() of the other, tb", $txn, $model['tb'], 'tb');
            $this->assertSame([], $this->markers(), "$case: restore()");
        }
    }

    /**
     * @test restore() over a transaction that can't be undone (a data file is shorter than its journal line says),
     * and over a transaction header beside a lost state record, killed at every point it passes (§10.3): until
     * CURRENT names the restored generation the database stays stopped (FORMAT_DAMAGED, and restore() again is the
     * way out); from then on it opens as restored. It never opens with what the killed transaction had written.
     */
    public function aRestoreOverATransactionThatCannotBeUndoneKilledAtAnyPointLeavesItStoppedOrRestored(): void
    {
        $all = $this->operations();
        foreach (['one file', 'shards, one of them new'] as $name) {
            $op = $all[$name];
            $before = $this->prepare($op);
            $backup = $this->outsideDir('backup');
            $this->db($op['config'])->backup(self::DB, $backup);
            \noneDB::clearStaticCache();
            $body = self::bulkCode($op['bulk']);
            $commit = array_search('txn:commit', self::names($this->recording($op['config'], $body)), true);
            $this->restore('before');
            $this->assertSame('', $this->child($op['config'], self::killer($commit + 1), $body));
            $this->assertTrue($this->pending(), $name);
            $damages = [
                'a data file shorter than its line says' => function () {
                    // (a file the transaction found, not one it made: the line of that one says 0)
                    foreach ($this->area()['lines'] as $line) {
                        if ($line[0] === 'f' && $line[2] > 0) {
                            $data = $this->dbPath(self::DB, 'gen') . "segments/{$line[1]}.jsonl";
                            file_put_contents($data, substr((string)file_get_contents($data), 0, $line[2] - 1));
                            return;
                        }
                    }
                    $this->fail('no line of a file that was there');
                },
                'a state record that is lost' => function () {
                    $lock = $this->dbPath(self::DB, 'lock');
                    file_put_contents($lock, str_repeat("\0", 128) . substr((string)file_get_contents($lock), 128));
                },
            ];
            $this->snapshot('pending');
            foreach ($damages as $damage => $apply) {
                $this->restore('pending');
                $apply();
                $this->snapshot('stopped');
                $restore = 'echo json_encode($db->restore(' . var_export($backup, true) . ', ' . var_export(self::DB, true) . ')["target"]);';
                $find = 'echo count($db->find(' . var_export(self::DB, true) . ', 0));';
                $this->assertStringStartsWith('CODE:' . \noneDB::FORMAT_DAMAGED . ':', $this->child($op['config'], '', $find), "$name, $damage: the database is stopped");
                $points = $this->recording($op['config'], $restore, '', '"damaged"COMPLETED');
                $names = self::names($points);
                $published = array_search('restore:published', $names, true);
                $this->assertNotFalse($published, implode(' ', $names));
                // The state record is written once CURRENT names the new generation: a transaction that is pending
                // still is discarded by the next session then (its generation is older); a header beside a lost
                // record keeps the database stopped until the record is written
                $opens = $damage === 'a state record that is lost' ? $published + 1 : $published;
                $count = count($before[0]);
                foreach ($points as $i => $point) {
                    $at = "$name, $damage: restore() killed at #" . ($i + 1) . ' ' . trim($point[0] . ' ' . basename((string)$point[1]));
                    $this->restore('stopped');
                    $this->assertSame('', $this->child($op['config'], self::killer($i + 1), $restore), $at);
                    $answer = $this->child($op['config'], '', $find);
                    if ($i < $opens) {
                        $this->assertStringStartsWith('CODE:' . \noneDB::FORMAT_DAMAGED . ':', $answer, "$at: stopped until the commit point");
                        $this->assertSame('"damaged"COMPLETED', $this->child($op['config'], '', $restore), "$at: restore() again");
                        $answer = $this->child($op['config'], '', $find);
                    }
                    $this->assertSame($count . 'COMPLETED', $answer, "$at: the records of the backup");
                    $area = $this->area();
                    $this->assertSame([[], null], [array_values(array_intersect($area['flags'], ['m', 'g'])), $area['header']], "$at: " . $area['record']);
                    $db = $this->db($op['config']);
                    $records = $before[0];
                    ksort($records);
                    $this->assertSame(array_values($records), $this->plain($db->find(self::DB, 0)), $at);
                    $this->assertContains('transaction-discarded', $this->actions(), $at);
                    $this->assertSame([], array_values(array_intersect($this->actions(), ['txn-undo', 'transaction-rolled-back', 'transaction-completed'])), "$at: nothing was cut on a guess");
                    $report = $db->checkIntegrity(self::DB);
                    $this->assertSame([null, false, [], []], [$report['transaction'], $report['pendingRecovery'], $report['badLines'], $report['tornTail']], $at);
                    $this->assertSame([], array_values(array_diff(array_column($report['indexMismatches'], 'index'), ['generation'])), "$at: only the generations that were replaced are left to report: " . json_encode($report['indexMismatches']));
                    $probe = $db->insert(self::DB, ['n' => 900, 'g' => 9, 'u' => 'probe', 'loc' => ['type' => 'Point', 'coordinates' => [1, 1]]]);
                    $this->assertSame(1, $probe['n'] ?? null, "$at: a write works: " . json_encode($probe));
                    $this->assertGreaterThanOrEqual($before[1], $probe['keys'][0], "$at: no key handed out before is used again");
                    unset($db);
                }
            }
        }
    }
    // ------------------------------------------------------------------ what other processes hold, again

    /**
     * @test The write buffer is flushed inside a bulkWrite() that writes nothing else (its entry matches no
     * record): a flush commits on its own and moves the generation itself (no Begin write follows that would), so
     * a process that held the database sees the flushed records
     */
    public function aFlushInsideABulkWriteThatWritesNothingElseIsSeenByAProcessThatHeldTheDatabase(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('needs pcntl');
        }
        $plain = ['shardingEnabled' => false];
        $holder = $this->db($plain);
        $holder->insert(self::DB, self::seed(3));
        $this->assertCount(3, $holder->find(self::DB, 0), 'the process holds the database');
        // another process: two records into the write buffer
        $this->inACopyOfThisProcess($this->db($plain + ['bufferEnabled' => true]), '$db->insert(' . var_export(self::DB, true) . ', ["n" => 100, "g" => 9, "u" => "b1"]); $db->insert(' . var_export(self::DB, true) . ', ["n" => 101, "g" => 9, "u" => "b2"]);');
        $this->assertFileExists($this->dbPath(self::DB, 'buffer'));
        $this->assertSame(2, $holder->checkIntegrity(self::DB)['bufferedRecords'], 'a check flushes nothing');
        // a third one: a bulkWrite() whose entry matches nothing; the buffer is flushed first
        $this->inACopyOfThisProcess($this->db($plain + ['bufferEnabled' => true]), '$db->bulkWrite(' . var_export(self::DB, true) . ', [["update", ["n" => 99999], ["set" => ["x" => 1]]]]);');
        clearstatcache();
        $this->assertSame(0, is_file($this->dbPath(self::DB, 'buffer')) ? filesize($this->dbPath(self::DB, 'buffer')) : 0, 'the flush was done');
        $this->assertFalse($this->pending());
        $this->assertSame([0, 1, 2, 100, 101], array_column($holder->find(self::DB, 0), 'n'));
    }

    /**
     * @test A process that found the database stopped by a transaction that can't be undone knows its generation.
     * A restore() of another process publishes a new one and dies before it writes the state record: the
     * transaction is pending still, under the record the first process saw. Its next session reads CURRENT again,
     * finds the transaction's generation replaced, and discards it (§7.4 step 1).
     */
    public function aProcessThatSawTheStoppedDatabaseReadsTheRestoredOne(): void
    {
        $op = $this->operations()['one file'];
        $before = $this->prepare($op);
        $backup = $this->outsideDir('backup');
        $this->db($op['config'])->backup(self::DB, $backup);
        \noneDB::clearStaticCache();
        $body = self::bulkCode($op['bulk']);
        $commit = array_search('txn:commit', self::names($this->recording($op['config'], $body)), true);
        $this->restore('before');
        $this->assertSame('', $this->child($op['config'], self::killer($commit + 1), $body));
        [, $segment, $size] = $this->area()['lines'][0];
        $data = $this->dbPath(self::DB, 'gen') . "segments/$segment.jsonl";
        file_put_contents($data, substr((string)file_get_contents($data), 0, $size - 1));
        $this->snapshot('stopped');
        $restore = 'echo json_encode($db->restore(' . var_export($backup, true) . ', ' . var_export(self::DB, true) . ')["target"]);';
        $published = array_search('restore:published', self::names($this->recording($op['config'], $restore, '', '"damaged"COMPLETED')), true);
        $this->restore('stopped');

        \noneDB::clearStaticCache();
        $seer = $this->db($op['config'] + ['cacheMemoryLimit' => 0]);
        try {
            $seer->find(self::DB, 0);
            $this->fail('the database is stopped');
        } catch (\RuntimeException $e) {
            $this->assertSame(\noneDB::FORMAT_DAMAGED, $e->getCode(), $e->getMessage());
        }
        // another process restores, and is killed right after CURRENT names the new generation
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            try {
                Testing::setFaultHook(function ($point) {
                    if ($point === 'restore:published') {
                        posix_kill(getmypid(), 9);
                    }
                });
                $seer->restore($backup, self::DB);
            } finally {
                posix_kill(getmypid(), 9);
            }
        }
        pcntl_waitpid($pid, $status);
        clearstatcache();
        $this->assertNotFalse($published);
        $this->assertTrue($this->pending(), 'the transaction is pending still: ' . json_encode($this->area()));
        $records = $before[0];
        ksort($records);
        $this->assertSame(array_values($records), $this->plain($seer->find(self::DB, 0)), 'the process that saw the old generation reads the restored one');
        $this->assertContains('transaction-discarded', array_column($seer->getRecoveryLog(self::DB), 'action'));
    }
}
