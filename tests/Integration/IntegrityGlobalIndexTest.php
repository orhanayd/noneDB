<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * docs/API.md "checkIntegrity()", the global indexes of a sharded database (STORAGE_FORMAT.md §6.5, §6.5.2).
 *
 * A lookup skips a shard when the shard's entry in the global index is one it uses (the index was written under the
 * database's lock epoch, or the entry fits the shard's data), the entry's filter or box rules the value or the
 * area out, and the shard's lines after the entry don't hold it. So an entry that is used and rules out what a record
 * holds on a line the entry covers hides that record. `checkIntegrity()` reports it as an index mismatch of the
 * shard (`global field F`, `global spatial F`) and is not ok; `rebuildIndex()` repairs it.
 *
 * The wrong files are written with the test's own codecs (`Formats`); that a lookup really misses the record is
 * shown before each check.
 */
class IntegrityGlobalIndexTest extends RegressionTestCase
{
    private const CONFIG = ['shardingEnabled' => true, 'shardSize' => 10, 'cacheMemoryLimit' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutCacheCheck('puts global index files in place that rule out what their shards hold');
    }

    protected function tearDown(): void
    {
        Testing::set('sapi', null);
        parent::tearDown();
    }

    /**
     * 25 records in the shards 0, 1, 2: g is g0 … g6 by key, loc a point at (key, key / 10); a field index on g, a
     * spatial index on loc, every index file written
     */
    private function filled(array $config = self::CONFIG): \noneDB
    {
        $db = $this->db($config);
        $db->insert('t', array_map(function ($i) {
            return ['g' => 'g' . ($i % 7), 'loc' => ['type' => 'Point', 'coordinates' => [$i, $i / 10]]];
        }, range(0, 24)));
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $this->assertTrue($db->createSpatialIndex('t', 'loc')['success']);
        $this->assertCount(25, $db->withinBBox('t', 'loc', -1, -1, 30, 5));
        $this->assertCount(4, $db->find('t', ['g' => 'g3']));
        $this->assertFileExists($this->dbPath('t', 'gfx', 'g'));
        $this->assertFileExists($this->dbPath('t', 'grx', 'loc'));
        return $db;
    }

    /** A process that holds nothing and answers lookups from the files (a command line process makes an exact map) */
    private function cold(array $config = self::CONFIG): \noneDB
    {
        \noneDB::clearStaticCache();
        Testing::set('sapi', 'fpm-fcgi');
        return $this->db($config);
    }

    private function keys(array $records): array
    {
        $keys = array_column($records, 'key');
        sort($keys);
        return $keys;
    }

    /** The global field index with the filter of one shard replaced by that of other values */
    private function ruleOut(int $shard, array $valuesKept, ?callable $header = null): void
    {
        $gfx = $this->dbPath('t', 'gfx', 'g');
        [$head, $filters] = $this->readGlobalFieldFile($gfx);
        $filters[$shard] = Formats::shardFilter($valuesKept, $head['bits']);
        unset($head['crc']);
        $this->writeGlobalFieldFile($gfx, $header === null ? $head : $header($head), $filters);
    }

    private function grx(): array
    {
        $file = $this->dbPath('t', 'grx', 'loc');
        $header = Formats::openHeaderLine($file, (string)strtok((string)file_get_contents($file), "\n"));
        unset($header['crc']);
        return $header;
    }

    private function writeGrx(array $header): void
    {
        file_put_contents($this->dbPath('t', 'grx', 'loc'), Formats::sealHeaderLine(json_encode($header)) . "\n");
    }

    /** @test A database whose global indexes say what its shards hold is in order, also after writes */
    public function soundGlobalIndexesAreNoFinding(): void
    {
        $db = $this->filled();
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        // lines after the entries: a new value, a new place, a deleted record, a new shard
        $db = $this->cold();
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 12], ['set' => ['g' => 'new', 'loc' => ['type' => 'Point', 'coordinates' => [100, 50]]]]]));
        $this->assertSame(['n' => 1], $db->delete('t', ['key' => 13]));
        $this->assertSame(['n' => 6, 'keys' => [25, 26, 27, 28, 29, 30]], $db->insert('t', array_fill(0, 6, ['g' => 'more', 'loc' => ['type' => 'Point', 'coordinates' => [-50, -20]]])));
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        $db = $this->cold();
        $this->assertSame([12], $this->keys($db->find('t', ['g' => 'new'])));
        $this->assertSame([12], $this->keys($db->withinBBox('t', 'loc', 99, 49, 101, 51)));
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches'], 'after lookups that read the new lines');
        $this->assertTrue($report['ok']);
    }

    /**
     * @test A filter that rules its shard out for a value a record of the shard holds: the lookup misses the record,
     * the check names the shard and the first such record, `rebuildIndex()` repairs it
     */
    public function aFilterThatRulesOutAValueOfItsShardIsReported(): void
    {
        $this->filled();
        // shard 1 holds the keys 10 to 19: g3 (10, 17), g4 (11, 18), g5 (12, 19), g6 (13), g0 (14), g1, g2. Its filter
        // without g6 and g0: the record named is the one with the lowest key, 13 (not the first by its value)
        $this->ruleOut(1, ['g3', 'g4', 'g5', 'g1', 'g2']);
        $db = $this->cold();
        $this->assertSame([6, 20], $this->keys($db->find('t', ['g' => 'g6'])), 'precondition: the lookup trusts the filter and misses the key 13');
        $this->assertSame([0, 7, 21], $this->keys($db->find('t', ['g' => 'g0'])), 'and the key 14');
        $checker = $this->cold();
        $report = $checker->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 13']], $report['indexMismatches']);
        $this->assertFalse($report['ok']);
        $this->assertSame([], $report['badLines']);
        $this->assertSame(25, $report['records']);
        $summary = $checker->getMetrics('t')['database']['integrity'];
        $this->assertSame([false, 25, 1], [$summary['ok'], $summary['records'], $summary['issues']], 'an index mismatch like the others');

        $this->assertTrue($this->cold()->rebuildIndex('t')['success']);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        $this->assertSame([6, 13, 20], $this->keys($this->cold()->find('t', ['g' => 'g6'])));
        $this->assertSame([0, 7, 14, 21], $this->keys($this->cold()->find('t', ['g' => 'g0'])));
    }

    /** @test Every shard and field is looked at: the findings come shard by shard, a field index before a spatial one */
    public function everyShardAndIndexIsCompared(): void
    {
        $db = $this->filled();
        $this->assertTrue($db->createFieldIndex('t', 'loc.type')['success']);
        $this->assertCount(25, $db->find('t', ['loc.type' => 'Point']));
        $this->ruleOut(2, ['g0', 'g1', 'g2', 'g4', 'g5', 'g6']); // shard 2: the keys 20 to 24, g3 is key 24's
        $this->ruleOut(0, ['g1', 'g2', 'g3', 'g4', 'g5', 'g6']); // shard 0: g0 is of the keys 0 and 7
        $header = $this->grx();
        $q = $header['q'];
        $header['sh']['2']['b'] = [20 * $q, 2 * $q, 23 * $q, 3 * $q]; // without key 24 at (24, 2.4)
        $this->writeGrx($header);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([
            ['segment' => 0, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 0'],
            ['segment' => 2, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 24'],
            ['segment' => 2, 'index' => 'global spatial loc', 'detail' => 'its box leaves out the geometry of its record 24'],
        ], $report['indexMismatches']);
        $this->assertFalse($report['ok']);
    }

    /**
     * @test An entry the lookups don't use is no finding: one that doesn't fit its shard in an index that was not
     * written under the database's lock epoch. The same entry in an index of that epoch is used as it is, and found.
     */
    public function onlyEntriesTheLookupsUseAreCompared(): void
    {
        $this->filled();
        $epoch = $this->lockState('t')['epoch'];
        $other = $epoch === '00000000' ? '00000001' : '00000000';
        $wrong = function (string $le): callable {
            return function (array $head) use ($le): array {
                $head['le'] = $le;
                $head['sh'][1]['h'] = $head['sh'][1]['h'] === 'ffffffff' ? '00000000' : 'ffffffff'; // not the bytes before `s`
                return $head;
            };
        };
        $this->ruleOut(1, ['g4', 'g6', 'g0', 'g1', 'g2'], $wrong($other));
        $this->assertSame([3, 10, 17, 24], $this->keys($this->cold()->find('t', ['g' => 'g3'])), 'precondition: shard 1 is read, its entry does not fit');
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);

        $this->ruleOut(1, ['g4', 'g6', 'g0', 'g1', 'g2'], $wrong($epoch));
        $this->assertSame([3, 24], $this->keys($this->cold()->find('t', ['g' => 'g3'])), 'precondition: the index of this lock epoch is trusted entry by entry');
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 10']], $report['indexMismatches']);
        $this->assertFalse($report['ok']);
    }

    /**
     * @test What only lines after an entry hold, and what only deleted records held, is not asked of the filter: the
     * lookup reads those lines itself
     */
    public function whatNewerLinesAndDeletedRecordsHoldIsNotAsked(): void
    {
        $db = $this->db(self::CONFIG);
        $db->insert('t', array_map(function ($i) {
            return ['g' => $i === 10 ? 'gone' : 'g' . ($i % 7)];
        }, range(0, 24)));
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $this->assertSame([10], $this->keys($db->find('t', ['g' => 'gone'])));
        $db = $this->cold();
        $this->assertSame(['n' => 1], $db->delete('t', ['key' => 10]));
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 12], ['set' => ['g' => 'new']]]));
        // shard 1's filter with what its live records hold on the lines the entry covers: neither "gone" nor "new"
        $this->ruleOut(1, ['g4', 'g6', 'g0', 'g1', 'g2', 'g3', 'g5']);
        $db = $this->cold();
        $this->assertSame([12], $this->keys($db->find('t', ['g' => 'new'])), 'precondition: found by its line');
        $this->assertSame([], $db->find('t', ['g' => 'gone']));
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        // key 12's old value g5 is still that of key 19 on a covered line: a filter without it is a finding
        $this->ruleOut(1, ['g4', 'g6', 'g0', 'g1', 'g2', 'g3']);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 19']], $report['indexMismatches']);
    }

    /**
     * @test A lookup asks six rows of the filter for a value and skips the shard when one of them lacks the shard's
     * bit: one missing bit, whichever of the six, is a finding
     */
    public function oneMissingBitOfTheSixIsEnough(): void
    {
        $this->filled();
        $gfx = $this->dbPath('t', 'gfx', 'g');
        [$head, $filters] = $this->readGlobalFieldFile($gfx);
        unset($head['crc']);
        // shard 1 (the keys 10 to 19): the rows its values need, and a value whose six rows no other value needs
        $firstKey = ['g3' => 10, 'g4' => 11, 'g5' => 12, 'g6' => 13, 'g0' => 14, 'g1' => 15, 'g2' => 16];
        $needed = [];
        foreach ($firstKey as $value => $key) {
            foreach (Formats::filterProbes(Formats::bucketIdOf($value), $head['bits']) as $row) {
                $needed[$row] = ($needed[$row] ?? 0) + 1;
            }
        }
        $tried = 0;
        foreach ($firstKey as $value => $key) {
            $rows = Formats::filterProbes(Formats::bucketIdOf($value), $head['bits']);
            foreach ($rows as $n => $row) {
                if ($needed[$row] !== 1) {
                    continue; // a row another value of the shard needs too (or this one twice)
                }
                $wrong = $filters;
                $wrong[1][intdiv($row, 8)] = chr(ord($wrong[1][intdiv($row, 8)]) & ~(1 << ($row % 8)));
                $this->writeGlobalFieldFile($gfx, $head, $wrong);
                $this->assertNotContains($key, $this->keys($this->cold()->find('t', ['g' => $value])), "precondition: without row $row the lookup of $value skips shard 1");
                $this->assertSame(
                    [['segment' => 1, 'index' => 'global field g', 'detail' => "rules the shard out for the value of its record $key"]],
                    $this->cold()->checkIntegrity('t')['indexMismatches'],
                    "probe $n of $value"
                );
                $tried |= 1 << $n;
            }
        }
        $this->assertSame(63, $tried, 'each of the six probes was the missing one for some value');
        $this->writeGlobalFieldFile($gfx, $head, $filters);
        $this->assertSame([], $this->cold()->checkIntegrity('t')['indexMismatches']);
    }

    /**
     * @test Two values of a shard that need the same row of the filter, and that row without the shard's bit: both
     * are ruled out, and the record with the lowest key is named
     */
    public function twoValuesThatShareARowNameTheLowestRecord(): void
    {
        // The filters have 256 rows here (§6.5.2: a power of two of at least 32 for each value of the shard that
        // has most, which is shard 1 with eight). Two values that share one of their six rows, by the test's own probes
        $bits = 256;
        $pair = null;
        for ($a = 0; $a < 200 && $pair === null; $a++) {
            for ($b = $a + 1; $b < 200 && $pair === null; $b++) {
                $shared = array_intersect(Formats::filterProbes(Formats::bucketIdOf("c$a"), $bits), Formats::filterProbes(Formats::bucketIdOf("c$b"), $bits));
                if (count($shared) === 1) {
                    $pair = ["c$a", "c$b", (int)array_values($shared)[0]];
                }
            }
        }
        $this->assertNotNull($pair, 'two values that share a row');
        [$low, $high, $row] = $pair;
        $db = $this->db(self::CONFIG);
        // shard 1: the first of the pair is of the keys 12 and 17, the second of the key 15
        $db->insert('t', array_map(function ($i) use ($low, $high) {
            return ['g' => $i === 12 || $i === 17 ? $low : ($i === 15 ? $high : 'g' . ($i % 7))];
        }, range(0, 24)));
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $this->assertSame([15], $this->keys($db->find('t', ['g' => $high])));
        $gfx = $this->dbPath('t', 'gfx', 'g');
        [$head, $filters] = $this->readGlobalFieldFile($gfx);
        unset($head['crc']);
        $this->assertSame($bits, $head['bits'], 'precondition: the rows the pair was found for');
        $filters[1][intdiv($row, 8)] = chr(ord($filters[1][intdiv($row, 8)]) & ~(1 << ($row % 8)));
        $this->writeGlobalFieldFile($gfx, $head, $filters);
        $db = $this->cold();
        $this->assertSame([], $db->find('t', ['g' => $low]), 'precondition: neither value is found');
        $this->assertSame([], $db->find('t', ['g' => $high]));
        $this->assertSame(
            [['segment' => 1, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 12']],
            $this->cold()->checkIntegrity('t')['indexMismatches']
        );
    }

    /**
     * @test A file that is damaged, or no longer the one whose header was read, is not asked: a lookup would not
     * use it either (it reads the file again, or makes it again)
     */
    public function aFileThatIsDamagedOrWasReplacedIsNotAsked(): void
    {
        $this->filled();
        $gfx = $this->dbPath('t', 'gfx', 'g');
        $this->ruleOut(1, ['g4', 'g6', 'g0', 'g1', 'g2']);
        $this->assertCount(1, $this->cold()->checkIntegrity('t')['indexMismatches'], 'precondition: a finding');
        // as the check reads it: the header, then the rows of a shard's values, page by page
        $db = $this->cold();
        $this->assertSame([4, 11, 18], $this->keys($db->find('t', ['g' => 'g4'])));
        $global = Testing::call($db, 'globalFieldFile', 't', 'g');
        $index = Testing::service($db, 'globalFilterLacks');
        $covered = [Formats::bucketIdOf('g4') => 11, Formats::bucketIdOf('g5') => 12, Formats::bucketIdOf('g3') => 10];
        $verified = [];
        $this->assertSame(10, $index->globalFilterLacks($global, 1, $covered, $verified), 'the lowest key of the values that are ruled out');
        $this->assertSame([0 => true], $verified, 'the one page of this file was checked');
        $this->assertNull($index->globalFilterLacks($global, 1, [Formats::bucketIdOf('g4') => 11], $verified));
        $this->assertNull($index->globalFilterLacks($global, 0, [Formats::bucketIdOf('g0') => 0, Formats::bucketIdOf('g3') => 3], $verified), 'the filter of another shard');
        $this->assertNull($index->globalFilterLacks($global, 1, [], $verified), 'nothing to ask');
        // replaced since its header was read (every write has a new token): the same rows after a header of the same
        // length are another file all the same
        $length = strlen((string)strtok((string)file_get_contents($gfx), "\n"));
        do {
            $this->ruleOut(1, ['g4', 'g6', 'g0', 'g1', 'g2']);
        } while (strlen((string)strtok((string)file_get_contents($gfx), "\n")) !== $length);
        $verified = [];
        $this->assertNull($index->globalFilterLacks($global, 1, $covered, $verified));
        $this->assertSame([], $verified);
        // gone
        $bytes = (string)file_get_contents($gfx);
        unlink($gfx);
        $this->assertNull($index->globalFilterLacks($global, 1, $covered, $verified));
        // a page whose checksum doesn't match: the lookups make the file again, the check takes nothing from it
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 1);
        file_put_contents($gfx, $bytes);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        $this->assertSame([3, 10, 17, 24], $this->keys($this->cold()->find('t', ['g' => 'g3'])), 'and the lookup makes it again');
        $this->assertTrue($this->cold()->checkIntegrity('t')['ok']);
    }

    /**
     * @test A larger index (several pages of filter rows, more than eight shards): one value ruled out in one shard
     * is found, and nothing else
     */
    public function aValueIsFoundAmongManyPagesAndShards(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 300, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        for ($start = 0; $start < 3000; $start += 1000) {
            $db->insert('t', array_map(function ($i) {
                return ['g' => "v$i"];
            }, range($start, $start + 999)));
        }
        $this->assertTrue($db->createFieldIndex('t', 'g')['success']);
        $this->assertSame([2345], $this->keys($db->find('t', ['g' => 'v2345'])));
        $gfx = $this->dbPath('t', 'gfx', 'g');
        [$head, $filters] = $this->readGlobalFieldFile($gfx);
        $this->assertGreaterThan(8, $head['width'], 'precondition: more than a byte per row');
        $this->assertGreaterThan(4096, $head['bits'] * intdiv($head['width'], 8), 'precondition: several pages');
        $this->assertTrue($this->cold($config)->checkIntegrity('t')['ok']);
        // shard 9 (its bit is in the second byte of a row) holds the keys 2700 to 2999: its filter without v2945
        $values = [];
        for ($i = 2700; $i < 3000; $i++) {
            if ($i !== 2945) {
                $values[] = "v$i";
            }
        }
        $filters[9] = Formats::shardFilter($values, $head['bits']);
        unset($head['crc']);
        $this->writeGlobalFieldFile($gfx, $head, $filters);
        $this->assertSame([], $this->cold($config)->find('t', ['g' => 'v2945']), 'precondition: the lookup misses the record');
        $report = $this->cold($config)->checkIntegrity('t');
        $this->assertSame([['segment' => 9, 'index' => 'global field g', 'detail' => 'rules the shard out for the value of its record 2945']], $report['indexMismatches']);
        $this->assertFalse($report['ok']);
        // only the pages that hold a row of the values asked are read (and their checksums checked)
        $db = $this->cold($config);
        $this->assertSame([5], $this->keys($db->find('t', ['g' => 'v5'])));
        $global = Testing::call($db, 'globalFieldFile', 't', 'g');
        $index = Testing::service($db, 'globalFilterLacks');
        $per = Formats::globalPageRows($head['bits'], $head['width']);
        $pagesOf = function (array $values) use ($head, $per): array {
            $pages = [];
            foreach ($values as $value) {
                foreach (Formats::filterProbes(Formats::bucketIdOf($value), $head['bits']) as $row) {
                    $pages[intdiv($row, $per)] = true;
                }
            }
            ksort($pages);
            return $pages;
        };
        $this->assertGreaterThan(count($pagesOf(['v2945'])), intdiv($head['bits'], $per), 'precondition: not every page holds a row of one value');
        $verified = [];
        $this->assertSame(2945, $index->globalFilterLacks($global, 9, [Formats::bucketIdOf('v2945') => 2945], $verified));
        $this->assertSame($pagesOf(['v2945']), $verified);
        $verified = [];
        $this->assertNull($index->globalFilterLacks($global, 9, [Formats::bucketIdOf('v2800') => 2800, Formats::bucketIdOf('v2801') => 2801], $verified));
        $this->assertSame($pagesOf(['v2800', 'v2801']), $verified);
        $this->assertSame(2945, $index->globalFilterLacks($global, 9, [Formats::bucketIdOf('v2999') => 2999, Formats::bucketIdOf('v2945') => 2945, Formats::bucketIdOf('v2700') => 2700], $verified));
    }

    /**
     * @test A box that leaves out a geometry of its shard: the spatial lookup misses the record, the check names the
     * shard and the first such record, `rebuildIndex()` repairs it. A shard said to hold no geometry at all too.
     */
    public function aBoxThatLeavesOutAGeometryOfItsShardIsReported(): void
    {
        $this->filled();
        $header = $this->grx();
        $q = $header['q'];
        $own = $header['sh']['1']['b'];
        $this->assertSame([10 * $q, 1 * $q, 19 * $q, (int)ceil(1.9 * $q)], $own, 'precondition: the box of the keys 10 to 19 at (key, key / 10)');
        $header['sh']['1']['b'] = [10 * $q, 1 * $q, 14 * $q, 2 * $q]; // the keys 10 to 14
        $this->writeGrx($header);
        $this->assertSame([], $this->keys($this->cold()->withinBBox('t', 'loc', 15.5, 0, 19.5, 3)), 'precondition: the lookup skips shard 1 and misses the keys 16 to 19');
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global spatial loc', 'detail' => 'its box leaves out the geometry of its record 15']], $report['indexMismatches']);
        $this->assertFalse($report['ok']);

        $header['sh']['1']['b'] = null; // "no geometry in this shard"
        $this->writeGrx($header);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global spatial loc', 'detail' => 'its box leaves out the geometry of its record 10']], $report['indexMismatches']);

        // a box that holds more than the shard does is in order; one that is a hair short on one side is not
        $header['sh']['1']['b'] = [-180 * $q, -90 * $q, 180 * $q, 90 * $q];
        $this->writeGrx($header);
        $this->assertSame([], $this->cold()->checkIntegrity('t')['indexMismatches']);
        foreach ([[1, 0, 0, 0, 10], [0, 1, 0, 0, 10], [0, 0, -1, 0, 19], [0, 0, 0, -1, 19]] as [$west, $south, $east, $north, $key]) {
            $header['sh']['1']['b'] = [$own[0] + $west, $own[1] + $south, $own[2] + $east, $own[3] + $north];
            $this->writeGrx($header);
            $this->assertSame(
                [['segment' => 1, 'index' => 'global spatial loc', 'detail' => "its box leaves out the geometry of its record $key"]],
                $this->cold()->checkIntegrity('t')['indexMismatches'],
                json_encode([$west, $south, $east, $north])
            );
        }

        $this->assertTrue($this->cold()->rebuildIndex('t')['success']);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        $this->assertSame([16, 17, 18, 19], $this->keys($this->cold()->withinBBox('t', 'loc', 15.5, 0, 19.5, 3)));
    }

    /**
     * @test A box is compared like a filter: only an entry the lookups use (a file without the stamp `lv` 2, as
     * 4.0.0 wrote them, is used entry by entry whatever its lock epoch says), only geometries on lines it covers
     */
    public function onlyBoxesTheLookupsUseAreCompared(): void
    {
        $this->filled();
        $header = $this->grx();
        $q = $header['q'];
        $short = [10 * $q, 1 * $q, 14 * $q, 2 * $q];
        // without the stamp, and an entry that does not fit its shard: not used
        $unstamped = $header;
        unset($unstamped['lv']);
        $unstamped['sh']['1']['b'] = $short;
        $unstamped['sh']['1']['h'] = $unstamped['sh']['1']['h'] === 'ffffffff' ? '00000000' : 'ffffffff';
        $this->writeGrx($unstamped);
        $this->assertSame([16, 17, 18, 19], $this->keys($this->cold()->withinBBox('t', 'loc', 15.5, 0, 19.5, 3)), 'precondition: shard 1 is read');
        // (that lookup wrote the file again with what fits: put it back for the check)
        $this->writeGrx($unstamped);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
        // without the stamp, the entry fits: used, and found
        $unstamped['sh']['1']['h'] = $header['sh']['1']['h'];
        $this->writeGrx($unstamped);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global spatial loc', 'detail' => 'its box leaves out the geometry of its record 15']], $report['indexMismatches']);
        // with the stamp and of this lock epoch: every entry is used, also one that does not fit its shard
        $stamped = $header;
        $stamped['sh']['1']['b'] = $short;
        $stamped['sh']['1']['h'] = $unstamped['sh']['1']['h'] === 'ffffffff' ? '00000000' : 'ffffffff';
        $this->writeGrx($stamped);
        $this->assertSame([], $this->keys($this->cold()->withinBBox('t', 'loc', 15.5, 0, 19.5, 3)), 'precondition: shard 1 is skipped');
        $this->writeGrx($stamped);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([['segment' => 1, 'index' => 'global spatial loc', 'detail' => 'its box leaves out the geometry of its record 15']], $report['indexMismatches']);
        // a geometry on a line after the entry is not asked of the box
        $this->writeGrx($header);
        $db = $this->cold();
        $this->assertSame(['n' => 1], $db->update('t', [['key' => 12], ['set' => ['loc' => ['type' => 'Point', 'coordinates' => [100, 50]]]]]));
        $this->writeGrx($header);
        $this->assertSame([12], $this->keys($this->cold()->withinBBox('t', 'loc', 99, 49, 101, 51)), 'precondition: found by its line');
        $this->writeGrx($header);
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches']);
        $this->assertTrue($report['ok']);
    }

    /** @test The check writes nothing and builds nothing: a wrong file is as it was after it, and so is a missing one */
    public function theCheckLeavesTheFilesAsTheyAre(): void
    {
        $this->filled();
        $this->ruleOut(1, ['g4']);
        $header = $this->grx();
        unset($header['lv']);
        $this->writeGrx($header);
        $files = function (): array {
            $state = [];
            foreach ($this->dbFiles('t') as $file) {
                $state[$file] = sha1_file($this->dbPath('t', 'home') . $file);
            }
            return $state;
        };
        $before = $files();
        $this->assertFalse($this->cold()->checkIntegrity('t')['ok']);
        $this->assertSame($before, $files());
        unlink($this->dbPath('t', 'gfx', 'g'));
        unlink($this->dbPath('t', 'grx', 'loc'));
        $before = $files();
        $report = $this->cold()->checkIntegrity('t');
        $this->assertSame([], $report['indexMismatches'], 'a global index that is not there is made when it is used');
        $this->assertTrue($report['ok']);
        $this->assertSame($before, $files());
    }
}
