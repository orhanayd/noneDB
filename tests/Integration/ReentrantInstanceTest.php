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
     * since are replayed into it), and compares once per state of the session: its next reads in the same session
     * use what the first one loaded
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
        $this->assertSame($state['gen'] . ':' . $state['epoch'], $noted, 'b noted the state of the session it compared with');
        $this->assertSame([0, 0], $loads, 'key indexes loaded and lines replayed by the second and third read of b');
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
        $a->insert('r', [['v' => 'one'], ['v' => 'two']]);
        $this->assertSame(['one', 'two'], self::values($b));
        $a->insert('r', ['v' => 'three']);
        $seen = null;
        $written = null;
        $this->atTheStartOfTheNextSession(function () use (&$seen, &$written, $a, $b) {
            $seen = self::values($b);
            $written = $b->insert('r', ['v' => 'four']);
            $seen = [$seen, self::values($a)];
        });
        $a->count('r');
        $this->assertSame([['one', 'two', 'three'], ['one', 'two', 'three', 'four']], $seen);
        $this->assertSame(['n' => 1, 'keys' => [3]], $written);
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($a));
        $this->assertSame(['one', 'two', 'three', 'four'], self::values($b));
    }
}
