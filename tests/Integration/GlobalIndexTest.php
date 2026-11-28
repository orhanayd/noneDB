<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;

/**
 * Global field and spatial indexes: checkpoints of each shard's values or box, updated
 * when the shard's own index is checkpointed, never per write; a shard is skipped only when its entry fits
 * the shard and neither the entry nor the shard's newer lines can hold a match.
 */
class GlobalIndexTest extends RegressionTestCase
{
    private function stat(string $name): int
    {
        $property = new \noneDB\Tests\InternalValue($name);
        return $property->getValue();
    }

    private function globalFile(string $name, string $kind, string $field): string
    {
        return $this->dbPath($name, $kind, $field);
    }

    private function db5(array $extra = []): \noneDB
    {
        return $this->db(['shardSize' => 50] + $extra);
    }

    private function fill(\noneDB $db, string $name): void
    {
        $db->createFieldIndex($name, 'u');
        $db->createFieldIndex($name, 'g');
        $db->createSpatialIndex($name, 'loc');
        $db->insert($name, array_map(function ($n) {
            // shard i holds longitudes 10 * i .. 10 * i + 4
            return ['u' => 'u' . $n, 'g' => 'g' . intdiv($n, 50), 'loc' => ['type' => 'Point', 'coordinates' => [10 * intdiv($n, 50) + ($n % 5), 1]]];
        }, range(0, 199)));
    }

    /** @test */
    public function uniqueInsertsDontRewriteTheGlobalIndex(): void
    {
        $db = $this->db5();
        $this->fill($db, 'gu');
        clearstatcache();
        $gfx = file_get_contents($this->globalFile('gu', 'gfx', 'u'));
        $grx = file_get_contents($this->globalFile('gu', 'grx', 'loc'));
        for ($i = 0; $i < 10; $i++) {
            $db->insert('gu', ['u' => 'new' . $i, 'g' => 'g3', 'loc' => ['type' => 'Point', 'coordinates' => [35, 1]]]);
        }
        clearstatcache();
        $this->assertSame($gfx, file_get_contents($this->globalFile('gu', 'gfx', 'u')), 'an insert never rewrites it');
        $this->assertSame($grx, file_get_contents($this->globalFile('gu', 'grx', 'loc')));
        foreach ([true, false] as $warm) {
            if (!$warm) {
                \noneDB::clearStaticCache();
                $db = $this->db5();
            }
            $this->assertSame([200], array_column($db->find('gu', ['u' => 'new0']), 'key'), 'a newer line of a shard is found');
            $this->assertSame([7], array_column($db->find('gu', ['u' => 'u7']), 'key'));
            $this->assertSame([], $db->find('gu', ['u' => 'none']));
            $this->assertCount(10, $db->withinBBox('gu', 'loc', 34.5, 0, 36, 2));
            $inBox = array_column($db->withinBBox('gu', 'loc', 34.5, 0, 36, 2), 'key');
            sort($inBox);
            $this->assertSame(range(200, 209), $inBox, 'exactly the ten new points at (35, 1)');
        }
    }

    /** @test */
    public function shardsThatCantHoldTheValueAreSkipped(): void
    {
        $db = $this->db5();
        $this->fill($db, 'gs');
        \noneDB::clearStaticCache();
        $db = $this->db5();
        $db->find('gs', ['u' => 'u0']); // warm up: indexes, entries checked once
        $before = $this->stat('segmentReads');
        $this->assertSame([123], array_column($db->find('gs', ['u' => 'u123']), 'key'));
        $this->assertSame(1, $this->stat('segmentReads') - $before, 'only the shard that holds it');
        $before = $this->stat('segmentReads');
        $this->assertSame([], $db->find('gs', ['u' => 'missing']));
        $this->assertSame(0, $this->stat('segmentReads') - $before, 'no shard holds it');
        $before = $this->stat('segmentReads');
        $this->assertCount(50, $db->withinBBox('gs', 'loc', 20, 0, 24, 2));
        $this->assertSame(1, $this->stat('segmentReads') - $before, 'one shard box overlaps');
    }

    /** @test */
    public function missingOrBrokenEntriesNeverSkip(): void
    {
        $db = $this->db5();
        $this->fill($db, 'gm');
        $file = $this->globalFile('gm', 'gfx', 'u');
        $content = file_get_contents($file);
        $newline = strpos($content, "\n");
        $header = json_decode(substr($content, 0, $newline), true);
        // An entry of shard 2 missing: shard 2 is searched
        unset($header['sh']['2']);
        file_put_contents($file, json_encode($header) . substr($content, $newline));
        // The value moved into shard 2 behind the index's back: only the data knows
        $db->update('gm', [['u' => 'u120'], ['set' => ['u' => 'u5']]]);
        \noneDB::clearStaticCache();
        $db = $this->db5();
        $this->assertSame([5, 120], array_column($db->find('gm', ['u' => 'u5']), 'key'));
        // A broken file: ignored and built again
        file_put_contents($file, 'garbage');
        \noneDB::clearStaticCache();
        $db = $this->db5();
        $this->assertSame([5, 120], array_column($db->find('gm', ['u' => 'u5']), 'key'));
        $this->assertSame([199], array_column($db->find('gm', ['u' => 'u199']), 'key'));
        // A spatial entry with a box that misses its shard's points (stale): the shard's own index decides
        $gfile = $this->globalFile('gm', 'grx', 'loc');
        $line = json_decode(trim(file_get_contents($gfile)), true);
        $line['sh']['1']['e'] = 'deadbeef';
        $line['le'] = null;
        $line['sh']['1']['b'] = [0, 0, 1, 1];
        file_put_contents($gfile, json_encode($line) . "\n");
        \noneDB::clearStaticCache();
        $this->assertCount(50, $this->db5()->withinBBox('gm', 'loc', 10, 0, 14, 2));
        $keys = array_column($this->db5()->withinBBox('gm', 'loc', 10, 0, 14, 2), 'key');
        sort($keys);
        $this->assertSame(range(50, 99), $keys, "shard 1's points (longitudes 10..14)");
    }

    /** @test */
    public function lookupsFollowWritesMadeAfterTheShardListWasWorkedOut(): void
    {
        // A lookup works out once which shards it must check besides the value's holders; later writes of
        // this process (an existing shard, a new shard) and of another process must still be seen
        $db = $this->db5();
        $db->createFieldIndex('gl', 'u');
        $db->insert('gl', array_map(function ($n) {
            return ['u' => 'u' . $n];
        }, range(0, 149)));
        $keys = function () use (&$db) {
            return array_column($db->find('gl', ['u' => 'x']), 'key');
        };
        $this->assertSame([], $keys());
        $db->update('gl', [['u' => 'u120'], ['set' => ['u' => 'x']]]); // shard 2: a newer line
        $this->assertSame([120], $keys());
        $db->insert('gl', ['u' => 'x']); // key 150: new shard 3
        $this->assertSame([120, 150], $keys());
        $this->assertSame('', $this->runChild('$db = ' . $this->childDb(['shardSize' => 50]) . ';
            $db->update("gl", [["u" => "u7"], ["set" => ["u" => "x"]]]);'));
        $this->assertSame([7, 120, 150], $keys(), 'another process wrote shard 0');
        $this->assertSame([], array_column($db->find('gl', ['u' => 'u7']), 'key'));
        \noneDB::disableStaticCache();
        try {
            $a = $this->db5();
            $b = $this->db5();
            $this->assertSame([7, 120, 150], array_column($a->find('gl', ['u' => 'x']), 'key'));
            $b->update('gl', [['u' => 'u60'], ['set' => ['u' => 'x']]]); // another instance, own caches
            $this->assertSame([7, 60, 120, 150], array_column($a->find('gl', ['u' => 'x']), 'key'));
        } finally {
            \noneDB::enableStaticCache();
        }
    }

    /** @test */
    public function rewritingTheGlobalIndexAfterACompactionDropsStaleEntries(): void
    {
        // Compaction replaces shards 0 and 1 (new lock epoch). Then a lookup on two fields builds only a
        // new shard's index of "g" and rewrites g's global index under the new epoch: the old entries of
        // shards 0 and 1 ("g0" / "g1"; the shards now hold "mv", same length, so no tail) must not ride
        // along as if they had been checked under it
        $db = $this->db5();
        $db->createFieldIndex('gr', 'g');
        $db->createFieldIndex('gr', 'h');
        $db->insert('gr', array_map(function ($n) {
            return ['g' => 'g' . intdiv($n, 50), 'h' => 'h' . intdiv($n, 50)];
        }, range(0, 149)));
        foreach ([0, 1] as $shard) {
            $db->update('gr', [['g' => 'g' . $shard], ['set' => ['g' => 'mv']]]); // compacted afterwards
        }
        $this->assertSame([], $db->find('gr', ['h' => 'h9']), "h's global index checked again under the new epoch");
        $db->insert('gr', ['g' => 'g3', 'h' => 'h3']); // shard 3
        $this->assertSame([150], array_column($db->find('gr', ['h' => 'h3', 'g' => 'g3']), 'key'), "only shard 3's index of g is built");
        foreach ([true, false] as $warm) {
            if (!$warm) {
                \noneDB::clearStaticCache();
                $db = $this->db5();
            }
            $this->assertCount(100, $db->find('gr', ['g' => 'mv']), 'warm ' . var_export($warm, true));
            $this->assertSame([], $db->find('gr', ['g' => 'g0']));
        }
        $this->assertTrue($db->checkIntegrity('gr')['ok']);
    }

    /** @test */
    public function aCompactedShardIsNotJudgedByItsOldEntry(): void
    {
        $db = $this->db5();
        $this->fill($db, 'gc');
        for ($n = 50; $n < 70; $n++) {
            $db->update('gc', [['u' => 'u' . $n], ['set' => ['u' => 'late' . $n]]]);
        }
        $db->compact('gc'); // new data files, new epochs: the global entries no longer describe them
        \noneDB::clearStaticCache();
        $db = $this->db5();
        $this->assertSame([], $db->find('gc', ['u' => 'u55']));
        $this->assertSame([55], array_column($db->find('gc', ['u' => 'late55']), 'key'));
        $this->assertCount(50, $db->withinBBox('gc', 'loc', 10, 0, 14, 2));
        $keys = array_column($db->withinBBox('gc', 'loc', 10, 0, 14, 2), 'key');
        sort($keys);
        $this->assertSame(range(50, 99), $keys);
        $this->assertTrue($db->checkIntegrity('gc')['ok']);
    }
    /**
     * @test
     * A compaction that also removes an emptied shard writes the global spatial index again without that shard's
     * entry, under the new lock epoch. The entries of the shards the same compaction replaced describe files that
     * are gone: they must not be vouched for by the new stamp. A record that moved before the compaction is found
     * where it is, and nowhere else.
     */
    public function removingAnEmptiedShardDoesNotVouchForTheEntriesOfCompactedShards(): void
    {
        $db = $this->db5();
        $this->fill($db, 'ge'); // shard i: longitudes 10 i … 10 i + 4, latitude 1
        $this->assertCount(50, $db->withinBBox('ge', 'loc', -0.5, 0, 4.5, 2)); // every spatial index file exists
        $grx = $this->globalFile('ge', 'grx', 'loc');
        $this->assertFileExists($grx);
        $this->assertSame(['0', '1', '2', '3'], array_map('strval', array_keys(json_decode(strtok((string)file_get_contents($grx), "\n"), true)['sh'])));

        // A record of shard 0 moves far away: a line after the bytes shard 0's entry covers
        $this->assertSame(['n' => 1], $db->update('ge', [['u' => 'u7'], ['set' => ['loc' => ['type' => 'Point', 'coordinates' => [77, 1]]]]]));
        // Shard 1 loses every record
        $this->assertSame(['n' => 50], $db->delete('ge', ['g' => 'g1']));
        $this->assertTrue($db->compact('ge')['success']); // shard 0 is written again, shard 1 goes
        $this->assertSame(['0', '2', '3'], array_map('strval', array_column(json_decode((string)file_get_contents($this->dbPath('ge', 'shards')), true)['shards'], 'id')));
        clearstatcache();
        $this->assertArrayNotHasKey('1', is_file($grx) ? json_decode(strtok((string)file_get_contents($grx), "\n"), true)['sh'] : [], 'the global file names no shard that is gone');

        foreach (['the process that compacted', 'another process'] as $who) {
            $moved = $db->withinBBox('ge', 'loc', 76.5, 0, 77.5, 2);
            $this->assertSame([7], array_column($moved, 'key'), "$who: the record where it is");
            $this->assertSame([77, 1], $moved[0]['loc']['coordinates'], $who);
            $keys = array_column($db->withinBBox('ge', 'loc', -0.5, 0, 4.5, 2), 'key');
            sort($keys);
            $this->assertSame(array_values(array_diff(range(0, 49), [7])), $keys, "$who: and not where it was");
            $this->assertSame([], $db->withinBBox('ge', 'loc', 9.5, 0, 14.5, 2), "$who: the emptied shard");
            $this->assertCount(50, $db->withinBBox('ge', 'loc', 19.5, 0, 24.5, 2), $who);
            \noneDB::clearStaticCache();
            $db = $this->db5();
        }
        $this->assertTrue($db->checkIntegrity('ge')['ok']);
    }
    /**
     * @test A dropped spatial index leaves nothing behind: no file, and nothing of it in the caches of the process
     * that dropped it (a tree or a global index held there would be of files that are gone)
     */
    public function aDroppedSpatialIndexLeavesNothingInTheProcess(): void
    {
        $db = $this->db5(['cacheMemoryLimit' => 0]); // room for its caches whatever the runner holds
        $this->fill($db, 'gd');
        $this->assertCount(50, $db->withinBBox('gd', 'loc', -0.5, 0, 4.5, 2));
        $this->assertCount(50, $db->withinBBox('gd', 'loc', 9.5, 0, 14.5, 2));
        $spatial = dirname($this->globalFile('gd', 'grx', 'loc')) . '/';
        $held = function () use ($spatial) {
            $paths = array_merge(array_keys(\noneDB\Tests\Support\Testing::get('staticSpatialIndexCache')), array_keys(\noneDB\Tests\Support\Testing::get('staticGlobalSpatialIndexCache')));
            return array_values(array_filter($paths, function ($path) use ($spatial) {
                return strncmp((string)$path, $spatial, strlen($spatial)) === 0;
            }));
        };
        $this->assertContains($this->globalFile('gd', 'grx', 'loc'), $held(), 'the process holds the global index');
        $this->assertNotSame([], glob($spatial . '*'));
        $this->assertSame(['success' => true, 'error' => null], $db->dropSpatialIndex('gd', 'loc'));
        $this->assertSame([], glob($spatial . '*'), 'no file');
        $this->assertSame([], $held(), 'nothing in the caches');
    }

    /**
     * @test The epoch of a segment is what tells an entry of the file before a compaction from the file after it:
     * the compacted file may be as long as the old one and end in the same bytes while a record in it says something
     * else. The process that compacts learns the new epoch with the checkpoint it writes. When that checkpoint can't
     * be written (a full disk: checkpoints are best effort), it must not go on with the epoch it remembers: the
     * entry of the old file would fit the new one, and a lookup would rule the shard out by its filter.
     */
    public function aCompactionWhoseCheckpointIsNotWrittenLeavesNoOldEntryBelieved(): void
    {
        $db = $this->db5();
        $db->createFieldIndex('gk', 'u');
        $db->insert('gk', array_map(function ($n) {
            return ['u' => sprintf('u%03d', $n), 'pad' => str_repeat('p', 30)];
        }, range(0, 99))); // shards 0 and 1
        // Compacted once and indexed again: this process knows the epoch of every shard from the checkpoints it
        // wrote, and the global index holds an entry of each shard's file as it is
        $this->assertTrue($db->compact('gk')['success']);
        $this->assertTrue($db->rebuildFieldIndex('gk', 'u')['success']);
        $this->assertSame([5], array_column($db->find('gk', ['u' => 'u005']), 'key'));
        $shard = $this->dbPath('gk', 'data', 0);
        clearstatcache();
        $length = filesize($shard);
        $end = substr((string)file_get_contents($shard), -256);
        $global = \noneDB\Tests\Support\Formats::openHeaderLine($this->globalFile('gk', 'gfx', 'u'), (string)strtok((string)file_get_contents($this->globalFile('gk', 'gfx', 'u')), "\n"));
        $this->assertSame($length, $global['sh'][0]['s'] ?? $global['sh']['0']['s'], 'the entry of shard 0 covers the whole file');

        // The record of key 5 gets another value of the same length: its old line early in shard 0, the new one last
        $this->assertSame(['n' => 1], $db->update('gk', [['u' => 'u005'], ['set' => ['u' => 'w005']]]));
        $this->assertSame([5], array_column($db->find('gk', ['u' => 'w005']), 'key'));
        // The compaction can write the data files, and no checkpoint
        \noneDB\Tests\Support\Testing::set('writeFn', function ($fp, $bytes, $path) {
            return substr($path, -4) === '.kix' ? false : fwrite($fp, $bytes);
        });
        try {
            $this->assertTrue($db->compact('gk')['success']);
        } finally {
            \noneDB\Tests\Support\Testing::set('writeFn', null);
        }
        clearstatcache();
        $this->assertFileDoesNotExist($this->dbPath('gk', 'kix', 0), 'no checkpoint was written');
        $this->assertSame($length, filesize($shard), 'the compacted file is as long as the one the entry was made of');
        $this->assertSame($end, substr((string)file_get_contents($shard), -256), 'and ends in the same bytes');

        foreach (['the process that compacted', 'a later process'] as $who) {
            $this->assertSame([5], array_column($db->find('gk', ['u' => 'w005']), 'key'), $who);
            $this->assertSame([], $db->find('gk', ['u' => 'u005']), $who);
            $this->assertSame([77], array_column($db->find('gk', ['u' => 'u077']), 'key'), $who);
            \noneDB::clearStaticCache();
            $db = $this->db5();
        }
        $this->assertTrue($db->checkIntegrity('gk')['ok']);
    }

    /** The header of a global spatial index file, and a writer of one (the test's own codec) */
    private function grxHeader(string $name): array
    {
        $file = $this->globalFile($name, 'grx', 'loc');
        return \noneDB\Tests\Support\Formats::openHeaderLine($file, (string)strtok((string)file_get_contents($file), "\n"));
    }

    private function writeGrx(string $name, array $header): void
    {
        unset($header['crc']);
        file_put_contents($this->globalFile($name, 'grx', 'loc'), \noneDB\Tests\Support\Formats::sealHeaderLine(json_encode($header)) . "\n");
    }

    /**
     * @test STORAGE_FORMAT.md §6.5: a global spatial index says with `lv` 2 that its lock epoch vouches for every
     * entry. 4.0.0 wrote none, and its compaction could keep the entries of shards it had just replaced under the new
     * epoch: a file without it is used entry by entry whatever its `le` says, and written again with the stamp once
     * its entries were checked (what fits is kept).
     */
    public function aGlobalSpatialIndexWithoutItsStampIsUsedEntryByEntry(): void
    {
        $db = $this->db5();
        $this->fill($db, 'gs');
        $db->insert('gj', ['u' => 'u60', 't' => 1]);
        $this->assertCount(50, $db->withinBBox('gs', 'loc', -0.5, 0, 4.5, 2)); // every spatial index file exists
        $own = $this->grxHeader('gs');
        $this->assertSame(2, $own['lv'], 'this engine vouches for what it writes');
        $this->assertSame($this->lockState('gs')['epoch'], $own['le']);
        $this->assertSame([0, 1, 2, 3], array_keys($own['sh']));

        // As a compaction of 4.0.0 could leave it: no `lv`, the lock epoch in use, and for shard 1 the entry of a file
        // that is gone (another epoch, a box none of its points is in)
        $left = array_diff_key($own, ['lv' => 1]);
        $left['sh'][1]['e'] = 'deadbeef';
        $left['sh'][1]['b'] = [0, 0, 1, 1];
        $this->writeGrx('gs', $left);
        $planted = file_get_contents($this->globalFile('gs', 'grx', 'loc'));
        \noneDB::clearStaticCache();
        $db = $this->db5();
        // A query under a snapshot (a join) uses the entries one by one and writes nothing; a check doesn't read the
        // global index at all
        $this->assertTrue($db->checkIntegrity('gs')['ok']);
        $joined = $db->query('gs')->withinBBox('loc', 9.5, 0, 14.5, 2)->join('gj', 'u', 'u')->get();
        $keys = array_column($joined, 'key');
        sort($keys);
        $this->assertSame(range(50, 99), $keys, 'under a snapshot');
        $this->assertSame([60], array_values(array_filter(array_map(function ($record) {
            return $record['gj'] === null ? null : $record['key'];
        }, $joined), 'is_int')));
        clearstatcache();
        $this->assertSame($planted, file_get_contents($this->globalFile('gs', 'grx', 'loc')), 'neither wrote the file');
        // The first usual query checks every entry and writes the file again, with the stamp
        $keys = array_column($db->withinBBox('gs', 'loc', 9.5, 0, 14.5, 2), 'key');
        sort($keys);
        $this->assertSame(range(50, 99), $keys, "shard 1's records: its entry is not believed");
        $this->assertCount(50, $db->withinBBox('gs', 'loc', 19.5, 0, 24.5, 2));

        $again = $this->grxHeader('gs');
        $this->assertSame(2, $again['lv'], 'checked, and written again with the stamp');
        $this->assertSame($this->lockState('gs')['epoch'], $again['le']);
        $this->assertSame([0 => $own['sh'][0], 2 => $own['sh'][2], 3 => $own['sh'][3]], $again['sh'], 'what fits is kept, what does not is gone');
        \noneDB::clearStaticCache();
        $keys = array_column($this->db5()->withinBBox('gs', 'loc', 9.5, 0, 14.5, 2), 'key');
        sort($keys);
        $this->assertSame(range(50, 99), $keys, 'a later process');
        $this->assertTrue($this->db5()->checkIntegrity('gs')['ok']);
    }

    /**
     * @test ... and no call that writes nothing writes it again: checkIntegrity() and getMetrics()
     * (docs/OPERATIONS.md), explain() (docs/QUERY.md: "without reading records or building anything") and backup()
     * (docs/BACKUP_RESTORE.md: nothing of the database is written) leave a file without the stamp as it is, whether
     * the process meets it for the first time or has read it under a snapshot before. The first usual query writes
     * it, as above.
     */
    public function aCallThatWritesNothingLeavesAGlobalSpatialIndexWithoutItsStampAsItIs(): void
    {
        $db = $this->db5();
        $this->fill($db, 'gs');
        $db->insert('gj', ['u' => 'u60', 't' => 1]);
        $this->assertCount(50, $db->withinBBox('gs', 'loc', -0.5, 0, 4.5, 2)); // every spatial index file exists
        $own = $this->grxHeader('gs');
        $this->assertSame(2, $own['lv']);
        $this->writeGrx('gs', array_diff_key($own, ['lv' => 1])); // as 4.0.0 wrote it
        $file = $this->globalFile('gs', 'grx', 'loc');
        $planted = file_get_contents($file);
        $backups = [];
        $quiet = function (\noneDB $db) use (&$backups): void {
            $this->assertTrue($db->checkIntegrity('gs')['ok']);
            $this->assertSame(200, $db->getMetrics('gs')['database']['records']);
            $db->getMetrics();
            foreach ([
                $db->query('gs')->withinBBox('loc', 9.5, 0, 14.5, 2),
                $db->query('gs')->withinDistance('loc', 12.0, 1.0, 500000.0),
                $db->query('gs')->nearest('loc', 12.0, 1.0, 3),
                $db->query('gs')->where(['g' => 'g1'])->withinBBox('loc', 9.5, 0, 14.5, 2),
            ] as $query) {
                $this->assertSame('gs', $query->explain()['db']);
            }
            $dir = $backups[] = sys_get_temp_dir() . '/nonedb_grx_backup_' . bin2hex(random_bytes(6));
            $this->assertSame(200, $db->backup('gs', $dir)['records']);
        };
        try {
            foreach (['a process that holds nothing', 'a process that has read the file under a snapshot'] as $who) {
                \noneDB::clearStaticCache();
                $db = $this->db5();
                if ($who !== 'a process that holds nothing') {
                    $this->assertCount(50, $db->query('gs')->withinBBox('loc', 9.5, 0, 14.5, 2)->join('gj', 'u', 'u')->get());
                }
                $quiet($db);
                clearstatcache();
                $this->assertSame($planted, file_get_contents($file), $who);
            }
        } finally {
            foreach ($backups as $dir) {
                if (is_dir($dir)) {
                    $this->removeDirectoryTree($dir);
                }
            }
        }
        $this->assertCount(50, $db->withinBBox('gs', 'loc', 9.5, 0, 14.5, 2));
        $this->assertSame(2, $this->grxHeader('gs')['lv'], 'the first usual query wrote it again, with the stamp');
    }

    /**
     * @test The other side of the same rule: a file with `lv` 2 and the lock epoch in use is taken at its word,
     * without a look at the shards (that is what makes a lookup O(holders), not O(shards)). The file planted here
     * lies about shard 1, so the answer misses its records: the proof that no shard was looked at.
     */
    public function aStampedGlobalSpatialIndexIsTakenAtItsWord(): void
    {
        $this->withoutCacheCheck('writes a global spatial index of its own that rules a shard out wrongly, to see that a stamped file is not checked again');
        $db = $this->db5();
        $this->fill($db, 'gw');
        $this->assertCount(50, $db->withinBBox('gw', 'loc', 9.5, 0, 14.5, 2));
        $lie = $this->grxHeader('gw');
        $lie['sh'][1]['e'] = 'deadbeef';
        $lie['sh'][1]['b'] = [0, 0, 1, 1];
        $this->writeGrx('gw', $lie);
        \noneDB::clearStaticCache();
        $this->assertSame([], $this->db5()->withinBBox('gw', 'loc', 9.5, 0, 14.5, 2), 'the stamp is believed');
        // under another lock epoch the same file vouches for nothing
        $this->writeGrx('gw', ['le' => '00000000'] + $lie);
        \noneDB::clearStaticCache();
        $this->assertCount(50, $this->db5()->withinBBox('gw', 'loc', 9.5, 0, 14.5, 2));
    }
}
