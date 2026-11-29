<?php

namespace noneDB\Tests\Differential;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;

/**
 * Random sequences of the transitions the caches and the derived files go through: writes of every kind, writes
 * that are refused after they appended (a rollback), a unique rule, lost derived files, compaction, the switch to
 * shards, backup and restore, field and spatial indexes built and dropped, the write buffer, a second instance with
 * caches of its own, a process that starts again. After every step three things are compared with an independent
 * model of the records (a PHP array the test keeps):
 *
 *  - what this process answers (it holds caches);
 *  - what another process answers that holds nothing (it reads the files as they are);
 *  - what the cache coherence check finds (tests/Support/CacheCoherence.php): nothing.
 *
 * Keys are taken from the engine's answers (which key an insert gets is the subject of other tests); the model
 * checks that a key is never given twice, also after a restore. Every record has an id of the test's own, so that a
 * record that went through the write buffer (its key is given at the flush) is known again.
 *
 * NONEDB_FUZZ_SEEDS=1,2,3 and NONEDB_FUZZ_STEPS=N run other seeds and longer sequences; NONEDB_FUZZ_STATS=FILE appends
 * how often each kind of step ran (one JSON line per run).
 */
class CacheTransitionsFuzzTest extends RegressionTestCase
{
    /** @var array<int, array> key => record without its key */
    private $model = [];
    /** @var array<int, true> every key an insert was given */
    private $given = [];
    /** @var array<int, array> id => record inserted through the write buffer: its key is not known yet */
    private $pending = [];
    /** @var int the next id of a record */
    private $nextId = 1;
    /** @var array<string, true> fields with a field index */
    private $indexed = [];
    /** @var bool the spatial index of loc exists */
    private $spatial = false;
    /** @var bool the rule "id is unique" is set */
    private $unique = false;
    /** @var array|null [directory, model, indexed, spatial, unique] of the backup taken last */
    private $backup = null;
    /** @var string[] backup directories to remove */
    private $directories = [];
    /** @var array<string, int> kind of step => how often it ran */
    private $ran = [];
    /** @var resource|null the other process */
    private $cold = null;
    /** @var resource[] its stdin and stdout */
    private $pipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutCacheCheck('runs the check itself and asserts after every step that it found nothing');
    }

    protected function tearDown(): void
    {
        $this->stopColdProcess();
        CacheCoherence::disable();
        CacheCoherence::take();
        CacheCoherence::counts();
        foreach ($this->directories as $directory) {
            if (is_dir($directory)) {
                $this->removeDirectoryTree($directory);
            }
        }
        $this->directories = [];
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // The other process: answers queries with nothing held (a new instance and empty caches for each request)
    // ------------------------------------------------------------------

    private function startColdProcess(array $config): void
    {
        $this->stopColdProcess();
        $script = $this->childScript('
            while (($line = fgets(STDIN)) !== false) {
                \noneDB::clearStaticCache();
                $db = ' . $this->childDb($config) . ';
                $answers = [];
                foreach (json_decode($line, true) as [$method, $arguments]) {
                    $answers[] = $db->$method(...$arguments);
                }
                $db = null;
                echo json_encode($answers), "\n";
                flush();
            }
        ');
        $this->cold = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::NULL_DEVICE, 'w']], $this->pipes);
        $this->assertIsResource($this->cold);
        stream_set_timeout($this->pipes[1], 30);
    }

    private function stopColdProcess(): void
    {
        if ($this->cold !== null) {
            fclose($this->pipes[0]);
            fclose($this->pipes[1]);
            proc_close($this->cold);
            $this->cold = null;
        }
    }

    /** @param array $queries [[method, arguments], ...] */
    private function coldAnswers(array $queries): array
    {
        fwrite($this->pipes[0], json_encode($queries) . "\n");
        fflush($this->pipes[0]);
        $line = fgets($this->pipes[1]);
        $this->assertIsString($line, 'the other process answers');
        return json_decode($line, true);
    }

    /**
     * A write of several records or steps, by this process or (one time in three) by the process that holds
     * nothing: the first operations of a process on an index take other paths than the later ones (the filters of a
     * global index before its exact map, a shard's index made inside the write), and a web request is always there
     */
    private function write(\noneDB $db, string $method, array $arguments, string &$what): array
    {
        if (mt_rand(0, 2) === 0) {
            $what .= ' (by a process that holds nothing)';
            return $this->coldAnswers([[$method, $arguments]])[0];
        }
        return $db->$method(...$arguments);
    }

    // ------------------------------------------------------------------
    // The model
    // ------------------------------------------------------------------

    /** The keys of the records of $model that hold every plain value of $filter ('key': the key itself) */
    private static function matching(array $model, array $filter): array
    {
        $keys = [];
        ksort($model);
        foreach ($model as $key => $record) {
            foreach ($filter as $field => $value) {
                if ($field === 'key' ? $key !== $value : (!array_key_exists($field, $record) || $record[$field] !== $value)) {
                    continue 2;
                }
            }
            $keys[] = $key;
        }
        return $keys;
    }

    /** The records of the given keys as find() returns them: in key order, the key last */
    private function rows(array $keys): array
    {
        sort($keys);
        return array_map(function ($key) {
            return $this->model[$key] + ['key' => $key];
        }, $keys);
    }

    private function randomRecord(): array
    {
        $record = ['id' => $this->nextId++, 'v' => chr(97 + mt_rand(0, 7)), 'g' => mt_rand(0, 3), 'n' => mt_rand(0, 9), 's' => 'text',
            'loc' => ['type' => 'Point', 'coordinates' => [20 + mt_rand(0, 9), 30 + mt_rand(0, 9)]]];
        if (mt_rand(0, 5) === 0) {
            $record['p'] = str_repeat(chr(97 + mt_rand(0, 3)), mt_rand(260, 400)); // a line longer than the 256 bytes a checksum covers
        }
        return $record;
    }

    /** A key of $model whose record has the field (null: none has) */
    private static function randomKeyWith(array $model, ?string $field = null): ?int
    {
        $keys = [];
        foreach ($model as $key => $record) {
            if ($field === null || array_key_exists($field, $record)) {
                $keys[] = $key;
            }
        }
        return $keys === [] ? null : $keys[mt_rand(0, count($keys) - 1)];
    }

    /**
     * A step of a bulkWrite, chosen from the records $model holds, and applied to it: only so that later steps of
     * the same write pick records that are still there (the write's own inserts have no key yet; settle() applies
     * the steps for real once the keys are known)
     */
    private function randomStep(array &$model): array
    {
        $kind = mt_rand(0, 5);
        $key = self::randomKeyWith($model, 'v');
        if ($kind <= 1 || $key === null) {
            $records = [];
            for ($i = mt_rand(1, 3); $i > 0; $i--) {
                $records[] = $this->randomRecord();
            }
            return ['insert', $records];
        }
        // By an indexed field one time in three: the lookup goes through the indexes (and builds one that is lost)
        $filter = ['key' => $key];
        if (mt_rand(0, 2) === 0) {
            $field = mt_rand(0, 1) ? 'v' : 'g';
            $filter = [$field => $model[$key][$field]];
        }
        if ($kind <= 3) {
            $set = mt_rand(0, 1) ? ['v' => chr(97 + mt_rand(0, 7))] : ['g' => mt_rand(0, 3), 'n' => mt_rand(0, 9)];
            foreach (self::matching($model, $filter) as $k) {
                $model[$k] = array_merge($model[$k], $set);
            }
            return ['update', $filter, ['set' => $set]];
        }
        foreach (self::matching($model, $filter) as $k) {
            unset($model[$k]);
        }
        return ['delete', $filter];
    }

    /**
     * The model after a committed bulkWrite: its steps applied in order (each sees the ones before it), the inserted
     * records under the keys the engine gave them; each step's count is compared on the way
     */
    private function settle(array $ops, array $result, string $what): void
    {
        foreach ($ops as $i => $op) {
            if ($op[0] === 'insert') {
                $this->assertSame(count($op[1]), $result['results'][$i]['n'], "$what: step $i");
                $this->keep($op[1], $result['results'][$i]['keys'], "$what: step $i");
                continue;
            }
            $keys = self::matching($this->model, $op[1]);
            $this->assertSame(['n' => count($keys)], $result['results'][$i], "$what: step $i");
            foreach ($keys as $key) {
                if ($op[0] === 'delete') {
                    unset($this->model[$key]);
                } else {
                    $this->model[$key] = array_merge($this->model[$key], $op[2]['set']);
                }
            }
        }
    }

    /** Records an insert was given keys for */
    private function keep(array $records, array $keys, string $what): void
    {
        $this->assertCount(count($records), $keys, $what);
        foreach (array_values($keys) as $i => $key) {
            $this->assertIsInt($key, $what);
            $this->assertArrayNotHasKey($key, $this->given, "$what: key $key was given before");
            $this->given[$key] = true;
            $this->model[$key] = $records[$i];
        }
    }

    // ------------------------------------------------------------------
    // The run
    // ------------------------------------------------------------------

    private function fuzz(array $config, int $seed, int $steps): void
    {
        mt_srand($seed);
        $this->cleanTestDirectory();
        \noneDB::clearStaticCache();
        \noneDB::enableStaticCache();
        $this->model = $this->given = $this->pending = $this->indexed = [];
        $this->nextId = 1;
        $this->spatial = $this->unique = false;
        $this->backup = null;
        $converted = !empty($config['shardingEnabled']);
        $this->ran = [];
        CacheCoherence::take();
        CacheCoherence::enable();
        $this->startColdProcess($config);
        $db = $this->db($config);
        $instances = [$db];

        for ($step = 0; $step < $steps; $step++) {
            $kind = mt_rand(0, 29);
            $db = $instances[mt_rand(0, count($instances) - 1)];
            $what = "seed $seed step $step";
            if ($kind <= 5 || ($kind === 24 && !$this->unique)) {
                $records = [];
                for ($i = mt_rand(1, 4); $i > 0; $i--) {
                    $records[] = $this->randomRecord();
                }
                $what .= ' insert ' . count($records);
                $result = $this->write($db, 'insert', ['t', $records], $what);
                $this->assertSame(count($records), $result['n'] ?? null, $what . ' ' . json_encode($result));
                if (isset($result['keys'])) {
                    $this->keep($records, $result['keys'], $what);
                } else {
                    // Through the write buffer: the keys are given at the flush (the reads below)
                    $this->assertTrue(!empty($config['bufferEnabled']) && !$this->unique, $what . ' ' . json_encode($result));
                    foreach ($records as $record) {
                        $this->pending[$record['id']] = $record;
                    }
                }
            } elseif ($kind <= 11) {
                // A bulkWrite of a few steps; two in five end with a step that is refused: everything is undone
                $model = $this->model;
                $ops = [];
                for ($i = mt_rand(1, 4); $i > 0; $i--) {
                    $ops[] = $this->randomStep($model);
                }
                $refusal = null;
                $target = self::randomKeyWith($model, 's');
                if (mt_rand(0, 4) <= 1 && $target !== null) {
                    if ($this->unique && mt_rand(0, 1)) {
                        // An id the database holds, after the other steps: refused by the rule, through its index
                        $ops[] = ['insert', ['id' => $model[$target]['id'], 'v' => 'z', 'g' => 9, 'n' => 0, 's' => 'text']];
                        $refusal = 'unique';
                    } else {
                        // Found through an index when there is one; then 's', a text, can't be counted up
                        $ops[] = ['update', mt_rand(0, 1) ? ['v' => $model[$target]['v']] : ['key' => $target], ['inc' => ['s' => 1]]];
                        $refusal = 'is not a number';
                    }
                }
                $what .= ' bulkWrite ' . json_encode(array_map(function ($op) {
                    return [$op[0], $op[0] === 'insert' ? (isset($op[1][0]) ? count($op[1]) : 'one') : $op[1]];
                }, $ops)) . ($refusal !== null ? " (refused: $refusal)" : '');
                $result = $this->write($db, 'bulkWrite', ['t', $ops], $what);
                if ($refusal !== null) {
                    $this->assertSame(count($ops) - 1, $result['op'] ?? null, $what . ' ' . json_encode($result));
                    $this->assertSame([], $result['results'], $what);
                    $this->assertStringContainsString($refusal, $result['error'], $what);
                } else {
                    $this->assertArrayNotHasKey('error', $result, $what . ' ' . json_encode($result));
                    $this->settle($ops, $result, $what);
                }
            } elseif ($kind === 12) {
                $key = self::randomKeyWith($this->model);
                if ($key !== null) {
                    $what .= " delete key $key";
                    $this->assertSame(['n' => 1], $db->delete('t', ['key' => $key]), $what);
                    unset($this->model[$key]);
                }
            } elseif ($kind === 13) {
                $filter = ['g' => mt_rand(0, 3)];
                $by = mt_rand(1, 5);
                $keys = self::matching($this->model, $filter);
                $what .= ' increment n of ' . json_encode($filter) . " by $by";
                $this->assertSame(['n' => count($keys)], $db->increment('t', $filter, 'n', $by), $what);
                foreach ($keys as $key) {
                    $this->model[$key]['n'] += $by;
                }
            } elseif ($kind === 14) {
                // An upsert by id: of a record that is there (changed), or of an id nobody has (inserted)
                $key = mt_rand(0, 1) ? self::randomKeyWith($this->model) : null;
                $id = $key === null ? $this->nextId++ : $this->model[$key]['id'];
                $n = mt_rand(0, 9);
                $result = $db->update('t', [['id' => $id], ['set' => ['n' => $n]]], ['upsert' => true]);
                $what .= " upsert id $id" . ($key === null ? ' (new)' : " (key $key)") . ' ' . json_encode($result);
                if ($key === null) {
                    $this->assertSame(['n', 'upserted'], array_keys($result), $what);
                    $this->assertSame(0, $result['n'], $what);
                    $this->keep([['id' => $id, 'n' => $n]], [$result['upserted']], $what);
                } else {
                    $this->assertSame(['n' => 1], $result, $what);
                    $this->model[$key]['n'] = $n;
                }
            } elseif ($kind <= 16) {
                // A derived file is lost; half of the time the process forgets what it holds, too
                $gen = $this->given === [] ? null : $this->dbPath('t', 'gen');
                $files = $gen === null ? [] : array_merge(glob($gen . 'segments/*.kix') ?: [], glob($gen . 'indexes/*') ?: [], glob($gen . 'spatial/*') ?: []);
                $files = array_values(array_filter($files, function ($file) {
                    return preg_match('/\.(kix|fx|gfx|rx|grx)$/', $file) === 1;
                }));
                if ($files !== []) {
                    $file = $files[mt_rand(0, count($files) - 1)];
                    unlink($file);
                    $what .= ' lost ' . basename($file);
                    if (mt_rand(0, 1)) {
                        \noneDB::clearStaticCache();
                        $instances = [$this->db($config)];
                        $what .= ' (and what the process held)';
                    }
                }
            } elseif ($kind === 17) {
                \noneDB::clearStaticCache();
                \noneDB::enableStaticCache();
                $instances = [$this->db($config)];
                $what .= ' the process starts again';
            } elseif ($kind === 18) {
                // A second instance with caches of its own: each sees the other's writes as another process's
                \noneDB::disableStaticCache();
                $instances = [$this->db($config), $this->db($config)];
                \noneDB::enableStaticCache();
                $what .= ' two instances with their own caches';
            } elseif ($kind === 19) {
                if ($this->given !== []) {
                    $what .= ' compact';
                    $this->assertTrue($db->compact('t')['success'], $what);
                }
            } elseif ($kind <= 21) {
                $field = ['v', 'g', 'n'][mt_rand(0, 2)];
                if (isset($this->indexed[$field])) {
                    $what .= " dropFieldIndex $field";
                    $this->assertTrue($db->dropFieldIndex('t', $field)['success'], $what);
                    unset($this->indexed[$field]);
                } elseif ($this->given !== []) {
                    $what .= " createFieldIndex $field";
                    $this->assertTrue($db->createFieldIndex('t', $field)['success'], $what);
                    $this->indexed[$field] = true;
                }
            } elseif ($kind === 22) {
                if ($this->spatial) {
                    $what .= ' dropSpatialIndex';
                    $this->assertTrue($db->dropSpatialIndex('t', 'loc')['success'], $what);
                    $this->spatial = false;
                } elseif ($this->given !== []) {
                    $what .= ' createSpatialIndex';
                    $this->assertTrue($db->createSpatialIndex('t', 'loc')['success'], $what);
                    $this->spatial = true;
                }
            } elseif ($kind === 23) {
                if ($this->given !== []) {
                    $what .= $this->unique ? ' no rules' : ' rule: id is unique';
                    $this->assertSame(['ok' => true], $db->setRules('t', $this->unique ? [] : ['unique' => ['id']]), $what);
                    $this->unique = !$this->unique;
                }
            } elseif ($kind === 24) {
                // (with the rule) an id the database holds: refused, nothing is written
                $key = self::randomKeyWith($this->model);
                if ($key !== null) {
                    $result = $db->insert('t', [$this->randomRecord(), ['id' => $this->model[$key]['id'], 'v' => 'z', 'g' => 9, 'n' => 0, 's' => 'text']]);
                    $what .= ' insert of an id that is there ' . json_encode($result);
                    $this->assertSame(0, $result['n'] ?? null, $what);
                    $this->assertStringContainsString('unique', $result['error'] ?? '', $what);
                }
            } elseif ($kind === 25) {
                if ($this->backup === null && $this->given !== []) {
                    $directory = sys_get_temp_dir() . '/nonedb_fuzz_backup_' . bin2hex(random_bytes(6));
                    $this->directories[] = $directory;
                    $result = $db->backup('t', $directory);
                    $what .= ' backup ' . json_encode(array_diff_key($result, ['dir' => 1, 'databaseId' => 1]));
                    $this->assertSame(count($this->model), $result['records'], $what);
                    $this->assertSame(0, $result['bufferedRecords'], $what);
                    $this->backup = [$directory, $this->model, $this->indexed, $this->spatial, $this->unique];
                } elseif ($this->backup !== null) {
                    [$directory, $model, $indexed, $spatial, $unique] = $this->backup;
                    $result = $db->restore($directory, 't');
                    $what .= ' restore ' . json_encode($result);
                    $this->assertSame([count($model), 'present'], [$result['records'], $result['target']], $what);
                    [$this->model, $this->indexed, $this->spatial, $this->unique] = [$model, $indexed, $spatial, $unique];
                    $this->removeDirectoryTree($directory);
                    $this->backup = null;
                }
            } elseif ($kind === 26) {
                if (!$converted && $this->given !== []) {
                    $what .= ' convertToSharded';
                    $this->assertSame(['success' => true, 'status' => 'converted'], $db->convertToSharded('t'), $what);
                    $converted = true;
                }
            } else {
                $what .= ' reads only';
            }

            $did = preg_replace('/( of | key | id |[0-9\[{(]).*$/', '', substr($what, strlen("seed $seed step $step ")));
            $this->ran[$did === '' ? 'nothing to do' : $did] = ($this->ran[$did === '' ? 'nothing to do' : $did] ?? 0) + 1;
            // Records that went through the write buffer get their keys at the flush: the first read does it
            if ($this->pending !== []) {
                foreach ($db->find('t', 0) as $row) {
                    if (isset($row['id'], $this->pending[$row['id']])) {
                        $this->keep([$this->pending[$row['id']]], [$row['key']], "$what: the buffered record of id {$row['id']}");
                        unset($this->pending[$row['id']]);
                    }
                }
                $this->assertSame([], array_keys($this->pending), "$what: every buffered record is there after the flush");
            }

            // This process (any of its instances), the process that holds nothing, and the check
            $all = array_keys($this->model);
            $queries = [['find', ['t', 0]], ['count', ['t', 0]]];
            $answers = [$this->rows($all), count($all)];
            for ($i = 0; $i < 3; $i++) {
                $filter = mt_rand(0, 1) ? ['v' => chr(97 + mt_rand(0, 7))] : ['g' => mt_rand(0, 3)];
                if (mt_rand(0, 3) === 0 && ($key = self::randomKeyWith($this->model)) !== null) {
                    $filter = mt_rand(0, 1) ? ['key' => $key] : ['id' => $this->model[$key]['id']];
                }
                $queries[] = ['find', ['t', $filter]];
                $answers[] = $this->rows(self::matching($this->model, $filter));
            }
            // Two values of one field in one call: several lookups in one lock session (what the first of them makes
            // or finds out, the second one meets)
            $field = mt_rand(0, 1) ? 'v' : 'g';
            $either = $field === 'v' ? [chr(97 + mt_rand(0, 7)), chr(97 + mt_rand(0, 7))] : [mt_rand(0, 3), mt_rand(0, 3)];
            $queries[] = ['find', ['t', ['$or' => [[$field => $either[0]], [$field => $either[1]]]]]];
            $answers[] = $this->rows(array_values(array_filter($all, function ($key) use ($field, $either) {
                return array_key_exists($field, $this->model[$key]) && in_array($this->model[$key][$field], $either, true);
            })));
            $filter = ['g' => mt_rand(0, 3)];
            $keys = self::matching($this->model, $filter);
            $queries[] = ['count', ['t', $filter]];
            $answers[] = count($keys);
            $queries[] = ['sum', ['t', 'n', $filter]];
            $answers[] = array_sum(array_map(function ($key) {
                return $this->model[$key]['n'];
            }, $keys));
            $queries[] = ['exists', ['t', $filter]];
            $answers[] = $keys !== [];
            $from = mt_rand(0, 9);
            $to = $from + mt_rand(0, 6);
            $queries[] = ['between', ['t', 'n', $from, $to]];
            $answers[] = $this->rows(array_values(array_filter($all, function ($key) use ($from, $to) {
                return $this->model[$key]['n'] >= $from && $this->model[$key]['n'] <= $to;
            })));
            $queries[] = ['find', ['t', ['n' => ['$gt' => $to]]]];
            $answers[] = $this->rows(array_values(array_filter($all, function ($key) use ($to) {
                return $this->model[$key]['n'] > $to;
            })));
            $distinct = [];
            foreach ($this->rows($all) as $row) {
                if (isset($row['v']) && !in_array($row['v'], $distinct, true)) {
                    $distinct[] = $row['v'];
                }
            }
            $queries[] = ['distinct', ['t', 'v']];
            $answers[] = $distinct;
            $sorted = []; // answers whose order the documents don't give: compared by key
            if ($this->spatial) {
                // A box whose sides lie between the grid lines the points are on
                $west = 19.5 + mt_rand(0, 8);
                $south = 29.5 + mt_rand(0, 8);
                $east = $west + mt_rand(1, 5);
                $north = $south + mt_rand(1, 5);
                $sorted[count($queries)] = true;
                $queries[] = ['withinBBox', ['t', 'loc', $west, $south, $east, $north]];
                $answers[] = $this->rows(array_values(array_filter($all, function ($key) use ($west, $south, $east, $north) {
                    $at = $this->model[$key]['loc']['coordinates'] ?? null;
                    return $at !== null && $at[0] > $west && $at[0] < $east && $at[1] > $south && $at[1] < $north;
                })));
            }
            $byKey = function (array $answer) {
                usort($answer, function ($a, $b) {
                    return $a['key'] <=> $b['key'];
                });
                return $answer;
            };
            // The process that holds nothing is, every other time, the first to read what the step left: the files a
            // reader makes or completes (an index of a new shard, a global index) are then its work
            $coldFirst = mt_rand(0, 1) === 1;
            for ($turn = 0; $turn < 2; $turn++) {
                if (($turn === 0) === $coldFirst) {
                    $cold = $this->coldAnswers($queries);
                    foreach ($queries as $i => [$method, $arguments]) {
                        $this->assertSame($answers[$i], isset($sorted[$i]) ? $byKey($cold[$i]) : $cold[$i], "$what: a process that holds nothing, $method " . json_encode($arguments));
                    }
                    continue;
                }
                foreach ($instances as $n => $instance) {
                    foreach ($queries as $i => [$method, $arguments]) {
                        $answer = $instance->$method(...$arguments);
                        $this->assertSame($answers[$i], isset($sorted[$i]) ? $byKey($answer) : $answer, "$what: instance $n, $method " . json_encode($arguments));
                    }
                }
            }
            $this->assertSame([], CacheCoherence::take(), $what);
        }
        [$checked] = CacheCoherence::counts();
        $this->assertGreaterThan($steps, $checked, 'the check ran in the sessions of the run');
        if (is_string(getenv('NONEDB_FUZZ_STATS')) && getenv('NONEDB_FUZZ_STATS') !== '') {
            ksort($this->ran);
            file_put_contents(getenv('NONEDB_FUZZ_STATS'), json_encode(['seed' => $seed, 'config' => $config, 'steps' => $steps, 'checked' => $checked,
                'records' => count($this->model), 'keys' => count($this->given), 'ran' => $this->ran]) . "\n", FILE_APPEND);
        }
        $this->stopColdProcess();
    }

    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single, until it is switched to shards' => [['shardingEnabled' => false, 'shardSize' => 4]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 4]],
            'sharded, every cache entry evicted when unused' => [['shardingEnabled' => true, 'shardSize' => 3, 'cacheMemoryLimit' => 1]],
            'sharded, with the write buffer' => [['shardingEnabled' => true, 'shardSize' => 5, 'bufferEnabled' => true]],
        ];
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function everyAnswerAndEveryCacheFollowsTheData(array $config): void
    {
        $seeds = [7101];
        $extra = getenv('NONEDB_FUZZ_SEEDS');
        if (is_string($extra) && trim($extra) !== '') {
            $seeds = array_map('intval', array_filter(array_map('trim', explode(',', $extra)), 'strlen'));
        }
        $steps = (int)(getenv('NONEDB_FUZZ_STEPS') ?: 80);
        foreach ($seeds as $seed) {
            $this->fuzz($config, $seed, $steps);
        }
    }
}
