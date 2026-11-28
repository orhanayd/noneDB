<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * What an undo drops and counts again (docs/ARCHITECTURE.md "Rollback", DURABILITY.md §2): only what the write touched,
 * the segments it appended to (their key indexes, field and spatial indexes, counters) and what spans them (the shard
 * list, the global indexes). Everything else the process holds stays, and the answers after the undo are those of the
 * data before the write, in this process and in a new one. The model: 10 shards of 20 records, record k in shard
 * intdiv(k, 20), every record ['code' => "c{k}", 'balance' => 100].
 */
class RollbackCostTest extends RegressionTestCase
{
    private const SHARDS = 10;
    private const SIZE = 20;

    private function filled(bool $sharded, bool $unique = false): \noneDB
    {
        $db = $this->db(['shardingEnabled' => $sharded, 'shardSize' => self::SIZE, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0]);
        $records = [];
        for ($k = 0; $k < self::SHARDS * self::SIZE; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $db->insert('w', $records);
        if ($unique) {
            $this->assertSame(['ok' => true], $db->setRules('w', ['unique' => ['code']]));
        }
        // Warm, as a long-running worker is: every segment's key index (and the field indexes) held
        $this->assertSame(self::SHARDS * self::SIZE, $db->count('w', ['balance' => 100]));
        if ($unique) {
            $this->assertCount(1, $db->find('w', ['code' => 'c150']));
        }
        return $db;
    }

    private static function loads(): int
    {
        return Testing::get('indexStats')['loads'];
    }

    /** Key index looks: those the process held (hits) and those it had to read (misses) */
    private static function looks(): int
    {
        return Testing::get('metrics')['hits'] + Testing::get('metrics')['misses'];
    }

    /**
     * The model's answers: every record as it was, the counters of the shard list, a lookup by index and the unique
     * rule; then the same in a new process
     */
    private function assertUnchanged(\noneDB $db, bool $sharded, string $case, int $total = self::SHARDS * self::SIZE): void
    {
        $this->assertSame($total, $db->count('w'), "$case: count");
        $this->assertSame($total, $db->count('w', ['balance' => 100]), "$case: every balance as before");
        foreach ([7, 45, 150, $total - 1] as $k) {
            $this->assertSame(['code' => "c$k", 'balance' => 100, 'key' => $k], $db->first('w', ['key' => $k]), "$case: record $k");
        }
        $this->assertSame([], $db->find('w', ['key' => [$total, $total + 1]]), "$case: no record past the last");
        $info = $db->getShardInfo('w');
        $this->assertSame($total, $info['totalRecords'], "$case: totalRecords");
        if ($sharded) {
            $this->assertSame(0, $info['deletedCount'], "$case: deletedCount");
        }
        $child = $this->runChild('$db = ' . $this->childDb() . ";\n"
            . "\$info = \$db->getShardInfo('w');\n"
            . "echo json_encode([\$db->count('w'), \$db->count('w', ['balance' => 100]), \$info['totalRecords'], \$info['deletedCount'] ?? 0, \$db->first('w', ['key' => 7]), \$db->find('w', ['key' => [$total]])]);");
        $this->assertSame([$total, $total, $total, 0, ['code' => 'c7', 'balance' => 100, 'key' => 7], []], json_decode($child, true), "$case: a new process ($child)");
    }

    public static function layouts(): array
    {
        return ['single' => [false], 'sharded' => [true]];
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aTransactionThatThrowsLoadsTheKeyIndexOfTheShardItWroteOnly(bool $sharded): void
    {
        $db = $this->filled($sharded);
        $loads = self::loads();
        $looks = null;
        try {
            $db->transaction(['w'], function (\noneDB $t) use (&$looks) {
                $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]]);
                $looks = self::looks(); // the key indexes the undo looks at from here
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        // The sharded undo counts the written shard again from its key index (one look), and no other shard; the single
        // layout has no counters to count
        $this->assertSame($sharded ? 1 : 0, self::looks() - $looks, 'the key indexes the undo looks at');
        $this->assertSame(['transaction', 'rolled_back'], [$db->getDurability()['lastOperation']['op'], $db->getDurability()['lastOperation']['outcome']]);
        // The record of the touched segment and one of a segment nobody wrote
        $this->assertSame(100, $db->first('w', ['key' => 7])['balance']);
        $this->assertSame(100, $db->first('w', ['key' => 150])['balance']);
        $this->assertSame(1, self::loads() - $loads, 'the undo and the reads after it load the key index of the written segment only');
        $this->assertUnchanged($db, $sharded, 'transaction');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aRefusedBulkWriteLoadsTheKeyIndexOfTheShardItWroteOnly(bool $sharded): void
    {
        $db = $this->filled($sharded, true);
        $loads = self::loads();
        $result = $db->bulkWrite('w', [
            ['update', ['key' => 7], ['set' => ['balance' => 1]]],
            ['insert', ['code' => 'c150', 'balance' => 100]],
        ]);
        $this->assertSame(['results' => [], 'error' => "unique: 'code' already holds \"c150\"", 'op' => 1], $result);
        $this->assertSame(100, $db->first('w', ['key' => 7])['balance']);
        $this->assertSame(100, $db->first('w', ['key' => 150])['balance']);
        $this->assertSame(1, self::loads() - $loads, 'the undo and the reads after it load the key index of the written segment only');
        $this->assertSame(['key' => 7], array_intersect_key($db->first('w', ['code' => 'c7']), ['key' => 1]), 'a lookup by index');
        $this->assertUnchanged($db, $sharded, 'bulkWrite');
        // The unique rule after the undo: what the records hold is held, the refused value of nobody else is free
        $this->assertSame(['n' => 0, 'error' => "unique: 'code' already holds \"c150\""], $db->insert('w', ['code' => 'c150', 'balance' => 100]));
        $inserted = $db->insert('w', ['code' => 'fresh', 'balance' => 100]);
        $this->assertSame(1, $inserted['n']);
        $this->assertSame([$inserted['keys'][0]], array_column($db->find('w', ['code' => 'fresh']), 'key'));
    }

    /**
     * A plain update over several shards that the unique rule refuses at its second record: the first shard was
     * written, the second not yet, the others never
     * @test
     * @dataProvider layouts
     */
    public function aRefusedUpdateOverSeveralShardsLoadsTheKeyIndexesOfTheShardsItWroteOnly(bool $sharded): void
    {
        $db = $this->filled($sharded, true);
        $loads = self::loads();
        $result = $db->update('w', [['key' => [5, 45]], ['set' => ['code' => 'X']]]);
        $this->assertSame(['n' => 0, 'error' => "unique: 'code' already holds \"X\""], $result);
        $this->assertSame(100, $db->first('w', ['key' => 150])['balance']);
        $this->assertSame([5], array_column($db->find('w', ['code' => 'c5']), 'key'));
        $this->assertSame([45], array_column($db->find('w', ['code' => 'c45']), 'key'));
        // Segments the write could have written: shard 0 (key 5) and shard 2 (key 45); in the single layout one
        $this->assertLessThanOrEqual($sharded ? 2 : 1, self::loads() - $loads, 'only the key indexes of the written segments are loaded again');
        $this->assertSame([], $db->find('w', ['code' => 'X']), 'the refused value is held by no record');
        $this->assertUnchanged($db, $sharded, 'update');
        $inserted = $db->insert('w', ['code' => 'X', 'balance' => 100]);
        $this->assertSame(1, $inserted['n'], 'nobody holds the refused value');
    }

    /**
     * A plain insert over two new shards (keys 200..224: shard 10 gets 20, shard 11 five) that fails right after its
     * first append: its keys were reserved in the counters of both shards before that append, and shard 11 was never
     * written. The undo cuts shard 10 back; the answers are those of the data before the write (the reserved keys stay
     * unused, STORAGE_FORMAT.md: the next key never goes back), in this process and in a new one
     * @test
     */
    public function aPlainInsertOverTwoNewShardsThatFailsAfterItsFirstAppendIsUndone(): void
    {
        $db = $this->filled(true, true);
        $records = [];
        for ($i = 0; $i < 25; $i++) {
            $records[] = ['code' => "n$i", 'balance' => 100];
        }
        $appends = 0;
        $this->setFaultHook(function (string $point, array $context) use (&$appends) {
            if ($point === 'append:after' && ($context['db'] ?? null) === 'w' && ++$appends === 1) {
                throw new \RuntimeException('after the first append');
            }
        });
        try {
            $db->insert('w', $records);
            $this->fail('the fault');
        } catch (\RuntimeException $e) {
            $this->assertSame('after the first append', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame(1, $appends, 'one append, to shard 10');
        $this->assertSame([], $db->find('w', ['key' => range(200, 224)]));
        $this->assertSame([], $db->find('w', ['code' => 'n0']), 'the index holds no undone record');
        $this->assertSame([], $db->find('w', ['code' => 'n24']));
        $this->assertUnchanged($db, true, 'insert over two shards');
        $inserted = $db->insert('w', ['code' => 'n0', 'balance' => 100]);
        $this->assertSame(1, $inserted['n'], 'the undone record\'s unique value is free');
        $this->assertGreaterThanOrEqual(225, $inserted['keys'][0], 'no reserved key is given again');
        $this->assertSame(self::SHARDS * self::SIZE + 1, $db->getShardInfo('w')['totalRecords']);
        $this->assertSame(self::SHARDS * self::SIZE + 1, $db->count('w'));
    }

    /**
     * A transaction that throws, whose undo cut every file back and whose last step (the End write that closes the
     * journal) fails: the database is pending (DURABILITY.md §3.1), and nothing of the write is ever seen, in this
     * process (whatever it kept of the shards nobody wrote) and in a new one
     * @test
     */
    public function anUndoWhoseCloseFailsLeavesThePendingDatabaseRight(): void
    {
        $db = $this->filled(true, true);
        $this->setFaultHook(function (string $point) {
            if ($point === 'txn:close') {
                throw new \RuntimeException('the close');
            }
        });
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70, 'code' => 'moved']]])['n']);
                $this->assertSame(['n' => 1], $t->delete('w', ['key' => [45]]));
                $this->assertSame([200], $t->insert('w', ['code' => 'n0', 'balance' => 100])['keys']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'rolled_back', true], [$last['op'], $last['outcome'], $last['pendingRecovery']]);
        foreach (['c7' => [7], 'c45' => [45], 'c150' => [150], 'moved' => [], 'n0' => []] as $code => $keys) {
            $this->assertSame($keys, array_column($db->find('w', ['code' => $code]), 'key'), "code $code");
        }
        $this->assertUnchanged($db, true, 'pending');
        $this->assertSame(['n' => 0, 'error' => "unique: 'code' already holds \"c150\""], $db->insert('w', ['code' => 'c150', 'balance' => 100]));
    }

    /**
     * After the undo of a write to shards 0 and 2 (and a new shard), what the process kept of the other shards serves
     * what comes next: a write of another process to shard 7, writes of this process to shards 7 and 8, lookups by
     * index and the unique rule, a compaction, a backup and its restore. The model: the records of filled() with those
     * writes applied
     * @test
     */
    public function whatAnUndoKeptServesTheWritesReadsAndMaintenanceAfterIt(): void
    {
        $db = $this->filled(true, true);
        $this->assertSame([150], array_column($db->find('w', ['code' => 'c150']), 'key'));
        $this->assertSame([170], array_column($db->find('w', ['code' => 'c170']), 'key'));
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['code' => 'moved']]])['n']);
                $this->assertSame(['n' => 1], $t->delete('w', ['key' => [45]]));
                $this->assertSame([200], $t->insert('w', ['code' => 'n0', 'balance' => 100])['keys']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        // Another process writes to shard 7 (its key index here is the one the undo kept)
        $this->runChild('$db = ' . $this->childDb() . ";\n"
            . "\$db->update('w', [['key' => 150], ['set' => ['code' => 'x150']]]);\n"
            . "\$db->delete('w', ['key' => [151]]);\n"
            . "echo json_encode(\$db->insert('w', ['code' => 'child', 'balance' => 100]));");
        $model = [];
        for ($k = 0; $k < self::SHARDS * self::SIZE; $k++) {
            $model[$k] = ['code' => "c$k", 'balance' => 100];
        }
        $model[150]['code'] = 'x150';
        unset($model[151]);
        $child = $db->find('w', ['code' => 'child']);
        $this->assertCount(1, $child);
        $this->assertGreaterThanOrEqual(201, $child[0]['key'], 'no key of the undone insert is given again');
        $model[$child[0]['key']] = ['code' => 'child', 'balance' => 100];
        // This process writes to shards 7 and 8
        $this->assertSame(1, $db->update('w', [['key' => 152], ['set' => ['balance' => 5]]])['n']);
        $model[152]['balance'] = 5;
        $this->assertSame(['n' => 1], $db->delete('w', ['key' => [170]]));
        unset($model[170]);
        $check = function (string $case) use ($db, &$model) {
            foreach (['c7' => [7], 'c45' => [45], 'moved' => [], 'n0' => [], 'c150' => [], 'x150' => [150], 'c151' => [], 'c152' => [152], 'c170' => [], 'c171' => [171]] as $code => $keys) {
                $this->assertSame($keys, array_column($db->find('w', ['code' => $code]), 'key'), "$case: code $code");
            }
            $this->assertSame(['n' => 0, 'error' => "unique: 'code' already holds \"x150\""], $db->insert('w', ['code' => 'x150']), "$case: unique");
            $all = [];
            foreach ($db->find('w', []) as $record) {
                $all[$record['key']] = array_diff_key($record, ['key' => 1]);
            }
            ksort($all);
            $expected = $model;
            ksort($expected);
            $this->assertSame($expected, $all, "$case: every record");
            $this->assertSame(count($model), $db->count('w'), "$case: count");
            $this->assertSame(count($model), $db->getShardInfo('w')['totalRecords'], "$case: totalRecords");
        };
        $check('after the writes');
        $compacted = $db->compact('w');
        $this->assertSame([true, count($model)], [$compacted['success'], $compacted['totalRecords']], 'the compaction');
        $check('after the compaction');
        $dir = $this->testDbDir . '../' . basename(rtrim($this->testDbDir, '/')) . '-backup-' . getmypid();
        try {
            $this->assertSame(count($model), $db->backup('w', $dir)['records']);
            $db->restore($dir, 'w');
            $check('after the restore');
        } finally {
            $this->removeDirectoryTree($dir);
        }
    }

    /**
     * The key index the undo drops was due for decoding (docs/ARCHITECTURE.md "Memory", §6.4: in a database of few
     * segments a body over 64 KiB is decoded at the start of the database's next operation): after the undo it is
     * decoded once it was loaded again, at the start of the operation after that load, never before
     * @test
     */
    public function aDroppedKeyIndexIsDecodedAsTheRuleSaysAfterItsNextLoad(): void
    {
        $db = $this->db(['shardingEnabled' => false, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0]);
        $records = [];
        for ($k = 0; $k < 6000; $k++) { // 12 bytes a key: a body of 72 000 bytes
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $db->insert('w', $records);
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0]);
        $decodes = Testing::get('indexStats')['keyDecodes'];
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']); // loads main
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame(100, $db->first('w', ['key' => 7])['balance']); // loads main again
        $this->assertSame(0, Testing::get('indexStats')['keyDecodes'] - $decodes, 'nothing decoded before the operation after the load');
        $this->assertSame(100, $db->first('w', ['key' => 150])['balance']);
        $this->assertSame(1, Testing::get('indexStats')['keyDecodes'] - $decodes, 'decoded at the start of the next operation');
    }

    /**
     * A write buffer holds records (bufferEnabled) when a transaction, which flushes it first, writes and throws: the
     * records of the buffer are kept, in this process and in a new one, and the count of what is buffered is right
     * @test
     */
    public function anUndoAfterAFlushOfTheBufferKeepsItsRecords(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => self::SIZE, 'bufferEnabled' => true, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $records = [];
        for ($k = 0; $k < 60; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $this->assertSame(60, $db->insert('w', $records)['n']);
        $this->assertSame(60, $db->count('w'));
        foreach ([1, 2] as $round) {
            $this->assertSame(1, $db->insert('w', ['code' => "b$round", 'balance' => 100])['n']); // buffered
            try {
                $db->transaction(['w'], function (\noneDB $t) {
                    $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                    throw new \DomainException('taken back');
                });
                $this->fail('the exception of the callback');
            } catch (\DomainException $e) {
                $this->assertSame('taken back', $e->getMessage());
            }
            $this->assertSame(60 + $round, $db->count('w'), "round $round: count");
            $this->assertSame(100, $db->first('w', ['key' => 7])['balance']);
            $this->assertCount(1, $db->find('w', ['code' => "b$round"]), "round $round: the buffered record");
            $child = $this->runChild('$db = ' . $this->childDb(['bufferEnabled' => true]) . ";\necho json_encode([\$db->count('w'), count(\$db->find('w', ['code' => 'b$round']))]);");
            $this->assertSame([60 + $round, 1], json_decode($child, true), "round $round: a new process ($child)");
        }
    }

    /**
     * A field named as a shard is (s1): its global index is indexes/s1.gfx beside shard 1's files, and it is the global
     * index of every shard, which the undo of a write to shard 0 drops. A delete and an update of shard 0 taken back:
     * their values are found again, and the unique rule holds them
     * @test
     */
    public function theGlobalIndexOfAFieldNamedAsAShardIsDropped(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => self::SIZE, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0]);
        $records = [];
        for ($k = 0; $k < self::SHARDS * self::SIZE; $k++) {
            $records[] = ['s1' => "c$k", 'balance' => 100];
        }
        $db->insert('w', $records);
        $this->assertSame(['ok' => true], $db->setRules('w', ['unique' => ['s1']]));
        for ($i = 0; $i < 3; $i++) {
            // warm: the global index and its exact map held
            $this->assertSame([5], array_column($db->find('w', ['s1' => 'c5']), 'key'));
            $this->assertSame([150], array_column($db->find('w', ['s1' => 'c150']), 'key'));
        }
        foreach (['delete' => fn (\noneDB $t) => $t->delete('w', ['key' => [5]]),
                  'update' => fn (\noneDB $t) => $t->update('w', [['key' => 5], ['set' => ['s1' => 'moved']]])] as $what => $write) {
            try {
                $db->transaction(['w'], function (\noneDB $t) use ($write) {
                    $this->assertSame(1, $write($t)['n']);
                    $this->assertSame([], $t->find('w', ['s1' => 'c5']));
                    throw new \DomainException('taken back');
                });
                $this->fail('the exception of the callback');
            } catch (\DomainException $e) {
                $this->assertSame('taken back', $e->getMessage());
            }
            $this->assertSame([5], array_column($db->find('w', ['s1' => 'c5']), 'key'), "$what: found again");
            $this->assertSame([], $db->find('w', ['s1' => 'moved']), "$what: the undone value");
            $this->assertSame(['n' => 0, 'error' => "unique: 's1' already holds \"c5\""], $db->insert('w', ['s1' => 'c5']), "$what: held");
        }
    }

    /**
     * The same field named s1, its global index lost and made again inside a write after the write's delete took 'a'
     * out of shard 0 (as RollbackDerivedFilesTest does with a field v): what the process holds of it says shard 0 holds
     * no 'a', and the undo of the write to shard 0 drops it (a global index is of every shard)
     * @test
     */
    public function aGlobalIndexMadeInsideTheWriteIsDroppedWhateverItsFieldIsNamed(): void
    {
        $config = ['shardSize' => 2, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('t', array_map(fn ($v) => ['s1' => $v, 'n' => 'x'], ['a', 'b', 'c', 'd', 'e', 'f']));
        $this->assertTrue($db->createFieldIndex('t', 's1')['success']);
        $this->assertCount(1, $db->find('t', ['s1' => 'a']));
        $gfx = $this->dbPath('t', 'gfx', 's1');
        $this->assertSame('s1.gfx', basename($gfx));
        $this->assertTrue(unlink($gfx));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $result = $db->bulkWrite('t', [
            ['delete', ['key' => 0]],
            ['update', ['s1' => 'c'], ['inc' => ['n' => 1]]], // found through the indexes (the global one made again), then refused
        ]);
        $this->assertSame(['results' => [], 'error' => "inc: 'n' of record 2 is not a number", 'op' => 1], $result);
        $this->assertFileDoesNotExist($gfx, 'made inside the write, removed by its undo');
        foreach (['a' => 0, 'b' => 1, 'c' => 2, 'f' => 5] as $value => $key) {
            $this->assertSame([['s1' => $value, 'n' => 'x', 'key' => $key]], $db->find('t', ['s1' => $value]), "find s1=$value");
        }
        $this->assertSame(6, $db->count('t'));
    }

    /**
     * Work that replaces a data file (a compaction) appends nothing: when it fails after the replacement, the undo has
     * no mark that names the file, and what the process holds of it must go all the same
     * @test
     * @dataProvider layouts
     */
    public function aCompactionThatFailsAfterItReplacedTheFileForgetsWhatItHeld(bool $sharded): void
    {
        $db = $this->filled($sharded);
        $this->assertSame(['n' => 10], $db->delete('w', ['key' => range(0, 9)]));
        $this->assertSame(190, $db->count('w', ['balance' => 100]));
        $this->setFaultHook(function (string $point) {
            if ($point === 'compact:replaced') {
                throw new \RuntimeException('after the replacement');
            }
        });
        try {
            $db->compact('w');
            $this->fail('the fault');
        } catch (\RuntimeException $e) {
            $this->assertSame('after the replacement', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        foreach ([10, 15, 19, 150] as $k) {
            $this->assertSame(['code' => "c$k", 'balance' => 100, 'key' => $k], $db->first('w', ['key' => $k]), "record $k");
        }
        $this->assertSame([], $db->find('w', ['key' => [0, 5, 9]]));
        $this->assertSame(190, $db->count('w', ['balance' => 100]));
        $this->assertSame(190, $db->getShardInfo('w')['totalRecords']);
    }

    /**
     * A transaction whose insert made a new shard (the last one was full), then threw
     * @test
     */
    public function aWriteThatMadeANewShardIsUndoneWithItsShard(): void
    {
        $db = $this->filled(true, true);
        $this->assertSame(self::SHARDS, $db->getShardInfo('w')['shards']);
        $loads = null;
        try {
            $db->transaction(['w'], function (\noneDB $t) use (&$loads) {
                $this->assertSame([200, 201, 202], $t->insert('w', [['code' => 'n0', 'balance' => 100], ['code' => 'n1', 'balance' => 100], ['code' => 'n2', 'balance' => 100]])['keys']);
                $this->assertSame(203, $t->count('w'));
                $loads = self::loads(); // what the undo loads from here
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame([], $db->find('w', ['key' => [200, 201, 202]]));
        $this->assertSame(100, $db->first('w', ['key' => 150])['balance']);
        $this->assertLessThanOrEqual(1, self::loads() - $loads, 'the undo and the reads after it read the new shard\'s key index only');
        $this->assertSame([], $db->find('w', ['code' => 'n1']), 'the index holds no undone record');
        $this->assertUnchanged($db, true, 'new shard');
        $inserted = $db->insert('w', ['code' => 'n1', 'balance' => 100]);
        $this->assertSame(1, $inserted['n'], 'the undone record\'s unique value is free');
        $this->assertGreaterThanOrEqual(200, $inserted['keys'][0], 'no key of a record that is there');
        $this->assertSame(self::SHARDS * self::SIZE + 1, $db->getShardInfo('w')['totalRecords']);
    }
}
