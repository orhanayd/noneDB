<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * docs/ARCHITECTURE.md "Tails": the data lines written after what an index file or a global entry covers (the tail
 * of a segment) are taken in once.
 *
 *  - The rows decoded last are kept per data file as one range (`SecondaryFiles::segmentTail()`): a line is decoded
 *    once for everyone who follows the data.
 *  - Each structure that follows the lines takes a line in once: the bucket ids of the lines after a global entry
 *    (`SecondaryFiles::tailHolds()`), the newest value of each key for a lookup by pages (`FieldIndex::pointKeys()`),
 *    an index held whole (it replays).
 *
 * So a lookup after a write, and a write under a unique rule, look at what the last write added: their cost does not
 * grow with the lines written since the last checkpoint.
 *
 * The counters are those of the test build (`tailLines`: lines decoded for a tail, `tailRows`: rows of a tail a
 * structure looked at). Answers are compared with a model of the records (value => key), the kept rows with the
 * test's own reading of the data file (`Formats::linesOfData()`). The instances have room whatever the runner holds
 * (`cacheMemoryLimit` 0): what a process keeps is what is counted here.
 */
class TailParseTest extends RegressionTestCase
{
    /** layout and size of the databases: [configuration, records at the start, padding of the values] */
    public static function regimes(): array
    {
        return [
            // index files of at most 64 KiB are loaded whole and follow the data by replaying its new lines
            'shards, index files held whole' => [['shardingEnabled' => true, 'shardSize' => 50, 'cacheMemoryLimit' => 0], 120, 0],
            // larger ones are read by pages; the last shard is nearly full, so its file is one of them
            'shards, index files read by pages' => [['shardingEnabled' => true, 'shardSize' => 700, 'cacheMemoryLimit' => 0], 2050, 90],
            'one file, index file read by pages' => [['shardingEnabled' => false, 'cacheMemoryLimit' => 0], 2050, 90],
            'one file, index file held whole' => [['shardingEnabled' => false, 'cacheMemoryLimit' => 0], 120, 0],
        ];
    }

    private static function value(int $i, int $pad): string
    {
        return 'u' . $i . str_repeat('-', $pad);
    }

    /** [lines decoded for a tail, rows of a tail looked at] so far */
    private function stats(): array
    {
        $stats = Testing::get('indexStats');
        return [$stats['tailLines'], $stats['tailRows']];
    }

    /** A database with a field index on u, its index files written, and a process that has done its first operation */
    private function prepared(array $config, int $records, int $pad, bool $unique): \noneDB
    {
        $db = $this->db($config);
        for ($start = 0; $start < $records; $start += 500) {
            $db->insert('t', array_map(function ($i) use ($pad) {
                return ['u' => self::value($i, $pad), 'n' => $i];
            }, range($start, min($records, $start + 500) - 1)));
        }
        if ($unique) {
            $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['u']]));
        } else {
            $this->assertTrue($db->createFieldIndex('t', 'u')['success']);
        }
        clearstatcache();
        if ($pad > 0) {
            $last = $config['shardingEnabled'] ? intdiv($records - 1, $config['shardSize']) : null;
            $this->assertGreaterThan(65536, filesize($this->dbPath('t', 'fx', 'u', $last)), 'precondition: the index file of the segment that is written is read by pages');
        }
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertCount(1, $db->find('t', ['key' => 0])); // the process's first operation
        return $db;
    }

    /**
     * The structures that take the lines of a segment in, each once: the pages' tail and (once the pages are given up
     * for it) the index held whole; in a sharded database also the set of the lines after the shard's global entry
     */
    private static function structures(array $config): int
    {
        return $config['shardingEnabled'] ? 3 : 2;
    }

    /**
     * @test Inserts under a unique rule: every insert looks for its value. The line the insert before it wrote is
     * decoded once and looked at once per structure, however many lines there are since the checkpoint; and what the
     * lines hold decides: a value a line holds is refused, one a line took away is free again.
     * @dataProvider regimes
     */
    public function aUniqueInsertLooksAtTheLinesWrittenSinceTheLastOne(array $config, int $records, int $pad): void
    {
        $db = $this->prepared($config, $records, $pad, true);
        $model = []; // value => key, of the records written here
        $next = $records;
        $writes = 30;
        $start = $this->stats();
        $deltas = [];
        for ($i = 0; $i < $writes; $i++) {
            $before = $this->stats();
            $value = self::value(100000 + $i, $pad);
            $this->assertSame(['n' => 1, 'keys' => [$next]], $db->insert('t', ['u' => $value, 'n' => -$i]), "insert $i");
            $model[$value] = $next++;
            $after = $this->stats();
            $deltas[] = [$after[0] - $before[0], $after[1] - $before[1]];
        }
        $total = [$this->stats()[0] - $start[0], $this->stats()[1] - $start[1]];
        $seen = json_encode($deltas);
        $this->assertSame($writes - 1, $total[0], "each insert decodes the line of the one before it, once: $seen");
        $this->assertGreaterThanOrEqual($total[0], $total[1], "a decoded line is looked at: $seen");
        $this->assertLessThanOrEqual(self::structures($config) * $writes, $total[1], "once by each structure that follows the lines: $seen");
        foreach (array_slice($deltas, 1) as $delta) {
            $this->assertSame(1, $delta[0], $seen);
            $this->assertLessThanOrEqual(2, $delta[1], "the set or the pages' tail, and the index: $seen");
        }

        // What the lines hold decides
        $held = self::value(100005, $pad);
        $this->assertLessThanOrEqual(100, strlen(json_encode($held)), 'the message shows the whole value (SPEC §9.1: cut to 100 bytes of its JSON)');
        $this->assertSame(['n' => 0, 'error' => "unique: 'u' already holds \"$held\""], $db->insert('t', ['u' => $held]), 'a value a line of the tail holds');
        $this->assertSame(0, $db->insert('t', ['u' => self::value(7, $pad)])['n'], 'a value the index file holds');
        $this->assertSame(['n' => 1], $db->delete('t', ['key' => $model[$held]]));
        unset($model[$held]);
        $this->assertSame(['n' => 1, 'keys' => [$next]], $db->insert('t', ['u' => $held]), 'free again after its record was deleted');
        $model[$held] = $next++;
        $moved = self::value(100006, $pad);
        $other = self::value(200000, $pad);
        $this->assertSame(['n' => 1], $db->update('t', [['key' => $model[$moved]], ['set' => ['u' => $other]]]));
        $model[$other] = $model[$moved];
        unset($model[$moved]);
        $this->assertSame(0, $db->insert('t', ['u' => $other])['n'], 'the value the record moved to');
        $this->assertSame(['n' => 1, 'keys' => [$next]], $db->insert('t', ['u' => $moved]), 'the value it moved away from');
        $model[$moved] = $next++;
        // a record of the index file's part that moves, and the value it leaves
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 3], ['set' => ['u' => self::value(200001, $pad)]]]));
        $this->assertSame(0, $db->insert('t', ['u' => self::value(200001, $pad)])['n']);
        $this->assertSame(['n' => 1, 'keys' => [$next]], $db->insert('t', ['u' => self::value(3, $pad)]));
        $model[self::value(3, $pad)] = $next++;
        $model[self::value(200001, $pad)] = 3;

        foreach ([$db, null] as $instance) {
            if ($instance === null) {
                \noneDB::clearStaticCache();
                $instance = $this->db($config);
            }
            foreach ($model as $value => $key) {
                $this->assertSame([$key], array_column($instance->find('t', ['u' => $value]), 'key'));
            }
            $this->assertSame([], $instance->find('t', ['u' => self::value(999999, $pad)]));
        }
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /**
     * @test Lookups between writes, without a rule: the lookups after a write decode the line that write added, once
     * @dataProvider regimes
     */
    public function aLookupAfterAWriteLooksAtTheNewLinesOnly(array $config, int $records, int $pad): void
    {
        $db = $this->prepared($config, $records, $pad, false);
        $start = $this->stats();
        $deltas = [];
        $writes = 30;
        $moved = [];
        for ($i = 0; $i < $writes; $i++) {
            $before = $this->stats();
            // a write into one of the segments, then lookups: the value just written, the one it replaced, another
            $key = ($i * 37) % $records;
            $value = self::value(300000 + $i, $pad);
            $this->assertSame(['n' => 1], $db->update('t', [['key' => $key], ['set' => ['u' => $value]]]), "update $i");
            $moved[$key] = $value;
            $this->assertSame([$key], array_column($db->find('t', ['u' => $value]), 'key'), "the value written by update $i");
            $this->assertSame([], $db->find('t', ['u' => self::value($key, $pad)]), "the value update $i took away");
            $untouched = ($key + 1) % $records;
            $this->assertArrayNotHasKey($untouched, $moved);
            $this->assertSame([$untouched], array_column($db->find('t', ['u' => self::value($untouched, $pad)]), 'key'));
            $after = $this->stats();
            $deltas[] = [$after[0] - $before[0], $after[1] - $before[1]];
        }
        $total = [$this->stats()[0] - $start[0], $this->stats()[1] - $start[1]];
        $seen = json_encode($deltas);
        $this->assertSame($writes, $total[0], "the line of each update is decoded once: $seen");
        $this->assertGreaterThanOrEqual($total[0], $total[1], "a decoded line is looked at: $seen");
        $this->assertLessThanOrEqual(self::structures($config) * $writes, $total[1], "once by each structure that follows the lines: $seen");
        foreach ($deltas as $delta) {
            $this->assertSame(1, $delta[0], $seen);
        }
        foreach (array_slice($deltas, -10) as $delta) {
            $this->assertLessThanOrEqual(2, $delta[1], "the set or the pages' tail, and the index: $seen");
        }
        \noneDB::clearStaticCache();
        $cold = $this->db($config);
        foreach ($moved as $key => $value) {
            $this->assertSame([$key], array_column($cold->find('t', ['u' => $value]), 'key'));
            $this->assertSame([], $cold->find('t', ['u' => self::value($key, $pad)]));
        }
    }

    /**
     * @test The structures that follow a tail are right after every kind of write, in every order: random inserts,
     * updates to new and to old values, deletes, a write that is rolled back, a process that starts cold, another
     * instance that writes; after each step lookups of values that are held, were held, and never were, against the
     * model
     * @dataProvider regimes
     */
    public function tailsFollowEveryWrite(array $config, int $records, int $pad): void
    {
        $db = $this->prepared($config, $records, $pad, true);
        $model = []; // value => key
        $live = []; // key => value
        for ($i = 0; $i < $records; $i++) {
            $model[self::value($i, $pad)] = $i;
            $live[$i] = self::value($i, $pad);
        }
        $next = $records;
        $gone = []; // values that no record holds now
        $fresh = 500000;
        mt_srand(20261127 + $records + $pad + (int)$config['shardingEnabled']);
        $other = $this->db($config);
        for ($step = 0; $step < 90; $step++) {
            $roll = mt_rand(0, 99);
            $who = mt_rand(0, 5) === 0 ? $other : $db;
            $keys = array_keys($live);
            $key = $keys[mt_rand(0, count($keys) - 1)];
            if ($roll < 30) {
                $value = self::value($fresh++, $pad);
                $this->assertSame(['n' => 1, 'keys' => [$next]], $who->insert('t', ['u' => $value, 'n' => $step]), "step $step");
                $model[$value] = $next;
                $live[$next++] = $value;
            } elseif ($roll < 50) {
                // to a value nobody holds: a new one, or one that was held before
                $value = $gone !== [] && mt_rand(0, 1) === 1 ? array_pop($gone) : self::value($fresh++, $pad);
                $this->assertSame(['n' => 1], $who->update('t', [['key' => $key], ['set' => ['u' => $value]]]), "step $step");
                $gone[] = $live[$key];
                unset($model[$live[$key]]);
                $model[$value] = $key;
                $live[$key] = $value;
            } elseif ($roll < 62) {
                $this->assertSame(['n' => 1], $who->delete('t', ['key' => $key]), "step $step");
                $gone[] = $live[$key];
                unset($model[$live[$key]], $live[$key]);
            } elseif ($roll < 72) {
                // refused: a value another record holds (by an insert, by an update); nothing is written
                $taken = $live[$keys[mt_rand(0, count($keys) - 1)]];
                $this->assertSame(0, $who->insert('t', ['u' => $taken])['n'], "step $step");
                if ($model[$taken] !== $key) {
                    $this->assertSame(0, $who->update('t', [['key' => $key], ['set' => ['u' => $taken]]])['n'], "step $step");
                }
            } elseif ($roll < 82) {
                // rolled back: a bulk write whose second operation is refused takes its first one back
                $value = self::value($fresh++, $pad);
                $taken = $live[$keys[mt_rand(0, count($keys) - 1)]];
                $answer = $who->bulkWrite('t', [['insert', ['u' => $value]], ['insert', ['u' => $taken]]]);
                $this->assertArrayHasKey('error', $answer, "step $step");
                $gone[] = $value; // never held: it must not be found, and it is free
                if ($config['shardingEnabled']) {
                    $next++; // a sharded database reserves its keys first: the key of the insert taken back stays used
                }
            } elseif ($roll < 90) {
                \noneDB::clearStaticCache();
                $db = $this->db($config);
                $other = $this->db($config);
                $who = $db;
            }
            // lookups: held values (the newest ones and old ones), values that are gone, one that never was
            $ask = array_merge(array_slice(array_keys($model), -4), [self::value(mt_rand(0, $records - 1), $pad)], array_slice($gone, -3), [self::value(999999, $pad)]);
            foreach ($ask as $value) {
                $this->assertSame(isset($model[$value]) ? [$model[$value]] : [], array_column($who->find('t', ['u' => $value]), 'key'), "step $step: " . substr($value, 0, 12));
            }
        }
        $this->assertSame(count($live), $db->count('t'));
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /** [SAPI name the engine sees (null: this one, the command line)] */
    public static function sapis(): array
    {
        return ['a command line process (an exact map of the values)' => [null], 'a web server process (the filters)' => ['fpm-fcgi']];
    }

    /**
     * @test The shards a lookup reads are the holders by the global index and the shards whose lines since their
     * entry hold the value: each once, in their order
     * @dataProvider sapis
     */
    public function aLookupReadsTheHoldersAndTheShardsWhoseLinesHoldTheValue(?string $sapi): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['g' => $i === 25 ? 'x' : 'g' . ($i % 7)];
        }, range(0, 34)));
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $shards = function (\noneDB $db, string $value): array {
            return Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => $value]);
        };
        try {
            \noneDB::clearStaticCache();
            Testing::set('sapi', $sapi);
            $db = $this->db($config);
            $this->assertSame([25], array_column($db->find('t', ['g' => 'x']), 'key'));
            $this->assertSame([], $db->find('t', ['g' => 'y']));
            $this->assertSame([2], $shards($db, 'x'), 'the holder alone');
            $this->assertSame([], $shards($db, 'y'));
            // lines since: shard 0 gets the value, the holder (shard 2) once more, shard 1 another value, shard 3 none
            $this->assertSame(['n' => 1], $db->update('t', [['key' => 27], ['set' => ['g' => 'x']]]));
            $this->assertSame([2], $shards($db, 'x'), 'the holder, which also has lines that hold the value: once');
            $this->assertSame(['n' => 1], $db->update('t', [['key' => 3], ['set' => ['g' => 'x']]]));
            $this->assertSame(['n' => 1], $db->update('t', [['key' => 13], ['set' => ['g' => 'y']]]));
            $this->assertSame([0, 2], $shards($db, 'x'));
            $this->assertSame([1], $shards($db, 'y'));
            $this->assertSame([], $shards($db, 'z'));
            $this->assertSame([3, 25, 27], array_column($db->find('t', ['g' => 'x']), 'key'));
            $this->assertSame([13], array_column($db->find('t', ['g' => 'y']), 'key'));
            $this->assertSame([], $db->find('t', ['g' => 'z']));
            // a shard that is new since the index was made has no entry: it is always read
            $this->assertSame(['n' => 5, 'keys' => [35, 36, 37, 38, 39]], $db->insert('t', array_fill(0, 5, ['g' => 'g1'])));
            $this->assertSame(['n' => 1, 'keys' => [40]], $db->insert('t', ['g' => 'w']));
            $this->assertSame([0, 2, 4], $shards($db, 'x'));
            $this->assertSame([4], $shards($db, 'z'));
            $this->assertSame([40], array_column($db->find('t', ['g' => 'w']), 'key'));
        } finally {
            Testing::set('sapi', null);
        }
    }

    /**
     * @test A shard that is to be asked for its newer lines but whose data can't be read (its file gone, which the
     * lock rules out while a process works), or that has no entry in the global index the lookup holds (an entry
     * is recorded with its filter, never without), is not ruled out: it is named, and the read finds what is there
     * @dataProvider sapis
     */
    public function aShardWhoseLinesCantBeReadIsNotRuledOut(?string $sapi): void
    {
        $this->withoutCacheCheck('puts a shard that is not there into what a lookup checks');
        $config = ['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['g' => 'g' . ($i % 7)];
        }, range(0, 24)));
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        try {
            \noneDB::clearStaticCache();
            Testing::set('sapi', $sapi);
            $db = $this->db($config);
            $this->assertCount(4, $db->find('t', ['g' => 'g1']));
            $this->assertCount(4, $db->find('t', ['g' => 'g2']));
            $this->assertSame(['n' => 1], $db->update('t', [['key' => 3], ['set' => ['g' => 'y']]]));
            $this->assertSame([], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'z']));
            // what the lookups check besides the holders (shard 0, for its line since): shard 7 too, which is not there
            $skip = Testing::get('staticGlobalSkip');
            $asked = [];
            foreach ($skip as $lock => $states) {
                foreach ($states as $path => $state) {
                    $asked[] = $state['check']; // (of the file's entries, and of the exact map's when there is one)
                    $skip[$lock][$path]['check'][7] = true;
                }
            }
            $this->assertContains([0 => true], $asked, 'precondition: shard 0 is asked for its lines');
            Testing::set('staticGlobalSkip', $skip);
            $this->assertSame([7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'z']));
            $this->assertSame([0, 7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'y']));
            $this->assertSame([], $db->find('t', ['g' => 'z']));
            $this->assertSame([3], array_column($db->find('t', ['g' => 'y']), 'key'));
            // the same shard with an entry in the index that is held (as of a shard that was there when the index was
            // written): its lines are to be read, its key index can't be, and it is named all the same
            $gfx = $this->dbPath('t', 'gfx', 'g');
            $cache = Testing::get('staticFieldIndexCache');
            $entries = 0;
            foreach ([$gfx, $gfx . '#hot'] as $key) {
                if (isset($cache[$key]['sh'][0])) {
                    $cache[$key]['sh'][7] = $cache[$key]['sh'][0];
                    $entries++;
                }
            }
            $this->assertGreaterThan(0, $entries, 'precondition: the index is held, with its entries');
            Testing::set('staticFieldIndexCache', $cache);
            $this->assertSame([7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'z']), 'an entry, and no key index to read its lines by');
            $this->assertSame([0, 7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'y']));
            $this->assertSame([], $db->find('t', ['g' => 'z']));
            $this->assertSame([3], array_column($db->find('t', ['g' => 'y']), 'key'));
            // shard 1 is to be asked for its lines too, but the index that is held has no entry of it (and none of
            // shard 7 again)
            $cache = Testing::get('staticFieldIndexCache');
            foreach ([$gfx, $gfx . '#hot'] as $key) {
                unset($cache[$key]['sh'][7]);
            }
            $entries = 0;
            foreach ([$gfx, $gfx . '#hot'] as $key) {
                if (isset($cache[$key]['sh'][1])) {
                    unset($cache[$key]['sh'][1]);
                    $entries++;
                }
            }
            $this->assertGreaterThan(0, $entries, 'precondition: the index held an entry of shard 1');
            Testing::set('staticFieldIndexCache', $cache);
            unset($cache);
            foreach ($skip as $lock => $states) {
                foreach ($states as $path => $state) {
                    $skip[$lock][$path]['check'][1] = true;
                }
            }
            Testing::set('staticGlobalSkip', $skip);
            $this->assertSame([1, 7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'z']));
            $this->assertSame([0, 1, 7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'y']));
            $this->assertSame([], $db->find('t', ['g' => 'z']));
            $this->assertSame([3], array_column($db->find('t', ['g' => 'y']), 'key'));
        } finally {
            Testing::set('sapi', null);
        }
    }

    /**
     * @test ... and the same for a shard that has an entry in the index that is held: when its data can't be read,
     * nothing shows that its newer lines don't hold the value, so it is not skipped (docs/STORAGE_FORMAT.md §6.5: "A
     * shard is skipped only when its entry fits its data, its summary rules the value out, and the newer lines
     * don't hold it"). It is named, and the read finds what is there.
     * @dataProvider sapis
     */
    public function aShardWithAnEntryWhoseLinesCantBeReadIsNotRuledOut(?string $sapi): void
    {
        $this->withoutCacheCheck('puts a shard that is not there into what a lookup checks, with an entry in the index that is held');
        $config = ['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['g' => 'g' . ($i % 7)];
        }, range(0, 24)));
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        try {
            \noneDB::clearStaticCache();
            Testing::set('sapi', $sapi);
            $db = $this->db($config);
            $this->assertCount(4, $db->find('t', ['g' => 'g1']));
            $this->assertCount(4, $db->find('t', ['g' => 'g2']));
            $this->assertSame(['n' => 1], $db->update('t', [['key' => 3], ['set' => ['g' => 'y']]]));
            $this->assertSame([], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'z']));
            $this->assertSame([0], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'y']));
            // Shard 7 is not there. The index that is held gets an entry of it (that of shard 0), and the lookups
            // are to ask its newer lines
            $gfx = $this->dbPath('t', 'gfx', 'g');
            $cache = Testing::get('staticFieldIndexCache');
            $entries = 0;
            foreach ([$gfx, $gfx . '#hot'] as $key) {
                if (isset($cache[$key]['sh'][0])) {
                    $cache[$key]['sh'][7] = $cache[$key]['sh'][0];
                    $entries++;
                }
            }
            $this->assertGreaterThan(0, $entries, 'precondition: the index held an entry of shard 0');
            Testing::set('staticFieldIndexCache', $cache);
            unset($cache);
            $skip = Testing::get('staticGlobalSkip');
            $states = 0;
            foreach ($skip as $lock => $paths) {
                foreach ($paths as $path => $state) {
                    $skip[$lock][$path]['check'][7] = true;
                    $states++;
                }
            }
            $this->assertGreaterThan(0, $states, 'precondition: the lookups keep what they check');
            Testing::set('staticGlobalSkip', $skip);
            $this->assertSame([7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'z']));
            $this->assertSame([0, 7], Testing::call($db, 'targetShardsFromGlobalIndex', 't', ['g' => 'y']));
            $this->assertSame([], $db->find('t', ['g' => 'z']));
            $this->assertSame([3], array_column($db->find('t', ['g' => 'y']), 'key'));
        } finally {
            Testing::set('sapi', null);
        }
    }

    /**
     * A database of one file with $count records of one line each, read by a process that holds nothing of it:
     * [db, data file, the offset of each line and of the file's end]
     */
    private function lines(int $count): array
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['v' => "v$i", 'n' => $i];
        }, range(0, $count - 1)));
        $data = $this->dbPath('t', 'data');
        $offsets = [];
        $at = 0;
        foreach (explode("\n", rtrim((string)file_get_contents($data), "\n")) as $line) {
            $offsets[] = $at;
            $at += strlen($line) + 1;
        }
        clearstatcache();
        $this->assertSame($at, filesize($data));
        $offsets[] = $at;
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame($count, $db->count('t'));
        $this->assertSame([], Testing::get('tailCache'), 'nothing is parsed yet');
        return [$db, $data, $offsets];
    }

    /** [from, to, number of rows] of the range kept for a data file (null: none) */
    private function held(string $data): ?array
    {
        $entry = Testing::get('tailCache')[$data] ?? null;
        return $entry === null ? null : [$entry[0], $entry[1], count($entry[2])];
    }

    /**
     * @test What was decoded of a data file is one range of rows. A call for lines in it decodes nothing; one that
     * reaches further, at either end, decodes the lines it adds; lines apart from the range start a new one. Every
     * call returns the lines it asked for.
     */
    public function theRowsOfAFileAreOneRangeThatGrows(): void
    {
        [$db, $data, $o] = $this->lines(12);
        $lock = $this->dbPath('t', 'lock');
        $this->assertSame([], Testing::call($db, 'segmentTail', 't', null, $o[5], $o[5]));
        $this->assertSame([], Testing::call($db, 'segmentTail', 't', null, $o[5], $o[4]));
        $this->assertSame([], Testing::get('tailCache'), 'no lines asked for: nothing is kept');
        // what: [first line, the line after the last one, lines decoded for it, the lines of the range afterwards]
        foreach ([
            'a range of its own' => [4, 8, 4, [4, 8]],
            'inside' => [5, 7, 0, [4, 8]],
            'the same again' => [5, 7, 0, [4, 8]],
            'the whole range' => [4, 8, 0, [4, 8]],
            'reaching further' => [6, 10, 2, [4, 10]],
            'beginning before' => [2, 9, 2, [2, 10]],
            'from the end of the range on' => [10, 12, 2, [2, 12]],
            'all of it' => [2, 12, 0, [2, 12]],
            'apart, before' => [0, 1, 1, [0, 1]],
            'apart, after' => [5, 6, 1, [5, 6]],
            'around what is held' => [3, 9, 5, [3, 9]],
            'up to the start of the range' => [1, 3, 2, [1, 9]],
            'its first line' => [1, 2, 0, [1, 9]],
            'its last line' => [8, 9, 0, [1, 9]],
            'nothing' => [7, 7, 0, [1, 9]],
        ] as $what => [$first, $after, $decoded, $range]) {
            $before = $this->stats()[0];
            $rows = Testing::call($db, 'segmentTail', 't', null, $o[$first], $o[$after]);
            $this->assertSame(Formats::linesOfData($data, $o[$first], $o[$after]), $rows, $what);
            $this->assertSame($after > $first ? range($first, $after - 1) : [], array_column($rows, 0), $what);
            $this->assertSame($decoded, $this->stats()[0] - $before, "$what: lines decoded");
            $this->assertSame([$o[$range[0]], $o[$range[1]], $range[1] - $range[0]], $this->held($data), "$what: the range kept");
            $this->assertSame([], CacheCoherence::check($lock), $what);
        }
    }

    /**
     * @test The rows before the lowest start asked for in a window of 32 calls are dropped: the range follows those
     * who ask (a structure that follows the data asks from where it stopped)
     */
    public function rowsNobodyAsksForAreDropped(): void
    {
        [$db, $data, $o] = $this->lines(12);
        $lock = $this->dbPath('t', 'lock');
        $end = $o[12];
        Testing::call($db, 'segmentTail', 't', null, $o[1], $end); // call 1 of the first window
        for ($call = 2; $call <= 32; $call++) {
            Testing::call($db, 'segmentTail', 't', null, $o[6], $end);
        }
        $this->assertSame([$o[1], $end, 11], $this->held($data), 'a call of the window began at line 1: nothing is dropped');
        for ($call = 1; $call <= 31; $call++) {
            Testing::call($db, 'segmentTail', 't', null, $call === 7 ? $o[4] : $o[6], $end);
        }
        $this->assertSame([$o[1], $end, 11], $this->held($data), 'the second window is not over');
        $this->assertSame(Formats::linesOfData($data, $o[6], $end), Testing::call($db, 'segmentTail', 't', null, $o[6], $end));
        $this->assertSame([$o[4], $end, 8], $this->held($data), 'the lowest start of the second window was line 4');
        $this->assertSame([], CacheCoherence::check($lock));
        // a window whose last call begins after the others: the rows from its lowest start on stay
        for ($call = 1; $call <= 31; $call++) {
            $this->assertSame(Formats::linesOfData($data, $o[10], $end), Testing::call($db, 'segmentTail', 't', null, $o[10], $end));
        }
        $this->assertSame([$o[4], $end, 8], $this->held($data));
        $this->assertSame(Formats::linesOfData($data, $o[11], $end), Testing::call($db, 'segmentTail', 't', null, $o[11], $end));
        $this->assertSame([$o[10], $end, 2], $this->held($data), 'the lowest start of the third window was line 10');
        $this->assertSame([], CacheCoherence::check($lock));
        // dropped rows are decoded again when someone asks for them
        $before = $this->stats()[0];
        $this->assertSame(Formats::linesOfData($data, $o[7], $end), Testing::call($db, 'segmentTail', 't', null, $o[7], $end));
        $this->assertSame(3, $this->stats()[0] - $before);
        $this->assertSame([$o[7], $end, 5], $this->held($data));
    }

    /**
     * @test The bucket ids of a field in the lines after a byte are a set that takes each line in once, whatever
     * becomes of the rows; asked from another byte on (a new global entry) it starts again from there
     */
    public function theValuesOfTheLinesAfterAnEntryAreASetPerField(): void
    {
        [$db, $data, $o] = $this->lines(12);
        $lock = $this->dbPath('t', 'lock');
        $end = $o[12];
        $holds = function (int $from, int $to, string $field, string $bucket) use ($db): bool {
            return Testing::call($db, 'tailHolds', 't', null, $from, $to, $field, $bucket);
        };
        $this->assertFalse($holds($o[6], $o[6], 'v', 'sv8'), 'no lines');
        $this->assertSame([], Testing::get('tailCache'), 'no lines asked for: nothing is kept');
        [$lines, $rows] = $this->stats();
        $this->assertTrue($holds($o[6], $end, 'v', 'sv8'));
        $this->assertSame([6, 6], [$this->stats()[0] - $lines, $this->stats()[1] - $rows], 'six lines decoded and taken in');
        $this->assertFalse($holds($o[6], $end, 'v', 'sv99'), 'a value no line holds');
        $this->assertFalse($holds($o[6], $end, 'v', 'sv5'), 'a value a line before the first one holds');
        $this->assertFalse($holds($o[6], $end, 'v', 'iv8'), 'a bucket of another type');
        $this->assertTrue($holds($o[6], $end, 'v', 'sv6'), 'the first line');
        $this->assertTrue($holds($o[6], $end, 'v', 'sv11'), 'the last line');
        $this->assertSame([6, 6], [$this->stats()[0] - $lines, $this->stats()[1] - $rows], 'answers of the set');
        $this->assertTrue($holds($o[6], $end, 'n', 'i11'), 'another field has a set of its own');
        $this->assertFalse($holds($o[6], $end, 'n', 's11'));
        $this->assertFalse($holds($o[6], $end, 'none', 'n'), 'a field no line has is not a field that is null');
        $this->assertSame([6, 18], [$this->stats()[0] - $lines, $this->stats()[1] - $rows], 'six rows per field, decoded once');
        $this->assertFalse($holds($end, $end, 'v', 'sv8'), 'no lines');
        $this->assertFalse($holds($end, $o[6], 'v', 'sv8'), 'no lines');
        $this->assertSame([], CacheCoherence::check($lock));

        // a line more: decoded once, taken in once by each set that is asked
        $this->assertSame(['n' => 1, 'keys' => [12]], $db->insert('t', ['v' => 'v12', 'n' => null, 'list' => ['a']]));
        clearstatcache();
        $end2 = filesize($data);
        [$lines, $rows] = $this->stats();
        $this->assertTrue($holds($o[6], $end2, 'v', 'sv12'));
        $this->assertSame([1, 1], [$this->stats()[0] - $lines, $this->stats()[1] - $rows]);
        $this->assertTrue($holds($o[6], $end2, 'n', 'n'), 'a field that is null');
        $this->assertSame([1, 2], [$this->stats()[0] - $lines, $this->stats()[1] - $rows]);
        $this->assertFalse($holds($o[6], $end2, 'list', Formats::bucketIdOf('a')), 'an array is no value of an index, nor are its elements');
        $this->assertSame([1, 9], [$this->stats()[0] - $lines, $this->stats()[1] - $rows], 'a new set takes the seven rows in');
        // the identity of ["a"] (Values::valueKey: a, the count, then per element the lengths and ids of key and value)
        $this->assertFalse($holds($o[6], $end2, 'list', 'a1:2:i02:sa'));
        $this->assertSame([], Testing::get('tailCache')[$data][4]['list'][2], 'the set of a field takes the values an index takes');
        $this->assertTrue($holds($o[6], $end, 'v', 'sv12'), 'asked for fewer lines than it has taken in: never less than those hold');
        $this->assertSame([], CacheCoherence::check($lock));

        // an answer of the set alone is no call for rows: 6 calls so far (their lowest start: line 6), and 25 more
        // from line 10 on leave the window open however often the sets are asked
        for ($ask = 0; $ask < 40; $ask++) {
            $this->assertTrue($holds($o[6], $end2, 'v', 'sv12'));
            $this->assertFalse($holds($o[6], $end2, 'n', 's11'));
        }
        for ($call = 0; $call < 25; $call++) {
            Testing::call($db, 'segmentTail', 't', null, $o[10], $end2);
        }
        $this->assertSame([$o[6], $end2, 7], $this->held($data), 'the window is not over');
        // the rows are dropped (the 32nd call ends the window, 32 more from line 10 on the next): the sets keep
        // what they took in
        for ($call = 0; $call < 33; $call++) {
            Testing::call($db, 'segmentTail', 't', null, $o[10], $end2);
        }
        $this->assertSame([$o[10], $end2, 3], $this->held($data));
        $this->assertSame(['n' => 1, 'keys' => [13]], $db->insert('t', ['v' => 'v13', 'n' => 13]));
        clearstatcache();
        $end3 = filesize($data);
        [$lines, $rows] = $this->stats();
        $this->assertTrue($holds($o[6], $end3, 'v', 'sv13'), 'the line written since');
        $this->assertTrue($holds($o[6], $end3, 'v', 'sv7'), 'a line whose row is gone');
        $this->assertSame([1, 1], [$this->stats()[0] - $lines, $this->stats()[1] - $rows]);
        $this->assertSame([], CacheCoherence::check($lock));

        // from another byte on (the entry was made again): the set starts there, and has what those lines hold only
        [$lines, $rows] = $this->stats();
        $this->assertFalse($holds($o[9], $end3, 'v', 'sv7'), 'a line before the new start');
        $this->assertSame([1, 5], [$this->stats()[0] - $lines, $this->stats()[1] - $rows], 'line 9 decoded again, five rows taken in');
        $this->assertTrue($holds($o[9], $end3, 'v', 'sv9'));
        $this->assertTrue($holds($o[9], $end3, 'v', 'sv13'));
        $this->assertTrue($holds($o[6], $end3, 'n', 'i7'), 'the other field keeps its set');
        $this->assertSame([1, 6], [$this->stats()[0] - $lines, $this->stats()[1] - $rows], 'which takes in the one row it lacks');
        $this->assertSame([], CacheCoherence::check($lock));
        // back to an earlier byte: every line from there on
        $this->assertTrue($holds($o[2], $end3, 'v', 'sv2'));
        $this->assertTrue($holds($o[2], $end3, 'v', 'sv13'));
        $this->assertFalse($holds($o[2], $end3, 'v', 'sv1'));
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /**
     * @test A data file that doesn't give the bytes asked for (a call past its end, a file that is not there): the
     * call returns the lines the file gives, nothing of the file is kept, and a value may be in what is unknown
     */
    public function linesTheFileDoesNotGiveAreNotKept(): void
    {
        [$db, $data, $o] = $this->lines(12);
        $end = $o[12];
        $this->assertSame(Formats::linesOfData($data, $o[8], $end), Testing::call($db, 'segmentTail', 't', null, $o[8], $end + 100));
        $this->assertNull($this->held($data));
        $this->assertTrue(Testing::call($db, 'tailHolds', 't', null, $o[8], $end + 100, 'v', 'sv99'), 'unknown: the segment is read');
        $this->assertNull($this->held($data));
        // a range and a set that are kept are given up
        $this->assertFalse(Testing::call($db, 'tailHolds', 't', null, $o[8], $end, 'v', 'sv99'));
        $this->assertSame([$o[8], $end, 4], $this->held($data));
        $this->assertTrue(Testing::call($db, 'tailHolds', 't', null, $o[8], $end + 100, 'v', 'sv99'));
        $this->assertNull($this->held($data));
        $this->assertSame(Formats::linesOfData($data, $o[4], $end), Testing::call($db, 'segmentTail', 't', null, $o[4], $end));
        $this->assertSame(Formats::linesOfData($data, $o[2], $end), Testing::call($db, 'segmentTail', 't', null, $o[2], $end + 100), 'lines in front of the range and past the end');
        $this->assertNull($this->held($data));
        $this->assertSame(Formats::linesOfData($data, $o[4], $end), Testing::call($db, 'segmentTail', 't', null, $o[4], $end));
        $this->assertSame(Formats::linesOfData($data, $o[2], $end), Testing::call($db, 'segmentTail', 't', null, $o[2], $end));
        $this->assertSame([$o[2], $end, 10], $this->held($data));
        // a file that is not there (the shard of a database of one file)
        $this->assertSame([], Testing::call($db, 'segmentTail', 't', 7, 0, 10));
        $this->assertTrue(Testing::call($db, 'tailHolds', 't', 7, 0, 10, 'v', 'sv1'));
        $this->assertSame([$data], array_keys(Testing::get('tailCache')));
        // the file gone while rows of it are kept: lines in front of them are not made up from what is kept
        $this->withoutCacheCheck('removes a data file under the engine');
        Testing::call($db, 'segmentTail', 't', null, $o[6], $end + 100); // what is kept is given up
        $this->assertSame(Formats::linesOfData($data, $o[6], $end), Testing::call($db, 'segmentTail', 't', null, $o[6], $end));
        $this->assertSame([$o[6], $end, 6], $this->held($data));
        $this->assertTrue(unlink($data));
        $this->assertSame([], Testing::call($db, 'segmentTail', 't', null, $o[5], $end));
        $this->assertSame([], Testing::get('tailCache'));
    }

    /**
     * @test A tombstone, and a line that doesn't decode but ends in a record of the segment's keys (salvaged,
     * STORAGE_FORMAT.md §6.1), are rows at their line's offset; a line that ends in a record of another shard's keys
     * is none
     */
    public function tombstonesAndSalvagedLinesAreRows(): void
    {
        $this->withoutCacheCheck('writes lines that are no records into a data file');
        $config = ['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['v' => "v$i"];
        }, range(0, 14)));
        $this->assertSame(['n' => 1], $db->delete('t', ['key' => 12]));
        $data = $this->dbPath('t', 'data', 1); // the keys 10 to 19
        // an append cut short, then a whole record: one line that doesn't decode, with a record at its end
        $torn = '{"v":"torn","ke';
        file_put_contents($data, $torn . '{"v":"saved","key":16}' . "\n" . $torn . '{"v":"of shard 0","key":3}' . "\n"
            . $torn . '{"v":"of shard 2","key":25}' . "\n" . '{"v":"v17","key":17}' . "\n", FILE_APPEND);
        $o = [];
        $at = 0;
        foreach (explode("\n", rtrim((string)file_get_contents($data), "\n")) as $line) {
            $o[] = $at;
            $at += strlen($line) + 1;
        }
        $o[] = $at;
        $this->assertCount(11, $o, 'ten lines');
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertCount(1, $db->find('t', ['key' => 0]));
        $record = function (int $key, string $value): array {
            return [$key, ['v' => $value, 'key' => $key]];
        };
        // line => its row (none: the two lines that end in a record of another shard)
        $rows = [0 => $record(10, 'v10'), 1 => $record(11, 'v11'), 2 => $record(12, 'v12'), 3 => $record(13, 'v13'), 4 => $record(14, 'v14'),
            5 => [12, null], 6 => $record(16, 'saved'), 9 => $record(17, 'v17')];
        for ($first = 0; $first <= 10; $first++) {
            $this->assertSame(
                array_values(array_filter($rows, function ($line) use ($first) {
                    return $line >= $first;
                }, ARRAY_FILTER_USE_KEY)),
                Testing::call($db, 'segmentTail', 't', 1, $o[$first], $o[10]),
                "from line $first on"
            );
        }
        $this->assertSame([$rows[5], $rows[6]], Testing::call($db, 'segmentTail', 't', 1, $o[5], $o[8]));
        $this->assertSame([$o[0], $o[1], $o[2], $o[3], $o[4], $o[5], $o[6], $o[9]], Testing::get('tailCache')[$data][3]);
        $holds = function (string $value) use ($db, $o): bool {
            return Testing::call($db, 'tailHolds', 't', 1, $o[5], $o[10], 'v', Formats::bucketIdOf($value));
        };
        $this->assertTrue($holds('saved'));
        $this->assertTrue($holds('v17'));
        $this->assertFalse($holds('of shard 0'));
        $this->assertFalse($holds('of shard 2'));
        $this->assertFalse($holds('torn'));
        $this->assertFalse($holds('v12'), 'the tombstone of key 12 holds no value');
    }

    /** @test The rows and sets of 65 data files are kept; one more file starts over */
    public function theLinesOf65FilesAreKept(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 2, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['v' => "v$i"];
        }, range(0, 133)));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame(134, $db->count('t'));
        $this->assertSame([], Testing::get('tailCache'));
        clearstatcache();
        for ($shard = 0; $shard < 67; $shard++) {
            $size = filesize($this->dbPath('t', 'data', $shard));
            $this->assertTrue(Testing::call($db, 'tailHolds', 't', $shard, 0, $size, 'v', 'sv' . (2 * $shard + 1)), "shard $shard");
            $this->assertFalse(Testing::call($db, 'tailHolds', 't', $shard, 0, $size, 'v', 'sv' . (2 * $shard + 2)), "shard $shard");
            $this->assertCount($shard < 65 ? $shard + 1 : $shard - 64, Testing::get('tailCache'), "after shard $shard");
        }
    }

    /**
     * @test A lookup by pages keeps the newest value of each key of the lines after its file and takes in the lines
     * written since. Should the data ever end before the lines it has taken in (a cut that left the entry behind:
     * the caches of a database are dropped with every cut), it starts again from the file instead of answering from
     * lines that are gone.
     */
    public function aLookupByPagesStartsAgainWhenItsLinesAreGone(): void
    {
        $this->withoutCacheCheck('puts a state of a paged index in place that no operation leaves, to see that it is not used');
        $db = $this->prepared(['shardingEnabled' => false, 'cacheMemoryLimit' => 0], 2050, 90, false);
        $moved = self::value(400000, 90);
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 5], ['set' => ['u' => $moved]]]));
        $this->assertSame([5], array_column($db->find('t', ['u' => $moved]), 'key'));
        $pk = $this->dbPath('t', 'fx', 'u') . '#pg';
        $cache = Testing::get('staticFieldIndexCache');
        $this->assertSame([5 => 's' . $moved], $cache[$pk]['tail']['last'] ?? null, 'the lookup read by pages and holds the line of key 5');
        $this->assertSame(['s' . $moved => [5 => true]], $cache[$pk]['tail']['by']);
        $end = $cache[$pk]['tail']['to'];
        clearstatcache();
        $this->assertSame(filesize($this->dbPath('t', 'data')), $end);
        $bytes = $cache[$pk]['bytes'];
        // as if lines after the end had been taken in: a key 7 that holds a value, on lines the data doesn't have
        $ghost = self::value(400001, 90);
        $cache[$pk]['tail'] = ['to' => $end + 500, 'last' => [5 => 's' . $moved, 7 => 's' . $ghost], 'by' => ['s' . $moved => [5 => true], 's' . $ghost => [7 => true]]];
        $cache[$pk]['bytes'] += 96;
        Testing::set('staticFieldIndexCache', $cache);
        unset($cache);
        // the value looked up before (its pages are held: what is counted for the entry changes with its tail only)
        $this->assertSame([5], array_column($db->find('t', ['u' => $moved]), 'key'));
        $paged = Testing::get('staticFieldIndexCache')[$pk];
        $this->assertSame(['to' => $end, 'last' => [5 => 's' . $moved], 'by' => ['s' . $moved => [5 => true]]], $paged['tail'], 'taken in again from the file on');
        $this->assertSame($bytes, $paged['bytes'], 'and counted as what it holds: 96 bytes a key');
        $this->assertSame([], $db->find('t', ['u' => $ghost]), 'no line holds it');
        $this->assertSame([7], array_column($db->find('t', ['u' => self::value(7, 90)]), 'key'), 'key 7 holds what the file says');
    }

    /**
     * @test The pages' tail follows a key through its lines: a key that changes its value leaves the keys of the old
     * one, a deleted key is known as deleted, a value given back is listed again; the size counted for the cache grows
     * by 96 bytes for a key that is new to the tail (seen at lookups of a value whose pages are held already)
     */
    public function thePagesTailFollowsEachKey(): void
    {
        $db = $this->prepared(['shardingEnabled' => false, 'cacheMemoryLimit' => 0], 2050, 90, false);
        $pk = $this->dbPath('t', 'fx', 'u') . '#pg';
        $v = function (int $i): string {
            return self::value($i, 90);
        };
        $tail = function () use ($pk): array {
            $paged = Testing::get('staticFieldIndexCache')[$pk];
            return [$paged['tail']['last'], $paged['tail']['by']];
        };
        $bytes = function () use ($pk): int {
            return Testing::get('staticFieldIndexCache')[$pk]['bytes'];
        };
        $find = function (string $value) use ($db): array {
            return array_column($db->find('t', ['u' => $value]), 'key');
        };
        $this->assertSame([9], $find($v(9)));
        $this->assertSame([5], $find($v(5)));
        $this->assertSame([], $find($v(700000)));
        $held = $bytes(); // with the pages of these three values
        // key 5 takes the value of key 9 too (no rule here), key 6 a new one
        $db->update('t', [['key' => 5], ['set' => ['u' => $v(9)]]]);
        $db->update('t', [['key' => 6], ['set' => ['u' => $v(700000)]]]);
        $this->assertSame([5, 9], $find($v(9)), 'the key of the file and the key of the lines');
        $this->assertSame([[5 => 's' . $v(9), 6 => 's' . $v(700000)], ['s' . $v(9) => [5 => true], 's' . $v(700000) => [6 => true]]], $tail());
        $this->assertSame($held + 2 * 96, $bytes(), 'two keys');
        $this->assertSame([], $find($v(5)));
        $this->assertSame([6], $find($v(700000)));
        $this->assertSame($held + 2 * 96, $bytes(), 'lookups that take nothing in');
        // key 5 moves on, key 6 is deleted, key 9 (of the file) loses its value, key 7 gets an array
        $db->update('t', [['key' => 5], ['set' => ['u' => $v(700000)]]]);
        $db->delete('t', ['key' => 6]);
        $db->update('t', [['key' => 9], ['unset' => ['u']]]);
        $db->update('t', [['key' => 7], ['set' => ['u' => ['a']]]]);
        $this->assertSame([5], $find($v(700000)));
        $this->assertSame([[5 => 's' . $v(700000), 6 => null, 9 => null, 7 => null], ['s' . $v(700000) => [5 => true]]], $tail());
        $this->assertSame($held + 4 * 96, $bytes(), 'two keys more, two that were there');
        $this->assertSame([], $find($v(9)), 'neither the key of the file nor the key of the lines');
        // the same value again for a key that has it: nothing changes; a value given back to key 9
        $db->update('t', [['key' => 5], ['set' => ['n' => -5]]]);
        $db->update('t', [['key' => 9], ['set' => ['u' => $v(9)]]]);
        $db->update('t', [['key' => 8], ['set' => ['u' => $v(9)]]]);
        $this->assertSame([8, 9], $find($v(9)));
        $this->assertSame(
            [[5 => 's' . $v(700000), 6 => null, 9 => 's' . $v(9), 7 => null, 8 => 's' . $v(9)], ['s' . $v(700000) => [5 => true], 's' . $v(9) => [9 => true, 8 => true]]],
            $tail()
        );
        $this->assertSame($held + 5 * 96, $bytes(), 'one key more');
        $this->assertSame([], $find($v(7)), 'a key whose value is an array now');
        $this->assertSame([], CacheCoherence::check($this->dbPath('t', 'lock')));
    }

    private function assertFinding(string $part, array $findings): void
    {
        foreach ($findings as $finding) {
            if (strpos($finding, $part) !== false) {
                $this->addToAssertionCount(1);
                return;
            }
        }
        $this->fail("no finding says '$part'; the findings: " . json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @test The cache check knows what is kept of a tail: a wrong offset of a row, a set that lacks a value a line
     * holds or reaches past the data, and a pages' tail that gives a key another value, lists it under another one or
     * ends where no line ends are findings
     */
    public function theCacheCheckComparesWhatIsKeptOfATail(): void
    {
        $this->withoutCacheCheck('tests the check itself: puts in place the wrong entries it must find');
        CacheCoherence::enable(); // the size up to which a database is checked, whatever a checked run has set
        CacheCoherence::disable();
        $config = ['shardingEnabled' => true, 'shardSize' => 700, 'cacheMemoryLimit' => 0];
        $db = $this->prepared($config, 2050, 90, false);
        $lock = $this->dbPath('t', 'lock');
        $data = $this->dbPath('t', 'data', 0);
        $first = self::value(600000, 90);
        $second = self::value(600001, 90);
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 3], ['set' => ['u' => $first]]]));
        $this->assertSame([3], array_column($db->find('t', ['u' => $first]), 'key'));
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 4], ['set' => ['u' => $second]]]));
        $this->assertSame([4], array_column($db->find('t', ['u' => $second]), 'key'));
        $this->assertSame([], CacheCoherence::check($lock));

        $tails = Testing::get('tailCache');
        $entry = $tails[$data];
        $this->assertCount(2, $entry[3], 'two rows with their offsets');
        $this->assertSame(['s' . $first => true, 's' . $second => true], $entry[4]['u'][2], 'the set of the field');
        $plant = function (array $wrong) use ($data, $tails): void {
            Testing::set('tailCache', [$data => $wrong] + $tails);
        };
        $wrong = $entry;
        $wrong[3][1]++;
        $plant($wrong);
        $this->assertFinding("the offsets of the parsed lines of s0 (bytes {$entry[0]} to {$entry[1]}) are not those of its data file", CacheCoherence::check($lock));
        $wrong = $entry;
        array_pop($wrong[3]);
        $plant($wrong);
        $this->assertFinding('the offsets of the parsed lines of s0', CacheCoherence::check($lock));
        $wrong = $entry;
        unset($wrong[4]['u'][2]['s' . $second]);
        $plant($wrong);
        $this->assertFinding("the values of 'u' in the lines of s0 (bytes {$entry[4]['u'][0]} to {$entry[4]['u'][1]}) lack the ids s" . $second, CacheCoherence::check($lock));
        $wrong = $entry;
        $wrong[4]['u'][1] += 7;
        $plant($wrong);
        $this->assertFinding("the values of 'u' in the lines of s0 are those of bytes {$entry[4]['u'][0]} to " . ($entry[4]['u'][1] + 7) . ', which are no lines of its data file', CacheCoherence::check($lock));
        $wrong = $entry;
        $wrong[4]['u'][0]++;
        $plant($wrong);
        $this->assertFinding("the values of 'u' in the lines of s0 are those of bytes", CacheCoherence::check($lock));
        // a set may hold more than the lines do (it is asked whether a value may be there)
        $wrong = $entry;
        $wrong[4]['u'][2]['sother'] = true;
        $plant($wrong);
        $this->assertSame([], CacheCoherence::check($lock));
        Testing::set('tailCache', $tails);
        $this->assertSame([], CacheCoherence::check($lock));

        $pk = $this->dbPath('t', 'fx', 'u', 0) . '#pg';
        $cache = Testing::get('staticFieldIndexCache');
        $tail = $cache[$pk]['tail'];
        $this->assertSame([3 => 's' . $first, 4 => 's' . $second], $tail['last']);
        $what = 'the lines after s0.u.fx that its lookups by pages took in';
        $covered = $cache[$pk]['h']['s'];
        $plantTail = function (array $wrong) use ($pk, $cache): void {
            $changed = $cache;
            $changed[$pk]['tail'] = $wrong;
            Testing::set('staticFieldIndexCache', $changed);
        };
        $plantTail(['last' => [3 => 's' . $first, 4 => 's' . $first]] + $tail);
        $this->assertFinding("$what (bytes $covered to {$tail['to']}) don't give each key its newest value", CacheCoherence::check($lock));
        $plantTail(['last' => [3 => 's' . $first]] + $tail);
        $this->assertFinding("$what (bytes $covered to {$tail['to']}) don't give each key its newest value", CacheCoherence::check($lock));
        $plantTail(['last' => [3 => 's' . $first, 4 => null]] + $tail);
        $this->assertFinding("don't give each key its newest value", CacheCoherence::check($lock));
        $plantTail(['by' => ['s' . $first => [3 => true, 4 => true]]] + $tail);
        $this->assertFinding("$what (bytes $covered to {$tail['to']}) don't list the keys of each value", CacheCoherence::check($lock));
        $plantTail(['by' => ['s' . $first => [3 => true]]] + $tail);
        $this->assertFinding("don't list the keys of each value", CacheCoherence::check($lock));
        $plantTail(['to' => $tail['to'] + 7] + $tail);
        $this->assertFinding("$what end at byte " . ($tail['to'] + 7) . ", which is no end of a line after byte $covered", CacheCoherence::check($lock));
        $plantTail(['to' => $covered - 1] + $tail);
        $this->assertFinding("$what end at byte", CacheCoherence::check($lock));
        Testing::set('staticFieldIndexCache', $cache);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /**
     * @test One more line taken into a long tail costs what it adds: the rows, the sets and the pages' tail are
     * changed in place, never copied (a copy of 30 000 rows is half a megabyte, of as many keys a megabyte). Measured
     * as the peak of the memory one call adds, in a process of its own; PHP 8.2 or later (memory_reset_peak_usage()).
     */
    public function oneMoreLineCostsWhatItAdds(): void
    {
        if (!function_exists('memory_reset_peak_usage')) {
            $this->markTestSkipped('memory_reset_peak_usage() is of PHP 8.2');
        }
        $this->withoutCacheCheck('measures memory, and puts 30 000 keys into the tail of the pages that no line holds');
        // The database is made here (its paths are those of its generation), filled in the process that measures
        $this->db(['shardingEnabled' => false])->insert('t', array_map(function ($i) {
            return ['v' => "v$i", 'u' => 'u' . $i . str_repeat('-', 90)];
        }, range(0, 1999)));
        $child = $this->childDb(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        $out = $this->runChild('
            $db = ' . $child . ';
            $pad = str_repeat("-", 90);
            for ($start = 2000; $start < 30000; $start += 2000) {
                $db->insert("t", array_map(function ($i) use ($pad) { return ["v" => "v$i", "u" => "u" . $i . $pad]; }, range($start, $start + 1999)));
            }
            $db->setRules("t", ["unique" => ["u"]]);
            \noneDB::clearStaticCache();
            $db = ' . $child . ';
            $db->find("t", ["key" => 0]);
            [$data, $fx] = [$argv[1], $argv[2]];
            $end = function () use ($data) { clearstatcache(); return filesize($data); };
            $peak = function (callable $call) { memory_reset_peak_usage(); $before = memory_get_usage(); $call(); return memory_get_peak_usage() - $before; };
            $call = function (...$args) { return \noneDB\Tests\Support\Testing::call(...$args); };
            // the rows of every line and the set of a field: 30 000 each
            $first = $call($db, "tailHolds", "t", null, 0, $end(), "v", "sv5");
            $kept = count(\noneDB\Tests\Support\Testing::get("tailCache")[$data][2]);
            $rows = [];
            $sets = [];
            for ($i = 0; $i < 6; $i++) {
                $from = $end();
                $db->insert("t", ["v" => "w$i", "u" => "w$i"]);
                $to = $end();
                $sets[] = $peak(function () use ($call, $db, $to, $i) { $call($db, "tailHolds", "t", null, 0, $to, "v", "sw$i"); });
                $rows[] = $peak(function () use ($call, $db, $from, $to) { $call($db, "segmentTail", "t", null, $from, $to); });
            }
            // every row again and again (the 32nd call for rows ends a window whose lowest start is the first row)
            $whole = [];
            for ($i = 0; $i < 40; $i++) {
                $whole[] = $peak(function () use ($call, $db, $end) { $call($db, "segmentTail", "t", null, 0, $end()); });
            }
            // the tail of the pages: the newest value of 30 000 keys (put in place: so many lines make no tail of pages)
            $db->find("t", ["u" => "w0"]);
            $cache = \noneDB\Tests\Support\Testing::get("staticFieldIndexCache");
            $paged = isset($cache[$fx . "#pg"]["tail"]);
            $cache[$fx . "#pg"]["tail"]["last"] += array_fill(1000000, 30000, null);
            \noneDB\Tests\Support\Testing::set("staticFieldIndexCache", $cache);
            unset($cache);
            $finds = [];
            $inserts = [];
            for ($i = 6; $i < 12; $i++) {
                // the check of the insert takes the line before it in, the lookup the line of the insert
                $inserts[] = $peak(function () use ($db, $i) { $db->insert("t", ["v" => "w$i", "u" => "w$i"]); });
                $finds[] = $peak(function () use ($db, $i) { $db->find("t", ["u" => "w$i"]); });
            }
            // the first journaled write of the process, on another database: PHP makes the run-time caches of the code
            // that runs for the first time (on PHP 8.2 with a new 64 KiB block of its arena when the one it has is full)
            $db->bulkWrite("warm", [["insert", ["v" => 0]]]);
            // two lookups by pages in one lock session: the check of the second insert takes in the line of the first
            $bulk = $peak(function () use ($db) { $db->bulkWrite("t", [["insert", ["v" => "x0", "u" => "x0"]], ["insert", ["v" => "x1", "u" => "x1"]]]); });
            $db->find("t", ["u" => "x1"]);
            echo json_encode([$first, $kept, max($sets), max($rows), $paged, count(\noneDB\Tests\Support\Testing::get("staticFieldIndexCache")[$fx . "#pg"]["tail"]["last"]), max($finds), max($inserts), $bulk, max($whole)]);
        ', [$this->dbPath('t', 'data'), $this->dbPath('t', 'fx', 'u')]);
        $measured = json_decode($out, true);
        $this->assertIsArray($measured, $out);
        [$first, $kept, $set, $rows, $paged, $keys, $find, $insert, $bulk, $whole] = $measured;
        $this->assertTrue($first, $out);
        $this->assertSame(30000, $kept, 'the rows of 30 000 lines are kept');
        $this->assertTrue($paged, 'the lookups read by pages');
        $this->assertSame(30014, $keys, 'the newest value of 30 014 keys');
        $this->assertLessThan(65536, $set, "one more line in the set of 30 000 values: $out");
        $this->assertLessThan(65536, $rows, "one more row after 30 000: $out");
        $this->assertLessThan(65536, $whole, "every row asked for, 40 times: $out");
        $this->assertLessThan(65536, $find, "a lookup by pages that takes one more line in: $out");
        $this->assertLessThan(65536, $insert, "an insert whose check takes one more line in: $out");
        $this->assertLessThan(65536, $bulk, "two inserts in one session: $out");
    }

    /**
     * @test Over the cache limit the lines kept of a data file go with the least recently used entries of the cache,
     * and an answer from the values of those lines is a use of them: of two files, the one asked last keeps its
     * lines longest. (A process over its limit would otherwise decode the lines of the file it asks most again and
     * again: they would be the oldest entry however often they answer.)
     * @runInSeparateProcess
     */
    public function theLinesAskedLastStayLongestOverTheLimit(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 2];
        $maker = $this->db($config + ['cacheMemoryLimit' => 0]);
        $this->assertSame(4, $maker->insert('t', [['v' => 'v0'], ['v' => 'v1'], ['v' => 'v2'], ['v' => 'v3']])['n']); // shards 0 and 1
        $files = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($r = 0; $r < 10; $r++) {
            // databases of one file whose key index is a larger entry than what the use of one more small database takes
            $this->assertSame(600, $files->insert("b$r", array_map(function ($n) {
                return ['n' => $n];
            }, range(0, 599)))['n']);
        }
        for ($r = 0; $r < 20; $r++) {
            $this->assertSame(1, $files->insert("e$r", ['v' => $r])['n']); // small ones: each use takes a little
        }
        unset($maker, $files);
        \noneDB::clearStaticCache();
        gc_collect_cycles();
        clearstatcache();
        $data = [$this->dbPath('t', 'data', 0), $this->dbPath('t', 'data', 1)];
        $size = [filesize($data[0]), filesize($data[1])];

        $db = $this->db($config + ['cacheMemoryLimit' => memory_get_usage() + (64 << 20)]);
        $small = $this->db(['shardingEnabled' => false]);
        // The values of shard 0's lines are asked for, then those of shard 1 ...
        $this->assertTrue(Testing::call($db, 'tailHolds', 't', 0, 0, $size[0], 'v', 'sv0'));
        $this->assertTrue(Testing::call($db, 'tailHolds', 't', 1, 0, $size[1], 'v', 'sv2'));
        // ... then other things are used (ten entries between the two uses) ...
        for ($r = 0; $r < 10; $r++) {
            $this->assertSame([599], array_column($small->find("b$r", ['key' => 599]), 'n'));
        }
        // ... and shard 0's once more: answered from what is kept, no line is decoded for it
        $lines = $this->stats()[0];
        $this->assertFalse(Testing::call($db, 'tailHolds', 't', 0, 0, $size[0], 'v', 'sv9'));
        $this->assertSame($lines, $this->stats()[0]);
        $kept = function () use ($data) {
            return array_values(array_intersect($data, array_keys(Testing::get('tailCache'))));
        };
        $this->assertSame($data, $kept());

        // The limit takes a little at a time, the least recently used first: until lines of one of the two are gone
        for ($r = 0; $r < 20 && count($kept()) === 2; $r++) {
            Testing::set('cacheMemoryLimit', memory_get_usage() - 1);
            $this->assertSame([$r], array_column($small->find("e$r", ['key' => 0]), 'v'));
        }
        $this->assertSame([$data[0]], $kept(), 'the lines asked last are still there, the others went first');
        Testing::set('cacheMemoryLimit', 0);
        $this->assertSame(['v0', 'v1', 'v2', 'v3'], array_column($db->find('t', 0), 'v'), 'the answers never depend on it');
    }
}
