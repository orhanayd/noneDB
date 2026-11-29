<?php

namespace noneDB\Tests\Differential;

/**
 * A database the released 4.0.0 wrote needs no migration: this engine opens it as it is, answers for it what the
 * records say, changes nothing by reading it, and what it writes into it 4.0.0 reads again (Release40TestCase: the
 * two engines and the model).
 */
class Release40CompatibilityTest extends Release40TestCase
{
    /** @var int the turns taken so far (each writes other values) */
    private $turns = 0;

    private static function record(int $i, string $tag): array
    {
        return ['email' => "$tag$i@example.com", 'n' => $i, 'group' => $i % 7, 'tags' => ['t' . ($i % 3), $tag],
            'profile' => ['city' => 'c' . ($i % 5), 'score' => $i / 4],
            'loc' => ['type' => 'Point', 'coordinates' => [28.9 + ($i % 40) / 100, 41.0 + ($i % 25) / 100]]];
    }

    /** What to ask about a database as the model holds it now */
    protected function probes(string $name): array
    {
        $records = $this->model[$name];
        $first = reset($records);
        $last = end($records);
        $middle = array_values($records)[intdiv(count($records), 2)];
        // A radius no record is close to: half way between two neighbouring distances from the centre, around 4 km
        $distances = [];
        foreach ($records as $record) {
            $distances[] = self::meters(29.103, 41.117, $record['loc']['coordinates'][0], $record['loc']['coordinates'][1]);
        }
        sort($distances);
        $radius = null;
        $gap = 0.0;
        for ($i = 1; $i < count($distances); $i++) {
            if ($distances[$i - 1] > 2500 && $distances[$i] < 6000 && $distances[$i] - $distances[$i - 1] > $gap) {
                $gap = $distances[$i] - $distances[$i - 1];
                $radius = ($distances[$i] + $distances[$i - 1]) / 2;
            }
        }
        $this->assertGreaterThan(20.0, $gap, 'the scenario has a radius no record is within 10 m of');
        return [
            'by' => [['email', $first['email']], ['email', $middle['email']], ['email', $last['email']], ['email', 'nobody@example.com'],
                ['group', 3], ['group', 5], ['n', $middle['n']], ['n', -424242]],
            // edges between the grid's lines (the records lie on hundredths of a degree)
            'box' => [[28.945, 41.045, 29.105, 41.155], [28.895, 40.995, 28.925, 41.015], [29.305, 41.255, 29.5, 41.5], [20.0, 30.0, 40.0, 50.0]],
            'near' => [[29.103, 41.117, $radius], [29.103, 41.117, 40.0], [10.0, 10.0, 5000.0]],
        ];
    }

    /**
     * @test What 4.0.0 left is read as it is (a pending write buffer of a killed process too), reading converts
     * nothing, and the two engines take turns writing: each sees what the model holds, every time
     */
    public function aDatabaseOf40IsOpenedAsItIsAndBothEnginesTakeTurns(): void
    {
        $old = self::release();
        $plain = $this->testDbDir . 'plain/';
        $buffer = $this->testDbDir . 'buffer/';
        $base = ['secretKey' => self::SECRET, 'autoCreateDB' => true, 'shardSize' => 50];
        $specs = [
            'single' => [$base + ['dbDir' => $plain, 'shardingEnabled' => false], false],
            'sharded' => [$base + ['dbDir' => $plain, 'shardingEnabled' => true], true],
            'switched' => [$base + ['dbDir' => $plain, 'shardingEnabled' => true], true],
            'buffered' => [$base + ['dbDir' => $buffer, 'shardingEnabled' => false, 'bufferEnabled' => true], false],
        ];
        $indexed = ['single' => $specs['single'], 'sharded' => $specs['sharded'], 'switched' => $specs['switched']];

        // 4.0.0 makes the databases
        $build = [];
        foreach (array_keys($specs) as $name) {
            $ops = [['insert', array_map(function ($i) {
                return self::record($i, 'a');
            }, range(0, 219))]];
            if ($name !== 'buffered') {
                array_push($ops, ['fieldIndex', 'email'], ['fieldIndex', 'group'], ['spatialIndex', 'loc']);
            }
            for ($i = 0; $i < 220; $i += 9) {
                $ops[] = ['update', ['key' => $i], ['n' => -$i - 1, 'email' => "u$i@example.com"]];
            }
            for ($i = 3; $i < 220; $i += 17) {
                $ops[] = ['delete', ['key' => $i]];
            }
            $ops[] = ['delete', ['group' => 6]];
            $ops[] = ['insert', self::record(1000, 'b')];
            if ($name === 'switched') {
                // made as one file, the highest keys of two shards deleted, then switched: 4.0.0 wrote each shard's
                // checkpoint for the whole range of the shard (docs/STORAGE_FORMAT.md §6.4 `n`, CHANGES.md)
                $ops[] = ['delete', ['key' => range(44, 49)]];
                $ops[] = ['delete', ['key' => range(190, 199)]];
                $ops[] = ['toShards'];
            }
            if ($name === 'sharded') {
                $ops[] = ['delete', ['key' => range(100, 149)]]; // a shard without a record
                $ops[] = ['compact'];
                $ops[] = ['insert', self::record(1001, 'c')];
            }
            $build[$name] = $ops;
        }
        $dbs = [];
        foreach ($specs as $name => [$config]) {
            $dbs[$name] = ['config' => ($name === 'switched' ? ['shardingEnabled' => false] : []) + $config, 'ops' => $build[$name], 'probes' => null];
        }
        $answers = [];
        foreach ($build as $name => $ops) {
            $answers[$name] = $this->apply($name, $ops);
        }
        $this->assertSame($answers, $this->engine($old, $dbs)['n'], '4.0.0 builds');
        // ... and dies with records in its write buffer
        $left = [['insert', self::record(1100, 'k')], ['insert', [self::record(1101, 'k'), self::record(1102, 'k')]]];
        $this->assertSame(['buffered' => $this->apply('buffered', $left)], $this->engine($old, ['buffered' => ['config' => $specs['buffered'][0], 'ops' => $left, 'probes' => null]], true)['n']);
        clearstatcache();
        $pending = glob($buffer . '*.ndb4/generations/*/buffer/pending.jsonl');
        $this->assertCount(1, $pending);
        $this->assertSame(3, substr_count((string)file_get_contents($pending[0]), "\n"), 'three records wait in the buffer 4.0.0 left');

        // What 4.0.0 itself does with these files when it reads them (on a copy): the files it writes again
        $before = $this->filesOf($plain);
        $copy = $this->copyOf($plain);
        $onCopy = [];
        foreach ($indexed as $name => [$config]) {
            $onCopy[$name] = ['config' => ['dbDir' => $copy] + $config, 'ops' => [], 'probes' => $this->probes($name)];
        }
        $this->engine($old, $onCopy);
        $by40 = array_keys(array_diff_assoc($this->filesOf($copy)['derived'], $before['derived']));
        $this->removeDirectoryTree($copy);

        // The current engine opens them: no step in between
        $this->assertSees(null, $specs, 'opening what 4.0.0 left');
        $after = $this->filesOf($plain);
        $this->assertSame($before['normative'], $after['normative'], 'reading changed no data file and no record of the databases');
        $rewritten = array_keys(array_diff_assoc($after['derived'], $before['derived']));
        $this->assertSame([], array_values(array_diff(array_keys($before['derived']), array_keys($after['derived']))), 'no derived file was removed');
        // A global spatial index of 4.0.0 is stamped again once its entries were checked (a header, no data is read
        // for it: STORAGE_FORMAT.md §6.5.3); every other derived file is used as 4.0.0 would use it
        $this->assertSame([], array_values(array_filter(array_diff($rewritten, $by40), function ($path) {
            return substr($path, -4) !== '.grx';
        })), 'no derived file was made again that 4.0.0 itself uses as it is');

        // They take turns
        foreach ([1, 2, 3] as $round) {
            $ops = [];
            foreach (array_keys($specs) as $name) {
                $ops[$name] = $this->turn($name, "w$round");
            }
            $this->assertSees(null, $specs, "writing, round $round", $ops);
            if ($round === 2) {
                $left = [['insert', [self::record(1200, 'x'), self::record(1201, 'x')]]];
                $this->assertSame(['buffered' => $this->apply('buffered', $left)], $this->engine(null, ['buffered' => ['config' => $specs['buffered'][0], 'ops' => $left, 'probes' => null]], true)['n']);
            }
            $this->assertSees($old, $specs, "reading what the current engine wrote, round $round");
            $ops = [];
            foreach (array_keys($specs) as $name) {
                $ops[$name] = $this->turn($name, "o$round");
            }
            $this->assertSees($old, $specs, "writing, round $round", $ops);
            $this->assertSees(null, $specs, "reading what 4.0.0 wrote, round $round");
        }
    }

    /** The operations of one turn on a database, by what the model holds */
    private function turn(string $name, string $tag): array
    {
        $this->turns++;
        $keys = array_keys($this->model[$name]);
        $base = $this->next[$name];
        $ops = [['insert', array_map(function ($i) use ($tag) {
            return self::record($i, $tag);
        }, range($base, $base + 29))], ['insert', self::record($base + 500, $tag)]];
        foreach (array_slice($keys, 7, 5) as $key) {
            $ops[] = ['update', ['key' => $key], ['n' => 100000 * $this->turns + $key, 'email' => "$tag-$key@example.com"]];
        }
        foreach (array_slice($keys, 31, 3) as $key) {
            $ops[] = ['delete', ['key' => $key]];
        }
        $ops[] = ['update', ['group' => 2], ['touched' => $tag]];
        $ops[] = ['delete', ['n' => $this->model[$name][$keys[40]]['n']]];
        if ($name === 'sharded' && $tag === 'w2') {
            $ops[] = ['compact'];
        }
        return $ops;
    }

    /**
     * @test The compaction of 4.0.0 that removes an emptied shard writes the global spatial index again under the
     * new lock epoch with the entries of the shards it has just replaced: a box of a file that is gone, vouched for
     * by the stamp. 4.0.0 then misses a record that had moved out of that box. This engine does not take such a
     * stamp's word: it finds the record, and what it leaves 4.0.0 reads right too.
     */
    public function aGlobalSpatialIndexStampedByACompactionOf40IsNotBelieved(): void
    {
        $old = self::release();
        $config = ['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true, 'shardingEnabled' => true, 'shardSize' => 50];
        // shard i: longitudes 10 i … 10 i + 4.9, latitude 1
        $records = array_map(function ($k) {
            return ['email' => "u$k", 'n' => $k, 'group' => intdiv($k, 50), 'loc' => ['type' => 'Point', 'coordinates' => [10 * intdiv($k, 50) + ($k % 50) / 10, 1]]];
        }, range(0, 199));
        $probes = ['by' => [['email', 'u7'], ['group', 1]], 'near' => [[77.0, 1.0, 5000.0]],
            'box' => [[76.5, 0.0, 77.5, 2.0], [-0.55, 0.0, 4.55, 2.0], [9.55, 0.0, 14.95, 2.0], [19.95, 0.0, 24.95, 2.0], [-1.0, -1.0, 100.0, 3.0]]];
        $build = [['insert', $records], ['spatialIndex', 'loc']];
        $this->assertSame(['ge' => $this->apply('ge', $build)], $this->engine($old, ['ge' => ['config' => $config, 'ops' => $build, 'probes' => $probes]])['n']); // the query makes every index file
        $move = [['update', ['email' => 'u7'], ['loc' => ['type' => 'Point', 'coordinates' => [77, 1]]]], // a record of shard 0 moves far away
            ['delete', ['group' => 1]], // shard 1 loses every record
            ['compact']];
        $this->assertSame(['ge' => $this->apply('ge', $move)], $this->engine($old, ['ge' => ['config' => $config, 'ops' => $move, 'probes' => null]])['n']);
        $grx = glob($this->testDbDir . '*.ndb4/generations/*/spatial/*.grx');
        $this->assertCount(1, $grx, 'the compaction of 4.0.0 left a global spatial index');
        $header = json_decode((string)strtok((string)file_get_contents($grx[0]), "\n"), true);
        $this->assertSame(['0', '2', '3'], array_map('strval', array_keys($header['sh'])));
        $this->assertSame([0, 10000000, 49000000, 10000000], $header['sh']['0']['b'], 'the box of shard 0 as it was before the record moved');

        $specs = ['ge' => [$config, true]];
        $this->assertSees(null, $specs, 'reading what the compaction of 4.0.0 left', [], $probes);
        $this->assertSees(null, $specs, 'writing into it', ['ge' => [['insert', ['email' => 'new', 'n' => 500, 'group' => 9, 'loc' => ['type' => 'Point', 'coordinates' => [77.2, 1]]]]]], $probes);
        $this->assertSees($old, $specs, 'reading it after the current engine', [], $probes);
    }
}
