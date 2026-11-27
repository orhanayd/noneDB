<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;

/**
 * A process that dies in the middle of a rollback (docs/DURABILITY.md §4). A write that fails is rolled back: its
 * lines are cut away, and what was derived from them while they were there (a field index or a global index made
 * again from inside the write, after one of its appends) is removed. Killed at any step of that, the process must
 * not leave a derived file that describes lines which are gone: the next write may put other bytes of the same
 * length and the same end there, and the file would fit them (STORAGE_FORMAT.md §6.5: size, and the checksum of the
 * last 256 bytes) and answer for a record that says something else.
 *
 * Each scenario fails a write after it appended and after an index was made over the appended line, records its
 * steps from that first append to the end of its rollback, and kills the process at each of them (also between the
 * index and the note that it was made). What the indexes answer afterwards must be what a
 * scan of the records answers: at once (a global index is believed on the word of its lock epoch, and one made
 * inside the write says that the shard no longer holds the value the write had taken away), and after another
 * process wrote the same record again with another value of the same length (the index of a shard fits again).
 */
class RollbackKillTest extends RegressionTestCase
{
    private const DB = 'rk';

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('posix_kill') || !function_exists('proc_open')) {
            $this->markTestSkipped('needs POSIX signals and proc_open');
        }
    }

    /**
     * 15 records with a field "status" (T for key 3, which no other record has; S for the others) followed by 300
     * bytes of another field (a line that differs in its status only has the same last 256 bytes), an index on
     * status, and a compaction: the index files on disk are those of the data files that were replaced, so the first
     * lookup by status makes them again
     * @param bool $global The indexes of the shards are made first, and the global index is lost: the first lookup
     *                     by status makes the global index again
     */
    private function build(array $config, bool $global = false): void
    {
        $this->cleanTestDirectory();
        $db = $this->db($config);
        $records = [];
        for ($i = 0; $i < 15; $i++) {
            $records[] = ['i' => $i, 'status' => $i === 3 ? 'T' : 'S', 'pad' => str_repeat('p', 300)];
        }
        $this->assertSame(15, $db->insert(self::DB, $records)['n']);
        $this->assertTrue($db->createFieldIndex(self::DB, 'status')['success']);
        $this->assertTrue($db->compact(self::DB)['success']);
        if ($global) {
            $this->assertCount(14, $db->find(self::DB, ['status' => 'S']));
            $this->assertCount(14, $db->find(self::DB, ['status' => 'S']));
            unset($db);
            \noneDB::clearStaticCache();
            $this->assertFileExists($this->dbPath(self::DB, 'gfx', 'status'));
            unlink($this->dbPath(self::DB, 'gfx', 'status'));
        }
        unset($db);
        \noneDB::clearStaticCache();
    }

    /** @return array<string, array{0: array, 1: string, 2: string, 3: string}> settings, the write, its hook, the index made inside */
    public function failingWrites(): array
    {
        $db = var_export(self::DB, true);
        // A lookup by status from inside the write, after its first append (as the jsonSerialize() of a value that is
        // being written may do one), makes the index again over the appended line; the next append fails
        $readThenFail = function (int $failAt) use ($db) {
            return 'static $appends = 0;
                if ($p === "append:after" && ++$appends === 1) { $db->find(' . $db . ', ["status" => "nomatch"]); }
                if ($p === "append:after" && $appends === ' . $failAt . ') { throw new \RuntimeException("the data file cannot be written"); }';
        };
        return [
            // bulkWrite(): its journal names the index (STORAGE_FORMAT.md §4.2.1), the recovery removes it
            'a bulkWrite() the data refuses, shards' => [['shardSize' => 10], '$db->bulkWrite(' . $db . ', [
                    ["update", ["key" => 3], ["set" => ["status" => "A"]]],
                    ["update", ["status" => "nomatch"], ["set" => ["x" => 1]]],
                    ["update", ["key" => 12], ["set" => ["status" => "Q"]]],
                    ["update", ["key" => 12], ["inc" => ["status" => 1]]],
                ]);', '', 's0.status.fx'],
            'a bulkWrite() the data refuses, one file' => [['shardingEnabled' => false], '$db->bulkWrite(' . $db . ', [
                    ["update", ["key" => 3], ["set" => ["status" => "A"]]],
                    ["update", ["status" => "nomatch"], ["set" => ["x" => 1]]],
                    ["update", ["key" => 12], ["inc" => ["status" => 1]]],
                ]);', '', 'main.status.fx'],
            // update(): no journal; the rollback itself must leave nothing
            'an update() that fails at its second shard' => [['shardSize' => 10],
                '$db->update(' . $db . ', [["key" => [3, 12]], ["set" => ["status" => "A"]]]);', $readThenFail(2), 's0.status.fx'],
            'an update() that fails at its second shard, the global index made inside' => [['shardSize' => 10],
                '$db->update(' . $db . ', [["key" => [3, 12]], ["set" => ["status" => "A"]]]);', $readThenFail(2), 'status.gfx'],
            'an update() that fails after its append, one file' => [['shardingEnabled' => false],
                '$db->update(' . $db . ', [["key" => [3, 12]], ["set" => ["status" => "A"]]]);', $readThenFail(1), 'main.status.fx'],
        ];
    }

    /** Run the write in a process of its own under a fault hook ($p the point, $c its context, $db the instance) */
    private function child(array $config, string $write, string $hook): string
    {
        $script = $this->childScript('
            $db = ' . $this->childDb($config) . ';
            noneDB\Tests\Support\Testing::setFaultHook(function ($p, $c = []) use ($db) {
                ' . $hook . '
            });
            try {
                $result = ' . $write . '
                echo isset($result["error"]) ? "REFUSED" : "DONE";
            } catch (\Throwable $e) {
                echo "FAILED:" . $e->getCode();
            }
        ');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return trim($out);
    }

    /**
     * @test
     * @dataProvider failingWrites
     */
    public function aRollbackKilledAtAnyStepLeavesNoIndexOfLinesThatAreGone(array $config, string $write, string $fail, string $index): void
    {
        $global = $index === 'status.gfx';
        // The steps of the rollback: every fault point the process passes from the first one of the rollback on
        $this->build($config, $global);
        $file = sys_get_temp_dir() . '/nonedb_rollback_points_' . bin2hex(random_bytes(6)) . '.log';
        $record = 'file_put_contents(' . var_export($file, true) . ', $p . " " . basename((string)($c["file"] ?? $c["path"] ?? "")) . "\n", FILE_APPEND);';
        try {
            $output = $this->child($config, $write, $record . $fail);
            $points = array_values(array_filter(explode("\n", (string)@file_get_contents($file)), 'strlen'));
        } finally {
            @unlink($file);
        }
        $this->assertContains($output, ['REFUSED', 'FAILED:0'], 'the write fails and is rolled back');
        $first = null;
        foreach ($points as $i => $point) {
            if (strncmp($point, 'rollback:', 9) === 0) {
                $first = $i;
                break;
            }
        }
        $this->assertNotNull($first, 'the recording has a rollback: ' . implode(' | ', $points));
        $made = array_search("atomic:renaming $index", $points, true);
        $this->assertNotFalse($made, "$index was made inside the write: " . implode(' | ', $points));
        $this->assertGreaterThan(array_search('append:after ' . (isset($config['shardSize']) ? 's0' : 'main') . '.jsonl', $points, true), $made, "$index covers a line of the write");
        $this->assertLessThan($first, $made);
        $this->assertContains("rollback:derived $index", $points, 'the rollback removes it');
        $this->assertContains('rollback:truncate ' . (isset($config['shardSize']) ? 's0' : 'main') . '.jsonl', $points);

        $journaled = strncmp($write, '$db->bulkWrite', 14) === 0;
        $appended = array_search('append:after ' . (isset($config['shardSize']) ? 's0' : 'main') . '.jsonl', $points, true);
        for ($step = $appended; $step < count($points); $step++) {
            // the kill counts the points as the recording did: before the failure of the same point
            $kill = 'static $seen = 0; if (++$seen === ' . ($step + 1) . ') { posix_kill(getmypid(), 9); }' . $fail;
            foreach (['read at once' => false, 'the same record written again first' => true] as $then => $writeAgain) {
                $at = 'killed at #' . ($step + 1) . ' ' . $points[$step] . ", $then";
                $this->build($config, $global);
                $this->assertSame('', $this->child($config, $write, $kill), $at);
                clearstatcache();
                \noneDB::clearStaticCache();
                $db = $this->db($config);
                if ($writeAgain) {
                    // the lines of the failed write again, with another status of the same length: where a line was
                    // cut, the same bytes but for the status are back
                    $this->assertSame(['n' => 2], $db->update(self::DB, [['key' => [3, 12]], ['set' => ['status' => 'B']]]), $at);
                    unset($db);
                    \noneDB::clearStaticCache();
                    $db = $this->db($config);
                }
                $byStatus = $this->assertTheIndexAnswersAsTheRecords($at, $db);
                $this->assertSame($writeAgain ? [3, 12] : [], $byStatus['B'] ?? [], $at);
                if ($journaled) {
                    // all or nothing: nothing of the bulkWrite() is there
                    $this->assertSame($writeAgain ? ['S' => 13, 'B' => 2] : ['S' => 14, 'T' => 1], array_map('count', $byStatus), "$at: the bulkWrite() left nothing");
                }
            }
        }
    }

    /**
     * What a lookup by status answers through the index is what the records of a full read say. The lookups come
     * first, each in a process that holds nothing (the first use of an index is the one that believes its file), the
     * statuses of key 3 before the others.
     * @return array status => keys, by the records
     */
    private function assertTheIndexAnswersAsTheRecords(string $at, \noneDB $db): array
    {
        $config = ['shardingEnabled' => $db->getShardInfo(self::DB)['sharded'] ?? false] + ($db->getShardInfo(self::DB)['sharded'] ?? false ? ['shardSize' => 10] : []);
        unset($db);
        $looked = [];
        foreach (['T', 'B', 'A', 'S', 'Q', 'nomatch'] as $status) {
            \noneDB::clearStaticCache();
            $cold = $this->db($config);
            $keys = array_column($cold->find(self::DB, ['status' => $status]), 'key');
            sort($keys);
            $looked[$status] = [$keys, $cold->count(self::DB, ['status' => $status])];
        }
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $all = $db->find(self::DB, 0);
        $this->assertCount(15, $all, $at);
        $byStatus = [];
        foreach ($all as $found) {
            $byStatus[$found['status']][] = $found['key'];
        }
        foreach ($looked as $status => [$keys, $count]) {
            $this->assertSame($byStatus[$status] ?? [], $keys, "$at: status $status through the index is what the records say");
            $this->assertSame(count($byStatus[$status] ?? []), $count, "$at: count of status $status");
        }
        // ... and in one process, after one another
        foreach (array_keys($looked) as $status) {
            $keys = array_column($db->find(self::DB, ['status' => $status]), 'key');
            sort($keys);
            $this->assertSame($byStatus[$status] ?? [], $keys, "$at: status $status, the process has read the records");
        }
        $report = $db->checkIntegrity(self::DB);
        $this->assertTrue($report['ok'], "$at: " . json_encode($report['indexMismatches']));
        return $byStatus;
    }
}
