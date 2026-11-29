<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * What an undo drops and counts again (docs/ARCHITECTURE.md "Rollback", DURABILITY.md §2): only what the write touched,
 * the segments it appended to (their key indexes, field and spatial indexes, counters) and what spans them (the shard
 * list, the global indexes). Everything else the process holds stays, and the answers after the undo are those of the
 * data before the write, in this process and in a new one. The model: 10 shards of 20 records, record k in shard
 * intdiv(k, 20), every record ['code' => "c{k}", 'balance' => 100]; for the single layout's own cost (its only segment
 * is the written one) BIG records in one segment (bigSingle()), each such test in a process of its own (megabytes).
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
    public function aTransactionThatThrowsLoadsNoKeyIndexAgain(bool $sharded): void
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
        // The written segment's key index is kept too: its checkpoint ends before the cut (Checkpoints::dropUndone())
        $this->assertSame(0, self::loads() - $loads, 'the undo and the reads after it load no key index');
        $this->assertUnchanged($db, $sharded, 'transaction');
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aRefusedBulkWriteLoadsNoKeyIndexAgain(bool $sharded): void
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
        $this->assertSame(0, self::loads() - $loads, 'the undo and the reads after it load no key index');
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
     * The key index the undo keeps was due for decoding (docs/ARCHITECTURE.md "Memory", §6.4: in a database of few
     * segments a body over 64 KiB is decoded at the start of the database's next operation): the undo neither decodes
     * it nor loads it again, and it is decoded at the start of the operation after the one that loaded it
     * @test
     */
    public function aKeptKeyIndexIsDecodedAsTheRuleSays(): void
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
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']); // loads main
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame([1, 0], [self::loads() - $loads, Testing::get('indexStats')['keyDecodes'] - $decodes], 'the load of the transaction, nothing decoded');
        $this->assertSame(100, $db->first('w', ['key' => 7])['balance']);
        $this->assertSame([1, 1], [self::loads() - $loads, Testing::get('indexStats')['keyDecodes'] - $decodes], 'not loaded again, decoded at the start of the next operation');
        $this->assertSame(100, $db->first('w', ['key' => 150])['balance']);
        $this->assertSame([1, 1], [self::loads() - $loads, Testing::get('indexStats')['keyDecodes'] - $decodes], 'once');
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
     * A spatial field named as a shard is (s1): its global index is spatial/s1.grx beside the trees of shard 1
     * (spatial/s1.s1.rx), and it is the index of every shard. A write to the last shard (keys 4 and 5) brings its only
     * far point near, a spatial query inside the write makes the lost tree of that shard again over that line (the box
     * of the shard in the global index, held in memory until the session ends, shrinks), and the write is refused.
     * The undo drops the global index at once: a spatial query later in the same session (code that runs inside a
     * session, as an error handler may: the session hook) answers from the data after the undo (DURABILITY.md §4).
     * The case of RollbackDerivedFilesTest::theBoxesOfARolledBackWriteDoNotAnswerLaterInItsSession, with the field
     * named s1. Expected: key 5 is the only point in the far box, in the same session, the next one, another process
     * @test
     */
    public function theGlobalSpatialIndexOfAFieldNamedAsAShardGoesWithTheUndoAtOnce(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to query inside a session');
        $point = function (float $lon, float $lat): array {
            return ['type' => 'Point', 'coordinates' => [$lon, $lat]];
        };
        $config = ['shardSize' => 2, 'autoCompactThreshold' => 1000];
        $db = $this->db($config);
        // keys 0 to 4 on a line near the origin, key 5 far away; keys 4 and 5 are the last shard (2)
        $this->assertSame(6, $db->insert('t', [
            ['n' => 'x', 's1' => $point(0.5, 0.5)], ['n' => 'x', 's1' => $point(1.5, 0.5)],
            ['n' => 'x', 's1' => $point(2.5, 0.5)], ['n' => 'x', 's1' => $point(3.5, 0.5)],
            ['n' => 'x', 's1' => $point(4.5, 0.5)], ['n' => 'x', 's1' => $point(60.5, 60.5)],
        ])['n']);
        $this->assertTrue($db->createSpatialIndex('t', 's1')['success']);
        $this->assertSame('s1.grx', basename($this->dbPath('t', 'grx', 's1')));
        $far = function (\noneDB $db): array {
            $keys = array_column($db->withinBBox('t', 's1', 59.0, 59.0, 61.0, 61.0), 'key');
            sort($keys);
            return $keys;
        };
        $this->assertSame([5], $far($db), 'every index file exists');
        // The tree of the last shard is lost, and no process holds it: the query inside the write makes it again
        unset($db);
        $rx = $this->dbPath('t', 'rx', 's1', 2);
        $this->assertTrue(unlink($rx));
        \noneDB::clearStaticCache();
        $db = $this->db($config);

        $appends = 0;
        $inside = null;
        $this->setFaultHook(function (string $at) use ($db, &$appends, &$inside) {
            if ($at === 'append:after' && ++$appends === 2) {
                $inside = array_column($db->withinBBox('t', 's1', -1.0, -1.0, 10.0, 1.0), 'key');
            }
        });
        $result = null;
        $later = null;
        $done = false;
        Testing::set('sessionHook', function ($at, $dbname) use (&$done, &$result, &$later, $db, $far, $point) {
            if ($at === 'begin' && $dbname === 't' && !$done) {
                $done = true;
                $result = $db->bulkWrite('t', [
                    ['update', ['key' => 5], ['set' => ['s1' => $point(9.5, 0.5)]]],  // the far point comes near
                    ['update', ['key' => 4], ['set' => ['p' => str_repeat('p', 300)]]],
                    ['update', ['key' => 0], ['inc' => ['n' => 1]]],                  // refused: n is no number
                ]);
                $later = $far($db);
            }
        });
        try {
            $this->assertSame(6, $db->count('t'), 'the operation whose session the hook runs in');
        } finally {
            Testing::set('sessionHook', null);
            $this->setFaultHook(null);
        }
        $this->assertTrue($done, 'the hook ran inside the session');
        $this->assertSame(['results' => [], 'error' => "inc: 'n' of record 0 is not a number", 'op' => 2], $result);
        sort($inside);
        $this->assertSame([0, 1, 2, 3, 4, 5], $inside, 'the query inside the write saw the point where the write had put it');
        $this->assertSame([5], $later, 'the same session, after the undo');
        $this->assertSame([5], $far($db), 'the next session');
        \noneDB::clearStaticCache();
        $this->assertSame([5], $far($this->db($config)), 'another process');
    }

    /**
     * A write that appends to the write buffer and then fails: an update whose new value encodes itself
     * (JsonSerializable) by a buffered insert of the same database while the update encodes its line (under the
     * lock, inside the update's write), and the update's own append to the segment fails. The undo cuts the buffer back
     * with the segment, and what the process remembers of the buffer (where its last append ended, how many records it
     * holds: Buffer::insertBuffered() goes on from there without a look at the file) goes with it. The model: the
     * buffer holds no record after the undo, one after the next buffered insert (28 bytes), and it is flushed by the
     * insert that makes it hold the size limit (40 bytes here, `sizeLimit` of getBufferInfo()): the one after; this
     * process and a new one
     * @test
     * @dataProvider layouts
     */
    public function theBufferAppendOfAFailedWriteIsForgottenWithIt(bool $sharded): void
    {
        $config = ['shardingEnabled' => $sharded, 'shardSize' => self::SIZE, 'bufferEnabled' => true, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $records = [];
        for ($k = 0; $k < 40; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $this->assertSame(40, $db->insert('w', $records)['n']);
        $db->flush('w');
        $buffer = $this->dbPath('w', 'buffer');
        $this->assertSame(0, $db->getBufferInfo('w')['buffers']['main']['records'], 'every record is in the data');
        Testing::setOf($db, 'bufferSizeLimit', 40);
        $this->assertSame(40, $db->getBufferInfo('w')['sizeLimit']);
        $this->assertSame(28, strlen(json_encode(['code' => 'b1', 'balance' => 100]) . "\n"), 'a line of the buffer');
        $value = new class ($db) implements \JsonSerializable {
            public $inserted = null;
            private $db;
            public function __construct($db)
            {
                $this->db = $db;
            }
            public function jsonSerialize(): mixed
            {
                // Inside the write (the lock held, the update's scope open): a buffered insert, once
                $registry = Testing::get('lockRegistry');
                if ($this->inserted === null && !empty(array_filter(array_column($registry, 'scope')))) {
                    $this->inserted = $this->db->insert('w', ['code' => 'nested', 'balance' => 100]);
                }
                return 1;
            }
        };
        $appends = [];
        $this->setFaultHook(function (string $at, array $context) use (&$appends) {
            if ($at === 'append:after' && ($context['db'] ?? null) === 'w') {
                $appends[] = basename(dirname($context['path'])) . '/' . basename($context['path']);
                if (basename(dirname($context['path'])) === 'segments') {
                    throw new \RuntimeException('after the append to the segment');
                }
            }
        });
        try {
            $db->update('w', [['key' => 7], ['set' => ['x' => $value]]]);
            $this->fail('the fault');
        } catch (\RuntimeException $e) {
            $this->assertSame('after the append to the segment', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame(['n' => 1], $value->inserted, 'the buffered insert inside the write');
        $this->assertSame(['buffer/pending.jsonl', 'segments/' . ($sharded ? 's0' : 'main') . '.jsonl'], $appends, 'the buffer first, then the segment');
        // The undo took both back
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame([], $db->find('w', ['code' => 'nested']), 'the buffered insert is undone');
        $this->assertSame(40, $db->count('w'));
        clearstatcache(true, $buffer);
        $size = is_file($buffer) ? filesize($buffer) : 0;
        $this->assertSame(0, $size, 'the buffer is cut back');
        $end = Testing::get('bufferEnds')[$buffer] ?? null;
        $this->assertTrue($end === null || $end === $size, "where the process takes the buffer to end ($end) is where it ends ($size)");
        $counted = Testing::get('bufferCounts')[$buffer] ?? null;
        $this->assertTrue($counted === null || $counted[0] !== $size || $counted[1] === 0, 'the count the process holds for the buffer\'s size: ' . json_encode($counted));
        // The next buffered insert: one record in the buffer, 28 bytes, below the limit
        $this->assertSame(['n' => 1], $db->insert('w', ['code' => 'b1', 'balance' => 100]));
        $info = $db->getBufferInfo('w')['buffers']['main'];
        $this->assertSame([true, 28, 1], [$info['exists'], $info['size'], $info['records']], 'one record buffered, not flushed');
        // The one after it makes the buffer hold more than the limit: flushed
        $this->assertSame(['n' => 1], $db->insert('w', ['code' => 'b2', 'balance' => 100]));
        $this->assertSame(0, $db->getBufferInfo('w')['buffers']['main']['records'], 'flushed at the limit');
        $this->assertSame(42, $db->count('w'));
        $this->assertSame([[], 1, 1], [$db->find('w', ['code' => 'nested']), count($db->find('w', ['code' => 'b1'])), count($db->find('w', ['code' => 'b2']))]);
        $child = $this->runChild('$db = ' . $this->childDb(['bufferEnabled' => true, 'shardSize' => self::SIZE]) . ";\necho json_encode([\$db->count('w'), count(\$db->find('w', ['code' => 'nested'])), count(\$db->find('w', ['code' => 'b2']))]);");
        $this->assertSame([42, 0, 1], json_decode($child, true), "a new process ($child)");
    }

    /**
     * The checkpoints a write session writes at its end (docs/STORAGE_FORMAT.md §6.4: at the end of a session, past a
     * threshold, never per write): those of the segments it changed that need one, and of the segments this process
     * loaded with no checkpoint to continue (Checkpoints::checkpointTouchedSegments()). Single layout (the sharded undo
     * counts the shards it wrote again from their key indexes, which loads them anew): a transaction loads main, whose
     * checkpoint is lost (no checkpoint to continue), writes it and throws; the undo forgets main's key index. Then main
     * has a checkpoint again (an earlier one, of its first 100 lines, as a writer leaves one whose index the cache limit
     * dropped: 80 lines after it, past the threshold of 64 + 100 / 16), and a write that matches no record loads it: it
     * has a checkpoint to continue and the session changed nothing, so the session writes no checkpoint. The records
     * are those of the data before the transaction, in this process and in a new one
     * @test
     */
    public function anUndoneSegmentThatHasACheckpointAgainIsNotCheckpointedByAWriteThatDidNotChangeIt(): void
    {
        $config = ['shardingEnabled' => false, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $records = [];
        for ($k = 0; $k < 100; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $this->assertSame(100, $db->insert('w', $records)['n']);
        $kix = $this->dbPath('w', 'kix');
        $first = (string)file_get_contents($kix); // the checkpoint of the first 100 lines
        $this->assertSame(100, $this->readKeyIndexFile($kix)['header']['live']);
        $this->assertSame(80, $db->update('w', [['key' => range(0, 79)], ['set' => ['balance' => 1]]])['n']);
        // The checkpoint is lost, and no process holds the segment
        $this->assertTrue(unlink($kix));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 50], ['set' => ['balance' => 2]]])['n']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        // The segment has its earlier checkpoint again (it fits: the bytes it covers are as they were)
        $this->withoutCacheCheck('puts an earlier checkpoint of main back, as a writer whose index was dropped leaves one');
        $this->assertTrue(file_put_contents($kix, $first) > 0);
        $checkpoints = Testing::get('indexStats')['checkpoints'];
        $this->assertSame(0, $db->update('w', [['code' => 'none'], ['set' => ['balance' => 5]]])['n'], 'a write that matches no record');
        $this->assertSame(0, Testing::get('indexStats')['checkpoints'] - $checkpoints, 'the session wrote no checkpoint');
        $this->assertSame($first, (string)file_get_contents($kix), 'the checkpoint of main is the one it had');
        foreach ([[0, 1], [50, 1], [79, 1], [80, 100], [99, 100]] as [$k, $balance]) {
            $this->assertSame(['code' => "c$k", 'balance' => $balance, 'key' => $k], $db->first('w', ['key' => $k]), "record $k");
        }
        $this->assertSame(100, $db->count('w'));
        $this->assertSame(80, $db->count('w', ['balance' => 1]));
        $child = $this->runChild('$db = ' . $this->childDb(['shardingEnabled' => false]) . ";\necho json_encode([\$db->count('w'), \$db->count('w', ['balance' => 1]), \$db->first('w', ['key' => 50])]);");
        $this->assertSame([100, 80, ['code' => 'c50', 'balance' => 1, 'key' => 50]], json_decode($child, true), "a new process ($child)");
    }

    /** What the process holds (Testing) by the path of a file of generation $generation of the database w */
    private function entriesOfGeneration(\noneDB $db, int $generation): array
    {
        $dir = dirname($this->dbPath('w', 'lock')) . '/generations/' . $generation . '/';
        $held = [];
        foreach (['indexCache', 'verifiedIndexes', 'fieldIndexCache', 'spatialIndexCache', 'dataSizes', 'dataEpochs', 'writableIndexes', 'shardFilesUpTo'] as $cache) {
            foreach (array_keys((array)Testing::getOf($db, $cache)) as $key) {
                if (strncmp((string)$key, $dir, strlen($dir)) === 0) {
                    $held[] = $cache . ' ' . substr((string)$key, strlen($dir));
                }
            }
        }
        foreach (['cacheTouch'] as $cache) {
            foreach (array_keys((array)Testing::get($cache)) as $key) {
                if (strncmp((string)$key, $dir, strlen($dir)) === 0) {
                    $held[] = $cache . ' ' . substr((string)$key, strlen($dir));
                }
            }
        }
        return $held;
    }

    public static function switches(): array
    {
        return ['convertToSharded()' => [false], 'the switch an insert makes after its commit' => [true]];
    }

    /**
     * The switch to shards (a generation switch, STORAGE_FORMAT.md §5.2) that fails after its commit point and after
     * its CLEANUP removed generation 1 (the fault point generation:cleaned): convertToSharded() (its scope appended
     * nothing: the undo keeps of the segments it did not touch what describes files that are what they were,
     * docs/ARCHITECTURE.md "Rollback"), or the switch an insert makes once the database holds shardSize keys (a job
     * after the insert's commit, which runs it as work that replaces files: the undo forgets everything; the insert
     * itself is committed). The files of generation 1 are gone: nothing the process held of them stays, as nothing
     * stays of a dropped database or of a shard a compaction removed. The answers are the data's, now in shards
     * (three of 10, or one of 30), in this process and in a new one
     * @test
     * @dataProvider switches
     */
    public function aSwitchToShardsThatFailsAfterItsCleanupKeepsNothingOfTheOldGeneration(bool $byInsert): void
    {
        $size = $byInsert ? 30 : 10;
        $config = ['shardingEnabled' => $byInsert, 'shardSize' => $size, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $records = [];
        for ($k = 0; $k < 25; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $this->assertSame(25, $db->insert('w', $records)['n']);
        $this->assertTrue($db->createFieldIndex('w', 'code')['success']);
        // Warm: main's key index and field index held
        $this->assertSame([3], array_column($db->find('w', ['code' => 'c3']), 'key'));
        $this->assertSame(['code' => 'c3', 'balance' => 100, 'key' => 3], $db->first('w', ['key' => 3]));
        $this->assertSame('1', basename(dirname($this->dbPath('w', 'data'), 2)), 'generation 1 holds main');
        $this->assertNotSame([], $this->entriesOfGeneration($db, 1), 'the process holds what it read of generation 1');
        $fired = 0;
        $this->setFaultHook(function (string $at) use (&$fired) {
            if ($at === 'generation:cleaned') {
                $fired++;
                throw new \RuntimeException('after the cleanup');
            }
        });
        try {
            if ($byInsert) {
                // keys 25 to 29: the database holds 30 keys, the job after the commit switches it (its failure is logged)
                $more = [];
                for ($k = 25; $k < 30; $k++) {
                    $more[] = ['code' => "c$k", 'balance' => 100];
                }
                $this->assertSame(['n' => 5, 'keys' => range(25, 29)], $db->insert('w', $more));
            } else {
                $db->convertToSharded('w');
                $this->fail('the fault');
            }
        } catch (\RuntimeException $e) {
            $this->assertSame('after the cleanup', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame(1, $fired, 'the switch failed after its cleanup');
        $total = $byInsert ? 30 : 25;
        $home = dirname($this->dbPath('w', 'lock')) . '/';
        $this->assertDirectoryDoesNotExist($home . 'generations/1', 'the cleanup removed generation 1');
        $this->assertSame([], $this->entriesOfGeneration($db, 1), 'nothing of the files of generation 1 is held');
        $info = $db->getShardInfo('w');
        $this->assertSame([true, $byInsert ? 1 : 3, $total], [$info['sharded'], $info['shards'], $info['totalRecords']]);
        $this->assertSame([3], array_column($db->find('w', ['code' => 'c3']), 'key'));
        $this->assertSame([$total - 1], array_column($db->find('w', ['code' => 'c' . ($total - 1)]), 'key'));
        $this->assertSame(['code' => 'c17', 'balance' => 100, 'key' => 17], $db->first('w', ['key' => 17]));
        $this->assertSame($total, $db->count('w', ['balance' => 100]));
        $this->assertSame([], $this->entriesOfGeneration($db, 1), 'nor after the reads');
        $child = $this->runChild('$db = ' . $this->childDb(['shardingEnabled' => $byInsert, 'shardSize' => $size]) . ";\necho json_encode([\$db->count('w'), \$db->getShardInfo('w')['shards'], array_column(\$db->find('w', ['code' => 'c" . ($total - 1) . "']), 'key')]);");
        $this->assertSame([$total, $byInsert ? 1 : 3, [$total - 1]], json_decode($child, true), "a new process ($child)");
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

    private const BIG = 24000; // 12 bytes a key: a checkpoint body of 288 000 bytes, held decoded (§6.4)
    private const BIG_CONFIG = ['shardingEnabled' => false, 'autoCompactThreshold' => 1000000, 'cacheMemoryLimit' => 0];

    /**
     * A database of the single layout with BIG records (record k: ['code' => "c{k}", 'balance' => 100]) and the unique
     * rule on code, warm as a long-running worker is: its key index held decoded. The lines after its checkpoint: two
     * committed updates of record 3 that leave it as it was, the insert of a record (key BIG) and its delete, so the
     * next key is BIG + 1. Returns the instance and the number of complete lines of the data file after the bytes the
     * checkpoint covers (the test's own reading of both files).
     */
    private function bigSingle(): array
    {
        $db = $this->db(self::BIG_CONFIG);
        $records = [];
        for ($k = 0; $k < self::BIG; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $db->insert('w', $records);
        $this->assertSame(['ok' => true], $db->setRules('w', ['unique' => ['code']]));
        $this->assertSame(1, $db->update('w', [['key' => 3], ['set' => ['balance' => 50]]])['n']);
        $this->assertSame(1, $db->update('w', [['key' => 3], ['set' => ['balance' => 100]]])['n']);
        $this->assertSame([self::BIG], $db->insert('w', ['code' => 'gone', 'balance' => 1])['keys']);
        $this->assertSame(['n' => 1], $db->delete('w', ['key' => [self::BIG]]));
        $this->assertSame(self::BIG, $db->count('w', ['balance' => 100]));
        $this->assertSame([150], array_column($db->find('w', ['code' => 'c150']), 'key'));
        $this->assertSame('', Testing::getOf($db, 'indexCache')[$this->dbPath('w', 'kix')]['kb'] ?? null, 'precondition: the key index is held decoded');
        $covered = $this->readKeyIndexFile($this->dbPath('w', 'kix'))['header']['s'];
        return [$db, substr_count((string)file_get_contents($this->dbPath('w', 'data')), "\n", $covered)];
    }

    /**
     * A write that wrote to w and was undone: records 7 and BIG - 1 (the first and the last block of the checkpoint)
     * and 3 (its last line after the checkpoint) changed, record 9 deleted; a transaction also inserts 300 records (keys
     * BIG + 1 to BIG + 300, past the checkpoint's last block) and changes the first of them
     */
    private function undoBig(\noneDB $db, string $undo): void
    {
        if ($undo === 'bulkWrite') {
            // Refused at its fifth entry, after the first four wrote
            $this->assertSame(['results' => [], 'error' => "unique: 'code' already holds \"c150\"", 'op' => 4], $db->bulkWrite('w', [
                ['update', ['key' => 7], ['set' => ['balance' => 1]]],
                ['update', ['key' => self::BIG - 1], ['set' => ['balance' => 1]]],
                ['update', ['key' => 3], ['set' => ['balance' => 1]]],
                ['delete', ['key' => 9]],
                ['insert', ['code' => 'c150', 'balance' => 100]],
            ]));
            return;
        }
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame(1, $t->update('w', [['key' => self::BIG - 1], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame(1, $t->update('w', [['key' => 3], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame(['n' => 1], $t->delete('w', ['key' => [9]]));
                $inserted = [];
                for ($i = 0; $i < 300; $i++) {
                    $inserted[] = ['code' => "n$i", 'balance' => 1];
                }
                $this->assertSame(range(self::BIG + 1, self::BIG + 300), $t->insert('w', $inserted)['keys']); // past the checkpoint's last block
                $this->assertSame(1, $t->update('w', [['key' => self::BIG + 1], ['set' => ['balance' => 2]]])['n']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
    }

    /**
     * The key index of w this process holds, against the test's model of the data file (Formats::segmentOfData()):
     * checked against the data, its entries, the bytes covered, live keys, next key, garbage lines and tombstones, and
     * $tl lines after the checkpoint
     */
    private function assertHeldIndexIsTheData(\noneDB $db, int $tl, string $case): void
    {
        $kix = $this->dbPath('w', 'kix');
        $index = Testing::getOf($db, 'indexCache')[$kix] ?? null;
        $this->assertIsArray($index, "$case: the key index is held");
        $this->assertArrayHasKey($kix, Testing::getOf($db, 'verifiedIndexes'), "$case: checked against its data file");
        $model = Formats::segmentOfData($this->dbPath('w', 'data'));
        [$offsets, $lengths] = Testing::callStatic('KeyIndex::locate', $index, null);
        $entries = [];
        foreach ($offsets as $key => $offset) {
            $entries[(int)$key] = [(int)$offset, (int)$lengths[$key]];
        }
        ksort($entries);
        $live = $model['live'];
        ksort($live);
        $this->assertTrue($entries === $live, "$case: the entries of the live keys");
        $this->assertSame(
            [$model['s'], count($model['live']), $model['n'], $model['d'], $model['t'], $tl],
            [$index['s'], $index['live'], $index['n'], $index['d'], $index['t'], $index['tl']],
            "$case: s, live, n, d, t, lines after the checkpoint"
        );
    }

    /** The answers of the model (every record as bigSingle() made it), a lookup by index and the unique rule */
    private function assertBigUnchanged(\noneDB $db, string $case): void
    {
        foreach ([3, 7, 9] as $k) {
            $this->assertSame(['code' => "c$k", 'balance' => 100, 'key' => $k], $db->first('w', ['key' => $k]), "$case: record $k");
        }
        $this->assertSame([], $db->find('w', ['key' => [self::BIG + 1, self::BIG + 300]]), "$case: no undone record");
        foreach (['c7' => [7], 'c9' => [9], 'n0' => [], 'n299' => [], 'gone' => []] as $code => $keys) {
            $this->assertSame($keys, array_column($db->find('w', ['code' => $code]), 'key'), "$case: a lookup by index of $code");
        }
        $this->assertUnchanged($db, false, $case, self::BIG);
        $this->assertSame(['n' => 0, 'error' => "unique: 'code' already holds \"c9\""], $db->insert('w', ['code' => 'c9', 'balance' => 100]), "$case: unique");
        // The next key is one more than the highest key of the lines (STORAGE_FORMAT.md §6.4 `n`): the undone insert's
        $this->assertSame([self::BIG + 1], $db->insert('w', ['code' => 'fresh', 'balance' => 100])['keys'], "$case: the next key");
        $this->assertSame([self::BIG + 1], array_column($db->find('w', ['code' => 'fresh']), 'key'), "$case: the new record by index");
    }

    public static function heldAs(): array
    {
        return ['decoded' => [false], 'body' => [true]];
    }

    public static function bigUndos(): array
    {
        return ['transaction' => ['transaction'], 'refused bulkWrite' => ['bulkWrite']];
    }

    /**
     * The undo of a write to a database of the single layout (its only segment is the written one) keeps the key index
     * the process holds: the checkpoint covers bytes before the cut and is the one the index was made from, so the
     * index is the checkpoint and the lines after it up to the cut (§6.4). No key index is loaded or decoded again; the
     * lines replayed are those after the checkpoint, once; the kept index is the latest one used (ARCHITECTURE.md
     * "Memory": the cache drops the least recently used first). The answers are those of the model, in this process
     * and in a new one.
     * @test
     * @runInSeparateProcess
     * @dataProvider bigUndos
     */
    public function anUndoInTheSingleLayoutLoadsNoKeyIndexAndReplaysOnlyTheLinesAfterItsCheckpoint(string $undo): void
    {
        [$db, $after] = $this->bigSingle();
        $this->assertSame(4, $after, 'precondition: four lines after the checkpoint');
        $kix = $this->dbPath('w', 'kix');
        $stats = Testing::get('indexStats');
        $this->undoBig($db, $undo);
        $touch = Testing::get('cacheTouch');
        $this->assertHeldIndexIsTheData($db, $after, $undo);
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(['code' => 'c9', 'balance' => 100, 'key' => 9], $db->first('w', ['key' => 9]));
        $this->assertSame(self::BIG, $db->count('w', ['balance' => 100]));
        $now = Testing::get('indexStats');
        $this->assertSame(0, $now['loads'] - $stats['loads'], 'the undo and the reads after it load no key index');
        $this->assertSame(0, $now['keyDecodes'] - $stats['keyDecodes'], 'nor decode one');
        $this->assertSame($after, $now['replayedLines'] - $stats['replayedLines'], 'the lines after the checkpoint are replayed, once');
        // Of the lines after the checkpoint (keys 3 and BIG) only key 3's is of a key the write wrote: one entry is kept
        $this->assertSame(1, $now['undoEntries'] - $stats['undoEntries'], 'only the entries of the keys taken back are kept');
        $this->assertSame($undo === 'bulkWrite' ? 4 : 305, $now['linesPastCuts'] - $stats['linesPastCuts'], 'the lines the write wrote are read before the cut, once');
        $this->assertArrayHasKey($kix, $touch, 'the kept key index has a time of use');
        $this->assertSame(max($touch), $touch[$kix], 'the kept key index is the latest used');
        $this->assertBigUnchanged($db, $undo);
    }

    /**
     * A transaction over two databases of the single layout that throws: both keep their key indexes
     * @test
     * @runInSeparateProcess
     */
    public function anUndoOfATransactionOverTwoDatabasesKeepsTheKeyIndexOfBoth(): void
    {
        [$db] = $this->bigSingle();
        $other = [];
        for ($k = 0; $k < 300; $k++) {
            $other[] = ['n' => $k];
        }
        $db->insert('v', $other);
        $this->assertSame(300, $db->count('v', ['n' => ['$gte' => 0]]));
        $this->assertSame(300, $db->count('v', ['n' => ['$gte' => 0]]));
        $loads = self::loads();
        try {
            $db->transaction(['w', 'v'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame(['n' => 1], $t->delete('v', ['key' => [5]]));
                $this->assertSame([300], $t->insert('v', ['n' => -1])['keys']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame(['n' => 5, 'key' => 5], $db->first('v', ['key' => 5]));
        $this->assertSame([], $db->find('v', ['key' => [300]]));
        $this->assertSame(300, $db->count('v'));
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(0, self::loads() - $loads, 'neither database loads its key index again');
        $this->assertBigUnchanged($db, 'two databases');
        $this->assertSame([300], $db->insert('v', ['n' => 300])['keys'], 'the next key of v: one more than its lines say');
    }

    /**
     * Another process wrote the database after this one warmed it; this one's transaction reads its lines and throws:
     * the undo keeps the key index, which holds the other process's write
     * @test
     * @runInSeparateProcess
     */
    public function anUndoAfterAnotherProcessWroteKeepsTheKeyIndexWithThatWrite(): void
    {
        [$db] = $this->bigSingle();
        $this->runChild('$db = ' . $this->childDb() . ";\n"
            . "echo json_encode(\$db->update('w', [['key' => 11], ['set' => ['balance' => 11]]]));");
        $loads = self::loads();
        $decodes = Testing::get('indexStats')['keyDecodes'];
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(11, $t->first('w', ['key' => 11])['balance']);
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame(['code' => 'c11', 'balance' => 11, 'key' => 11], $db->first('w', ['key' => 11]));
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(self::BIG - 1, $db->count('w', ['balance' => 100]));
        $this->assertSame([0, 0], [self::loads() - $loads, Testing::get('indexStats')['keyDecodes'] - $decodes], 'no key index loaded or decoded again');
        $child = $this->runChild('$db = ' . $this->childDb() . ";\n"
            . "echo json_encode([\$db->count('w'), \$db->first('w', ['key' => 7]), \$db->first('w', ['key' => 11])]);");
        $this->assertSame([self::BIG, ['code' => 'c7', 'balance' => 100, 'key' => 7], ['code' => 'c11', 'balance' => 11, 'key' => 11]], json_decode($child, true), "a new process ($child)");
    }

    /**
     * A checkpoint that covers bytes past the cut (written inside the write, put back in place before the cut, as a
     * process could find one): the index made from it describes the lines that are gone, so the undo drops the key
     * index, as it drops one whose checkpoint is not there; the next read loads it again. The index decoded, and held
     * as a body (a new instance)
     * @test
     * @runInSeparateProcess
     * @dataProvider heldAs
     */
    public function anUndoWhoseCheckpointCoversBytesPastTheCutDropsTheKeyIndex(bool $body): void
    {
        [$db] = $this->bigSingle();
        if ($body) {
            \noneDB::clearStaticCache();
            $db = $this->db(self::BIG_CONFIG);
        }
        $this->withoutCacheCheck('a checkpoint past the data is put in place by hand');
        $kix = $this->dbPath('w', 'kix');
        $saved = null;
        $this->setFaultHook(function (string $point, array $context) use ($db, $kix, &$saved) {
            if ($point === 'index:written' && $saved === null) {
                // The index past the write's lines checkpointed in the scope (a derived file the undo removes)
                (function () use ($kix) {
                    $index = $this->indexCache[$kix];
                    $this->writeCheckpoint('w', null, $index);
                })->call(Testing::service($db, 'writeCheckpoint'));
                $saved = file_get_contents($kix);
            } elseif ($point === 'rollback:truncate' && $saved !== null) {
                file_put_contents($kix, $saved);
            }
        });
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) use ($db, $kix, $body) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame($body, (Testing::getOf($db, 'indexCache')[$kix]['kb'] ?? '') !== '', 'precondition: held as a body or decoded');
                $this->assertSame(['n' => 1], $t->delete('w', ['key' => [9]]));
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertNotNull($saved, 'precondition: the checkpoint was written and put back');
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(['code' => 'c9', 'balance' => 100, 'key' => 9], $db->first('w', ['key' => 9]));
        $this->assertSame($body ? 2 : 1, self::loads() - $loads, 'the key index is loaded again (a new instance: the write loaded it first)');
        $this->assertBigUnchanged($db, 'checkpoint past the cut');
    }

    /**
     * The key index held as a checkpoint body (a new instance after the cache was dropped: the transaction loads it, a
     * body over 64 KiB is decoded at the start of the next operation, §6.4): the undo keeps the body and replays the
     * lines after the checkpoint on it, the next operation decodes it as the rule says
     * @test
     * @runInSeparateProcess
     */
    public function anUndoKeepsAKeyIndexHeldAsABodyAndReplaysTheLinesAfterItsCheckpoint(): void
    {
        [, $after] = $this->bigSingle();
        \noneDB::clearStaticCache();
        $db = $this->db(self::BIG_CONFIG);
        $loads = self::loads();
        $decodes = Testing::get('indexStats')['keyDecodes'];
        $pastCuts = Testing::get('indexStats')['linesPastCuts'];
        $this->undoBig($db, 'transaction');
        $this->assertNotSame('', Testing::getOf($db, 'indexCache')[$this->dbPath('w', 'kix')]['kb'] ?? '', 'the body is held');
        $this->assertSame(0, Testing::get('indexStats')['linesPastCuts'] - $pastCuts, 'no line past the cut is read for a body');
        $this->assertHeldIndexIsTheData($db, $after, 'body');
        $this->assertSame([1, 0], [self::loads() - $loads, Testing::get('indexStats')['keyDecodes'] - $decodes], 'the load of the transaction, nothing decoded');
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame([1, 1], [self::loads() - $loads, Testing::get('indexStats')['keyDecodes'] - $decodes], 'not loaded again, decoded at the start of the next operation');
        $this->assertBigUnchanged($db, 'body');
    }

    /**
     * Another process wrote every record and the checkpoint after it while this one held the key index as a body made
     * from the checkpoint before: the checkpoint on disk is not the one of the body, so the undo drops the index and
     * the next read loads it again
     * @test
     * @runInSeparateProcess
     */
    public function anUndoAfterAnotherProcessCheckpointedDropsAKeyIndexHeldAsTheOlderBody(): void
    {
        $this->bigSingle();
        \noneDB::clearStaticCache();
        $db = $this->db(self::BIG_CONFIG);
        $this->assertSame(['code' => 'c5', 'balance' => 100, 'key' => 5], $db->first('w', ['key' => 5])); // loads the body
        $kix = $this->dbPath('w', 'kix');
        $before = $this->readKeyIndexFile($kix)['header']['s'];
        $this->assertSame(self::BIG, json_decode($this->runChild('$db = ' . $this->childDb(self::BIG_CONFIG) . ";\n"
            . "echo json_encode(\$db->update('w', [['balance' => 100], ['set' => ['balance' => 5]]])['n']);"), true));
        $this->assertGreaterThan($before, $this->readKeyIndexFile($kix)['header']['s'], 'precondition: the other process wrote a checkpoint');
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) use ($db, $kix) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                $this->assertNotSame('', Testing::getOf($db, 'indexCache')[$kix]['kb'] ?? '', 'precondition: the older body is held');
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame(['code' => 'c7', 'balance' => 5, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(['code' => 'c9', 'balance' => 5, 'key' => 9], $db->first('w', ['key' => 9]));
        $this->assertSame(self::BIG, $db->count('w', ['balance' => 5]));
        $this->assertSame(1, self::loads() - $loads, 'loaded again');
    }

    /**
     * An undo whose lines past the cut are more than 1 MiB (Checkpoints::CHECKPOINT_BYTES): they are not read into
     * memory (ARCHITECTURE.md "Memory": nothing grows with the size of one write), so the decoded key index is dropped
     * and loaded again
     * @test
     * @runInSeparateProcess
     */
    public function anUndoOfMoreThanAMegabyteDropsTheDecodedKeyIndex(): void
    {
        [$db] = $this->bigSingle();
        $records = [];
        for ($i = 0; $i < 30000; $i++) {
            $records[] = ['code' => "m$i", 'balance' => 1, 'pad' => str_repeat('x', 20)];
        }
        $size = filesize($this->dbPath('w', 'data'));
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) use ($records, $size) {
                $this->assertSame(30000, $t->insert('w', $records)['n']);
                clearstatcache();
                $this->assertGreaterThan(1048576, filesize($this->dbPath('w', 'data')) - $size, 'precondition: more than 1 MiB written');
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame([], $db->find('w', ['key' => [self::BIG + 1, self::BIG + 30000]]));
        $this->assertSame(1, self::loads() - $loads, 'loaded again');
        $this->assertBigUnchanged($db, 'more than 1 MiB');
    }

    /**
     * A checkpoint of the sparse layout (most keys deleted: §6.4) is searched, not addressed by the key: the undo
     * drops the decoded key index, the next read loads it again
     * @test
     * @runInSeparateProcess
     */
    public function anUndoOverASparseCheckpointDropsTheDecodedKeyIndex(): void
    {
        $db = $this->db(self::BIG_CONFIG);
        $records = [];
        for ($k = 0; $k < self::BIG; $k++) {
            $records[] = ['code' => "c$k", 'balance' => 100];
        }
        $db->insert('w', $records);
        $gone = array_values(array_filter(range(0, self::BIG - 1), function (int $k) {
            return $k % 10 !== 0;
        }));
        $this->assertSame(['n' => count($gone)], $db->delete('w', ['key' => $gone]));
        $this->assertSame(self::BIG / 10, $db->count('w', ['balance' => 100]));
        $this->assertSame('sparse', $this->readKeyIndexFile($this->dbPath('w', 'kix'))['header']['layout'], 'precondition: a sparse checkpoint');
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 10], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame(['n' => 1], $t->delete('w', ['key' => [20]]));
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame(['code' => 'c10', 'balance' => 100, 'key' => 10], $db->first('w', ['key' => 10]));
        $this->assertSame(['code' => 'c20', 'balance' => 100, 'key' => 20], $db->first('w', ['key' => 20]));
        $this->assertSame(self::BIG / 10, $db->count('w', ['balance' => 100]));
        $this->assertSame(1, self::loads() - $loads, 'loaded again');
    }

    /**
     * A block of the checkpoint that no longer checks (its crc, §6.4) is never believed: the undo drops the decoded key
     * index; the next read loads it again, without the checkpoint
     * @test
     * @runInSeparateProcess
     */
    public function anUndoOverADamagedCheckpointBlockDropsTheDecodedKeyIndex(): void
    {
        [$db] = $this->bigSingle();
        $kix = $this->dbPath('w', 'kix');
        $bytes = file_get_contents($kix);
        $bytes[512 + 8 * 7] = chr(ord($bytes[512 + 8 * 7]) ^ 0x01); // the offset of key 7 in block 0
        file_put_contents($kix, $bytes);
        $loads = self::loads();
        $this->undoBig($db, 'transaction');
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(1, self::loads() - $loads, 'loaded again');
        $this->assertBigUnchanged($db, 'damaged block');
    }

    /**
     * The lines past the cut are not all there when the undo reads them (the data file was cut behind the process's
     * back inside the write): the undo drops the decoded key index, the next read loads it again
     * @test
     * @runInSeparateProcess
     */
    public function anUndoThatFindsTheLinesPastTheCutShortDropsTheDecodedKeyIndex(): void
    {
        [$db] = $this->bigSingle();
        $this->withoutCacheCheck('the data file is cut by hand inside the write');
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                $this->assertSame(['n' => 1], $t->delete('w', ['key' => [9]]));
                $data = $this->dbPath('w', 'data');
                clearstatcache();
                $fp = fopen($data, 'r+b');
                ftruncate($fp, filesize($data) - strlen('{"__nonedb_deleted":9}' . "\n"));
                fclose($fp);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame(['code' => 'c9', 'balance' => 100, 'key' => 9], $db->first('w', ['key' => 9]));
        $this->assertSame(['code' => 'c7', 'balance' => 100, 'key' => 7], $db->first('w', ['key' => 7]));
        $this->assertSame(1, self::loads() - $loads, 'loaded again');
        $this->assertBigUnchanged($db, 'short');
    }

    /**
     * A plain write (no journal: RollbackScope::rollbackScope()) that fails once it appended and stored its key index:
     * the undo keeps the decoded key index as a journaled one does. (One that fails between its append and storing the
     * index leaves none to keep: the writer holds the index alone meanwhile, Checkpoints::writableSegmentIndex().)
     * @test
     * @runInSeparateProcess
     */
    public function anUndoOfAPlainWriteThatFailedAfterItStoredItsKeyIndexKeepsIt(): void
    {
        [$db, $after] = $this->bigSingle();
        $stats = Testing::get('indexStats');
        $this->setFaultHook(function (string $point, array $context) {
            if ($point === 'index:written' && ($context['db'] ?? null) === 'w') {
                throw new \RuntimeException('after the append');
            }
        });
        try {
            $db->update('w', [['key' => [7, self::BIG - 1]], ['set' => ['balance' => 70]]]);
            $this->fail('the fault');
        } catch (\RuntimeException $e) {
            $this->assertSame('after the append', $e->getMessage());
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertHeldIndexIsTheData($db, $after, 'plain');
        $now = Testing::get('indexStats');
        $this->assertSame([0, 0, 2], [$now['loads'] - $stats['loads'], $now['keyDecodes'] - $stats['keyDecodes'], $now['linesPastCuts'] - $stats['linesPastCuts']], 'no load, no decode, the two lines the write wrote read before the cut');
        $this->assertBigUnchanged($db, 'plain');
    }

    /**
     * A damaged line between the checkpoint and the cut (bytes before a record of key 7, as a torn write leaves them:
     * STORAGE_FORMAT.md §6.1, the record at its end is salvaged): only a replay decides about it, so the undo drops the
     * decoded key index; the next read loads it again and salvages record 7 as before
     * @test
     * @runInSeparateProcess
     */
    public function anUndoOverADamagedLineBeforeTheCutDropsTheDecodedKeyIndex(): void
    {
        $this->bigSingle();
        $this->withoutCacheCheck('a damaged line is put in the data file by hand');
        file_put_contents($this->dbPath('w', 'data'), 'xx{"code":"c7","balance":42,"key":7}' . "\n", FILE_APPEND);
        \noneDB::clearStaticCache();
        $db = $this->db(self::BIG_CONFIG);
        $salvaged = ['code' => 'c7', 'balance' => 42, 'key' => 7];
        $this->assertSame($salvaged, $db->first('w', ['key' => 7]), 'precondition: record 7 salvaged');
        $this->assertSame(self::BIG - 1, $db->count('w', ['balance' => 100]));
        $this->assertSame('', Testing::getOf($db, 'indexCache')[$this->dbPath('w', 'kix')]['kb'] ?? null, 'precondition: the key index is held decoded');
        $loads = self::loads();
        try {
            $db->transaction(['w'], function (\noneDB $t) {
                $this->assertSame(1, $t->update('w', [['key' => 7], ['set' => ['balance' => 70]]])['n']);
                throw new \DomainException('taken back');
            });
            $this->fail('the exception of the callback');
        } catch (\DomainException $e) {
            $this->assertSame('taken back', $e->getMessage());
        }
        $this->assertSame($salvaged, $db->first('w', ['key' => 7]));
        $this->assertSame(1, self::loads() - $loads, 'loaded again');
    }

    /** 8 shards of 1000 records of about 300 bytes, every key index decoded (a filter reads every segment whole) */
    public static function pastCutPads(): array
    {
        return ['every file past the budget' => [260], 'every file under it, all of them over it' => [0]];
    }

    private function wideSharded(int $pad = 260): \noneDB
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 1000, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0]);
        $records = [];
        for ($k = 0; $k < 8000; $k++) {
            $records[] = ['code' => "c$k", 'balance' => $k === 7999 ? 100 : 50] + ($pad > 0 ? ['pad' => str_repeat('p', $pad)] : []);
        }
        foreach (array_chunk($records, 1000) as $chunk) {
            $db->insert('w', $chunk);
        }
        $this->assertSame(['ok' => true], $db->setRules('w', ['schema' => ['fields' => ['balance' => ['type' => 'int', 'max' => 100]]]]));
        $this->assertSame(7999, $db->count('w', ['balance' => 50]));
        $this->assertSame(7999, $db->count('w', ['balance' => 50]));
        return $db;
    }

    public static function unreadableAtTheUndo(): array
    {
        $committed = array_merge(range(0, 9), range(100, 109));
        return [
            // shard 0's key index read once (a body) and decoded at the transaction's start (16 segments or fewer)
            'a transaction, two shards' => [100, 150, $committed, 'transaction', [50, 120], 1, 60],
            // seventeen shards of 100 (each with its checkpoint): the key indexes stay bodies (more than 16 segments), the
            // undo replays shard 0's lines after its checkpoint
            'a transaction, seventeen shards' => [100, 1700, $committed, 'transaction', [50, 120], 1, 60],
            // a plain update refused in shard 2 after it wrote key 3 (shard 0) and key 120 (shard 1); key 3's committed
            // line lies between shard 0's checkpoint and the cut: an index kept without that line gives key 3 the line
            // of the checkpoint (shard 0 decoded by the second read)
            'a refused update, three shards' => [100, 250, $committed, 'update', [3, 120], 2, 60],
        ];
    }

    /**
     * @test An undo keeps a key index only when it read what it needs to the cut (found by a review: a body whose replay
     * could not read the data file kept the checkpoint alone, believed as checked; the process answered with older
     * records, and its next write cut the committed lines as a torn tail). A read that fails never stops the undo (the
     * write is undone, its answer is the refusal or the exception), and a shard whose file can't be read is not counted
     * as empty (the count is left to the next session). Here the data file of shard 0 can't be read from its cut to the
     * end of the undo: the records after it are those another process committed before, in this process and in a new
     * one after a write
     * @dataProvider unreadableAtTheUndo
     */
    public function anUndoKeepsNoKeyIndexItCouldNotReplayToTheCut(int $shardSize, int $records, array $committed, string $write, array $keys, int $reads, int $later): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('a file that cannot be read is not made with chmod here');
        }
        $config = ['shardSize' => $shardSize, 'autoCompactThreshold' => 1000000.0];
        $last = $records - 1;
        $this->assertSame('{"n":' . count($committed) . '}', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->insert("t", array_fill(0, ' . $records . ', ["v" => 0]));
            $db->update("t", [["key" => ' . $last . '], ["set" => ["v" => "x"]]]);
            echo json_encode($db->update("t", [["key" => ' . var_export($committed, true) . '], ["set" => ["v" => 1]]]));'));
        $db = $this->db($config);
        for ($i = 0; $i < $reads; $i++) {
            $this->assertSame(['v' => 0, 'key' => $keys[0] === 3 ? 50 : $keys[0]], $db->find('t', ['key' => $keys[0] === 3 ? 50 : $keys[0]])[0], 'precondition: this process holds the shard');
        }
        $made = null;
        $this->setFaultHook(function ($point, $context) use (&$made) {
            if ($point === 'rollback:truncate' && basename($context['file']) === 's1.jsonl') {
                $made = dirname($context['file']) . '/s0.jsonl'; // cut back a moment ago: now it can't be read
                chmod($made, 0200);
            }
        });
        try {
            if ($write === 'transaction') {
                try {
                    $db->transaction(['t'], function (\noneDB $t) use ($keys) {
                        $t->update('t', [['key' => $keys[0]], ['set' => ['v' => 7]]]);
                        $t->update('t', [['key' => $keys[1]], ['set' => ['v' => 7]]]);
                        throw new \DomainException('the callback gives up');
                    });
                    $this->fail('the transaction throws');
                } catch (\DomainException $e) {
                }
            } else {
                // Shards 0 and 1 are written, the last record (shard 2) refuses the increment
                $answer = $db->update('t', [['key' => [$keys[0], $keys[1], $last]], ['inc' => ['v' => 1]]]);
                $this->assertSame(0, $answer['n']);
                $this->assertIsString($answer['error'] ?? null);
            }
        } finally {
            $this->setFaultHook(null);
            if ($made !== null) {
                chmod($made, 0640);
                clearstatcache();
            }
        }
        $this->assertNotNull($made, 'the hook ran');
        $this->assertSame(['v' => 1, 'key' => 3], $db->find('t', ['key' => 3])[0] ?? null, 'the committed update, in this process');
        $this->assertSame(count($committed), $db->count('t', ['v' => 1]));
        $this->assertSame(1, $db->update('t', [['key' => $later], ['set' => ['v' => 9]]])['n']);
        $this->assertSame('[{"v":1,"key":3},' . count($committed) . ']', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode([$db->find("t", ["key" => 3])[0] ?? null, $db->count("t", ["v" => 1])]);'), 'and in a new process after a write');
    }

    /**
     * @test What the undo reads its lines with takes only whole lines of the segment (else the index goes and is loaded
     * again): Checkpoints::eachLineOf() refuses bytes that don't end with a line end and a line that is no record or
     * tombstone of the segment; replaySegment() refuses a file that holds less than the size it is given, as one it
     * can't open (a segment with fewer lines is never made of it)
     */
    public function theUndosLineReadersTakeOnlyWholeLines(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('lr', [['v' => 1], ['v' => 2]]);
        $lines = [];
        $collect = function (array $entry, int $offset) use (&$lines) {
            $lines[] = [$entry[0], $entry[1], $offset];
        };
        $whole = "{\"v\":1,\"key\":0}\n{\"__nonedb_deleted\":0}\n";
        $this->assertTrue(Testing::call($db, 'eachLineOf', $whole, 100, 0, null, $collect));
        // {"v":1,"key":0} is 15 bytes: the second line begins at 100 + 15 + 1
        $this->assertSame([['r', 0, 100], ['t', 0, 116]], $lines, 'every line, a record and a tombstone, at its offset');
        $this->assertTrue(Testing::call($db, 'eachLineOf', '', 0, 0, null, $collect), 'no bytes: no line');
        $this->assertFalse(Testing::call($db, 'eachLineOf', "{\"v\":1,\"key\":0}\n{\"v\":2,\"key\":1}", 0, 0, null, $collect), 'an unterminated last line');
        $this->assertFalse(Testing::call($db, 'eachLineOf', "{\"v\":1}\n", 0, 0, null, $collect), 'a line without a key');
        $this->assertFalse(Testing::call($db, 'eachLineOf', "{\"v\":1,\"key\":7}\n", 0, 0, 5, $collect), 'a key of another shard');
        $index = Testing::callStatic('KeyIndex::emptyIndex');
        $size = filesize($this->dbPath('lr', 'data'));
        try {
            Testing::call($db, 'replaySegment', 'lr', null, $index, $size + 10);
            $this->fail('a file shorter than the size given is refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be read to its end', $e->getMessage());
        }
    }

    public static function undoMemoryLimits(): array
    {
        return [
            'single, 40M' => [['shardingEnabled' => false], '40M'],
            'single, 44M' => [['shardingEnabled' => false], '44M'],
            'default settings, 36M' => [[], '36M'],
        ];
    }

    /**
     * @test docs/API.md update(): "Refused by a record, the whole call undone", also in a process whose memory_limit was
     * enough for the update itself (found by a review: the undo held the lines past its cuts as arrays, some 450 bytes a
     * line, before it cut anything; a process that died there left the refusal applied, one that died after the cut
     * gave no answer). 43 000 records, the last one refuses the increment: the answer is the refusal, and a new
     * process finds every record as it was
     * @dataProvider undoMemoryLimits
     */
    public function aLargeRefusedUpdateIsUndoneInAProcessThatHadTheMemoryForIt(array $config, string $limit): void
    {
        $out = $this->runChild('$db = ' . $this->childDb($config) . ';
            for ($i = 0; $i < 43000; $i += 4000) {
                $db->insert("m", array_fill(0, min(4000, 43000 - $i), ["n" => 1]));
            }
            $db->insert("m", ["n" => "x"]);
            for ($i = 0; $i < 5; $i++) {
                $db->find("m", ["key" => $i]); // a process that has used the database
            }
            echo json_encode($db->update("m", [[], ["inc" => ["n" => 1]]]));', [], ['-d', "memory_limit=$limit"]);
        $answer = json_decode($out, true);
        $this->assertIsArray($answer, $out);
        $this->assertSame(0, $answer['n'], $out);
        $this->assertIsString($answer['error'] ?? null, $out);
        $this->assertSame('43000', $this->runChild('$db = ' . $this->childDb($config) . '; echo $db->count("m", ["n" => 1]);'), 'every record as it was');
        $this->assertSame('0', $this->runChild('$db = ' . $this->childDb($config) . '; echo $db->count("m", ["n" => 2]);'));
    }

    /**
     * @test docs/ARCHITECTURE.md "Rollback": what an undo reads to keep key indexes is at most UNDO_PAST_CUT_BYTES (64 KiB)
     * of bytes past the cuts of all the files it cuts together; more is never held (found by two reviews: an undo of a
     * refused update of every record of 30 shards ran out of memory at 128M before it cut anything, and the refusal was
     * left applied). A refused update of 8 shards writes about 2.4 MB past the cuts (lines of 300 bytes: every file is
     * past the budget alone), or about 320 KB (lines of 40 bytes: every file is under it, all of them together over it):
     * the data is as it was
     * @dataProvider pastCutPads
     */
    public function anUndoHoldsAtMostOneMiBOfTheLinesPastItsCuts(int $pad): void
    {
        $db = $this->wideSharded($pad);
        $before = Testing::get('indexStats')['pastCutBytes'];
        $answer = $db->update('w', [[], ['inc' => ['balance' => 1]]]);
        $this->assertSame(0, $answer['n']);
        $this->assertStringContainsString('schema', $answer['error']);
        $this->assertLessThanOrEqual(65536, Testing::get('indexStats')['pastCutBytes'] - $before, 'bytes held past the cuts');
        $this->assertSame(7999, $db->count('w', ['balance' => 50]), 'nothing of the refused update stays');
        $this->assertSame(1, $db->count('w', ['balance' => 100]));
        $this->assertSame([], $db->find('w', ['balance' => 51]));
        $this->assertSame('7999', $this->runChild('$db = ' . $this->childDb(['shardingEnabled' => true]) . '; echo $db->count("w", ["balance" => 50]);'));
    }

    /**
     * @test The same rule: what only saves a load never stands in the undo's way. A failure while the undo reads the
     * lines past its cuts drops the key indexes the write touched (as before), and the write is undone all the same
     */
    public function aFailureWhileTheUndoReadsWhatItCouldKeepUndoesTheWriteAll(): void
    {
        $db = $this->wideSharded();
        $this->setFaultHook(function ($point) {
            if ($point === 'undo:pastCuts') {
                throw new \Error('reading the lines past the cut failed');
            }
        });
        try {
            $answer = $db->update('w', [[], ['inc' => ['balance' => 1]]]);
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame(0, $answer['n']);
        $this->assertStringContainsString('schema', $answer['error']);
        $this->assertSame(7999, $db->count('w', ['balance' => 50]), 'nothing of the refused update stays');
        $this->assertSame([], $db->find('w', ['balance' => 51]));
        $this->assertSame('7999', $this->runChild('$db = ' . $this->childDb(['shardingEnabled' => true]) . '; echo $db->count("w", ["balance" => 50]);'));
    }

    public static function keyIndexForms(): array
    {
        return ['decoded' => [false], 'body' => [true]];
    }

    /**
     * @test docs/DURABILITY.md §2 and docs/ARCHITECTURE.md "Rollback": an undo that could not cut a file back has an
     * uncertain outcome, and the process keeps nothing of the database (the next session recovers it). Here the TTL purge
     * after a commit (work that runs on its own after the write) appends its tombstones, fails, and its cut fails too;
     * the failure is logged and the session goes on. This process must then answer as a new one does, and its next
     * write must cut nothing (found by a review: the first version put the key index it could keep back all the same)
     * @runInSeparateProcess
     * @dataProvider keyIndexForms
     */
    public function anUndoWhoseCutFailedKeepsNoKeyIndex(bool $body): void
    {
        $config = ['shardingEnabled' => false, 'autoCompactThreshold' => 1000000, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $records = [];
        for ($k = 0; $k < 100; $k++) {
            $records[] = ['code' => "c$k", 'exp' => time() + 100000];
        }
        $db->insert('w', $records);
        $this->assertSame(['ok' => true], $db->setRules('w', ['ttl' => ['field' => 'exp', 'seconds' => 0]]));
        $db->update('w', [['key' => 5], ['set' => ['v' => 1]]]);
        $db->count('w');
        $db->count('w');
        if ($body) {
            \noneDB::clearStaticCache();
            Testing::set('sessionCounter', 0); // the next sessions hold the key index as its body (not decoded)
            $db = $this->db($config);
        }
        $written = 0;
        $this->setFaultHook(function ($point) use (&$written) {
            if ($point === 'index:written' && ++$written === 2) {
                throw new \RuntimeException('the purge fails after its append');
            }
            if ($point === 'rollback:truncate') {
                throw new \RuntimeException('and its cut fails');
            }
        });
        try {
            $this->assertSame(2, $db->update('w', [['key' => [3, 4]], ['set' => ['exp' => time() - 10]]])['n']); // expired: the purge is due
        } finally {
            $this->setFaultHook(null);
        }
        $warm = array_column($db->find('w', 0), 'key');
        \noneDB::clearStaticCache();
        $cold = array_column($this->db($config)->find('w', 0), 'key');
        $this->assertSame($cold, $warm, 'this process answers as a new one');
        // ... and its next write cuts no complete line (a key index behind the data would take them for a torn tail)
        $db = $this->db($config);
        $this->assertSame(['n' => 1], $db->update('w', [['key' => 7], ['set' => ['v' => 7]]]));
        $this->assertSame([], glob($this->dbPath('w', 'quarantine') . 'q.*') ?: [], 'nothing was quarantined');
        $this->assertSame(json_encode($cold), $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode(array_column($db->find("w", 0), "key"));'));
    }
}
