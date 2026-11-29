<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * What a process knows of the optional files of a database's generation (shards.json, rules, indexes.json:
 * docs/STORAGE_FORMAT.md §5.1) is one number per generation, and it follows every change of those files: this
 * process's own, another instance's, another process's, a database dropped and made again, a restore, the switch to
 * shards. A database that has none of them needs no rules service, no index service and no record of either.
 */
class GenerationFilesTest extends RegressionTestCase
{
    /** No rules */
    private const NONE = ['unique' => [], 'ttl' => null, 'schema' => null];

    /** @var string[] backup directories outside dbDir */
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
        return ['single' => [['shardingEnabled' => false]], 'sharded' => [['shardingEnabled' => true, 'shardSize' => 3]]];
    }

    private function fill(\noneDB $db, string $name, int $count = 8): void
    {
        $this->assertSame($count, $db->insert($name, array_map(function ($i) {
            return ['v' => "v$i", 'n' => $i];
        }, range(0, $count - 1)))['n']);
    }

    /** What the process knows of the files of the generation database $name is in */
    private function known(string $name): ?int
    {
        return Testing::get('staticGenerationFiles')[$this->dbPath($name, 'gen')] ?? null;
    }

    /** The entries of a process-wide cache that belong to database $name */
    private function heldOf(string $cache, string $name): array
    {
        $home = $this->dbPath($name, 'home');
        return array_values(array_filter(array_map('strval', array_keys(Testing::get($cache))), function ($key) use ($home) {
            return strncmp($key, $home, strlen($home)) === 0;
        }));
    }

    /**
     * @test A database without rules and indexes is known by one number: every file was looked for once and is not
     * there (1 shards.json, 4 rules, 16 indexes.json; a sharded database has its shards.json: 2). No record of
     * rules, no index list and no path of a file that is not there is kept for it.
     * @dataProvider layouts
     */
    public function aPlainDatabaseIsKnownByOneNumber(array $config): void
    {
        $sharded = $config['shardingEnabled'];
        $this->fill($this->db($config), 'p');
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame(['n' => 1, 'keys' => [8]], $db->insert('p', ['v' => 'v8', 'n' => 8]));
        $this->assertSame(['n' => 1], $db->update('p', [['key' => 1], ['set' => ['n' => 10]]]));
        $this->assertSame(['n' => 1], $db->update('p', [['v' => 'v4'], ['inc' => ['n' => 1]]]));
        $this->assertSame(['n' => 1], $db->delete('p', ['key' => 0]));
        $this->assertSame([3], array_column($db->find('p', ['key' => 3]), 'key'));
        $this->assertSame([5], array_column($db->find('p', ['v' => 'v5']), 'key'));
        $this->assertSame(8, $db->count('p'));
        $this->assertSame($sharded, $db->getShardInfo('p')['sharded']);

        $gen = $this->dbPath('p', 'gen');
        $this->assertSame([$gen], $this->heldOf('staticGenerationFiles', 'p'), 'one entry, of the generation in use');
        $this->assertSame($sharded ? 1 + 2 + 4 + 16 : 1 + 4 + 16, $this->known('p'));
        $this->assertSame($sharded ? [$gen . 'shards.json'] : [], $this->heldOf('staticMetaCache', 'p'), 'no record of rules');
        $this->assertSame([], $this->heldOf('staticFieldIndexCache', 'p'), 'no index list');
        $paths = Testing::getOf($db, 'genPaths')['p']['f'] ?? [];
        $this->assertSame($sharded ? ['shards.json'] : [], array_values(array_intersect(['shards.json', 'rules', 'indexes.json'], array_keys($paths))), 'no path of a file that is not there');
        $this->assertSame([], array_values(array_intersect(['rules', 'fieldIndex', 'globalFieldIndex', 'secondary', 'rtree', 'buffer'], Testing::services($db))), 'no rules, index or buffer service');
    }

    /**
     * @test The first find by a field in a new process asks the disk once for each optional file it needs (shards.json,
     * indexes.json; a read needs no rules): with an index, its list is read without a second look at the file, and
     * the next find looks at none. Without an index it is the same two looks and no index list.
     * @dataProvider layouts
     */
    public function aFirstFindLooksOnceForEachFileItNeeds(array $config): void
    {
        foreach (['indexed' => true, 'plain' => false] as $name => $indexed) {
            $db = $this->db($config);
            $this->fill($db, $name, 12);
            if ($indexed) {
                $this->assertTrue($db->createFieldIndex($name, 'v')['success']);
            }
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $before = Testing::get('indexStats')['fileLooks'];
            $this->assertSame([7], array_column($db->find($name, ['v' => 'v7']), 'key'), $name);
            $this->assertSame(2, Testing::get('indexStats')['fileLooks'] - $before, "$name: shards.json and indexes.json, once each");
            $this->assertSame([3], array_column($db->find($name, ['v' => 'v3']), 'key'), $name);
            $this->assertSame(2, Testing::get('indexStats')['fileLooks'] - $before, "$name: the next find looks at none");
            $this->assertSame($indexed ? ['v'] : [], $db->getFieldIndexes($name)['fields'], $name);
        }
    }

    /**
     * @test A read of these small databases has no derived file to write (no checkpoint past its threshold, no global
     * index to stamp again), so it makes no service that writes files (FileIO: every write to a database file goes
     * through it, ARCHITECTURE.md "Concurrency, rollback, recovery"): in a new instance after clearStaticCache(), finds
     * by field and by key and a count, with an index and without, on a single and on a sharded database (whose
     * shards.json the reads read)
     * @dataProvider layouts
     */
    public function aReadMakesNoServiceThatWritesFiles(array $config): void
    {
        foreach (['indexed' => true, 'plain' => false] as $name => $indexed) {
            $db = $this->db($config);
            $this->fill($db, $name, 12);
            if ($indexed) {
                $this->assertTrue($db->createFieldIndex($name, 'v')['success']);
            }
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $this->assertSame([7], array_column($db->find($name, ['v' => 'v7']), 'key'), $name);
            $this->assertSame([3], array_column($db->find($name, ['key' => 3]), 'key'), $name);
            $this->assertSame(12, $db->count($name), $name);
            $this->assertNotContains('io', Testing::services($db), "$name: a read made the service that writes files");
        }
    }

    /**
     * @test The index list is a file (STORAGE_FORMAT.md §5.1: absent = no indexes): a directory in its place is no
     * list, as 4.0.0 reads it, and the finds answer from the records
     * @dataProvider layouts
     */
    public function aDirectoryInPlaceOfTheIndexListIsNoList(array $config): void
    {
        $this->withoutCacheCheck('a directory is planted where indexes.json belongs');
        $db = $this->db($config);
        $this->fill($db, 'd', 12);
        $this->assertTrue($db->createFieldIndex('d', 'v')['success']);
        $list = $this->dbPath('d', 'indexes');
        $this->assertFileExists($list);
        unlink($list);
        mkdir($list);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame([], $db->getFieldIndexes('d')['fields']);
        $this->assertSame([7], array_column($db->find('d', ['v' => 'v7']), 'key'));
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame([7], array_column($db->find('d', ['v' => 'v7']), 'key'));
        $this->assertSame([], $db->getFieldIndexes('d')['fields']);
        rmdir($list);
    }

    /**
     * @test A directory in place of shards.json is no "not sharded" (fail-closed opening, STORAGE_FORMAT.md): the
     * shards' metadata can't be read, and a read fails instead of answering from a main segment that is not there
     */
    public function aDirectoryInPlaceOfShardsJsonFailsClosed(): void
    {
        $this->withoutCacheCheck('a directory is planted where shards.json belongs');
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $this->fill($this->db($config), 's', 8);
        $meta = $this->dbPath('s', 'shards');
        $this->assertFileExists($meta);
        unlink($meta);
        mkdir($meta);
        \noneDB::clearStaticCache();
        try {
            $this->db($config)->find('s', ['v' => 'v7']);
            $this->fail('a read of a sharded database without its metadata answered');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unreadable', $e->getMessage());
        } finally {
            rmdir($meta);
        }
    }

    /**
     * @test Rules another instance of the process sets or removes apply to the very next write of this one
     * @dataProvider layouts
     */
    public function rulesOfAnotherInstanceApplyAtOnce(array $config): void
    {
        $a = $this->db($config);
        $b = $this->db($config);
        $this->fill($a, 'g');
        $this->assertSame(['n' => 1], $a->update('g', [['key' => 1], ['set' => ['n' => 10]]]));
        $this->assertSame(0, $this->known('g') & 8, 'a knows: no rules');

        $this->assertSame(['ok' => true], $b->setRules('g', ['unique' => ['v']]));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $a->insert('g', ['v' => 'v2']));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $a->update('g', [['key' => 1], ['set' => ['v' => 'v2']]]));
        $this->assertSame(['unique' => ['v'], 'ttl' => null, 'schema' => null], $a->getRules('g'));

        $this->assertSame(['ok' => true], $b->setRules('g', []));
        $this->assertSame(['n' => 1, 'keys' => [8]], $a->insert('g', ['v' => 'v2']));
        $this->assertSame(self::NONE, $a->getRules('g'));
        $this->assertSame([2, 8], array_column($a->find('g', ['v' => 'v2']), 'key'));
        $this->assertTrue($a->checkIntegrity('g')['ok']);
    }

    /**
     * @test Rules another process sets or removes apply to the next write of this one
     * @dataProvider layouts
     */
    public function rulesOfAnotherProcessApplyToTheNextWrite(array $config): void
    {
        $a = $this->db($config);
        $this->fill($a, 'g');
        $this->assertSame(['n' => 1], $a->update('g', [['key' => 1], ['set' => ['n' => 10]]]));
        $this->assertSame(0, $this->known('g') & 8, 'this process knows: no rules');

        $this->assertSame('{"ok":true}', $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode($db->setRules("g", ["unique" => ["v"]]));'));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $a->insert('g', ['v' => 'v2']));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $a->update('g', [['key' => 1], ['set' => ['v' => 'v2']]]));

        $this->assertSame('{"ok":true}', $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode($db->setRules("g", []));'));
        $this->assertSame(['n' => 1, 'keys' => [8]], $a->insert('g', ['v' => 'v2']));
        $this->assertSame(self::NONE, $a->getRules('g'));
    }

    /**
     * @test An index another instance or another process makes is used by this one: its finds ask the index, its
     * writes keep it; and after the last index is dropped it needs none again
     * @dataProvider layouts
     */
    public function anIndexOfAnotherInstanceOrProcessIsUsed(array $config): void
    {
        foreach (['instance', 'process'] as $who) {
            $name = "i$who";
            $this->fill($this->db($config), $name, 12);
            \noneDB::clearStaticCache();
            $a = $this->db($config);
            $this->assertSame([7], array_column($a->find($name, ['v' => 'v7']), 'key'));
            $this->assertSame(['n' => 1], $a->update($name, [['key' => 1], ['set' => ['n' => 10]]]));
            $this->assertSame(0, $this->known($name) & 32, "$who: this one knows: no index");
            $this->assertSame([], array_values(array_intersect(['fieldIndex', 'globalFieldIndex', 'secondary'], Testing::services($a))), $who);

            if ($who === 'instance') {
                $this->assertTrue($this->db($config)->createFieldIndex($name, 'v')['success']);
            } else {
                $this->assertSame('true', $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode($db->createFieldIndex(' . var_export($name, true) . ', "v")["success"]);'));
            }
            $this->assertSame([7], array_column($a->find($name, ['v' => 'v7']), 'key'), $who);
            $this->assertContains('fieldIndex', Testing::services($a), "$who: the find asked the index");
            if ($config['shardingEnabled']) {
                $this->assertContains('globalFieldIndex', Testing::services($a), "$who: the find asked the global index for the shards");
            }
            $this->assertSame(['n' => 1], $a->update($name, [['key' => 7], ['set' => ['v' => 'w7']]]));
            $this->assertContains('secondary', Testing::services($a), "$who: the write looked after the index");
            $this->assertSame([], $a->find($name, ['v' => 'v7']), $who);
            $this->assertSame([7], array_column($a->find($name, ['v' => 'w7']), 'key'), $who);
            $this->assertSame(['v'], $a->getFieldIndexes($name)['fields']);
            $this->assertTrue($a->checkIntegrity($name)['ok'], $who);

            if ($who === 'instance') {
                $this->assertTrue($this->db($config)->dropFieldIndex($name, 'v')['success']);
            } else {
                $this->assertSame('true', $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode($db->dropFieldIndex(' . var_export($name, true) . ', "v")["success"]);'));
            }
            $this->assertSame([7], array_column($a->find($name, ['v' => 'w7']), 'key'), "$who: found without the index");
            $this->assertSame(16, $this->known($name) & 48, "$who: looked for again, not there");
            $this->assertSame([], $a->getFieldIndexes($name)['fields']);
        }
    }

    /**
     * @test A database dropped and made again under its name starts with nothing known: the rules, the index and the
     * layout of the one before never apply to it. In this process, and when another process did it.
     */
    public function aDatabaseMadeAgainIsNotTheOneBefore(): void
    {
        $withFiles = ['shardingEnabled' => true, 'shardSize' => 3];
        $plain = ['shardingEnabled' => false];
        foreach (['this process' => $withFiles, 'another process' => $withFiles, 'another process, the same generation' => $plain] as $who => $config) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $a = $this->db($config);
            $this->fill($a, 'g');
            $this->assertSame(['ok' => true], $a->setRules('g', ['unique' => ['v']]));
            $this->assertSame(0, $a->insert('g', ['v' => 'v2'])['n'], $who);
            $this->assertSame([2], array_column($a->find('g', ['v' => 'v2']), 'key'), $who);
            $this->assertSame($config['shardingEnabled'] ? 63 : 1 + 4 + 8 + 16 + 32, $this->known('g'), "$who: rules and an index are there");
            $home = $this->dbPath('g', 'home');

            if ($who === 'this process') {
                $this->assertTrue($a->dropDB('g')['success']);
                foreach (Testing::get('staticGenerationFiles') as $dir => $known) {
                    // what is known of a directory that is gone: at most that a file is not there
                    $this->assertSame(0, strncmp($dir, $home, strlen($home)) === 0 ? $known & (2 | 8 | 32) : 0, 'nothing of a dropped database is there');
                }
                $this->assertSame(['n' => 2, 'keys' => [0, 1]], $this->db($plain)->insert('g', [['v' => 'v2'], ['v' => 'v2']]));
            } else {
                $this->assertSame('{"n":2,"keys":[0,1]}', $this->runChild('$db = ' . $this->childDb($plain) . '; $db->dropDB("g"); echo json_encode($db->insert("g", [["v" => "v2"], ["v" => "v2"]]));'));
            }
            // the instance that knew the database before
            $this->assertSame(['n' => 1, 'keys' => [2]], $a->insert('g', ['v' => 'v2']), "$who: no rule of the database before");
            $this->assertSame([0, 1, 2], array_column($a->find('g', ['v' => 'v2']), 'key'), $who);
            $this->assertFalse($a->getShardInfo('g')['sharded'], $who);
            $this->assertSame(self::NONE, $a->getRules('g'), $who);
            $this->assertSame([], $a->getFieldIndexes('g')['fields'], $who);
            $this->assertSame(1 + 4 + 16, $this->known('g'), "$who: nothing of them is there");
            $this->assertTrue($a->checkIntegrity('g')['ok'], $who);
        }
    }

    /**
     * @test A restore brings the files of its backup: into a database the process knew as absent, and over a
     * database it knew without rules and indexes
     * @dataProvider layouts
     */
    public function aRestoreBringsItsFiles(array $config): void
    {
        $db = $this->db($config);
        $this->fill($db, 'src');
        $this->assertSame(['ok' => true], $db->setRules('src', ['unique' => ['v']]));
        $dir = $this->outside[] = sys_get_temp_dir() . '/nonedb_genfiles_backup_' . bin2hex(random_bytes(6));
        $db->backup('src', $dir);

        // absent: looked for by a write that is refused for a missing database, and by reads
        $strict = $this->db($config + ['autoCreateDB' => false]);
        $strict->insert('absent', ['v' => 'v2']);
        $strict->find('absent', ['v' => 'v2']);
        $db->restore($dir, 'absent', ['force' => true]);
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $strict->insert('absent', ['v' => 'v2']));
        $this->assertSame([2], array_column($strict->find('absent', ['v' => 'v2']), 'key'));
        $this->assertSame($config['shardingEnabled'], $strict->getShardInfo('absent')['sharded']);
        $this->assertSame(['v'], $strict->getFieldIndexes('absent')['fields']);

        // present and plain
        $this->fill($db, 'plain', 2);
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('plain', ['v' => 'v0']));
        $this->assertSame(0, $this->known('plain') & (8 | 32), 'no rules, no index');
        $db->restore($dir, 'plain', ['force' => true]);
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $db->insert('plain', ['v' => 'v2']));
        $this->assertSame([2], array_column($db->find('plain', ['v' => 'v2']), 'key'));
        $this->assertSame(['v'], $db->getFieldIndexes('plain')['fields']);
        $this->assertSame(8, $db->count('plain'));
        $this->assertTrue($db->checkIntegrity('plain')['ok']);
    }

    /** @test The switch to shards carries the rules and the indexes into the new generation, and the process follows */
    public function theSwitchToShardsCarriesRulesAndIndexes(): void
    {
        $db = $this->db(['shardingEnabled' => false, 'shardSize' => 3]);
        $this->fill($db, 'g');
        $this->assertSame(['ok' => true], $db->setRules('g', ['unique' => ['v']]));
        $this->assertSame(1 + 4 + 8 + 16 + 32, $this->known('g'));
        $before = $this->dbPath('g', 'gen');
        $this->assertSame(['success' => true, 'status' => 'converted'], array_intersect_key($db->convertToSharded('g'), ['success' => 1, 'status' => 1]));
        $this->assertNotSame($before, $this->dbPath('g', 'gen'), 'a new generation');
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $db->insert('g', ['v' => 'v2']));
        $this->assertSame([2], array_column($db->find('g', ['v' => 'v2']), 'key'));
        $this->assertSame(63, $this->known('g'));
        $this->assertArrayNotHasKey($before, Testing::get('staticGenerationFiles'), 'nothing kept of the generation before');
        $this->assertSame(['ok' => true], $db->setRules('g', []));
        $this->assertSame(1 + 2 + 4 + 16 + 32, $this->known('g'), 'the rules file is gone, the index stays');
        $this->assertSame(['n' => 1, 'keys' => [8]], $db->insert('g', ['v' => 'v2']));
    }
    /**
     * @test Removing the rules, or the last index, removes a file. When that file can't be removed the call fails:
     * it used to answer as if it had worked, so this process went on without the rules (or the index) while the file
     * said otherwise to every other one.
     */
    public function aFileThatCannotBeRemovedIsNotTakenForRemoved(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory whose entries this user cannot remove');
        }
        $db = $this->db(['shardingEnabled' => false]);
        $this->fill($db, 'g');
        $this->assertSame(['ok' => true], $db->setRules('g', ['unique' => ['v']]));
        $this->assertTrue($db->createFieldIndex('g', 'n')['success']);
        $gen = $this->dbPath('g', 'gen');
        $this->assertFileExists($gen . 'rules');
        $this->assertSame(1 + 4 + 8 + 16 + 32, $this->known('g'));

        $failed = function (callable $call) use ($gen): string {
            chmod($gen, 0555);
            try {
                $call();
                return 'no failure';
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            } finally {
                chmod($gen, 0750);
                clearstatcache();
            }
        };
        $this->assertSame("noneDB: cannot remove the rules of database 'g'", $failed(function () use ($db) {
            $db->setRules('g', []);
        }));
        $this->assertFileExists($gen . 'rules');
        foreach (['this process' => $db, 'a later one' => null] as $who => $instance) {
            if ($instance === null) {
                \noneDB::clearStaticCache();
                $instance = $this->db(['shardingEnabled' => false]);
            }
            $this->assertSame(['unique' => ['v'], 'ttl' => null, 'schema' => null], $instance->getRules('g'), $who);
            $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $instance->insert('g', ['v' => 'v2']), $who);
        }
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['ok' => true], $db->setRules('g', []), 'with the directory writable again');
        $this->assertFileDoesNotExist($gen . 'rules');

        // the index list: two indexes are left (v by the rule that is gone, n), the last drop removes the file
        $this->assertSame(['n', 'v'], (function (array $fields) {
            sort($fields);
            return $fields;
        })($db->getFieldIndexes('g')['fields']));
        $this->assertTrue($db->dropFieldIndex('g', 'v')['success']);
        $this->assertFileExists($gen . 'indexes.json');
        $this->assertSame("noneDB: failed to remove the index list of database 'g'", $failed(function () use ($db) {
            $db->dropFieldIndex('g', 'n');
        }));
        $this->assertFileExists($gen . 'indexes.json');
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['n'], $db->getFieldIndexes('g')['fields'], 'the index is still listed');
        $this->assertSame([3], array_column($db->find('g', ['n' => 3]), 'key'));
        $this->assertTrue($db->dropFieldIndex('g', 'n')['success']);
        $this->assertFileDoesNotExist($gen . 'indexes.json');
        $this->assertSame(16, $this->known('g') & (16 | 32), 'the index list: looked for, not there');
        $this->assertTrue($db->checkIntegrity('g')['ok']);
    }
}
