<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * docs/ARCHITECTURE.md "Memory", "Tails": an index held in memory follows the data by replaying the lines written after
 * what it covers. Removing k keys from a bucket of n keys in one replay costs n + k, never k × n: a delete of many
 * records that share one value of an indexed field (a TTL purge of records that expire together) is as fast as one
 * of records whose values all differ.
 *
 * Every answer is compared with a model of the records kept by the test (key => record): the keys of each value
 * (`getKeysFromFieldIndex()`, `find()`) in this process and in a new one, and the buckets of every checkpointed
 * `.fx` file (read with the test's own codec, `Formats::readFieldIndexFile()`) with the model's
 * (`Formats::bucketsOf()`, STORAGE_FORMAT.md §6.5.1: a bucket of one key is the key itself). The cost is the
 * test-build counter `bucketMoves`: the keys of bucket lists looked at while keys were removed from them.
 * The instances have room whatever the runner holds (`cacheMemoryLimit` 0).
 */
class FieldIndexBucketRemovalTest extends RegressionTestCase
{
    private const N = 5000;

    private const FIELDS = ['g', 'h', 'p.q'];

    /** key => record, what the database must hold */
    private $model = [];

    public static function layouts(): array
    {
        return [
            // no compaction by the writes (it builds the indexes again): the lines are replayed
            'one file' => [['shardingEnabled' => false, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 0.95], null],
            'shards' => [['shardingEnabled' => true, 'shardSize' => 2000, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 0.95], 2000],
        ];
    }

    /**
     * g: one value in most records (one large bucket), a few integers, values of one record, missing in some; h:
     * seven buckets of about the same size; p.q (a path): two large buckets
     */
    private static function record(int $i): array
    {
        $record = ['n' => $i, 'h' => $i % 7, 'p' => ['q' => $i % 2 === 0 ? 'same' : 'odd']];
        if ($i % 50 !== 0) {
            $record['g'] = $i % 25 === 0 ? 'u' . $i : ($i % 5 === 0 ? $i % 3 : 'same');
        }
        return $record;
    }

    /** The records of the bulk write: the first three of one value, the others of the moved records; 75 KB of data */
    private static function inserted(int $i): array
    {
        return ['n' => $i, 'g' => $i < 3 ? 'trio' : 'moved', 'h' => 100, 'p' => ['q' => 'other'], 'pad' => str_repeat('x', 1500)];
    }

    private function prepared(array $config): \noneDB
    {
        $db = $this->db($config);
        for ($start = 0; $start < self::N; $start += 1000) {
            $rows = [];
            for ($i = $start; $i < $start + 1000; $i++) {
                $rows[] = self::record($i);
                $this->model[$i] = self::record($i);
            }
            $this->assertSame(1000, $db->insert('t', $rows)['n']);
        }
        foreach (self::FIELDS as $field) {
            $this->assertTrue($db->createFieldIndex('t', $field)['success']);
        }
        $this->assertKeysAreTheModels($db, 'created');
        return $db;
    }

    /** value => sorted keys of the model, per field (the values the records hold now, and those they held before) */
    private function expected(array $extra): array
    {
        $expected = [];
        foreach (self::FIELDS as $field) {
            $values = [];
            foreach ($this->model as $key => $record) {
                $value = Formats::fieldValue($record, $field, $has);
                if ($has && (is_scalar($value) || $value === null)) {
                    $values[json_encode($value)][] = $key;
                }
            }
            foreach ($extra as $value) {
                $values[json_encode($value)] = $values[json_encode($value)] ?? [];
            }
            foreach ($values as $value => $keys) {
                sort($keys);
                $expected[$field][$value] = $keys;
            }
        }
        return $expected;
    }

    private function assertKeysAreTheModels(\noneDB $db, string $when, array $extra = []): void
    {
        foreach ($this->expected($extra) as $field => $values) {
            foreach ($values as $value => $keys) {
                $this->assertSame($keys, $db->getKeysFromFieldIndex('t', $field, json_decode((string)$value, true)), "$when: $field = $value");
            }
        }
        $same = $this->expected([])['g']['"same"'];
        $this->assertSame($same, array_column($db->find('t', ['g' => 'same']), 'key'), "$when: find by g");
        $this->assertSame(count($this->model), $db->count('t'), "$when: count");
    }

    /** The keys of each value in a new process, compared with the model */
    private function assertANewProcessFindsTheModels(array $config, string $when, array $extra = []): void
    {
        $expected = $this->expected($extra);
        $pairs = [];
        foreach ($expected as $field => $values) {
            foreach ($values as $value => $unused) {
                $pairs[] = [$field, json_decode((string)$value, true)];
            }
        }
        $out = $this->runChild('$db = ' . $this->childDb($config) . ';
            $found = [];
            foreach (json_decode($argv[1], true) as [$field, $value]) {
                $found[$field][json_encode($value)] = $db->getKeysFromFieldIndex("t", $field, $value);
            }
            echo json_encode($found);', [json_encode($pairs)]);
        $this->assertSame($expected, json_decode($out, true), "$when: a new process ($out)");
    }

    /** Every .fx file that covers the whole data of its segment holds the model's buckets of that segment */
    private function assertCheckpointsAreTheModels(?int $shardSize, string $when): int
    {
        clearstatcache();
        $segments = $shardSize === null ? [null] : range(0, intdiv(max(array_keys($this->model)), $shardSize));
        $current = 0;
        foreach ($segments as $shard) {
            $records = [];
            foreach ($this->model as $key => $record) {
                if ($shard === null || intdiv($key, $shardSize) === $shard) {
                    $records[$key] = $record;
                }
            }
            foreach (self::FIELDS as $field) {
                $path = $this->dbPath('t', 'fx', $field, $shard);
                if (!is_file($path)) {
                    continue;
                }
                [$header, $map] = Formats::readFieldIndexFile($path);
                if ($header['s'] !== filesize($this->dbPath('t', 'data', $shard))) {
                    continue;
                }
                $current++;
                $buckets = [];
                foreach (Formats::bucketsOf($records, $field) as $bucket => $keys) {
                    $buckets[$bucket] = count($keys) === 1 ? $keys[0] : $keys;
                }
                ksort($map, SORT_STRING);
                $this->assertSame($buckets, $map, "$when: $field of segment " . json_encode($shard));
            }
        }
        return $current;
    }

    private function moves(): int
    {
        return Testing::get('indexStats')['bucketMoves'];
    }

    /** The keys of bucket lists a replay may look at to take in $lines lines: each list once, each line once */
    private function bound(int $lines): int
    {
        return count(self::FIELDS) * (count($this->model) + $lines);
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function deletesAndUpdatesOverALargeBucketCostWhatTheyTouch(array $config, ?int $shardSize): void
    {
        $db = $this->prepared($config);

        // Most keys of the large bucket of g (and of the buckets of h and p.q) deleted in one write
        $deleted = [];
        foreach ($this->model as $key => $record) {
            if (($record['g'] ?? null) === 'same' && count($deleted) < 3000) {
                $deleted[] = $key;
            }
        }
        $before = $this->moves();
        $bound = $this->bound(3000);
        $this->assertSame(3000, $db->delete('t', ['key' => $deleted])['n']);
        foreach ($deleted as $key) {
            unset($this->model[$key]);
        }
        $this->assertKeysAreTheModels($db, 'after the delete');
        $this->assertLessThanOrEqual($bound, $this->moves() - $before, 'the delete: linear in the keys it touched, not keys × bucket size');

        // Keys moved out of the large buckets by an update (g: same → moved, h: its value + 100)
        $moved = [];
        foreach ($this->model as $key => $record) {
            if (($record['g'] ?? null) === 'same' && count($moved) < 400) {
                $moved[] = $key;
            }
        }
        $before = $this->moves();
        $this->assertSame(400, $db->update('t', [['key' => $moved], ['set' => ['g' => 'moved', 'h' => 100, 'p.q' => 'other']]])['n']);
        foreach ($moved as $key) {
            $this->model[$key]['g'] = 'moved';
            $this->model[$key]['h'] = 100;
            $this->model[$key]['p']['q'] = 'other';
        }
        $this->assertKeysAreTheModels($db, 'after the update');
        $this->assertLessThanOrEqual($this->bound(400), $this->moves() - $before, 'the update: linear');

        // One write that moves keys out of a bucket and back, deletes, inserts, and fills an emptied bucket again
        $back = array_slice($moved, 0, 200);
        $gone = array_slice($moved, 200, 100);
        $ints = [];
        foreach ($this->model as $key => $record) {
            if (is_int($record['g'] ?? null) && count($ints) < 30) {
                $ints[] = $key;
            }
        }
        $before = $this->moves();
        $bound = $this->bound(1000);
        $result = $db->bulkWrite('t', [
            ['update', ['key' => $back], ['set' => ['g' => 'x']]],
            ['update', ['key' => $back], ['set' => ['g' => 'same']]],
            ['delete', ['key' => $gone]],
            ['update', ['key' => $ints], ['set' => ['g' => 'same']]],
            ['insert', array_map(function ($i) {
                return self::inserted($i);
            }, range(0, 49))],
            ['update', ['key' => array_slice($moved, 300)], ['unset' => ['g']]],
            ['delete', ['g' => 'trio', 'n' => ['$lt' => 2]]], // a bucket of three keys keeps one
        ]);
        $this->assertArrayNotHasKey('error', $result);
        $inserted = $result['results'][4]['keys'];
        $this->assertCount(50, $inserted);
        foreach ($back as $key) {
            $this->model[$key]['g'] = 'same';
        }
        foreach ($gone as $key) {
            unset($this->model[$key]);
        }
        foreach ($ints as $key) {
            $this->model[$key]['g'] = 'same';
        }
        foreach ($inserted as $i => $key) {
            $this->model[$key] = self::inserted($i);
        }
        foreach (array_slice($moved, 300) as $key) {
            unset($this->model[$key]['g']);
        }
        unset($this->model[$inserted[0]], $this->model[$inserted[1]]);
        $this->assertKeysAreTheModels($db, 'after the bulk write', ['x', 0, 1, 2]);
        $this->assertLessThanOrEqual($bound, $this->moves() - $before, 'the bulk write: linear');

        $this->assertSame([$inserted[2]], $db->getKeysFromFieldIndex('t', 'g', 'trio'));
        $this->assertGreaterThan(0, $this->assertCheckpointsAreTheModels($shardSize, 'after the writes'), 'the writer checkpoints the indexes it holds past 64 KiB of new data');

        $this->assertANewProcessFindsTheModels($config, 'after the writes', ['x']);
        \noneDB::clearStaticCache();
        $this->assertKeysAreTheModels($this->db($config), 'a new instance', ['x']);

        $this->assertTrue($db->compact('t')['success']);
        \noneDB::clearStaticCache();
        $this->assertKeysAreTheModels($this->db($config), 'after compaction', ['x']);
        $this->assertGreaterThan(0, $this->assertCheckpointsAreTheModels($shardSize, 'after compaction'), 'compaction writes the indexes of the data it wrote');
    }

    /**
     * @test The lines of a process that never read the index are replayed at once by the next reader: its replay
     * costs what the lines touch, the checkpoint it writes holds the model's buckets, a new process reads them
     * @dataProvider layouts
     */
    public function aReaderReplaysTheLinesOfAWriterThatNeverReadTheIndex(array $config, ?int $shardSize): void
    {
        $this->prepared($config);
        \noneDB::clearStaticCache();
        $writer = $this->db($config);
        $keys = array_keys($this->model);
        $deleted = array_values(array_filter($keys, function ($key) {
            return $key % 4 !== 3;
        }));
        $bound = $this->bound(count($deleted) + 2 * (count($keys) - count($deleted))); // the lines the writer appends
        $this->assertSame(count($deleted), $writer->delete('t', ['key' => $deleted])['n']);
        foreach ($deleted as $key) {
            unset($this->model[$key]);
        }
        $left = array_keys($this->model);
        $this->assertSame(count($left), $writer->update('t', [['key' => $left], ['set' => ['g' => 'later', 'p.q' => 'odd']]])['n']);
        $this->assertSame(count($left), $writer->update('t', [['key' => $left], ['set' => ['g' => 'same']]])['n']);
        foreach ($left as $key) {
            $this->model[$key]['g'] = 'same';
            $this->model[$key]['p']['q'] = 'odd';
        }
        $this->assertSame(0, $this->assertCheckpointsAreTheModels($shardSize, 'precondition'), 'precondition: no .fx file covers the writes yet');

        \noneDB::clearStaticCache();
        $reader = $this->db($config);
        $before = $this->moves();
        $this->assertKeysAreTheModels($reader, 'a new instance', ['later', 0, 1, 2]);
        $this->assertLessThanOrEqual($bound, $this->moves() - $before, 'one replay of every line: linear');
        $this->assertGreaterThan(0, $this->assertCheckpointsAreTheModels($shardSize, 'checkpointed by the reader'), 'the reader checkpoints the long tail it replayed');
        $this->assertANewProcessFindsTheModels($config, 'a new process', ['later', 0, 1, 2]);
    }

    /**
     * @test A TTL purge of records that expire together (one value of the TTL field: one bucket) deletes them in
     * one pass over the bucket
     * @dataProvider layouts
     */
    public function aPurgeOfRecordsThatExpireTogetherCostsWhatItDeletes(array $config, ?int $shardSize): void
    {
        $db = $this->db($config);
        $past = time() - 3600;
        $future = time() + 86400;
        for ($start = 0; $start < self::N; $start += 1000) {
            $rows = [];
            for ($i = $start; $i < $start + 1000; $i++) {
                $rows[] = ['n' => $i, 'exp' => $i % 5 === 4 ? $future : $past];
                if ($i % 5 === 4) {
                    $this->model[$i] = ['n' => $i, 'exp' => $future];
                }
            }
            $this->assertSame(1000, $db->insert('t', $rows)['n']);
        }
        $this->assertSame(['ok' => true], $db->setRules('t', ['ttl' => ['field' => 'exp', 'seconds' => 0]]));
        $this->assertSame([], $db->getKeysFromFieldIndex('t', 'exp', time() - 7200), 'the index of the TTL field is held');
        $before = $this->moves();
        $db->purgeExpired('t');
        $this->assertSame(count($this->model), $db->count('t'));
        $this->assertSame([], $db->getKeysFromFieldIndex('t', 'exp', $past));
        $this->assertLessThanOrEqual(2 * self::N, $this->moves() - $before, 'the purge and the replay of its lines: linear (one index: its keys and the lines)');
        $this->assertSame(array_keys($this->model), $db->getKeysFromFieldIndex('t', 'exp', $future));
        \noneDB::clearStaticCache();
        $this->assertSame([], $this->db($config)->getKeysFromFieldIndex('t', 'exp', $past), 'a new instance');
        $this->assertSame(array_keys($this->model), $this->db($config)->getKeysFromFieldIndex('t', 'exp', $future), 'a new instance');
    }

    /**
     * @test A bucket a replay empties leaves the sorted views of the buckets a range query keeps (§6.5.1 "kept
     * decoded"): a TTL purge after it walks the numbers that are there
     */
    public function aBucketEmptiedByAReplayLeavesTheRangeViews(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 0.95];
        $db = $this->db($config);
        $future = time() + 86400;
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = ['n' => $i, 'exp' => $i < 5 ? 1000 : ($i < 10 ? 2000 : $future)];
        }
        $this->assertSame(40, $db->insert('t', $rows)['n']);
        $this->assertTrue($db->createFieldIndex('t', 'exp')['success']);
        $this->assertSame(range(0, 9), array_column($db->find('t', ['exp' => ['$lte' => 5000]]), 'key'), 'a range query: the views are made');
        $this->assertSame(5, $db->delete('t', ['key' => range(0, 4)])['n']); // every key of the bucket of 1000
        $this->assertSame(range(5, 9), array_column($db->find('t', ['exp' => ['$lte' => 5000]]), 'key'), 'the replay empties the bucket of 1000');
        $this->assertSame(['ok' => true], $db->setRules('t', ['ttl' => ['field' => 'exp', 'seconds' => 0]]));
        $db->purgeExpired('t');
        $this->assertSame(range(10, 39), array_column($db->find('t', []), 'key'), 'the purge deletes the records of 2000');
        $this->assertSame([], $db->getKeysFromFieldIndex('t', 'exp', 1000));
        $this->assertSame([], $db->getKeysFromFieldIndex('t', 'exp', 2000));
    }

    /**
     * @test A bucket a replay empties changes the shard's bucket ids: when its .fx is checkpointed, the shard's filter
     * in the global index is made again from the ids it holds (docs/STORAGE_FORMAT.md §6.5.2)
     */
    public function aBucketEmptiedByAReplayReplacesTheShardsFilter(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 2000, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 0.95];
        $db = $this->db($config);
        for ($start = 0; $start < 4100; $start += 1000) {
            $rows = [];
            for ($i = $start; $i < min(4100, $start + 1000); $i++) {
                $rows[] = ['n' => $i, 'g' => $i < 3 ? 'gone' : ($i % 2 === 0 ? 'even' : 'odd')];
                $this->model[$i] = end($rows);
            }
            $db->insert('t', $rows);
        }
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $this->assertSame([0, 1, 2], $db->getKeysFromFieldIndex('t', 'g', 'gone'));
        $this->assertSame(array_keys(array_filter($this->model, function ($record) {
            return $record['g'] === 'even';
        })), array_column($db->find('t', ['g' => 'even']), 'key'), 'the global index is made');
        $result = $db->bulkWrite('t', [
            ['delete', ['key' => [0, 1, 2]]],
            ['update', ['key' => range(3, 999)], ['set' => ['pad' => str_repeat('y', 100)]]], // 64 KiB more in shard 0
        ]);
        $this->assertArrayNotHasKey('error', $result);
        unset($this->model[0], $this->model[1], $this->model[2]);
        $this->assertSame([], $db->getKeysFromFieldIndex('t', 'g', 'gone'));
        clearstatcache();
        [$fx] = Formats::readFieldIndexFile($this->dbPath('t', 'fx', 'g', 0));
        $this->assertSame(filesize($this->dbPath('t', 'data', 0)), $fx['s'], 'precondition: the writer checkpointed the .fx of shard 0');
        $shard0 = array_filter($this->model, function ($key) {
            return $key < 2000;
        }, ARRAY_FILTER_USE_KEY);
        [$header, $filters] = Formats::readGlobalFieldFile($this->dbPath('t', 'gfx', 'g'));
        $this->assertSame(Formats::shardFilterOfIds(array_keys(Formats::bucketsOf($shard0, 'g')), $header['bits']), $filters[0], 'the filter of the ids shard 0 holds');
        $this->assertFalse(Formats::filterMayHold($filters[0], 'gone'));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §6.5.2: a shard's filter in the global index is kept, and its entry moved on, only
     * while the shard's bucket ids are unchanged since the entry's checkpoint (`idsAt`). A bucket that one replay empties
     * and fills again had other ids at a byte in between: when another process checkpointed the shard at that byte (its
     * filter without the bucket), this process must not keep that filter. Found by a review of the one-pass removal
     * (the keys of a list are only noted, so the list never looked empty during the replay)
     */
    public function aBucketEmptiedAndFilledAgainInOneReplayKeepsNoFilterWithoutIt(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 2000, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 0.95];
        $db = $this->db($config);
        for ($start = 0; $start < 4100; $start += 1000) {
            $rows = [];
            for ($i = $start; $i < min(4100, $start + 1000); $i++) {
                $rows[] = ['n' => $i, 'g' => $i < 2 ? 'A' : ($i % 2 === 0 ? 'even' : 'odd')];
            }
            $db->insert('t', $rows);
        }
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $db->find('t', ['g' => 'even']);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $db->find('t', ['g' => ['$gte' => 'A']]); // this process holds the index of shard 0 whole: A = [0, 1]
        $this->assertSame([0, 1], array_column($db->find('t', ['g' => 'A']), 'key'));
        // Another process empties A (0 and 1 to an existing bucket) and checkpoints shard 0: its filter lacks A
        $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->find("t", ["g" => ["\$gte" => "A"]]);
            $db->find("t", ["g" => ["\$gte" => "A"]]);
            $db->bulkWrite("t", [["update", ["key" => [0, 1]], ["set" => ["g" => "even"]]],
                ["update", ["key" => range(3, 999)], ["set" => ["pad" => str_repeat("y", 100)]]]]);');
        // ... and puts 0 back in A (a short tail: no checkpoint)
        $this->runChild('$db = ' . $this->childDb($config) . '; $db->update("t", [["key" => [0]], ["set" => ["g" => "A"]]]);');
        // This process replays all of it at once (A: [0, 1], then nothing, then [0]) and checkpoints shard 0
        $db->update('t', [['key' => range(3, 999)], ['set' => ['pad2' => str_repeat('z', 100)]]]);
        $this->assertSame([0], array_column($db->find('t', ['g' => 'A']), 'key'), 'this process');
        $out = $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode(array_column($db->find("t", ["g" => "A"]), "key"));');
        $this->assertSame([0], json_decode($out, true), 'a new process');
        $report = $db->checkIntegrity('t');
        $this->assertTrue($report['ok'], json_encode($report['indexMismatches'] ?? null));
    }
}
