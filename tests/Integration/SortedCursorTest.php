<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * cursor() with sort() (docs/QUERY.md "Cursors", "sort()"): the order is the sort's, fixed at the start, and the memory
 * is not every match. The keys are taken in runs of sort values; a run past its budget is sorted and written to a
 * temporary stream, and the runs are merged; the records then come a batch at a time, each checked again. The expected
 * order is a model of QUERY.md's total order, written here: missing/null < booleans < numbers < numeric strings (by
 * their number) < other strings (bytes) < arrays (by their JSON), reversed for desc, ties in key order.
 */
class SortedCursorTest extends RegressionTestCase
{
    /** Values of every kind of the order, some equal under it ("10" and 10.0 are not: other kinds) */
    private const POOL = [null, false, true, 0, -1.5, 2, 2.0, 10, '10', ' 9 ', '1e3', '-2', 'abc', 'B', '1a', 'a', '',
        [1], ['x' => 1], [], 'missing'];

    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 50]],
        ];
    }

    /** Records 0..n-1: "s" from the pool, "p" => ["q" => ...] from it in another order ("missing": no such field), "t" 0..4 */
    private static function records(int $n): array
    {
        $records = [];
        for ($i = 0; $i < $n; $i++) {
            $record = ['t' => $i % 5, 'p' => [], 'i' => $i];
            $q = self::POOL[($i * 3) % count(self::POOL)];
            if ($q !== 'missing') {
                $record['p']['q'] = $q;
            }
            $s = self::POOL[($i * 7) % count(self::POOL)];
            if ($s !== 'missing') {
                $record['s'] = $s;
            }
            $records[] = $record;
        }
        return $records;
    }

    /** [rank, value] of QUERY.md's order */
    private static function rank($v): array
    {
        if ($v === null) {
            return [0, 0];
        }
        if (is_bool($v)) {
            return [1, (int)$v];
        }
        if (is_int($v) || is_float($v)) {
            return [2, (float)$v];
        }
        if (is_string($v)) {
            return is_numeric($v) ? [3, (float)$v] : [4, $v];
        }
        return [5, json_encode($v)];
    }

    private static function compare($a, $b): int
    {
        [$ra, $va] = self::rank($a);
        [$rb, $vb] = self::rank($b);
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        return is_string($va) ? strcmp($va, $vb) <=> 0 : $va <=> $vb;
    }

    private static function value(array $record, string $field)
    {
        if ($field === 'p.q') {
            return $record['p']['q'] ?? null;
        }
        return $record[$field] ?? null;
    }

    /** The keys of the model's records that match, in the model's order, after offset and limit */
    private static function expectedKeys(array $records, ?callable $match, array $sorts, int $offset, ?int $limit): array
    {
        $keys = [];
        foreach ($records as $key => $record) {
            if ($match === null || $match($record)) {
                $keys[] = $key;
            }
        }
        usort($keys, function ($x, $y) use ($records, $sorts) {
            foreach ($sorts as [$field, $order]) {
                $c = self::compare(self::value($records[$x], $field), self::value($records[$y], $field));
                if ($c !== 0) {
                    return $order === 'desc' ? -$c : $c;
                }
            }
            return $x <=> $y;
        });
        return array_slice($keys, $offset, $limit);
    }

    /** name => [query maker, filter of the model or null, sorts, offset, limit] */
    private function queries(\noneDB $db): array
    {
        return [
            'one field' => [function () use ($db) {
                return $db->query('c')->sort('s');
            }, null, [['s', 'asc']], 0, null],
            'one field, desc' => [function () use ($db) {
                return $db->query('c')->sort('s', 'desc');
            }, null, [['s', 'desc']], 0, null],
            'two fields' => [function () use ($db) {
                return $db->query('c')->sort('t')->sort('s', 'desc');
            }, null, [['t', 'asc'], ['s', 'desc']], 0, null],
            'a path' => [function () use ($db) {
                return $db->query('c')->sort('p.q', 'desc')->sort('t');
            }, null, [['p.q', 'desc'], ['t', 'asc']], 0, null],
            'filtered, an offset' => [function () use ($db) {
                return $db->query('c')->where(['t' => ['$ne' => 2]])->sort('s')->offset(7);
            }, function (array $r) {
                return $r['t'] !== 2;
            }, [['s', 'asc']], 7, null],
            'a limit past top-k' => [function () use ($db) {
                return $db->query('c')->sort('s', 'desc')->offset(3)->limit(1200);
            }, null, [['s', 'desc']], 3, 1200],
            'top-k' => [function () use ($db) {
                return $db->query('c')->sort('s')->offset(2)->limit(10);
            }, null, [['s', 'asc']], 2, 10],
        ];
    }

    private static function keysOf(\Generator $cursor): array
    {
        $keys = [];
        foreach ($cursor as $key => $record) {
            $keys[] = $key;
        }
        return $keys;
    }

    /** php://temp streams open in this process */
    private static function tempStreams(): int
    {
        $n = 0;
        foreach (get_resources('stream') as $stream) {
            if (strpos((string)(stream_get_meta_data($stream)['uri'] ?? ''), 'php://temp') === 0) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * @test the order of the model and of get(), in memory and through runs written to disk (runs of a few rows:
     * more of them than one merge takes, so they are merged in more than one pass)
     * @dataProvider layouts
     */
    public function aSortedCursorGivesTheOrderOfTheSort(array $config): void
    {
        $records = self::records(700);
        $db = $this->db($config);
        $this->assertSame(700, $db->insert('c', $records)['n']);
        foreach ([null, 600] as $runBytes) {
            Testing::set('sortRunBytes', $runBytes);
            foreach ($this->queries($db) as $label => [$query, $match, $sorts, $offset, $limit]) {
                $at = "$label, " . ($runBytes === null ? 'in memory' : "runs of $runBytes bytes");
                $expected = self::expectedKeys($records, $match, $sorts, $offset, $limit);
                $this->assertSame($expected, array_column($query()->get(), 'key'), "$at: get()");
                foreach ([1, 7, 1000] as $batch) {
                    $runs = Testing::get('indexStats')['sortRuns'];
                    $this->assertSame($expected, self::keysOf($query()->cursor($batch)), "$at, batch $batch");
                    $written = Testing::get('indexStats')['sortRuns'] - $runs;
                    if ($runBytes === null || $label === 'top-k') {
                        $this->assertSame(0, $written, "$at, batch $batch: no run written");
                    } else {
                        $this->assertGreaterThan(64, $written, "$at, batch $batch: runs written, merged in passes");
                    }
                }
                $records2 = [];
                foreach ($query()->cursor(5) as $key => $record) {
                    $records2[$key] = $record;
                }
                $this->assertSame(array_map(function ($key) use ($records) {
                    return $records[$key] + ['key' => $key];
                }, $expected), array_values($records2), "$at: the records");
            }
        }
        $this->assertSame(0, self::tempStreams(), 'every run is closed');
    }

    /**
     * @test the records come a batch at a time after the order was taken, each checked again: one that no longer
     * matches is left out, one changed is given as it is then (also when the order came from runs on disk)
     * @dataProvider layouts
     */
    public function aRecordChangedWhileTheCursorRunsIsCheckedAgain(array $config): void
    {
        $db = $this->db($config);
        $db->insert('c', self::records(300));
        Testing::set('sortRunBytes', 600);
        $expected = self::expectedKeys(self::records(300), function (array $r) {
            return $r['t'] !== 4;
        }, [['s', 'desc']], 0, null);
        $seen = [];
        $first = true;
        foreach ($db->query('c')->where(['t' => ['$ne' => 4]])->sort('s', 'desc')->cursor(10) as $key => $record) {
            if ($first) {
                $first = false;
                // the last two of the order: one stops matching, one changes
                $this->assertSame(['n' => 1], $db->update('c', [['key' => $expected[count($expected) - 1]], ['set' => ['t' => 4]]]));
                $this->assertSame(['n' => 1], $db->update('c', [['key' => $expected[count($expected) - 2]], ['set' => ['changed' => true]]]));
            }
            $seen[$key] = $record;
        }
        $this->assertSame(array_slice($expected, 0, -1), array_keys($seen));
        $this->assertTrue($seen[$expected[count($expected) - 2]]['changed']);
    }

    /**
     * @test a cursor left before its end closes its runs, so does one that throws in the caller
     * @dataProvider layouts
     */
    public function anAbandonedSortedCursorClosesItsRuns(array $config): void
    {
        $db = $this->db($config);
        $db->insert('c', self::records(300));
        Testing::set('sortRunBytes', 600);
        $cursor = $db->query('c')->sort('s')->cursor(10);
        foreach ($cursor as $key => $record) {
            break;
        }
        $this->assertGreaterThan(0, self::tempStreams(), 'the merge holds its runs while the cursor lives');
        unset($cursor);
        gc_collect_cycles();
        $this->assertSame(0, self::tempStreams(), 'left: closed');
        try {
            foreach ($db->query('c')->sort('s')->cursor(10) as $key => $record) {
                throw new \RuntimeException('the caller fails');
            }
        } catch (\RuntimeException $e) {
            $this->assertSame('the caller fails', $e->getMessage());
        }
        gc_collect_cycles();
        $this->assertSame(0, self::tempStreams(), 'thrown: closed');
    }

    /**
     * @test a sort of every record through a cursor in a process whose memory_limit can't hold the records (150 000 of
     * about 300 bytes each, at 64M): the order is complete and right, each record once, and the process stays under
     * 48 MiB (the library, an 8 MiB cache, the 8 MiB budget of a run, one batch)
     */
    public function aSortedCursorOverMoreRecordsThanTheProcessCanHold(): void
    {
        $config = ['shardSize' => 10000, 'cacheMemoryLimit' => 8 * 1048576];
        $this->assertSame('150000', $this->runChild('$db = ' . $this->childDb($config) . ';
            for ($b = 0; $b < 15; $b++) {
                $rows = [];
                for ($i = $b * 10000; $i < ($b + 1) * 10000; $i++) {
                    $rows[] = ["score" => ($i * 7919) % 1000, "payload" => str_repeat("p", 250)];
                }
                $db->insert("m", $rows);
            }
            echo $db->count("m");', [], ['-d', 'memory_limit=256M']));
        $out = $this->runChild('$db = ' . $this->childDb($config) . ';
            $n = 0; $previous = null; $bad = 0;
            foreach ($db->query("m")->sort("score", "desc")->cursor(1000) as $key => $record) {
                if ($previous !== null && ($record["score"] > $previous[0] || ($record["score"] === $previous[0] && $key < $previous[1]))) {
                    $bad++;
                }
                $previous = [$record["score"], $key];
                $n++;
            }
            echo json_encode([$n, $bad, memory_get_peak_usage() < 48 * 1048576]);', [], ['-d', 'memory_limit=64M']);
        $this->assertSame('[150000,0,true]', $out);
    }

    /**
     * @test the budget of a run (docs/QUERY.md "Cursors"): an eighth of what memory_limit leaves the process, at least
     * 8 MiB, at most 256 MiB; 256 MiB without a memory_limit
     */
    public function theBudgetOfARunIsAnEighthOfWhatMemoryLimitLeaves(): void
    {
        $min = 8 * 1048576;
        $max = 256 * 1048576;
        foreach (['-1' => null, '64M' => 64 * 1048576, '1G' => 1073741824, '4G' => 4 * 1073741824] as $limit => $bytes) {
            $out = json_decode($this->runChild('$used = memory_get_usage(); echo json_encode([\\noneDB\\Tests\\Support\\Testing::callStatic("SortRuns::budget"), $used]);', [], ['-d', "memory_limit=$limit"]), true);
            $this->assertIsArray($out, "memory_limit $limit");
            [$budget, $used] = $out;
            if ($bytes === null) {
                $this->assertSame($max, $budget, 'no memory_limit');
                continue;
            }
            $expected = min($max, max($min, intdiv($bytes - $used, 8)));
            $this->assertEqualsWithDelta($expected, $budget, 8192, "memory_limit $limit");
        }
    }

    /**
     * @test a run that can't be written (a full disk): the cursor fails with the reason, before it gives a record,
     * and leaves no temporary stream open; the database is as it was
     */
    public function aRunThatCannotBeWrittenFailsTheCursor(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('c', self::records(300));
        Testing::set('sortRunBytes', 600);
        Testing::set('writeFn', function ($fp, $bytes, $path) {
            return $path === 'php://temp' ? false : fwrite($fp, $bytes);
        });
        $given = 0;
        try {
            foreach ($db->query('c')->sort('s')->cursor(10) as $record) {
                $given++;
            }
            $this->fail('the cursor ran');
        } catch (\RuntimeException $e) {
            $this->assertSame('noneDB: cannot write a temporary file for a sort (is the disk full?)', $e->getMessage());
        }
        $this->assertSame(0, $given);
        gc_collect_cycles();
        $this->assertSame(0, self::tempStreams());
        Testing::set('writeFn', null);
        $this->assertSame(300, $db->count('c'));
        $this->assertTrue($db->checkIntegrity('c')['ok']);
    }

    /** @test a run read back short or damaged is an error, never a shorter order; its end is its end */
    public function aRunThatCannotBeReadBackIsAnError(): void
    {
        $stream = function (string $bytes) {
            $fp = fopen('php://memory', 'w+b');
            fwrite($fp, $bytes);
            rewind($fp);
            return $fp;
        };
        $row = serialize([2, 7, 0, 3]);
        $this->assertSame([2, 7, 0, 3], Testing::callStatic('SortRuns::readRow', $stream(pack('N', strlen($row)) . $row)));
        $this->assertNull(Testing::callStatic('SortRuns::readRow', $stream('')), 'the end of a run');
        foreach ([
            'a length cut' => "\0\0",
            'the row cut' => pack('N', strlen($row)) . substr($row, 0, 5),
            'no row' => pack('N', 3) . 'abc',
            'not a list of columns' => pack('N', strlen(serialize('x'))) . serialize('x'),
        ] as $case => $bytes) {
            error_clear_last();
            try {
                Testing::callStatic('SortRuns::readRow', $stream($bytes));
                $this->fail("$case: read");
            } catch (\RuntimeException $e) {
                $this->assertSame('noneDB: a temporary file of a sort could not be read back', $e->getMessage(), $case);
            }
            $this->assertNull(error_get_last(), "$case: no notice, no warning");
        }
    }

    /**
     * @test docs/ARCHITECTURE.md "Memory" (a sort's runs): a row counts 48 bytes, 16 per sort column, 56 more and its
     * length for a string; a run is written once its rows take the budget; more than 64 runs are merged 64 at a time
     * into one run until 64 are left. So: int sort values, a budget of 5 rows: 100 rows are 20 runs. Strings of
     * 10 bytes, a budget of 4 rows: 25 runs. One row a run, 200 rows: 200 runs, then 200 → 137 → 74 → 11 (3 more).
     */
    public function aRunIsWrittenOnceItsRowsTakeTheBudget(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $rows = [];
        for ($i = 0; $i < 200; $i++) {
            $rows[] = ['n' => (200 - $i) % 37, 'w' => sprintf('w%09d', ($i * 13) % 200)];
        }
        $db->insert('r', $rows);
        $int = 48 + 16 + 16;
        $string = 48 + 16 + 56 + 10;
        foreach ([
            'ints, 5 rows a run' => [5 * $int, 'n', 100, 20],
            'strings, 4 rows a run' => [4 * $string, 'w', 100, 25],
            'one row a run, merged in passes' => [$int, 'n', 200, 203],
        ] as $case => [$budget, $field, $limit, $runs]) {
            Testing::set('sortRunBytes', $budget);
            $before = Testing::get('indexStats')['sortRuns'];
            $keys = self::keysOf($db->query('r')->where(['key' => ['$lt' => $limit]])->sort($field)->cursor(50));
            $this->assertSame($runs, Testing::get('indexStats')['sortRuns'] - $before, "$case: runs written");
            $this->assertCount($limit, $keys, $case);
            $sorted = array_slice($rows, 0, $limit, true);
            uasort($sorted, function ($a, $b) use ($field) {
                return $a[$field] <=> $b[$field];
            });
            $this->assertSame(array_keys($sorted), $keys, "$case: the order");
        }
    }

    /** @test a limit above top-k cuts the order where it says, after its offset (also from runs) */
    public function aLimitAboveTopKCutsTheSortedCursor(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 300]);
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $rows[] = ['n' => ($i * 17) % 101];
        }
        $db->insert('l', $rows);
        $keys = array_keys($rows);
        usort($keys, function ($x, $y) use ($rows) {
            return [$rows[$y]['n'], $x] <=> [$rows[$x]['n'], $y];
        });
        $expected = array_slice($keys, 50, 1001);
        foreach ([null, 2000] as $runBytes) {
            Testing::set('sortRunBytes', $runBytes);
            $this->assertSame($expected, self::keysOf($db->query('l')->sort('n', 'desc')->offset(50)->limit(1001)->cursor(100)), 'runs of ' . ($runBytes ?? 'the budget'));
        }
    }

    /**
     * @test a sort by withDistance()'s _distance: points on the meridian 0, so their distance from (0, 0) is in the
     * order of their |latitude|; a record without a point has no _distance (missing: first in asc, last in desc)
     */
    public function aSortedCursorByDistance(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $lat = (($i * 37) % 60 - 30) / 2;
            $rows[] = $i % 9 === 0 ? ['n' => $i] : ['n' => $i, 'loc' => ['type' => 'Point', 'coordinates' => [0.0, $lat]]];
        }
        $db->insert('g', $rows);
        $rank = function (array $r) {
            return isset($r['loc']) ? [1, abs($r['loc']['coordinates'][1])] : [0, 0];
        };
        foreach (['asc', 'desc'] as $order) {
            $keys = array_keys($rows);
            usort($keys, function ($x, $y) use ($rows, $rank, $order) {
                $c = $rank($rows[$x]) <=> $rank($rows[$y]);
                return $c !== 0 ? ($order === 'desc' ? -$c : $c) : $x <=> $y;
            });
            foreach ([null, 600] as $runBytes) {
                Testing::set('sortRunBytes', $runBytes);
                $got = [];
                foreach ($db->query('g')->withDistance('loc', 0.0, 0.0)->sort('_distance', $order)->cursor(7) as $key => $record) {
                    $got[] = $key;
                    $this->assertSame(isset($rows[$key]['loc']), isset($record['_distance']), "$order: _distance of $key");
                }
                $this->assertSame($keys, $got, "$order, runs of " . ($runBytes ?? 'the budget'));
            }
        }
    }

    /**
     * @test a key list keeps its own order for the records a sort finds equal (docs/QUERY.md "get()": a key list in
     * the list's order; the sort is stable), as get() does
     */
    public function aSortedKeyListKeepsTheListsOrderForTies(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 10]);
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = ['g' => $i % 3 === 0 ? 'x' : 'y'];
        }
        $db->insert('k', $rows);
        $list = [33, 9, 1, 21, 4, 30, 2, 12];
        $expected = array_merge(array_values(array_filter($list, function ($k) {
            return $k % 3 === 0;
        })), array_values(array_filter($list, function ($k) {
            return $k % 3 !== 0;
        })));
        Testing::set('sortRunBytes', 100);
        $this->assertSame($expected, array_column($db->query('k')->where(['key' => $list])->sort('g')->get(), 'key'), 'get()');
        $this->assertSame($expected, self::keysOf($db->query('k')->where(['key' => $list])->sort('g')->cursor(3)), 'cursor()');
    }

    /**
     * @test docs/QUERY.md "Cursors": the order is taken under one shared lock. Every match is added to the order
     * inside the cursor's first session, which holds the database shared, and none after it (a writer could change
     * the files under a scan without the lock); then the lock is released and the records come in sessions of their own
     * @dataProvider layouts
     */
    public function theOrderIsTakenUnderOneSharedLock(array $config): void
    {
        $db = $this->db($config);
        $db->insert('c', self::records(300));
        foreach ([null, 600] as $runBytes) {
            Testing::set('sortRunBytes', $runBytes);
            $sessions = [];
            Testing::set('sessionHook', function ($phase, $dbname, $path) use (&$sessions) {
                $sessions[] = [$phase, Testing::get('indexStats')['sortRows'], Testing::get('lockRegistry')[$path]['mode'] ?? null];
            });
            $before = Testing::get('indexStats')['sortRows'];
            $keys = self::keysOf($db->query('c')->where(['t' => ['$ne' => 1]])->sort('s')->cursor(50));
            Testing::set('sessionHook', null);
            $at = 'runs of ' . ($runBytes ?? 'the budget');
            $this->assertCount(240, $keys, $at);
            $this->assertSame(['begin', $before, LOCK_SH], $sessions[0], "$at: the first session begins before any row");
            $this->assertSame(['end', $before + 240, LOCK_SH], $sessions[1], "$at: ... and ends with every match in the order");
            $this->assertSame($before + 240, $sessions[count($sessions) - 1][1], "$at: no row after it");
            $this->assertSame(2 + 2 * 5, count($sessions), "$at: then a session per batch of 50");
        }
    }
}
