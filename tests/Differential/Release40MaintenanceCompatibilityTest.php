<?php

namespace noneDB\Tests\Differential;

/**
 * The round trip of Release40CompatibilityTest (plan §7, U1) the other way round, and the operations it does not
 * reach: a store and databases the current engine made, served by the released 4.0.0; a switch to shards the current
 * engine did, whose checkpoints count what the shards' lines say (4.0.0 wrote the whole range); a compaction of a
 * database of one file by either engine; a database dropped by one engine and made again by the other; backups of
 * one engine restored by the other, over a database and into a name that is free; a key one engine rotated or
 * registered, used by the other. After every step both engines see what the model holds.
 */
class Release40MaintenanceCompatibilityTest extends Release40TestCase
{
    /** @var int the turns taken so far (each writes other values) */
    private $turns = 0;
    /** @var array<string, array> backup directory => [the records, the next key] of the database when it was taken */
    private $backups = [];
    /** @var array<string, bool> the databases that exist */
    private $exists = [];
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

    private function backupDir(): string
    {
        return $this->outside[] = sys_get_temp_dir() . '/nonedb_release_backup_' . bin2hex(random_bytes(6));
    }

    protected static function moreOperations(): string
    {
        return <<<'PHP'
function ($db, $name, $op) {
    switch ($op[0]) {
        case 'backup':
            $db->backup($name, $op[1]);
            return ['n' => true];
        case 'restore':
            return ['n' => $db->restore($op[1], $name, [])['nextKey']];
        case 'drop':
            return ['n' => $db->dropDB($name)['success']];
        case 'rotate':
            return ['n' => noneDB::migrateKey($op[1], $op[2], $op[3])['success']];
        case 'register':
            return ['n' => noneDB::registerKey($op[1], $op[2], $op[3])['success']];
        case 'opens':
            // ['opens', configuration]: whether an instance of that configuration reaches the database
            try {
                (new noneDB($op[1]))->count($name);
                return ['n' => 'opens'];
            } catch (\RuntimeException $e) {
                return ['n' => $e->getCode()];
            }
    }
    throw new \LogicException('no operation ' . $op[0]);
}
PHP;
    }

    protected function applyOther(string $name, array $op)
    {
        switch ($op[0]) {
            case 'backup':
                $this->backups[$op[1]] = [$this->model[$name], $this->next[$name]];
                return true;
            case 'restore':
                // docs/BACKUP_RESTORE.md: the records of the backup; over a database the keys it handed out since are
                // not handed out again, a name that is free gets the backup's next key
                [$records, $next] = $this->backups[$op[1]];
                $this->next[$name] = empty($this->exists[$name]) ? $next : max($next, $this->next[$name]);
                $this->model[$name] = $records;
                $this->exists[$name] = true;
                return $this->next[$name];
            case 'drop':
                $this->model[$name] = [];
                $this->next[$name] = 0;
                $this->exists[$name] = false;
                return true;
            case 'opens':
                return $op[2]; // the answer the scenario expects of that configuration
        }
        return parent::applyOther($name, $op);
    }

    protected function apply(string $name, array $ops): array
    {
        $answers = parent::apply($name, $ops);
        if ($this->model[$name] !== []) {
            $this->exists[$name] = true;
        }
        return $answers;
    }

    private static function record(int $i, string $tag): array
    {
        return ['email' => "$tag$i@example.com", 'n' => $i, 'group' => $i % 5,
            'loc' => ['type' => 'Point', 'coordinates' => [20 + ($i % 30) / 10, 40 + ($i % 7) / 10]]];
    }

    protected function probes(string $name): array
    {
        $records = $this->model[$name];
        $first = reset($records);
        $last = end($records);
        return [
            'by' => [['email', $first['email']], ['email', $last['email']], ['email', 'nobody@example.com'], ['group', 3], ['n', $last['n']], ['n', -424242]],
            // edges between the grid's lines (the records lie on tenths of a degree)
            'box' => [[19.95, 39.95, 21.05, 40.35], [22.45, 40.55, 23.05, 40.65], [0.0, 0.0, 10.0, 10.0], [10.0, 30.0, 30.0, 50.0]],
            'near' => [],
        ];
    }

    /** The operations of one turn on a database, by what the model holds */
    private function turn(string $name, string $tag): array
    {
        $this->turns++;
        $keys = array_keys($this->model[$name]);
        $base = $this->next[$name];
        $ops = [['insert', array_map(function ($i) use ($tag) {
            return self::record($i, $tag);
        }, range($base, $base + 11))], ['insert', self::record($base + 500, $tag)]];
        foreach (array_slice($keys, 2, 3) as $key) {
            $ops[] = ['update', ['key' => $key], ['n' => 100000 * $this->turns + $key, 'email' => "$tag-$key@example.com"]];
        }
        foreach (array_slice($keys, 9, 2) as $key) {
            $ops[] = ['delete', ['key' => $key]];
        }
        $ops[] = ['update', ['group' => 2], ['touched' => $tag . $this->turns]];
        return $ops;
    }

    private function turns(array $specs, string $tag): array
    {
        $ops = [];
        foreach (array_keys($specs) as $name) {
            $ops[$name] = $this->turn($name, $tag);
        }
        return $ops;
    }

    /**
     * @test The store and the databases are made by the current engine (one of one file, one of shards, one with a
     * write buffer a killed process left); 4.0.0 reads them first, then they take turns; a compaction of the database
     * of one file by each engine; each engine drops a database the other one makes again
     */
    public function whatTheCurrentEngineMadeIsServedBy40(): void
    {
        $old = self::release();
        $plain = $this->testDbDir . 'plain/';
        $buffer = $this->testDbDir . 'buffer/';
        $base = ['secretKey' => self::SECRET, 'autoCreateDB' => true, 'shardSize' => 20];
        $specs = [
            'single' => [$base + ['dbDir' => $plain, 'shardingEnabled' => false], false],
            'sharded' => [$base + ['dbDir' => $plain, 'shardingEnabled' => true], true],
            'buffered' => [$base + ['dbDir' => $buffer, 'shardingEnabled' => false, 'bufferEnabled' => true], false],
        ];
        $build = [];
        foreach (array_keys($specs) as $name) {
            $ops = [['insert', array_map(function ($i) {
                return self::record($i, 'a');
            }, range(0, 69))]];
            if ($name !== 'buffered') {
                array_push($ops, ['fieldIndex', 'email'], ['fieldIndex', 'group'], ['spatialIndex', 'loc']);
            }
            foreach ([4, 21, 44] as $key) {
                $ops[] = ['update', ['key' => $key], ['n' => -$key - 1, 'email' => "u$key@example.com"]];
            }
            $ops[] = ['delete', ['key' => [7, 25, 26, 59]]];
            $ops[] = ['delete', ['group' => 4]];
            $build[$name] = $ops;
        }
        $this->assertSees(null, $specs, 'making the store and the databases', $build);
        $left = [['insert', [self::record(900, 'k'), self::record(901, 'k')]]];
        $this->assertSame(['buffered' => $this->apply('buffered', $left)], $this->engine(null, ['buffered' => ['config' => $specs['buffered'][0], 'ops' => $left, 'probes' => null]], true)['n']);
        clearstatcache();
        $this->assertCount(1, glob($buffer . '*.ndb4/generations/*/buffer/pending.jsonl'), 'the buffer the killed process left');

        $this->assertSees($old, $specs, 'reading what the current engine made');
        foreach ([1, 2] as $round) {
            $ops = $this->turns($specs, "o$round");
            if ($round === 1) {
                $ops['single'][] = ['compact'];
            }
            $this->assertSees($old, $specs, "writing, round $round", $ops);
            $this->assertSees(null, $specs, "reading what 4.0.0 wrote, round $round");
            $ops = $this->turns($specs, "w$round");
            if ($round === 2) {
                $ops['single'][] = ['compact'];
            }
            $this->assertSees(null, $specs, "writing, round $round", $ops);
            $this->assertSees($old, $specs, "reading what the current engine wrote, round $round");
        }

        // A database one engine drops is made again by the other, under the same name
        $again = function (string $tag, int $count): array {
            return [['insert', array_map(function ($i) use ($tag) {
                return self::record($i, $tag);
            }, range(0, $count - 1))], ['fieldIndex', 'email']];
        };
        $this->assertSees($old, ['single' => $specs['single']], '4.0.0 dropping its database of one file and making it again', ['single' => array_merge([['drop']], $again('x', 9))]);
        $this->assertSees(null, ['sharded' => $specs['sharded']], 'the current engine dropping the sharded database and making it again', ['sharded' => array_merge([['drop']], $again('y', 25))]);
        $this->assertSees(null, $specs, 'the current engine reading both');
        $this->assertSees($old, $specs, '4.0.0 reading both');
        $this->assertSees(null, ['single' => $specs['single']], 'the current engine dropping the database of one file and making it again', ['single' => array_merge([['drop']], $again('z', 11))]);
        $this->assertSees($old, ['sharded' => $specs['sharded']], '4.0.0 dropping the sharded database and making it again', ['sharded' => array_merge([['drop']], $again('v', 27))]);
        $this->assertSees($old, $specs, '4.0.0 reading both again');
        $this->assertSees(null, $specs, 'the current engine reading both again');
    }

    /**
     * @test A database of one file that 4.0.0 wrote, with the highest keys of two shard ranges deleted, is switched
     * to shards by the current engine: its checkpoints count what each shard's lines say, less than the shard size
     * (4.0.0 wrote the size: docs/STORAGE_FORMAT.md §6.4). 4.0.0 reads and writes that database, also the shards
     * whose lines end early
     */
    public function aSwitchToShardsByTheCurrentEngineServes40(): void
    {
        $old = self::release();
        $config = ['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true, 'shardSize' => 50];
        $one = ['sw' => [$config + ['shardingEnabled' => false], false]];
        $shards = ['sw' => [$config + ['shardingEnabled' => true], true]];
        $this->assertSees($old, $one, 'making a database of one file', ['sw' => [
            ['insert', array_map(function ($i) {
                return self::record($i, 'a');
            }, range(0, 219))],
            ['fieldIndex', 'email'], ['spatialIndex', 'loc'],
            ['delete', ['key' => range(44, 49)]],
            ['delete', ['key' => range(190, 199)]],
        ]]);
        $this->assertSees(null, $shards, 'switching it to shards', ['sw' => [['toShards']]]);
        clearstatcache();
        $this->assertCount(5, glob($this->testDbDir . '*.ndb4/generations/*/segments/s*.jsonl'), 'five shards');
        $this->assertSees($old, $shards, 'reading the shards the current engine made');
        // writes into the shards whose lines end before their range, and into the last one
        $this->assertSees($old, $shards, 'writing into them', ['sw' => [
            ['insert', array_map(function ($i) {
                return self::record($i, 'o');
            }, range(220, 226))],
            ['update', ['key' => 10], ['n' => 1010]],
            ['update', ['key' => 43], ['email' => 'last-of-shard-0@example.com']],
            ['update', ['key' => 160], ['n' => 1160]],
            ['delete', ['key' => 189]],
            ['delete', ['key' => 100]],
            ['compact'],
        ]]);
        $this->assertSees(null, $shards, 'reading what 4.0.0 wrote');
        $this->assertSees(null, $shards, 'writing', ['sw' => $this->turn('sw', 'w')]);
        $this->assertSees($old, $shards, 'reading what the current engine wrote');
    }

    public static function layouts(): array
    {
        return ['one file' => [['shardingEnabled' => false]], 'shards' => [['shardingEnabled' => true, 'shardSize' => 20]]];
    }

    /**
     * @test A backup one engine took is restored by the other: over the database (the keys handed out since are not
     * handed out again) and into a name that is free (the backup's next key). docs/BACKUP_RESTORE.md
     * @dataProvider layouts
     */
    public function backupsOfOneEngineAreRestoredByTheOther(array $layout): void
    {
        $old = self::release();
        $specs = ['bk' => [['secretKey' => self::SECRET, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true] + $layout, $layout['shardingEnabled']]];
        $by40 = $this->backupDir();
        $byCurrent = $this->backupDir();
        $more = function (string $tag, int $count): array {
            $base = $this->next['bk'];
            return ['insert', array_map(function ($i) use ($tag) {
                return self::record($i, $tag);
            }, range($base, $base + $count - 1))];
        };
        $this->assertSees($old, $specs, 'making the database and its backup', ['bk' => [
            ['insert', array_map(function ($i) {
                return self::record($i, 'a');
            }, range(0, 29))],
            ['fieldIndex', 'email'], ['spatialIndex', 'loc'],
            ['delete', ['key' => [3, 28, 29]]],
            ['backup', $by40],
        ]]);
        $this->assertSame(30, $this->backups[$by40][1]);

        // the current engine writes on, then loads the backup 4.0.0 took
        $this->assertSees(null, $specs, 'writing after the backup', ['bk' => [$more('w', 6), ['update', ['key' => 4], ['n' => 404]], ['delete', ['key' => 5]]]]);
        $this->assertSame(36, $this->next['bk']);
        $this->assertSees(null, $specs, 'restoring the backup of 4.0.0', ['bk' => [['restore', $by40]]]);
        $this->assertSame([36, 27], [$this->next['bk'], count($this->model['bk'])], 'the records of the backup, the keys handed out since stay used');
        $this->assertSees($old, $specs, 'reading what the current engine restored');

        // the current engine's backup, loaded by 4.0.0 over what 4.0.0 wrote since
        $this->assertSees(null, $specs, 'writing and taking a backup', ['bk' => [$more('x', 4), ['backup', $byCurrent]]]);
        $this->assertSees($old, $specs, 'writing after that backup', ['bk' => [$more('o', 5), ['delete', ['key' => 6]]]]);
        $this->assertSees($old, $specs, 'restoring the backup of the current engine', ['bk' => [['restore', $byCurrent]]]);
        $this->assertSame([45, 31], [$this->next['bk'], count($this->model['bk'])]);
        $this->assertSees(null, $specs, 'reading what 4.0.0 restored');

        // into a name that is free: each engine drops, the other loads the backup of the first
        $drop = function (?string $release) use ($specs): void {
            $this->assertSame(['bk' => $this->apply('bk', [['drop']])], $this->engine($release, ['bk' => ['config' => $specs['bk'][0], 'ops' => [['drop']], 'probes' => null]])['n']);
        };
        $drop(null);
        $this->assertSees($old, $specs, 'restoring its own backup into the name the current engine freed', ['bk' => [['restore', $by40]]]);
        $this->assertSame([30, 27], [$this->next['bk'], count($this->model['bk'])], 'a free name gets the backup\'s next key');
        $this->assertSees(null, $specs, 'reading it');
        $drop($old);
        $this->assertSees(null, $specs, 'restoring its own backup into the name 4.0.0 freed', ['bk' => [['restore', $byCurrent]]]);
        $this->assertSame([40, 31], [$this->next['bk'], count($this->model['bk'])]);
        $this->assertSees($old, $specs, 'reading it');
        $this->assertSees($old, $specs, 'writing into it', ['bk' => $this->turn('bk', 'o')]);
        $this->assertSees(null, $specs, 'reading at the end');
    }

    /**
     * @test A key rotated by one engine opens the store in the other, and the key before it opens it no more
     * (`KEY_NOT_REGISTERED`); a key one engine registers beside it has databases of its own in the other
     */
    public function aKeyRotatedOrRegisteredByOneEngineServesTheOther(): void
    {
        $old = self::release();
        $dir = $this->testDbDir;
        $keys = [self::SECRET, 'rotated-once-5c1f0e7a9b3d4c6e8f0a1b2c3d4e5f60', 'rotated-twice-0a1b2c3d4e5f60715c1f0e7a9b3d4c6e', 'another-application-7e6d5c4b3a291807f6e5d4c3b2a19080'];
        $config = function (string $key) use ($dir): array {
            return ['secretKey' => $key, 'dbDir' => $dir, 'autoCreateDB' => true, 'shardingEnabled' => false];
        };
        $spec = function (string $key) use ($config): array {
            return ['k' => [$config($key), false]];
        };
        $this->assertSees($old, $spec($keys[0]), 'making the database', ['k' => [
            ['insert', array_map(function ($i) {
                return self::record($i, 'a');
            }, range(0, 11))],
            ['fieldIndex', 'email'],
        ]]);
        // the current engine rotates the key 4.0.0 made the store with
        $this->assertSame(['k' => [true]], $this->engine(null, ['k' => ['config' => $config($keys[0]), 'ops' => [['rotate', $dir, $keys[0], $keys[1]]], 'probes' => null]])['n']);
        $this->assertSees($old, $spec($keys[1]), 'opening with the key the current engine rotated to', ['k' => array_merge($this->turn('k', 'o'), [['opens', $config($keys[0]), \noneDB::KEY_NOT_REGISTERED]])]);
        $this->assertSees(null, $spec($keys[1]), 'the current engine with that key', ['k' => [['opens', $config($keys[0]), \noneDB::KEY_NOT_REGISTERED]]]);
        // 4.0.0 rotates again
        $this->assertSame(['k' => [true]], $this->engine($old, ['k' => ['config' => $config($keys[1]), 'ops' => [['rotate', $dir, $keys[1], $keys[2]]], 'probes' => null]])['n']);
        $this->assertSees(null, $spec($keys[2]), 'opening with the key 4.0.0 rotated to', ['k' => array_merge($this->turn('k', 'w'), [['opens', $config($keys[1]), \noneDB::KEY_NOT_REGISTERED]])]);
        $this->assertSees($old, $spec($keys[2]), '4.0.0 with that key', ['k' => [['opens', $config($keys[1]), \noneDB::KEY_NOT_REGISTERED]]]);

        // a second key beside it, registered by the current engine: its databases are its own
        $this->assertSame(['k' => [true]], $this->engine(null, ['k' => ['config' => $config($keys[2]), 'ops' => [['register', $dir, $keys[2], $keys[3]]], 'probes' => null]])['n']);
        $this->assertSees($old, ['mine' => [$config($keys[3]), false]], '4.0.0 with the registered key', ['mine' => [['insert', [self::record(0, 'm'), self::record(1, 'm')]]]]);
        $this->assertSees(null, ['mine' => [$config($keys[3]), false]], 'the current engine with the registered key', ['mine' => [['insert', self::record(2, 'm')]]]);
        $this->assertSees($old, $spec($keys[2]), 'the first key still serves its database in 4.0.0');
        $this->assertSees(null, $spec($keys[2]), 'and in the current engine');
        clearstatcache();
        $this->assertCount(2, glob($dir . '*.ndb4'), 'two databases, one per key');
    }
}
