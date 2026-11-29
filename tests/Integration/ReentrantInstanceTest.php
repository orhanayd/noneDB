<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * The lock of a database belongs to the process and is re-entrant: an instance that is used while another instance
 * of the process holds the lock joins that lock session (code of the application runs inside a session when an
 * error handler logs into the database, or in a callback). With the static cache off every instance has caches of
 * its own. The instance that joins did not open the session, so nothing has compared what it holds with the
 * database yet; and when it writes, the instance that opened the session holds what was true before.
 *
 * The session hook and the fault points of the test build stand for the application's code inside a session.
 */
class ReentrantInstanceTest extends RegressionTestCase
{
    protected function tearDown(): void
    {
        Testing::set('sessionHook', null);
        Testing::setFaultHook(null);
        \noneDB::enableStaticCache();
        parent::tearDown();
    }

    public static function layouts(): array
    {
        return ['single' => [['shardingEnabled' => false]], 'sharded' => [['shardingEnabled' => true, 'shardSize' => 3]]];
    }

    private static function values(\noneDB $db): array
    {
        $rows = $db->find('r', 0);
        usort($rows, function ($a, $b) {
            return $a['key'] <=> $b['key'];
        });
        return array_column($rows, 'v');
    }

    /** Run $inside once, at the start of the next lock session of database r */
    private function atTheStartOfTheNextSession(callable $inside): void
    {
        $done = false;
        Testing::set('sessionHook', function ($at, $dbname) use (&$done, $inside) {
            if ($at === 'begin' && $dbname === 'r' && !$done) {
                $done = true;
                $inside();
            }
        });
    }

    /**
     * @test docs/CONFIGURATION.md `bufferEnabled`: a read sees what the write buffer holds. So does a read that runs
     * inside a session that is open (an error handler that reads while an operation of the database begins)
     */
    public function aReadInsideASessionSeesWhatTheBufferHolds(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to read inside a session');
        $db = $this->db(['shardingEnabled' => false, 'bufferEnabled' => true]);
        $this->assertSame(['n' => 1], $db->insert('r', ['v' => 'one']));
        clearstatcache();
        $this->assertGreaterThan(0, filesize($this->dbPath('r', 'buffer')), 'the record is in the buffer');
        $seen = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, $db) {
            $seen = self::values($db);
        });
        $this->assertSame(1, $db->count('r'));
        $this->assertSame(['one'], $seen, 'inside the session');
    }

    /**
     * @test An instance with caches of its own that reads inside a session another instance opened sees what the
     * database holds, not what it held when it last looked
     * @dataProvider layouts
     */
    public function anInstanceThatJoinsASessionReadsTheDatabaseAsItIs(array $config): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b), 'b holds a key index of two records');
        $a->insert('r', [['v' => 'three'], ['v' => 'four']]); // b has not looked since
        $seen = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, $b) {
            $seen = [self::values($b), $b->count('r'), array_column($b->find('r', ['v' => 'four']), 'key'), array_column($b->find('r', ['key' => 2]), 'v')];
        });
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($a));
        $this->assertSame([['one', 'two', 'three', 'four'], 4, [3], ['three']], $seen, 'inside the session of a');
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b), 'and afterwards');
    }

    /**
     * @test The same inside a write of the other instance: the record it has just appended is in the file, and the
     * instance that joins reads the file
     * @dataProvider layouts
     */
    public function anInstanceThatJoinsAWriteSeesWhatIsWritten(array $config): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $a->insert('r', ['v' => 'three']);
        $seen = null;
        Testing::setFaultHook(function ($point) use (&$seen, $b) {
            if ($point === 'append:after' && $seen === null) {
                $seen = self::values($b);
            }
        });
        $this->assertSame(1, $a->insert('r', ['v' => 'four'])['n']);
        Testing::setFaultHook(null);
        $this->assertSame(['one', 'two', 'three', 'four'], $seen, 'inside the write of a');
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($a));
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test An instance that writes inside a read session of another: the write is in the database, and the
     * instance that opened the session reads it in its next step inside the same session, and afterwards
     * @dataProvider layouts
     */
    public function theInstanceThatOpenedTheSessionSeesWhatAnotherWroteInside(array $config): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($a));
        $this->assertSame(['one', 'two'], self::values($b));
        $written = null;
        $nested = null;
        $this->atTheStartOfTheNextSession(function () use (&$written, &$nested, $a, $b) {
            $written = $b->insert('r', ['v' => 'three']);
            $nested = self::values($a); // a itself, again, still inside its session
        });
        $a->count('r');
        $this->assertSame(['n' => 1, 'keys' => [2]], $written);
        $this->assertSame(['one', 'two', 'three'], $nested, 'a, inside its session, after b wrote there');
        $this->assertSame(['one', 'two', 'three'], self::values($a));
        $this->assertSame(['one', 'two', 'three'], self::values($b));
        $this->assertSame(['n' => 1, 'keys' => [3]], $a->insert('r', ['v' => 'four']));
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test What the instance that joins holds may be of data files that are no longer there: another instance has
     * compacted the database since (a new epoch). It holds nothing of them afterwards and reads the new file
     * @dataProvider layouts
     */
    public function anInstanceThatJoinsAfterACompactionReadsTheNewFiles(array $config): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $c = $this->db($config);
        $c->insert('r', [['v' => 'one'], ['v' => 'two'], ['v' => 'three'], ['v' => 'four'], ['v' => 'five'], ['v' => 'six'], ['v' => 'seven']]);
        $this->assertSame(['one', 'two', 'three', 'four', 'five', 'six', 'seven'], self::values($b), 'b holds the key indexes of these files');
        $epoch = $this->lockState('r')['epoch'];
        $this->assertSame(['n' => 2], $c->delete('r', ['key' => [1, 4]]));
        $this->assertSame(['n' => 1], $c->update('r', [['key' => 2], ['set' => ['v' => 'THREE']]]));
        $this->assertTrue($c->compact('r')['success']);
        $this->assertNotSame($epoch, $this->lockState('r')['epoch'], 'the compaction replaced data files: a new epoch');
        $seen = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, $b) {
            $seen = [self::values($b), array_column($b->find('r', ['key' => 2]), 'v'), array_column($b->find('r', ['v' => 'six']), 'key')];
        });
        $this->assertSame(['one', 'THREE', 'four', 'six', 'seven'], self::values($a));
        $this->assertSame([['one', 'THREE', 'four', 'six', 'seven'], ['THREE'], [5]], $seen, 'inside the session of a');
    }

    /**
     * @test ... or of a generation that is no longer the database's: another instance has switched it to shards
     */
    public function anInstanceThatJoinsAfterTheSwitchToShardsReadsTheNewGeneration(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $a = $this->db($config);
        $b = $this->db($config);
        $c = $this->db($config);
        $c->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $this->assertStringEndsWith('/generations/1/', $this->dbPath('r', 'gen'));
        $c->insert('r', [['v' => 'three'], ['v' => 'four'], ['v' => 'five']]);
        $this->assertStringEndsWith('/generations/2/', $this->dbPath('r', 'gen'), 'the third key switched the database to shards');
        $seen = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, $b) {
            $seen = [self::values($b), $b->count('r'), array_column($b->find('r', ['key' => 4]), 'v')];
        });
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], self::values($a));
        $this->assertSame([['one', 'two', 'three', 'four', 'five'], 5, ['five']], $seen, 'inside the session of a');
    }

    /**
     * @test ... or the LOCK file was removed and is made again by the session, with a record of its own (a new
     * epoch): nothing an instance holds is known to be of these files, as in a session it opens itself
     */
    public function anInstanceThatJoinsASessionOfANewLockRecordReadsTheDatabaseAsItIs(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => false];
        $a = $this->db($config);
        $b = $this->db($config);
        $c = $this->db($config);
        $c->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $c->insert('r', [['v' => 'three'], ['v' => 'four']]);
        $epoch = $this->lockState('r')['epoch'];
        $this->removeLockFile('r');
        $seen = null;
        $record = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, &$record, $b) {
            $record = $this->lockState('r');
            $seen = [self::values($b), array_column($b->find('r', ['key' => 3]), 'v')];
        });
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($a));
        $this->assertNotNull($record['epoch']);
        $this->assertNotSame($epoch, $record['epoch'], 'the record of the session is a new one');
        $this->assertSame([['one', 'two', 'three', 'four'], ['four']], $seen, 'inside the session of a');
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
    }

    /**
     * @test The instance that joins keeps what only grew (the same epoch: its key index stays, the lines written
     * since are replayed into it): its next reads in the same session use what the first one loaded (it compares at
     * each entry while another instance holds the database, and nothing is loaded again)
     */
    public function anInstanceThatJoinsKeepsWhatOnlyGrewAndLoadsWhatItNeedsOnce(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => false];
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $a->insert('r', [['v' => 'three'], ['v' => 'four']]);
        $loads = null;
        $first = null;
        $noted = null;
        $lock = $this->dbPath('r', 'lock');
        $this->atTheStartOfTheNextSession(function () use (&$loads, &$first, &$noted, $b, $lock) {
            $before = Testing::get('indexStats');
            $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
            $after = Testing::get('indexStats');
            $first = [$after['loads'] - $before['loads'], $after['replayedLines'] - $before['replayedLines']];
            $noted = Testing::getOf($b, 'generations')[$lock] ?? null;
            $before = Testing::get('indexStats');
            $this->assertSame(['four'], array_column($b->find('r', ['key' => 3]), 'v'));
            $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
            $after = Testing::get('indexStats');
            $loads = [$after['loads'] - $before['loads'], $after['replayedLines'] - $before['replayedLines']];
        });
        $this->assertSame(4, $a->count('r'));
        $this->assertSame([0, 2], $first, 'the first read of b: no key index loaded, the two new lines replayed');
        $state = $this->lockState('r');
        // (not marked, though a holds the database too: the session of a has not moved its state record, so a write of
        // it after b has left moves it, and b compares at its next entry or session: ARCHITECTURE.md "Instances with
        // caches of their own")
        $this->assertSame($state['gen'] . ':' . $state['epoch'], $noted, 'b noted the state of the session it compared with');
        $this->assertSame([0, 0], $loads, 'key indexes loaded and lines replayed by the second and third read of b');
    }

    /**
     * @test The same at the start of a write session, before its first write: b is not marked when it leaves, and the
     * write of a moves the state record (STORAGE_FORMAT.md §4.2: once per session, before its first file is written).
     * b's next entry into the same session, after the append, and its next session read what a wrote
     * @dataProvider layouts
     */
    public function anInstanceThatJoinsBeforeTheFirstWriteOfASessionSeesTheWrite(array $config): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through the session hook and a fault point');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        // (four records: a sharded database has switched to shards at its third key, before the session)
        $a->insert('r', [['v' => 'one'], ['v' => 'two'], ['v' => 'three'], ['v' => 'four']]);
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
        $state = $this->lockState('r');
        $lock = $this->dbPath('r', 'lock');
        $seen = [];
        $noted = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, &$noted, $b, $lock) {
            $seen[] = self::values($b);
            $noted = Testing::getOf($b, 'generations')[$lock] ?? null;
        });
        Testing::setFaultHook(function ($point) use (&$seen, $b) {
            if ($point === 'append:after' && count($seen) === 1) {
                $seen[] = self::values($b);
            }
        });
        $this->assertSame(['n' => 1, 'keys' => [4]], $a->insert('r', ['v' => 'five']));
        Testing::setFaultHook(null);
        $this->assertSame($state['gen'] . ':' . $state['epoch'], $noted, 'b noted the state of the session it compared with');
        $this->assertSame([['one', 'two', 'three', 'four'], ['one', 'two', 'three', 'four', 'five']], $seen, 'b at the start of the insert of a, and after its append');
        $after = $this->lockState('r');
        $this->assertSame([$state['gen'] + 1, $state['epoch']], [$after['gen'], $after['epoch']], 'the insert moved the state record once');
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], self::values($b));
        $this->assertSame(['n' => 1, 'keys' => [5]], $b->insert('r', ['v' => 'six']));
        $this->assertSame(['one', 'two', 'three', 'four', 'five', 'six'], self::values($a));
    }

    /**
     * @test With the static cache on (the usual case) the instances share what they hold: the same three cases
     * @dataProvider layouts
     */
    public function instancesThatShareTheirCachesJoinEachOthersSessions(array $config): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        $a = $this->db($config);
        $b = $this->db($config);
        // An instance with caches of its own has lived in the process and is gone: nothing compares because of it
        \noneDB::disableStaticCache();
        $gone = $this->db($config);
        $gone->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(1, Testing::get('ownCacheLocks'), 'one instance with caches of its own lives');
        unset($gone);
        \noneDB::enableStaticCache();
        $this->assertSame(0, Testing::get('ownCacheLocks'), 'none lives');
        $this->assertSame(['one', 'two'], self::values($b));
        $a->insert('r', ['v' => 'three']);
        $seen = null;
        $written = null;
        $drops = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, &$written, &$drops, $a, $b) {
            $before = Testing::get('indexStats')['databaseDrops'];
            $seen = self::values($b);
            $written = $b->insert('r', ['v' => 'four']);
            $seen = [$seen, self::values($a)];
            $drops = Testing::get('indexStats')['databaseDrops'] - $before;
        });
        $a->count('r');
        $this->assertSame(0, $drops, 'instances that share their caches compare nothing when they enter a session');
        $this->assertSame([['one', 'two', 'three'], ['one', 'two', 'three', 'four']], $seen);
        $this->assertSame(['n' => 1, 'keys' => [3]], $written);
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($a));
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
    }

    // ------------------------------------------------------------------ after the first comparison
    // The state record of a session moves once (its first write). What another instance appends after an instance
    // has looked, and what a rollback cuts, has to reach that instance all the same: API.md "Transactions", Other
    // instances ("reads and writes as part of the transaction", "Reads see what the transaction has written so far").

    /** What the data files of database r hold, read without the engine: v of every live record in key order */
    private function held(): array
    {
        $records = [];
        foreach (glob($this->dbPath('r', 'gen') . 'segments/*.jsonl') ?: [] as $file) {
            foreach ($this->dataLines($file) as $line) {
                $record = json_decode($line, true);
                if (isset($record['__nonedb_deleted'])) {
                    unset($records[$record['__nonedb_deleted']]);
                } else {
                    $records[$record['key']] = $record['v'];
                }
            }
        }
        ksort($records);
        return array_values($records);
    }

    /** What a process that holds nothing reads: [v of every record in key order, count()] */
    private function fresh(array $config): array
    {
        return json_decode($this->runChild('$db = ' . $this->childDb($config) . ';
            $rows = $db->find("r", 0);
            usort($rows, function ($a, $b) { return $a["key"] <=> $b["key"]; });
            echo json_encode([array_column($rows, "v"), $db->count("r")]);'), true);
    }

    /**
     * @test Two instances with caches of their own in one transaction: each sees what the other has written, write
     * after write, and the committed transaction holds every record written inside it
     * @dataProvider layouts
     */
    public function instancesInsideOneTransactionSeeEachOthersWritesOneAfterTheOther(array $config): void
    {
        \noneDB::disableStaticCache();
        \noneDB\Tests\Support\CacheCoherence::take();
        \noneDB\Tests\Support\CacheCoherence::enable();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $seen = [];
        $a->transaction(['r'], function (\noneDB $t) use ($b, &$seen) {
            $t->insert('r', ['v' => 'three']);
            $seen[] = self::values($b);
            $t->insert('r', ['v' => 'four']);              // the state record does not move for this one
            $seen[] = self::values($b);
            $seen[] = $b->count('r');
            $seen[] = $b->insert('r', ['v' => 'five']);
            $seen[] = self::values($t);
            $t->update('r', [['v' => 'five'], ['set' => ['v' => 'FIVE']]]);
            $seen[] = self::values($b);
            $t->insert('r', ['v' => 'six']);
            $seen[] = array_column($b->find('r', ['v' => 'six']), 'key');
            $b->delete('r', ['v' => 'one']);
            $seen[] = self::values($t);
        });
        \noneDB\Tests\Support\CacheCoherence::disable();
        $this->assertSame([
            ['one', 'two', 'three'],
            ['one', 'two', 'three', 'four'],
            4,
            ['n' => 1, 'keys' => [4]],
            ['one', 'two', 'three', 'four', 'five'],
            ['one', 'two', 'three', 'four', 'FIVE'],
            [5],
            ['two', 'three', 'four', 'FIVE', 'six'],
        ], $seen);
        $expected = ['two', 'three', 'four', 'FIVE', 'six'];
        $this->assertSame($expected, $this->held(), 'the data files hold every write of the transaction');
        $this->assertSame([], $a->getRecoveryLog('r'), 'no line of the transaction was taken for a torn tail');
        $this->assertSame($expected, self::values($a));
        $this->assertSame($expected, self::values($b));
        $this->assertSame(['n' => 1, 'keys' => [6]], $a->insert('r', ['v' => 'seven']), 'the instance the transaction ran on writes on');
        $this->assertSame(['n' => 1, 'keys' => [7]], $b->insert('r', ['v' => 'eight']));
        $this->assertSame([array_merge($expected, ['seven', 'eight']), 7], $this->fresh($config));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::take());
    }

    /**
     * @test The last write of a transaction came through another instance: the instance the transaction ran on (it
     * writes the commit) holds nothing of that write, and reads and writes the database as it is afterwards
     * @dataProvider layouts
     */
    public function theInstanceThatCommitsHoldsWhatAnotherWroteLast(array $config): void
    {
        \noneDB::disableStaticCache();
        \noneDB\Tests\Support\CacheCoherence::take();
        \noneDB\Tests\Support\CacheCoherence::enable();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $a->transaction(['r'], function (\noneDB $t) use ($b) {
            $t->insert('r', ['v' => 'three']);
            $this->assertSame(['one', 'two', 'three'], self::values($b));
            $t->update('r', [['v' => 'three'], ['set' => ['v' => 'THREE']]]);
            $this->assertSame(['one', 'two', 'THREE'], self::values($b));
            $this->assertSame(['one', 'two', 'THREE'], self::values($b));
            $t->update('r', [['v' => 'THREE'], ['set' => ['v' => 'three']]]);
            $this->assertSame(['n' => 2, 'keys' => [3, 4]], $b->insert('r', [['v' => 'four'], ['v' => 'five']]));
        });
        \noneDB\Tests\Support\CacheCoherence::disable();
        $this->assertSame(['n' => 1, 'keys' => [5]], $a->insert('r', ['v' => 'six']));
        $this->assertSame(['one', 'two', 'three', 'four', 'five', 'six'], self::values($a));
        $this->assertSame(['one', 'two', 'three', 'four', 'five', 'six'], $this->held());
        $this->assertSame([], $a->getRecoveryLog('r'));
        $this->assertSame([['one', 'two', 'three', 'four', 'five', 'six'], 6], $this->fresh($config));
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::take());
    }

    /**
     * @test A transaction is taken back after another instance has read inside it: that instance holds nothing of
     * the lines that were cut. It counts what the files hold, and what it writes afterwards (its sessions end with
     * a checkpoint of its key index) is what a process that holds nothing reads
     * @dataProvider layouts
     */
    public function aRollbackReachesAnInstanceThatReadInsideTheTransaction(array $config): void
    {
        \noneDB::disableStaticCache();
        \noneDB\Tests\Support\CacheCoherence::take();
        \noneDB\Tests\Support\CacheCoherence::enable();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two'], ['v' => 'three']]);
        $this->assertSame(['one', 'two', 'three'], self::values($b));
        $inside = null;
        try {
            $a->transaction(['r'], function (\noneDB $t) use ($b, &$inside) {
                $t->insert('r', [['v' => 'four'], ['v' => 'five']]);
                $t->update('r', [['v' => 'one'], ['set' => ['v' => 'ONE']]]);
                $inside = self::values($b);
                throw new \DomainException('take it back');
            });
            $this->fail('the transaction threw');
        } catch (\DomainException $e) {
        }
        $this->assertSame(['ONE', 'two', 'three', 'four', 'five'], $inside);
        // One committed write through a: the file grows over the bytes the cut lines had
        $a->insert('r', ['v' => str_repeat('x', 200)]);
        $expected = ['one', 'two', 'three', str_repeat('x', 200)];
        $this->assertSame($expected, $this->held());
        $this->assertSame(4, $b->count('r'), 'b counts what the files hold');
        $this->assertSame($expected, self::values($b));
        for ($i = 0; $i < 80; $i++) {
            $b->insert('r', ['v' => "more $i"]); // b only writes: its sessions end with checkpoints of what it holds
        }
        \noneDB\Tests\Support\CacheCoherence::disable();
        $all = $this->held();
        $this->assertCount(84, $all);
        $this->assertSame([$all, 84], $this->fresh($config), 'a process that holds nothing reads what the files hold');
        $this->assertTrue($b->checkIntegrity('r')['ok']);
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::take());
    }

    /**
     * @test The same for a bulkWrite() that is refused after its first entry wrote (a sharded database with a field
     * index): the other instance read between the two entries
     */
    public function aRefusedBulkWriteReachesAnInstanceThatReadInsideIt(): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one', 'n' => 1], ['v' => 'two', 'n' => 2], ['v' => 'three', 'n' => 3], ['v' => 'four', 'n' => 4]]);
        $a->createFieldIndex('r', 'v');
        $this->assertSame([3], array_column($b->find('r', ['v' => 'four']), 'key'));
        $inside = null;
        Testing::setFaultHook(function ($point) use (&$inside, $b) {
            if ($point === 'append:after' && $inside === null) {
                $inside = [self::values($b), array_column($b->find('r', ['v' => 'five']), 'key')];
            }
        });
        $result = $a->bulkWrite('r', [['insert', ['v' => 'five', 'n' => 5]], ['update', ['key' => 0], ['inc' => ['v' => 1]]]]);
        Testing::setFaultHook(null);
        $this->assertSame([['one', 'two', 'three', 'four', 'five'], [4]], $inside, 'inside the bulkWrite of a');
        $this->assertSame(1, $result['op'] ?? null, 'the second entry was refused');
        $this->assertSame(['one', 'two', 'three', 'four'], $this->held());
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::check($this->dbPath('r', 'lock')), 'right after the refusal: what an instance takes for checked is what the files say');
        $this->assertSame([], array_column($b->find('r', ['v' => 'five']), 'key'), 'b holds nothing of the insert that was taken back');
        $this->assertSame(4, $b->count('r'));
        $this->assertSame(['n' => 1, 'keys' => [5]], $b->insert('r', ['v' => 'six', 'n' => 6]), 'the key of the insert that was taken back stays unused');
        $this->assertSame([5], array_column($b->find('r', ['v' => 'six']), 'key'));
        $this->assertSame([['one', 'two', 'three', 'four', 'six'], 5], $this->fresh($config));
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::check($this->dbPath('r', 'lock')), 'what the instances hold and derived is what the files say');
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test Outside a transaction: an update of every record is on its way, shard after shard (the session is its
     * instance's), and another instance reads after every append. It sees what is written so far each time, not
     * what it saw the first time
     */
    public function anInstanceThatJoinsAgainSeesWhatWasWrittenSinceItLooked(): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', array_map(function ($n) {
            return ['v' => "v$n"];
        }, range(0, 9)));
        $this->assertCount(10, self::values($b)); // b holds the key index of every shard
        $seen = [];
        Testing::setFaultHook(function ($point) use (&$seen, $b) {
            if ($point === 'append:after') {
                $seen[] = count(array_filter($b->find('r', 0), function ($record) {
                    return isset($record['w']);
                }));
            }
        });
        $this->assertSame(10, $a->update('r', [[], ['set' => ['w' => 1]]])['n']);
        Testing::setFaultHook(null);
        $this->assertSame([3, 6, 9, 10], $seen, 'records changed after the append to each of the four shards');
        $this->assertSame(10, $b->count('r', ['w' => 1]));
        // b looks once, after the first append: what a writes after b has left is not what b holds, and nothing
        // moved the state record since. b's next session compares again
        $once = null;
        Testing::setFaultHook(function ($point) use (&$once, $b) {
            if ($point === 'append:after' && $once === null) {
                $once = $b->count('r', ['x' => 1]);
            }
        });
        $this->assertSame(10, $a->update('r', [[], ['set' => ['x' => 1]]])['n']);
        Testing::setFaultHook(null);
        $this->assertSame(3, $once);
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::check($lock = $this->dbPath('r', 'lock')), 'what an instance takes for checked is what the files say');
        $this->assertSame(10, $b->count('r', ['x' => 1]));
        // An update the data refuses in its third shard, after it wrote two (no journal: a plain write): b read inside
        $a->update('r', [['key' => 7], ['set' => ['n' => 'no number']]]);
        $inside = null;
        Testing::setFaultHook(function ($point) use (&$inside, $b) {
            if ($point === 'append:after') {
                $inside = $b->count('r', ['n' => 1]);
            }
        });
        $refused = $a->update('r', [[], ['inc' => ['n' => 1]]]);
        Testing::setFaultHook(null);
        $this->assertArrayHasKey('error', $refused);
        $this->assertSame(6, $inside, 'b saw the records of the two shards that were written');
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::check($lock), 'right after the refusal');
        // a committed write grows the two shards over the bytes the cut lines had, before b looks again
        $this->assertSame(2, $a->update('r', [['key' => [0, 3]], ['set' => ['big' => str_repeat('x', 400)]]])['n']);
        $this->assertSame(0, $b->count('r', ['n' => 1]), 'b holds nothing of the lines that were cut');
        $this->assertSame([0, 3], array_column($b->find('r', ['big' => str_repeat('x', 400)]), 'key'));
        $this->assertSame(['n' => 1, 'keys' => [10]], $b->insert('r', ['v' => 'v10']));
        $this->assertSame(11, $a->count('r'));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test An instance made while the static cache was on shares its caches, one made after it was turned off has
     * its own: inside one transaction each of the two sees what the other wrote, and so afterwards
     * @dataProvider layouts
     */
    public function anInstanceThatSharesItsCachesAndOneWithItsOwnInsideOneTransaction(array $config): void
    {
        $shared = $this->db($config);
        $shared->insert('r', [['v' => 'one'], ['v' => 'two']]);
        \noneDB::disableStaticCache();
        $own = $this->db($config);
        $this->assertSame(['one', 'two'], self::values($own));
        \noneDB\Tests\Support\CacheCoherence::take();
        \noneDB\Tests\Support\CacheCoherence::enable();
        $seen = [];
        $shared->transaction(['r'], function (\noneDB $t) use ($own, &$seen) {
            $t->insert('r', ['v' => 'three']);
            $seen[] = self::values($own);
            $t->insert('r', ['v' => 'four']);
            $seen[] = self::values($own);
            $own->insert('r', ['v' => 'five']);
            $seen[] = self::values($t);
            $own->insert('r', ['v' => 'six']);
            $seen[] = self::values($t);
            $t->insert('r', ['v' => 'seven']);
            $own->insert('r', ['v' => 'eight']);
        });
        \noneDB\Tests\Support\CacheCoherence::disable();
        $this->assertSame([
            ['one', 'two', 'three'],
            ['one', 'two', 'three', 'four'],
            ['one', 'two', 'three', 'four', 'five'],
            ['one', 'two', 'three', 'four', 'five', 'six'],
        ], $seen);
        $all = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'];
        $this->assertSame($all, $this->held());
        $this->assertSame([], $shared->getRecoveryLog('r'));
        $this->assertSame($all, self::values($shared));
        $this->assertSame(['n' => 1, 'keys' => [8]], $shared->insert('r', ['v' => 'nine']));
        $this->assertSame(['n' => 1, 'keys' => [9]], $own->insert('r', ['v' => 'ten']));
        $this->assertSame([array_merge($all, ['nine', 'ten']), 10], $this->fresh($config));
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::take());
    }

    /**
     * @test The instance that writes does not pay for the comparison: a transaction of many writes through one
     * instance with caches of its own drops nothing it holds and loads no key index again, and so does a second
     * transaction (what the first left is believed)
     */
    public function oneInstanceWithCachesOfItsOwnKeepsWhatItHoldsThroughItsTransactions(): void
    {
        \noneDB::disableStaticCache();
        $a = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0]);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($a));
        $before = Testing::get('indexStats');
        foreach ([0, 1] as $round) {
            $a->transaction(['r'], function (\noneDB $t) {
                for ($i = 0; $i < 200; $i++) {
                    $t->insert('r', ['v' => "w$i"]);
                    $t->find('r', ['key' => $i]);
                }
            });
        }
        $this->assertSame(402, $a->count('r'));
        $after = Testing::get('indexStats');
        $this->assertSame(
            [0, 0, 0],
            [$after['databaseDrops'] - $before['databaseDrops'], $after['loads'] - $before['loads'], $after['replayedLines'] - $before['replayedLines']],
            'caches of the database dropped, key indexes loaded, lines replayed'
        );
    }

    /**
     * @test A write of another instance that appends no line: rules set at the start of a session of an insert (the
     * session hook stands for the application's code there). The instance whose insert it is holds the rules
     * (API.md "Rules": a unique value is refused, `["n" => 0, "error" => "unique: ..."]`)
     * @dataProvider layouts
     */
    public function rulesSetInsideASessionOfAnotherInstanceHoldForItsWrite(array $config): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one', 'u' => 1], ['v' => 'two', 'u' => 2]]);
        $this->assertSame(['unique' => [], 'ttl' => null, 'schema' => null], $a->getRules('r'), 'a looked for rules: there are none');
        $this->assertSame(['one', 'two'], self::values($b));
        $set = null;
        $this->atTheStartOfTheNextSession(function () use (&$set, $b) {
            $set = $b->setRules('r', ['unique' => ['u']]);
        });
        $answer = $a->insert('r', ['v' => 'three', 'u' => 1]);
        $this->assertSame(['ok' => true], $set, 'the rules were set inside the session of the insert');
        $this->assertSame(0, $answer['n'] ?? null, 'the insert of a value the rule refuses');
        $this->assertStringStartsWith('unique:', $answer['error'] ?? '');
        $this->assertSame(['one', 'two'], $this->held());
        $this->assertSame(1, $a->insert('r', ['v' => 'three', 'u' => 3])['n'] ?? null, 'a value the rule allows');
        $this->assertSame(['one', 'two', 'three'], $this->held());
        $this->assertSame(0, $b->insert('r', ['v' => 'four', 'u' => 3])['n'] ?? null, 'b holds the rule too');
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test The first look of an instance that shares its caches at a database drops nothing, also while an instance
     * with caches of its own lives (ARCHITECTURE.md "Memory": a database a process looks at for the first time costs
     * nothing of what the process holds)
     */
    public function theFirstLookOfASharedInstanceDropsNothingWhileAnOwnOneLives(): void
    {
        \noneDB::disableStaticCache();
        $own = $this->db(['shardingEnabled' => false]);
        $own->insert('r', [['v' => 'one']]);
        \noneDB::enableStaticCache();
        $shared = $this->db(['shardingEnabled' => false]);
        $this->assertArrayNotHasKey($this->dbPath('r', 'lock'), Testing::get('staticGenerations'), 'the shared caches never looked at r');
        $before = Testing::get('indexStats')['databaseDrops'];
        $this->assertSame(['one'], self::values($shared));
        $this->assertSame(0, Testing::get('indexStats')['databaseDrops'] - $before, 'caches of the database dropped');
    }

    /** Sessions in which the instance whose session it is calls into it again and again, and nothing is written */
    public static function sessionsThatWriteNothing(): array
    {
        return [
            'a transaction that only reads' => ['transaction'],
            'a read that builds the field index of every shard' => ['build'],
        ];
    }

    /** The key indexes of database r the shared caches hold and have checked against their data */
    private function checkedKeyIndexes(): array
    {
        $home = dirname($this->dbPath('r', 'lock')) . '/';
        $verified = Testing::get('staticVerifiedIndexes');
        $held = [];
        foreach (array_keys(Testing::get('staticIndexCache')) as $path) {
            if (strncmp((string)$path, $home, strlen($home)) === 0 && isset($verified[$path])) {
                $held[] = basename((string)$path);
            }
        }
        sort($held);
        return $held;
    }

    /**
     * @test A lock session that writes nothing keeps the key indexes the process holds (tests/Support/CacheCoherence.php;
     * ARCHITECTURE.md "Instances with caches of their own": a call that wrote nothing tells nothing), also while an
     * instance with caches of its own lives and the instance whose session it is shares its caches: every call of it
     * into its own session (a transaction's reads; the build of a lost field index of each shard, under the exclusive
     * lock) goes through the comparison, and none of them finds a reason to drop. Test-build counter `databaseDrops`,
     * the key indexes held and checked
     * @dataProvider sessionsThatWriteNothing
     */
    public function aSessionThatWritesNothingKeepsWhatTheSharedCachesHoldWhileAnOwnInstanceLives(string $session): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 3, 'cacheMemoryLimit' => 0];
        $shared = $this->db($config);
        $shared->insert('r', array_map(function ($n) {
            return ['v' => "v$n", 'g' => $n % 3];
        }, range(0, 9)));
        $this->assertTrue($shared->createFieldIndex('r', 'g')['success']);
        \noneDB::disableStaticCache();
        $own = $this->db($config);
        $this->assertSame(10, $own->count('r'), 'the instance with caches of its own holds the database');
        \noneDB::enableStaticCache();
        if ($session === 'build') {
            // The field index of every shard is lost, and the shared caches start again (a new request)
            foreach (range(0, 3) as $shard) {
                $this->assertTrue(unlink($this->dbPath('r', 'fx', 'g', $shard)));
            }
            \noneDB::clearStaticCache();
            $shared = $this->db($config);
        }
        $this->assertCount(10, self::values($shared), 'the shared caches hold and check the key index of every shard');
        $held = $this->checkedKeyIndexes();
        $this->assertSame(['s0.kix', 's1.kix', 's2.kix', 's3.kix'], $held);
        $this->assertSame(1, Testing::get('ownCacheLocks'), 'an instance with caches of its own lives');
        \noneDB\Tests\Support\CacheCoherence::take();
        \noneDB\Tests\Support\CacheCoherence::enable();
        $before = Testing::get('indexStats')['databaseDrops'];
        if ($session === 'transaction') {
            $answers = $shared->transaction(['r'], function (\noneDB $t) {
                return [count($t->find('r', ['g' => 1])), $t->count('r'), count($t->find('r', ['g' => 2])), $t->count('r', ['g' => 0])];
            });
        } else {
            $answers = [count($shared->find('r', ['g' => 1])), $shared->count('r'), count($shared->find('r', ['g' => 2])), $shared->count('r', ['g' => 0])];
        }
        $drops = Testing::get('indexStats')['databaseDrops'] - $before;
        \noneDB\Tests\Support\CacheCoherence::disable();
        $this->assertSame([3, 10, 3, 4], $answers);
        $this->assertSame([], \noneDB\Tests\Support\CacheCoherence::take(), 'what the check finds');
        $this->assertSame(0, $drops, 'caches of the database dropped or refreshed');
        $this->assertSame($held, $this->checkedKeyIndexes(), 'key indexes held and checked after the session');
        if ($session === 'build') {
            foreach (range(0, 3) as $shard) {
                $this->assertFileExists($this->dbPath('r', 'fx', 'g', $shard), "the field index of shard $shard is built again");
            }
        }
        $this->assertSame(10, $own->count('r', ['v' => ['$ne' => null]]));
    }

    /**
     * @test The same with the roles of the caches the other way round: the instance that reads inside the update shares
     * its caches, the one whose update it is has caches of its own. It sees what is written so far each time
     */
    public function aSharedInstanceThatJoinsAgainSeesWhatAnOwnOneWroteSinceItLooked(): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $b = $this->db($config);
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $a->insert('r', array_map(function ($n) {
            return ['v' => "v$n"];
        }, range(0, 9)));
        $this->assertCount(10, self::values($b)); // b holds the key index of every shard
        $seen = [];
        Testing::setFaultHook(function ($point) use (&$seen, $b) {
            if ($point === 'append:after') {
                $seen[] = $b->count('r', ['w' => 1]);
            }
        });
        $this->assertSame(10, $a->update('r', [[], ['set' => ['w' => 1]]])['n']);
        Testing::setFaultHook(null);
        $this->assertSame([3, 6, 9, 10], $seen, 'records changed after the append to each of the four shards');
        $this->assertSame(10, $b->count('r', ['w' => 1]));
        $this->assertSame(['n' => 1, 'keys' => [10]], $b->insert('r', ['v' => 'v10']));
        $this->assertSame(11, $a->count('r'));
    }

    /**
     * @test A plain write (no journal) is refused after it wrote two shards, b read inside it; at the end of its session
     * (the session hook) a third instance writes over the bytes the cut lines had, then b reads in the same session:
     * b holds nothing of the cut lines
     */
    public function aPlainWriteTakenBackReachesAnInstanceThatReadInsideItInTheSameSession(): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $a = $this->db($config);
        $b = $this->db($config);
        $c = $this->db($config);
        $a->insert('r', array_map(function ($n) {
            return ['v' => "v$n"];
        }, range(0, 9)));
        $a->update('r', [['key' => 7], ['set' => ['n' => 'no number']]]);
        $this->assertCount(10, self::values($b));
        $this->assertCount(10, self::values($c));
        $inside = null;
        $after = null;
        Testing::setFaultHook(function ($point) use (&$inside, $b) {
            if ($point === 'append:after') {
                $inside = $b->count('r', ['n' => 1]);
            }
        });
        $session = null;
        Testing::set('sessionHook', function ($at, $dbname) use (&$after, &$session, $b, $c) {
            if ($dbname !== 'r') {
                return;
            }
            $session = $session ?? Testing::get('sessionCounter');
            if ($at === 'end' && $session === Testing::get('sessionCounter') && $after === null) {
                Testing::setFaultHook(null);
                $after = [$c->update('r', [['key' => [0, 3]], ['set' => ['big' => str_repeat('x', 400)]]])['n']];
                $after[] = $b->count('r', ['n' => 1]);
                $after[] = array_column($b->find('r', ['big' => str_repeat('x', 400)]), 'key');
            }
        });
        $refused = $a->update('r', [[], ['inc' => ['n' => 1]]]);
        Testing::set('sessionHook', null);
        Testing::setFaultHook(null);
        $this->assertArrayHasKey('error', $refused);
        $this->assertSame(6, $inside, 'b saw the records of the two shards that were written');
        $this->assertSame([2, 0, [0, 3]], $after, 'in the same session: written by c, read by b');
        $this->assertSame(10, $b->count('r'));
        $this->assertSame(0, $a->count('r', ['n' => 1]));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    // ------------------------------------------------------------------ what the state record does not show
    // A write of the instance that joins may change what the other instances hold without an append (rules, an index
    // list) or under a new lock epoch (the switch to shards it makes due). Every such write reaches them as a write
    // of another process does: what only grew is compared, a new epoch drops what is held (ARCHITECTURE.md
    // "Instances with caches of their own").

    /**
     * @test Rules set inside an insert of another instance, after the insert appended (the fault point stands for the
     * application's code there). The instance whose insert it is holds the rules from then on (API.md "Rules": a
     * value the rule refuses gives `["n" => 0, "error" => "unique: ..."]`; `getRules()` says what was set)
     * @dataProvider layouts
     */
    public function aRuleSetAfterTheFirstAppendOfASessionHoldsForTheInstanceWhoseSessionItIs(array $config): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one', 'u' => 1], ['v' => 'two', 'u' => 2], ['v' => 'x', 'u' => 7], ['v' => 'y', 'u' => 8]]);
        $this->assertSame(['unique' => [], 'ttl' => null, 'schema' => null], $a->getRules('r'), 'a looked for rules: there are none');
        $this->assertCount(4, self::values($b));
        $set = null;
        $done = false;
        Testing::setFaultHook(function ($point) use (&$set, &$done, $b) {
            if ($point === 'append:after' && !$done) {
                $done = true;
                $set = $b->setRules('r', ['unique' => ['u']]);
            }
        });
        $this->assertSame(['n' => 1, 'keys' => [4]], $a->insert('r', ['v' => 'three', 'u' => 3]));
        Testing::setFaultHook(null);
        $this->assertSame(['ok' => true], $set, 'set inside the insert of a, after its append');
        $this->assertSame(['unique' => ['u'], 'ttl' => null, 'schema' => null], $a->getRules('r'));
        $answer = $a->insert('r', ['v' => 'four', 'u' => 1]);
        $this->assertSame(0, $answer['n'] ?? null, 'an insert of a value the rule refuses');
        $this->assertStringStartsWith('unique:', $answer['error'] ?? '');
        $this->assertSame(['one', 'two', 'x', 'y', 'three'], $this->held());
        $this->assertSame(['n' => 1, 'keys' => [5]], $a->insert('r', ['v' => 'four', 'u' => 4]), 'a value the rule allows');
        $this->assertSame(0, $b->insert('r', ['v' => 'five', 'u' => 4])['n'] ?? null, 'b holds the rule too');
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test An insert of another instance at the start of a read session switches the database to shards (it has
     * assigned `shardSize` keys: API.md "Sharding"). The read of the instance whose session it is reads the new
     * generation: every record
     */
    public function theInstanceWhoseSessionItIsReadsTheLayoutAnotherSwitchedToInside(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($a));
        $this->assertSame(['one', 'two'], self::values($b));
        $this->atTheStartOfTheNextSession(function () use ($b) {
            $b->insert('r', [['v' => 'three'], ['v' => 'four'], ['v' => 'five']]);
        });
        $seen = self::values($a);
        Testing::set('sessionHook', null);
        $this->assertStringEndsWith('/generations/2/', $this->dbPath('r', 'gen'), 'the switch made generation 2');
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], $this->held());
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], $seen, 'the read of a, in the session the switch ran in');
        $this->assertSame(5, $a->count('r'));
    }

    /**
     * @test The same with an insert and with an update of the instance whose session it is: they write to the new
     * generation (keys in order, API.md "Insert"; the update changes every record), as a process that holds nothing
     * reads
     */
    public function theInstanceWhoseSessionItIsWritesTheLayoutAnotherSwitchedToInside(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($a));
        $this->assertSame(['one', 'two'], self::values($b));
        $this->atTheStartOfTheNextSession(function () use ($b) {
            $b->insert('r', [['v' => 'three'], ['v' => 'four'], ['v' => 'five']]);
        });
        $answer = null;
        try {
            $answer = $a->insert('r', ['v' => 'six']);
        } catch (\RuntimeException $e) {
            $answer = get_class($e) . ': ' . $e->getMessage();
        }
        Testing::set('sessionHook', null);
        $this->assertSame(['n' => 1, 'keys' => [5]], $answer, 'the insert of a, in the session the switch ran in');
        $this->assertSame([['one', 'two', 'three', 'four', 'five', 'six'], 6], $this->fresh($config));
        $answer = null;
        try {
            $answer = $a->update('r', [[], ['set' => ['w' => 1]]]);
        } catch (\RuntimeException $e) {
            $answer = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(['n' => 6], $answer, 'the update of a after the switch');
        $this->assertSame(6, $b->count('r', ['w' => 1]));
        $this->assertSame([['one', 'two', 'three', 'four', 'five', 'six'], 6], $this->fresh($config));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test The same with an update of the instance whose session it is: it changes every record of the new
     * generation, as a process that holds nothing reads
     */
    public function theInstanceWhoseSessionItIsUpdatesTheLayoutAnotherSwitchedToInside(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($a));
        $this->assertSame(['one', 'two'], self::values($b));
        $this->atTheStartOfTheNextSession(function () use ($b) {
            $b->insert('r', [['v' => 'three'], ['v' => 'four'], ['v' => 'five']]);
        });
        $answer = null;
        try {
            $answer = $a->update('r', [[], ['set' => ['w' => 1]]]);
        } catch (\RuntimeException $e) {
            $answer = get_class($e) . ': ' . $e->getMessage();
        }
        Testing::set('sessionHook', null);
        $this->assertSame(['n' => 5], $answer, 'the update of a, in the session the switch ran in');
        $this->assertSame(5, $b->count('r', ['w' => 1]));
        $this->assertSame([['one', 'two', 'three', 'four', 'five'], 5], $this->fresh($config));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test An insert of another instance inside an insert, after its append: the instance whose insert it is goes on
     * with what is in the files (both inserts have their keys in order: API.md "Insert"; its next write is done)
     * @dataProvider layouts
     */
    public function anInsertInsideTheInsertOfAnotherLeavesItsNextWritesAsTheyAre(array $config): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $inner = null;
        $done = false;
        Testing::setFaultHook(function ($point) use (&$inner, &$done, $b) {
            if ($point === 'append:after' && !$done) {
                $done = true; // (the insert of b passes the point too)
                $inner = $b->insert('r', ['v' => 'b']);
            }
        });
        $outer = $a->insert('r', ['v' => 'a']);
        Testing::setFaultHook(null);
        $this->assertSame(['n' => 1, 'keys' => [2]], $outer);
        $this->assertSame(['n' => 1, 'keys' => [3]], $inner);
        $answer = null;
        try {
            $answer = $a->update('r', [['v' => 'one'], ['set' => ['v' => 'ONE']]]);
        } catch (\RuntimeException $e) {
            $answer = get_class($e) . ': ' . $e->getMessage();
        }
        $this->assertSame(['n' => 1], $answer, 'a updates after b wrote inside its insert');
        $this->assertSame(['ONE', 'two', 'a', 'b'], $this->held());
        $this->assertSame(['ONE', 'two', 'a', 'b'], self::values($a));
        $this->assertSame(['ONE', 'two', 'a', 'b'], self::values($b));
        $this->assertSame([['ONE', 'two', 'a', 'b'], 4], $this->fresh($config));
    }

    /**
     * @test Another process switched the database to shards (a new epoch) since an instance last looked; it then joins
     * a session another instance of this process opened. Nothing in the process told it: it compares at its entry and
     * reads the new generation
     */
    public function anInstanceThatJoinsAfterAnotherProcessSwitchedToShardsReadsTheNewGeneration(): void
    {
        $this->withoutCacheCheck('sets the session hook itself, to run an instance inside a session of another');
        \noneDB::disableStaticCache();
        $config = ['shardingEnabled' => true, 'shardSize' => 3];
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $this->assertStringEndsWith('/generations/1/', $this->dbPath('r', 'gen'));
        $this->assertSame('ok', $this->runChild('$db = ' . $this->childDb($config) . ';
            $db->insert("r", [["v" => "three"], ["v" => "four"], ["v" => "five"]]); echo "ok";'));
        $this->assertStringEndsWith('/generations/2/', $this->dbPath('r', 'gen'), 'the third key switched the database to shards');
        $seen = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, $b) {
            $seen = [self::values($b), $b->count('r'), array_column($b->find('r', ['key' => 4]), 'v')];
        });
        $this->assertSame(['one', 'two', 'three', 'four', 'five'], self::values($a));
        $this->assertSame([['one', 'two', 'three', 'four', 'five'], 5, ['five']], $seen, 'inside the session of a');
    }

    /**
     * @test A read of an instance that joins writes nothing and tells nothing: it compares once at its entry (the state
     * moved with the write of the other), and the other instance keeps what it holds (ARCHITECTURE.md "Instances with
     * caches of their own": a call that wrote is told). Test-build counter `databaseDrops`
     */
    public function aReadOfAnInstanceThatJoinsTellsTheOthersNothing(): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another through a fault point');
        \noneDB::disableStaticCache();
        $a = $this->db(['shardingEnabled' => false]);
        $b = $this->db(['shardingEnabled' => false]);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $seen = null;
        $drops = null;
        Testing::setFaultHook(function ($point) use (&$seen, &$drops, $b) {
            if ($point === 'append:after' && $seen === null) {
                $before = Testing::get('indexStats')['databaseDrops'];
                $seen = self::values($b);
                $drops = Testing::get('indexStats')['databaseDrops'] - $before;
            }
        });
        $this->assertSame(['n' => 1, 'keys' => [2]], $a->insert('r', ['v' => 'three']));
        Testing::setFaultHook(null);
        $this->assertSame(['one', 'two', 'three'], $seen, 'b inside the insert of a, after its append');
        $this->assertSame(1, $drops, 'caches of the database dropped or refreshed by the read of b');
    }

    /**
     * @test A write of an instance that joins, under the same epoch: the other instance keeps what only grew. Its key
     * index stays and the line written is replayed into it (ARCHITECTURE.md "Instances with caches of their own"; the
     * test-build counters `loads`, `replayedLines`)
     */
    public function aWriteOfAnInstanceThatJoinsLeavesTheOthersWhatOnlyGrew(): void
    {
        $this->withoutCacheCheck('runs an instance inside a transaction of another');
        \noneDB::disableStaticCache();
        $a = $this->db(['shardingEnabled' => false]);
        $b = $this->db(['shardingEnabled' => false]);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($a));
        $this->assertSame(['one', 'two'], self::values($b));
        $seen = null;
        $loads = null;
        $a->transaction(['r'], function (\noneDB $t) use ($b, &$seen, &$loads) {
            $this->assertSame(['n' => 1, 'keys' => [2]], $b->insert('r', ['v' => 'three']));
            $before = Testing::get('indexStats');
            $seen = self::values($t);
            $after = Testing::get('indexStats');
            $loads = [$after['loads'] - $before['loads'], $after['replayedLines'] - $before['replayedLines']];
        });
        $this->assertSame(['one', 'two', 'three'], $seen);
        $this->assertSame([0, 1], $loads, 'key indexes loaded and lines replayed by the read of a after the write of b');
        $this->assertSame([['one', 'two', 'three'], 3], $this->fresh(['shardingEnabled' => false]));
    }

    /**
     * @test A transaction in which only another instance wrote is one operation that committed (API.md "Transactions":
     * `lastOperation` of a transaction, op `transaction`; DURABILITY.md: whichever instance ran it), and what it
     * wrote is there for a process that holds nothing
     * @dataProvider layouts
     */
    public function aTransactionInWhichOnlyAnotherInstanceWroteCommitsAsOneOperation(array $config): void
    {
        $this->withoutCacheCheck('runs an instance inside a transaction of another');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', ['v' => 'one']);
        $this->assertSame(['one'], self::values($b));
        $a->transaction(['r'], function () use ($b) {
            $this->assertSame(['n' => 1, 'keys' => [1]], $b->insert('r', ['v' => 'two']));
        });
        $last = $a->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'committed'], [$last['op'] ?? null, $last['outcome'] ?? null]);
        $this->assertSame([['one', 'two'], 2], $this->fresh($config));
        $this->assertSame(['one', 'two'], self::values($a));
        $this->assertTrue($a->checkIntegrity('r')['ok']);
    }

    /**
     * @test A write of another instance inside a write that then fails before it wrote anything itself: the
     * value being written runs the other instance from its `jsonSerialize()` when its line is made, and throws. The write of the other
     * instance is part of the one that failed: taken back with it, one operation `rolled_back` (DURABILITY.md
     * `lastOperation`: each outermost write is one operation, whichever instance ran it)
     * @dataProvider layouts
     */
    public function aWriteOfAnotherInstanceInsideAWriteThatFailsIsTakenBackWithIt(array $config): void
    {
        $this->withoutCacheCheck('runs an instance inside a write of another from a value being written');
        \noneDB::disableStaticCache();
        $a = $this->db($config);
        $b = $this->db($config);
        $a->insert('r', ['v' => 'one']);
        $this->assertSame(['one'], self::values($b));
        $value = new class ($a, $b) implements \JsonSerializable {
            public $seen = null;
            private $a;
            private $db;
            private $calls = 0;

            public function __construct(\noneDB $a, \noneDB $db)
            {
                $this->a = $a;
                $this->db = $db;
            }

            public function jsonSerialize(): mixed
            {
                // the second encoding is the one of the line, under the lock (the first checks the record before it)
                if (++$this->calls === 2) {
                    $this->db->insert('r', ['v' => 'b']);
                    $this->seen = array_column($this->a->find('r', 0), 'v'); // a holds the line of b
                    throw new \RuntimeException('no value');
                }
                return 1;
            }
        };
        $thrown = null;
        try {
            $a->insert('r', ['v' => 'a', 'x' => $value]);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        $this->assertSame('no value', $thrown);
        $this->assertSame(['one', 'b'], $value->seen, 'a read inside its insert, after the insert of b');
        $last = $a->getDurability()['lastOperation'];
        $this->assertSame(['insert', 'rolled_back'], [$last['op'] ?? null, $last['outcome'] ?? null]);
        $this->assertSame(['one'], $this->held());
        $this->assertSame(['one'], self::values($a));
        $this->assertSame(['one'], self::values($b));
        $this->assertSame([['one'], 1], $this->fresh($config));
        // A process that holds nothing writes a longer line where the cut one was
        $this->runChild('$db = ' . $this->childDb($config) . '; $db->insert("r", ["v" => "a much longer value than b"]);');
        $this->assertSame(['one', 'a much longer value than b'], self::values($a));
        $this->assertSame(['one', 'a much longer value than b'], self::values($b));
    }

    /** One instance with caches of its own, an instance that shares them while one with its own lives, the default */
    public static function cacheSetups(): array
    {
        return ['own caches' => ['own'], 'shared, an own-cache instance alive' => ['shared'], 'default' => ['default']];
    }

    private function instanceFor(string $setup, array $config): \noneDB
    {
        if ($setup === 'own') {
            \noneDB::disableStaticCache();
        } elseif ($setup === 'shared') {
            \noneDB::disableStaticCache();
            $this->alive = $this->db($config); // lives through the test, never opens the database
            \noneDB::enableStaticCache();
        }
        return $this->db($config);
    }

    /** @var \noneDB|null */
    private $alive = null;

    /**
     * @test docs/DURABILITY.md §2 (one rollback scope per outermost exclusive withLock()): a write
     * that the same instance makes inside it (here from the jsonSerialize() of a value being written) is part of it, and
     * goes back with it when the write fails. In a database without shards the key is given again (docs/API.md "Keys"),
     * so another process's record takes the place of the cut one: the instance must read it, not what it held of the cut
     * line (found by a review of the first version of this fix, which let a nested call's write count for that call only)
     * @dataProvider cacheSetups
     */
    public function aWriteNestedInAWriteThatFailsGoesBackWithIt(string $setup): void
    {
        $config = ['shardingEnabled' => false];
        $a = $this->instanceFor($setup, $config);
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $a->createFieldIndex('r', 'v');
        $this->assertSame([1], array_column($a->find('r', ['v' => 'two']), 'key'));
        $value = new class ($a) implements \JsonSerializable {
            public $seen = null;
            private $a;
            private $calls = 0;
            public function __construct(\noneDB $a)
            {
                $this->a = $a;
            }
            #[\ReturnTypeWillChange]
            public function jsonSerialize()
            {
                if (++$this->calls === 2) {
                    $this->a->insert('r', ['v' => 'inner']);
                    $this->seen = array_column($this->a->find('r', ['v' => 'inner']), 'key');
                    throw new \RuntimeException('no value');
                }
                return 1;
            }
        };
        try {
            $a->insert('r', ['v' => 'a', 'x' => $value]);
            $this->fail('the write fails');
        } catch (\RuntimeException $e) {
            $this->assertSame('no value', $e->getMessage());
        }
        $this->assertSame([2], $value->seen, 'the nested write saw its own record');
        $this->assertSame('{"n":1,"keys":[2]}', $this->runChild('$db = ' . $this->childDb($config) . '; echo json_encode($db->insert("r", ["v" => "other"]));'));
        $this->assertSame([2], array_column($a->find('r', ['v' => 'other']), 'key'));
        $this->assertSame([], $a->find('r', ['v' => 'inner']), 'the nested record went back with the write');
        $this->assertSame([0 => 'one', 1 => 'two', 2 => 'other'], array_column($a->find('r', 0), 'v', 'key'));
        $this->assertSame(3, $a->count('r'));
    }

    /**
     * @test docs/DURABILITY.md §2: `compact` and `convertToSharded` are operations, and `lastOperation` is the last one
     * of the process, whichever instance ran it. So also while an instance with caches of its own lives (their writes
     * run in a nested lock call)
     * @dataProvider cacheSetups
     */
    public function compactionAndTheSwitchToShardsAreReportedAsOperations(string $setup): void
    {
        $config = ['shardingEnabled' => true, 'shardSize' => 100, 'autoCompactThreshold' => 1];
        $a = $this->instanceFor($setup, $config);
        $this->assertSame(4, $a->insert('r', [['v' => 1], ['v' => 2], ['v' => 3], ['v' => 4]])['n']);
        $this->assertSame(['n' => 2], $a->delete('r', ['key' => [0, 1]]));
        $this->assertSame('delete', $a->getDurability()['lastOperation']['op']);
        $a->compact('r');
        $last = $a->getDurability()['lastOperation'];
        $this->assertSame(['compact', 'r', 'committed'], [$last['op'], $last['db'], $last['outcome']]);
        $this->assertFalse($a->getShardInfo('r')['sharded']);
        $a->convertToSharded('r');
        $last = $a->getDurability()['lastOperation'];
        $this->assertSame(['convertToSharded', 'r', 'committed'], [$last['op'], $last['db'], $last['outcome']]);
        $this->assertTrue($a->getShardInfo('r')['sharded']);
        $this->assertSame([3, 4], array_column($a->find('r', 0), 'v'));
    }
}
