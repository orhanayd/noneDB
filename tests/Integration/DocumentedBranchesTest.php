<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Documented behaviour whose code no test had run (the coverage scan of every PHP process of the suite,
 * build/evidence/V4.1/scan/coverage.md). Each test names the sentence it comes from; expected values are worked
 * out from the records the test wrote.
 */
class DocumentedBranchesTest extends RegressionTestCase
{
    private function codeOf(callable $fn): ?int
    {
        try {
            $fn();
        } catch (\RuntimeException $e) {
            return $e->getCode();
        }
        return null;
    }

    /**
     * @test docs/SPATIAL.md "withinBBox()": "The latitudes may be given in either order; minLon > maxLon means a
     * box across the antimeridian." (Facade and builder, with and without a spatial index.)
     */
    public function aBoundingBoxTakesItsLatitudesInEitherOrder(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $points = [[28.98, 41.01], [28.99, 41.02], [29.50, 41.01], [28.98, 42.00], [28.98, 40.00], [179.5, 0.5], [-179.5, -0.5]];
        $db->insert('p', array_map(function ($p) {
            return ['loc' => ['type' => 'Point', 'coordinates' => $p]];
        }, $points));
        // The model: a point is in the box when its longitude and latitude are within the edges
        $inBox = function (float $minLon, float $south, float $maxLon, float $north) use ($points): array {
            return array_keys(array_filter($points, function ($p) use ($minLon, $south, $maxLon, $north) {
                $lon = $minLon <= $maxLon ? ($p[0] >= $minLon && $p[0] <= $maxLon) : ($p[0] >= $minLon || $p[0] <= $maxLon);
                return $lon && $p[1] >= $south && $p[1] <= $north;
            }));
        };
        foreach (['without an index', 'with a spatial index'] as $how) {
            if ($how === 'with a spatial index') {
                $this->assertTrue($db->createSpatialIndex('p', 'loc')['success']);
            }
            foreach ([[28.97, 41.00, 29.00, 41.03], [28.0, 39.5, 29.2, 41.5], [170.0, -1.0, -170.0, 1.0]] as [$minLon, $south, $maxLon, $north]) {
                $expected = $inBox($minLon, $south, $maxLon, $north);
                $this->assertNotEmpty($expected);
                $this->assertSame($expected, array_column($db->withinBBox('p', 'loc', $minLon, $south, $maxLon, $north), 'key'), "$how: south first");
                $this->assertSame($expected, array_column($db->withinBBox('p', 'loc', $minLon, $north, $maxLon, $south), 'key'), "$how: north first");
                $this->assertSame($expected, array_column($db->query('p')->withinBBox('loc', $minLon, $north, $maxLon, $south)->get(), 'key'), "$how: the builder, north first");
            }
        }
    }

    /**
     * @test docs/QUERY.md "Aggregation": "limit() and offset() apply (offset(2)->count() on 6 matches is 4), as for
     * every aggregate below". With sort() the window is a part of the sorted results (they are collected, not
     * streamed); the same for a key list and a spatial filter.
     */
    public function aggregatesSeeTheWindowOfSortedKeyedAndSpatialResults(): void
    {
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardSize' => 3]] as $layout => $config) {
            $db = $this->db($config);
            $name = 'agg' . $layout;
            // n: 4, 1, 6, 3, 5, 2, 8, 7 at keys 0..7; c alternates
            $values = [4, 1, 6, 3, 5, 2, 8, 7];
            $db->insert($name, array_map(function ($n, $i) {
                return ['n' => $n, 'c' => $i % 2 === 0 ? 'even' : 'odd', 'loc' => ['type' => 'Point', 'coordinates' => [10.0 + $i, 20.0]]];
            }, $values, array_keys($values)));
            $desc = $values;
            rsort($desc);                      // 8 7 6 5 4 3 2 1
            $top3 = array_slice($desc, 0, 3);  // 8 7 6
            $mid = array_slice($desc, 2, 3);   // 6 5 4
            $q = function () use ($db, $name) {
                return $db->query($name);
            };
            $this->assertSame(array_sum($top3), $q()->sort('n', 'desc')->limit(3)->sum('n'), "$layout: sum of the three largest");
            $this->assertSame((float)(array_sum($mid) / 3), $q()->sort('n', 'desc')->offset(2)->limit(3)->avg('n'), "$layout: avg of a window (always a float)");
            $this->assertSame(min($top3), $q()->sort('n', 'desc')->limit(3)->min('n'), $layout);
            $this->assertSame(max($mid), $q()->sort('n', 'desc')->offset(2)->limit(3)->max('n'), $layout);
            $this->assertSame(3, $q()->sort('n', 'desc')->limit(3)->count(), $layout);
            $this->assertSame([['count' => 3, 'total' => array_sum($mid), 'least' => min($mid)]], $q()->sort('n', 'desc')->offset(2)->limit(3)->aggregate(['count' => 'count', 'total' => 'sum:n', 'least' => 'min:n']), $layout);
            // The three largest are at keys 6 (8), 7 (7), 2 (6): their c values in that order
            $this->assertSame(['even', 'odd'], $q()->sort('n', 'desc')->limit(3)->distinct('c'), $layout);
            $this->assertSame($desc[2], $q()->sort('n', 'desc')->limit(3)->last()['n'], "$layout: last() of the window");
            // A key list: the records of those keys, in its order
            $this->assertSame($values[5] + $values[0], $q()->where(['key' => [5, 0]])->sum('n'), $layout);
            $this->assertSame($values[0], $q()->where(['key' => [5, 0]])->last()['n'], $layout);
            // A spatial filter: the points at longitude 12..14 are keys 2, 3, 4
            $this->assertSame($values[2] + $values[3] + $values[4], $q()->withinBBox('loc', 11.5, 19.0, 14.5, 21.0)->sum('n'), $layout);
            $this->assertSame(max($values[2], $values[3], $values[4]), $q()->withinBBox('loc', 11.5, 19.0, 14.5, 21.0)->max('n'), $layout);
        }
    }

    /**
     * @test docs/API.md "checkIntegrity()": "A damaged database and an interrupted generation switch throw
     * FORMAT_DAMAGED here too; the next read or write repairs what it can prove." The check itself changes nothing
     * (docs/STORAGE_FORMAT.md §5.2: an interrupted switch is recovered under the exclusive lock).
     */
    public function checkIntegrityReportsAnInterruptedGenerationSwitchAndRecoversNothing(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('g', [['n' => 1], ['n' => 2]]);
        $state = $this->lockState('g');
        // A switch from generation 1 to 2 that was interrupted before PUBLISH: the flag, CURRENT still names 1
        $this->writeLockState('g', $state['gen'] . ':' . $state['epoch'] . ' g=1>2');
        $db = $this->db(['shardingEnabled' => false]);
        $files = $this->dbFiles('g');
        $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($db) {
            $db->checkIntegrity('g');
        }));
        $this->assertSame($files, $this->dbFiles('g'), 'the check writes nothing');
        $this->assertSame(['g=1>2'], $this->lockState('g')['flags']);
        // The next read recovers it: CURRENT names 1, so the switch never happened
        $this->assertSame([1, 2], array_column($db->find('g', 0), 'n'));
        $this->assertSame([], $this->lockState('g')['flags']);
        $this->assertTrue($db->checkIntegrity('g')['ok']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §4.2: `record = gen ":" epoch *( " " flag )`, and "A record that does not match
     * the grammar is damaged. The next exclusive session treats it as J: full recovery of the database (§7.3) and
     * a new epoch", "starts again at 1". One space stands before each flag: a record with two (an empty token) is
     * not of the grammar, however valid the rest of it is.
     */
    public function aStateRecordWithAnEmptyTokenIsDamaged(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('lk', [['n' => 1], ['n' => 2]]);
        foreach (['5:0123abcd  b', '5:0123abcd b  j=main', '5:0123abcd  '] as $record) {
            // (the last one is a valid record once it is padded: the control)
            $valid = rtrim($record) === '5:0123abcd';
            $this->writeLockState('lk', $record);
            $db = $this->db(['shardingEnabled' => false]);
            $this->assertSame([1, 2], array_column($db->find('lk', 0), 'n'), $record);
            $state = $this->lockState('lk');
            $this->assertSame([], $state['flags'], "$record: nothing pending after the session");
            if ($valid) {
                $this->assertSame([5, '0123abcd'], [$state['gen'], $state['epoch']], 'a valid record is kept as it is by a read');
            } else {
                $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', (string)$state['epoch'], $record);
                $this->assertNotSame('0123abcd', $state['epoch'], "$record: a damaged record gets a new epoch");
                $this->assertSame(1, $state['gen'], "$record: and starts again at generation 1");
            }
        }
        $this->assertTrue($db->checkIntegrity('lk')['ok']);
    }

    /**
     * @test docs/OPERATIONS.md §1 `bufferedRecords`: "Records in the write buffer, not yet in the data files", and
     * getMetrics() writes nothing ("the buffer is not flushed"). A flush that was interrupted after its first step
     * (docs/STORAGE_FORMAT.md §5.1: the buffer renamed to flushing.{K}.jsonl) left its records in that file: they
     * are buffered records too, until the next operation that flushes puts them into the data with the keys from K.
     */
    public function theBufferedRecordsOfAnInterruptedFlushAreCounted(): void
    {
        $config = ['bufferEnabled' => true, 'shardingEnabled' => false];
        $db = $this->db($config);
        $this->assertSame(['n' => 3], $db->insert('bf', [['v' => 'a'], ['v' => 'b'], ['v' => 'c']]));
        $pending = $this->dbPath('bf', 'buffer');
        $this->assertCount(3, $this->dataLines($pending), 'the records are in the buffer');
        \noneDB::clearStaticCache();
        $this->assertTrue(rename($pending, $this->dbPath('bf', 'flushing', 0)));
        $db = $this->db($config);
        $this->assertSame(['n' => 2], $db->insert('bf', [['v' => 'd'], ['v' => 'e']]));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $files = $this->dbFiles('bf');
        $metrics = $db->getMetrics('bf')['database'];
        $this->assertSame([0, 5, true], [$metrics['records'], $metrics['bufferedRecords'], $metrics['state']['buffered']]);
        $this->assertSame($files, $this->dbFiles('bf'), 'getMetrics() writes nothing');
        // The flush gives the interrupted file's records the keys from 0, the others the next ones
        $this->assertSame([['v' => 'a', 'key' => 0], ['v' => 'b', 'key' => 1], ['v' => 'c', 'key' => 2], ['v' => 'd', 'key' => 3], ['v' => 'e', 'key' => 4]], $db->find('bf', 0));
        $metrics = $db->getMetrics('bf')['database'];
        $this->assertSame([5, 0, false], [$metrics['records'], $metrics['bufferedRecords'], $metrics['state']['buffered']]);
    }

    /**
     * @test docs/API.md "Key maintenance": the static methods return "success, error and code instead of throwing".
     * A new key that could never open a store (docs/CONFIGURATION.md: an empty one, a documented placeholder) and
     * a repair without a key are refused that way, before the store is looked at: nothing changes.
     */
    public function keyMaintenanceRefusesKeysThatCouldNotOpenAStore(): void
    {
        $this->db()->insert('km', ['n' => 1]);
        \noneDB::clearStaticCache();
        $snapshot = function (): array {
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[(string)$file] = hash_file('sha256', (string)$file);
            }
            ksort($files);
            return $files;
        };
        $before = $snapshot();
        foreach (['', '   ', 'your_key', 'CHANGE_THIS_TO_A_SECURE_RANDOM_STRING'] as $key) {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, $key);
            $this->assertSame([false, null, null], [$result['success'], $result['storeManifest'], $result['code']], var_export($key, true));
            $this->assertIsString($result['error']);
            $this->assertStringContainsString('placeholder', $result['error']);
        }
        foreach ([[], [null, 5, ['key']]] as $keys) {
            $result = \noneDB::repairStore($this->testDbDir, $keys, ['confirmManualRebuild' => true]);
            $this->assertSame([false, false, null, null], [$result['success'], $result['complete'], $result['storeManifest'], $result['code']], json_encode($keys));
            $this->assertIsString($result['error']);
        }
        $this->assertSame($before, $snapshot(), 'nothing was written');
        $this->assertSame([1], array_column($this->db()->find('km', 0), 'n'));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §6.4 "Choice of layout: dense while slots ≤ max(1024, 4 × live), otherwise
     * sparse" (sorted local key, offset and length entries, 255 per block). A process that did not write the
     * segment loads the sparse checkpoint and reads through it: every record by a whole read (which decodes the
     * body into arrays), by key, by filter, and after writes of its own.
     */
    public function aSparseCheckpointAnswersAProcessThatLoadsIt(): void
    {
        $config = ['shardingEnabled' => false, 'autoCompactThreshold' => 1000, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $model = [];
        for ($i = 0; $i < 3000; $i++) {
            $model[$i] = ['n' => $i, 'pad' => str_repeat('x', $i % 17)];
        }
        $db->insert('sp', array_values($model));
        // 300 live keys of 3000 slots, in three runs with gaps: 3000 > max(1024, 4 × 300)
        $kept = array_merge(range(100, 199), range(1500, 1599), range(2900, 2999));
        $db->query('sp')->where(['n' => ['$nin' => $kept]])->delete();
        $model = array_intersect_key($model, array_flip($kept));
        // Write sessions until the checkpoint covers the data file (it is written past a threshold, §6.4)
        $kix = $this->dbPath('sp', 'kix');
        for ($i = 0; $i < 400; $i++) {
            clearstatcache();
            if (is_file($kix) && $this->readKeyIndexFile($kix)['header']['s'] === filesize($this->dbPath('sp', 'data'))) {
                break;
            }
            $db->insert('sp', ['n' => -1]);
            $db->delete('sp', ['n' => -1]);
        }
        $file = $this->readKeyIndexFile($kix);
        $this->assertSame(['sparse', 300, 300], [$file['header']['layout'], $file['header']['live'], $file['header']['slots']], 'the checkpoint is sparse');
        $this->assertSame($kept, array_keys($file['entries']));
        $expected = function () use (&$model): array {
            $records = [];
            foreach ($model as $key => $record) {
                $records[] = $record + ['key' => $key];
            }
            return $records;
        };

        // A process that holds nothing of the database: by key first (lookups in the body), then everything
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame([$model[1550] + ['key' => 1550]], $db->find('sp', ['key' => 1550]));
        $this->assertSame([], $db->find('sp', ['key' => 1600]), 'a key between two runs');
        $this->assertSame([$model[100] + ['key' => 100], $model[2999] + ['key' => 2999]], $db->find('sp', ['key' => [100, 2999, 0, 3000]]));
        $this->assertSame($expected(), $db->find('sp', 0), 'a whole read decodes the body');
        $this->assertSame(300, $db->count('sp'));
        $this->assertSame([$model[1599] + ['key' => 1599]], $db->find('sp', ['n' => 1599]));
        // ... and another one that reads everything first, then writes
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame($expected(), $db->find('sp', 0));
        $this->assertSame(['n' => 1], $db->delete('sp', ['key' => 150]));
        unset($model[150]);
        $this->assertSame(['n' => 1], $db->update('sp', [['key' => 2950], ['set' => ['seen' => true]]]));
        $model[2950]['seen'] = true;
        $this->assertSame(['n' => 1, 'keys' => [3000 + $i]], $db->insert('sp', ['n' => 'new']), 'keys are never used again');
        $model[3000 + $i] = ['n' => 'new'];
        foreach (['the process that wrote', 'a new process'] as $who) {
            $this->assertSame($expected(), $db->find('sp', 0), $who);
            $this->assertSame([], $db->find('sp', ['key' => 150]), $who);
            \noneDB::clearStaticCache();
            $db = $this->db($config);
        }
        $this->assertTrue($db->checkIntegrity('sp')['ok']);
    }

    /**
     * @test build/evidence/V4.1/SPEC.md §9.1: "Message: unique: 'email' already holds "a@b.c" (value JSON-encoded,
     * cut to 100 bytes)". A value whose JSON is longer is cut there, and never inside a character.
     */
    public function aUniqueViolationShowsItsValueCutToAHundredBytes(): void
    {
        if (!function_exists('mb_strcut')) {
            $this->markTestSkipped('the expected text is cut with mbstring');
        }
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['ok' => true], $db->setRules('uq', ['unique' => ['u']]));
        $values = [
            'short' => 'a@b.c',
            'ninety-eight bytes with its quotes' => str_repeat('a', 96),
            'longer' => str_repeat('b', 300),
            // "é" is two bytes: the hundredth byte is the first half of one (the opening quote is byte 1)
            'cut inside a character' => str_repeat('é', 120),
            'four-byte characters' => 'x' . str_repeat("\u{1F600}", 40),
            'a number' => 12345678901234,
        ];
        foreach ($values as $label => $value) {
            $this->assertSame(1, $db->insert('uq', ['u' => $value])['n'], $label);
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $shown = strlen($json) > 100 ? mb_strcut($json, 0, 100, 'UTF-8') : $json;
            $this->assertLessThanOrEqual(100, strlen($shown));
            $refused = $db->insert('uq', ['u' => $value]);
            $this->assertSame(['n' => 0, 'error' => "unique: 'u' already holds " . $shown], $refused, $label);
            $this->assertSame(1, preg_match('//u', $refused['error']), "$label: the message is valid UTF-8");
        }
        $this->assertSame(count($values), $db->count('uq'));
    }

    /**
     * @test docs/OPERATIONS.md §1: getMetrics() reads a database "from its metadata" and "nothing is written";
     * docs/API.md "getRecoveryLog()": `meta-rebuilt` = "shards.json rebuilt from the shard files". A shard list
     * that is there and unreadable (zero-length after a power loss): the metrics are those of the shard files,
     * the file stays as it is, and the next operation that may write rebuilds it and says so.
     */
    public function metricsOfADatabaseWhoseShardListIsUnreadableComeFromTheShards(): void
    {
        $config = ['shardSize' => 2];
        $db = $this->db($config);
        $db->insert('sm', [['n' => 0], ['n' => 1], ['n' => 2], ['n' => 3], ['n' => 4]]); // shards 0, 1, 2
        $this->assertSame(['n' => 1], $db->delete('sm', ['n' => 3]));
        \noneDB::clearStaticCache();
        $this->withoutCacheCheck('the shard list is emptied on purpose');
        file_put_contents($this->dbPath('sm', 'shards'), '');
        $db = $this->db($config);
        $files = $this->dbFiles('sm');
        $metrics = $db->getMetrics('sm')['database'];
        $this->assertSame(['sharded', 2, 3, 4, 5], [$metrics['layout'], $metrics['shardSize'], $metrics['segments'], $metrics['records'], $metrics['nextKey']]);
        $this->assertSame($files, $this->dbFiles('sm'), 'getMetrics() writes nothing');
        $this->assertSame('', file_get_contents($this->dbPath('sm', 'shards')));
        $this->assertSame([0, 1, 2, 4], array_column($db->find('sm', 0), 'n'));
        $this->assertContains('meta-rebuilt', array_column($db->getRecoveryLog('sm', 100), 'action'));
        $meta = json_decode((string)file_get_contents($this->dbPath('sm', 'shards')), true);
        $this->assertSame([5, 4], [$meta['nextKey'], $meta['totalRecords']]);
        $this->assertSame(['n' => 1, 'keys' => [5]], $db->insert('sm', ['n' => 5]));
    }

    /**
     * @test docs/API.md "Field indexes": "An index always gives the results of a full scan." No record holds a
     * string that is not UTF-8 ("insert data cannot be encoded as JSON (invalid UTF-8, …)"), so a scan for one finds
     * nothing, and docs/STORAGE_FORMAT.md §6.5.1 says the same of the index: "Bucket ids are valid UTF-8 (a record
     * that isn't can't be stored)". The lookup of such a value as the first operation of a process goes through the
     * pages of the index file (it names no member a page can hold), later ones through the loaded index: nothing
     * found either way, in both layouts, by the facade, the builder and getKeysFromFieldIndex(); a value that is
     * UTF-8 is still found by the same process. What the index answered shows in explain() alone (docs/QUERY.md:
     * "Every record read is checked against every filter, so an index only decides what is read, never what
     * matches"): no candidate, no record read.
     */
    public function anIndexedLookupOfAStringThatIsNotUtf8FindsNothingAsAScanDoes(): void
    {
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardSize' => 10]] as $layout => $config) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $rows = [];
            for ($i = 0; $i < 25; $i++) {
                $rows[] = ['g' => 'g' . ($i % 5), 'n' => $i];
            }
            $db->insert('t', $rows);
            $db->insert('scan', $rows); // the same records without an index
            $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
            $this->assertSame($layout === 'sharded', $db->getShardInfo('t')['sharded']);
            $refused = $db->insert('t', ['g' => "\xff\xfe", 'n' => 25]);
            $this->assertSame(0, $refused['n'], 'no record holds such a string');
            foreach (["\xff\xfe", "g3\xc3", "\xc3g3"] as $value) {
                $out = $this->runChild('
                    $db = ' . $this->childDb($config) . ';
                    $value = hex2bin($argv[1]);
                    $keys = function ($records) { return array_column($records, "key"); };
                    $plan = $db->query("t")->where(["g" => $value])->explain(true); // the first operation of the process
                    echo json_encode([
                        [$plan["estimatedRead"], $plan["actual"]["recordsRead"], $plan["actual"]["returned"]],
                        $keys($db->find("t", ["g" => $value])),
                        $db->count("t", ["g" => $value]),
                        $keys($db->query("t")->where(["g" => $value])->get()),
                        $db->getKeysFromFieldIndex("t", "g", $value),
                        $keys($db->find("t", ["g" => [\'$in\' => [$value, "g3"]]])),
                        $keys($db->find("t", ["g" => "g3"])),
                        $keys($db->find("scan", ["g" => $value])),
                        $db->count("t"),
                    ]);
                ', [bin2hex($value)]);
                $this->assertSame(
                    [[0, 0, 0], [], 0, [], [], [3, 8, 13, 18, 23], [3, 8, 13, 18, 23], [], 25],
                    json_decode($out, true),
                    "$layout, the value " . bin2hex($value) . ': ' . $out
                );
            }
        }
    }

    /**
     * @test docs/CONFIGURATION.md "Files": "A field or spatial index checkpoint is written by a process that uses the
     * index once the data after it reaches 64 KiB or a quarter of the index file, whichever is larger. A process that
     * only writes never loads field or spatial indexes." A process whose first use of a spatial index is a join (a
     * query that reads two databases under one view), and one that holds the index while another process appends:
     * after its next spatial read the `.rx` file covers the data file (the header's `s`, STORAGE_FORMAT.md §6.5),
     * and every answer is the model's. In a process of its own: it holds 4000 joined records.
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function aSpatialIndexUsedInAJoinGetsItsCheckpointFromTheNextRead(): void
    {
        $config = ['shardingEnabled' => false];
        $points = [[0.0, 0.0]];
        $rows = function (int $count) use (&$points): array {
            $rows = [];
            for ($n = 0; $n < $count; $n++) {
                $points[] = [(float)($n % 10), 0.0];
                $rows[] = ['c' => 'c' . ($n % 3), 'pad' => str_repeat('x', 40), 'loc' => ['type' => 'Point', 'coordinates' => [$n % 10, 0]]];
            }
            return $rows;
        };
        $inBox = function () use (&$points): array { // 0.5 <= lon <= 3.5
            return array_keys(array_filter($points, function ($p) {
                return $p[0] >= 0.5 && $p[0] <= 3.5;
            }));
        };
        $covered = function (): int {
            $path = $this->dbPath('po', 'rx', 'loc');
            clearstatcache(true, $path);
            return json_decode((string)strtok((string)file_get_contents($path), "\n"), true)['s'];
        };
        $dataSize = function (): int {
            clearstatcache(true, $this->dbPath('po', 'data'));
            return (int)filesize($this->dbPath('po', 'data'));
        };
        $db = $this->db($config);
        $db->insert('po', [['c' => 'c0', 'loc' => ['type' => 'Point', 'coordinates' => [0, 0]]]]);
        $db->insert('pj', [['c' => 'c1', 'name' => 'one']]);
        $this->assertTrue($db->createSpatialIndex('po', 'loc')['success']);
        $before = $covered();
        $this->assertSame($dataSize(), $before, 'the new index covers the data');

        // A process that only writes: more than 64 KiB after the checkpoint, and no new one
        \noneDB::clearStaticCache();
        $writer = $this->db($config);
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(500, $writer->insert('po', $rows(500))['n']);
        }
        $this->assertGreaterThan($before + 65536, $dataSize(), 'precondition: a long tail');
        $this->assertSame($before, $covered(), 'a process that only writes never loads the index');

        // A new process: the join is its first use of the index, a plain read its second
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $joined = $db->query('po')->withinBBox('loc', 0.5, -1, 3.5, 1)->join('pj', 'c', 'c')->get();
        $this->assertSame($inBox(), array_column($joined, 'key'));
        $this->assertSame($inBox(), array_column($db->withinBBox('po', 'loc', 0.5, -1, 3.5, 1), 'key'));
        $this->assertSame($dataSize(), $covered(), 'the process that used the index wrote its checkpoint');

        // The same process holds the index; another process appends more than 64 KiB again
        $after = $covered();
        for ($i = 0; $i < 4; $i++) {
            $rows(500); // the model; the child makes the same records
        }
        $out = $this->runChild('
            $db = ' . $this->childDb($config) . ';
            $done = 0;
            for ($i = 0; $i < 4; $i++) {
                $rows = [];
                for ($n = 0; $n < 500; $n++) {
                    $rows[] = ["c" => "c" . ($n % 3), "pad" => str_repeat("x", 40), "loc" => ["type" => "Point", "coordinates" => [$n % 10, 0]]];
                }
                $done += $db->insert("po", $rows)["n"];
            }
            echo $done;
        ');
        $this->assertSame('2000', $out);
        $this->assertGreaterThan($after + 65536, $dataSize());
        $this->assertSame($after, $covered());
        $joined = $db->query('po')->withinBBox('loc', 0.5, -1, 3.5, 1)->join('pj', 'c', 'c')->get();
        $this->assertSame($inBox(), array_column($joined, 'key'));
        $this->assertCount(1200, $joined, 'the model: 3 of 10 longitudes, 4000 records');
        $this->assertSame($inBox(), array_column($db->withinBBox('po', 'loc', 0.5, -1, 3.5, 1), 'key'));
        $this->assertSame($dataSize(), $covered(), 'and again, by the process that holds the index');
        $this->assertTrue($db->checkIntegrity('po')['ok']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §10.3 step 5, a damaged target: "the state record gets a new epoch, loses g, and
     * gets b when X's buffer/ holds a file"; §4.2: the records in a buffer file "were acknowledged, and are flushed
     * before anything else is read or written". A backup that holds buffered records, restored into a database
     * that was dropped and into one that is damaged: the flag is set, and the first read finds the buffered
     * records behind the restored ones (the next key is 3 for both: max(T, the manifest's), §10.3 step 4.3).
     */
    public function bufferedRecordsOfABackupComeBackIntoAnAbsentAndADamagedDatabase(): void
    {
        $config = ['shardingEnabled' => false, 'bufferEnabled' => true];
        foreach (['absent', 'damaged'] as $target) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $db->insert('b', [['v' => 'a'], ['v' => 'b'], ['v' => 'c']]);
            $this->assertTrue($db->flush('b')['success']);
            $db->insert('b', [['v' => 'd'], ['v' => 'e']]); // in the buffer
            $backup = sys_get_temp_dir() . '/nonedb_backup_' . bin2hex(random_bytes(6));
            try {
                $this->assertSame([3, 2], [$db->backup('b', $backup)['records'], $db->backup('b', $backup . '-2')['bufferedRecords']]);
                if ($target === 'absent') {
                    $this->assertTrue($db->dropDB('b')['success']);
                } else {
                    file_put_contents($this->dbPath('b', 'current'), 'x'); // CURRENT invalid, no proof (§8.3)
                    \noneDB::clearStaticCache();
                    $db = $this->db($config);
                    $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($db) {
                        $db->find('b', 0);
                    }));
                }
                $result = $db->restore($backup, 'b');
                $this->assertSame([$target, 3, 2, 3], [$result['target'], $result['records'], $result['bufferedRecords'], $result['nextKey']], $target);
                $this->assertContains('b', $this->lockState('b')['flags'], "$target: the restored buffer holds a file");
                foreach (['the process that restored', 'a new process'] as $who) {
                    $this->assertSame(
                        [['v' => 'a', 'key' => 0], ['v' => 'b', 'key' => 1], ['v' => 'c', 'key' => 2], ['v' => 'd', 'key' => 3], ['v' => 'e', 'key' => 4]],
                        $db->find('b', 0),
                        "$target, $who"
                    );
                    \noneDB::clearStaticCache();
                    $db = $this->db($config);
                }
                $this->assertNotContains('b', $this->lockState('b')['flags'], "$target: flushed");
            } finally {
                $this->removeDirectoryTree($backup);
                $this->removeDirectoryTree($backup . '-2');
            }
        }
    }

    /**
     * @test docs/API.md "Rules": a write that appends data "also purges a part of them when they are due (at most
     * 10 000 records per write, segment by segment)"; build/evidence/V4.1/SPEC.md §9.3: "then ttl.next is set to the
     * earliest remaining expiry". 10 050 records of one segment have expired: the next write takes 10 000 of them,
     * the one after it the rest.
     * @runInSeparateProcess
     */
    public function aWritePurgesAtMostTenThousandExpiredKeys(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $past = time() - 3600;
        for ($i = 0; $i < 10050; $i += 3350) {
            $db->insert('ttl', array_fill(0, 3350, ['at' => $past]));
        }
        $this->assertSame(10050, $db->count('ttl'));
        // The rule comes after the records: nothing has looked at them yet
        $this->assertSame(['ok' => true], $db->setRules('ttl', ['ttl' => ['field' => 'at', 'seconds' => 60]]));
        $this->assertSame(10050, $db->count('ttl'), 'reads do not hide or purge expired records');
        $future = time() + 3600;
        $this->assertSame(1, $db->insert('ttl', ['at' => $future])['n']);
        $this->assertSame(50 + 1, $db->count('ttl'), '10 000 expired keys went with the write');
        $this->assertSame(1, $db->insert('ttl', ['at' => $future])['n']);
        $this->assertSame(2, $db->count('ttl'), 'the rest with the next one');
        $this->assertSame([$future, $future], array_column($db->find('ttl', 0), 'at'));
        $this->assertSame(['n' => 0], $db->purgeExpired('ttl'));
        $this->assertTrue($db->checkIntegrity('ttl')['ok']);
    }

    /**
     * @test docs/CONFIGURATION.md "Memory of operations over many segments": "An operation holds the cache, one batch
     * of the records of the segment it works on, and its answer: never the whole database, nor a whole segment"
     * (10,000 records at a time; compact() and a spatial index build are the two that hold more). purgeExpired()
     * over one segment whose 40 000 records have all expired holds batches of them, not the segment: the peak over
     * the start stays under what the engine keeps anyway (10 MiB), two batches and 256 bytes per key, which is less
     * than the four batches of the segment. Measured in a process of its own.
     */
    public function aPurgeOfALargeSegmentHoldsBatchesOfItsExpiredRecords(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 1048576];
        $out = $this->runChild('
            $db = ' . $this->childDb($config) . ';
            $record = function ($i) { return ["at" => 1000000000 + $i % 7, "pad" => str_repeat("p", 600), "n" => $i]; };
            for ($from = 0; $from < 40000; $from += 4000) {
                $rows = [];
                for ($i = $from; $i < $from + 4000; $i++) { $rows[] = $record($i); }
                $db->insert("t", $rows);
            }
            unset($rows);
            $rules = $db->setRules("t", ["ttl" => ["field" => "at", "seconds" => 60]]);
            $count = $db->count("t");
            // What 10 000 of these records take once they are decoded: a batch
            $json = [];
            for ($i = 0; $i < 10000; $i++) { $json[] = json_encode($record($i) + ["key" => $i]); }
            gc_collect_cycles();
            $before = memory_get_usage();
            $decoded = array_map(function ($line) { return json_decode($line, true); }, $json);
            $batch = memory_get_usage() - $before;
            unset($decoded, $json);
            \noneDB::clearStaticCache();
            $db = ' . $this->childDb($config) . ';
            gc_collect_cycles();
            $base = memory_get_usage();
            if (function_exists("memory_reset_peak_usage")) { memory_reset_peak_usage(); }
            $purged = $db->purgeExpired("t");
            $peak = memory_get_peak_usage() - $base;
            echo json_encode([$rules, $count, $batch, $purged, $peak, $db->count("t"), $db->checkIntegrity("t")["ok"], function_exists("memory_reset_peak_usage")]);
        ');
        $result = json_decode($out, true);
        $this->assertIsArray($result, $out);
        [$rules, $count, $batch, $purged, $peak, $left, $ok, $own] = $result;
        $this->assertSame([['ok' => true], 40000], [$rules, $count]);
        $this->assertSame([['n' => 40000], 0, true], [$purged, $left, $ok]);
        if (!$own) {
            $this->markTestSkipped('the peak of one operation needs memory_reset_peak_usage() (PHP 8.2)');
        }
        $bound = 10 * 1048576 + 2 * $batch + 40000 * 256;
        $this->assertGreaterThan($bound, 4 * $batch, 'holding the segment is above the bound');
        $this->assertLessThanOrEqual($bound, $peak, sprintf('peak %.1f MiB over the start, a batch is %.1f MiB', $peak / 1048576, $batch / 1048576));
    }
}
