<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * cursor() and chunk() (v4.1 SPEC §8): the records of a query a batch at a time, no lock held while the caller runs:
 * each key at most once, records inserted after the start not returned, a record changed between batches returned as
 * it is then. Expected keys follow from the records written here.
 */
class CursorTest extends RegressionTestCase
{
    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 4]],
        ];
    }

    private function load(array $config): \noneDB
    {
        $db = $this->db($config);
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = ['i' => $i, 'even' => $i % 2 === 0, 'g' => $i % 3];
        }
        $db->insert('c', $rows);
        return $db;
    }

    private static function collect(\Generator $cursor): array
    {
        $out = [];
        foreach ($cursor as $key => $record) {
            $out[$key] = $record;
        }
        return $out;
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aCursorGivesWhatGetGives(array $config): void
    {
        $db = $this->load($config);
        $queries = [
            'all' => function () use ($db) {
                return $db->query('c');
            },
            'filtered' => function () use ($db) {
                return $db->query('c')->where(['even' => true]);
            },
            'offset and limit' => function () use ($db) {
                return $db->query('c')->where(['g' => ['$ne' => 1]])->offset(3)->limit(7);
            },
            'projected' => function () use ($db) {
                return $db->query('c')->where(['g' => 2])->select(['i']);
            },
            'sorted' => function () use ($db) {
                return $db->query('c')->sort('g')->sort('i', 'desc');
            },
            'sorted, limited' => function () use ($db) {
                return $db->query('c')->sort('i', 'desc')->offset(2)->limit(5);
            },
            'key list' => function () use ($db) {
                return $db->query('c')->where(['key' => [9, 1, 22, 99]]);
            },
            'nothing' => function () use ($db) {
                return $db->query('c')->where(['i' => -1]);
            },
        ];
        foreach ($queries as $label => $q) {
            $expected = $q()->get();
            foreach ([1, 3, 1000] as $batch) {
                $got = self::collect($q()->cursor($batch));
                $this->assertSame($expected, array_values($got), "$label, batch $batch");
                $this->assertSame(array_column($expected, 'key'), array_keys($got), "$label, batch $batch: keys");
            }
        }
        $this->assertSame([], self::collect($db->query('ghost')->cursor()));
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function writesBetweenBatchesAreSeenAsTheySay(array $config): void
    {
        $db = $this->load($config);
        $seen = [];
        foreach ($db->query('c')->where(['even' => true])->cursor(2) as $key => $record) {
            $seen[$key] = $record['i'];
            if ($key === 4) {
                // No lock is held here: this process and another one write the database
                $db->insert('c', ['i' => 100, 'even' => true]);                      // after the start: not returned
                $db->update('c', [['i' => 8], ['set' => ['i' => 80]]]);              // a later batch: its new value
                $db->delete('c', ['i' => 10]);                                       // a later batch: gone
                $db->update('c', [['i' => 0], ['set' => ['i' => 1000]]]);            // a record done: not again
                // Another process writes too, at once: the cursor holds no lock (lockTimeout 1 s: a held lock would fail it)
                $this->assertSame('done', $this->runChild('$db = ' . $this->childDb($config + ['lockTimeout' => 1]) . ';
                    $db->update("c", [["i" => 12], ["set" => ["i" => 120]]]); $db->update("c", [["i" => 3], ["set" => ["even" => true]]]); echo "done";'));
            }
        }
        // 0..24 even: 0 2 4 | then 6 8(80) 12(120) ... 10 deleted, 3 became even but its key was passed, 25 (the new record) after the start
        $this->assertSame([0 => 0, 2 => 2, 4 => 4, 6 => 6, 8 => 80, 12 => 120, 14 => 14, 16 => 16, 18 => 18, 20 => 20, 22 => 22, 24 => 24], $seen);
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aCursorCrossesItsWindows(array $config): void
    {
        // More keys than one window of the key space (4096): offset and limit carry over, nothing is read twice.
        // i % 7 == 3 below 4000: 571 records; offset 565 leaves 6 of them, then 24 from 4504 on (4000-4499 deleted)
        $db = $this->db($config + ['shardSize' => 1000]);
        $rows = [];
        for ($i = 0; $i < 9000; $i++) {
            $rows[] = ['i' => $i, 'm' => $i % 7];
        }
        $db->insert('w', $rows);
        $db->delete('w', ['i' => ['$gte' => 4000, '$lt' => 4500]]); // a gap across the window's end
        $expected = array_column($db->query('w')->where(['m' => 3])->offset(565)->limit(30)->get(), 'key');
        $this->assertSame(30, count($expected));
        $this->assertLessThan(4096, $expected[0]);
        $this->assertGreaterThan(4500, end($expected), 'the slice crosses the window and the gap');
        foreach ([1, 7, 1000] as $batch) {
            $this->assertSame($expected, array_keys(self::collect($db->query('w')->where(['m' => 3])->offset(565)->limit(30)->cursor($batch))), "batch $batch");
        }
        $all = array_keys(self::collect($db->query('w')->cursor(500)));
        $this->assertSame(8500, count($all));
        $this->assertSame($all, array_values(array_unique($all)), 'each key once');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aSortedCursorChecksEachRecordAgain(array $config): void
    {
        $db = $this->load($config);
        $seen = [];
        foreach ($db->query('c')->where(['even' => true])->sort('i', 'desc')->cursor(2) as $key => $record) {
            $seen[] = $record['i'];
            if ($key === 24) {
                $db->update('c', [['i' => 20], ['set' => ['even' => false]]]); // no match any more: skipped
                $db->delete('c', ['i' => 18]);                                  // gone: skipped
                $db->update('c', [['i' => 16], ['set' => ['i' => 160]]]);      // still a match: as it is now
            }
        }
        // The order was taken at the start (24 22 20 ... 0); 20 and 18 left, 16 changed
        $this->assertSame([24, 22, 160, 14, 12, 10, 8, 6, 4, 2, 0], $seen);

        // The builder's own filters (whereIn() ...) are checked again too. g = key % 3 (unchanged above): g 0 or 2 are
        // keys 0 2 3 5 6 8 9 11 12 14 15 17 20 21 23 24 (16 has g 1, 18 is gone), in order of i (16's i is 160)
        $seen = [];
        foreach ($db->query('c')->whereIn('g', [0, 2])->sort('i')->cursor(3) as $key => $record) {
            $seen[$key] = $record['x'] ?? '-';
            if ($key === 0) {
                $db->update('c', [['key' => 5], ['set' => ['g' => 1]]]);   // no match any more: skipped
                $db->update('c', [['key' => 8], ['set' => ['x' => 'new']]]); // still a match: as it is now
            }
        }
        $this->assertSame([0, 2, 3, 6, 8, 9, 11, 12, 14, 15, 17, 20, 21, 23, 24], array_keys($seen));
        $this->assertSame('new', $seen[8]);
    }

    /**
     * @test
     */
    public function aWindowReadsTheShardsOfItsKeysOnly(): void
    {
        // The plan node of a cursor's window: shards 0..8 of 1000 keys, 5100..5199 deleted
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 1000]);
        $rows = [];
        for ($i = 0; $i < 9000; $i++) {
            $rows[] = ['i' => $i];
        }
        $db->insert('w', $rows);
        $db->delete('w', ['i' => ['$gte' => 5100, '$lt' => 5200]]);
        \noneDB::clearStaticCache();
        $loads = Testing::get('indexStats')['loads'];
        $keys = [];
        $stats = Testing::call($db, 'withReadLock', 'w', function () use ($db, &$keys) {
            return Testing::call($db, 'scanRecords', 'w', ['keyrange', 4990, 6009], function (array $records) use (&$keys) {
                $keys = array_merge($keys, array_keys($records));
                return true;
            });
        });
        // Shards 4 (4990..4999), 5 (5000..5099, 5200..5999), 6 (6000..6009): 10 + 100 + 800 + 10 keys
        $this->assertSame(array_merge(range(4990, 5099), range(5200, 6009)), $keys);
        unset($stats['plan']);
        $this->assertSame(['segments' => 9, 'skipped' => 6, 'indexed' => 3, 'scanned' => 0, 'recordsRead' => 920], $stats);
        $this->assertSame(3, Testing::get('indexStats')['loads'] - $loads, 'the key indexes of shards 4, 5 and 6');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function chunksOfTheCursor(array $config): void
    {
        $db = $this->load($config);
        $sizes = [];
        $keys = [];
        $db->query('c')->where(['g' => 0])->chunk(3, function (array $records) use (&$sizes, &$keys) {
            $sizes[] = count($records);
            foreach ($records as $record) {
                $keys[] = $record['key'];
            }
        });
        $this->assertSame([3, 3, 3], $sizes, 'g 0: 0 3 6 ... 24, nine records');
        $this->assertSame([0, 3, 6, 9, 12, 15, 18, 21, 24], $keys);
        $calls = 0;
        $db->query('c')->chunk(4, function (array $records) use (&$calls) {
            $calls++;
            return $calls < 2 ? null : false; // false stops
        });
        $this->assertSame(2, $calls);
    }

    /**
     * @test
     */
    public function cursorsRefuseWhatTheyCantStream(): void
    {
        $db = $this->load(['shardingEnabled' => false]);
        $db->insert('other', ['x' => 1]);
        foreach ([0, -1] as $batch) {
            try {
                self::collect($db->query('c')->cursor($batch));
                $this->fail("batch $batch");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage());
            }
        }
        foreach ([
            'groupBy' => function () use ($db) {
                return $db->query('c')->groupBy('g')->cursor();
            },
            'join' => function () use ($db) {
                return $db->query('c')->join('other', 'i', 'x')->cursor();
            },
            'spatial' => function () use ($db) {
                return $db->query('c')->withinBBox('loc', 0, 0, 1, 1)->cursor();
            },
        ] as $label => $cursor) {
            try {
                self::collect($cursor());
                $this->fail($label);
            } catch (\LogicException $e) {
                $this->assertStringStartsWith('noneDB: ', $e->getMessage(), $label);
            }
        }
        try {
            $db->query('c')->chunk(0, function () {
            });
            $this->fail('chunk 0');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('noneDB: ', $e->getMessage());
        }
    }
}
