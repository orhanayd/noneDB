<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * The cache coherence check of the tests (tests/Support/CacheCoherence.php) is a test instrument: these tests show
 * that it reports each kind of difference it is there for, that it reports nothing for a database in order, and that
 * a check changes neither the files nor what the process holds.
 */
class CacheCoherenceTest extends RegressionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutCacheCheck('tests the check itself: puts in place the wrong files and cache entries it must find');
    }

    protected function tearDown(): void
    {
        CacheCoherence::disable();
        CacheCoherence::take();
        CacheCoherence::counts();
        parent::tearDown();
    }

    /** @return array<string, array{0: array}> */
    public static function layouts(): array
    {
        return [
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 3]],
        ];
    }

    /** A database with a field index, a unique rule, updates and deletes: 8 records v = a … h, two of them rewritten */
    private function populated(array $config): \noneDB
    {
        $db = $this->db($config);
        $db->insert('t', array_map(function ($v) {
            return ['v' => $v, 'g' => ord($v) % 2, 'n' => 1];
        }, ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j']));
        $this->assertTrue($db->createFieldIndex('t', 'v')['success']);
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $this->assertSame(['n' => 1], $db->update('t', [['v' => 'b'], ['set' => ['n' => 2]]]));
        $this->assertSame(['n' => 1], $db->delete('t', ['v' => 'i']));
        $this->assertSame(['n' => 1], $db->delete('t', ['v' => 'j']));
        return $db;
    }

    /**
     * @test
     * @dataProvider layouts
     */
    public function aDatabaseInOrderHasNoFindings(array $config): void
    {
        CacheCoherence::enable();
        $db = $this->populated($config);
        $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['v']]));
        $this->assertCount(1, $db->find('t', ['v' => 'a']));
        $this->assertCount(4, $db->find('t', ['g' => 0]));
        $this->assertSame(8, $db->count('t'));
        $refused = $db->insert('t', ['v' => 'a']);
        $this->assertSame(0, $refused['n']);
        $this->assertSame(['n' => 1, 'keys' => [10]], $db->insert('t', ['v' => 'k', 'g' => 1, 'n' => 1]));
        $this->assertSame(['n' => 4], $db->update('t', [['g' => 0], ['inc' => ['n' => 1]]]));
        $result = $db->bulkWrite('t', [['delete', ['v' => 'c']], ['update', ['v' => 'd'], ['inc' => ['v' => 1]]]]);
        $this->assertSame(1, $result['op'] ?? null);
        $this->assertSame(['success' => true], array_intersect_key($db->compact('t'), ['success' => true]));
        $this->assertCount(1, $db->find('t', ['v' => 'c']));
        $this->assertSame(9, $db->query('t')->where(['n' => ['$gte' => 1]])->count());
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertCount(1, $db->find('t', ['v' => 'k']));
        $this->assertSame(9, $db->count('t'));
        [$checked, $skipped] = CacheCoherence::counts();
        $this->assertGreaterThan(20, $checked);
        $this->assertSame(0, $skipped);
        $this->assertSame([], CacheCoherence::take());
    }

    /** At least one finding says $part; all of them are shown when none does */
    private function assertFinding(string $part, array $findings): void
    {
        foreach ($findings as $finding) {
            if (strpos($finding, $part) !== false) {
                $this->addToAssertionCount(1);
                return;
            }
        }
        $this->fail("no finding says '$part'; the findings: " . json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** The single-layout database after a compaction (a checkpoint that covers the whole data file), nothing held */
    private function compactedSingle(): string
    {
        $db = $this->populated(['shardingEnabled' => false]);
        $this->assertTrue($db->compact('t')['success']);
        \noneDB::clearStaticCache();
        $lock = $this->dbPath('t', 'lock');
        $this->assertSame([], CacheCoherence::check($lock), 'in order before the test changes anything');
        return $lock;
    }

    /** @test A checkpoint that fits its data file but points a key at another line, or counts otherwise */
    public function aCheckpointThatDisagreesWithItsDataIsFound(): void
    {
        $lock = $this->compactedSingle();
        $path = $this->dbPath('t', 'kix');
        $kix = Formats::readKeyIndexFile($path);
        $this->assertSame(filesize($this->dbPath('t', 'data')), $kix['header']['s']);
        $entries = $kix['entries'];
        [$entries[0], $entries[1]] = [$entries[1], $entries[0]];
        Formats::writeKeyIndexFile($path, $kix['header'], $entries);
        $this->assertFinding('main.kix (covers ' . $kix['header']['s'] . ' bytes): points elsewhere for the keys 0, 1', CacheCoherence::check($lock));

        unset($entries[0]);
        $entries[1] = $kix['entries'][1];
        Formats::writeKeyIndexFile($path, $kix['header'], $entries);
        $this->assertFinding('lacks the live keys 0', CacheCoherence::check($lock));

        foreach (['n' => 'next local key', 'd' => 'garbage lines', 't' => 'tombstones'] as $member => $name) {
            Formats::writeKeyIndexFile($path, [$member => $kix['header'][$member] + 1] + $kix['header'], $kix['entries']);
            $this->assertFinding(
                "main.kix (covers {$kix['header']['s']} bytes): $name " . ($kix['header'][$member] + 1) . ', the data says ' . $kix['header'][$member],
                CacheCoherence::check($lock)
            );
        }

        // A checkpoint that doesn't fit its data file is none: the engine reads the data instead (§6.4)
        Formats::writeKeyIndexFile($path, ['h' => '00000000'] + $kix['header'], $entries);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /**
     * @test §6.4 `n` of a shard: never less than its lines say, never more than the shard has keys. In between it is
     * what 4.0.0 wrote for a shard it made by a switch (the whole range), and stays valid: no finding. The file and
     * the index a process holds.
     */
    public function theNextKeyOfAShardMayRunAheadOfItsLinesButNotBehind(): void
    {
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 5]);
        $this->assertSame(['n' => 2, 'keys' => [10, 11]], $db->insert('t', [['v' => 'k', 'g' => 1, 'n' => 1], ['v' => 'l', 'g' => 0, 'n' => 1]]));
        $this->assertTrue($db->compact('t')['success']); // checkpoints that cover their data files
        \noneDB::clearStaticCache();
        $lock = $this->dbPath('t', 'lock');
        $path = $this->dbPath('t', 'kix', 2); // keys 10 … 14, of which 10 and 11 were given
        $kix = Formats::readKeyIndexFile($path);
        $this->assertSame([], CacheCoherence::check($lock));
        $lines = $kix['header']['n'];
        $this->assertSame(2, $lines, 'the lines of shard 2 end before its range does');
        foreach ([$lines + 1, 5] as $ahead) {
            Formats::writeKeyIndexFile($path, ['n' => $ahead] + $kix['header'], $kix['entries'], 10);
            $this->assertSame([], CacheCoherence::check($lock), "next local key $ahead of 5");
        }
        Formats::writeKeyIndexFile($path, ['n' => $lines - 1] + $kix['header'], $kix['entries'], 10);
        $this->assertFinding("s2.kix (covers {$kix['header']['s']} bytes): next local key " . ($lines - 1) . ", the data says $lines", CacheCoherence::check($lock));
        Formats::writeKeyIndexFile($path, ['n' => 6] + $kix['header'], $kix['entries'], 10);
        $this->assertFinding("s2.kix (covers {$kix['header']['s']} bytes): next local key 6, the shard has 5 keys", CacheCoherence::check($lock));
        Formats::writeKeyIndexFile($path, $kix['header'], $kix['entries'], 10);

        $this->assertSame(['k'], array_column($this->db(['shardingEnabled' => true, 'shardSize' => 5])->find('t', ['key' => 10]), 'v')); // loads the key index of shard 2
        $held = Testing::get('staticIndexCache');
        $this->assertArrayHasKey($path, $held);
        Testing::set('staticIndexCache', [$path => ['n' => 5] + $held[$path]] + $held);
        $this->assertSame([], CacheCoherence::check($lock));
        Testing::set('staticIndexCache', [$path => ['n' => $lines - 1] + $held[$path]] + $held);
        $this->assertFinding('the key index of s2 in memory (covers ' . $kix['header']['s'] . ' bytes): next local key ' . ($lines - 1) . ", the data says $lines", CacheCoherence::check($lock));
        Testing::set('staticIndexCache', [$path => ['n' => 6] + $held[$path]] + $held);
        $this->assertFinding('next local key 6, the shard has 5 keys', CacheCoherence::check($lock));
        Testing::set('staticIndexCache', $held);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test The key index a process holds: other keys, other counters, other bytes than the data file's */
    public function aKeyIndexInMemoryThatDisagreesWithTheDataIsFound(): void
    {
        $db = $this->populated(['shardingEnabled' => false]);
        $lock = $this->dbPath('t', 'lock');
        $path = $this->dbPath('t', 'kix');
        $this->assertSame(8, $db->count('t'));
        $held = Testing::get('staticIndexCache');
        $this->assertArrayHasKey($path, $held);
        $this->assertArrayHasKey($path, Testing::get('staticVerifiedIndexes'));
        $this->assertSame([], CacheCoherence::check($lock));
        $size = filesize($this->dbPath('t', 'data'));

        $index = Testing::callStatic('KeyIndex::materialize', $held[$path]);
        unset($index['p'][3], $index['l'][3]);
        $index['live']--;
        Testing::set('staticIndexCache', [$path => $index] + $held);
        $this->assertFinding("the key index of main in memory (covers $size bytes): lacks the live keys 3", CacheCoherence::check($lock));

        foreach (['n' => 'next local key', 'd' => 'garbage lines', 't' => 'tombstones'] as $member => $name) {
            Testing::set('staticIndexCache', [$path => [$member => $held[$path][$member] + 1] + $held[$path]] + $held);
            $this->assertFinding("$name " . ($held[$path][$member] + 1) . ', the data says ' . $held[$path][$member], CacheCoherence::check($lock));
        }

        Testing::set('staticIndexCache', [$path => ['s' => $size - 1] + $held[$path]] + $held);
        $this->assertFinding('the verified key index of main covers ' . ($size - 1) . " bytes, the data file's complete lines are $size", CacheCoherence::check($lock));

        // The epoch of the segment (§6.4: a segment has one epoch within a lock epoch): a key index in memory names
        // the one its checkpoint has
        $onDisk = Formats::readKeyIndexFile($path)['header']['e'];
        $this->assertSame($onDisk, $held[$path]['e'], 'the state of the test: the index was loaded from that checkpoint');
        Testing::set('staticIndexCache', [$path => ['e' => '00000000'] + $held[$path]] + $held);
        $this->assertFinding("the key index of main in memory has the epoch 00000000, its checkpoint says $onDisk", CacheCoherence::check($lock));
        // (an index without epoch was replayed from the data alone: it names none)
        Testing::set('staticIndexCache', [$path => ['e' => null] + $held[$path]] + $held);
        $this->assertSame([], CacheCoherence::check($lock));

        Testing::set('staticIndexCache', $held);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test A field index: the file the engine would read, and the one a process holds */
    public function aFieldIndexThatDisagreesWithTheDataIsFound(): void
    {
        $lock = $this->compactedSingle();
        $path = $this->dbPath('t', 'fx', 'v');
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertCount(1, $db->find('t', ['v' => 'a']));
        $this->assertCount(1, $db->find('t', ['v' => 'b'])); // a second operation: the index is held whole
        $held = Testing::get('staticFieldIndexCache');
        $this->assertSame('fx', $held[$path]['kind'] ?? null);
        $this->assertArrayHasKey('sa', $held[$path]['b']);
        $this->assertSame([], CacheCoherence::check($lock));

        $index = $held[$path];
        unset($index['b']['sa']);
        $index['b']['sb'] = [1, 5];
        Testing::set('staticFieldIndexCache', [$path => $index] + $held);
        $findings = CacheCoherence::check($lock);
        $this->assertFinding('the field index main.v.fx in memory', $findings);
        $this->assertFinding('sa => null (the data: [0])', $findings);
        $this->assertFinding('sb => [1,5] (the data: [1])', $findings);
        Testing::set('staticFieldIndexCache', $held);

        \noneDB::clearStaticCache();
        [$header, $map] = Formats::readFieldIndexFile($path);
        $this->assertSame([], CacheCoherence::check($lock));
        unset($map['sa']);
        Formats::writeFieldIndexFile($path, $header, $map);
        $this->assertFinding("main.v.fx (covers {$header['s']} bytes): wrong buckets sa => null (the data: [0])", CacheCoherence::check($lock));

        // A file of another epoch is not the segment's: the engine builds it again (§6.5)
        Formats::writeFieldIndexFile($path, ['e' => '00000000'] + $header, $map);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test A global field index that rules a shard out for a value the shard holds (what a lookup would miss) */
    public function aGlobalIndexThatHidesARecordIsFound(): void
    {
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 3]);
        $this->assertCount(1, $db->find('t', ['v' => 'a']));
        \noneDB::clearStaticCache();
        $lock = $this->dbPath('t', 'lock');
        $path = $this->dbPath('t', 'gfx', 'v');
        $this->assertSame([], CacheCoherence::check($lock));
        [$header, $filters] = Formats::readGlobalFieldFile($path);
        $this->assertSame($this->lockState('t')['epoch'], $header['le']);
        $this->assertArrayHasKey(0, $filters);

        // Shard 0 (keys 0, 1, 2: a, b, c) with an empty filter, under the lock epoch the engine trusts
        $empty = str_repeat("\0", strlen($filters[0]));
        Formats::writeGlobalFieldFile($path, $header, [0 => $empty] + $filters);
        $findings = CacheCoherence::check($lock);
        $this->assertFinding('v.gfx rules shard 0 out for "a", which its record 0 holds (trusted by its lock epoch', $findings);
        $this->assertFinding('v.gfx rules shard 0 out for "c", which its record 2 holds', $findings);
        // While a full recovery is pending the file decides nothing: the next session removes it first (§7.3).
        // The recovery of one shard keeps it
        $state = $this->lockState('t');
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' J');
        $this->assertSame([], CacheCoherence::check($lock));
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' j=s1');
        $this->assertFinding('v.gfx rules shard 0 out for "a", which its record 0 holds (trusted by its lock epoch', CacheCoherence::check($lock));
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch']);

        // Under another lock epoch its entries are checked one by one: they still fit the data
        Formats::writeGlobalFieldFile($path, ['le' => '00000000'] + $header, [0 => $empty] + $filters);
        $this->assertFinding('v.gfx rules shard 0 out for "a", which its record 0 holds (its entry fits the data', CacheCoherence::check($lock));

        // An entry that doesn't fit is not used: the shard is read (§6.5), nothing is hidden
        $sh = $header['sh'];
        $sh[0]['h'] = '00000000';
        Formats::writeGlobalFieldFile($path, ['le' => '00000000', 'sh' => $sh] + $header, [0 => $empty] + $filters);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test shards.json: its counters against the shards' data, and the copy a process holds against the file */
    public function shardCountersThatDisagreeWithTheDataAreFound(): void
    {
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 3]);
        $lock = $this->dbPath('t', 'lock');
        $path = $this->dbPath('t', 'shards');
        $this->assertSame(8, $db->count('t'));
        $this->assertSame([], CacheCoherence::check($lock));
        $held = Testing::get('staticMetaCache');
        $this->assertArrayHasKey($path, $held);
        Testing::set('staticMetaCache', [$path => ['totalRecords' => 7] + $held[$path]] + $held);
        $this->assertFinding('the cached shards.json is ', CacheCoherence::check($lock));
        Testing::set('staticMetaCache', $held);

        \noneDB::clearStaticCache();
        $json = (string)file_get_contents($path);
        $meta = json_decode($json, true);
        $this->assertSame(8, $meta['totalRecords']);
        $this->assertSame(3, $meta['shards'][0]['count']);
        $wrong = $meta;
        $wrong['shards'][0]['count'] = 2;
        file_put_contents($path, json_encode($wrong) . "\n");
        $this->assertFinding('shards.json counts 2 records in shard 0, its data holds 3', CacheCoherence::check($lock));
        file_put_contents($path, json_encode(['totalRecords' => 9] + $meta) . "\n");
        $this->assertFinding('shards.json counts 9 records in all, the shards hold 8', CacheCoherence::check($lock));
        file_put_contents($path, json_encode(['nextKey' => 9] + $meta) . "\n");
        $this->assertFinding('shards.json has nextKey 9, shard 3 holds a line of key 9', CacheCoherence::check($lock));
        file_put_contents($path, $json);
        $this->assertSame([], CacheCoherence::check($lock));

        // With a journal entry the counters are not trusted by the engine either (§7.3): recounted first
        $state = $this->lockState('t');
        $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' J');
        file_put_contents($path, json_encode($wrong) . "\n");
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test The small things a process remembers about files: a size, whether a file exists */
    public function aCachedSizeOrFileCheckThatIsWrongIsFound(): void
    {
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 3]);
        $lock = $this->dbPath('t', 'lock');
        $data = $this->dbPath('t', 'data', 0);
        $this->assertSame([], CacheCoherence::check($lock));
        $sizes = Testing::get('staticDataSizes');
        Testing::set('staticDataSizes', [$data => 1] + $sizes);
        $this->assertFinding('the cached size of s0.jsonl is 1, the file has ' . filesize($data) . ' bytes', CacheCoherence::check($lock));
        Testing::set('staticDataSizes', $sizes);
        $exists = Testing::get('staticFileExistsCache');
        Testing::set('staticFileExistsCache', [$data => false] + $exists);
        $this->assertFinding(
            'the cached answer for ' . substr($data, strlen($this->dbPath('t', 'home'))) . ' is missing, the opposite of the disk',
            CacheCoherence::check($lock)
        );
        Testing::set('staticFileExistsCache', $exists);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test The lines a process parsed last, the bytes it checked a derived file against, a segment's epoch */
    public function whatAProcessRemembersOfADataFileIsChecked(): void
    {
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 3]);
        $lock = $this->dbPath('t', 'lock');
        $data = $this->dbPath('t', 'data', 0);
        $this->assertSame(['n' => 1], $db->update('t', [['v' => 'c'], ['set' => ['v' => 'z']]]));
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 3]);
        $this->assertCount(1, $db->find('t', ['v' => 'a'])); // the field index of shard 0 is read, and checked against its data
        $this->assertCount(1, $db->find('t', ['v' => 'z']));
        // The lines after an index's bytes are parsed when the index is used, and the last parse is kept: here the
        // last line of shard 0, as a lookup would parse it
        $size = filesize($data);
        $last = strrpos(rtrim((string)file_get_contents($data), "\n"), "\n") + 1;
        Testing::call($db, 'segmentTail', 't', 0, $last, $size);
        $this->assertSame([], CacheCoherence::check($lock));

        $tails = Testing::get('tailCache');
        $this->assertArrayHasKey($data, $tails);
        [$from, $to, $rows] = $tails[$data];
        $this->assertSame([$last, $size], [$from, $to]);
        $this->assertSame('z', $rows[count($rows) - 1][1]['v']);
        $rows[count($rows) - 1][1]['v'] = 'q';
        Testing::set('tailCache', [$data => [$from, $to, $rows]] + $tails);
        $this->assertFinding("the parsed lines of s0 (bytes $from to $to) are not what the data file holds there", CacheCoherence::check($lock));
        Testing::set('tailCache', [$data => [$from, $to + 7, $tails[$data][2]]] + $tails);
        $this->assertFinding("the parsed lines of s0 are those of bytes $from to " . ($to + 7) . ', which are no lines of its data file', CacheCoherence::check($lock));
        Testing::set('tailCache', $tails);

        // The bytes a derived file was checked against (whichever shard's index the lookups read from its file)
        $checked = Testing::get('secondaryChecked');
        $this->assertNotEmpty($checked);
        $other = (string)array_key_first($checked);
        $shard = basename($other, '.jsonl');
        [$epoch, $covered] = explode(':', $checked[$other]);
        Testing::set('secondaryChecked', [$other => "$epoch:$covered:00000000"] + $checked);
        $this->assertFinding("a derived file of $shard was checked against $covered bytes with checksum 00000000, which the data file doesn't have", CacheCoherence::check($lock));
        Testing::set('secondaryChecked', [$other => "$epoch:" . (filesize($other) + 1) . ':' . explode(':', $checked[$other])[2]] + $checked);
        $this->assertFinding("a derived file of $shard was checked against " . (filesize($other) + 1) . ' bytes', CacheCoherence::check($lock));
        Testing::set('secondaryChecked', $checked);

        $epochs = Testing::get('staticDataEpochs');
        Testing::set('staticDataEpochs', [$other => '00000000'] + $epochs);
        $this->assertFinding("the cached epoch of $shard is 00000000, its key index says $epoch", CacheCoherence::check($lock));
        Testing::set('staticDataEpochs', $epochs);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test The layout, the generation, the identity and the rules a process holds of a database */
    public function theRecordsOfTheGenerationAProcessHoldsAreChecked(): void
    {
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 3]);
        $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['v']]));
        $this->assertSame(8, $db->count('t'));
        $this->assertSame(0, $db->insert('t', ['v' => 'a'])['n']); // the rules were read
        $lock = $this->dbPath('t', 'lock');
        $rules = $this->dbPath('t', 'gen') . 'rules';
        $this->assertSame([], CacheCoherence::check($lock));
        foreach ([
            ['staticCurrentGenerations', $lock, 7, 'the cached generation is 7, CURRENT says 2'],
            ['staticFormatRecords', $lock, null, 'the cached FORMAT record is '],
            ['staticMetaCache', $rules, ['unique' => [], 'ttl' => null, 'schema' => null], 'the cached rules are {"unique":[],"ttl":null,"schema":null}, the rules file says {"unique":["v"],"ttl":null,"schema":null}'],
        ] as [$cache, $key, $wrong, $finding]) {
            $held = Testing::get($cache);
            $this->assertArrayHasKey($key, $held, $cache);
            Testing::set($cache, [$key => $wrong ?? ['name' => 'another'] + $held[$key]] + $held);
            $this->assertFinding($finding, CacheCoherence::check($lock));
            Testing::set($cache, $held);
            $this->assertSame([], CacheCoherence::check($lock), $cache);
        }
    }

    /**
     * @test What a process knows of the optional files of a generation (shards.json, rules, indexes.json: one bit
     * says a file was looked for, the next one that it is there) is what the directory holds
     */
    public function whatAProcessKnowsOfTheGenerationsFilesIsChecked(): void
    {
        // A sharded database with a rule and an index has all three files, a plain one none
        $db = $this->populated(['shardingEnabled' => true, 'shardSize' => 3]);
        $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['v']]));
        $this->assertSame(0, $db->insert('t', ['v' => 'a'])['n']);
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('plain', ['v' => 'a']));
        $this->assertCount(1, $db->find('plain', ['v' => 'a']));
        foreach (['t' => [63, ['shards.json', 'rules', 'indexes.json']], 'plain' => [21, []]] as $name => [$bits, $there]) {
            $gen = $this->dbPath($name, 'gen');
            $lock = $this->dbPath($name, 'lock');
            foreach (['shards.json', 'rules', 'indexes.json'] as $file) {
                $this->assertSame(in_array($file, $there, true), file_exists($gen . $file), "$name: $file");
            }
            $held = Testing::get('staticGenerationFiles');
            $this->assertSame($bits, $held[$gen] ?? null, "$name: every file was looked for");
            $this->assertSame([], CacheCoherence::check($lock));
            foreach ([1 => 'shards.json', 4 => 'rules', 16 => 'indexes.json'] as $bit => $file) {
                // the opposite of what the directory holds
                Testing::set('staticGenerationFiles', [$gen => $bits ^ ($bit << 1)] + $held);
                $this->assertFinding('the process takes the generation to have ' . (in_array($file, $there, true) ? "no $file, it has one" : "a $file, it has none"), CacheCoherence::check($lock));
                // not looked for: nothing is claimed
                Testing::set('staticGenerationFiles', [$gen => $bits & ~($bit * 3)] + $held);
                $this->assertSame([], CacheCoherence::check($lock), "$name: $file not looked for");
                // there, but never looked for: no state the engine writes
                Testing::set('staticGenerationFiles', [$gen => ($bits & ~($bit * 3)) | ($bit << 1)] + $held);
                $this->assertFinding('a file that was not looked for is there', CacheCoherence::check($lock));
            }
            Testing::set('staticGenerationFiles', [$gen => $bits | 64] + $held);
            $this->assertFinding('a file that was not looked for is there', CacheCoherence::check($lock));
            Testing::set('staticGenerationFiles', $held);
            $this->assertSame([], CacheCoherence::check($lock));
        }
    }

    /** @test The number of records a process thinks the write buffer holds */
    public function aBufferCountThatIsWrongIsFound(): void
    {
        $db = $this->db(['shardingEnabled' => false, 'bufferEnabled' => true]);
        $db->insert('t', ['v' => 'a']);
        $db->flush('t');
        foreach (['b', 'c', 'd'] as $v) {
            $this->assertSame(['n' => 1], $db->insert('t', ['v' => $v]));
        }
        $lock = $this->dbPath('t', 'lock');
        $buffer = $this->dbPath('t', 'buffer');
        $this->assertFileExists($buffer);
        $this->assertSame([], CacheCoherence::check($lock));
        $counts = Testing::get('bufferCounts');
        $this->assertSame([filesize($buffer), 3], $counts[$buffer] ?? null);
        Testing::set('bufferCounts', [$buffer => [filesize($buffer), 9]] + $counts);
        $this->assertFinding('the buffer is counted as 9 records, its file holds 3 lines', CacheCoherence::check($lock));
        Testing::set('bufferCounts', $counts);
        $this->assertSame([], CacheCoherence::check($lock));

        // where the process remembers the buffer to end (it appends there without a look at the file)
        $ends = Testing::get('bufferEnds');
        $this->assertSame(filesize($buffer), $ends[$buffer] ?? null);
        Testing::set('bufferEnds', [$buffer => filesize($buffer) + 1] + $ends);
        $this->assertFinding('the buffer is remembered to end at ' . (filesize($buffer) + 1) . ', its file has ' . filesize($buffer) . ' bytes', CacheCoherence::check($lock));
        Testing::set('bufferEnds', $ends);
        $this->assertSame(3, $db->count('t') - 1, 'the read flushed the buffer');
        clearstatcache();
        $this->assertFileDoesNotExist($buffer);
        $this->assertSame([], CacheCoherence::check($lock), 'a buffer that is gone ends at 0');
        Testing::set('bufferEnds', [$buffer => 7] + Testing::get('bufferEnds'));
        $this->assertFinding('the buffer is remembered to end at 7, its file has gone', CacheCoherence::check($lock));
        Testing::set('bufferEnds', $ends);
    }

    /** @test What a process holds of a global index: filters not written yet, a file's rows, the exact map */
    public function whatAProcessHoldsOfAGlobalIndexIsChecked(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 3, 'cacheMemoryLimit' => 0]; // room for the map whatever the runner holds
        $db = $this->populated($config);
        $lock = $this->dbPath('t', 'lock');
        $path = $this->dbPath('t', 'gfx', 'v');
        for ($i = 0; $i < 3; $i++) {
            $this->assertCount(1, $db->find('t', ['v' => 'a']));
        }
        $held = Testing::get('staticFieldIndexCache');
        $this->assertArrayHasKey('sa', $held[$path . '#hot']['map'] ?? [], 'the process made its exact map');
        $this->assertSame([], CacheCoherence::check($lock));

        $hot = $held[$path . '#hot'];
        unset($hot['map']['sa']);
        Testing::set('staticFieldIndexCache', [$path . '#hot' => $hot] + $held);
        $this->assertFinding('the map of v.gfx in memory rules shard 0 out for "a", which its record 0 holds', CacheCoherence::check($lock));

        $global = $held[$path];
        $global['cols'][0] = str_repeat("\0", $global['bits'] >> 3); // the filter of shard 0, replaced by an empty one
        Testing::set('staticFieldIndexCache', [$path => $global] + $held);
        $this->assertFinding('the global index v.gfx in memory rules shard 0 out for "a", which its record 0 holds', CacheCoherence::check($lock));
        Testing::set('staticFieldIndexCache', $held);
        $this->assertSame([], CacheCoherence::check($lock));

        // A process that makes no map (another SAPI) holds the file's rows from its second operation on
        \noneDB::clearStaticCache();
        Testing::set('sapi', 'fpm-fcgi');
        try {
            $db = $this->db($config);
            for ($i = 0; $i < 3; $i++) {
                $this->assertCount(1, $db->find('t', ['v' => 'a']));
            }
            $held = Testing::get('staticFieldIndexCache');
            $this->assertArrayHasKey('body', $held[$path], 'the process holds the rows');
            $this->assertArrayNotHasKey($path . '#hot', array_filter($held));
            $this->assertSame([], CacheCoherence::check($lock));
            $global = $held[$path];
            $global['body'] = str_repeat("\0", strlen($global['body']));
            Testing::set('staticFieldIndexCache', [$path => $global] + $held);
            $this->assertFinding('the global index v.gfx in memory rules shard 0 out for "a", which its record 0 holds', CacheCoherence::check($lock));
        } finally {
            Testing::set('sapi', null);
        }
    }

    /** @test The spatial indexes: an R-tree (its file, the tree a process holds) and the boxes of the global index */
    public function aSpatialIndexThatMissesAPointIsFound(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['i' => $i, 'loc' => ['type' => 'Point', 'coordinates' => [20 + $i, 30 + $i]]];
        }, range(0, 7)));
        $this->assertTrue($db->createSpatialIndex('t', 'loc')['success']);
        $this->assertCount(8, $db->withinBBox('t', 'loc', 19.5, 29.5, 27.5, 37.5));
        $this->assertCount(2, $db->withinBBox('t', 'loc', 19.5, 29.5, 21.5, 31.5));
        $lock = $this->dbPath('t', 'lock');
        $rx = $this->dbPath('t', 'rx', 'loc', 0);
        $grx = $this->dbPath('t', 'grx', 'loc');
        $this->assertFileExists($rx);
        $this->assertFileExists($grx);
        $this->assertSame([], CacheCoherence::check($lock));

        // The tree this process holds of shard 0, without the entry of key 1; with an entry of a key that is no record
        $trees = Testing::get('staticSpatialIndexCache');
        $this->assertArrayHasKey($rx, $trees);
        $covered = $trees[$rx]['s'];
        $tree = $trees[$rx];
        foreach ($tree['nodes'] as $id => $node) {
            if ($node[0] === 0) {
                $tree['nodes'][$id][2] = array_values(array_filter($node[2], function ($entry) {
                    return $entry[0] !== 1;
                }));
            }
        }
        $this->assertNotSame($trees[$rx]['nodes'], $tree['nodes']);
        Testing::set('staticSpatialIndexCache', [$rx => $tree] + $trees);
        $this->assertFinding("the spatial index s0.loc.rx in memory (covers $covered bytes): the point of record 1 is missing", CacheCoherence::check($lock));
        $tree = $trees[$rx];
        $leaf = null;
        foreach ($tree['nodes'] as $id => $node) {
            $leaf = $node[0] === 0 ? $id : $leaf;
        }
        $entry = $tree['nodes'][$leaf][2][0];
        $entry[0] = 99;
        $tree['nodes'][$leaf][2][] = $entry;
        Testing::set('staticSpatialIndexCache', [$rx => $tree] + $trees);
        $this->assertFinding("the spatial index s0.loc.rx in memory (covers $covered bytes): holds key 99, which is no record with a geometry in the data", CacheCoherence::check($lock));
        Testing::set('staticSpatialIndexCache', $trees);
        $this->assertSame([], CacheCoherence::check($lock));

        // The same of the file
        $original = (string)file_get_contents($rx);
        [$header, $nodes] = Formats::readRTreeFile($rx);
        $without = $nodes;
        foreach ($without as $id => $node) {
            if ($node[0] === 0) {
                $without[$id][2] = array_values(array_filter($node[2], function ($entry) {
                    return $entry[0] !== 1;
                }));
            }
        }
        Formats::writeRTreeFile($rx, $header, $without);
        $this->assertFinding("s0.loc.rx (covers {$header['s']} bytes): the point of record 1 is missing", CacheCoherence::check($lock));
        $moved = $nodes;
        foreach ($moved as $id => $node) {
            foreach ($node[0] === 0 ? $node[2] : [] as $i => $entry) {
                if ($entry[0] === 1) {
                    $moved[$id][2][$i] = [1, $entry[1] + 5, $entry[2], $entry[3] + 5, $entry[4]];
                }
            }
        }
        Formats::writeRTreeFile($rx, $header, $moved);
        $this->assertFinding("s0.loc.rx (covers {$header['s']} bytes): the box of key 1 doesn't hold its point [21,31]", CacheCoherence::check($lock));
        // A file that doesn't fit its data is none: the engine builds the tree again (§6.5)
        Formats::writeRTreeFile($rx, ['h' => '00000000'] + $header, $without);
        $this->assertSame([], CacheCoherence::check($lock));
        file_put_contents($rx, $original);
        $this->assertSame([], CacheCoherence::check($lock));

        // The global index: a box that is too small, an entry that covers no line end; the file and the copy in memory
        $line = (string)strtok((string)file_get_contents($grx), "\n");
        $global = Formats::openHeaderLine($grx, $line);
        $write = function (array $header) use ($grx) {
            file_put_contents($grx, Formats::sealHeaderLine(json_encode($header)) . "\n");
        };
        $small = $global;
        $small['sh']['0']['b'] = [0, 0, 10, 10];
        $write($small);
        $this->assertFinding("loc.grx: the box of shard 0 doesn't hold the point [20,30] of its record 0 (trusted by its lock epoch", CacheCoherence::check($lock));
        $write(['le' => '00000000'] + $small);
        $this->assertFinding("loc.grx: the box of shard 0 doesn't hold the point [20,30] of its record 0 (its entry fits the data", CacheCoherence::check($lock));
        $beyond = $global;
        $beyond['sh']['0']['s'] += 1;
        $write($beyond);
        $this->assertFinding('loc.grx: the entry of shard 0 covers ' . $beyond['sh']['0']['s'] . ' bytes, which is no line end of the shard', CacheCoherence::check($lock));
        // Under another lock epoch such an entry fits nothing: the shard is searched
        $write(['le' => '00000000'] + $beyond);
        $this->assertSame([], CacheCoherence::check($lock));
        // A file that doesn't say its lock epoch vouches for the entries (`lv`; 4.0.0 wrote none): an entry counts
        // only when it fits its shard
        $this->assertSame(2, $global['lv']);
        $unstamped = array_diff_key($small, ['lv' => 1]);
        $write($unstamped);
        $this->assertFinding("loc.grx: the box of shard 0 doesn't hold the point [20,30] of its record 0 (its entry fits the data", CacheCoherence::check($lock));
        $unstamped['sh']['0']['e'] = '00000000';
        $write($unstamped);
        $this->assertSame([], CacheCoherence::check($lock), 'an entry of another file under an epoch that vouches for nothing');
        $write(['lv' => 2] + $unstamped);
        $this->assertFinding("loc.grx: the box of shard 0 doesn't hold the point [20,30] of its record 0 (trusted by its lock epoch", CacheCoherence::check($lock));
        file_put_contents($grx, $line . "\n");
        $this->assertSame([], CacheCoherence::check($lock));

        $held = Testing::get('staticGlobalSpatialIndexCache');
        $this->assertArrayHasKey($grx, $held);
        $wrong = $held[$grx];
        $wrong['sh'][0]['b'] = [0, 0, 10, 10];
        Testing::set('staticGlobalSpatialIndexCache', [$grx => $wrong] + $held);
        $this->assertFinding("the global index loc.grx in memory: the box of shard 0 doesn't hold the point [20,30] of its record 0", CacheCoherence::check($lock));
        Testing::set('staticGlobalSpatialIndexCache', $held);
        $this->assertSame([], CacheCoherence::check($lock));
    }

    /** @test A session that writes nothing keeps the key indexes the process held when it began */
    public function aSessionWithoutAWriteThatDropsAKeyIndexIsFound(): void
    {
        $db = $this->populated(['shardingEnabled' => false]);
        $this->assertSame(8, $db->count('t'));
        $path = $this->dbPath('t', 'kix');
        $dropped = null;
        // The hook of this test stands for an engine that drops its caches inside a session
        $session = function (string $at, string $dbname, string $lockPath, ?bool $ok) use (&$dropped, $path) {
            if ($at === 'end' && $dropped !== null) {
                $held = Testing::get('staticIndexCache');
                unset($held[$path]);
                Testing::set('staticIndexCache', $dropped ? $held : Testing::get('staticIndexCache'));
            }
            CacheCoherence::session($at, $dbname, $lockPath, $ok);
        };
        Testing::set('sessionHook', $session);

        $dropped = false; // nothing dropped: nothing found
        $this->assertSame(8, $db->count('t'));
        $this->assertSame([], CacheCoherence::take());

        $dropped = true; // a read
        $this->assertSame(8, $db->count('t'));
        $this->assertSame(['t [end]: a session that wrote nothing dropped the key index main.kix'], CacheCoherence::take());

        $dropped = false;
        $this->assertSame(8, $db->count('t')); // loaded again
        $this->assertSame([], CacheCoherence::take());
        $dropped = true;
        $refused = $db->update('t', [['v' => 'a'], ['inc' => ['v' => 1]]]); // a refusal before any write
        $this->assertSame(0, $refused['n']);
        $this->assertArrayHasKey('error', $refused);
        $this->assertSame(['t [end]: a session that wrote nothing dropped the key index main.kix'], CacheCoherence::take());

        $dropped = false;
        $this->assertSame(8, $db->count('t'));
        $this->assertSame([], CacheCoherence::take());
        $dropped = true;
        $this->assertSame(['n' => 1], $db->update('t', [['v' => 'a'], ['set' => ['n' => 9]]])); // a write: its own business
        $this->assertSame([], CacheCoherence::take());
    }

    /** @test A check reads: the files keep their bytes and times, the process holds what it held */
    public function aCheckChangesNothing(): void
    {
        foreach (self::layouts() as $layout => [$config]) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->populated($config);
            $this->assertCount(1, $db->find('t', ['v' => 'a']));
            $this->assertCount(1, $db->find('t', ['v' => 'b']));
            $lock = $this->dbPath('t', 'lock');
            $state = function (): array {
                clearstatcache();
                $files = [];
                foreach ($this->dbFiles('t') as $file) {
                    $path = $this->dbPath('t', 'home') . $file;
                    $files[$file] = [hash_file('sha256', $path), filemtime($path), fileinode($path)];
                }
                $held = [];
                foreach (['staticIndexCache', 'staticVerifiedIndexes', 'staticFieldIndexCache', 'staticMetaCache', 'staticGenerationFiles',
                          'staticDataSizes', 'staticDataEpochs', 'staticFileExistsCache', 'staticGlobalSkip', 'staticSegWrites', 'staticGenerations',
                          'secondaryChecked', 'tailCache', 'cacheTouch', 'cacheTick', 'metrics', 'lockRegistry', 'sessionCounter'] as $name) {
                    $held[$name] = Testing::get($name);
                }
                return [$files, $held];
            };
            $before = $state();
            $this->assertNotEmpty($before[1]['staticIndexCache'], $layout);
            $this->assertNotEmpty($before[1]['staticFieldIndexCache'], $layout);
            usleep(1100000); // a changed file would have another time
            $this->assertSame([], CacheCoherence::check($lock), $layout);
            $this->assertSame($before, $state(), $layout);
        }
    }

    /**
     * @test The state record: what the process parsed of the lock file's bytes and what a session holds of it are
     * what the bytes say; and a session that may recover neither begins nor ends well over a pending transaction
     */
    public function whatAProcessHoldsOfTheStateRecordIsChecked(): void
    {
        $db = $this->populated(['shardingEnabled' => false]);
        $lock = $this->dbPath('t', 'lock');
        $this->assertSame([], CacheCoherence::check($lock));
        $state = $this->lockState('t');
        $record = $state['gen'] . ':' . $state['epoch'];

        // The record the process keeps parsed, of these very bytes, with a flag the bytes don't have (and without one they have)
        $parsed = Testing::get('parsedLockStates');
        $this->assertSame($record, $parsed[$lock][1] ?? null, 'the process keeps the record it wrote last');
        $wrong = $parsed;
        $wrong[$lock][2]['m'] = true;
        Testing::set('parsedLockStates', $wrong);
        $this->assertFinding("the state record the process parsed of these very bytes says $record m, the bytes say $record", CacheCoherence::check($lock));
        Testing::set('parsedLockStates', $parsed);
        $this->assertSame([], CacheCoherence::check($lock));

        // A session whose flags are not the file's
        $this->assertSame([], CacheCoherence::check($lock, ['state' => $record, 'flags' => []]));
        $this->assertFinding('the session holds the flags [b] of its state record, the lock file has []', CacheCoherence::check($lock, ['state' => $record, 'flags' => ['b' => true]]));
        $this->assertFinding('the session holds the flags [m] of its state record, the lock file has []', CacheCoherence::check($lock, ['state' => $record, 'flags' => ['m' => true]]));

        // A pending transaction (§4.2.1: "m", and an open header of the record's epoch) at the hooks of a session
        \noneDB::clearStaticCache();
        $id = str_repeat('ab', 16);
        file_put_contents($lock, str_pad($record . ' m', 128) . Formats::transactionHeader($id, $state['epoch'], 1)
            . Formats::transactionFileLine($id, 'main', filesize($this->dbPath('t', 'data')), '00000000', 0) . "\n");
        CacheCoherence::take();
        CacheCoherence::session('begin', 't', $lock, null);
        $this->assertFinding('t [begin]: a transaction is pending in the lock file inside a session that has begun', CacheCoherence::take());
        CacheCoherence::session('end', 't', $lock, true);
        $this->assertFinding('t [end]: a transaction is pending in the lock file inside a session that ended well', CacheCoherence::take());
        CacheCoherence::session('end', 't', $lock, false);
        $this->assertSame([], CacheCoherence::take(), 'a session that failed may leave its undo to the next one');
        Testing::set('noWrites', 1);
        try {
            CacheCoherence::session('begin', 't', $lock, null);
            CacheCoherence::session('end', 't', $lock, true);
        } finally {
            Testing::set('noWrites', 0);
        }
        $this->assertSame([], CacheCoherence::take(), 'the read-only checks recover nothing');
        // A session over a pending transaction holds the epoch of the record: the record it would write carries the
        // epoch it holds, and "m" with a header of another epoch is maintenance (§4.2.1), which no session ends
        $pending = ['state' => $record, 'flags' => ['m' => true], 'epoch' => $state['epoch']];
        $this->assertSame([], CacheCoherence::check($lock, $pending));
        $this->assertSame([], CacheCoherence::check($lock, ['epoch' => false] + $pending), 'an epoch not parsed yet is the one of the state');
        $this->assertFinding(
            'the session holds the epoch 0f0f0f0f of its state record over a pending transaction, the lock file has ' . $state['epoch'],
            CacheCoherence::check($lock, ['epoch' => '0f0f0f0f'] + $pending)
        );
        // a header of another epoch is no pending transaction
        file_put_contents($lock, str_pad($record . ' m', 128) . Formats::transactionHeader($id, 'ffffffff', 1) . "\n");
        CacheCoherence::session('begin', 't', $lock, null);
        $this->assertSame([], CacheCoherence::take());
        $this->assertSame([], CacheCoherence::check($lock, ['epoch' => '0f0f0f0f'] + $pending), 'nothing is pending: no pair to keep');
        unset($db);
    }

    /** @test A database larger than the limit is left out and counted; one with a pending recovery is not compared */
    public function largeDatabasesAndPendingRecoveriesAreLeftOut(): void
    {
        $db = $this->populated(['shardingEnabled' => false]);
        $lock = $this->dbPath('t', 'lock');
        CacheCoherence::counts();
        CacheCoherence::enable(64); // 64 bytes: this database is larger
        $this->assertSame(8, $db->count('t'));
        [$checked, $skipped] = CacheCoherence::counts();
        $this->assertSame(0, $checked);
        $this->assertGreaterThan(0, $skipped);
        CacheCoherence::enable();

        \noneDB::clearStaticCache();
        $path = $this->dbPath('t', 'kix');
        $kix = Formats::readKeyIndexFile($path);
        Formats::writeKeyIndexFile($path, ['n' => 99] + $kix['header'], $kix['entries']);
        $this->assertNotSame([], CacheCoherence::check($lock));
        $state = $this->lockState('t');
        foreach (['c', 'd', 'm', 'g=1>2'] as $flag) {
            $this->writeLockState('t', $state['gen'] . ':' . $state['epoch'] . ' ' . $flag);
            $this->assertSame([], CacheCoherence::check($lock), $flag);
        }
    }
}
