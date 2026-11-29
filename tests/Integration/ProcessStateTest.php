<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\CacheCoherence;
use noneDB\Tests\Support\Testing;

/**
 * What a process keeps between operations (caches, marks, memos: everything in the Runtime and in the instances'
 * own values) is looked at as a whole here, whatever it is called: a new cache or memo is covered the day it is
 * added (docs/ARCHITECTURE.md "Memory"). Of a database that was dropped a process keeps nothing that names a file of
 * its generations; of a shard that a compaction removed, only that its data file is gone; what is worked out from
 * names stays within its bound; over the cache limit the indexes and the parsed lines go least recently used first,
 * and the databases the process holds nothing else of are forgotten as a whole.
 *
 * A test that asserts what a process holds runs without a cache limit (so that nothing is dropped behind its back),
 * or, where the limit is what it is about, in a process of its own.
 */
class ProcessStateTest extends RegressionTestCase
{
    /** @var string[] */
    private $outside = [];

    protected function tearDown(): void
    {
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
            'single' => [['shardingEnabled' => false]],
            'sharded' => [['shardingEnabled' => true, 'shardSize' => 20]],
            'single, buffered' => [['shardingEnabled' => false, 'bufferEnabled' => true]],
            'sharded, caches of its own' => [['shardingEnabled' => true, 'shardSize' => 20], true],
            'sharded, writer priority' => [['shardingEnabled' => true, 'shardSize' => 20, 'writerPriority' => true]],
        ];
    }

    /**
     * Where the process's state names $needle: "name: key or value" for every array key and every string that holds
     * it, at any depth. The needle is a path of a database of the test (its whole path: the report of the last failed
     * sync names a file by its path inside dbDir and never holds one). The databases of this class have names no
     * other test uses ("ps..."), so that nothing a test left in the same process is about them.
     * @return string[]
     */
    private static function mentions(string $needle): array
    {
        $found = [];
        $walk = function ($value, string $where) use (&$walk, &$found, $needle) {
            if (is_string($value)) {
                if (strpos($value, $needle) !== false) {
                    $found[] = "$where = " . str_replace($needle, '…/', $value);
                }
            } elseif (is_array($value)) {
                foreach ($value as $key => $inner) {
                    if (is_string($key) && strpos($key, $needle) !== false) {
                        $found[] = "$where: " . str_replace($needle, '…/', $key);
                    }
                    $walk($inner, $where);
                }
            }
        };
        foreach (Testing::state() as $name => $value) {
            $walk($value, $name);
        }
        sort($found);
        return array_values(array_unique($found));
    }

    /** Use a database the way that fills every cache: records, indexes, a rule, lookups, queries, writes */
    private function useDatabase(\noneDB $db, string $name): void
    {
        $this->assertSame(70, $db->insert($name, array_map(function ($i) {
            return ['v' => "v$i", 'g' => 'g' . ($i % 5), 'loc' => ['type' => 'Point', 'coordinates' => [10.0 + $i % 9, 1.5]]];
        }, range(0, 69)))['n']);
        $this->assertTrue($db->createFieldIndex($name, 'g')['success']);
        $this->assertTrue($db->createSpatialIndex($name, 'loc')['success']);
        $this->assertSame(['ok' => true], $db->setRules($name, ['unique' => ['v']]));
        $this->assertSame([7], array_column($db->find($name, ['v' => 'v7']), 'key'));
        $this->assertCount(14, $db->find($name, ['g' => 'g3']));
        $this->assertCount(70, $db->withinBBox($name, 'loc', 0.0, 0.0, 30.0, 3.0));
        $this->assertSame(['n' => 1], $db->update($name, [['key' => 4], ['set' => ['g' => 'g9']]]));
        $this->assertSame(['n' => 1], $db->delete($name, ['key' => 5]));
        $this->assertSame(1, $db->insert($name, ['v' => 'last', 'g' => 'g1', 'loc' => ['type' => 'Point', 'coordinates' => [11.0, 1.5]]])['n']);
        $this->assertSame(70, $db->count($name));
        $this->assertSame([70], array_column($db->find($name, ['v' => 'last']), 'key'));
        $this->assertTrue($db->checkIntegrity($name)['ok']);
    }

    /**
     * @test The memo of checkpoint paths (Checkpoints::ckptPath(), a static of its class outside the Runtime and the
     * kernels: ARCHITECTURE.md "Caches") holds at most 4096 paths, so a worker that goes through databases without
     * end keeps it small; a path it forgot is worked out again the same
     */
    public function theMemoOfCheckpointPathsStaysSmall(): void
    {
        for ($i = 0; $i < 5000; $i++) {
            $this->assertSame("/memo/db$i/segments/s$i.kix", Testing::callStatic('Checkpoints::ckptPath', "/memo/db$i/segments/s$i.jsonl"));
            $this->assertLessThanOrEqual(4096, count(Testing::staticOf('Checkpoints', 'ckptPaths')), "after $i paths");
        }
        $this->assertSame('/memo/db0/segments/s0.kix', Testing::callStatic('Checkpoints::ckptPath', '/memo/db0/segments/s0.jsonl'));
    }

    /**
     * @test Of a dropped database the process keeps nothing that names a file of its generations, in no cache and no
     * memo. What stays belongs to the LOCK file, which stays too: its open handle, the state last read from it, and
     * the paths worked out from the database's name.
     * @dataProvider layouts
     */
    public function nothingOfADroppedDatabasesFilesStaysInTheProcess(array $config, bool $ownCaches = false): void
    {
        if ($ownCaches) {
            \noneDB::disableStaticCache();
        }
        try {
            $db = $this->db($config + ['cacheMemoryLimit' => 0]);
            $this->useDatabase($db, 'psgone');
            $this->useDatabase($db, 'psstays');
            $home = $this->dbPath('psgone', 'home');
            $this->assertNotSame([], self::mentions($home . 'generations/'), 'while the database is there the process holds things of it');
            $this->assertTrue($db->dropDB('psgone')['success']);

            $this->assertSame([], self::mentions($home . 'generations/'), 'nothing of the files of its generations');
            foreach (self::mentions($home) as $mention) {
                $this->assertMatchesRegularExpression(
                    '#^(lockHandles|turnstiles|parsedLockStates|staticGenerations|instance \d+: (generations|lockPaths|dbHomes)): …/LOCK$|^instance \d+: dbHomes = …/$|^instance \d+: lockPaths = …/LOCK$#',
                    $mention,
                    'what stays of the database belongs to its LOCK file'
                );
            }
            $this->assertNotSame([], self::mentions($this->dbPath('psstays', 'home') . 'generations/'), 'the other database is still held');
            $this->assertSame(70, $db->count('psstays'));
        } finally {
            if ($ownCaches) {
                \noneDB::enableStaticCache();
            }
        }
    }

    /**
     * @test The same when another process dropped the database, or replaced its data files by a compaction: this
     * process learns it from the new epoch of the LOCK file at its next operation there, and keeps nothing that
     * names a file that is gone, or that it had worked out about one (what it had checked a derived file against)
     * @dataProvider layouts
     */
    public function nothingStaysOfWhatAnotherProcessDroppedOrReplaced(array $config, bool $ownCaches = false): void
    {
        if ($ownCaches) {
            \noneDB::disableStaticCache();
        }
        try {
            $maker = $this->db($config + ['cacheMemoryLimit' => 0]);
            $this->useDatabase($maker, 'psgone');
            $this->useDatabase($maker, 'pspacked');
            unset($maker);
            \noneDB::clearStaticCache();
            // A process that loads their index files (and checks each against the data it covers)
            $db = $this->db($config + ['cacheMemoryLimit' => 0]);
            foreach (['psgone', 'pspacked'] as $name) {
                $this->assertCount(14, $db->find($name, ['g' => 'g3']));
                $this->assertCount(70, $db->withinBBox($name, 'loc', 0.0, 0.0, 30.0, 3.0));
            }
            $home = $this->dbPath('psgone', 'home');
            $packed = $this->dbPath('pspacked', 'gen');
            $this->assertNotSame([], self::mentions($home . 'generations/'));
            $this->assertNotSame([], preg_grep('/^secondaryChecked: /', self::mentions($packed)), 'what derived files of the other database were checked against');

            $this->assertSame('true true', $this->runChild('$db = ' . $this->childDb($config) . ';
                $db->delete("pspacked", ["key" => [1, 2, 3, 21, 22, 41]]);
                echo var_export($db->dropDB("psgone")["success"], true), " ", var_export($db->compact("pspacked")["success"], true);'));

            // The dropped one is not there for this process either, and nothing of its files stays
            $this->assertSame(0, $db->count('psgone'));
            $this->assertSame([], self::mentions($home . 'generations/'), 'nothing of the files of its generations');
            // The compacted one: an operation that needs no index (so that nothing is checked again by it)
            $this->assertSame(64, $db->count('pspacked'));
            $this->assertSame([], preg_grep('/^secondaryChecked: /', self::mentions($packed)), 'nothing it had checked against the files that were replaced');
            $this->assertSame([8, 13, 18, 23, 28, 33, 38, 43, 48, 53, 58, 63, 68], array_column($db->find('pspacked', ['g' => 'g3']), 'key'), 'the records as they are (key 3 is deleted)');
        } finally {
            if ($ownCaches) {
                \noneDB::enableStaticCache();
            }
        }
    }

    /**
     * @test ... and what waited for the next session of such a database goes too: the key index that was to be
     * decoded then (one too large to decode at its first use), the segment whose checkpoint the next writer was to
     * write (one that was read without its checkpoint). Of a database another process dropped, this process keeps
     * what belongs to its LOCK file and nothing else
     */
    public function whatWaitedForADatabaseAnotherProcessDroppedGoesToo(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $maker = $this->db($config);
        $this->assertSame(6000, $maker->insert('pslarge', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 5999)))['n']);
        $this->assertSame(5, $maker->insert('psbare', array_fill(0, 5, ['v' => 1]))['n']);
        unset($maker);
        \noneDB::clearStaticCache();
        $this->assertTrue(unlink($this->dbPath('psbare', 'kix')));

        $db = $this->db($config);
        $this->assertSame([7], array_column($db->find('pslarge', ['key' => 7]), 'n'));
        $this->assertSame([1], array_column($db->find('psbare', ['key' => 1]), 'v'));
        $this->assertArrayHasKey($this->dbPath('pslarge', 'lock'), Testing::get('decodeDue'), 'the key index of 6000 keys waits to be decoded');
        $this->assertArrayHasKey($this->dbPath('psbare', 'lock'), Testing::get('uncheckpointed'), 'the segment read without its checkpoint waits for a writer');

        $this->assertSame('true true', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo var_export($db->dropDB("pslarge")["success"], true), " ", var_export($db->dropDB("psbare")["success"], true);'));
        foreach (['pslarge', 'psbare'] as $name) {
            $this->assertSame(0, $db->count($name));
            foreach (self::mentions($this->dbPath($name, 'home')) as $mention) {
                $this->assertMatchesRegularExpression(
                    '#^(lockHandles|turnstiles|parsedLockStates|staticGenerations|instance \d+: (generations|lockPaths|dbHomes)): …/LOCK$|^instance \d+: dbHomes = …/$|^instance \d+: lockPaths = …/LOCK$#',
                    $mention,
                    "what stays of $name belongs to its LOCK file"
                );
            }
        }
    }

    /**
     * @test STORAGE_FORMAT.md §4.2: a process that has no state of a database believes nothing it holds of it. A call
     * that asks a name without a database takes no lock (API.md: a read never creates one) and keeps what it looked
     * at: no shards, no indexes. Once the database is there, its first session drops that. Found by an independent
     * review (2026-11-27), after the first look had stopped searching: another process made the database with its
     * indexes, and this one answered without them and wrote an index list without them.
     * The names asked so are noted up to a bound (4096, as every memo by name); past it nothing is noted any more and
     * every first look drops what the process holds of its database.
     * @dataProvider namesAskedBefore
     */
    public function whatACallKeptOfANameWithoutADatabaseIsNotBelievedOnceItIsThere(int $asked, $noted): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $db->insert('psother', ['x' => 1]); // the store is there
        if ($asked > 0) {
            // (as if $asked other names had been asked: each asking costs a call, the note is all that matters here)
            $names = [];
            for ($i = 0; $i < $asked; $i++) {
                $names["/nowhere/n$i.ndb4/LOCK"] = true;
            }
            Testing::set('unlockedLooks', $names);
        }
        $this->assertSame([], $db->query('pslate')->where(['city' => 'c1'])->get(), 'no database of that name yet');
        $this->assertDirectoryDoesNotExist($this->dbPath('pslate', 'home'));
        $kept = Testing::get('unlockedLooks');
        $this->assertSame($noted, is_array($kept) ? count($kept) : $kept, 'the names noted (false: more than are kept)');
        $made = json_decode($this->runChild('$db = ' . $this->childDb($config) . ';
            $rows = [];
            for ($i = 0; $i < 6; $i++) {
                $rows[] = ["city" => "c" . ($i % 3), "zip" => "z$i", "loc" => ["type" => "Point", "coordinates" => [29.0 + $i / 100, 41.0]]];
            }
            $db->insert("pslate", $rows);
            $db->createFieldIndex("pslate", "city");
            $db->createSpatialIndex("pslate", "loc");
            echo json_encode([$db->getFieldIndexes("pslate")["fields"], $db->hasSpatialIndex("pslate", "loc")]);'), true);
        $this->assertSame([['city'], true], $made, 'another process makes the database, with two indexes');

        $this->assertSame(['city'], $db->getFieldIndexes('pslate')['fields'], 'the field index of the other process');
        $this->assertTrue($db->hasSpatialIndex('pslate', 'loc'), 'its spatial index');
        $this->assertSame(['z1', 'z4'], array_column($db->query('pslate')->where(['city' => 'c1'])->get(), 'zip'));
        $this->assertTrue($db->createFieldIndex('pslate', 'zip')['success']);
        $seen = json_decode($this->runChild('$db = ' . $this->childDb($config) . ';
            $fields = $db->getFieldIndexes("pslate")["fields"];
            sort($fields);
            echo json_encode([$fields, $db->hasSpatialIndex("pslate", "loc")]);'), true);
        $this->assertSame([['city', 'zip'], true], $seen, 'an index made here leaves the list of the others as it was');
        $kept = Testing::get('unlockedLooks');
        $this->assertSame($noted === false ? false : $noted - 1, is_array($kept) ? count($kept) : $kept, 'a name that has its database is noted no longer');
    }

    public static function namesAskedBefore(): array
    {
        return [
            'the first name asked' => [0, 1],
            'one of a few' => [20, 21],
            'the last that is kept' => [4095, 4096],
            'one more than are kept' => [4096, false],
        ];
    }

    /**
     * @test The same with a layout: a backup restored under a name that has no directory makes a sharded generation 1
     * (STORAGE_FORMAT.md §10.3). The process that asked the name before reads the shards and writes into them.
     */
    public function aDatabaseRestoredUnderANameTheProcessAskedBeforeIsReadAndWrittenInItsLayout(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 4, 'cacheMemoryLimit' => 0];
        $backup = sys_get_temp_dir() . '/nonedb_ps_backup_' . bin2hex(random_bytes(6));
        $this->outside[] = $backup;
        $this->assertSame('ok', $this->runChild('$db = ' . $this->childDb($config) . ';
            $rows = [];
            for ($i = 0; $i < 10; $i++) {
                $rows[] = ["n" => $i];
            }
            $db->insert("psrest", $rows);
            $db->backup("psrest", ' . var_export($backup, true) . ');
            $db->dropDB("psrest");
            echo "ok";'));
        // the name has no directory, as in a store that never had the database (a dropped one keeps its lock file)
        $this->removeDirectoryTree(rtrim($this->dbPath('psrest', 'home'), '/'));

        $db = $this->db($config);
        $this->assertSame([], $db->query('psrest')->where(['n' => 3])->get(), 'no database of that name');
        $this->assertSame('10', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->restore(' . var_export($backup, true) . ', "psrest");
            echo $db->count("psrest");'));

        $this->assertSame(10, $db->count('psrest'), 'the restored records');
        $this->assertSame([3], array_column($db->query('psrest')->where(['n' => 3])->get(), 'n'));
        $this->assertSame(['n' => 1, 'keys' => [10]], $db->insert('psrest', ['n' => 100]), 'the next key of the database');
        $this->assertFileDoesNotExist($this->dbPath('psrest', 'gen') . 'segments/main.jsonl', 'no file of the other layout');
        $fresh = json_decode($this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode([$db->count("psrest"), array_column($db->find("psrest", ["n" => 100]), "key"), $db->checkIntegrity("psrest")["ok"]]);'), true);
        $this->assertSame([11, [10], true], $fresh, 'another process finds the record that was inserted here');
    }

    /**
     * @test What an instance has worked out of a generation's paths (the data files, their checkpoints) is that
     * generation's: after another instance of the process put a new generation in place (a restore), this one reads
     * the files of the new generation, and holds what it loads of them (the second read loads nothing).
     */
    public function thePathsAnInstanceKnowsOfAGenerationGoWithTheGeneration(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $a = $this->db($config);
        $this->assertSame(5, $a->insert('pspath', [['v' => 1], ['v' => 2], ['v' => 3], ['v' => 4], ['v' => 5]])['n']);
        $this->assertFileExists($this->dbPath('pspath', 'kix'), 'the first write session leaves a checkpoint');
        $backup = sys_get_temp_dir() . '/nonedb_ps_backup_' . bin2hex(random_bytes(6));
        $this->outside[] = $backup;
        $a->backup('pspath', $backup);
        $this->assertSame(5, $a->count('pspath'));
        $first = basename(rtrim($this->dbPath('pspath', 'gen'), '/'));

        $b = $this->db($config); // another instance of this process
        $this->assertSame(1, $b->insert('pspath', ['v' => 6])['n']);
        $b->restore($backup, 'pspath');
        $this->assertNotSame($first, basename(rtrim($this->dbPath('pspath', 'gen'), '/')), 'a restore of a present database is a new generation');

        // (asked before any other path of the database: the path of a checkpoint is the active generation's by itself)
        $this->assertSame($this->dbPath('pspath', 'kix'), Testing::call($a, 'getJsonlIndexPath', 'pspath', null), 'STORAGE_FORMAT.md §3: generations/{CURRENT}/segments/main.kix');
        $before = Testing::get('indexStats');
        $this->assertSame([1, 2, 3, 4, 5], array_column($a->find('pspath', 0), 'v'), 'the records of the backup');
        $loaded = Testing::get('indexStats');
        $this->assertSame(1, $loaded['loads'] - $before['loads'], 'the key index of the new generation is loaded once');
        $this->assertSame(5, $a->count('pspath'));
        $this->assertSame([3], array_column($a->find('pspath', ['key' => 2]), 'v'));
        $this->assertSame($loaded['loads'], Testing::get('indexStats')['loads'], 'and held: the next reads load nothing');
        // (key 5 was given before the restore: the next key never goes back, BACKUP_RESTORE.md)
        $this->assertSame(['n' => 1, 'keys' => [6]], $a->insert('pspath', ['v' => 7]));
        $this->assertSame($loaded['loads'], Testing::get('indexStats')['loads'], 'nor does a write');
        $this->assertSame('6', $this->runChild('$db = ' . $this->childDb($config) . '; echo $db->count("pspath");'));
    }

    /**
     * @test ARCHITECTURE.md "Memory": the first look at a database searches nothing of what the process holds (there
     * is nothing of that database to drop), whatever it holds of others; a database it has seen is searched when its
     * files were replaced, and an instance with caches of its own searches at its first look too
     */
    public function theFirstLookAtADatabaseSearchesNothingOfWhatTheProcessHolds(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $maker = $this->db($config);
        foreach (['psfa', 'psfb', 'psfc'] as $name) {
            $this->assertSame(2, $maker->insert($name, [['v' => $name], ['v' => 'x']])['n']);
        }
        unset($maker);
        \noneDB::clearStaticCache();
        $drops = function (): int {
            return Testing::get('indexStats')['databaseDrops'];
        };

        $db = $this->db($config);
        $before = $drops();
        $this->assertSame(['psfa'], array_column($db->find('psfa', ['key' => 0]), 'v'));
        $this->assertSame(['psfb'], array_column($db->find('psfb', ['key' => 0]), 'v'));
        $this->assertSame(['psfc'], array_column($db->find('psfc', ['key' => 0]), 'v'));
        $this->assertSame($before, $drops(), 'three databases seen for the first time: nothing was searched');
        $this->assertSame(['x'], array_column($db->find('psfb', ['key' => 1]), 'v'));
        $this->assertSame($before, $drops(), 'and nothing at a second look');

        // a database the process has seen, whose files another process replaced: what is held of it is dropped
        $this->assertSame('true', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->delete("psfb", ["key" => 1]); echo var_export($db->compact("psfb")["success"], true);'));
        $this->assertSame(1, $db->count('psfb'));
        $this->assertSame($before + 1, $drops(), 'a new lock epoch: searched once');

        // an instance with caches of its own does not believe what the process keeps by path beside them
        \noneDB::disableStaticCache();
        try {
            $own = $this->db($config);
            $before = $drops();
            $this->assertSame(['psfa'], array_column($own->find('psfa', ['key' => 0]), 'v'));
            $this->assertSame($before + 1, $drops(), 'its first look searches');
        } finally {
            \noneDB::enableStaticCache();
        }
    }

    /**
     * @test ... because of this: an instance with caches of its own shares with the others what the process keeps by
     * path beside the caches (the lines parsed last of a data file, for one). What another instance left there of a
     * database whose files were replaced since must not answer for it: the first look of the instance drops it.
     */
    public function anInstanceWithItsOwnCachesDropsWhatAnotherOneLeftOfADatabaseAtItsFirstLook(): void
    {
        $this->withoutCacheCheck('asks the check itself');
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 100000];
        $maker = $this->db($config);
        $this->assertSame(60, $maker->insert('psown', array_map(function ($n) {
            return ['n' => $n, 'g' => $n % 3];
        }, range(0, 59)))['n']);
        $this->assertTrue($maker->createFieldIndex('psown', 'g')['success']);
        // lines after the field index's bytes: a lookup parses them
        $this->assertSame(['n' => 20], $maker->update('psown', [['g' => 1], ['set' => ['g' => 7]]]));
        unset($maker);
        \noneDB::clearStaticCache();
        $data = $this->dbPath('psown', 'data');

        \noneDB::disableStaticCache();
        try {
            $first = $this->db($config);
            $this->assertCount(20, $first->find('psown', ['g' => 7]));
            $this->assertArrayHasKey($data, Testing::get('tailCache'), 'the state of the test: the lines parsed last are kept by the path of the data file');
            // another process replaces the data file (other bytes at the same offsets)
            $this->assertSame('true', $this->runChild('$db = ' . $this->childDb($config) . ';
                $db->delete("psown", ["g" => 0]); echo var_export($db->compact("psown")["success"], true);'));
            $second = $this->db($config); // caches of its own, and nothing seen of the database
            $this->assertCount(20, $second->find('psown', ['g' => 7]));
            $this->assertSame(40, $second->count('psown'));
            $this->assertSame([], CacheCoherence::check($this->dbPath('psown', 'lock')), 'nothing the process holds differs from the files');
            unset($first, $second);
        } finally {
            \noneDB::enableStaticCache();
        }
    }

    /**
     * @test ... and a database whose state record could not be read when the process looked (a report on a damaged
     * record reads the files and notes no state) is searched at the next look: what the report loaded was checked
     * against nothing
     */
    public function whatAReportLoadedOverADamagedStateRecordIsDroppedAtTheNextLook(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $maker = $this->db($config);
        $this->assertSame(3, $maker->insert('psdam', [['v' => 1], ['v' => 2], ['v' => 3]])['n']);
        unset($maker);
        \noneDB::clearStaticCache();
        $lock = $this->dbPath('psdam', 'lock');
        file_put_contents($lock, str_repeat("\0", 128) . substr((string)file_get_contents($lock), 128)); // the record is lost

        $db = $this->db($config);
        $this->assertSame(3, $db->getMetrics('psdam')['database']['records']);
        $this->assertSame(str_repeat("\0", 128), substr((string)file_get_contents($lock), 0, 128), 'the state of the test: the report wrote nothing');
        // another process: its session writes a new record, and it inserts
        $this->assertSame('{"n":1,"keys":[3]}', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode($db->insert("psdam", ["v" => 4]));'));
        $this->assertSame(4, $db->count('psdam'), 'this process counts what is there now');
        $this->assertSame([1, 2, 3, 4], array_column($db->find('psdam', 0), 'v'));
    }

    /**
     * @test ARCHITECTURE.md "Memory": of a database another process wrote to, a process keeps its key indexes and
     * what it had noted of each: when it was used last, and that a writer of this process compared it with its file
     */
    public function whatIsNotedOfAKeyIndexStaysWithItWhenAnotherProcessWrites(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 3, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 1000];
        $maker = $this->db($config);
        $this->assertSame(7, $maker->insert('psnote', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 6)))['n']);
        unset($maker);
        \noneDB::clearStaticCache();

        $db = $this->db($config);
        $this->assertSame(['n' => 1], $db->update('psnote', [['key' => 0], ['set' => ['w' => 1]]])); // shard 0
        $kix = $this->dbPath('psnote', 'kix', 0);
        $used = Testing::get('cacheTouch')[$kix] ?? null;
        $this->assertIsInt($used, 'the state of the test: the key index of shard 0 has a time of last use');
        $this->assertArrayHasKey($kix, Testing::get('staticWritableIndexes'), 'the state of the test: a writer of this process compared it with its file');
        $generation = $this->lockState('psnote')['gen'];

        $this->assertSame('{"n":1}', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode($db->update("psnote", [["key" => 4], ["set" => ["o" => 1]]]));')); // shard 1
        $this->assertGreaterThan($generation, $this->lockState('psnote')['gen'], 'the state of the test: another process wrote');
        $this->assertSame([1], array_column($db->find('psnote', ['key' => 4]), 'o'), 'this process reads what the other one wrote (shard 1)');

        $this->assertArrayHasKey($kix, Testing::get('staticIndexCache'), 'the key index of shard 0 is kept');
        $this->assertSame($used, Testing::get('cacheTouch')[$kix] ?? null, 'with the time it was used last');
        $this->assertArrayHasKey($kix, Testing::get('staticWritableIndexes'), 'and the mark of the writer that compared it');
    }

    /**
     * @test ... and that its segment waits for a checkpoint (STORAGE_FORMAT.md §6.4: a segment read without one gets
     * it from the next write session of the process that read it): a write of another process in between takes
     * nothing of that away
     */
    public function aSegmentReadWithoutItsCheckpointStillGetsItAfterAnotherProcessWrote(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 3, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 1000];
        $maker = $this->db($config);
        $this->assertSame(7, $maker->insert('pswait', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 6)))['n']);
        unset($maker);
        \noneDB::clearStaticCache();
        $kix = $this->dbPath('pswait', 'kix', 2);
        $this->assertTrue(unlink($kix));

        $db = $this->db($config);
        $this->assertSame([6], array_column($db->find('pswait', ['key' => 6]), 'n')); // shard 2, read without its checkpoint
        $this->assertSame([2 => 2], Testing::get('uncheckpointed')[$this->dbPath('pswait', 'lock')] ?? null, 'the state of the test: shard 2 waits for a writer');
        $this->assertSame('{"n":1}', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode($db->update("pswait", [["key" => 0], ["set" => ["o" => 1]]]));')); // shard 0
        clearstatcache();
        $this->assertFileDoesNotExist($kix, 'the state of the test: the other process had no use for shard 2');

        // The next write session of this process: it looks at every shard (no index of "n") and writes to shard 1
        $this->assertSame(['n' => 1], $db->update('pswait', [['n' => 4], ['set' => ['w' => 1]]]));
        clearstatcache();
        $this->assertFileExists($kix, 'the checkpoint of shard 2 is written by that session');
        $this->assertSame(6, array_key_last($this->readKeyIndexFile($kix)['entries']));
    }

    /**
     * @test A shard that a compaction removed leaves nothing in the process: no index, no mark that it was checked,
     * no bytes held of its data file, no time of its last use, nothing by its file names. (In a process of its own:
     * data bytes are held under a limit only, and by what the process uses.)
     * @runInSeparateProcess
     */
    public function nothingOfARemovedShardStaysInTheProcess(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 4, 'cacheMemoryLimit' => memory_get_usage() + (64 << 20)]);
        $this->useDatabase($db, 'sh');
        $this->assertSame(18, $db->getShardInfo('sh')['shards'], '71 keys in shards of 4');
        // Lookups by key in the shard that will go (keys 4 to 7): its data bytes are held once they have paid for it
        for ($n = 0; $n < 4; $n++) {
            $this->assertSame(['v6'], array_column($db->find('sh', ['key' => 6]), 'v'));
            $this->assertCount(14, $db->find('sh', ['g' => 'g3']));
        }
        $data = $this->dbPath('sh', 'data', 1);
        $this->assertSame('data', Testing::get('staticFieldIndexCache')[$data]['kind'] ?? null, 'the bytes of the shard are held');
        $gen = $this->dbPath('sh', 'gen');
        $this->assertNotSame([], self::mentions($gen . 'segments/s1.'));
        $this->assertNotSame([], self::mentions($gen . 'indexes/s1.'));
        $this->assertNotSame([], self::mentions($gen . 'spatial/s1.'));
        $this->assertSame(['n' => 3], $db->delete('sh', ['key' => [4, 6, 7]]), 'useDatabase() has deleted key 5');
        $this->assertTrue($db->compact('sh')['success']);
        clearstatcache();
        $this->assertFileDoesNotExist($data);
        $mentions = array_merge(self::mentions($gen . 'segments/s1.'), self::mentions($gen . 'indexes/s1.'), self::mentions($gen . 'spatial/s1.'));
        // One thing stays: the paths an instance worked out from the names (strings: they say nothing of a file)
        $mentions = array_values(array_filter($mentions, function ($mention) {
            return preg_match('/^instance \d+: genPaths = /', $mention) !== 1;
        }));
        $this->assertSame([], $mentions);
        // ... and the shards whose number starts with the same digit are all there
        foreach ([10, 11, 12, 13, 14, 15, 16, 17] as $shard) {
            $this->assertNotSame([], self::mentions($gen . "segments/s$shard."), "shard $shard");
        }
        $this->assertSame(67, $db->count('sh'));
        $this->assertCount(67, $db->withinBBox('sh', 'loc', 0.0, 0.0, 30.0, 3.0));
        $this->assertSame([], $db->find('sh', ['key' => 6]));
        $this->assertSame(['v40'], array_column($db->find('sh', ['key' => 40]), 'v'));
    }

    /**
     * @test A spatial query takes the keys an R-tree gives it for a segment (their geometries were checked when they
     * were indexed: they are not validated again). They belong to the query: when it has ended, the instance holds
     * none of them, however many records the query returned
     */
    public function theKeysARTreeGaveAQueryDoNotStayWithTheInstance(): void
    {
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardingEnabled' => true, 'shardSize' => 20]] as $layout => $config) {
            $db = $this->db($config + ['cacheMemoryLimit' => 0]);
            $name = "c$layout";
            $this->assertSame(90, $db->insert($name, array_map(function ($i) {
                return ['v' => "v$i", 'loc' => ['type' => 'Point', 'coordinates' => [10.0 + $i % 9, 1.5]]];
            }, range(0, 89)))['n']);
            $this->assertTrue($db->createSpatialIndex($name, 'loc')['success']);
            $validations = Testing::get('geometryValidations');
            $this->assertCount(90, $db->withinBBox($name, 'loc', 0.0, 0.0, 30.0, 3.0), $layout);
            $this->assertSame([], Testing::getOf($db, 'indexedCandidates'), "$layout: after withinBBox()");
            $this->assertCount(10, $db->withinDistance($name, 'loc', 12.0, 1.5, 1000.0), $layout);
            $this->assertSame([], Testing::getOf($db, 'indexedCandidates'), "$layout: after withinDistance()");
            $this->assertCount(30, $db->withinPolygon($name, 'loc', ['type' => 'Polygon', 'coordinates' => [[[9.5, 1.0], [12.5, 1.0], [12.5, 2.0], [9.5, 2.0], [9.5, 1.0]]]]), $layout);
            $this->assertSame([], Testing::getOf($db, 'indexedCandidates'), "$layout: after withinPolygon()");
            // ... and they did their work: no geometry of a record was validated again (only the query polygon)
            $this->assertSame(1, Testing::get('geometryValidations') - $validations, $layout);
        }
    }

    /**
     * @test What a process works out from a database's name (its normal form, its directory, its paths) is kept so
     * that it is worked out once, and only up to a bound: a process that meets names without end (a database per
     * user, per day, per job) does not grow with them. Asked here by names of databases that are not there, which
     * creates nothing, and by names of databases that are made, used and dropped again.
     */
    public function whatIsKeptByNameStaysWithinItsBound(): void
    {
        $bound = 4096;
        $sizes = function (): array {
            $sizes = [];
            foreach (Testing::state() as $name => $value) {
                if (is_array($value)) {
                    $sizes[$name] = count($value);
                }
            }
            return $sizes;
        };
        $before = $sizes(); // (in a run of the whole suite the process has seen other tests)
        $db = $this->db(['autoCreateDB' => false, 'shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($i = 0; $i < $bound + 500; $i++) {
            $this->assertSame(0, $db->count("absent$i"));
            $this->assertFalse($db->find("absent$i", ['v' => 1]), 'a database that is not there, and is not made');
            // never more than the bound, whenever one looks
            $this->assertLessThanOrEqual($bound, count(Testing::get('staticHashCache')), "after $i names");
            $this->assertLessThanOrEqual($bound, count(Testing::get('staticSanitizeCache')), "after $i names");
            $this->assertLessThanOrEqual($bound, count(Testing::getOf($db, 'dbHomes')), "after $i names");
        }
        $maker = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($i = 0; $i < 300; $i++) {
            $this->assertSame(1, $maker->insert("made$i", ['v' => $i])['n']);
            $this->assertSame([0], array_column($maker->find("made$i", ['v' => $i]), 'key'));
            $this->assertTrue($maker->dropDB("made$i")['success']);
        }
        $grew = [];
        foreach ($sizes() as $name => $count) {
            if ($count - ($before[$name] ?? 0) > 64) {
                $grew[preg_replace('/^instance \d+: /', 'instance: ', $name)] = $count;
            }
        }
        ksort($grew);
        // What grew with the names: the memos by name, each within the bound; and, of the 300 databases that were
        // made, what belongs to their LOCK files, which stay when a database is dropped (the state last read from
        // each and the state the caches were checked against: without a cache limit a process forgets no database)
        $this->assertSame(['instance: dbHomes', 'instance: lockPaths', 'parsedLockStates', 'staticGenerations', 'staticHashCache', 'staticSanitizeCache'], array_keys($grew), json_encode($grew));
        foreach (['instance: dbHomes', 'instance: lockPaths', 'staticHashCache', 'staticSanitizeCache'] as $memo) {
            $this->assertLessThanOrEqual($bound, $grew[$memo], "$memo holds {$grew[$memo]} names");
        }
        $this->assertSame(300, $grew['parsedLockStates'] - ($before['parsedLockStates'] ?? 0));
        $this->assertSame(300, $grew['staticGenerations'] - ($before['staticGenerations'] ?? 0));
    }

    /**
     * @test The memo of names starts again when it is full. That can happen in the middle of an operation over two
     * databases: a join whose second database is the name that fills the memo. What was kept of the first one is
     * worked out again, and the join answers as documented (docs/QUERY.md "join()": the matching record of the other
     * database under its name).
     */
    public function aJoinAnswersWhileTheMemoOfNamesStartsAgain(): void
    {
        $config = ['shardingEnabled' => false, 'cacheMemoryLimit' => 0];
        $first = $this->db($config);
        $this->assertSame(2, $first->insert('psorders', [['user_id' => 1, 'item' => 'a'], ['user_id' => 0, 'item' => 'b']])['n']);
        $this->assertSame(2, $first->insert('psusers', [['name' => 'u0'], ['name' => 'u1']])['n']);
        $expected = [
            ['user_id' => 1, 'item' => 'a', 'key' => 0, 'psusers' => ['name' => 'u1', 'key' => 1]],
            ['user_id' => 0, 'item' => 'b', 'key' => 1, 'psusers' => ['name' => 'u0', 'key' => 0]],
        ];
        $this->assertSame($expected, $first->query('psorders')->join('psusers', 'user_id', 'key')->get());

        // An instance that has used "psorders" and then met names until its memo is full: 4096 with "psorders"
        $db = $this->db($config + ['autoCreateDB' => false]);
        $this->assertSame(2, $db->count('psorders'));
        for ($i = 1; $i < 4096; $i++) {
            $this->assertSame(0, $db->count("nobody$i"));
        }
        $this->assertCount(4096, Testing::getOf($db, 'dbHomes'), 'the memo is full');
        // "psusers" is the name that makes it start again, inside the join
        $this->assertSame($expected, $db->query('psorders')->join('psusers', 'user_id', 'key')->get());
        $this->assertLessThan(4096, count(Testing::getOf($db, 'dbHomes')), 'the memo started again');
        $this->assertSame($expected, $db->query('psorders')->join('psusers', 'user_id', 'key')->get());
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('psorders', ['user_id' => 1, 'item' => 'c']));
    }

    /**
     * @test docs/ARCHITECTURE.md "Memory": what a process keeps between operations of the data of a segment lives in
     * the cache, goes least recently used first and is loaded again when needed: the indexes, and the lines parsed
     * after an index's checkpoint. With the smallest limit a process keeps none of them between operations. (The
     * shard list and the rules stay with the database: aProcessOverItsLimitForgetsTheDatabasesItHoldsNothingOf.)
     * The answers stay the same.
     */
    public function overTheLimitNoIndexAndNoParsedLineIsKeptBetweenOperations(): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 20];
        $this->useDatabase($this->db($config + ['cacheMemoryLimit' => 0]), 'pslim');
        \noneDB::clearStaticCache();
        $db = $this->db($config + ['cacheMemoryLimit' => 1]);
        // a lookup of a value written after the indexes were made: the lines after them are parsed
        $this->assertSame(1, $db->insert('pslim', ['v' => 'later', 'g' => 'g7', 'loc' => ['type' => 'Point', 'coordinates' => [12.0, 1.5]]])['n']);
        $this->assertSame([71], array_column($db->find('pslim', ['g' => 'g7']), 'key'));
        $this->assertSame(0, $db->insert('pslim', ['v' => 'later'])['n'], 'the rule was read');
        $this->assertSame(71, $db->count('pslim'));
        $this->assertCount(14, $db->find('pslim', ['g' => 'g2']));
        foreach (['staticIndexCache', 'staticFieldIndexCache', 'staticSpatialIndexCache', 'staticGlobalSpatialIndexCache', 'tailCache'] as $cache) {
            $this->assertSame([], array_keys(Testing::get($cache)), "$cache between operations");
        }
        $this->assertSame([71], array_column($db->find('pslim', ['v' => 'later']), 'key'));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v7\""], $db->insert('pslim', ['v' => 'v7']));
        // (the check of a unique rule compares the values in as many passes as the limit asks for: without the limit)
        $this->assertTrue($this->db($config + ['cacheMemoryLimit' => 0])->checkIntegrity('pslim')['ok']);
    }

    /**
     * @test docs/ARCHITECTURE.md "Memory": the lines parsed after an index's checkpoint go least recently used first,
     * as the indexes do. Twelve databases whose field index is 200 lines behind its data are looked up one after the
     * other; then the limit asks for a third of what they took: the first database has lost its indexes and its
     * lines, the last one has both, and what is kept is what was used last
     * @runInSeparateProcess
     */
    public function parsedLinesGoLeastRecentlyUsedFirst(): void
    {
        $writer = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($i = 0; $i <= 12; $i++) {
            $this->assertSame(1000, $writer->insert("t$i", array_map(function ($n) {
                return ['g' => 'g' . ($n % 7), 'n' => $n];
            }, range(0, 999)))['n']);
            $this->assertTrue($writer->createFieldIndex("t$i", 'g')['success']);
            // lines after the index's checkpoint, too few for a new one (STORAGE_FORMAT.md §6.5: 64 KiB)
            $this->assertSame(200, $writer->insert("t$i", array_map(function ($n) {
                return ['g' => 'late', 'n' => $n, 'pad' => str_repeat('p', 100)];
            }, range(0, 199)))['n']);
        }
        unset($writer);
        \noneDB::clearStaticCache();
        gc_collect_cycles();
        $names = [];
        for ($i = 0; $i <= 12; $i++) {
            $names[$this->dbPath("t$i", 'data')] = "t$i";
        }
        $held = function () use ($names): array {
            $indexes = [];
            foreach (array_keys(Testing::get('staticIndexCache')) as $path) {
                $indexes[] = $names[substr($path, 0, -4) . '.jsonl'];
            }
            return [$indexes, array_values(array_intersect_key($names, Testing::get('tailCache')))];
        };
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        $before = memory_get_usage();
        for ($i = 0; $i < 12; $i++) {
            $this->assertCount(200, $db->find("t$i", ['g' => 'late']));
        }
        $took = memory_get_usage() - $before;
        $twelve = array_slice(array_values($names), 0, 12);
        $this->assertSame([$twelve, $twelve], $held(), 'without a limit: the key index and the parsed lines of each');

        // The limit now asks for a third of that back, at the next operation that loads something
        unset($db);
        gc_collect_cycles();
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => memory_get_usage() - intdiv($took, 3)]);
        $this->assertCount(200, $db->find('t12', ['g' => 'late']));
        [$indexes, $tails] = $held();
        $this->assertNotContains('t0', $indexes, 'the key index of the first database went');
        $this->assertNotContains('t0', $tails, 'and its parsed lines');
        foreach (['t11', 't12'] as $last) {
            $this->assertContains($last, $indexes, "$last has its key index");
            $this->assertContains($last, $tails, "$last has its parsed lines");
        }
        // ... in the order of their use: what is kept is what was used last
        $this->assertSame(array_slice(array_values($names), -count($tails)), $tails);
        $this->assertSame(array_slice(array_values($names), -count($indexes)), $indexes);
        for ($i = 12; $i >= 0; $i--) {
            $this->assertCount(200, $db->find("t$i", ['g' => 'late']), 'the answers never depend on it');
        }
    }

    /**
     * @test The lines parsed after an index's checkpoint and the bytes held of the same data file are two entries,
     * each with its own time of last use: when the limit takes the lines, the bytes keep theirs (without it they
     * would be the first to go the next time, however lately they were used)
     * @runInSeparateProcess
     */
    public function theBytesHeldOfAFileKeepTheirTurnWhenItsParsedLinesGo(): void
    {
        // Nineteen shards of 200 keys; the last one has 20 records when the index is made and gets 150 more: lines
        // after the index's checkpoint (under 64 KiB: no new checkpoint)
        $config = ['shardingEnabled' => true, 'shardSize' => 200];
        $maker = $this->db($config + ['cacheMemoryLimit' => 0]);
        $this->assertSame(3620, $maker->insert('h', array_map(function ($n) {
            return ['g' => 'g' . ($n % 6), 'n' => $n];
        }, range(0, 3619)))['n']);
        $this->assertTrue($maker->createFieldIndex('h', 'g')['success']);
        $this->assertSame(150, $maker->insert('h', array_map(function ($n) {
            return ['g' => 'late', 'n' => $n, 'pad' => str_repeat('p', 150)];
        }, range(3620, 3769)))['n']);
        for ($r = 0; $r < 40; $r++) {
            $this->assertSame(1, $maker->insert("e$r", ['v' => $r])['n']);
        }
        unset($maker);
        \noneDB::clearStaticCache();
        gc_collect_cycles();
        $data = $this->dbPath('h', 'data', 18);

        $db = $this->db($config + ['cacheMemoryLimit' => memory_get_usage() + (64 << 20)]);
        // The lookup through the index parses the lines; the lookups by key after it hold the bytes
        $this->assertSame(range(3620, 3769), array_column($db->find('h', ['g' => 'late']), 'key'));
        $this->assertCount(150, Testing::get('tailCache')[$data][2] ?? [], 'the 150 lines are parsed and kept');
        for ($n = 0; $n < 4; $n++) {
            $this->assertSame([3700], array_column($db->find('h', ['key' => 3700]), 'n'));
        }
        $this->assertSame('data', Testing::get('staticFieldIndexCache')[$data]['kind'] ?? null, 'the bytes of the file are held');
        $used = Testing::get('cacheTouch')[$data];
        $this->assertGreaterThan(Testing::get('tailCache')[$data][7], $used, 'used after the lines were parsed');

        // The limit takes a little at a time, the least recently used first: until the parsed lines are gone
        $small = $this->db(['shardingEnabled' => false]);
        for ($r = 0; $r < 40 && isset(Testing::get('tailCache')[$data]); $r++) {
            Testing::set('cacheMemoryLimit', memory_get_usage() - 1);
            $this->assertSame([$r], array_column($small->find("e$r", ['key' => 0]), 'v'));
        }
        $this->assertArrayNotHasKey($data, Testing::get('tailCache'), 'the parsed lines went');
        $this->assertSame('data', Testing::get('staticFieldIndexCache')[$data]['kind'] ?? null, 'the bytes held of the file are still there');
        $this->assertSame($used, Testing::get('cacheTouch')[$data] ?? null, 'with their time of last use');
    }

    /** Databases of 300 records with a field index (the indexes are most of what a process holds of them): c0, c1, ... */
    private function indexedDatabases(int $count): void
    {
        $maker = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($i = 0; $i < $count; $i++) {
            $this->assertSame(300, $maker->insert("c$i", array_map(function ($n) use ($i) {
                return ['v' => "c$i-$n", 'g' => 'g' . ($n % 50)];
            }, range(0, 299)))['n']);
            $this->assertTrue($maker->createFieldIndex("c$i", 'g')['success']);
        }
        unset($maker);
        \noneDB::clearStaticCache();
        gc_collect_cycles();
    }

    /** One lookup through the field index of database c$i */
    private function visit(\noneDB $db, int $i): void
    {
        $this->assertSame([7, 57, 107, 157, 207, 257], array_column($db->find("c$i", ['g' => 'g7']), 'key'));
    }

    /** The directories of the databases that the keys (paths) belong to: directory => true */
    private static function homesOf(array $keys): array
    {
        $homes = [];
        foreach ($keys as $key) {
            $homes[substr($key, 0, strrpos($key, '.ndb4/') + 6)] = true;
        }
        return $homes;
    }

    /**
     * Use databases c0 to c$count - 1 one after the other without a limit (nothing is dropped), then set the limit so
     * that the process has to give an eighth of what they took back at its next operation that loads something
     */
    private function useThenLimit(int $count): \noneDB
    {
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        $before = memory_get_usage();
        for ($i = 0; $i < $count; $i++) {
            $this->visit($db, $i);
        }
        Testing::set('cacheMemoryLimit', memory_get_usage() - intdiv(memory_get_usage() - $before, 8));
        return $db;
    }

    /**
     * @test docs/ARCHITECTURE.md "What a process knows of a database": a database is forgotten as a whole or not at
     * all. While the process holds an index of it, it knows the database, with or without its LOCK file open (an
     * index is trusted by the state of the database it was checked against). And it looks "once it knows 128
     * databases (or twice as many as it kept the last time)". Here a process has used 100 databases when its limit
     * asks for an eighth of what they took: from then on it drops indexes at every operation, forgets no database
     * until it knows 128, then the ones whose indexes went, and looks again when it knows twice as many as it kept
     * @runInSeparateProcess
     */
    public function aDatabaseTheProcessHoldsAnIndexOfStaysKnown(): void
    {
        $this->indexedDatabases(320);
        $db = $this->useThenLimit(100);
        $state = function (): array {
            $indexed = self::homesOf(array_merge(array_keys(Testing::get('staticIndexCache')), array_keys(Testing::get('staticFieldIndexCache'))));
            $knows = self::homesOf(array_keys(Testing::get('staticGenerations')));
            $this->assertSame([], array_keys(array_diff_key($indexed, $knows)), 'an index of a database the process does not know');
            return [$indexed, $knows];
        };
        $evictions = Testing::get('metrics')['evictions'];
        for ($i = 100; $i < 127; $i++) {
            $this->visit($db, $i);
            $this->assertCount($i + 1, $state()[1], 'under 128 databases a process over its limit forgets none');
        }
        $this->assertGreaterThan($evictions, Testing::get('metrics')['evictions'], 'though it drops indexes');
        $this->assertSame(0, Testing::get('databasesKept'));

        // From the 128th on: at its next operation over the limit (an operation that ends over the limit drops
        // entries: the evictions count; how many operations lie between two of them is the platform's arithmetic)
        $first = null;
        for ($i = 127; $i < 320 && $first === null; $i++) {
            $evictions = Testing::get('metrics')['evictions'];
            $this->visit($db, $i);
            [$indexed, $knows] = $state();
            if (count($knows) < $i + 1) {
                $first = $i + 1;
            } else {
                $this->assertSame($evictions, Testing::get('metrics')['evictions'], 'an operation over the limit of a process that knows 128 databases forgets');
            }
        }
        $this->assertNotNull($first, 'the process forgot databases once it knew 128');
        $kept = count($knows);
        $this->assertSame($kept, Testing::get('databasesKept'));
        $this->assertArrayNotHasKey($this->dbPath('c0', 'home'), $knows, 'the first one, whose indexes went');
        $open = self::homesOf(array_keys(Testing::get('lockHandles')));
        $this->assertCount(64, $open);
        $this->assertSame([], array_keys(array_diff_key($open, $knows)), 'it knows the databases whose LOCK files are open');
        $this->assertGreaterThan(0, count(array_diff_key($indexed, $open)), 'and databases whose LOCK file is closed, by the index it holds of them');
        $this->assertSame([], array_keys(array_diff_key($knows, $indexed + $open)), 'and no other');

        // ... and again when it knows twice as many as it kept
        $next = null;
        for ($i = $first; $i < 320 && $next === null; $i++) {
            $before = count(Testing::get('staticGenerations'));
            $evictions = Testing::get('metrics')['evictions'];
            $this->visit($db, $i);
            [, $knows] = $state();
            if (count($knows) <= $before) {
                $next = $before + 1;
            } elseif ($before + 1 >= 2 * $kept) {
                $this->assertSame($evictions, Testing::get('metrics')['evictions'], 'and then at its next operation over the limit');
            }
        }
        $this->assertNotNull($next, 'it forgot databases a second time');
        $this->assertGreaterThanOrEqual(2 * $kept, $next, 'not before it knew twice as many as it had kept');
        foreach ([0, 41, 150, 151, 300] as $i) {
            $this->assertSame(['v' => "c$i-7", 'g' => 'g7', 'key' => 7], $db->find("c$i", ['g' => 'g7'])[0], 'a forgotten database is what it was');
        }
    }

    /**
     * @test noneDB::clearStaticCache() drops what the process holds: it then counts its databases as a new process
     * does, from 128 on, not from twice what it had kept before
     * @runInSeparateProcess
     */
    public function aClearedProcessCountsItsDatabasesAnew(): void
    {
        $this->indexedDatabases(152);
        $db = $this->useThenLimit(150);
        $this->visit($db, 150);
        $kept = Testing::get('databasesKept');
        $this->assertGreaterThan(64, $kept, 'it has forgotten databases once, and kept these');
        $this->assertLessThan(151, $kept);

        unset($db);
        \noneDB::clearStaticCache();
        gc_collect_cycles();
        $this->assertSame(0, Testing::get('databasesKept'));
        // 127 databases, then the limit: the next one is the 128th
        $db = $this->useThenLimit(127);
        $this->assertCount(127, Testing::get('staticGenerations'));
        $this->visit($db, 127);
        $this->assertLessThan(128, count(Testing::get('staticGenerations')), 'it forgot databases at 128, not at twice what it had kept before the clearing');
    }

    /**
     * @test "... forgets every database it holds no entry of ..., as if it had never seen it": whatever the process
     * keeps by a path of that database goes, in every map there is. The maps are found in the process itself: a
     * varied use of five databases fills them. Then every map gets a key under the directory of the database the
     * process is about to forget (beside what that database's own use left there), and the process forgets it
     * @runInSeparateProcess
     */
    public function aForgottenDatabaseLeavesNothingInAnyMapByPath(): void
    {
        $this->withoutCacheCheck('puts keys of a database into the maps of the process, to see them go');
        $record = function (int $i): array {
            return ['v' => "v$i", 'g' => 'g' . ($i % 5), 'loc' => ['type' => 'Point', 'coordinates' => [10.0 + $i % 9, 1.5]]];
        };
        $donors = [
            'r0' => ['shardingEnabled' => true, 'shardSize' => 20],                          // shards, global indexes, rules
            'r1' => ['shardingEnabled' => true, 'shardSize' => 20, 'bufferEnabled' => true], // ... and a buffer that stays
            'r2' => ['shardingEnabled' => false, 'bufferEnabled' => true],
            'r3' => ['shardingEnabled' => false],                                             // only read, and without its checkpoint
            'r4' => ['shardingEnabled' => false],                                             // a key index too large to decode at its first use
        ];
        // A process makes them all, and 130 small ones (the first of them, z, is the one to forget)
        $small = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        foreach (array_merge(['z'], array_map(function ($i) {
            return "d$i";
        }, range(1, 130))) as $name) {
            $this->assertSame(1, $small->insert($name, ['v' => $name])['n']);
        }
        foreach ($donors as $name => $config) {
            $maker = $this->db($config + ['cacheMemoryLimit' => 0]);
            $this->assertSame($name === 'r4' ? 6000 : 70, $maker->insert($name, array_map($record, range(0, $name === 'r4' ? 5999 : 69)))['n']);
            if ($name === 'r3' || $name === 'r4') {
                continue;
            }
            $this->assertTrue($maker->createFieldIndex($name, 'g')['success']);
            $this->assertTrue($maker->createSpatialIndex($name, 'loc')['success']);
            if ($name === 'r0') {
                $this->assertSame(['ok' => true], $maker->setRules($name, ['unique' => ['v']]));
            }
            $maker->flush($name);
            $this->assertSame(5, $maker->insert($name, array_map($record, range(70, 74)))['n']); // lines after the indexes' checkpoints
            $maker->flush($name);
        }
        unset($small, $maker);
        \noneDB::clearStaticCache();
        gc_collect_cycles();
        // (a checkpoint is a shortcut: without it the key index is made from the data, and the next writer writes one)
        $this->assertTrue(unlink($this->dbPath('r3', 'kix')));

        // Another process state: z first, then the others, then the five with everything a use can leave
        $small = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        $this->assertSame(['z'], array_column($small->find('z', ['key' => 0]), 'v'));
        for ($i = 1; $i < 130; $i++) {
            $this->assertSame(["d$i"], array_column($small->find("d$i", ['key' => 0]), 'v'));
        }
        foreach ($donors as $name => $config) {
            $db = $this->db($config + ['cacheMemoryLimit' => 0]);
            if ($name === 'r3' || $name === 'r4') {
                $this->assertSame(['v7'], array_column($db->find($name, ['key' => 7]), 'v'));
                continue;
            }
            $this->assertCount(15, $db->find($name, ['g' => 'g3']), 'through an index older than its data');
            $this->assertCount(75, $db->withinBBox($name, 'loc', 0.0, 0.0, 30.0, 3.0));
            $this->assertSame(['n' => 1], $db->update($name, [['key' => 4], ['set' => ['g' => 'g9']]]));
            $this->assertSame(25, $db->insert($name, array_map($record, range(75, 99)))['n'], 'new shards');
            $this->assertCount(20, $db->find($name, ['g' => 'g2']));
            $this->assertSame(1, $db->insert($name, $record(100))['n'], 'stays in the buffer where there is one');
        }
        $home = $this->dbPath('z', 'home');
        $this->assertCount(135, Testing::get('staticGenerations'), 'z, 129 small ones and the five');
        $this->assertArrayNotHasKey($home . 'LOCK', Testing::get('lockHandles'), 'the LOCK file of z is closed');

        // The maps of the process whose keys are paths inside a database
        $byPath = [];
        foreach (Testing::state() as $name => $value) {
            if (is_array($value) && strncmp($name, 'instance', 8) !== 0) {
                foreach ($value as $key => $unused) {
                    if (is_string($key) && strpos($key, '.ndb4/') !== false) {
                        $byPath[$name] = $key;
                        break;
                    }
                }
            }
        }
        $entries = ['staticIndexCache', 'staticFieldIndexCache', 'staticSpatialIndexCache', 'staticGlobalSpatialIndexCache'];
        $expected = array_merge($entries, ['lockHandles', 'parsedLockStates', 'staticGenerations', 'staticCurrentGenerations',
            'staticFormatRecords', 'staticMetaCache', 'staticGenerationFiles', 'staticShardFilesUpTo',
            'staticVerifiedIndexes', 'staticWritableIndexes', 'staticDataSizes', 'staticDataEpochs', 'secondaryChecked', 'tailCache',
            'staticGlobalSkip', 'staticSegWrites', 'bufferCounts', 'bufferEnds', 'cacheTouch', 'uncheckpointed', 'decodeDue']);
        sort($expected);
        $found = array_keys($byPath);
        sort($found);
        $this->assertSame($expected, $found, 'the use above fills every map that is kept by path');

        // A key of z in each of them (but the entries, which would keep z known, and the LOCK files that are open):
        // another database's key under the directory of z, as a part of its own ("#"), so that it is no key the
        // eviction of z's key index takes along
        $tick = Testing::get('cacheTick');
        $planted = [];
        foreach ($byPath as $name => $donorKey) {
            if (in_array($name, $entries, true) || $name === 'lockHandles') {
                continue;
            }
            $map = Testing::get($name);
            $value = $map[$donorKey];
            if ($name === 'tailCache') {
                $value[7] = ++$tick; // used last: the limit takes it last
            }
            $planted[$name] = $home . substr($donorKey, strpos($donorKey, '.ndb4/') + 6) . '#';
            $map[$planted[$name]] = $value;
            Testing::set($name, $map);
        }
        Testing::set('cacheTick', $tick);
        $this->assertCount(20, $planted);
        $othersBefore = count(self::mentions($this->dbPath('r1', 'home')));

        // The limit asks for a little: the oldest entry goes, the key index of z, and with it z
        Testing::set('cacheMemoryLimit', memory_get_usage() - 1);
        $this->assertSame(['d130'], array_column($small->find('d130', ['key' => 0]), 'v'));
        $this->assertLessThan(136, count(Testing::get('staticGenerations')), 'the process forgot databases');
        foreach ($planted as $name => $key) {
            $this->assertArrayNotHasKey($key, Testing::get($name), "$name: the key of z that was put there");
        }
        $this->assertSame([], self::mentions($home), 'what the process still keeps of z, the paths its instances worked out from the name included');
        $this->assertSame($othersBefore, count(self::mentions($this->dbPath('r1', 'home'))), 'a database it used last is kept as it was');
        $this->assertSame(['z'], array_column($small->find('z', ['key' => 0]), 'v'), 'and z is what it was');
    }

    /**
     * @test docs/ARCHITECTURE.md "What a process knows of a database": databases are forgotten "when its last lock is
     * released", not between the segments of an operation (where the entries of the segments it finished go): at the
     * end of a scan over twenty shards, with its lock still held, the process knows every database it knew before
     */
    public function databasesAreForgottenWhenTheLastLockIsReleasedNotBefore(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to look at the process inside a lock session');
        $maker = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($i = 0; $i < 140; $i++) {
            $this->assertSame(1, $maker->insert("idle$i", ['v' => $i])['n']);
        }
        $wideConfig = ['shardingEnabled' => true, 'shardSize' => 5];
        $this->assertSame(100, $this->db($wideConfig + ['cacheMemoryLimit' => 0])->insert('wide', array_fill(0, 100, ['g' => 'x']))['n']);
        unset($maker);
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        for ($i = 0; $i < 140; $i++) {
            $this->assertSame([$i], array_column($db->find("idle$i", ['key' => 0]), 'v'));
        }
        $this->assertCount(140, self::databasesHeld());

        // Over the limit from here on: a scan over the twenty shards of another database
        $wide = $this->db($wideConfig + ['cacheMemoryLimit' => 1]);
        $inside = null;
        Testing::set('sessionHook', function ($at, $dbname) use (&$inside) {
            if ($at === 'end' && $dbname === 'wide') {
                $inside = [count(self::databasesHeld()), Testing::get('indexStats')['evictionsBetween']];
            }
        });
        $between = Testing::get('indexStats')['evictionsBetween'];
        try {
            $this->assertCount(100, $wide->find('wide', ['g' => 'x']));
        } finally {
            Testing::set('sessionHook', null);
        }
        $this->assertGreaterThan($between, $inside[1], 'the scan dropped entries between its segments');
        $this->assertSame(141, $inside[0], 'at its end, with the lock still held, the process knew every database');
        $held = self::databasesHeld();
        $this->assertCount(64, $held, 'after the lock was released: the 64 used last');
        $this->assertContains($this->dbPath('wide', 'home'), $held);
        $this->assertNotContains($this->dbPath('idle0', 'home'), $held);
    }

    /**
     * The databases the process holds anything of, outside what is worked out from their names alone (the memos
     * with a bound of their own) and their open LOCK files: their directories. Two things of the process are no
     * part of that and may be left by a test that ran before in the same process (clearStaticCache() rightly leaves
     * them): the report of the last failed sync (getDurability()['lastSyncError'], one value with a file's path),
     * and what readers found for the next writer to log (pendingRecoveryEvents, by LOCK file).
     * @return string[]
     */
    private static function databasesHeld(): array
    {
        $homes = [];
        $walk = function ($value) use (&$walk, &$homes) {
            if (is_string($value)) {
                if (preg_match('~^(.*[0-9a-f]{32}\.ndb4/)~', $value, $m) === 1) {
                    $homes[$m[1]] = true;
                }
            } elseif (is_array($value)) {
                foreach ($value as $key => $inner) {
                    if (is_string($key) && preg_match('~^(.*[0-9a-f]{32}\.ndb4/)~', $key, $m) === 1) {
                        $homes[$m[1]] = true;
                    }
                    $walk($inner);
                }
            }
        };
        foreach (Testing::state() as $name => $value) {
            if (preg_match('/^instance \d+: (dbHomes|lockPaths|genPaths)$|^lockHandles$|^turnstiles$|^lastSyncError$/', $name) !== 1) {
                $walk($name === 'pendingRecoveryEvents' ? [] : $value);
            }
        }
        return array_keys($homes);
    }

    /**
     * @test docs/ARCHITECTURE.md "What a process knows of a database", docs/CONFIGURATION.md "Many databases": over
     * the limit a process forgets the databases it holds nothing else of, except the 64 it used last; it never
     * knows more than 128 of them that way. A database it comes back to is opened as by a new process: it answers
     * and takes writes as before.
     */
    public function aProcessOverItsLimitForgetsTheDatabasesItHoldsNothingOf(): void
    {
        $config = ['shardingEnabled' => false];
        $maker = $this->db($config + ['cacheMemoryLimit' => 0]);
        $count = 200;
        for ($i = 0; $i < $count; $i++) {
            $this->assertSame(2, $maker->insert("many$i", [['v' => "a$i", 'g' => 'x'], ['v' => "b$i", 'g' => 'y']])['n']);
            $this->assertTrue($maker->createFieldIndex("many$i", 'g')['success']);
        }
        // ... and four that have everything a database can have: shards, a global index, R-trees, rules, a write buffer
        $rich = [
            ['shardingEnabled' => true, 'shardSize' => 20], ['shardingEnabled' => true, 'shardSize' => 20, 'bufferEnabled' => true],
            ['shardingEnabled' => false, 'bufferEnabled' => true], ['shardingEnabled' => true, 'shardSize' => 20],
        ];
        foreach ($rich as $n => $richConfig) {
            $this->useDatabase($this->db($richConfig + ['cacheMemoryLimit' => 0]), "rich$n");
        }
        unset($maker);
        \noneDB::clearStaticCache();
        $this->assertSame([], self::databasesHeld(), 'a process that holds nothing');

        // Without a limit a process keeps what it knows of every database it has used
        $db = $this->db($config + ['cacheMemoryLimit' => 0]);
        for ($i = 0; $i < $count; $i++) {
            $this->assertSame([1], array_column($db->find("many$i", ['g' => 'y']), 'key'));
        }
        $this->assertCount($count, self::databasesHeld(), 'no limit: nothing is forgotten');
        unset($db);
        \noneDB::clearStaticCache();

        // With the smallest limit every entry goes when the lock is released: the databases go with them
        $db = $this->db($config + ['cacheMemoryLimit' => 1]);
        $most = 0;
        for ($i = 0; $i < $count; $i++) {
            $this->assertSame([1], array_column($db->find("many$i", ['g' => 'y']), 'key'));
            $this->assertSame(['n' => 1], $db->update("many$i", [['key' => 0], ['set' => ['g' => 'z']]]));
            if ($i % 10 === 5 && $i < 40) {
                $n = intdiv($i, 10);
                $richDb = $this->db($rich[$n] + ['cacheMemoryLimit' => 1]);
                $this->assertCount(14, $richDb->find("rich$n", ['g' => 'g3']));
                $this->assertCount(70, $richDb->withinBBox("rich$n", 'loc', 0.0, 0.0, 30.0, 3.0));
                $this->assertSame(1, $richDb->insert("rich$n", ['v' => 'more', 'g' => 'g3', 'loc' => ['type' => 'Point', 'coordinates' => [13.0, 1.5]]])['n']);
                $this->assertSame(71, $richDb->count("rich$n"));
                unset($richDb);
            }
            if ($i % 16 === 15 || $i === 127) {
                $most = max($most, count(self::databasesHeld()));
            }
        }
        $this->assertLessThanOrEqual(128, $most, 'never more than 128 databases');
        $this->assertGreaterThan(100, $most, 'and it was looked at while the process knew many');
        // ... and what the instance worked out from the names of the forgotten ones went with them
        foreach (['dbHomes', 'lockPaths', 'genPaths'] as $memo) {
            $this->assertLessThanOrEqual(128, count(Testing::getOf($db, $memo)), "$memo of the instance");
            $this->assertArrayHasKey('many199', Testing::getOf($db, $memo), "$memo: the database used last");
            $this->assertArrayNotHasKey('many0', Testing::getOf($db, $memo), "$memo: the first one");
        }
        $held = self::databasesHeld();
        $this->assertGreaterThanOrEqual(64, count($held), 'the 64 used last stay');
        for ($i = $count - 64; $i < $count; $i++) {
            $this->assertContains($this->dbPath("many$i", 'home'), $held, "many$i was among the 64 used last");
        }
        $this->assertNotContains($this->dbPath('many0', 'home'), $held, 'the first one is forgotten');
        foreach ($rich as $n => $richConfig) {
            $this->assertNotContains($this->dbPath("rich$n", 'home'), $held, "rich$n is forgotten");
            $this->assertSame([], self::mentions($this->dbPath("rich$n", 'home') . 'generations/'), "nothing of the files of rich$n");
        }

        // The forgotten ones are what they were
        foreach ([0, 1, 63, 64, 100, 135, 136, 199] as $i) {
            $this->assertSame([['v' => "a$i", 'g' => 'z', 'key' => 0]], $db->find("many$i", ['g' => 'z']));
            $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert("many$i", ['v' => "c$i", 'g' => 'y']));
            $this->assertSame([1, 2], array_column($db->find("many$i", ['g' => 'y']), 'key'));
            $this->assertSame(3, $db->count("many$i"));
        }
        foreach ($rich as $n => $richConfig) {
            $richDb = $this->db($richConfig + ['cacheMemoryLimit' => 1]);
            $this->assertCount(15, $richDb->find("rich$n", ['g' => 'g3']));
            $this->assertCount(71, $richDb->withinBBox("rich$n", 'loc', 0.0, 0.0, 30.0, 3.0));
            $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"more\""], $richDb->insert("rich$n", ['v' => 'more']));
        }
        $check = $this->db($config + ['cacheMemoryLimit' => 0]);
        foreach (['many0', 'many64', 'many199', 'rich0', 'rich1', 'rich2', 'rich3'] as $name) {
            $this->assertTrue($check->checkIntegrity($name)['ok'], $name);
        }
    }
}
