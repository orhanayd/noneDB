<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * writerPriority (CONFIGURATION.md "Settings", STORAGE_FORMAT.md §4.2.2): the setting's values, the turnstile file
 * (place, size, permissions), what it costs (turnstile flocks per session), sessions that already hold the LOCK, the
 * one deadline of turnstile and LOCK, and processes without the setting, which ignore the turnstile.
 */
class WriterPrioritySettingTest extends RegressionTestCase
{
    private function turnstile(string $db): string
    {
        return $this->testDbDir . '.nonedb-maintenance/turnstile/' . $this->locatorOf($db, self::SECRET);
    }

    private function flocks(): int
    {
        return Testing::get('turnstileFlocks');
    }

    /**
     * @test The bool rules of CONFIGURATION.md: true/false, 1/0 and "1"/"0"/"true"/"false" (any case); anything else,
     * null included, is an InvalidArgumentException naming the setting; the default is off
     */
    public function theSettingTakesTheBoolValuesOnly(): void
    {
        foreach ([true, 1, '1', 'true', 'TRUE', 'True'] as $on) {
            $this->assertTrue(Testing::getOf($this->db(['writerPriority' => $on]), 'writerPriority'), var_export($on, true));
        }
        foreach ([false, 0, '0', 'false', 'FALSE'] as $off) {
            $this->assertFalse(Testing::getOf($this->db(['writerPriority' => $off]), 'writerPriority'), var_export($off, true));
        }
        $this->assertFalse(Testing::getOf($this->db(), 'writerPriority'), 'off by default');
        foreach (['yes', 'on', 2, -1, 1.0, '', [], null] as $bad) {
            try {
                $this->db(['writerPriority' => $bad]);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("'writerPriority'", $e->getMessage(), var_export($bad, true));
            }
        }
    }

    /**
     * @test With the setting on, a read session takes and releases the turnstile (2 flocks), a write the same (2);
     * the turnstile is .nonedb-maintenance/turnstile/{locator}: empty, filePermissions, its directory
     * directoryPermissions. Off: no flock, no file, no directory.
     */
    public function eachSessionTakesAndReleasesTheTurnstileOnce(): void
    {
        $off = $this->db();
        $off->insert('t', ['a' => 1]);
        $before = $this->flocks();
        $off->find('t', ['key' => 0]);
        $off->insert('t', ['a' => 2]);
        $off->update('t', [['key' => 0], ['set' => ['a' => 3]]]);
        $this->assertSame($before, $this->flocks(), 'off: no turnstile flock');
        $this->assertDirectoryDoesNotExist($this->testDbDir . '.nonedb-maintenance/turnstile');

        $db = $this->db(['writerPriority' => true]);
        $db->find('t', ['key' => 0]);
        $before = $this->flocks();
        $this->assertSame([['a' => 3, 'key' => 0]], $db->find('t', ['key' => 0]));
        $this->assertSame(2, $this->flocks() - $before, 'one read session');
        $before = $this->flocks();
        $this->assertSame(['n' => 1, 'keys' => [2]], $db->insert('t', ['a' => 4]));
        $this->assertSame(2, $this->flocks() - $before, 'one write');
        $before = $this->flocks();
        $this->assertSame(1, $db->update('t', [['key' => 1], ['set' => ['a' => 5]]])['n']);
        $this->assertSame(2, $this->flocks() - $before, 'one update');

        // One getMetrics() lock per session, as without the setting (the turnstile is no lock of its own)
        $before = $db->getMetrics()['process']['locks']['acquired'];
        $db->find('t', ['key' => 0]);
        $this->assertSame($before + 1, $db->getMetrics()['process']['locks']['acquired']);

        // The handles are kept: the same LOCK and turnstile handles from one session to the next
        $lock = $this->dbPath('t', 'lock');
        $held = [get_resource_id(Testing::get('lockHandles')[$lock]['fp']), get_resource_id(Testing::get('turnstiles')[$lock]['fp'])];
        $db->insert('t', ['a' => 6]);
        $db->find('t', ['key' => 0]);
        $this->assertSame($held, [get_resource_id(Testing::get('lockHandles')[$lock]['fp']), get_resource_id(Testing::get('turnstiles')[$lock]['fp'])]);

        $file = $this->turnstile('t');
        $this->assertFileExists($file);
        $this->assertSame(0, filesize($file), 'never written');
        if (PHP_OS_FAMILY !== 'Windows') { // POSIX permissions
            $this->assertSame(0640, fileperms($file) & 0777);
            $this->assertSame(0750, fileperms(dirname($file)) & 0777);
            $this->assertSame(0750, fileperms(dirname($file, 2)) & 0777);
        }
    }

    /**
     * @test A process that holds the database's LOCK takes no turnstile for a nested session, and an upgrade (shared
     * to exclusive) takes it again without waiting for itself; a transaction over two databases takes each turnstile
     * once, reads and writes inside take none
     */
    public function sessionsThatHoldTheLockNeverWaitForTheirOwnTurnstile(): void
    {
        $db = $this->db(['writerPriority' => true, 'lockTimeout' => 2]);
        $db->insert('a', ['v' => 1]);
        $db->insert('b', ['v' => 1]);
        $before = $this->flocks();
        $t = microtime(true);
        $seen = (function () {
            return $this->withLock('a', false, function () {
                $inner = $this->withLock('a', false, function () {
                    return 'nested read';
                });
                return [$inner, $this->withLock('a', true, function () {
                    return 'upgraded';
                })];
            }, 'read');
        })->call(Testing::engine($db));
        $this->assertSame(['nested read', 'upgraded'], $seen);
        $this->assertSame(4, $this->flocks() - $before, 'the read session (2) and the upgrade (2)');
        $this->assertLessThan(1.0, microtime(true) - $t, 'no wait');

        $before = $this->flocks();
        $db->transaction(['a', 'b'], function (\noneDB $db) {
            $db->find('a', ['key' => 0]);
            $db->insert('a', ['v' => 2]);
            $db->update('b', [['key' => 0], ['set' => ['v' => 2]]]);
        });
        $this->assertSame(4, $this->flocks() - $before, 'two databases, two flocks each');
        $this->assertSame([1, 2], array_column($db->find('a', 0), 'v'));
        $this->assertSame([2], array_column($db->find('b', 0), 'v'));
    }

    /**
     * @test The turnstile and the LOCK share one deadline: while another process holds the turnstile exclusively (a
     * writer waiting), a reader with the setting fails with LOCK_FAILED after lockTimeout, holding nothing; a process
     * without the setting ignores the turnstile and reads at once; once it is free, the reader reads
     */
    public function aHeldTurnstileStopsReadersUntilTheDeadline(): void
    {
        $db = $this->db(['writerPriority' => true, 'lockTimeout' => 0.5]);
        $db->insert('d', ['v' => 1]);
        $file = $this->turnstile('d');
        $this->assertFileExists($file);
        $go = sys_get_temp_dir() . '/nonedb_wp_hold_' . bin2hex(random_bytes(6));
        $script = $this->childScript('
$fp = fopen(' . var_export($file, true) . ', "c");
flock($fp, LOCK_EX);
file_put_contents(' . var_export($go, true) . ', "held");
$end = microtime(true) + 60; // never longer, whatever happens to the test
while (is_file(' . var_export($go, true) . ') && microtime(true) < $end) { usleep(10000); clearstatcache(); }
flock($fp, LOCK_UN);
');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['file', self::NULL_DEVICE, 'w'], 2 => ['file', self::NULL_DEVICE, 'w']], $pipes);
        try {
            for ($i = 0; $i < 500 && !is_file($go); $i++) {
                usleep(10000);
                clearstatcache();
            }
            $this->assertFileExists($go, 'the other process holds the turnstile');
            $was = $db->getMetrics()['process']['locks'];
            $t = microtime(true);
            try {
                $db->find('d', 0);
                $this->fail('read past a held turnstile');
            } catch (\RuntimeException $e) {
                $this->assertSame(\noneDB::LOCK_FAILED, $e->getCode());
            }
            $waited = microtime(true) - $t;
            $metrics = $db->getMetrics()['process']['locks'];
            $this->assertSame(1, $metrics['timeouts'] - $was['timeouts'], 'the timeout is counted');
            $this->assertSame(1, $metrics['waited'] - $was['waited'], 'one wait (for the turnstile)');
            $this->assertGreaterThanOrEqual(0.5, $metrics['waitSeconds'] - $was['waitSeconds']);
            $this->assertGreaterThanOrEqual(0.5, $waited);
            $this->assertLessThan(2.0, $waited);
            $this->assertSame([], Testing::get('lockRegistry'), 'nothing held');

            $plain = $this->db(['lockTimeout' => 0.5]);
            $this->assertSame([['v' => 1, 'key' => 0]], $plain->find('d', 0), 'without the setting: no turnstile');
        } finally {
            @unlink($go);
            proc_close($proc);
        }
        $this->assertSame([['v' => 1, 'key' => 0]], $db->find('d', 0), 'free again');
    }

    /**
     * @test Turnstile handles are kept like LOCK handles: no more than 64, closed by clearStaticCache(), and one opened
     * by another process (a pid that is not this one's) is never used
     */
    public function turnstileHandlesAreKeptLikeLockHandles(): void
    {
        $db = $this->db(['writerPriority' => true]);
        for ($i = 0; $i < 70; $i++) {
            $db->insert('h' . $i, ['i' => $i]);
        }
        $this->assertCount(64, Testing::get('turnstiles'));
        for ($i = 0; $i < 70; $i++) {
            $this->assertSame([$i], array_column($db->find('h' . $i, 0), 'i'));
        }
        $lock = $this->dbPath('h69', 'lock');
        $kept = Testing::get('turnstiles')[$lock]['fp'];
        $turnstiles = Testing::get('turnstiles');
        $turnstiles[$lock]['pid'] = getmypid() + 1;
        Testing::set('turnstiles', $turnstiles);
        $this->assertSame([69], array_column($db->find('h69', 0), 'i'));
        $this->assertNotSame(get_resource_id($kept), get_resource_id(Testing::get('turnstiles')[$lock]['fp']), 'another process\'s handle is not used');
        $this->assertSame(getmypid(), Testing::get('turnstiles')[$lock]['pid']);
        \noneDB::clearStaticCache();
        $this->assertSame([], Testing::get('turnstiles'), 'clearStaticCache closes them');
    }

    /**
     * @test A turnstile file removed while a process keeps its handle (STORAGE_FORMAT.md §4.2.2: harmless at any
     * time) is opened again: the next session works, and the file is back
     */
    public function aRemovedTurnstileIsOpenedAgain(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows removes no file that is open');
        }
        $db = $this->db(['writerPriority' => true]);
        $db->insert('r', ['v' => 1]);
        $file = $this->turnstile('r');
        $this->assertFileExists($file);
        $this->assertTrue(unlink($file));
        $this->assertSame(['n' => 1, 'keys' => [1]], $db->insert('r', ['v' => 2]));
        $this->assertFileExists($file);
        $this->assertSame(2, $db->count('r'));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §4.2.2: the turnstile is a file of no database, never written; DURABILITY.md §3: what
     * is no data and no record of a database is never synced. So in durable mode a read that makes the turnstile
     * (and its directory) syncs nothing, and a failing directory sync can't make it fail
     */
    public function makingTheTurnstileInDurableModeSyncsNothing(): void
    {
        $this->needsDirectorySyncs();
        \noneDB\Tests\Support\Testing::set('osFamily', 'Linux'); // durable mode is refused elsewhere (its rules are the same everywhere)
        $config = ['shardingEnabled' => false, 'durability' => 'durable'];
        $plain = $this->db($config);
        $this->assertSame(['n' => 1, 'keys' => [0]], $plain->insert('d', ['v' => 1]));
        unset($plain);
        \noneDB::clearStaticCache();
        $turnstiles = $this->testDbDir . '.nonedb-maintenance/turnstile';
        $this->assertDirectoryDoesNotExist($turnstiles, 'precondition: no process used writer priority yet');
        $synced = [];
        \noneDB\Tests\Support\Testing::set('syncFn', function ($fp, $kind, $path) use (&$synced) {
            $synced[] = $kind . ' ' . basename((string)$path);
            return $kind !== 'dir'; // every directory sync fails
        });
        try {
            $db = $this->db($config + ['writerPriority' => true]);
            $this->assertSame([1], array_column($db->find('d', 0), 'v'), 'the read');
        } finally {
            \noneDB\Tests\Support\Testing::set('syncFn', null);
        }
        $this->assertDirectoryExists($turnstiles);
        $this->assertSame([], $synced, 'a read syncs nothing');
    }
}
