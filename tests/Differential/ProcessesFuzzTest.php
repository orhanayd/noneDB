<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\RegressionTestCase;

/**
 * Several processes that stay alive take turns on one database, and every answer is compared with a model of the
 * records the test keeps (a PHP array). Each process keeps what it has loaded and learned, in its own way: one with
 * the usual settings, one that may keep nothing between operations (`cacheMemoryLimit` 1: every lookup goes through
 * the files, as under a web server), one that in a layout of its own writes through the write buffer. What one of
 * them writes, builds, drops or compacts, the others meet with what they held before.
 *
 * Reads are steps like the others, chosen at random: nothing reads the whole database after every write (that is
 * CacheTransitionsFuzzTest's way, and it puts every derived file in order before the next write comes). So a state
 * one write leaves is met by whatever comes next: another write, a write of several steps in one lock session, a
 * lookup of a process that has not seen the file yet. The shape comes from the independent review of 2026-11-27,
 * whose run of this kind found that a lookup could skip a shard the global field index had no room for yet
 * (GlobalFieldIndexGrowthTest); CacheTransitionsFuzzTest does not meet that defect, this run does (see SEEDS).
 * Its own first runs found two more things: a refused write that left a recovery due (RefusedWriteTest) and a
 * check of a unique rule that read the database thousands of times under a small cache limit (UniqueCheckTest).
 *
 * Expected values: the model applies each step as the documents say (docs/API.md, docs/QUERY.md): `n` is the number
 * of matching records; a refused write changes nothing and names its entry; a unique rule refuses a value a record
 * holds. Keys come from the engine's answers; the test checks that none is given twice, that a record keeps its key,
 * and that find() answers in key order. Every record has a `uid` of the test's own.
 *
 * NONEDB_FUZZ_SEEDS=1,2,3 and NONEDB_FUZZ_STEPS=N run other seeds and longer sequences; NONEDB_FUZZ_TRACE=FILE appends
 * every step and its answer. In a NONEDB_CACHE_CHECK run
 * every lock session of every process is checked too (RegressionTestCase::childScript()).
 */
class ProcessesFuzzTest extends RegressionTestCase
{
    private const DB = 'f';
    private const CITIES = ['A', 'B', 'C', 'D', 'E'];
    /** With more records than this, half of the insert steps delete instead and a bulkWrite() adds fewer */
    private const MANY = 90;
    /**
     * The seeds of a usual run. The runs of 6, 14 and 16 meet the defect of GlobalFieldIndexGrowthTest (shown by
     * putting it back: build/evidence/V4.1/mutation/review-findings.md): 6 and 16 in shards of ten (the process that
     * keeps nothing, and one with the usual settings), 14 in the layout that begins as one file.
     */
    private const SEEDS = [1, 6, 14, 16];

    /** @var array<int, array> uid => record without its key */
    private $model = [];
    /** @var array<int, int> uid => the key the record was seen with */
    private $keys = [];
    /** @var array<int, true> every key an insert answered */
    private $given = [];
    /** @var int */
    private $nextUid = 1;
    /** @var array<string, true> fields with a field index made by a step */
    private $indexed = [];
    /** @var bool */
    private $spatial = false;
    /** @var bool the rule "u is unique" is set */
    private $unique = false;
    /** @var array[] [process, stdin, stdout, writes through the buffer] */
    private $workers = [];
    /** @var string[] the last steps and their answers */
    private $trace = [];

    protected function tearDown(): void
    {
        $this->stopWorkers();
        $this->model = $this->keys = $this->given = $this->trace = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------------ the processes

    private function startWorkers(array $configs): void
    {
        $this->stopWorkers();
        foreach ($configs as $config) {
            $script = $this->childScript('
                $db = ' . $this->childDb($config) . ';
                while (($line = fgets(STDIN)) !== false) {
                    [$method, $arguments] = json_decode($line, true);
                    try {
                        $answer = $method === "q"
                            ? $db->query($arguments[0])->where($arguments[1])->get()
                            : $db->$method(...$arguments);
                        echo json_encode(["answer" => $answer], JSON_PRESERVE_ZERO_FRACTION), "\n";
                    } catch (\Throwable $e) {
                        echo json_encode(["thrown" => get_class($e) . ": " . $e->getMessage()]), "\n";
                    }
                    flush();
                }
            ');
            $process = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::NULL_DEVICE, 'w']], $pipes);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 300);
            $this->workers[] = [$process, $pipes[0], $pipes[1], !empty($config['bufferEnabled'])];
        }
    }

    private function stopWorkers(): void
    {
        foreach ($this->workers as [$process, $stdin, $stdout]) {
            fclose($stdin);
            fclose($stdout);
            proc_close($process);
        }
        $this->workers = [];
    }

    /** One call of process $w; an exception there fails the test */
    private function ask(int $w, string $method, array $arguments, string $what)
    {
        fwrite($this->workers[$w][1], json_encode([$method, $arguments], JSON_PRESERVE_ZERO_FRACTION) . "\n");
        fflush($this->workers[$w][1]);
        $line = fgets($this->workers[$w][2]);
        $this->assertIsString($line, "$what: process $w gave no answer" . $this->recent());
        $reply = json_decode($line, true);
        $this->assertIsArray($reply, "$what: process $w answered " . substr($line, 0, 300) . $this->recent());
        $this->assertArrayNotHasKey('thrown', $reply, "$what: process $w threw " . ($reply['thrown'] ?? '') . $this->recent());
        $this->trace[] = "$what -> " . substr(json_encode($reply['answer']), 0, 160);
        if (count($this->trace) > 40) {
            array_shift($this->trace);
        }
        if (is_string(getenv('NONEDB_FUZZ_TRACE')) && getenv('NONEDB_FUZZ_TRACE') !== '') {
            file_put_contents(getenv('NONEDB_FUZZ_TRACE'), "$what -> " . substr(json_encode($reply['answer']), 0, 300) . "\n", FILE_APPEND);
        }
        return $reply['answer'];
    }

    private function recent(): string
    {
        return "\nthe steps before:\n  " . implode("\n  ", array_slice($this->trace, -14));
    }

    // ------------------------------------------------------------------ the model

    private function newRecord(): array
    {
        $uid = $this->nextUid++;
        return ['uid' => $uid, 'city' => self::CITIES[mt_rand(0, 4)], 'g' => mt_rand(0, 3), 'n' => mt_rand(0, 9), 'u' => "u$uid",
            // some lines longer than the 256 bytes a checksum covers, some shorter
            'pad' => str_repeat('p', mt_rand(0, 2) === 0 ? 0 : 300),
            'loc' => ['type' => 'Point', 'coordinates' => [20.5 + mt_rand(0, 9), 30.5 + mt_rand(0, 9)]]];
    }

    /** True when $record holds every value of $filter (plain equalities, or `$or` of such filters) */
    private static function holds(array $record, array $filter): bool
    {
        foreach ($filter as $field => $value) {
            if ($field === '$or') {
                $any = false;
                foreach ($value as $branch) {
                    $any = $any || self::holds($record, $branch);
                }
                if (!$any) {
                    return false;
                }
            } elseif (!array_key_exists($field, $record) || $record[$field] !== $value) {
                return false;
            }
        }
        return true;
    }

    /** The uids of the records of $model that hold $filter, ascending */
    private static function matching(array $model, array $filter): array
    {
        $uids = [];
        foreach ($model as $uid => $record) {
            if (self::holds($record, $filter)) {
                $uids[] = $uid;
            }
        }
        sort($uids);
        return $uids;
    }

    /** Apply a write of a bulkWrite() (or a single one) to $model: the number of records it matched or added */
    private static function apply(array &$model, array $entry): int
    {
        if ($entry[0] === 'insert') {
            foreach ($entry[1] as $record) {
                $model[$record['uid']] = $record;
            }
            return count($entry[1]);
        }
        $uids = self::matching($model, $entry[1]);
        foreach ($uids as $uid) {
            if ($entry[0] === 'delete') {
                unset($model[$uid]);
                continue;
            }
            foreach ($entry[2]['set'] ?? [] as $field => $value) {
                $model[$uid][$field] = $value;
            }
            foreach ($entry[2]['inc'] ?? [] as $field => $by) {
                $model[$uid][$field] += $by;
            }
        }
        return count($uids);
    }

    private function randomFilter(): array
    {
        switch (mt_rand(0, 3)) {
            case 0:
                return ['city' => self::CITIES[mt_rand(0, 4)]];
            case 1:
                return ['g' => mt_rand(0, 3)];
            case 2:
                return ['city' => self::CITIES[mt_rand(0, 4)], 'g' => mt_rand(0, 3)];
            default:
                // by the value the unique rule is on: one record, or none
                return ['u' => 'u' . mt_rand(1, $this->nextUid + 3)];
        }
    }

    private function randomChange(): array
    {
        return mt_rand(0, 2) === 0 ? ['inc' => ['n' => mt_rand(1, 5)]] : ['set' => ['city' => self::CITIES[mt_rand(0, 4)]]];
    }

    /** The keys of an insert's answer: never given before, ascending, one a record */
    private function keep(array $records, array $keys, string $what): void
    {
        $this->assertCount(count($records), $keys, $what . $this->recent());
        $last = -1;
        foreach (array_values($records) as $i => $record) {
            $this->assertIsInt($keys[$i], $what);
            $this->assertGreaterThan($last, $keys[$i], "$what: keys in the order of the records" . $this->recent());
            $this->assertArrayNotHasKey($keys[$i], $this->given, "$what: key {$keys[$i]} was given before" . $this->recent());
            $last = $keys[$i];
            $this->given[$keys[$i]] = true;
            $this->keys[$record['uid']] = $keys[$i];
        }
    }

    /** $rows are exactly the records of the model with these uids, each with the key it always had */
    private function assertRows(array $uids, $rows, string $what, bool $inKeyOrder): void
    {
        $this->assertIsArray($rows, $what . $this->recent());
        $got = [];
        $last = -1;
        foreach ($rows as $row) {
            $this->assertIsInt($row['key'] ?? null, "$what: every record has its key" . $this->recent());
            $key = $row['key'];
            unset($row['key']);
            $uid = $row['uid'] ?? null;
            $this->assertArrayNotHasKey($uid, $got, "$what: record $uid twice" . $this->recent());
            $got[$uid] = $row;
            if (isset($this->keys[$uid])) {
                $this->assertSame($this->keys[$uid], $key, "$what: record $uid keeps its key" . $this->recent());
            } else {
                $this->keys[$uid] = $key; // it went through the write buffer: its key was given at the flush
            }
            if ($inKeyOrder) {
                $this->assertGreaterThan($last, $key, "$what: in key order" . $this->recent());
                $last = $key;
            }
        }
        ksort($got);
        $this->assertSame(array_intersect_key($this->model, array_flip($uids)), $got, $what . $this->recent());
    }

    // ------------------------------------------------------------------ the run

    private function fuzz(array $configs, int $seed, int $steps): void
    {
        mt_srand($seed);
        $this->cleanTestDirectory();
        $this->model = $this->keys = $this->given = $this->indexed = $this->trace = [];
        $this->nextUid = 1;
        $this->spatial = $this->unique = false;
        $this->startWorkers($configs);
        $workers = count($configs);

        // The database exists before the steps begin: twelve records, written by the first process
        $records = [];
        for ($i = 0; $i < 12; $i++) {
            $records[] = $this->newRecord();
        }
        $answer = $this->ask(0, 'insert', [self::DB, $records], "seed $seed: the first records");
        $this->assertSame(12, $answer['n'] ?? null);
        if (isset($answer['keys'])) {
            $this->keep($records, $answer['keys'], "seed $seed: the first records");
        }
        self::apply($this->model, ['insert', $records]);

        for ($step = 0; $step < $steps; $step++) {
            $w = mt_rand(0, $workers - 1);
            $what = "seed $seed step $step, process $w";
            $kind = mt_rand(0, 99);
            if ($kind < 20 && count($this->model) > self::MANY && mt_rand(0, 1)) {
                // The database stays small (its shards come and go instead): a quarter of the records leave
                $entry = ['delete', ['g' => mt_rand(0, 3)]];
                $what .= ' delete ' . json_encode($entry[1]);
                $answer = $this->ask($w, 'delete', [self::DB, $entry[1]], $what);
                $this->assertSame(['n' => self::apply($this->model, $entry)], $answer, $what . $this->recent());
            } elseif ($kind < 20) {
                $this->insertStep($w, $what);
            } elseif ($kind < 32) {
                $entry = ['update', $this->randomFilter(), $this->randomChange()];
                $what .= ' update ' . json_encode([$entry[1], $entry[2]]);
                $answer = $this->ask($w, 'update', [self::DB, [$entry[1], $entry[2]]], $what);
                $this->assertSame(['n' => self::apply($this->model, $entry)], $answer, $what . $this->recent());
            } elseif ($kind < 38) {
                $entry = ['delete', $this->randomFilter()];
                $what .= ' delete ' . json_encode($entry[1]);
                $answer = $this->ask($w, 'delete', [self::DB, $entry[1]], $what);
                $this->assertSame(['n' => self::apply($this->model, $entry)], $answer, $what . $this->recent());
            } elseif ($kind < 58) {
                $this->bulkStep($w, $what, $kind < 50);
            } elseif ($kind < 80) {
                $this->readStep($w, $what);
            } elseif ($kind < 85) {
                // A box whose sides lie between the grid lines the points are on
                $west = 20.0 + mt_rand(0, 8);
                $south = 30.0 + mt_rand(0, 8);
                $box = [$west, $south, $west + mt_rand(1, 4), $south + mt_rand(1, 4)];
                $what .= ' withinBBox ' . json_encode($box);
                $uids = [];
                foreach ($this->model as $uid => $record) {
                    [$x, $y] = $record['loc']['coordinates'];
                    if ($x > $box[0] && $x < $box[2] && $y > $box[1] && $y < $box[3]) {
                        $uids[] = $uid;
                    }
                }
                $this->assertRows($uids, $this->ask($w, 'withinBBox', array_merge([self::DB, 'loc'], $box), $what), $what, false);
            } elseif ($kind < 88) {
                $what .= ' compact';
                $this->assertTrue($this->ask($w, 'compact', [self::DB], $what)['success'] ?? null, $what . $this->recent());
            } elseif ($kind < 92) {
                $field = mt_rand(0, 1) ? 'city' : 'g';
                if (mt_rand(0, 3) !== 0) {
                    // (an index that is there is made again: docs/API.md "Field indexes")
                    $what .= " createFieldIndex $field";
                    $answer = $this->ask($w, 'createFieldIndex', [self::DB, $field], $what);
                    $this->assertSame([true, count($this->model)], [$answer['success'] ?? null, $answer['indexed'] ?? null], $what . $this->recent());
                    $this->indexed[$field] = true;
                } else {
                    $what .= " dropFieldIndex $field";
                    $answer = $this->ask($w, 'dropFieldIndex', [self::DB, $field], $what);
                    $this->assertSame(isset($this->indexed[$field]), $answer['success'] ?? null, $what . $this->recent());
                    unset($this->indexed[$field]);
                }
            } elseif ($kind < 94) {
                if (mt_rand(0, 3) !== 0) {
                    $what .= ' createSpatialIndex';
                    $answer = $this->ask($w, 'createSpatialIndex', [self::DB, 'loc'], $what);
                    $this->assertSame(!$this->spatial, $answer['success'] ?? null, $what . $this->recent());
                    $this->spatial = true;
                } else {
                    $what .= ' dropSpatialIndex';
                    $this->assertTrue($this->ask($w, 'dropSpatialIndex', [self::DB, 'loc'], $what)['success'] ?? null, $what . $this->recent());
                    $this->spatial = false;
                }
            } elseif ($kind < 97) {
                // The rule goes on (no two records hold one u: each has its own) or off
                $this->unique = !$this->unique;
                $what .= ' setRules ' . ($this->unique ? 'unique u' : 'none');
                $this->assertSame(['ok' => true], $this->ask($w, 'setRules', [self::DB, $this->unique ? ['unique' => ['u']] : []], $what), $what . $this->recent());
            } else {
                $this->integrityStep($w, $what);
            }
            if ($step % 40 === 39) {
                $this->everyProcessSeesTheModel("seed $seed after step $step");
            }
        }
        $this->everyProcessSeesTheModel("seed $seed at the end");
        $this->integrityStep(mt_rand(0, $workers - 1), "seed $seed at the end");
        $this->stopWorkers();
    }

    private function insertStep(int $w, string $what): void
    {
        $records = [];
        for ($i = mt_rand(1, 4); $i > 0; $i--) {
            $records[] = $this->newRecord();
        }
        if ($this->unique && $this->model !== [] && mt_rand(0, 3) === 0) {
            // One of them holds a value a record of the database has: the rule refuses the insert, nothing is added
            $held = $this->model[array_rand($this->model)]['u'];
            $records[mt_rand(0, count($records) - 1)]['u'] = $held;
            $what .= ' insert ' . count($records) . " records, one of them with the u of a record ($held)";
            $answer = $this->ask($w, 'insert', [self::DB, $records], $what);
            $this->assertSame(['n' => 0, 'error' => "unique: 'u' already holds \"$held\""], $answer, $what . $this->recent());
            return;
        }
        $what .= ' insert ' . count($records);
        $answer = $this->ask($w, 'insert', [self::DB, $records], $what);
        $this->assertSame(count($records), $answer['n'] ?? null, $what . $this->recent());
        if (isset($answer['keys'])) {
            $this->keep($records, $answer['keys'], $what);
        } else {
            // Through the write buffer (not under a unique rule): the keys are given at the flush
            $this->assertTrue($this->workers[$w][3] && !$this->unique, "$what: an insert that is written at once answers its keys" . $this->recent());
        }
        self::apply($this->model, ['insert', $records]);
    }

    /** A bulkWrite() of one to three writes; a refused one ends with an entry that can't be applied: all is undone */
    private function bulkStep(int $w, string $what, bool $refused): void
    {
        $after = $this->model;
        $entries = [];
        $counts = [];
        for ($i = mt_rand(1, 3); $i > 0; $i--) {
            switch (mt_rand(0, 3)) {
                case 0:
                    $records = [];
                    for ($j = mt_rand(1, count($after) > self::MANY ? 4 : 12); $j > 0; $j--) {
                        $records[] = $this->newRecord();
                    }
                    $entry = ['insert', $records];
                    break;
                case 1:
                    $entry = ['delete', ['city' => self::CITIES[mt_rand(0, 4)], 'g' => mt_rand(0, 3)]];
                    break;
                default:
                    $entry = ['update', $this->randomFilter(), $this->randomChange()];
            }
            $entries[] = $entry;
            $counts[] = self::apply($after, $entry);
        }
        $reason = null;
        if ($refused && $after !== []) {
            $target = array_rand($after);
            if ($this->unique && mt_rand(0, 1)) {
                // a record with the u of one the database holds after the entries before it
                $entries[] = ['insert', [['u' => $after[$target]['u']] + $this->newRecord()]];
                $reason = "unique: 'u' already holds";
            } else {
                // city is a text: it can't be counted up
                $entries[] = ['update', ['uid' => $target], ['inc' => ['city' => 1]]];
                $reason = 'is not a number';
            }
        }
        $what .= ' bulkWrite ' . json_encode(array_map(function ($entry) {
            return $entry[0] === 'insert' ? ['insert', count($entry[1])] : array_slice($entry, 0, 3);
        }, $entries)) . ($reason === null ? '' : " (refused: $reason)");
        $answer = $this->ask($w, 'bulkWrite', [self::DB, $entries], $what);
        if ($reason !== null) {
            $this->assertSame([[], count($entries) - 1], [$answer['results'] ?? null, $answer['op'] ?? null], $what . $this->recent());
            $this->assertStringContainsString($reason, $answer['error'] ?? '', $what . $this->recent());
            return; // nothing of it is there: the model stays
        }
        $this->assertArrayNotHasKey('error', $answer, $what . $this->recent());
        $this->assertCount(count($entries), $answer['results'] ?? [], $what . $this->recent());
        foreach ($entries as $i => $entry) {
            $this->assertSame($counts[$i], $answer['results'][$i]['n'] ?? null, "$what: entry $i" . $this->recent());
            if ($entry[0] === 'insert') {
                $this->keep($entry[1], $answer['results'][$i]['keys'] ?? [], "$what: entry $i"); // never through the buffer
            }
        }
        $this->model = $after;
    }

    private function readStep(int $w, string $what): void
    {
        $filter = $this->randomFilter();
        $shape = mt_rand(0, 5);
        if ($shape === 0) {
            // two values of one field in one call
            $filter = mt_rand(0, 1)
                ? ['$or' => [['city' => self::CITIES[mt_rand(0, 4)]], ['city' => self::CITIES[mt_rand(0, 4)]]]]
                : ['$or' => [['g' => mt_rand(0, 3)], ['g' => mt_rand(0, 3)]]];
        }
        $uids = self::matching($this->model, $filter);
        if ($shape === 1) {
            $what .= ' count ' . json_encode($filter);
            $this->assertSame(count($uids), $this->ask($w, 'count', [self::DB, $filter], $what), $what . $this->recent());
        } elseif ($shape === 2) {
            $what .= ' query()->where ' . json_encode($filter);
            $this->assertRows($uids, $this->ask($w, 'q', [self::DB, $filter], $what), $what, false);
        } else {
            $what .= ' find ' . json_encode($filter);
            $this->assertRows($uids, $this->ask($w, 'find', [self::DB, $filter], $what), $what, true);
        }
    }

    private function integrityStep(int $w, string $what): void
    {
        $what .= ' checkIntegrity';
        $report = $this->ask($w, 'checkIntegrity', [self::DB], $what);
        $this->assertTrue($report['ok'] ?? null, "$what: " . json_encode($report) . $this->recent());
        // (records still in the write buffer are counted apart: the check writes nothing, so it flushes nothing)
        $this->assertSame(count($this->model), ($report['records'] ?? 0) + ($report['bufferedRecords'] ?? 0), $what . $this->recent());
    }

    private function everyProcessSeesTheModel(string $what): void
    {
        $uids = array_keys($this->model);
        sort($uids);
        foreach (array_keys($this->workers) as $w) {
            $this->assertRows($uids, $this->ask($w, 'find', [self::DB, 0], "$what, process $w: everything"), "$what, process $w: everything", true);
            $this->assertSame(count($uids), $this->ask($w, 'count', [self::DB, 0], "$what, process $w: count"), "$what, process $w: count" . $this->recent());
        }
    }

    /** @return array<string, array{0: array[]}> the settings of the three processes */
    public static function layouts(): array
    {
        $shards = ['shardingEnabled' => true, 'shardSize' => 10];
        return [
            'shards of ten' => [[$shards, $shards + ['cacheMemoryLimit' => 1], $shards]],
            'shards of ten, one process writes through the buffer' => [[$shards, $shards + ['cacheMemoryLimit' => 1], $shards + ['bufferEnabled' => true]]],
            'one file that becomes shards of forty' => [[
                ['shardingEnabled' => true, 'shardSize' => 40], ['shardingEnabled' => true, 'shardSize' => 40, 'cacheMemoryLimit' => 1],
                ['shardingEnabled' => true, 'shardSize' => 40],
            ]],
        ];
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function everyProcessAnswersAsTheModel(array $configs): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('needs proc_open');
        }
        $seeds = self::SEEDS;
        $extra = getenv('NONEDB_FUZZ_SEEDS');
        if (is_string($extra) && trim($extra) !== '') {
            $seeds = array_map('intval', array_filter(array_map('trim', explode(',', $extra)), 'strlen'));
        }
        $steps = (int)(getenv('NONEDB_FUZZ_STEPS') ?: 300);
        foreach ($seeds as $seed) {
            $this->fuzz($configs, $seed, $steps);
        }
    }
}
