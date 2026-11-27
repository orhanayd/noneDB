<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;

/**
 * Random programs of transactions and bulk writes (v4.1 SPEC §13.1, §13.2; plan §8.6) against a model that applies
 * only what was committed. A program is a transaction over one to three databases, or a bulkWrite() of one; it
 * inserts, updates, upserts, increments and deletes, some of its writes are refused (a number operator on a text, a
 * value that a unique rule holds already), and some programs throw in the middle. Between the programs single
 * writes go through the usual paths (the write buffer, when it is on).
 *
 * After every program three things are compared with the model, as CacheTransitionsFuzzTest does: what this process
 * answers, what a process that holds nothing answers, and what the cache coherence check finds (nothing). Inside a
 * transaction every answer is compared with what the program has written so far.
 *
 * Records are known by an id of the test's own, never by their keys (which key an insert gets, and whether a key a
 * rollback freed is given again, is the subject of TransactionTest). Written from the documents before the engine
 * had transaction().
 *
 * The first programs of every run are one of each kind (a transaction that commits, one that throws, one whose
 * refused write goes on up, one whose callback catches it and returns, a bulkWrite() that is applied, one that is
 * refused, a single write): whatever the seed, a run takes back as well as it commits. The rest is random.
 *
 * NONEDB_FUZZ_SEEDS=1,2,3 and NONEDB_FUZZ_STEPS=N run other seeds and more programs.
 */
class TransactionFuzzTest extends RegressionTestCase
{
    private const DBS = ['fa', 'fb', 'fc'];
    /** The database whose ids a rule keeps unique */
    private const UNIQUE = 'fa';

    /** @var array<string, array<int, array>> database => id => record: what is committed */
    private $model = [];
    /** @var int */
    private $nextId = 1;
    /** @var resource|null the process that holds nothing */
    private $cold = null;
    /** @var resource[] */
    private $pipes = [];
    /** @var array<string, int> how the programs ended */
    private $ended = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutCacheCheck('runs the check itself and asserts after every program that it found nothing');
    }

    protected function tearDown(): void
    {
        $this->stopColdProcess();
        CacheCoherence::disable();
        CacheCoherence::take();
        CacheCoherence::counts();
        $this->model = [];
        $this->ended = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the other process

    private function startColdProcess(array $config): void
    {
        $script = $this->childScript('
            while (($line = fgets(STDIN)) !== false) {
                \noneDB::clearStaticCache();
                $db = ' . $this->childDb($config) . ';
                $answers = [];
                foreach (json_decode($line, true) as $name) {
                    $answers[$name] = $db->find($name, 0);
                }
                $db = null;
                echo json_encode($answers), "\n";
                flush();
            }
        ');
        $this->cold = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
        $this->assertIsResource($this->cold);
        stream_set_timeout($this->pipes[1], 60);
    }

    private function stopColdProcess(): void
    {
        if ($this->cold !== null) {
            fclose($this->pipes[0]);
            fclose($this->pipes[1]);
            fclose($this->pipes[2]);
            proc_close($this->cold);
            $this->cold = null;
        }
    }

    private function coldRecords(): array
    {
        fwrite($this->pipes[0], json_encode(self::DBS) . "\n");
        fflush($this->pipes[0]);
        $line = fgets($this->pipes[1]);
        $this->assertIsString($line, 'the other process answers');
        $answers = json_decode($line, true);
        $this->assertIsArray($answers, (string)$line);
        return $answers;
    }

    // ------------------------------------------------------------------ the model

    private function newRecord(): array
    {
        $id = $this->nextId++;
        return ['id' => $id, 't' => 'text' . $id, 'n' => mt_rand(0, 50), 'g' => $id % 4];
    }

    /** Records as an engine answered them, by id (an id that is there twice fails) */
    private function byId(array $records, string $what): array
    {
        $byId = [];
        foreach ($records as $record) {
            unset($record['key']);
            $this->assertArrayNotHasKey($record['id'], $byId, "$what: the id {$record['id']} is there twice");
            $byId[$record['id']] = $record;
        }
        ksort($byId);
        return $byId;
    }

    /**
     * The writes of a program, with what each has to answer, applied to $state as they are made up:
     * [[kind, database, ...arguments, expected answer], ...]. With $refuse one of them is a write the engine refuses
     * (it changes nothing in $state): its index is returned in $refusedAt.
     */
    private function randomWrites(array &$state, array $names, int $count, bool $refuse, ?int &$refusedAt, bool $bulk = false): array
    {
        $writes = [];
        $refusedAt = null;
        $refusal = $refuse ? mt_rand(0, $count - 1) : -1;
        for ($i = 0; $i < $count; $i++) {
            $name = $names[mt_rand(0, count($names) - 1)];
            if ($i === $refusal && $state[$name] === []) {
                // a write can only be refused where there is a record
                foreach ($names as $other) {
                    $name = $state[$other] === [] ? $name : $other;
                }
            }
            $ids = array_keys($state[$name]);
            $id = $ids === [] ? null : $ids[mt_rand(0, count($ids) - 1)];
            if ($i === $refusal && $id !== null) {
                $refusedAt = $i;
                // a number operator on a text; or, where a rule keeps the ids unique, an id that is taken
                $writes[] = $name === self::UNIQUE && mt_rand(0, 1) ? ['duplicate', $name, ['id' => $id, 't' => 'again', 'n' => 0, 'g' => 0]] : ['incText', $name, $id];
                continue;
            }
            $kind = $id === null ? 'insert' : ['insert', 'insert', 'insertMany', 'set', 'inc', 'upsertOld', 'upsertNew', 'delete', 'deleteGroup'][mt_rand(0, 8)];
            if ($bulk && ($kind === 'upsertOld' || $kind === 'upsertNew')) {
                $kind = 'set';
            }
            switch ($kind) {
                case 'insert':
                    $record = $this->newRecord();
                    $state[$name][$record['id']] = $record;
                    $writes[] = ['insert', $name, $record];
                    break;
                case 'insertMany':
                    $records = [$this->newRecord(), $this->newRecord(), $this->newRecord()];
                    foreach ($records as $record) {
                        $state[$name][$record['id']] = $record;
                    }
                    $writes[] = ['insertMany', $name, $records];
                    break;
                case 'set':
                    $value = 'set' . mt_rand(0, 999999);
                    $state[$name][$id]['t'] = $value;
                    $writes[] = ['set', $name, $id, $value];
                    break;
                case 'inc':
                    $by = mt_rand(1, 9);
                    $state[$name][$id]['n'] += $by;
                    $writes[] = ['inc', $name, $id, $by];
                    break;
                case 'upsertOld':
                    $value = 'upserted' . mt_rand(0, 999999);
                    $state[$name][$id]['t'] = $value;
                    $writes[] = ['upsertOld', $name, $id, $value];
                    break;
                case 'upsertNew':
                    $record = $this->newRecord();
                    $state[$name][$record['id']] = $record;
                    $writes[] = ['upsertNew', $name, $record];
                    break;
                case 'delete':
                    unset($state[$name][$id]);
                    $writes[] = ['delete', $name, $id];
                    break;
                case 'deleteGroup':
                    $group = mt_rand(0, 3);
                    $gone = 0;
                    foreach ($state[$name] as $other => $record) {
                        if ($record['g'] === $group) {
                            unset($state[$name][$other]);
                            $gone++;
                        }
                    }
                    $writes[] = ['deleteGroup', $name, $group, $gone];
                    break;
            }
        }
        return $writes;
    }

    /** Make one write through the facade or the query builder and compare its answer */
    private function write(\noneDB $db, array $write, string $what): void
    {
        [$kind, $name] = $write;
        switch ($kind) {
            case 'insert':
                $result = $db->insert($name, $write[2]);
                $this->assertSame(1, $result['n'] ?? null, "$what: " . json_encode($result));
                $this->assertCount(1, $result['keys'] ?? [], "$what: inside a transaction an insert answers its key");
                break;
            case 'insertMany':
                $result = $db->insert($name, $write[2]);
                $this->assertSame(3, $result['n'] ?? null, "$what: " . json_encode($result));
                $keys = $result['keys'] ?? [];
                $this->assertSame([$keys[0] ?? null, ($keys[0] ?? 0) + 1, ($keys[0] ?? 0) + 2], $keys, "$what: the keys of one insert follow each other");
                break;
            case 'set':
                $result = mt_rand(0, 1)
                    ? $db->update($name, [['id' => $write[2]], ['set' => ['t' => $write[3]]]])
                    : $db->query($name)->where(['id' => $write[2]])->update(['t' => $write[3]]);
                $this->assertSame(['n' => 1], $result, $what);
                break;
            case 'inc':
                $result = mt_rand(0, 1)
                    ? $db->increment($name, ['id' => $write[2]], 'n', $write[3])
                    : $db->query($name)->where(['id' => $write[2]])->increment('n', $write[3]);
                $this->assertSame(['n' => 1], $result, $what);
                break;
            case 'upsertOld':
                $this->assertSame(['n' => 1], $db->update($name, [['id' => $write[2]], ['set' => ['t' => $write[3]]]], ['upsert' => true]), $what);
                break;
            case 'upsertNew':
                $record = $write[2];
                $result = $db->update($name, [['id' => $record['id']], ['set' => ['t' => $record['t'], 'n' => $record['n'], 'g' => $record['g']]]], ['upsert' => true]);
                $this->assertSame(0, $result['n'] ?? null, "$what: " . json_encode($result));
                $this->assertIsInt($result['upserted'] ?? null, "$what: " . json_encode($result));
                break;
            case 'delete':
                $result = mt_rand(0, 1) ? $db->delete($name, ['id' => $write[2]]) : $db->query($name)->where(['id' => $write[2]])->delete();
                $this->assertSame(['n' => 1], $result, $what);
                break;
            case 'deleteGroup':
                $this->assertSame(['n' => $write[3]], $db->delete($name, ['g' => $write[2]]), $what);
                break;
            case 'incText':
                $db->increment($name, ['id' => $write[2]], 't');
                break;
            case 'duplicate':
                $db->insert($name, $write[2]);
                break;
        }
    }

    /** The same write as an entry of bulkWrite() */
    private static function entry(array $write): array
    {
        switch ($write[0]) {
            case 'insert':
            case 'duplicate':
                return ['insert', $write[2]];
            case 'insertMany':
                return ['insert', $write[2]];
            case 'set':
                return ['update', ['id' => $write[2]], ['set' => ['t' => $write[3]]]];
            case 'inc':
                return ['update', ['id' => $write[2]], ['inc' => ['n' => $write[3]]]];
            case 'incText':
                return ['update', ['id' => $write[2]], ['inc' => ['t' => 1]]];
            case 'delete':
                return ['delete', ['id' => $write[2]]];
            default: // deleteGroup
                return ['delete', ['g' => $write[2]]];
        }
    }

    /** What a bulkWrite() answers for the entry of a write that is not refused */
    private static function entryAnswer(array $write): ?int
    {
        switch ($write[0]) {
            case 'insert':
                return 1;
            case 'insertMany':
                return 3;
            case 'deleteGroup':
                return $write[3];
            default:
                return 1;
        }
    }

    // ------------------------------------------------------------------ the programs

    /**
     * A transaction over one to three databases; the model takes its writes when it commits, and only then.
     * $ending: how it has to end (it names all three databases then), null = at random
     */
    private function transactionProgram(\noneDB $db, string $what, ?string $ending = null): void
    {
        $names = self::DBS;
        shuffle($names);
        $names = array_slice($names, 0, $ending === null ? mt_rand(1, 3) : 3);
        $state = $this->model;
        $ending = $ending ?? ['commit', 'commit', 'commit', 'throw', 'refused, thrown on', 'refused, caught'][mt_rand(0, 5)];
        $writes = $this->randomWrites($state, $names, mt_rand(1, 7), $ending[0] === 'r', $refusedAt);
        if ($ending[0] === 'r' && $refusedAt === null) {
            $ending = 'commit'; // nothing there to refuse a write
        }
        $stopAt = $ending === 'throw' ? mt_rand(0, count($writes)) : ($refusedAt ?? count($writes));
        $boom = new \DomainException("program $what");
        $rejected = null;
        $expected = $this->model;
        $thrown = null;
        $value = null;
        try {
            $value = $db->transaction($names, function (\noneDB $t) use ($writes, $names, $stopAt, $ending, $boom, $what, &$rejected, &$expected) {
                foreach ($writes as $i => $write) {
                    if ($i === $stopAt && $ending === 'throw') {
                        throw $boom;
                    }
                    if ($i === $stopAt) {
                        try {
                            $this->write($t, $write, "$what, write $i");
                        } catch (\PHPUnit\Framework\Exception $e) {
                            throw $e;
                        } catch (\RuntimeException $e) {
                            $rejected = $e;
                        }
                        $this->assertNotNull($rejected, "$what, write $i ({$write[0]}): a refused write throws inside a transaction");
                        if ($ending === 'refused, thrown on') {
                            throw $rejected;
                        }
                        return 'the callback went on and returned';
                    }
                    $this->write($t, $write, "$what, write $i");
                    // what the transaction has written so far is what it reads
                    $this->applyTo($expected, $write);
                    $name = $write[1];
                    $this->assertSame($expected[$name], $this->byId($t->find($name, 0), "$what, after write $i"), "$what: a read inside sees the writes so far (after write $i, {$write[0]})");
                }
                if ($ending === 'throw') {
                    throw $boom;
                }
                return 'committed';
            });
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\Error $e) {
            throw $e;
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        if ($ending === 'commit') {
            $this->assertNull($thrown, "$what: " . ($thrown === null ? '' : get_class($thrown) . ': ' . $thrown->getMessage()));
            $this->assertSame('committed', $value, $what);
            $this->model = $state;
        } elseif ($ending === 'throw') {
            $this->assertSame($boom, $thrown, "$what: the exception of the callback");
        } else {
            $this->assertNotNull($rejected, $what);
            $this->assertSame(\noneDB::WRITE_REJECTED, $rejected->getCode(), "$what: " . $rejected->getMessage());
            $this->assertSame($rejected, $thrown, "$what: the first exception, also when the callback caught it and returned (it returned " . json_encode($value) . ')');
        }
        $this->ended["transaction: $ending"] = ($this->ended["transaction: $ending"] ?? 0) + 1;
    }

    /** One write applied to a state by its own description (the model inside a transaction) */
    private function applyTo(array &$state, array $write): void
    {
        [$kind, $name] = $write;
        switch ($kind) {
            case 'insert':
            case 'upsertNew':
                $state[$name][$write[2]['id']] = $write[2];
                break;
            case 'insertMany':
                foreach ($write[2] as $record) {
                    $state[$name][$record['id']] = $record;
                }
                break;
            case 'set':
            case 'upsertOld':
                $state[$name][$write[2]]['t'] = $write[3];
                break;
            case 'inc':
                $state[$name][$write[2]]['n'] += $write[3];
                break;
            case 'delete':
                unset($state[$name][$write[2]]);
                break;
            case 'deleteGroup':
                foreach ($state[$name] as $id => $record) {
                    if ($record['g'] === $write[2]) {
                        unset($state[$name][$id]);
                    }
                }
                break;
        }
        ksort($state[$name]);
    }

    /**
     * A bulkWrite() of one database, outside a transaction: all of its entries, or (one of them refused) none.
     * $refuse: whether an entry is to be refused (a database that has records is taken then), null = at random
     */
    private function bulkProgram(\noneDB $db, string $what, ?bool $refuse = null): void
    {
        $name = self::DBS[mt_rand(0, 2)];
        if ($refuse === true) {
            foreach (self::DBS as $other) {
                $name = $this->model[$name] === [] ? $other : $name;
            }
        }
        $state = $this->model;
        $refuse = $refuse ?? mt_rand(0, 3) === 0;
        $writes = $this->randomWrites($state, [$name], mt_rand(1, 6), $refuse, $refusedAt, true);
        $result = $db->bulkWrite($name, array_map([self::class, 'entry'], $writes));
        if ($refusedAt === null) {
            $this->assertArrayNotHasKey('error', $result, "$what: " . json_encode($result));
            $this->assertSame(array_map([self::class, 'entryAnswer'], $writes), array_column($result['results'], 'n'), $what);
            $this->model = $state;
            $this->ended['bulkWrite: all'] = ($this->ended['bulkWrite: all'] ?? 0) + 1;
        } else {
            $this->assertSame([], $result['results'] ?? null, "$what: " . json_encode($result));
            $this->assertIsString($result['error'] ?? null, $what);
            $this->assertSame($refusedAt, $result['op'] ?? null, "$what: the entry that was refused");
            $this->ended['bulkWrite: none'] = ($this->ended['bulkWrite: none'] ?? 0) + 1;
        }
    }

    /** A single write outside any program (an insert goes through the write buffer when it is on) */
    private function singleWrite(\noneDB $db, string $what, ?string $name = null): void
    {
        $name = $name ?? self::DBS[mt_rand(0, 2)];
        $record = $this->newRecord();
        $result = $db->insert($name, $record);
        $this->assertSame(1, $result['n'] ?? null, "$what: " . json_encode($result));
        $this->model[$name][$record['id']] = $record;
        $this->ended['a single insert'] = ($this->ended['a single insert'] ?? 0) + 1;
    }

    private function fuzz(array $config, int $seed, int $programs): void
    {
        $this->cleanTestDirectory();
        $this->model = array_fill_keys(self::DBS, []);
        $this->nextId = 1;
        $this->ended = [];
        mt_srand($seed);
        $db = $this->db($config);
        $this->assertSame(['ok' => true], $db->setRules(self::UNIQUE, ['unique' => ['id']]));
        $this->startColdProcess($config);
        CacheCoherence::take();
        CacheCoherence::counts();
        CacheCoherence::enable();
        // Something to refuse a write with, in every database
        foreach (self::DBS as $name) {
            for ($i = 0; $i < 5; $i++) {
                $this->singleWrite($db, "seed $seed, the first records", $name);
            }
        }
        $first = ['commit', 'throw', 'refused, thrown on', 'refused, caught', 'bulkWrite: all', 'bulkWrite: none', 'a single insert'];
        for ($i = 0; $i < $programs; $i++) {
            $what = "seed $seed, program $i";
            $kind = $first[$i] ?? ['transaction', 'transaction', 'transaction', 'transaction', 'transaction', 'transaction', 'bulkWrite', 'bulkWrite', 'a single insert', 'a single insert'][mt_rand(0, 9)];
            if ($kind === 'a single insert') {
                $this->singleWrite($db, $what);
            } elseif (strpos($kind, 'bulkWrite') === 0) {
                $this->bulkProgram($db, $what, $kind === 'bulkWrite' ? null : $kind === 'bulkWrite: none');
            } else {
                $this->transactionProgram($db, $what, $kind === 'transaction' ? null : $kind);
            }
            if (mt_rand(0, 14) === 0) {
                // a process that starts again: nothing held
                $db = null;
                \noneDB::clearStaticCache();
                $db = $this->db($config);
            }
            $cold = $this->coldRecords();
            foreach (self::DBS as $name) {
                ksort($this->model[$name]);
                $this->assertSame($this->model[$name], $this->byId($cold[$name], "$what, the other process"), "$what: $name as a process that holds nothing reads it");
                $this->assertSame($this->model[$name], $this->byId($db->find($name, 0), "$what, this process"), "$what: $name as this process reads it");
                $this->assertSame(count($this->model[$name]), $db->count($name), "$what: $name");
            }
            $this->assertSame([], CacheCoherence::take(), "$what: the cache check");
        }
        foreach (self::DBS as $name) {
            $report = $db->checkIntegrity($name);
            $this->assertTrue($report['ok'], "seed $seed, $name: " . json_encode(array_diff_key($report, ['recoveryLog' => 1])));
        }
        // The run covered what it is about (a run that never commits or never takes back would test little)
        if ($programs >= count($first)) {
            foreach (['transaction: commit', 'transaction: throw', 'transaction: refused, thrown on', 'transaction: refused, caught', 'bulkWrite: all', 'bulkWrite: none'] as $ending) {
                $this->assertGreaterThan(0, $this->ended[$ending] ?? 0, "seed $seed: no program ended as \"$ending\": " . json_encode($this->ended));
            }
        }
        [$checked] = CacheCoherence::counts();
        $this->assertGreaterThan($programs, $checked, 'the cache check ran in the sessions of the run');
        CacheCoherence::disable();
        $this->stopColdProcess();
        $db = null;
    }

    public static function layouts(): array
    {
        return [
            'one file' => [['shardingEnabled' => false]],
            'shards of 4' => [['shardingEnabled' => true, 'shardSize' => 4]],
            'one file, write buffer' => [['shardingEnabled' => false, 'bufferEnabled' => true]],
            'shards of 5, write buffer' => [['shardingEnabled' => true, 'shardSize' => 5, 'bufferEnabled' => true]],
        ];
    }

    /**
     * @test (a process of its own: the run, its models and the cache check are not the runner's memory)
     * @dataProvider layouts
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function onlyWhatWasCommittedIsThere(array $config): void
    {
        $seeds = [8101];
        $extra = getenv('NONEDB_FUZZ_SEEDS');
        if (is_string($extra) && $extra !== '') {
            $seeds = array_map('intval', explode(',', $extra));
        }
        $programs = (int)(getenv('NONEDB_FUZZ_STEPS') ?: 40);
        foreach ($seeds as $seed) {
            $this->fuzz($config, $seed, $programs);
        }
    }
}
