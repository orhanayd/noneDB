<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * transaction() as the documents describe it: v4.1 SPEC §13.1 (the API and its meaning), docs/API.md
 * "Transactions", docs/DURABILITY.md §6 (lastOperation). Written from the documents before the engine had the
 * method, by someone who had not seen its code: every expected value is the documents' or a model's of the test.
 *
 * What a killed process leaves is in tests/Crash/TransactionCrashTest.php; several processes at once in
 * tests/Concurrency/TransactionConcurrencyTest.php; random programs in tests/Differential/TransactionFuzzTest.php.
 */
class TransactionTest extends RegressionTestCase
{
    /**
     * Every public method of the facade in exactly one class (SPEC §13.1 "Allowed inside", "LogicException"):
     * - read: allowed inside on a database the transaction named
     * - write: a write of records, part of the transaction; a refusal throws and ends it
     * - refused: LogicException inside a transaction, nothing changes
     * - instance: settings, reports and helpers of the instance that touch no database
     * - static: no instance, no database
     * - lifecycle: PHP's own
     * - housekeeping: the documents say nothing of them inside a transaction (the store's list, the buffer, an
     *   explicit creation): nothing is asserted here but that they are known
     */
    private const FACADE = [
        'read' => ['find', 'count', 'distinct', 'like', 'sum', 'avg', 'min', 'max', 'first', 'last', 'exists', 'between',
            'getShardInfo', 'hasFieldIndex', 'getFieldIndexes', 'getKeysFromFieldIndex', 'hasSpatialIndex', 'getSpatialIndexes',
            'withinDistance', 'withinBBox', 'nearest', 'withinPolygon', 'getBufferInfo', 'getRules', 'getIndexInfo',
            'checkIntegrity', 'getMetrics', 'getRecoveryLog'],
        'write' => ['insert', 'update', 'delete', 'bulkWrite', 'increment', 'decrement', 'purgeExpired'],
        'refused' => ['transaction', 'setRules', 'createFieldIndex', 'dropFieldIndex', 'rebuildFieldIndex', 'createSpatialIndex',
            'dropSpatialIndex', 'rebuildSpatialIndex', 'rebuildIndex', 'compact', 'convertToSharded', 'dropDB', 'backup', 'restore',
            'migrateKey', 'registerKey', 'repairStore'],
        'instance' => ['query', 'getDurability', 'limit', 'sort', 'validateGeoJSON', 'haversineDistance', 'enableBuffering',
            'isBufferingEnabled', 'setBufferSizeLimit', 'setBufferFlushInterval', 'setBufferCountLimit', 'isShardingEnabled', 'getShardSize'],
        'static' => ['configExists', 'getConfigTemplate', 'clearConfigCache', 'isDevMode', 'setDevMode', 'clearStaticCache',
            'disableStaticCache', 'enableStaticCache'],
        'lifecycle' => ['__construct', '__debugInfo', '__serialize', '__unserialize', '__clone', '__destruct'],
        'housekeeping' => ['createDB', 'checkDB', 'getDBs', 'flush', 'flushAllBuffers'],
    ];

    /** The query builder's: chain methods build a query and touch nothing */
    private const BUILDER = [
        'read' => ['get', 'first', 'last', 'count', 'exists', 'sum', 'avg', 'min', 'max', 'aggregate', 'distinct', 'explain', 'cursor', 'chunk'],
        'write' => ['update', 'modify', 'upsert', 'increment', 'decrement', 'findOneAndUpdate', 'findOneAndDelete', 'delete', 'removeFields'],
        'chain' => ['where', 'like', 'between', 'sort', 'limit', 'offset', 'skip', 'orderBy', 'orWhere', 'whereIn', 'whereNotIn', 'whereNot',
            'notLike', 'notBetween', 'select', 'except', 'groupBy', 'having', 'search', 'join', 'withinDistance', 'withinBBox', 'nearest',
            'withinPolygon', 'withDistance'],
        'lifecycle' => ['__construct', '__debugInfo'],
    ];

    /** @var string[] directories made outside dbDir */
    private $outside = [];

    protected function tearDown(): void
    {
        foreach ($this->outside as $dir) {
            $this->removeDirectoryTree($dir);
        }
        $this->outside = [];
        parent::tearDown();
    }

    public static function layouts(): array
    {
        return ['single' => [['shardingEnabled' => false]], 'sharded' => [['shardingEnabled' => true, 'shardSize' => 4]]];
    }

    // ------------------------------------------------------------------ helpers

    private static function rec(int $i): array
    {
        return ['v' => "v$i", 'n' => $i, 'g' => $i % 3, 'loc' => ['type' => 'Point', 'coordinates' => [20.5 + $i, 40.5]]];
    }

    /** Insert $count records: the model of the database, [key => record] */
    private function seed(\noneDB $db, string $name, int $count, int $from = 0): array
    {
        $records = [];
        for ($i = $from; $i < $from + $count; $i++) {
            $records[] = self::rec($i);
        }
        $result = $db->insert($name, $records);
        $this->assertSame($count, $result['n'] ?? null, json_encode($result));
        return array_combine($result['keys'], $records);
    }

    /** What a database holds: [key => record without its key] */
    private function held(\noneDB $db, string $name): array
    {
        $held = [];
        foreach ($db->find($name, 0) ?: [] as $record) {
            $key = $record['key'];
            unset($record['key']);
            $held[$key] = $record;
        }
        ksort($held);
        return $held;
    }

    /** The same as a process that holds nothing sees it */
    private function heldElsewhere(array $config, array $names): array
    {
        $out = $this->runChild('$db = ' . $this->childDb($config) . ';
            $held = [];
            foreach (' . var_export($names, true) . ' as $name) {
                $held[$name] = [];
                foreach ($db->find($name, 0) ?: [] as $record) {
                    $key = $record["key"];
                    unset($record["key"]);
                    $held[$name][$key] = $record;
                }
                ksort($held[$name]);
            }
            echo json_encode($held, JSON_PRESERVE_ZERO_FRACTION);');
        $held = json_decode($out, true);
        $this->assertIsArray($held, $out);
        return $held;
    }

    /** Every file under the test directory: [relative path => hash of its bytes] */
    private function tree(): array
    {
        clearstatcache();
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file->isFile()) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($this->testDbDir)))] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    /**
     * @test findOneAndUpdate() and findOneAndDelete() return the record inside a transaction as outside, whatever
     * its fields hold: a field named "error" is data (docs/QUERY.md "findOneAndUpdate() / findOneAndDelete()": the
     * record before or after it changed; docs/API.md "Transactions": only a refused write throws)
     * @dataProvider layouts
     */
    public function aRecordWithAFieldNamedErrorIsReturnedInsideATransaction(array $config): void
    {
        $db = $this->db($config);
        $values = ['smtp timeout', ['code' => 5], false, 0, '', 'x'];
        $records = array_map(function ($value) {
            return ['task' => 'mail', 'state' => 'failed', 'error' => $value];
        }, $values);
        $keys = $db->insert('jobs', $records)['keys'];
        $result = $db->transaction(['jobs'], function (\noneDB $db) use ($keys) {
            $got = [];
            for ($i = 0; $i < 5; $i++) {
                $got[] = $db->query('jobs')->where(['key' => $keys[$i]])->findOneAndUpdate(['set' => ['state' => 'retry']], ['return' => 'after']);
            }
            $got[] = $db->query('jobs')->where(['key' => $keys[5]])->findOneAndDelete();
            return $got;
        });
        $expected = [];
        foreach ($values as $i => $value) {
            $expected[] = ['task' => 'mail', 'state' => $i < 5 ? 'retry' : 'failed', 'error' => $value, 'key' => $keys[$i]];
        }
        $this->assertSame($expected, $result, 'the records, as outside a transaction');
        $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome']);
        $this->assertSame(array_slice($expected, 0, 5), array_values($db->find('jobs', 0)), 'the transaction committed');
    }

    /**
     * Run a transaction that has to fail: what it throws. A failed assertion inside the callback is the test's
     * failure, and so is an engine that has no transaction().
     */
    private function failed(\noneDB $db, array $names, callable $fn): \Throwable
    {
        try {
            $value = $db->transaction($names, $fn);
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\Error $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail('the transaction returned ' . json_encode($value) . ' where it had to throw');
    }

    private function assertRejected(\Throwable $e, string $error): void
    {
        $this->assertInstanceOf(\RuntimeException::class, $e, get_class($e) . ': ' . $e->getMessage());
        $this->assertSame(\noneDB::WRITE_REJECTED, $e->getCode(), $e->getMessage());
        $this->assertStringContainsString($error, $e->getMessage(), 'the message the error member carries outside a transaction');
    }

    private function outsideDir(string $what): string
    {
        return $this->outside[] = realpath(sys_get_temp_dir()) . "/nonedb_txn_{$what}_" . bin2hex(random_bytes(6));
    }

    // ------------------------------------------------------------------ commit and rollback

    /**
     * @test SPEC §13.1: what the callback writes to several databases is committed together; its value is the result
     * @dataProvider layouts
     */
    public function whatTheCallbackWritesIsCommittedTogether(array $config): void
    {
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 9);
        $b = $this->seed($db, 'b', 2);
        $result = $db->transaction(['a', 'b', 'c'], function (\noneDB $t) {
            $t->update('a', [['key' => 1], ['set' => ['n' => 100]]]);
            $t->delete('a', ['key' => 2]);
            $t->insert('b', self::rec(50));
            $t->insert('c', [self::rec(60), self::rec(61)]); // a database that was not there
            $t->query('a')->where(['v' => 'v3'])->update(['n' => 300]);
            return ['moved' => 3, 'list' => [1, 2]];
        });
        $this->assertSame(['moved' => 3, 'list' => [1, 2]], $result, "the callback's value");

        $a[1]['n'] = 100;
        unset($a[2]);
        $a[3]['n'] = 300;
        $b[2] = self::rec(50);
        $c = [0 => self::rec(60), 1 => self::rec(61)];
        $this->assertSame(['a' => $a, 'b' => $b, 'c' => $c], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b'), 'c' => $this->held($db, 'c')]);
        $this->assertSame(['a' => $a, 'b' => $b, 'c' => $c], $this->heldElsewhere($config, ['a', 'b', 'c']), 'another process');
        foreach (['a', 'b', 'c'] as $name) {
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
        }
        $this->assertSame([], glob($this->testDbDir . '.nonedb-maintenance/txn/*') ?: [], 'the marker of the commit is gone when every database is done');
    }

    /**
     * @test SPEC §13.1: an exception of the callback is what transaction() throws, and nothing it wrote stays: records,
     * counts, indexes; a database the first write created stays, empty; the keys of §13.1 "Keys"
     * @dataProvider layouts
     */
    public function anExceptionTakesEverythingBack(array $config): void
    {
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 9);
        $b = $this->seed($db, 'b', 2);
        $this->assertTrue($db->createFieldIndex('a', 'v')['success']);
        $this->assertTrue($db->createSpatialIndex('a', 'loc')['success']);
        $this->assertSame([3], array_column($db->find('a', ['v' => 'v3']), 'key'));
        $this->assertSame([], $db->withinBBox('a', 'loc', 80.0, 40.0, 100.0, 41.0), 'nothing lies that far east');
        $boom = new \DomainException('not like this');
        $thrown = $this->failed($db, ['a', 'b', 'c'], function (\noneDB $t) use ($boom) {
            $this->assertSame([9], $t->insert('a', self::rec(70))['keys']);
            $t->update('a', [['key' => 3], ['set' => ['v' => 'changed']]]);
            $t->delete('a', ['key' => 4]);
            $t->insert('b', self::rec(71));
            $t->insert('c', self::rec(72));
            $this->assertSame([3], array_column($t->find('a', ['v' => 'changed']), 'key'), 'it sees its own write');
            $this->assertSame([9], array_column($t->withinBBox('a', 'loc', 80.0, 40.0, 100.0, 41.0), 'key'), 'by its place too (record 70 lies at 90.5 east)');
            throw $boom;
        });
        $this->assertSame($boom, $thrown);

        $this->assertSame(['a' => $a, 'b' => $b, 'c' => []], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b'), 'c' => $this->held($db, 'c')]);
        $this->assertSame(['a' => $a, 'b' => $b, 'c' => []], $this->heldElsewhere($config, ['a', 'b', 'c']), 'another process');
        // The same process afterwards: counts, lookups and the index say what the records say
        $this->assertSame(9, $db->count('a'));
        $this->assertSame([], $db->find('a', ['v' => 'changed']));
        $this->assertSame([3], array_column($db->find('a', ['v' => 'v3']), 'key'));
        $this->assertSame([4], array_column($db->find('a', ['key' => 4]), 'key'));
        $this->assertSame([], $db->withinBBox('a', 'loc', 80.0, 40.0, 100.0, 41.0), 'the spatial index too');
        $this->assertSame([3], array_column($db->withinBBox('a', 'loc', 23.0, 40.0, 24.0, 41.0), 'key'));
        $this->assertSame(9, $db->query('a')->count());
        $this->assertContains('c', $db->getDBs(false), 'a creation is not undone: the database is there, empty');
        foreach (['a', 'b', 'c'] as $name) {
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
        }
        // Without shards the key of the insert that was taken back is given again; with shards it stays unused
        $this->assertSame([$config['shardingEnabled'] ? 10 : 9], $db->insert('a', self::rec(80))['keys']);
    }

    /** @test SPEC §13.1 "Allowed inside": every kind of read sees what the transaction has written so far */
    public function readsInsideSeeTheTransactionsOwnWrites(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 6);
        $db->insert('owners', [['name' => 'ada'], ['name' => 'bo']]);
        $value = $db->transaction(['a', 'owners'], function (\noneDB $t) {
            $t->insert('a', ['v' => 'new', 'n' => 1000, 'g' => 1, 'owner' => 1]);
            $t->update('a', [['key' => 0], ['set' => ['n' => 500, 'owner' => 0]]]);
            $t->delete('a', ['key' => 5]);
            // records 0 (n 500), 1, 2, 3, 4 (n = key) and 6 (n 1000)
            $this->assertSame([6], array_column($t->find('a', ['v' => 'new']), 'key'));
            $this->assertSame([], $t->find('a', ['key' => 5]));
            $this->assertSame(6, $t->count('a'));
            $this->assertSame(500 + 1 + 2 + 3 + 4 + 1000, $t->sum('a', 'n'));
            $this->assertSame(1000, $t->max('a', 'n'));
            $this->assertSame([6, 0], array_column($t->query('a')->where(['n' => ['$gte' => 500]])->sort('n', 'desc')->get(), 'key'));
            $this->assertSame([['count' => 6, 'total' => 1510]], $t->query('a')->aggregate(['count' => 'count', 'total' => 'sum:n']));
            $seen = [];
            foreach ($t->query('a')->cursor(2) as $key => $record) {
                $seen[$key] = $record['n'];
            }
            $this->assertSame([0 => 500, 1 => 1, 2 => 2, 3 => 3, 4 => 4, 6 => 1000], $seen, 'a cursor');
            $chunks = [];
            $t->query('a')->where(['n' => ['$lt' => 500]])->chunk(3, function (array $records) use (&$chunks) {
                $chunks[] = array_column($records, 'key');
            });
            $this->assertSame([[1, 2, 3], [4]], $chunks);
            $joined = $t->query('a')->where(['owner' => ['$exists' => true]])->join('owners', 'owner', 'key')->sort('n')->get();
            $this->assertSame([[0, 'ada'], [6, 'bo']], array_map(function ($record) {
                return [$record['key'], $record['owners']['name'] ?? null];
            }, $joined), 'a join among the named databases');
            return 'read';
        });
        $this->assertSame('read', $value);
        $this->assertSame(6, $db->count('a'));
    }

    /** @test SPEC §13.1: unique values and the schema hold against what the transaction itself has written */
    public function theRulesHoldAgainstTheTransactionsOwnWrites(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 4);
        $this->assertSame(['ok' => true], $db->setRules('a', ['unique' => ['v'], 'schema' => ['fields' => ['n' => ['type' => 'int']]]]));

        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $this->assertSame(['n' => 1, 'keys' => [4]], $t->insert('a', ['v' => 'fresh', 'n' => 4]));
            $t->insert('a', ['v' => 'fresh', 'n' => 5]); // the value of a record this transaction wrote
        });
        $this->assertRejected($thrown, "unique: 'v' already holds \"fresh\"");
        $this->assertSame($a, $this->held($db, 'a'), 'neither insert stays');

        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $t->update('a', [['key' => 0], ['set' => ['v' => 'moved']]]);
            $t->update('a', [['key' => 1], ['set' => ['v' => 'moved']]]);
        });
        $this->assertRejected($thrown, "unique: 'v' already holds \"moved\"");
        $this->assertSame($a, $this->held($db, 'a'));

        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $t->insert('a', ['v' => 'typed', 'n' => 'no number']);
        });
        $this->assertRejected($thrown, 'schema: ');
        $this->assertSame($a, $this->held($db, 'a'));

        // A value the transaction freed is free inside it
        $this->assertSame('ok', $db->transaction(['a'], function (\noneDB $t) {
            $t->delete('a', ['key' => 0]);
            $this->assertSame(['n' => 1, 'keys' => [4]], $t->insert('a', ['v' => 'v0', 'n' => 40]));
            return 'ok';
        }));
        unset($a[0]);
        $a[4] = ['v' => 'v0', 'n' => 40];
        $this->assertSame($a, $this->held($db, 'a'));
    }

    // ------------------------------------------------------------------ rollback only

    /**
     * @test SPEC §13.1 "Rollback only": a refused write throws WRITE_REJECTED with the message its error carries
     * outside; whatever the callback does then, also when it catches the exception and returns, nothing is applied
     * and transaction() throws that first exception
     * @dataProvider layouts
     */
    public function aRefusedWriteEndsTheTransactionWhateverTheCallbackDoesThen(array $config): void
    {
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 9);
        $b = $this->seed($db, 'b', 2);
        $outside = $db->update('a', [['key' => 1], ['inc' => ['v' => 1]]]);
        $this->assertSame(['n' => 0, 'error' => "inc: 'v' of record 1 is not a number"], $outside, 'outside a transaction the refusal is an answer');

        $caught = null;
        $answers = [];
        $thrown = $this->failed($db, ['a', 'b'], function (\noneDB $t) use (&$caught, &$answers) {
            $t->insert('b', self::rec(20));
            try {
                $answers[] = $t->update('a', [['key' => 1], ['inc' => ['v' => 1]]]);
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            // it goes on as if nothing had happened
            $answers[] = $t->insert('a', self::rec(21));
            $answers[] = $t->update('b', [['key' => 0], ['set' => ['n' => 77]]]);
            return 'the callback returned';
        });
        $last = $db->getDurability()['lastOperation']; // before anything else runs in this process
        $this->assertNotNull($caught, 'inside a transaction a refused write throws; it answered ' . json_encode($answers));
        $this->assertRejected($caught, "inc: 'v' of record 1 is not a number");
        $this->assertSame($caught, $thrown, 'transaction() throws the first exception, not a new one');
        $this->assertSame(['transaction', 'rolled_back'], [$last['op'], $last['outcome']]);
        $this->assertSame(['a' => $a, 'b' => $b], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b')], 'nothing is applied: not what came before, not what came after');
        $this->assertSame(['a' => $a, 'b' => $b], $this->heldElsewhere($config, ['a', 'b']));
    }

    /** @test SPEC §13.1: a write that throws (not a refusal: the disk) ends the transaction the same way */
    public function aWriteThatThrowsEndsTheTransactionToo(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        $dataOfB = $this->dbPath('b', 'data');
        $caught = null;
        $thrown = $this->failed($db, ['a', 'b'], function (\noneDB $t) use (&$caught, $dataOfB) {
            $t->insert('a', self::rec(30));
            Testing::set('writeFn', function ($fp, $bytes, $path) use ($dataOfB) {
                return $path === $dataOfB ? false : fwrite($fp, $bytes); // the disk refuses the data file of b
            });
            try {
                $t->insert('b', self::rec(31));
            } catch (\RuntimeException $e) {
                $caught = $e;
            } finally {
                Testing::set('writeFn', null);
            }
            $t->insert('b', self::rec(32)); // the disk is fine again
            return 'the callback returned';
        });
        $this->assertNotNull($caught, 'the insert whose append failed threw');
        $this->assertSame($caught, $thrown);
        $this->assertSame(['a' => $a, 'b' => $b], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b')]);
        $this->assertTrue($db->checkIntegrity('a')['ok']);
        $this->assertTrue($db->checkIntegrity('b')['ok']);
    }

    /** @test SPEC §13.1: reads, and the calls a transaction refuses with LogicException, don't end it */
    public function aReadOrARefusedCallDoesNotEndTheTransaction(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $this->seed($db, 'other', 1);
        $refused = [];
        $value = $db->transaction(['a'], function (\noneDB $t) use (&$refused) {
            $t->insert('a', self::rec(40));
            foreach ([
                'compact' => function () use ($t) {
                    $t->compact('a');
                },
                'a database that was not named' => function () use ($t) {
                    $t->find('other', 0);
                },
                'a write to a database that was not named' => function () use ($t) {
                    $t->insert('other', self::rec(41));
                },
                'a nested transaction' => function () use ($t) {
                    $t->transaction(['a'], function () {
                        return 1;
                    });
                },
            ] as $what => $call) {
                try {
                    $call();
                    $refused[$what] = 'no exception';
                } catch (\LogicException $e) {
                    $refused[$what] = 'LogicException';
                }
            }
            $this->assertSame(4, $t->count('a'));
            $t->insert('a', self::rec(42));
            return 'committed';
        });
        $this->assertSame(array_fill_keys(['compact', 'a database that was not named', 'a write to a database that was not named', 'a nested transaction'], 'LogicException'), $refused);
        $this->assertSame('committed', $value);
        $this->assertSame($a + [3 => self::rec(40), 4 => self::rec(42)], $this->held($db, 'a'));
        $this->assertSame([0 => self::rec(0)], $this->held($db, 'other'), 'nothing was written to the database that was not named');
    }

    // ------------------------------------------------------------------ every public method

    /**
     * @test Every public method of noneDB and of the query builder is in exactly one class of what a transaction
     * does with it. A new method that is in none fails here: decide what it means inside a transaction first.
     */
    public function everyPublicMethodHasItsPlaceInATransaction(): void
    {
        foreach ([\noneDB::class => self::FACADE, \noneDBQuery::class => self::BUILDER] as $class => $classes) {
            $classified = array_merge(...array_values($classes));
            $this->assertSame([], array_values(array_diff(get_class_methods($class), $classified)), "$class: public methods that are in no class");
            $this->assertSame([], array_values(array_diff($classified, get_class_methods($class))), "$class: classified, but no public method (transaction() itself, before the engine has it)");
            $this->assertSame(array_values(array_unique($classified)), $classified, "$class: a method in two classes");
        }
        // The tables below cover the classes they are about
        $this->assertSame(self::FACADE['read'], array_keys(self::facadeReads()));
        $this->assertSame(self::BUILDER['read'], array_keys(self::builderReads()));
        $this->assertSame(array_merge(self::FACADE['write'], array_map(function ($method) {
            return "query.$method";
        }, self::BUILDER['write'])), array_keys(self::refusals()));
        $this->assertSame(self::FACADE['refused'], array_keys(self::refusedCalls()));
    }

    /** One call of every read of the facade: [method => fn(noneDB, database)] */
    private static function facadeReads(): array
    {
        $polygon = ['type' => 'Polygon', 'coordinates' => [[[20.0, 40.0], [24.0, 40.0], [24.0, 41.0], [20.0, 41.0], [20.0, 40.0]]]];
        return [
            'find' => function (\noneDB $db, string $name) {
                return $db->find($name, ['v' => 'v2']);
            },
            'count' => function (\noneDB $db, string $name) {
                return $db->count($name, ['g' => 1]);
            },
            'distinct' => function (\noneDB $db, string $name) {
                return $db->distinct($name, 'g');
            },
            'like' => function (\noneDB $db, string $name) {
                return $db->like($name, 'v', 'v1');
            },
            'sum' => function (\noneDB $db, string $name) {
                return $db->sum($name, 'n');
            },
            'avg' => function (\noneDB $db, string $name) {
                return $db->avg($name, 'n');
            },
            'min' => function (\noneDB $db, string $name) {
                return $db->min($name, 'n');
            },
            'max' => function (\noneDB $db, string $name) {
                return $db->max($name, 'n');
            },
            'first' => function (\noneDB $db, string $name) {
                return $db->first($name, 0);
            },
            'last' => function (\noneDB $db, string $name) {
                return $db->last($name, 0);
            },
            'exists' => function (\noneDB $db, string $name) {
                return $db->exists($name, ['v' => 'v1']);
            },
            'between' => function (\noneDB $db, string $name) {
                return $db->between($name, 'n', 1, 3);
            },
            'getShardInfo' => function (\noneDB $db, string $name) {
                return $db->getShardInfo($name);
            },
            'hasFieldIndex' => function (\noneDB $db, string $name) {
                return $db->hasFieldIndex($name, 'v');
            },
            'getFieldIndexes' => function (\noneDB $db, string $name) {
                return $db->getFieldIndexes($name);
            },
            'getKeysFromFieldIndex' => function (\noneDB $db, string $name) {
                return $db->getKeysFromFieldIndex($name, 'v', 'v2');
            },
            'hasSpatialIndex' => function (\noneDB $db, string $name) {
                return $db->hasSpatialIndex($name, 'loc');
            },
            'getSpatialIndexes' => function (\noneDB $db, string $name) {
                return $db->getSpatialIndexes($name);
            },
            'withinDistance' => function (\noneDB $db, string $name) {
                return $db->withinDistance($name, 'loc', 21.5, 40.5, 150000);
            },
            'withinBBox' => function (\noneDB $db, string $name) {
                return $db->withinBBox($name, 'loc', 21.0, 40.0, 23.0, 41.0);
            },
            'nearest' => function (\noneDB $db, string $name) {
                return $db->nearest($name, 'loc', 22.4, 40.5, 2);
            },
            'withinPolygon' => function (\noneDB $db, string $name) use ($polygon) {
                return $db->withinPolygon($name, 'loc', $polygon);
            },
            'getBufferInfo' => function (\noneDB $db, string $name) {
                return $db->getBufferInfo($name);
            },
            'getRules' => function (\noneDB $db, string $name) {
                return $db->getRules($name);
            },
            'getIndexInfo' => function (\noneDB $db, string $name) {
                return $db->getIndexInfo($name);
            },
            'checkIntegrity' => function (\noneDB $db, string $name) {
                return array_diff_key($db->checkIntegrity($name), ['recoveryLog' => 1]);
            },
            'getMetrics' => function (\noneDB $db, string $name) {
                return array_diff_key($db->getMetrics($name)['database'], ['integrity' => 1]); // the counters of the process move with every call
            },
            'getRecoveryLog' => function (\noneDB $db, string $name) {
                return $db->getRecoveryLog($name, 10);
            },
        ];
    }

    /** One call of every terminal read of the query builder: [method => fn(noneDB, database)] */
    private static function builderReads(): array
    {
        return [
            'get' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['g' => 1])->sort('n', 'desc')->limit(2)->get();
            },
            'first' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['g' => 2])->first();
            },
            'last' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['g' => 2])->last();
            },
            'count' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['n' => ['$gt' => 1]])->count();
            },
            'exists' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['v' => 'v4'])->exists();
            },
            'sum' => function (\noneDB $db, string $name) {
                return $db->query($name)->sum('n');
            },
            'avg' => function (\noneDB $db, string $name) {
                return $db->query($name)->avg('n');
            },
            'min' => function (\noneDB $db, string $name) {
                return $db->query($name)->min('n');
            },
            'max' => function (\noneDB $db, string $name) {
                return $db->query($name)->max('n');
            },
            'aggregate' => function (\noneDB $db, string $name) {
                return $db->query($name)->groupBy('g')->aggregate(['records' => 'count', 'total' => 'sum:n']);
            },
            'distinct' => function (\noneDB $db, string $name) {
                return $db->query($name)->distinct('g');
            },
            'explain' => function (\noneDB $db, string $name) {
                return array_intersect_key($db->query($name)->where(['v' => 'v2'])->explain(), ['access' => 1, 'segments' => 1, 'sort' => 1]);
            },
            'cursor' => function (\noneDB $db, string $name) {
                return iterator_to_array($db->query($name)->where(['g' => 0])->cursor(2));
            },
            'chunk' => function (\noneDB $db, string $name) {
                $chunks = [];
                $db->query($name)->chunk(4, function (array $records) use (&$chunks) {
                    $chunks[] = array_column($records, 'key');
                });
                return $chunks;
            },
        ];
    }

    /**
     * A call of every write of records that the engine refuses, or answers with an error for its input:
     * [method => fn(noneDB, database), or null where the method has no such call (it takes no data that could be
     * wrong, and nothing of a record can refuse it)]
     */
    private static function refusals(): array
    {
        return [
            'insert' => function (\noneDB $db, string $name) {
                return $db->insert($name, 'not an array');
            },
            'update' => function (\noneDB $db, string $name) {
                return $db->update($name, 0);
            },
            'delete' => function (\noneDB $db, string $name) {
                return $db->delete($name, 0);
            },
            'bulkWrite' => function (\noneDB $db, string $name) {
                return $db->bulkWrite($name, [['insert', self::rec(95)], ['update', ['key' => 0], ['inc' => ['v' => 1]]]]);
            },
            'increment' => function (\noneDB $db, string $name) {
                return $db->increment($name, ['key' => 0], 'v');
            },
            'decrement' => function (\noneDB $db, string $name) {
                return $db->decrement($name, ['key' => 0], 'v');
            },
            'purgeExpired' => null,
            'query.update' => function (\noneDB $db, string $name) {
                return $db->query($name)->update(['key' => 5]);
            },
            'query.modify' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 0])->modify(['inc' => ['v' => 1]]);
            },
            'query.upsert' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 0])->upsert(['set' => ['n' => 5]]);
            },
            'query.increment' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 0])->increment('v');
            },
            'query.decrement' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 0])->decrement('v');
            },
            'query.findOneAndUpdate' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 0])->findOneAndUpdate(['inc' => ['v' => 1]]);
            },
            'query.findOneAndDelete' => null,
            'query.delete' => null,
            'query.removeFields' => function (\noneDB $db, string $name) {
                return $db->query($name)->removeFields(['key']);
            },
        ];
    }

    public static function refusedWrites(): array
    {
        $cases = [];
        foreach (self::refusals() as $method => $call) {
            if ($call !== null) {
                $cases[$method] = [$method];
            }
        }
        return $cases;
    }

    /**
     * @test Plan §8.2, SPEC §13.1: each write of records that answers an error outside a transaction (its input is
     * wrong, or a record refuses it) throws WRITE_REJECTED with that message inside one, and the transaction can
     * only be rolled back
     * @dataProvider refusedWrites
     */
    public function aWriteThatAnswersAnErrorOutsideThrowsInside(string $method): void
    {
        $call = self::refusals()[$method];
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 4);

        // Outside: an answer with the message (findOneAndUpdate() throws it there too, API.md)
        try {
            $outside = $call($db, 'a');
            $this->assertIsArray($outside, $method);
            $this->assertIsString($outside['error'] ?? null, "$method outside a transaction: " . json_encode($outside));
            $error = $outside['error'];
        } catch (\RuntimeException $e) {
            $this->assertSame('query.findOneAndUpdate', $method, get_class($e) . ': ' . $e->getMessage());
            $this->assertSame(\noneDB::WRITE_REJECTED, $e->getCode());
            $error = (string)preg_replace('/^noneDB: /', '', $e->getMessage());
        }
        $this->assertNotSame('', $error);
        $this->assertSame($a, $this->held($db, 'a'));

        $caught = null;
        $answer = null;
        $thrown = $this->failed($db, ['a'], function (\noneDB $t) use ($call, &$caught, &$answer) {
            $t->insert('a', self::rec(90));
            try {
                $answer = $call($t, 'a');
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $t->insert('a', self::rec(91));
            return 'the callback returned';
        });
        $this->assertNotNull($caught, "$method inside a transaction answered " . json_encode($answer) . ' where it has to throw');
        $this->assertRejected($caught, $error);
        $this->assertSame($caught, $thrown, 'the transaction throws that exception');
        $this->assertSame($a, $this->held($db, 'a'), 'nothing of the transaction is applied');
        $this->assertTrue($db->checkIntegrity('a')['ok']);
    }

    /** One call of everything a transaction refuses: [method => fn(noneDB, database, store directory, key, backup directory)] */
    private static function refusedCalls(): array
    {
        return [
            'transaction' => function (\noneDB $db, string $name) {
                return $db->transaction([$name], function () {
                    return 'nested';
                });
            },
            'setRules' => function (\noneDB $db, string $name) {
                return $db->setRules($name, ['unique' => ['v']]);
            },
            'createFieldIndex' => function (\noneDB $db, string $name) {
                return $db->createFieldIndex($name, 'n');
            },
            'dropFieldIndex' => function (\noneDB $db, string $name) {
                return $db->dropFieldIndex($name, 'v');
            },
            'rebuildFieldIndex' => function (\noneDB $db, string $name) {
                return $db->rebuildFieldIndex($name, 'v');
            },
            'createSpatialIndex' => function (\noneDB $db, string $name) {
                return $db->createSpatialIndex($name, 'place');
            },
            'dropSpatialIndex' => function (\noneDB $db, string $name) {
                return $db->dropSpatialIndex($name, 'loc');
            },
            'rebuildSpatialIndex' => function (\noneDB $db, string $name) {
                return $db->rebuildSpatialIndex($name, 'loc');
            },
            'rebuildIndex' => function (\noneDB $db, string $name) {
                return $db->rebuildIndex($name);
            },
            'compact' => function (\noneDB $db, string $name) {
                return $db->compact($name);
            },
            'convertToSharded' => function (\noneDB $db, string $name) {
                return $db->convertToSharded($name);
            },
            'dropDB' => function (\noneDB $db, string $name) {
                return $db->dropDB($name);
            },
            'backup' => function (\noneDB $db, string $name, string $dir, string $key, string $backup) {
                return $db->backup($name, $backup . '-second');
            },
            'restore' => function (\noneDB $db, string $name, string $dir, string $key, string $backup) {
                return $db->restore($backup, $name);
            },
            'migrateKey' => function (\noneDB $db, string $name, string $dir, string $key) {
                return \noneDB::migrateKey($dir, $key, $key . '-rotated');
            },
            'registerKey' => function (\noneDB $db, string $name, string $dir, string $key) {
                return \noneDB::registerKey($dir, $key, $key . '-second');
            },
            'repairStore' => function (\noneDB $db, string $name, string $dir, string $key) {
                return \noneDB::repairStore($dir, [$key], ['confirmManualRebuild' => true]);
            },
        ];
    }

    public static function refusedMethods(): array
    {
        return array_map(function ($method) {
            return [$method];
        }, array_combine(self::FACADE['refused'], self::FACADE['refused']));
    }

    /**
     * @test SPEC §13.1 "LogicException": each of these throws it inside a transaction, changes no byte of any file,
     * and does not end the transaction
     * @dataProvider refusedMethods
     */
    public function whatATransactionRefusesChangesNothing(string $method): void
    {
        $call = self::refusedCalls()[$method];
        $db = $this->db(['shardingEnabled' => false, 'shardSize' => 4]);
        $this->seed($db, 'a', 6);
        $this->assertTrue($db->createFieldIndex('a', 'v')['success']);
        $this->assertTrue($db->createSpatialIndex('a', 'loc')['success']);
        $this->assertCount(1, $db->find('a', ['v' => 'v2']));
        $this->assertNotSame([], $db->withinBBox('a', 'loc', 20.0, 40.0, 30.0, 41.0));
        $backup = $this->outsideDir('backup');
        $this->outside[] = $backup . '-second';
        $db->backup('a', $backup);

        $before = $this->tree();
        $refused = null;
        $answer = null;
        $value = $db->transaction(['a'], function (\noneDB $t) use ($call, $backup, &$refused, &$answer) {
            try {
                $answer = $call($t, 'a', $this->testDbDir, self::SECRET, $backup);
            } catch (\LogicException $e) {
                $refused = $e;
            }
            return 'the transaction goes on';
        });
        $this->assertNotNull($refused, "$method inside a transaction answered " . json_encode($answer) . ' where it has to throw LogicException');
        $this->assertSame('the transaction goes on', $value);
        $this->assertSame($before, $this->tree(), 'no byte of any file changed');
        $this->assertFileDoesNotExist($backup . '-second');
    }

    /**
     * @test SPEC §13.1 "Allowed inside": every read answers inside a transaction, on a database it named, what it
     * answers outside
     */
    public function everyReadAnswersInsideWhatItAnswersOutside(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 7);
        $this->assertTrue($db->createFieldIndex('a', 'v')['success']);
        $this->assertTrue($db->createSpatialIndex('a', 'loc')['success']);
        $calls = [];
        foreach (self::facadeReads() as $method => $call) {
            $calls[$method] = $call;
        }
        foreach (self::builderReads() as $method => $call) {
            $calls["query.$method"] = $call;
        }
        $outside = [];
        foreach ($calls as $method => $call) {
            $outside[$method] = $call($db, 'a');
        }
        $this->assertSame([2], array_column($outside['find'], 'key'), 'the calls ask for something');
        $inside = $db->transaction(['a'], function (\noneDB $t) use ($calls) {
            $inside = [];
            foreach ($calls as $method => $call) {
                $inside[$method] = $call($t, 'a');
            }
            return $inside;
        });
        foreach ($outside as $method => $answer) {
            $this->assertSame($answer, $inside[$method], $method);
        }
    }

    public static function accesses(): array
    {
        $cases = [];
        foreach (array_keys(self::facadeReads()) as $method) {
            $cases[$method] = ['read', $method];
        }
        foreach (array_keys(self::builderReads()) as $method) {
            $cases["query.$method"] = ['builder', $method];
        }
        foreach (['insert', 'update', 'delete', 'bulkWrite', 'increment', 'decrement', 'purgeExpired'] as $method) {
            $cases["write $method"] = ['write', $method];
        }
        $cases['query write'] = ['write', 'query'];
        $cases['a join with it'] = ['write', 'join'];
        return $cases;
    }

    /**
     * @test SPEC §13.1 "LogicException": any read or write of a database the transaction did not name is refused,
     * that database stays as it is, and the transaction goes on
     * @dataProvider accesses
     */
    public function aDatabaseThatWasNotNamedIsOutOfReach(string $kind, string $method): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 7);
        $this->assertTrue($db->createFieldIndex('b', 'v')['success']);
        $this->assertTrue($db->createSpatialIndex('b', 'loc')['success']);
        $writes = [
            'insert' => function (\noneDB $t) {
                return $t->insert('b', self::rec(99));
            },
            'update' => function (\noneDB $t) {
                return $t->update('b', [['key' => 0], ['set' => ['n' => 99]]]);
            },
            'delete' => function (\noneDB $t) {
                return $t->delete('b', ['key' => 0]);
            },
            'bulkWrite' => function (\noneDB $t) {
                return $t->bulkWrite('b', [['insert', self::rec(99)]]);
            },
            'increment' => function (\noneDB $t) {
                return $t->increment('b', ['key' => 0], 'n');
            },
            'decrement' => function (\noneDB $t) {
                return $t->decrement('b', ['key' => 0], 'n');
            },
            'purgeExpired' => function (\noneDB $t) {
                return $t->purgeExpired('b');
            },
            'query' => function (\noneDB $t) {
                return $t->query('b')->where(['key' => 0])->update(['n' => 99]);
            },
            'join' => function (\noneDB $t) {
                return $t->query('a')->join('b', 'n', 'key')->get();
            },
        ];
        if ($kind === 'write') {
            $call = $writes[$method];
        } else {
            $read = $kind === 'read' ? self::facadeReads()[$method] : self::builderReads()[$method];
            $call = function (\noneDB $t) use ($read) {
                return $read($t, 'b');
            };
        }
        $refused = null;
        $answer = null;
        $value = $db->transaction(['a'], function (\noneDB $t) use ($call, &$refused, &$answer) {
            $t->insert('a', self::rec(10));
            try {
                $answer = $call($t);
            } catch (\LogicException $e) {
                $refused = $e;
            }
            return 'the transaction goes on';
        });
        $this->assertNotNull($refused, "$method of a database that was not named answered " . json_encode($answer));
        $this->assertSame('the transaction goes on', $value);
        $this->assertSame($a + [3 => self::rec(10)], $this->held($db, 'a'), 'the transaction committed what it wrote to its own database');
        $this->assertSame($b, $this->held($db, 'b'), 'the other database is as it was');
    }

    /**
     * One call of every write of records, in an order in which each finds what it needs:
     * [method (and what of it) => fn(noneDB, database): its answer]
     */
    private static function writeSteps(): array
    {
        return [
            'insert' => function (\noneDB $db, string $name) {
                return $db->insert($name, ['v' => 'one', 'n' => 100, 'g' => 9]);
            },
            'insert (a list)' => function (\noneDB $db, string $name) {
                return $db->insert($name, [['v' => 'two', 'n' => 200, 'g' => 9], ['v' => 'three', 'n' => 300, 'g' => 9]]);
            },
            'update' => function (\noneDB $db, string $name) {
                return $db->update($name, [['key' => 0], ['set' => ['n' => 1000]]]);
            },
            'update (an upsert that inserts)' => function (\noneDB $db, string $name) {
                return $db->update($name, [['v' => 'upserted'], ['set' => ['n' => 5], 'setOnInsert' => ['g' => 8]]], ['upsert' => true]);
            },
            'update (an upsert that finds its record)' => function (\noneDB $db, string $name) {
                return $db->update($name, [['v' => 'upserted'], ['set' => ['n' => 6], 'setOnInsert' => ['g' => 7]]], ['upsert' => true]);
            },
            'increment' => function (\noneDB $db, string $name) {
                return $db->increment($name, ['key' => 1], 'n', 10);
            },
            'decrement' => function (\noneDB $db, string $name) {
                return $db->decrement($name, ['g' => 2], 'n', 2);
            },
            'delete' => function (\noneDB $db, string $name) {
                return $db->delete($name, ['key' => 3]);
            },
            'bulkWrite' => function (\noneDB $db, string $name) {
                return $db->bulkWrite($name, [['insert', ['v' => 'bulk', 'n' => 7, 'g' => 9]], ['update', ['key' => 4], ['set' => ['w' => 'bulk']]], ['delete', ['v' => 'two']]]);
            },
            'purgeExpired' => function (\noneDB $db, string $name) {
                return $db->purgeExpired($name); // no rule says when a record expires: nothing does
            },
            'query.update' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 5])->update(['w' => 'q']);
            },
            'query.modify' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['g' => 9])->modify(['inc' => ['n' => 1], 'push' => ['seen' => 'modify']]);
            },
            'query.upsert' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['v' => 'query upserted'])->upsert(['set' => ['n' => 1]]);
            },
            'query.increment' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['v' => 'one'])->increment('n', 5);
            },
            'query.decrement' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['v' => 'one'])->decrement('n');
            },
            'query.findOneAndUpdate' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['v' => 'three'])->findOneAndUpdate(['set' => ['w' => 'found']], ['return' => 'after']);
            },
            'query.findOneAndDelete' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['v' => 'bulk'])->findOneAndDelete();
            },
            'query.delete' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['n' => ['$gte' => 1000]])->delete();
            },
            'query.removeFields' => function (\noneDB $db, string $name) {
                return $db->query($name)->where(['key' => 4])->removeFields(['w', 'loc']);
            },
        ];
    }

    /**
     * @test SPEC §13.1 "Allowed inside": every write of records answers inside a transaction what it answers outside,
     * and all of them are committed together, or taken back together. (What each answers and does is the subject of
     * the tests of that write; here the same calls run on three databases that begin alike.)
     */
    public function everyWriteOfRecordsIsPartOfTheTransaction(): void
    {
        $steps = self::writeSteps();
        foreach (array_merge(self::FACADE['write'], array_map(function ($method) {
            return "query.$method";
        }, self::BUILDER['write'])) as $method) {
            $this->assertNotSame([], array_filter(array_keys($steps), function ($step) use ($method) {
                return $step === $method || strpos($step, "$method (") === 0;
            }), "no call of $method");
        }
        $db = $this->db(['shardingEnabled' => false]);
        foreach (['outside', 'kept', 'back'] as $name) {
            $before = $this->seed($db, $name, 6);
            $this->assertTrue($db->createFieldIndex($name, 'v')['success']);
        }

        $outside = [];
        foreach ($steps as $what => $step) {
            $outside[$what] = $step($db, 'outside');
        }
        $after = $this->held($db, 'outside');
        // the calls do what they are there for (records 0 … 5 were there; 6 … 11 were given by the calls)
        $this->assertSame(['n' => 1, 'keys' => [6]], $outside['insert']);
        $this->assertSame(['n' => 0, 'upserted' => 9], $outside['update (an upsert that inserts)']);
        $this->assertSame(['n' => 1], $outside['update (an upsert that finds its record)']);
        $this->assertSame('found', $outside['query.findOneAndUpdate']['w'] ?? null);
        $this->assertSame('bulk', $outside['query.findOneAndDelete']['v'] ?? null);
        $this->assertSame([1, 2, 4, 5, 6, 8, 9, 11], array_keys($after), 'keys 0 (n 1000), 3, 7 (two), 10 (bulk) were deleted');
        $this->assertSame(['v' => 'one', 'n' => 105, 'g' => 9, 'seen' => ['modify']], $after[6]);
        $this->assertSame(['v' => 'v4', 'n' => 4, 'g' => 1], $after[4], 'w was set by the bulkWrite() and removed again, loc removed');

        $inside = $db->transaction(['kept'], function (\noneDB $t) use ($steps) {
            $answers = [];
            foreach ($steps as $what => $step) {
                $answers[$what] = $step($t, 'kept');
            }
            return $answers;
        });
        foreach ($outside as $what => $answer) {
            $this->assertSame($answer, $inside[$what], "$what, in a transaction that commits");
        }
        $this->assertSame($after, $this->held($db, 'kept'), 'committed together');

        $inside = [];
        $thrown = $this->failed($db, ['back'], function (\noneDB $t) use ($steps, &$inside) {
            foreach ($steps as $what => $step) {
                $inside[$what] = $step($t, 'back');
            }
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        foreach ($outside as $what => $answer) {
            $this->assertSame($answer, $inside[$what], "$what, in a transaction that is taken back");
        }
        $this->assertSame($before, $this->held($db, 'back'), 'taken back together');
        $this->assertSame([3], array_column($db->find('back', ['v' => 'v3']), 'key'), 'and its index answers for what is there');
        $this->assertSame([], $db->find('back', ['v' => 'one']));
        $this->assertTrue($db->checkIntegrity('back')['ok']);
        $this->assertTrue($db->checkIntegrity('kept')['ok']);
    }

    /**
     * @test SPEC §13.1: purgeExpired() inside a transaction is one of its writes (taken back with it); the purge a
     * write brings with it outside a transaction (API.md "Rules": the write itself purges what has expired) is work
     * that follows the commit, and nothing follows a rollback
     */
    public function expiredRecordsArePurgedWithTheTransactionOrAfterItsCommit(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['ok' => true], $db->setRules('a', ['ttl' => ['field' => 'exp', 'seconds' => 0]]));
        $db->insert('a', ['v' => 'stays', 'exp' => time() + 3600]);
        $expires = time() + 1;
        $db->insert('a', ['v' => 'temp', 'exp' => $expires]);
        while (time() < $expires + 1) {
            usleep(50000); // a whole second past it, whatever the clock the engine reads
        }
        $this->assertTrue($db->exists('a', ['v' => 'temp']), 'expired by now, and still there: a read purges nothing');

        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $this->assertSame(['n' => 1], $t->purgeExpired('a'));
            $this->assertFalse($t->exists('a', ['v' => 'temp']));
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $this->assertTrue($db->exists('a', ['v' => 'temp']), 'the purge was taken back, and no purge follows a rollback');

        $seen = $db->transaction(['a'], function (\noneDB $t) {
            $t->insert('a', ['v' => 'expired inside', 'exp' => time() - 60]);
            return [$t->exists('a', ['v' => 'expired inside']), $t->exists('a', ['v' => 'temp'])];
        });
        $this->assertSame([true, true], $seen, 'inside a transaction a write purges nothing');
        $this->assertSame(
            [false, false, true],
            [$db->exists('a', ['v' => 'expired inside']), $db->exists('a', ['v' => 'temp']), $db->exists('a', ['v' => 'stays'])],
            'the purge ran after the commit'
        );
        $this->assertTrue($db->checkIntegrity('a')['ok']);
    }

    // ------------------------------------------------------------------ what is refused before it begins

    /** @test API.md "Transactions": the names are checked before anything is locked or made */
    public function theNamesAreCheckedBeforeAnythingIsLocked(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 2);
        $before = $this->tree();
        $ran = false;
        foreach (['none' => [], 'twice' => ['a', 'b', 'a'], 'no name' => ['a', 'b/c'], 'not a string' => ['a', ['b']]] as $what => $names) {
            try {
                $db->transaction($names, function () use (&$ran) {
                    $ran = true;
                });
                $this->fail("$what: no exception");
            } catch (\InvalidArgumentException $e) {
                $this->assertFalse($ran, "$what: the callback never ran");
            }
        }
        $this->assertSame($before, $this->tree(), 'nothing was made for a name of a refused list');
    }

    /** @test SPEC §13.1: transaction() while the process holds a database lock is a LogicException, and that write goes on */
    public function aTransactionIsRefusedWhileTheProcessHoldsADatabaseLock(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 2);
        $this->seed($db, 'b', 2);
        $seen = [];
        $this->setFaultHook(function ($point) use ($db, &$seen) {
            if ($point !== 'append:after' || $seen !== []) {
                return;
            }
            // inside the insert below: its database is locked exclusively by this process
            foreach (['the locked database' => ['a'], 'another one' => ['b']] as $what => $names) {
                try {
                    $db->transaction($names, function () {
                        return 'ran';
                    });
                    $seen[$what] = 'no exception';
                } catch (\LogicException $e) {
                    $seen[$what] = 'LogicException';
                }
            }
        });
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('a', self::rec(5)));
        $this->setFaultHook(null);
        $this->assertSame(['the locked database' => 'LogicException', 'another one' => 'LogicException'], $seen);
        $this->assertSame(3, $db->count('a'));
        // ... and once no lock is held it runs
        $this->assertSame('ran', $db->transaction(['a', 'b'], function () {
            return 'ran';
        }));
    }

    /**
     * @test SPEC §13.1: inside a transaction another store is out of reach, and so is a write through an instance of
     * another durability; another instance of the same store and durability is part of the transaction
     */
    public function anotherStoreAndAnotherDurabilityAreRefused(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 2);
        $elsewhere = $this->outsideDir('store') . '/';
        mkdir($elsewhere, 0777, true);
        $other = new \noneDB(['secretKey' => self::SECRET, 'dbDir' => $elsewhere, 'autoCreateDB' => true, 'shardingEnabled' => false]);
        $other->insert('a', ['v' => 'of another store']);
        Testing::set('osFamily', 'Linux'); // durable mode is refused elsewhere (its rules are the same everywhere)
        Testing::set('syncFn', function () {
            return true;
        });
        $durable = $this->db(['shardingEnabled' => false, 'durability' => 'durable']);
        $same = $this->db(['shardingEnabled' => false]);

        $seen = [];
        $try = function (string $what, callable $call) use (&$seen) {
            try {
                $call();
                $seen[$what] = 'no exception';
            } catch (\LogicException $e) {
                $seen[$what] = 'LogicException';
            }
        };
        $thrown = $this->failed($db, ['a'], function (\noneDB $t) use ($other, $durable, $same, $try) {
            $try('a read of another store', function () use ($other) {
                $other->find('a', 0);
            });
            $try('a write to another store', function () use ($other) {
                $other->insert('a', ['v' => 'x']);
            });
            $this->assertSame(2, $durable->count('a'), 'an instance of another durability may read');
            $try('a write through an instance of another durability', function () use ($durable) {
                $durable->insert('a', self::rec(7));
            });
            $this->assertSame(['n' => 1, 'keys' => [2]], $same->insert('a', self::rec(8)), 'another instance of the same store');
            $this->assertSame(3, $t->count('a'));
            throw new \DomainException('and back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $this->assertSame(array_fill_keys(['a read of another store', 'a write to another store', 'a write through an instance of another durability'], 'LogicException'), $seen);
        $this->assertSame($a, $this->held($db, 'a'), 'what the other instance of the same store wrote went with the transaction');
        $this->assertSame([['v' => 'of another store', 'key' => 0]], $other->find('a', 0));
    }

    // ------------------------------------------------------------------ the buffer, a missing database, what follows a write

    /**
     * @test SPEC §13.1 "The write buffer": flushed before the callback (those records were acknowledged: they stay
     * whatever the transaction does); inside, inserts are written directly and answer their keys
     */
    public function theBufferIsFlushedFirstAndNotUsedInside(): void
    {
        $config = ['shardingEnabled' => false, 'bufferEnabled' => true];
        $db = $this->db($config);
        $this->assertSame(['n' => 1], $db->insert('a', self::rec(0)), 'buffered: no keys yet');
        $this->assertSame(['n' => 1], $db->insert('a', self::rec(1)));
        $buffer = $this->dbPath('a', 'buffer');
        clearstatcache();
        $this->assertGreaterThan(0, filesize($buffer));

        $thrown = $this->failed($db, ['a'], function (\noneDB $t) use ($buffer) {
            clearstatcache();
            $this->assertSame(0, is_file($buffer) ? filesize($buffer) : 0, 'the buffer was flushed before the callback');
            $this->assertSame([0, 1], array_column($t->find('a', 0), 'key'));
            $this->assertSame(['n' => 1, 'keys' => [2]], $t->insert('a', self::rec(2)), 'written directly');
            clearstatcache();
            $this->assertSame(0, is_file($buffer) ? filesize($buffer) : 0, 'nothing is buffered inside');
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $this->assertSame([0 => self::rec(0), 1 => self::rec(1)], $this->held($db, 'a'), 'the buffered records were committed on their own');
        $this->assertSame(['a' => [0 => self::rec(0), 1 => self::rec(1)]], $this->heldElsewhere($config, ['a']));

        $this->assertSame([2, 3], $db->transaction(['a'], function (\noneDB $t) {
            return $t->insert('a', [self::rec(2), self::rec(3)])['keys'];
        }));
        $this->assertSame(4, $db->count('a'));
    }

    /**
     * @test SPEC §13.1 "A database that doesn't exist": locked too; the first write creates it and a rollback leaves it
     * there, empty; with autoCreateDB off the write is refused as outside (and that ends the transaction)
     */
    public function aMissingDatabaseIsCreatedByTheFirstWriteOnly(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 1);

        // named, never written: it does not come into being
        $this->assertSame([], $db->transaction(['a', 'ghost'], function (\noneDB $t) {
            return $t->find('ghost', 0);
        }));
        $this->assertSame(['a'], $db->getDBs(false));

        // written, then taken back: there, and empty
        $thrown = $this->failed($db, ['a', 'made'], function (\noneDB $t) {
            $this->assertSame(['n' => 1, 'keys' => [0]], $t->insert('made', self::rec(1)));
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $this->assertSame(['a', 'made'], $db->getDBs(false));
        $this->assertSame([], $db->find('made', 0));
        $this->assertTrue($db->checkIntegrity('made')['ok']);

        // autoCreateDB off: refused as outside, where it is an answer
        $strict = $this->db(['shardingEnabled' => false, 'autoCreateDB' => false]);
        $outside = $strict->insert('absent', self::rec(2));
        $this->assertSame(0, $outside['n']);
        $this->assertIsString($outside['error'] ?? null);
        $thrown = $this->failed($strict, ['a', 'absent'], function (\noneDB $t) {
            $t->insert('a', self::rec(3));
            $t->insert('absent', self::rec(2));
        });
        $this->assertRejected($thrown, $outside['error']);
        $this->assertSame(['a', 'made'], $strict->getDBs(false));
        $this->assertSame(1, $db->count('a'), 'the write before the refused one went with it');
    }

    /**
     * @test SPEC §13.1: work a write defers (here the switch to shards once the keys of a shard are given) runs after
     * the commit and not at all after a rollback; and a transaction that crosses the end of a shard
     */
    public function workThatFollowsAWriteRunsAfterTheCommitOnly(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 4];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 2);
        $this->assertFalse($db->getShardInfo('a')['sharded']);

        // taken back: no switch, and (one file) the keys are given again
        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $this->assertSame([2, 3, 4, 5], $t->insert('a', [self::rec(2), self::rec(3), self::rec(4), self::rec(5)])['keys']);
            $this->assertFalse($t->getShardInfo('a')['sharded'], 'the switch waits for the commit');
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $this->assertFalse($db->getShardInfo('a')['sharded']);
        $this->assertSame($a, $this->held($db, 'a'));

        // committed: the switch has run when transaction() returns
        $this->assertSame([2, 3, 4, 5], $db->transaction(['a'], function (\noneDB $t) {
            $keys = $t->insert('a', [self::rec(2), self::rec(3), self::rec(4), self::rec(5)])['keys'];
            $this->assertFalse($t->getShardInfo('a')['sharded'], 'the switch waits for the commit');
            return $keys;
        }));
        $this->assertTrue($db->getShardInfo('a')['sharded']);
        $a += [2 => self::rec(2), 3 => self::rec(3), 4 => self::rec(4), 5 => self::rec(5)];
        $this->assertSame($a, $this->held($db, 'a'));

        // sharded now (keys 0 … 5 in shards 0 and 1): a transaction that goes over the end of shard 1 and comes back
        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $this->assertSame([6, 7, 8, 9], $t->insert('a', [self::rec(6), self::rec(7), self::rec(8), self::rec(9)])['keys']);
            $t->delete('a', ['key' => 1]);
            $this->assertSame(9, $t->count('a'));
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $this->assertSame($a, $this->held($db, 'a'));
        $this->assertSame(['a' => $a], $this->heldElsewhere($config, ['a']));
        $this->assertSame(6, $db->getShardInfo('a')['totalRecords']);
        $this->assertTrue($db->checkIntegrity('a')['ok']);
        // with shards the keys that were taken back stay unused
        $this->assertSame([10], $db->insert('a', self::rec(10))['keys']);
        $this->assertTrue($db->checkIntegrity('a')['ok']);
    }

    // ------------------------------------------------------------------ bytes, files, the report

    /**
     * @test SPEC §13.1/§13.4: a transaction that wrote nothing writes no byte (the lock files too) and leaves
     * lastOperation as it was
     */
    public function aTransactionThatWritesNothingWritesNoByte(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 3);
        $this->seed($db, 'b', 3);
        $reads = function (\noneDB $t) {
            return [$t->find('a', ['n' => 1]), $t->count('b'), $t->query('a')->where(['g' => 0])->get(), $t->sum('b', 'n')];
        };
        $expected = $reads($db); // the same reads outside first: whatever a first read writes is written
        $last = $db->getDurability()['lastOperation'];
        $before = $this->tree();
        $this->assertSame($expected, $db->transaction(['a', 'b'], $reads));
        $this->assertSame($before, $this->tree());
        $this->assertSame($last, $db->getDurability()['lastOperation'], 'no operation of its own');
        // a refused read of a database it did not name changes nothing either
        $this->seed($db, 'c', 1);
        $before = $this->tree();
        $db->transaction(['a'], function (\noneDB $t) {
            try {
                $t->find('c', 0);
            } catch (\LogicException $e) {
            }
        });
        $this->assertSame($before, $this->tree());
    }

    /**
     * @test SPEC §13.4: a transaction that wrote to one database never makes a marker (not the directory either);
     * one that wrote to several leaves none behind; and none of them lists a directory for databases that are there
     */
    public function onlyATransactionOverSeveralDatabasesUsesAMarker(): void
    {
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]); // what the process knows, whatever the runner holds
        $this->seed($db, 'a', 2);
        $this->seed($db, 'b', 2);
        $this->seed($db, 'c', 2);
        $markers = $this->testDbDir . '.nonedb-maintenance/txn';
        $listings = Testing::get('directoryListings');

        $db->transaction(['a', 'b', 'c'], function (\noneDB $t) use ($markers) {
            $t->insert('b', self::rec(5));
            $t->find('a', 0);
            clearstatcache();
            $this->assertDirectoryDoesNotExist($markers);
        });
        clearstatcache();
        $this->assertDirectoryDoesNotExist($markers, 'one database written: no marker, and no directory for one');

        $db->transaction(['a', 'b', 'c'], function (\noneDB $t) use ($markers) {
            $t->insert('a', self::rec(6));
            $t->insert('c', self::rec(7));
            clearstatcache();
            $this->assertSame([], is_dir($markers) ? array_values(array_diff(scandir($markers), ['.', '..'])) : [], 'the marker is the commit: there is none before');
        });
        clearstatcache();
        $this->assertSame([], is_dir($markers) ? array_values(array_diff(scandir($markers), ['.', '..'])) : [], 'removed when every database is done');
        $this->assertSame($listings, Testing::get('directoryListings'), 'no directory was listed for databases that are there');
        $this->assertSame([3, 3, 3], [$db->count('a'), $db->count('b'), $db->count('c')]);
    }

    /** @test DURABILITY.md §6: a transaction is one operation of lastOperation; a bulkWrite() outside keeps its own name */
    public function aTransactionIsOneOperation(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 2);
        $this->seed($db, 'b', 2);
        $db->transaction(['b', 'a'], function (\noneDB $t) {
            $t->insert('a', self::rec(5));
            $t->bulkWrite('b', [['insert', self::rec(6)], ['delete', ['key' => 0]]]);
            $t->query('a')->where(['key' => 0])->increment('n');
        });
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'b', 'committed', false, null], [$last['op'], $last['db'], $last['outcome'], $last['pendingRecovery'] ?? null, $last['reason']]);
        $dbs = $last['dbs'] ?? null;
        $this->assertIsArray($dbs);
        sort($dbs);
        $this->assertSame(['a', 'b'], $dbs, 'every database it named');
        $this->assertSame([1 => self::rec(1), 2 => self::rec(6)], $this->held($db, 'b'), 'the bulkWrite() inside was part of it');

        $thrown = $this->failed($db, ['a'], function (\noneDB $t) {
            $t->insert('a', self::rec(7));
            throw new \DomainException('the reason');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'a', ['a'], 'rolled_back', false, 'the reason'], [$last['op'], $last['db'], $last['dbs'] ?? null, $last['outcome'], $last['pendingRecovery'] ?? null, $last['reason']]);

        $this->assertSame(['results' => [['n' => 1, 'keys' => [3]]]], $db->bulkWrite('a', [['insert', self::rec(8)]]));
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['bulkWrite', 'a', 'committed'], [$last['op'], $last['db'], $last['outcome']]);
    }

    /**
     * @test Plan §8.2: a database a transaction named and did not write keeps what the process holds of it: its next
     * read loads no index again
     */
    public function aDatabaseThatWasNotWrittenKeepsItsCaches(): void
    {
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]); // room for its caches whatever the runner holds
        $this->seed($db, 'a', 3);
        $this->seed($db, 'quiet', 50);
        $this->assertTrue($db->createFieldIndex('quiet', 'v')['success']);
        $this->assertSame([7], array_column($db->find('quiet', ['key' => 7]), 'key'));
        $this->assertSame([9], array_column($db->find('quiet', ['v' => 'v9']), 'key'));
        $loads = function () {
            $stats = Testing::get('indexStats');
            return [$stats['loads'], $stats['bodiesRead'], $stats['pagesRead'], $stats['replayedLines']];
        };
        $before = $loads();
        $this->assertSame([7], array_column($db->find('quiet', ['key' => 7]), 'key'));
        $this->assertSame($before, $loads(), 'a warm read by key loads nothing: the measure of this test');

        $db->transaction(['a', 'quiet'], function (\noneDB $t) {
            $t->insert('a', self::rec(5));
            $this->assertSame(50, $t->count('quiet'));
        });
        $before = $loads();
        $this->assertSame([7], array_column($db->find('quiet', ['key' => 7]), 'key'));
        $this->assertSame($before, $loads(), 'nothing of the database that was only named was dropped');

        $thrown = $this->failed($db, ['a', 'quiet'], function (\noneDB $t) {
            $t->insert('a', self::rec(6));
            throw new \DomainException('back');
        });
        $this->assertInstanceOf(\DomainException::class, $thrown);
        $before = $loads();
        $this->assertSame([7], array_column($db->find('quiet', ['key' => 7]), 'key'));
        $this->assertSame($before, $loads(), 'nor by a rollback of the other database');
    }

    // ------------------------------------------------------------------ a process that ends inside the callback

    public static function endings(): array
    {
        $cases = [];
        // a fatal error that no handler catches: the memory limit
        $fatal = 'ini_set("memory_limit", (string)(memory_get_usage(true) + 2097152)); $waste = str_repeat("x", 268435456);';
        foreach (['exit' => 'exit(0);', 'a fatal error' => $fatal, 'killed' => 'posix_kill(getmypid(), SIGKILL);'] as $how => $code) {
            foreach (['buffer off' => false, 'buffer on' => true] as $buffer => $on) {
                $cases["$how, $buffer"] = [$code, $on];
            }
        }
        return $cases;
    }

    /**
     * @test Plan §8.2: a process that ends inside the callback (exit, a fatal error, a kill) leaves every database as
     * before the transaction, whatever its shutdown still does (a buffer flush among it)
     * @dataProvider endings
     */
    public function aProcessThatEndsInsideTheCallbackLeavesEverythingAsBefore(string $ending, bool $buffered): void
    {
        if (!function_exists('proc_open') || !function_exists('posix_kill')) {
            $this->markTestSkipped('needs proc_open and POSIX signals');
        }
        $config = ['shardingEnabled' => false, 'bufferEnabled' => $buffered];
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        unset($db);
        \noneDB::clearStaticCache();

        $script = $this->childScript('$db = ' . $this->childDb($config) . ';
            $db->insert("other", ["v" => "buffered or not: acknowledged"]);
            $db->transaction(["a", "b"], function ($t) {
                $t->insert("a", ["v" => "inside"]);
                $t->update("b", [["key" => 0], ["set" => ["n" => 500]]]);
                $t->delete("b", ["key" => 1]);
                echo "inside\n";
                ' . $ending . '
            });
            echo "the callback returned\n";');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertStringStartsWith("inside\n", $out, 'the process got into the callback: ' . trim($out . $errors));
        $this->assertStringNotContainsString('the callback returned', $out, 'and ended there');

        // the first sessions of another process
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['a' => $a, 'b' => $b], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b')]);
        $this->assertSame([['v' => 'buffered or not: acknowledged', 'key' => 0]], $db->find('other', 0), 'what was acknowledged before the transaction stays');
        foreach (['a', 'b', 'other'] as $name) {
            $report = $db->checkIntegrity($name);
            $this->assertTrue($report['ok'], $name . ': ' . json_encode(array_diff_key($report, ['recoveryLog' => 1])));
        }
        $this->assertSame([3], $db->insert('a', self::rec(9))['keys'], 'one file: the key of the insert that never was is given again');
    }
}
