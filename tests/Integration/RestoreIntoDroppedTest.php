<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * A restore into a database that was dropped brings the files of the backup back under the paths they had, with the
 * segment epochs they had (docs/STORAGE_FORMAT.md §10.3: "absent → creation with the backup's identity"). What a
 * process held of the database before the drop (key indexes, field indexes, R-trees, global indexes, parsed tails,
 * the checks of derived files) describes lines that are gone: the lines written after the restore may be as long as
 * the ones before, end in the same bytes, and say something else. Only the new lock epoch tells a process that
 * nothing it holds applies; an epoch of a segment does not (it is the backup's again).
 *
 * The scenario is made so that every stale structure would give a wrong answer: after the backup one record goes
 * far away and gets a value of its own, then the database is dropped and restored, and a record of the same key and
 * the same length goes somewhere else with another value, followed by the same records as before. Expected values
 * come from the model (the records as the test wrote them).
 */
class RestoreIntoDroppedTest extends RegressionTestCase
{
    /** @var string[] */
    private $outside = [];
    /** @var array[] [process, pipes] of the processes that stay */
    private $children = [];

    protected function tearDown(): void
    {
        foreach ($this->children as [$process, $pipes]) {
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            proc_close($process);
        }
        $this->children = [];
        foreach ($this->outside as $dir) {
            if (is_dir($dir)) {
                $this->removeDirectoryTree($dir);
            }
        }
        parent::tearDown();
    }

    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false], 0],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 50], 120],
        ];
    }

    private static function record(int $key, string $v, float $lon): array
    {
        return ['v' => $v, 'g' => 'g' . ($key % 4), 'pad' => str_repeat('p', 40), 'loc' => ['type' => 'Point', 'coordinates' => [$lon, 1.5]]];
    }

    /** What is asked: every answer as keys, ascending */
    private static function questions(): array
    {
        return [
            'old value' => ['find', ['v' => 'old-one']],
            'new value' => ['find', ['v' => 'new-one']],
            'a value both had' => ['find', ['v' => 'tail-3']],
            'group' => ['find', ['g' => 'g1']],
            'where the old record was' => ['box', [76.5, 1.0, 77.5, 2.0]],
            'where the new record is' => ['box', [87.5, 1.0, 88.5, 2.0]],
            'everything' => ['box', [-10.0, 0.0, 100.0, 3.0]],
            'near the new record' => ['near', [88.0, 1.5, 2000.0]],
            'all' => ['all', null],
        ];
    }

    /** The answers of an instance of this process */
    private function answers(\noneDB $db): array
    {
        $out = [];
        foreach (self::questions() as $name => [$kind, $arg]) {
            if ($kind === 'find') {
                $rows = $db->find('r', $arg);
            } elseif ($kind === 'box') {
                $rows = $db->withinBBox('r', 'loc', ...$arg);
            } elseif ($kind === 'near') {
                $rows = $db->withinDistance('r', 'loc', ...$arg);
            } else {
                $rows = $db->find('r', 0);
                usort($rows, function ($a, $b) {
                    return $a['key'] <=> $b['key'];
                });
                $out[$name] = $rows;
                continue;
            }
            $keys = array_column($rows, 'key');
            sort($keys);
            $out[$name] = $keys;
        }
        return $out;
    }

    /** The answers the model gives: $records by key */
    private function expected(array $records): array
    {
        ksort($records);
        $keys = function (callable $holds) use ($records): array {
            return array_keys(array_filter($records, $holds));
        };
        $out = [];
        foreach (self::questions() as $name => [$kind, $arg]) {
            if ($kind === 'find') {
                $out[$name] = $keys(function ($record) use ($arg) {
                    return array_intersect_key($record, $arg) === $arg;
                });
            } elseif ($kind === 'box') {
                $out[$name] = $keys(function ($record) use ($arg) {
                    [$lon, $lat] = $record['loc']['coordinates'];
                    return $lon >= $arg[0] && $lon <= $arg[2] && $lat >= $arg[1] && $lat <= $arg[3];
                });
            } elseif ($kind === 'near') {
                // 2 km around a point: the record at that very point and no other (the others are degrees away)
                $out[$name] = $keys(function ($record) use ($arg) {
                    return $record['loc']['coordinates'] === [$arg[0], $arg[1]];
                });
            } else {
                $out[$name] = [];
                foreach ($records as $key => $record) {
                    $out[$name][] = $record + ['key' => $key];
                }
            }
        }
        return $out;
    }

    /** A process that keeps what it has read between its answers: it answers every line it is sent */
    private function process(array $config): int
    {
        $script = $this->childScript('$db = ' . $this->childDb($config) . ';
            $questions = ' . var_export(self::questions(), true) . ';
            while (($line = fgets(STDIN)) !== false) {
                $out = [];
                foreach ($questions as $name => [$kind, $arg]) {
                    if ($kind === "find") {
                        $rows = $db->find("r", $arg);
                    } elseif ($kind === "box") {
                        $rows = $db->withinBBox("r", "loc", ...$arg);
                    } elseif ($kind === "near") {
                        $rows = $db->withinDistance("r", "loc", ...$arg);
                    } else {
                        $rows = $db->find("r", 0);
                        usort($rows, function ($a, $b) { return $a["key"] <=> $b["key"]; });
                        $out[$name] = $rows;
                        continue;
                    }
                    $keys = array_column($rows, "key");
                    sort($keys);
                    $out[$name] = $keys;
                }
                echo json_encode($out, JSON_PRESERVE_ZERO_FRACTION), "\n";
            }');
        $process = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->children[] = [$process, $pipes];
        return count($this->children) - 1;
    }

    private function ask(int $child): array
    {
        [, $pipes] = $this->children[$child];
        fwrite($pipes[0], "go\n");
        fflush($pipes[0]);
        $line = fgets($pipes[1]);
        $answers = json_decode((string)$line, true);
        $this->assertIsArray($answers, 'the other process answered: ' . $line . ($line === false ? stream_get_contents($pipes[2]) : ''));
        return $answers;
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function whatAProcessHeldOfTheDatabaseBeforeItsDropNeverAnswersForTheRestoredOne(array $config, int $before): void
    {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('needs proc_open');
        }
        $db = $this->db($config);
        // The state of the backup: $before records (whole shards in the sharded layout), then ten more
        $model = [];
        for ($key = 0; $key < $before + 10; $key++) {
            $model[$key] = self::record($key, "base-$key", 10.0 + $key % 7);
        }
        $this->assertSame(count($model), $db->insert('r', array_values($model))['n']);
        $this->assertTrue($db->createFieldIndex('r', 'v')['success']);
        $this->assertTrue($db->createFieldIndex('r', 'g')['success']);
        $this->assertTrue($db->createSpatialIndex('r', 'loc')['success']);
        $this->assertSame($this->expected($model), $this->answers($db), 'the state of the backup');
        $directory = $this->outside[] = sys_get_temp_dir() . '/nonedb_restore_dropped_' . bin2hex(random_bytes(6));
        $db->backup('r', $directory);
        // A restored database is in generation 1 (a sharded one too, which was made in generation 2): the database of
        // this test is a restored one from here on, so that its next restore brings every file back under its very path
        $this->assertTrue($db->dropDB('r')['success']);
        $this->assertSame('absent', $db->restore($directory, 'r')['target']);
        $generation = $this->dbPath('r', 'gen');
        $this->assertStringEndsWith('/generations/1/', $generation);
        $this->assertSame($this->expected($model), $this->answers($db), 'the restored state');

        // After the backup: a record far away with a value of its own, then nine that every later state has too
        $first = count($model);
        $tail = [];
        for ($i = 1; $i < 10; $i++) {
            $tail[$first + $i] = self::record($first + $i, "tail-$i", 20.0 + $i);
        }
        $old = $model + [$first => self::record($first, 'old-one', 77.0)] + $tail;
        $this->assertSame(['n' => 10, 'keys' => array_keys(array_slice($old, $first, null, true))], $db->insert('r', array_values(array_slice($old, $first, null, true))));
        // Every derived file written again, so that it covers these lines too: the checkpoints of the indexes and
        // the entries of the global indexes (they are written at thresholds otherwise, and would still be the backup's)
        $this->assertTrue($db->rebuildFieldIndex('r', 'v')['success']);
        $this->assertTrue($db->rebuildFieldIndex('r', 'g')['success']);
        $this->assertTrue($db->rebuildSpatialIndex('r', 'loc')['success']);
        $other = $this->process($config);
        $second = $this->db($config);
        $this->assertSame($this->expected($old), $this->answers($db), 'before the drop: this instance');
        $this->assertSame($this->expected($old), $this->answers($second), 'before the drop: another instance');
        $this->assertSame($this->expected($old), $this->ask($other), 'before the drop: another process');

        // Dropped and restored: the files of the backup, under the same paths, with the same segment epochs
        $this->assertTrue($db->dropDB('r')['success']);
        $restored = $db->restore($directory, 'r');
        $this->assertSame('absent', $restored['target']);
        $this->assertSame($generation, $this->dbPath('r', 'gen'), 'the same directory as before the drop');
        // The same keys again: the first record somewhere else with another value of the same length, the rest as it was
        $new = $model + [$first => self::record($first, 'new-one', 88.0)] + $tail;
        $this->assertSame(strlen(json_encode($old[$first])), strlen(json_encode($new[$first])), 'lines of the same length');
        $this->assertSame(['n' => 10, 'keys' => array_keys(array_slice($new, $first, null, true))], $db->insert('r', array_values(array_slice($new, $first, null, true))), 'the keys the backup had not given yet');

        $this->assertSame($this->expected($new), $this->answers($db), 'after the restore: the instance that restored');
        $this->assertSame($this->expected($new), $this->answers($second), 'after the restore: another instance of the process');
        $this->assertSame($this->expected($new), $this->ask($other), 'after the restore: another process, with what it had read before');
        \noneDB::clearStaticCache();
        $this->assertSame($this->expected($new), $this->answers($this->db($config)), 'after the restore: a process that holds nothing');
        $this->assertTrue($db->checkIntegrity('r')['ok']);
    }
}
