<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * A database that is not there. docs/API.md: "A read of a database that does not exist takes no database lock (only
 * the store's, shared) and creates nothing." No lock means no state record that could tell the process later that
 * the database's files have changed. docs/ARCHITECTURE.md "What a process knows of a database" says what follows
 * from that: such a call keeps nothing by a path of the database (a process that asks names without end does not
 * grow with them), and its name is noted, so that the first session of the database drops whatever the process
 * holds of it all the same. A database that another process makes afterwards, by its first write or by a restore,
 * is then read and written as it is. (ProcessStateTest has the bound of the notes.)
 */
class AbsentDatabaseTest extends RegressionTestCase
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

    /**
     * The reads of a database that is not there, by name: what each answers is not the subject here (the reads have
     * their own tests), only that it ran
     */
    private function read(\noneDB $db, string $read, string $name): void
    {
        switch ($read) {
            case 'a query of the builder':
                $this->assertSame([], $db->query($name)->where(['n' => 5])->get());
                break;
            case 'a count of the builder':
                $this->assertSame(0, $db->query($name)->count());
                break;
            case 'a sorted query of the builder':
                $this->assertSame([], $db->query($name)->where(['n' => ['$gte' => 1]])->sort('n')->limit(2)->get());
                break;
            case 'a join that reads it':
                // docs/QUERY.md "join()": joining a database that doesn't exist attaches null and creates nothing
                $rows = $db->query('seed')->join($name, 'n', 'n')->get();
                $this->assertSame([[5, null]], array_map(function (array $row) use ($name) {
                    return [$row['n'], $row[$name]];
                }, $rows));
                break;
            case 'the index report':
                $db->getIndexInfo($name);
                break;
            case 'the rules':
                $this->assertSame(self::NONE, $db->getRules($name));
                break;
            case 'a find by a field':
                $this->assertSame([], $db->find($name, ['v' => 'v2']));
                break;
            default:
                $this->fail("no read named '$read'");
        }
    }

    public static function readsAndLayouts(): array
    {
        $cases = [];
        foreach (['a query of the builder', 'a count of the builder', 'a sorted query of the builder', 'a join that reads it',
            'the index report', 'the rules', 'a find by a field'] as $read) {
            foreach (['one file' => ['shardingEnabled' => false], 'shards' => ['shardingEnabled' => true, 'shardSize' => 3]] as $layout => $config) {
                $cases["$read, $layout"] = [$read, $config];
            }
        }
        return $cases;
    }

    /**
     * @test A process asks for a database that is not there; then another process restores a backup under that name
     * (docs/BACKUP_RESTORE.md "Into a database that doesn't exist": created with the backup's content, in one
     * commit: the shard list, the rules and the index list are there at once). The first process reads and writes
     * the database that is there: every record, the layout, the rules, the index, and its insert gets the next key
     * and is seen by a process that holds nothing.
     * @dataProvider readsAndLayouts
     */
    public function aDatabaseRestoredAfterAReadOfItsNameIsReadAsItIs(string $read, array $config): void
    {
        $dir = $this->outside[] = sys_get_temp_dir() . '/nonedb_absent_backup_' . bin2hex(random_bytes(6));
        // The source and its backup: made by another process, in this store
        $this->assertSame('8', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->insert("src", array_map(function ($i) { return ["v" => "v$i", "n" => $i]; }, range(0, 7)));
            $db->setRules("src", ["unique" => ["v"]]);
            echo $db->backup("src", ' . var_export($dir, true) . ')["records"];'));
        $db = $this->db($config);
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('seed', ['n' => 5]));

        $this->read($db, $read, 'late');
        $this->assertFalse(is_dir($this->dbPath('late', 'home')), 'the read created nothing');

        $this->assertSame('"absent" 8', $this->runChild('$db = ' . $this->childDb($config) . ';
            $r = $db->restore(' . var_export($dir, true) . ', "late", ["force" => true]);
            echo json_encode($r["target"]), " ", $r["records"];'));

        $sharded = $config['shardingEnabled'];
        $this->assertSame(8, $db->count('late'));
        $this->assertSame([2], array_column($db->find('late', ['v' => 'v2']), 'key'));
        $this->assertSame([5], array_column($db->query('late')->where(['n' => 5])->get(), 'key'));
        $this->assertSame(range(0, 7), array_column($db->find('late', 0), 'key'));
        $this->assertSame($sharded, $db->getShardInfo('late')['sharded']);
        $this->assertSame(['unique' => ['v'], 'ttl' => null, 'schema' => null], $db->getRules('late'));
        $this->assertSame(['v'], $db->getFieldIndexes('late')['fields']);
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"v2\""], $db->insert('late', ['v' => 'v2']));
        // docs/BACKUP_RESTORE.md: keys never go back; the backup handed out 0..7
        $this->assertSame(['n' => 1, 'keys' => [8]], $db->insert('late', ['v' => 'new', 'n' => 8]));
        $this->assertSame([8], array_column($db->find('late', ['v' => 'new']), 'key'));

        $this->assertSame('9 [8] true', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo $db->count("late"), " ", json_encode(array_column($db->find("late", ["v" => "new"]), "key")), " ", json_encode($db->checkIntegrity("late")["ok"]);'));
    }

    /**
     * @test A process asks for a database that is not there; then another process makes it, with a field index. The
     * first process sees the index (its queries use it), and an index it makes itself is added to the list: the
     * other one stays listed.
     * @dataProvider readsAndLayouts
     */
    public function anIndexOfADatabaseMadeAfterAReadOfItsNameIsSeenAndKept(string $read, array $config): void
    {
        $db = $this->db($config);
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('seed', ['n' => 5]));
        $this->read($db, $read, 'late');

        $this->assertSame('true', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->insert("late", array_map(function ($i) { return ["v" => "v$i", "n" => $i % 4]; }, range(0, 7)));
            echo json_encode($db->createFieldIndex("late", "n")["success"]);'));

        $this->assertSame(['n'], $db->getFieldIndexes('late')['fields']);
        $this->assertSame([1, 5], array_column($db->query('late')->where(['n' => 1])->get(), 'key'));
        // docs/QUERY.md "explain()": "access" is "index" when every segment that is read is read through an index
        $plan = $db->query('late')->where(['n' => 1])->explain();
        $this->assertSame('index', $plan['access'], json_encode($plan['segments']));

        $this->assertTrue($db->createFieldIndex('late', 'v')['success']);
        $this->assertSame(['n', 'v'], $db->getFieldIndexes('late')['fields']);
        $this->assertSame('["n","v"] true', $this->runChild('$db = ' . $this->childDb($config) . ';
            echo json_encode($db->getFieldIndexes("late")["fields"]), " ", json_encode($db->checkIntegrity("late")["ok"]);'));
    }

    /**
     * @test The rules of a database another process makes after this one asked for its rules apply to this
     * process's next write
     */
    public function theRulesOfADatabaseMadeAfterItsRulesWereAskedForApply(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('seed', ['n' => 5]));
        $this->assertSame(self::NONE, $db->getRules('late'));
        $this->assertSame('{"ok":true}', $this->runChild('$db = ' . $this->childDb(['shardingEnabled' => false]) . ';
            $db->insert("late", [["v" => "a"], ["v" => "b"]]);
            echo json_encode($db->setRules("late", ["unique" => ["v"]]));'));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"a\""], $db->insert('late', ['v' => 'a']));
        $this->assertSame(['unique' => ['v'], 'ttl' => null, 'schema' => null], $db->getRules('late'));
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('late', ['v' => 'c']));
    }

    /**
     * @test No read of the facade or the builder leaves anything in the process that names a path of a database that
     * is not there. What stays is worked out from the name alone (docs/ARCHITECTURE.md: its directory and its paths,
     * kept for at most 4096 names): the memos by name, in which no file was looked at, and the note that the name
     * was asked (as many names at most).
     */
    public function aReadOfADatabaseThatIsNotThereKeepsNothingByItsPaths(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('seed', ['n' => 5, 'q' => 1]));
        $polygon = ['type' => 'Polygon', 'coordinates' => [[[28, 40], [30, 40], [30, 42], [28, 42], [28, 40]]]];
        $reads = [
            'find by a field' => function ($n) use ($db) {
                return $db->find($n, ['v' => 'v3']);
            },
            'find by key' => function ($n) use ($db) {
                return $db->find($n, ['key' => 3]);
            },
            'find all' => function ($n) use ($db) {
                return $db->find($n, 0);
            },
            'count' => function ($n) use ($db) {
                return $db->count($n);
            },
            'count by a field' => function ($n) use ($db) {
                return $db->count($n, ['v' => 1]);
            },
            'sum' => function ($n) use ($db) {
                return $db->sum($n, 'n');
            },
            'avg' => function ($n) use ($db) {
                return $db->avg($n, 'n');
            },
            'min' => function ($n) use ($db) {
                return $db->min($n, 'n');
            },
            'max' => function ($n) use ($db) {
                return $db->max($n, 'n');
            },
            'distinct' => function ($n) use ($db) {
                return $db->distinct($n, 'v');
            },
            'first' => function ($n) use ($db) {
                return $db->first($n);
            },
            'last' => function ($n) use ($db) {
                return $db->last($n);
            },
            'exists' => function ($n) use ($db) {
                return $db->exists($n, ['n' => 3]);
            },
            'like' => function ($n) use ($db) {
                return $db->like($n, 'v', 'v');
            },
            'between' => function ($n) use ($db) {
                return $db->between($n, 'n', 1, 5);
            },
            'getRules' => function ($n) use ($db) {
                return $db->getRules($n);
            },
            'getShardInfo' => function ($n) use ($db) {
                return $db->getShardInfo($n);
            },
            'getFieldIndexes' => function ($n) use ($db) {
                return $db->getFieldIndexes($n);
            },
            'getSpatialIndexes' => function ($n) use ($db) {
                return $db->getSpatialIndexes($n);
            },
            'getKeysFromFieldIndex' => function ($n) use ($db) {
                return $db->getKeysFromFieldIndex($n, 'v', 'v3');
            },
            'getIndexInfo' => function ($n) use ($db) {
                return $db->getIndexInfo($n);
            },
            'getBufferInfo' => function ($n) use ($db) {
                return $db->getBufferInfo($n);
            },
            'getRecoveryLog' => function ($n) use ($db) {
                return $db->getRecoveryLog($n);
            },
            'checkIntegrity' => function ($n) use ($db) {
                return $db->checkIntegrity($n);
            },
            'getMetrics' => function ($n) use ($db) {
                return $db->getMetrics($n);
            },
            'withinDistance' => function ($n) use ($db) {
                return $db->withinDistance($n, 'loc', 29.0, 41.0, 1000.0);
            },
            'withinBBox' => function ($n) use ($db) {
                return $db->withinBBox($n, 'loc', 28.0, 40.0, 30.0, 42.0);
            },
            'nearest' => function ($n) use ($db) {
                return $db->nearest($n, 'loc', 29.0, 41.0, 3);
            },
            'withinPolygon' => function ($n) use ($db, $polygon) {
                return $db->withinPolygon($n, 'loc', $polygon);
            },
            'query: get' => function ($n) use ($db) {
                return $db->query($n)->get();
            },
            'query: where, get' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->get();
            },
            'query: where, count' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->count();
            },
            'query: where, first' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->first();
            },
            'query: where, last' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->last();
            },
            'query: where, exists' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->exists();
            },
            'query: where, sum' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->sum('n');
            },
            'query: where, distinct' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->distinct('v');
            },
            'query: orWhere' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->orWhere(['v' => 'a'])->get();
            },
            'query: whereIn' => function ($n) use ($db) {
                return $db->query($n)->whereIn('n', [1, 2])->get();
            },
            'query: between' => function ($n) use ($db) {
                return $db->query($n)->between('n', 1, 2)->get();
            },
            'query: by key' => function ($n) use ($db) {
                return $db->query($n)->where(['key' => 1])->get();
            },
            'query: sort, limit' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => ['$gt' => 1]])->sort('n')->limit(2)->get();
            },
            'query: groupBy' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->groupBy('v')->get();
            },
            'query: aggregate' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->groupBy('v')->aggregate(['c' => 'count']);
            },
            'query: explain' => function ($n) use ($db) {
                return $db->query($n)->where(['n' => 3])->explain();
            },
            'query: cursor' => function ($n) use ($db) {
                return iterator_to_array($db->query($n)->where(['n' => 3])->cursor(), false);
            },
            'query: withinDistance' => function ($n) use ($db) {
                return $db->query($n)->withinDistance('loc', 29.0, 41.0, 1000.0)->get();
            },
            'query: nearest' => function ($n) use ($db) {
                return $db->query($n)->nearest('loc', 29.0, 41.0, 2)->get();
            },
            'query: joined by another' => function ($n) use ($db) {
                return $db->query('seed')->join($n, 'q', 'n')->get();
            },
            'query: joins another' => function ($n) use ($db) {
                return $db->query($n)->join('seed', 'n', 'q')->get();
            },
        ];
        // By name alone (no file is looked at to make them): the directory, the lock path, the paths of a generation
        $byName = '/^(staticHashCache|staticSanitizeCache|unlockedLooks|instance \d+: (dbHomes|lockPaths|genPaths))$/';
        $names = function ($value, string $path) use (&$names): bool {
            if (is_string($value)) {
                return strpos($value, $path) !== false;
            }
            if (is_array($value)) {
                foreach ($value as $key => $member) {
                    if ((is_string($key) && strpos($key, $path) !== false) || $names($member, $path)) {
                        return true;
                    }
                }
            }
            return false;
        };
        $i = 0;
        foreach ($reads as $what => $read) {
            $name = 'absent' . $i++;
            $home = $this->dbPath($name, 'home');
            $read($name);
            $this->assertFalse(file_exists($home), "$what: nothing was created");
            $kept = [];
            foreach (Testing::state() as $state => $value) {
                if (preg_match($byName, $state) !== 1 && $names($value, rtrim($home, '/'))) {
                    $kept[] = $state;
                }
            }
            $this->assertSame([], $kept, "$what: the process keeps something by a path of the database");
        }
    }

    public static function notes(): array
    {
        return ['the name is noted' => [false], 'more names were asked than are noted' => [true]];
    }

    /**
     * @test docs/ARCHITECTURE.md: the name of a call that found no database is noted (past the bound of the notes
     * nothing is, and every first look drops), "so that the first session of its database drops whatever the process
     * holds of it all the same". A call keeps nothing today (the test above), so what one might keep is put in place
     * here: that the generation has no rules file, as `Segments::lookFor()` would remember it without its condition.
     * Another process makes the database with a unique rule, and the first write of this one applies it.
     * @dataProvider notes
     */
    public function whatIsHeldOfANameAskedWithoutADatabaseIsDroppedAtItsFirstSession(bool $pastTheBound): void
    {
        $this->withoutCacheCheck('puts what a call might keep of a database that is not there into the process');
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('seed', ['n' => 5]));
        if ($pastTheBound) {
            Testing::set('unlockedLooks', false); // as after more names than are noted (ProcessStateTest counts them)
        }
        $this->assertSame(self::NONE, $db->getRules('late'));
        $lock = $this->dbPath('late', 'lock');
        $noted = Testing::get('unlockedLooks');
        $this->assertSame($pastTheBound ? false : true, $pastTheBound ? $noted : ($noted[$lock] ?? null), 'the note of the name');
        $generation = $this->dbPath('late', 'gen');
        $known = Testing::get('staticGenerationFiles');
        $this->assertArrayNotHasKey($generation, $known, 'the call kept nothing of the generation');
        $known[$generation] = 1 | 4 | 16; // looked for and not there: shards.json, rules, indexes.json
        Testing::set('staticGenerationFiles', $known);

        $this->assertSame('{"ok":true}', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->insert("late", [["v" => "a"], ["v" => "b"]]);
            echo json_encode($db->setRules("late", ["unique" => ["v"]]));'));
        $this->assertSame(['n' => 0, 'error' => "unique: 'v' already holds \"a\""], $db->insert('late', ['v' => 'a']));
        $this->assertSame(8, Testing::get('staticGenerationFiles')[$generation] & 8, 'looked for again: the rules file is there');
        $this->assertSame(['v'], $db->getFieldIndexes('late')['fields']);
        if (!$pastTheBound) {
            $this->assertArrayNotHasKey($lock, Testing::get('unlockedLooks'), 'a name that has its database is noted no longer');
        }
    }
}
