<?php

namespace noneDB\Tests\Integration;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Formats;
use noneDB\Tests\Support\Testing;

/**
 * What a transaction leaves when something fails inside it or at its commit, in the process: the derived state a
 * rolled-back write must not leave behind, the marker that can't be made, the cleanup that fails after the commit,
 * the databases that were only named. Expected values are the documents' (docs/API.md "Transactions",
 * docs/STORAGE_FORMAT.md §4.2.1, §5.1, §7.4, docs/DURABILITY.md §3.1) and the test's own model.
 *
 * What a killed process leaves: tests/Crash/TransactionCrashTest.php.
 */
class TransactionFailureTest extends RegressionTestCase
{
    /** @var string[] directories made outside dbDir */
    private $outside = [];

    protected function tearDown(): void
    {
        foreach (['syncFn', 'writeFn', 'osFamily'] as $hook) {
            Testing::set($hook, null);
        }
        foreach ($this->outside as $dir) {
            $this->removeDirectoryTree($dir);
        }
        $this->outside = [];
        parent::tearDown();
    }

    /** The path of a directory outside dbDir (not made), removed after the test */
    private function outsideDir(string $what): string
    {
        return $this->outside[] = realpath(sys_get_temp_dir()) . "/nonedb_txnf_{$what}_" . bin2hex(random_bytes(6));
    }

    public static function layouts(): array
    {
        return ['one file' => [['shardingEnabled' => false]], 'shards' => [['shardingEnabled' => true, 'shardSize' => 3]]];
    }

    /** What a database holds: [key => record without its key] */
    private function held(\noneDB $db, string $name): array
    {
        $held = [];
        foreach ($db->find($name, 0) ?: [] as $record) {
            $key = $record['key'];
            unset($record['key']);
            $held[$key] = $record;
        }
        ksort($held);
        return $held;
    }

    /** What the lock file of a database says (the test's own reading, STORAGE_FORMAT.md §4.2.1) */
    private function area(string $name): array
    {
        clearstatcache();
        return Formats::transactionArea($this->dbPath($name, 'lock'));
    }

    /** `due` of ttl.next (STORAGE_FORMAT.md §5.1): false when the file is missing (due now) */
    private function due(string $name)
    {
        $file = $this->dbPath($name, 'gen') . 'ttl.next';
        clearstatcache();
        return is_file($file) ? json_decode(trim((string)file_get_contents($file)), true)['due'] : false;
    }

    // ------------------------------------------------------------------ expiry: ttl.next after a purge that is taken back

    /**
     * Records 0 … 5; "temp" (key 1) has expired and is still there (the rule was set after it was written: nothing has
     * purged yet), "stays" (key 4) expires in an hour, the others never
     * @return array [the model, the time "stays" expires]
     */
    private function expiring(\noneDB $db): array
    {
        $now = time();
        $this->assertSame(['ok' => true], $db->setRules('e', ['ttl' => ['field' => 'at', 'seconds' => 7200]]));
        $records = [['v' => 'a'], ['v' => 'temp', 'at' => $now - 100], ['v' => 'b'], ['v' => 'c'], ['v' => 'stays', 'at' => $now + 3600], ['v' => 'd']];
        $this->assertSame(6, $db->insert('e', $records)['n']);
        $this->assertSame(['ok' => true], $db->setRules('e', ['ttl' => ['field' => 'at', 'seconds' => 0]]));
        $this->assertSame($records, $this->held($db, 'e'), 'a new rule purges nothing, and a read does not either');
        return [$records, $now + 3600];
    }

    /**
     * @test STORAGE_FORMAT.md §5.1: `due` of ttl.next is never later than the earliest expiry of a record that is
     * there. A purgeExpired() inside a transaction deletes the expired records; when the transaction is taken back
     * they are there again, expired as before: the next write that appends data purges them (API.md "Rules").
     * @dataProvider layouts
     */
    public function aPurgeThatIsTakenBackLeavesTheRecordsDue(array $config): void
    {
        $db = $this->db($config);
        [$records, $stays] = $this->expiring($db);
        $temp = $records[1]['at'];
        try {
            $db->transaction(['e'], function (\noneDB $t) {
                $t->update('e', [['key' => 0], ['set' => ['w' => 1]]]);
                $this->assertSame(['n' => 1], $t->purgeExpired('e'));
                $this->assertFalse($t->exists('e', ['v' => 'temp']));
                throw new \DomainException('back');
            });
            $this->fail('the transaction returned');
        } catch (\DomainException $e) {
        }
        $this->assertSame($records, $this->held($db, 'e'), 'the purge was taken back with the transaction');
        $due = $this->due('e');
        $this->assertTrue($due === false || $due <= $temp, 'ttl.next is not later than the expiry of the record that is back: ' . json_encode($due));

        $this->assertSame(['n' => 1, 'keys' => [6]], $db->insert('e', ['v' => 'new']));
        unset($records[1]);
        $records[6] = ['v' => 'new'];
        $this->assertSame($records, $this->held($db, 'e'), 'the write purged what had expired');
        $this->assertSame($stays, $this->due('e'), 'and the next purge is due when the next record expires');
        $this->assertTrue($db->checkIntegrity('e')['ok']);
    }

    /**
     * @test The same when the process is killed inside the transaction, after its purge: the next session undoes the
     * transaction, the expired record is there again, and the next write purges it
     * @dataProvider layouts
     */
    public function aPurgeOfAKilledTransactionLeavesTheRecordsDue(array $config): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('needs POSIX signals');
        }
        $db = $this->db($config);
        [$records, $stays] = $this->expiring($db);
        $temp = $records[1]['at'];
        unset($db);
        \noneDB::clearStaticCache();
        // (started without a shell: a shell would report the kill of its child)
        $script = $this->childScript('$db = ' . $this->childDb($config) . ';
            $db->transaction(["e"], function ($t) {
                $t->update("e", [["key" => 0], ["set" => ["w" => 1]]]);
                echo json_encode($t->purgeExpired("e")), json_encode($t->exists("e", ["v" => "temp"]));
                posix_kill(getmypid(), SIGKILL);
            });');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertSame('{"n":1}false', $out);
        $this->assertContains('m', $this->area('e')['flags'], 'the database is pending');

        $db = $this->db($config);
        $this->assertSame($records, $this->held($db, 'e'), 'the next session undid the transaction');
        $due = $this->due('e');
        $this->assertTrue($due === false || $due <= $temp, 'ttl.next is not later than the expiry of the record that is back: ' . json_encode($due));
        $this->assertSame(['n' => 1, 'keys' => [6]], $db->insert('e', ['v' => 'new']));
        unset($records[1]);
        $records[6] = ['v' => 'new'];
        $this->assertSame($records, $this->held($db, 'e'), 'the write purged what had expired');
        $this->assertSame($stays, $this->due('e'));
        $this->assertTrue($db->checkIntegrity('e')['ok']);
    }

    /**
     * @test A purgeExpired() inside a transaction that commits: the records are gone, and ttl.next says when the next
     * one expires (a file that stayed early would make every later write look for expired records)
     * @dataProvider layouts
     */
    public function aPurgeThatIsCommittedSetsTheNextDueTime(array $config): void
    {
        $db = $this->db($config);
        [$records, $stays] = $this->expiring($db);
        $this->assertSame(['n' => 1], $db->transaction(['e'], function (\noneDB $t) {
            $t->update('e', [['key' => 0], ['set' => ['w' => 1]]]);
            return $t->purgeExpired('e');
        }));
        $records[0]['w'] = 1;
        unset($records[1]);
        $this->assertSame($records, $this->held($db, 'e'));
        $this->assertSame($stays, $this->due('e'), 'set by the purge that follows the commit');

        // ... and one that is the transaction's first write and finds nothing: nothing of the transaction can be
        // taken back at that point, so the time is set at once
        unlink($this->dbPath('e', 'gen') . 'ttl.next');
        $this->assertSame(['n' => 0], $db->transaction(['e'], function (\noneDB $t) use ($stays) {
            $purged = $t->purgeExpired('e');
            $this->assertSame($stays, $this->due('e'));
            return $purged;
        }));
        $this->assertSame($stays, $this->due('e'));
    }

    /**
     * @test ... and one that is the transaction's first write and finds expired records: its deletes begin the
     * journal, so it leaves ttl.next as the others do, and the purge that follows the commit sets it
     * @dataProvider layouts
     */
    public function aPurgeThatIsTheFirstWriteOfACommittedTransactionSetsTheNextDueTime(array $config): void
    {
        $db = $this->db($config);
        [$records, $stays] = $this->expiring($db);
        $this->assertSame(['n' => 1], $db->transaction(['e'], function (\noneDB $t) {
            return $t->purgeExpired('e');
        }));
        unset($records[1]);
        $this->assertSame($records, $this->held($db, 'e'));
        $this->assertSame($stays, $this->due('e'), 'set by the purge that follows the commit');
        $this->assertTrue($db->checkIntegrity('e')['ok']);
    }

    // ------------------------------------------------------------------ the marker, and what follows it

    private static function rec(int $i): array
    {
        return ['v' => "v$i", 'n' => $i];
    }

    /** Insert $count records: the model of the database, [key => record] */
    private function seed(\noneDB $db, string $name, int $count): array
    {
        $records = array_map([self::class, 'rec'], range(0, $count - 1));
        $this->assertSame($count, $db->insert($name, $records)['n']);
        return $records;
    }

    private function markers(): array
    {
        clearstatcache();
        $dir = $this->testDbDir . '.nonedb-maintenance/txn';
        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    /** Every file under the test directory (of one database: under its directory): [relative path => hash] */
    private function tree(?string $name = null): array
    {
        clearstatcache();
        $root = $name === null ? $this->testDbDir : $this->dbPath($name, 'home');
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                // (a lock file through Formats::lockFileBytes(): this process may hold it, and Windows locks are mandatory)
                $files[substr($file->getPathname(), strlen($root))] = $file->getFilename() === 'LOCK'
                    ? hash('sha256', Formats::lockFileBytes($file->getPathname())) : hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    /**
     * @test STORAGE_FORMAT.md §7.4: the creation of the marker is the commit of a transaction over several
     * databases. When it can't be made nothing is committed: every database is undone, the caller gets the failure,
     * the report says rolled back.
     */
    public function aMarkerThatCannotBeMadeCommitsNothing(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory an unprivileged process can make read-only');
        }
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        $db->transaction(['a', 'b'], function (\noneDB $t) { // the directory of the markers is there
            $t->update('a', [['key' => 0], ['set' => ['w' => 0]]]);
            $t->update('b', [['key' => 0], ['set' => ['w' => 0]]]);
        });
        $a[0]['w'] = $b[0]['w'] = 0;
        $markers = $this->testDbDir . '.nonedb-maintenance/txn';
        $this->assertDirectoryExists($markers);
        chmod($markers, 0555);
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) {
                $t->insert('a', self::rec(7));
                $t->delete('b', ['key' => 1]);
                return 'returned';
            });
            $thrown = null;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            chmod($markers, 0755);
        }
        $this->assertNotNull($thrown, 'the commit failed');
        $this->assertStringContainsString('marker', $thrown->getMessage());
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'rolled_back', false, ['a', 'b']], [$last['op'], $last['outcome'], $last['pendingRecovery'], $last['dbs']]);
        $this->assertSame([], $this->markers());
        foreach (['a' => $a, 'b' => $b] as $name => $records) {
            $area = $this->area($name);
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$name: nothing is left to recover");
            $this->assertSame($records, $this->held($db, $name), $name);
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
            $this->assertNotContains('transaction-rolled-back', array_column($db->getRecoveryLog($name), 'action'), "$name: undone in the process");
        }
        $this->assertSame(['n' => 1, 'keys' => [3]], $db->insert('a', self::rec(8)), 'one file: the key of the insert that was taken back is given again');
    }

    public static function markerWritesThatFail(): array
    {
        return ['the disk is full' => [null], 'the write stops after 10 bytes' => [10]];
    }

    /**
     * @test STORAGE_FORMAT.md §7.4: the marker commits only with its whole record. A write of the record that fails
     * commits nothing, in performance mode too (no sync to fail there): every database is undone, the caller gets the
     * failure, the report says rolled back, and neither the marker nor its temp file is left. A new process reads the
     * state before as well.
     * @dataProvider markerWritesThatFail
     */
    public function aMarkerWhoseRecordCannotBeWrittenCommitsNothing(?int $written): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        $calls = 0;
        Testing::set('writeFn', function ($fp, $bytes, $path) use ($written, &$calls) {
            if (preg_match('~/\.nonedb-maintenance/txn/[0-9a-f]{32}$~D', (string)$path) !== 1) {
                return fwrite($fp, $bytes);
            }
            $calls++;
            if ($written === null) {
                return false; // ENOSPC: nothing written
            }
            return $calls === 1 ? fwrite($fp, substr($bytes, 0, $written)) : 0; // then no progress
        });
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) {
                $t->insert('a', self::rec(7));
                $t->delete('b', ['key' => 1]);
                return 'returned';
            });
            $thrown = null;
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            Testing::set('writeFn', null);
        }
        $this->assertGreaterThan(0, $calls, 'the record of the marker was written');
        $this->assertNotNull($thrown, 'the commit failed');
        $this->assertStringContainsString('cannot write the marker', $thrown->getMessage());
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'rolled_back', false, ['a', 'b']], [$last['op'], $last['outcome'], $last['pendingRecovery'], $last['dbs']]);
        $this->assertSame([], $this->markers(), 'neither the marker nor its temp file');
        foreach (['a' => $a, 'b' => $b] as $name => $records) {
            $area = $this->area($name);
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$name: nothing is left to recover");
            $this->assertSame($records, $this->held($db, $name), $name);
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
            $this->assertNotContains('transaction-rolled-back', array_column($db->getRecoveryLog($name), 'action'), "$name: undone in the process");
        }
        unset($db);
        \noneDB::clearStaticCache();
        $other = $this->db($config);
        $this->assertSame([$a, $b], [$this->held($other, 'a'), $this->held($other, 'b')], 'a new process');
    }

    /**
     * @test STORAGE_FORMAT.md §7.4: the rename that gives the marker its name is the commit point. A rename that fails
     * commits nothing: every database is undone, the temp file goes, the report says rolled back.
     */
    public function aMarkerThatCannotBeRenamedCommitsNothing(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        $calls = 0;
        Testing::set('renameFn', function ($from, $to) use (&$calls) {
            if (preg_match('~/\.nonedb-maintenance/txn/[0-9a-f]{32}$~D', (string)$to) !== 1) {
                return rename($from, $to);
            }
            $calls++;
            $this->assertMatchesRegularExpression('~^' . preg_quote($to, '~') . '\.tmp[0-9a-f]{8}$~D', (string)$from, 'the temp file of the marker, in its directory');
            $this->assertNotNull(Formats::openSealedRecord((string)file_get_contents($from), 'txn'), 'it holds the whole record before the rename');
            return false;
        });
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) {
                $t->update('a', [['key' => 0], ['set' => ['w' => 1]]]);
                $t->insert('b', self::rec(9));
            });
            $thrown = null;
        } catch (\PHPUnit\Framework\Exception $e) {
            throw $e; // an assertion of the seam
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            Testing::set('renameFn', null);
        }
        $this->assertGreaterThan(0, $calls, 'the marker was renamed into place');
        $this->assertNotNull($thrown, 'the commit failed');
        $this->assertStringContainsString('cannot rename the marker', $thrown->getMessage());
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'rolled_back', false], [$last['op'], $last['outcome'], $last['pendingRecovery']]);
        $this->assertSame([], $this->markers(), 'neither the marker nor its temp file');
        foreach (['a' => $a, 'b' => $b] as $name => $records) {
            $this->assertSame([[], null], [$this->area($name)['flags'], $this->area($name)['header']], $name);
            $this->assertSame($records, $this->held($db, $name), $name);
        }
    }

    /**
     * @test STORAGE_FORMAT.md §7.4: the id of a transaction is 16 hex digits of its own and the digest of the databases
     * named in transaction(); two transactions over the same databases have ids of their own
     */
    public function theIdOfATransactionIsItsOwnAndMadeOfItsDatabases(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 2);
        $this->seed($db, 'b', 2);
        $ids = [];
        $this->setFaultHook(function ($point, $context) use (&$ids) {
            if ($point === 'txn:begin') {
                $ids[] = $context['id'];
            }
        });
        foreach ([1, 2] as $round) {
            $db->transaction(['b', 'a'], function (\noneDB $t) use ($round) {
                $t->update('a', [['key' => 0], ['set' => ['w' => $round]]]);
                $t->update('b', [['key' => 0], ['set' => ['w' => $round]]]);
            });
        }
        $this->setFaultHook(null);
        $this->assertCount(4, $ids, 'each transaction begins in both databases');
        $this->assertSame([$ids[0], $ids[2]], [$ids[1], $ids[3]], 'one id per transaction');
        $this->assertNotSame($ids[0], $ids[2], 'two transactions, two ids');
        $named = [$this->locatorOf('a'), $this->locatorOf('b')];
        foreach ([$ids[0], $ids[2]] as $id) {
            $this->assertSame(Formats::transactionId($named, substr($id, 0, 16)), $id, 'the id is made of the named databases');
        }
    }

    /**
     * @test STORAGE_FORMAT.md §7.4: the temp file of the marker is closed before its rename (Windows renames no open
     * file), and the rename takes it whole
     */
    public function theTempFileOfTheMarkerIsClosedBeforeItsRename(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 2);
        $this->seed($db, 'b', 2);
        $handle = null;
        $seen = [];
        Testing::set('writeFn', function ($fp, $bytes, $path) use (&$handle) {
            if (preg_match('~/\.nonedb-maintenance/txn/[0-9a-f]{32}$~D', (string)$path) === 1) {
                $handle = $fp;
            }
            return fwrite($fp, $bytes);
        });
        Testing::set('renameFn', function ($from, $to) use (&$handle, &$seen) {
            if (preg_match('~/\.nonedb-maintenance/txn/[0-9a-f]{32}$~D', (string)$to) === 1) {
                $seen[] = [$handle !== null, is_resource($handle)];
            }
            return rename($from, $to);
        });
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) {
                $t->update('a', [['key' => 0], ['set' => ['w' => 1]]]);
                $t->update('b', [['key' => 0], ['set' => ['w' => 1]]]);
            });
        } finally {
            Testing::set('writeFn', null);
            Testing::set('renameFn', null);
        }
        $this->assertSame([[true, false]], $seen, 'one rename of the marker, its record written through a handle that is closed by then');
        $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome']);
        $this->assertSame([], $this->markers(), 'every database has its End write: the marker is gone');
    }

    /**
     * A write seam that fails the End write of a transaction (the state record without "m" and a header of spaces,
     * §4.2.1) in the lock file of $name, once
     */
    private function failTheEndWriteOf(string $name): void
    {
        $lock = $this->dbPath($name, 'lock');
        $failed = false;
        Testing::set('writeFn', function ($fp, $bytes, $path) use ($lock, &$failed) {
            if (!$failed && $path === $lock && strlen($bytes) === 256 && trim(substr($bytes, 128)) === '') {
                return !($failed = true);
            }
            return fwrite($fp, $bytes);
        });
    }

    /**
     * @test API.md "Transactions", the table of outcomes: cleaning up after the commit fails. The End write of one
     * database of a committed transaction can't be written: the caller gets the callback's value and `committed`.
     * That database stays pending with the marker, the reports show it and change nothing, and its next session
     * completes it; the other one has its End write.
     * @dataProvider layouts
     */
    public function anEndWriteThatFailsAfterTheMarkerLeavesItsDatabaseToItsNextSession(array $config): void
    {
        $this->withoutCacheCheck('the End write fails on purpose: the database stays pending, or its state record unwritten, for its next session (STORAGE_FORMAT.md §7.4, DURABILITY.md §3.1)');
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 5);
        $b = $this->seed($db, 'b', 5);
        $this->failTheEndWriteOf('b');
        try {
            $value = $db->transaction(['a', 'b'], function (\noneDB $t) {
                $t->update('a', [['key' => 1], ['set' => ['w' => 1]]]);
                $t->delete('b', ['key' => 4]);
                $t->update('b', [['key' => 0], ['set' => ['w' => 2]]]);
                return 'the value';
            });
        } finally {
            Testing::set('writeFn', null);
        }
        $this->assertSame('the value', $value);
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'a', 'committed', null], [$last['op'], $last['db'], $last['outcome'], $last['reason']]);
        $a[1]['w'] = 1;
        $b[0]['w'] = 2;
        unset($b[4]);

        // What the files say before anything else looks
        $area = $this->area('b');
        $this->assertContains('m', $area['flags'], 'b is pending: ' . $area['record']);
        $this->assertSame($area['epoch'], $area['header']['epoch'] ?? null, 'the header has the epoch of the record: a pending transaction, not a maintenance');
        $this->assertSame([[], null], [$this->area('a')['flags'], $this->area('a')['header']], 'a has its End write');
        $this->assertCount(1, $this->markers(), 'the marker stays while b names it');
        $tree = $this->tree();
        $report = $db->checkIntegrity('b');
        $this->assertSame([false, true, 'pending'], [$report['ok'], $report['pendingRecovery'], $report['transaction']['state'] ?? null]);
        $this->assertSame($tree, $this->tree(), 'a report changes nothing');

        // Its next session completes it
        $this->assertSame($b, $this->held($db, 'b'));
        $this->assertSame($a, $this->held($db, 'a'));
        $this->assertSame([[], null], [$this->area('b')['flags'], $this->area('b')['header']]);
        $this->assertSame([], $this->markers(), 'no database names the marker any more');
        $this->assertContains('transaction-completed', array_column($db->getRecoveryLog('b'), 'action'));
        $this->assertNotContains('transaction-rolled-back', array_column($db->getRecoveryLog('b'), 'action'));
        foreach (['a', 'b'] as $name) {
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
        }
        unset($db);
        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame(['a' => $a, 'b' => $b], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b')], 'a process that held nothing');
    }

    /**
     * @test The same when work follows the write of that database (here the switch to shards, due with the fourth
     * key): it does not run in a session whose End write failed. It would write a new lock epoch into a state
     * record that still says "m" beside the header of the old one, which reads as a maintenance that never ends
     * (§4.2.1). The database is completed by its next session, and the work follows a later write.
     */
    public function workThatFollowsAWriteDoesNotRunWhenItsEndWriteFailed(): void
    {
        $this->withoutCacheCheck('the End write fails on purpose: the database stays pending, or its state record unwritten, for its next session (STORAGE_FORMAT.md §7.4, DURABILITY.md §3.1)');
        $config = ['shardingEnabled' => true, 'shardSize' => 4];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        $this->failTheEndWriteOf('b');
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) {
                $t->update('a', [['key' => 1], ['set' => ['w' => 1]]]);
                $this->assertSame([3, 4], $t->insert('b', [self::rec(3), self::rec(4)])['keys']); // the fourth key of b is given
            });
        } finally {
            Testing::set('writeFn', null);
        }
        $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome']);
        $area = $this->area('b');
        $this->assertContains('m', $area['flags'], $area['record']);
        $this->assertSame($area['epoch'], $area['header']['epoch'] ?? null, 'still the pending transaction, under the epoch it was written with');
        $this->assertFileDoesNotExist($this->dbPath('b', 'shards'), 'the switch has not run');

        $b[3] = self::rec(3);
        $b[4] = self::rec(4);
        $a[1]['w'] = 1;
        $this->assertSame($b, $this->held($db, 'b'), 'the next session completes the database');
        $this->assertSame($a, $this->held($db, 'a'));
        $this->assertSame([], $this->markers());
        $this->assertFalse($db->getShardInfo('b')['sharded'], 'a read switches nothing');
        $this->assertSame([5], $db->insert('b', self::rec(5))['keys']);
        $this->assertTrue($db->getShardInfo('b')['sharded'], 'the switch follows the next write');
        $b[5] = self::rec(5);
        $this->assertSame($b, $this->held($db, 'b'));
        $this->assertTrue($db->checkIntegrity('b')['ok']);
    }

    /**
     * @test Durable mode: the End write of a database after the marker is written and its sync fails (cleanup:
     * the caller gets the callback's value). The session of that database writes its state record no more: here
     * it would have one more write to do, taking away the flag "j" the flush of the write buffer had set before
     * the transaction's first write, and that write would put the mark "m" back beside a header that is closed,
     * which reads as a maintenance that never ends (§4.2.1).
     */
    public function aSessionWhoseEndWriteCouldNotBeConfirmedWritesItsStateRecordNoMore(): void
    {
        $this->withoutCacheCheck('the End write fails on purpose: the database stays pending, or its state record unwritten, for its next session (STORAGE_FORMAT.md §7.4, DURABILITY.md §3.1)');
        $this->needsDirectorySyncs();
        Testing::set('osFamily', 'Linux'); // durable mode is refused elsewhere (its rules are the same everywhere)
        $lock = null;
        $began = false;
        $failed = 0;
        Testing::set('syncFn', function ($fp, $kind, $path) use (&$lock, &$began, &$failed) {
            if ($kind !== 'file' || $path !== $lock) {
                return true;
            }
            // the sync of the lock file of "b" fails once its record has lost the "m" it had: the sync of its End write
            $marked = in_array('m', explode(' ', rtrim((string)file_get_contents($path, false, null, 0, 128))), true);
            $began = $began || $marked;
            if ($began && !$marked) {
                $failed++;
                return false;
            }
            return true;
        });
        $config = ['shardingEnabled' => true, 'shardSize' => 4, 'durability' => 'durable', 'cacheMemoryLimit' => 0];
        $plain = $this->db($config);
        $a = $this->seed($plain, 'a', 3);
        $b = $this->seed($plain, 'b', 9); // shards 0, 1, 2
        $this->assertTrue($plain->getShardInfo('b')['sharded']);
        unset($plain);
        $db = $this->db($config + ['bufferEnabled' => true]);
        $this->assertSame(['n' => 1], $db->insert('b', self::rec(9)), 'waits in the write buffer');
        $lock = $this->dbPath('b', 'lock');

        $value = $db->transaction(['a', 'b'], function (\noneDB $t) {
            $t->update('a', [['key' => 1], ['set' => ['w' => 1]]]);
            $t->update('b', [['key' => 0], ['set' => ['w' => 2]]]);
            return 'the value';
        });
        $this->assertSame('the value', $value);
        $this->assertSame(1, $failed, 'the sync of the End write of b failed');
        $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome']);
        Testing::set('syncFn', function () {
            return true;
        });
        $a[1]['w'] = 1;
        $b[0]['w'] = 2;
        $b[9] = self::rec(9);
        $this->assertSame($b, $this->held($db, 'b'), 'the next session reads the database');
        $this->assertSame($a, $this->held($db, 'a'));
        $this->assertNotContains('m', $this->area('b')['flags']);
        $this->assertTrue($db->checkIntegrity('b')['ok']);
        unset($db);
        \noneDB::clearStaticCache();
        $this->assertSame($b, $this->held($this->db($config), 'b'), 'a process that held nothing');
    }

    // ------------------------------------------------------------------ the databases that were only named

    public static function lockOrders(): array
    {
        return ['the database that is written holds the first lock' => [0], 'it holds the last lock' => [1]];
    }

    /**
     * @test DURABILITY.md §3.1: the commit of the one database a transaction wrote to can't be confirmed (durable
     * mode: the sync of its End write fails): OUTCOME_UNKNOWN. That is the outcome of the database that was written:
     * a database the transaction named and did not write has no byte changed, and nothing to recover. Whichever of
     * the two holds the first lock (the locks are taken in the order of their paths, and given back in reverse: the
     * failure passes the database that holds the first one).
     * @dataProvider lockOrders
     */
    public function anUnknownOutcomeIsThatOfTheDatabaseThatWasWritten(int $position): void
    {
        $this->needsDirectorySyncs();
        Testing::set('osFamily', 'Linux'); // durable mode is refused elsewhere (its rules are the same everywhere)
        $lock = null;
        $began = false;
        Testing::set('syncFn', function ($fp, $kind, $path) use (&$lock, &$began) {
            if ($kind !== 'file' || $path !== $lock) {
                return true;
            }
            // the sync of the lock file of the written database fails once its record has lost the "m" it had: the
            // commit's own sync
            $marked = in_array('m', explode(' ', rtrim((string)file_get_contents($path, false, null, 0, 128))), true);
            $began = $began || $marked;
            return !($began && !$marked);
        });
        $db = $this->db(['shardingEnabled' => false, 'durability' => 'durable', 'cacheMemoryLimit' => 0]);
        $names = ['a', 'b'];
        usort($names, function (string $x, string $y) {
            return strcmp($this->dbPath($x, 'lock'), $this->dbPath($y, 'lock'));
        });
        $written = $names[$position];
        $named = $names[1 - $position];
        $w = $this->seed($db, $written, 3);
        $n = $this->seed($db, $named, 3);
        $this->assertSame($n, $this->held($db, $named));
        $lock = $this->dbPath($written, 'lock');
        $quiet = $this->tree($named);
        try {
            $db->transaction([$named, $written], function (\noneDB $t) use ($named, $written) {
                $this->assertSame(3, $t->count($named));
                $t->update($written, [['key' => 2], ['set' => ['w' => 1]]]);
            });
            $this->fail('the sync of the commit failed');
        } catch (\RuntimeException $e) {
            $this->assertSame(\noneDB::OUTCOME_UNKNOWN, $e->getCode(), $e->getMessage());
        }
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', $named, 'unknown', [$named, $written]], [$last['op'], $last['db'], $last['outcome'], $last['dbs']]);
        $this->assertSame($quiet, $this->tree($named), 'no byte of the database that was only named changed');
        Testing::set('syncFn', function () {
            return true;
        });
        $w[2]['w'] = 1;
        $this->assertSame($w, $this->held($db, $written), 'the record of the commit was written: every reader finds the transaction applied');
        $this->assertSame($n, $this->held($db, $named));
        $this->assertSame($quiet, $this->tree($named));
        $this->assertTrue($db->checkIntegrity($written)['ok']);
    }

    /**
     * @test The same for the work that follows a write after its commit (here the purge of an expired record,
     * due by ttl.next): it does not run in a session whose End write could not be confirmed. Its first state
     * record would put the mark "m" back beside a header that is closed.
     */
    public function workAfterTheCommitDoesNotRunWhenTheEndWriteCouldNotBeConfirmed(): void
    {
        $this->withoutCacheCheck('the End write fails on purpose: the database stays pending, or its state record unwritten, for its next session (STORAGE_FORMAT.md §7.4, DURABILITY.md §3.1)');
        $this->needsDirectorySyncs();
        Testing::set('osFamily', 'Linux'); // durable mode is refused elsewhere (its rules are the same everywhere)
        $lock = null;
        $began = false;
        $failed = 0;
        Testing::set('syncFn', function ($fp, $kind, $path) use (&$lock, &$began, &$failed) {
            if ($kind !== 'file' || $path !== $lock) {
                return true;
            }
            $marked = in_array('m', explode(' ', rtrim((string)file_get_contents($path, false, null, 0, 128))), true);
            $began = $began || $marked;
            if ($began && !$marked) {
                $failed++;
                return false;
            }
            return true;
        });
        $config = ['shardingEnabled' => true, 'shardSize' => 3, 'durability' => 'durable', 'cacheMemoryLimit' => 0];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 3);
        [$records] = $this->expiring($db); // "e": six records in two shards, key 1 has expired and is still there
        $lock = $this->dbPath('e', 'lock');

        $db->transaction(['a', 'e'], function (\noneDB $t) {
            $t->update('a', [['key' => 1], ['set' => ['w' => 1]]]);
            $t->update('e', [['key' => 0], ['set' => ['w' => 2]]]);
        });
        $this->assertSame(1, $failed, 'the sync of the End write of e failed');
        $this->assertSame('committed', $db->getDurability()['lastOperation']['outcome']);
        Testing::set('syncFn', function () {
            return true;
        });
        $records[0]['w'] = 2;
        $this->assertSame($records, $this->held($db, 'e'), 'the next session reads the database, and nothing was purged in the session that failed');
        $this->assertNotContains('m', $this->area('e')['flags']);
        $this->assertSame(['n' => 1, 'keys' => [6]], $db->insert('e', ['v' => 'new']));
        unset($records[1]);
        $records[6] = ['v' => 'new'];
        $this->assertSame($records, $this->held($db, 'e'), 'the purge follows the next write');
        $this->assertTrue($db->checkIntegrity('e')['ok']);
    }

    // ------------------------------------------------------------------ the lock file is written as often as the protocol says

    /**
     * @test STORAGE_FORMAT.md §4.2.1, DURABILITY.md §3.1: a journaled write over F data files of a database writes
     * its lock file F + 1 times: Begin (the record with "m", the header and the first file's line, one write), a
     * line for each further file, and End (one write). Nothing else: no flag of its own for a shard, no write for
     * the generation beside the Begin write.
     */
    public function aJournaledWriteWritesTheLockFileOnceToBeginOnceForEachFurtherFileAndOnceToEnd(): void
    {
        $counted = [];
        $count = function (array $names) use (&$counted) {
            $locks = [];
            foreach ($names as $name) {
                $locks[$this->dbPath($name, 'lock')] = $name;
                $counted[$name] = [];
            }
            Testing::set('writeFn', function ($fp, $bytes, $path) use ($locks, &$counted) {
                if (isset($locks[$path])) {
                    $counted[$locks[$path]][] = strlen($bytes);
                }
                return fwrite($fp, $bytes);
            });
        };
        // (no compaction after a write: that work follows the commit and writes the state record on its own)
        $single = $this->db(['shardingEnabled' => false, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 1000]);
        $this->seed($single, 'one', 5);
        $this->seed($single, 'two', 5);
        $sharded = $this->db(['shardingEnabled' => true, 'shardSize' => 3, 'cacheMemoryLimit' => 0, 'autoCompactThreshold' => 1000]);
        $this->seed($sharded, 'shd', 9); // shards 0, 1, 2
        $this->assertTrue($sharded->getShardInfo('shd')['sharded']);
        foreach (['one', 'two', 'shd'] as $name) {
            $this->held($name === 'shd' ? $sharded : $single, $name); // what a first read writes is written
        }

        $count(['one']);
        $this->assertSame(1, count($single->bulkWrite('one', [['update', ['key' => 0], ['set' => ['w' => 1]]]])['results'] ?? []));
        $this->assertCount(2, $counted['one'], 'one file: Begin and End: ' . json_encode($counted['one']));
        $this->assertSame(256, $counted['one'][1], 'End is the record and a header of spaces');
        $this->assertGreaterThan(256, $counted['one'][0], 'Begin carries the first line');

        $count(['one']);
        $single->bulkWrite('one', [['insert', self::rec(7)], ['delete', ['key' => 1]], ['update', ['key' => 2], ['set' => ['w' => 1]]]]);
        $this->assertCount(2, $counted['one'], 'however many entries: ' . json_encode($counted['one']));

        $count(['shd']);
        $sharded->bulkWrite('shd', [['update', ['key' => 0], ['set' => ['w' => 1]]], ['update', ['key' => 4], ['set' => ['w' => 1]]], ['update', ['key' => 8], ['set' => ['w' => 1]]]]);
        $this->assertCount(4, $counted['shd'], 'three shards: Begin, two lines, End: ' . json_encode($counted['shd']));

        $count(['shd']);
        $sharded->bulkWrite('shd', [['insert', self::rec(20)], ['delete', ['key' => 3]]]); // key 9: a new shard (3); the delete: shard 1
        $this->assertCount(3, $counted['shd'], 'an insert into a new shard and a delete in another: Begin, one line, End: ' . json_encode($counted['shd']));

        $count(['one', 'two']);
        $single->transaction(['one', 'two'], function (\noneDB $t) {
            $t->update('one', [['key' => 3], ['set' => ['w' => 1]]]);
            $t->insert('two', self::rec(8));
            $t->update('one', [['key' => 4], ['set' => ['w' => 1]]]);
        });
        $this->assertSame([2, 2], [count($counted['one']), count($counted['two'])], 'a transaction: Begin and End in each database: ' . json_encode($counted));

        $count(['one', 'two']);
        $single->transaction(['one', 'two'], function (\noneDB $t) {
            $t->find('one', 0);
            $t->count('two');
        });
        $this->assertSame([0, 0], [count($counted['one']), count($counted['two'])], 'one that writes nothing writes nothing');
    }

    // ------------------------------------------------------------------ the report after the commit point

    /**
     * @test The table of outcomes: what fails after the commit point is none of the commit. Here an exception leaves
     * the write of a database that was only named, after the one database that was written has its End write: the
     * caller gets it, and the report says committed.
     */
    public function anExceptionAfterTheCommitPointLeavesTheTransactionCommitted(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $names = ['a', 'b'];
        usort($names, function (string $x, string $y) {
            return strcmp($this->dbPath($x, 'lock'), $this->dbPath($y, 'lock'));
        });
        [$outer, $inner] = $names; // the locks are taken in the order of their paths: the second one is released first
        $model = [$outer => $this->seed($db, $outer, 3), $inner => $this->seed($db, $inner, 3)];
        $scopes = 0;
        $this->setFaultHook(function (string $point) use (&$scopes) {
            if ($point === 'scope:commit' && ++$scopes === 2) {
                throw new \RuntimeException('after the commit');
            }
        });
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) use ($inner) {
                $t->update($inner, [['key' => 1], ['set' => ['w' => 1]]]);
            });
            $thrown = null;
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            $this->setFaultHook(null);
        }
        $this->assertSame('after the commit', $thrown === null ? null : $thrown->getMessage());
        $last = $db->getDurability()['lastOperation'];
        $this->assertSame(['transaction', 'committed', 'after the commit'], [$last['op'], $last['outcome'], $last['reason']]);
        $model[$inner][1]['w'] = 1;
        foreach ($model as $name => $records) {
            $area = $this->area($name);
            $this->assertSame([[], null], [array_values(array_intersect($area['flags'], ['m', 'J'])), $area['header']], $name);
            $this->assertSame($records, $this->held($db, $name), $name);
        }
    }

    // ------------------------------------------------------------------ the first thing a store sees, another durability, a process that ends

    /**
     * @test A transaction as the first thing a store sees: the store is made, as by any first write (the transaction
     * holds the store's lock shared from then on), a database that is only read does not come into being, and one
     * that is written does
     */
    public function aTransactionCanBeTheFirstUseOfAStore(): void
    {
        $this->assertFileDoesNotExist($this->testDbDir . 'STORE');
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame([[], ['n' => 1, 'keys' => [0]]], $db->transaction(['ghost', 'made'], function (\noneDB $t) {
            return [$t->find('ghost', 0), $t->insert('made', self::rec(0))];
        }));
        $this->assertFileExists($this->testDbDir . 'STORE');
        $this->assertSame(['made'], $db->getDBs(false));
        $this->assertSame([0 => self::rec(0)], $this->held($db, 'made'));
        $this->assertTrue($db->checkIntegrity('made')['ok']);
    }

    /**
     * @test API.md "Transactions": a write through an instance of another durability is refused with LogicException,
     * whichever write it is; nothing of it is applied, and the transaction goes on
     */
    public function everyWriteThroughAnInstanceOfAnotherDurabilityIsRefused(): void
    {
        Testing::set('osFamily', 'Linux'); // durable mode is refused elsewhere (its rules are the same everywhere)
        Testing::set('syncFn', function () {
            return true;
        });
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 4);
        $this->assertSame(['ok' => true], $db->setRules('a', ['ttl' => ['field' => 'at', 'seconds' => 0]]));
        $durable = $this->db(['shardingEnabled' => false, 'durability' => 'durable']);
        $writes = [
            'insert' => function (\noneDB $d) {
                return $d->insert('a', self::rec(9));
            },
            'update' => function (\noneDB $d) {
                return $d->update('a', [['key' => 0], ['set' => ['w' => 1]]]);
            },
            'delete' => function (\noneDB $d) {
                return $d->delete('a', ['key' => 0]);
            },
            'increment' => function (\noneDB $d) {
                return $d->increment('a', ['key' => 0], 'n');
            },
            'decrement' => function (\noneDB $d) {
                return $d->decrement('a', ['key' => 0], 'n');
            },
            'bulkWrite' => function (\noneDB $d) {
                return $d->bulkWrite('a', [['insert', self::rec(9)]]);
            },
            'purgeExpired' => function (\noneDB $d) {
                return $d->purgeExpired('a');
            },
            'query.update' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->update(['w' => 1]);
            },
            'query.modify' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->modify(['inc' => ['n' => 1]]);
            },
            'query.upsert' => function (\noneDB $d) {
                return $d->query('a')->where(['v' => 'none'])->upsert(['set' => ['n' => 1]]);
            },
            'query.increment' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->increment('n');
            },
            'query.decrement' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->decrement('n');
            },
            'query.findOneAndUpdate' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->findOneAndUpdate(['set' => ['w' => 1]]);
            },
            'query.findOneAndDelete' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->findOneAndDelete();
            },
            'query.delete' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->delete();
            },
            'query.removeFields' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->removeFields(['n']);
            },
        ];
        $seen = [];
        $value = $db->transaction(['a'], function (\noneDB $t) use ($durable, $writes, &$seen) {
            $t->insert('a', self::rec(4));
            foreach ($writes as $what => $write) {
                try {
                    $seen[$what] = 'answered ' . json_encode($write($durable));
                } catch (\LogicException $e) {
                    $seen[$what] = 'LogicException';
                }
            }
            $this->assertSame(5, $durable->count('a'), 'it may read');
            return 'the transaction goes on';
        });
        $this->assertSame(array_fill_keys(array_keys($writes), 'LogicException'), $seen);
        $this->assertSame('the transaction goes on', $value);
        $this->assertSame($a + [4 => self::rec(4)], $this->held($db, 'a'), 'nothing of the refused writes was applied');
    }

    /**
     * @test A process that ends inside the callback (exit) has left its transaction as a killed one has: what its
     * shutdown still does works on a store nothing holds any more. Here a key operation, which needs the store's
     * lock for itself and settles the transaction first: both databases are as before.
     */
    public function aKeyOperationInTheShutdownOfAProcessThatEndedInsideATransaction(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        unset($db);
        \noneDB::clearStaticCache();
        $out = $this->runChild('$db = ' . $this->childDb($config) . ';
            register_shutdown_function(function () {
                echo json_encode(noneDB::registerKey(' . var_export($this->testDbDir, true) . ', ' . var_export(self::SECRET, true) . ', ' . var_export(self::SECRET . '-second', true) . '));
            });
            $db->transaction(["a", "b"], function ($t) {
                $t->insert("a", ["v" => "inside"]);
                $t->delete("b", ["key" => 1]);
                echo "inside;";
                exit(0);
            });');
        $this->assertStringStartsWith('inside;{"success":true', $out);
        foreach (['a' => $a, 'b' => $b] as $name => $records) {
            $area = $this->area($name);
            $this->assertSame([[], null], [$area['flags'], $area['header']], "$name: the key operation settled the transaction: " . $area['record']);
        }
        $db = $this->db($config);
        $this->assertSame(['a' => $a, 'b' => $b], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b')]);
        foreach (['a', 'b'] as $name) {
            $this->assertContains('transaction-rolled-back', array_column($db->getRecoveryLog($name), 'action'), $name);
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
        }
    }

    public static function locksATransactionWaitsForFirst(): array
    {
        return ['the lock of the store' => ['store'], 'the lock of its first database' => ['database']];
    }

    /**
     * @test A script that ends (exit(), a fatal error such as max_execution_time) while transaction() still waits
     * for its first lock has left the transaction too, as one that ends inside the callback has: no database lock
     * was registered yet. What its shutdown still does works on a store this process holds nothing of: here it
     * writes a database the transaction had not named (the log of an application), and that write is answered.
     * @dataProvider locksATransactionWaitsForFirst
     */
    public function aProcessThatEndedWhileItsTransactionWaitedForItsFirstLockHasLeftIt(string $waitsFor): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $a = $this->seed($db, 'a', 3);
        $log = $this->seed($db, 'log', 1);
        unset($db);
        \noneDB::clearStaticCache();
        // Another process holds the lock the transaction needs first: here this one, through a handle of its own
        $held = fopen($waitsFor === 'store' ? $this->testDbDir . 'STORE.LOCK' : $this->dbPath('a', 'lock'), 'r+b');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            $out = $this->runChild('$db = ' . $this->childDb($config + ['lockTimeout' => 30]) . ';
                register_shutdown_function(function () use ($db) {
                    try {
                        echo json_encode($db->insert("log", ["v" => "from the shutdown"]));
                    } catch (\Throwable $e) {
                        echo get_class($e), ": ", $e->getMessage();
                    }
                });
                noneDB\Tests\Support\Testing::set("sleepFn", function () {
                    echo "waiting;";
                    exit(0); // the script ends in the pause between two attempts to take the lock
                });
                $db->transaction(["a"], function ($t) {
                    $t->insert("a", ["v" => "inside"]);
                });
                echo "the transaction ran;";');
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame('waiting;{"n":1,"keys":[1]}', $out);
        $db = $this->db($config);
        $this->assertSame($a, $this->held($db, 'a'), 'the transaction never ran');
        $this->assertSame($log + [1 => ['v' => 'from the shutdown']], $this->held($db, 'log'));
        $this->assertSame([[], null], [$this->area('a')['flags'], $this->area('a')['header']]);
    }

    // ------------------------------------------------------------------ the exception of a transaction that can only be rolled back

    public static function failures(): array
    {
        $cases = [];
        foreach (['a refused write', 'a write the disk refuses'] as $first) {
            foreach (['a refused write', 'a write the disk refuses', 'an exception of its own'] as $then) {
                $cases["$first, then $then"] = [$first, $then];
            }
        }
        return $cases;
    }

    /**
     * @test SPEC §13.6 '"That first exception" is that object': transaction() throws the very exception the first
     * failed write threw, also when the callback caught it and went on to a write that fails in its turn, or threw
     * an exception of its own
     * @dataProvider failures
     */
    public function theFirstFailureOfAWriteIsWhatTheTransactionThrows(string $first, string $then): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $b = $this->seed($db, 'b', 3);
        $dataOfB = $this->dbPath('b', 'data');
        $failures = [];
        $answers = [];
        $attempt = function (\noneDB $t, string $what) use ($dataOfB, &$failures, &$answers): void {
            try {
                if ($what === 'a refused write') {
                    $answers[] = $t->update('a', [['key' => 0], ['inc' => ['v' => 1]]]); // "v" is a string
                    return;
                }
                Testing::set('writeFn', function ($fp, $bytes, $path) use ($dataOfB) {
                    return $path === $dataOfB ? false : fwrite($fp, $bytes); // the disk refuses the data file of b
                });
                try {
                    $answers[] = $t->insert('b', self::rec(8));
                } finally {
                    Testing::set('writeFn', null);
                }
            } catch (\RuntimeException $e) {
                $failures[] = $e;
            }
        };
        $own = new \DomainException('thrown by the callback after it caught the first');
        $thrown = null;
        try {
            $db->transaction(['a', 'b'], function (\noneDB $t) use ($attempt, $first, $then, $own) {
                $t->insert('a', self::rec(7));
                $t->update('b', [['key' => 1], ['set' => ['w' => 1]]]);
                $attempt($t, $first);
                if ($then === 'an exception of its own') {
                    throw $own;
                }
                $attempt($t, $then);
                return 'the callback returned';
            });
        } catch (\RuntimeException | \DomainException $e) {
            $thrown = $e;
        }
        $last = $db->getDurability()['lastOperation']; // before anything else runs in this process
        $this->assertCount($then === 'an exception of its own' ? 1 : 2, $failures, 'every failing write threw; what answered instead: ' . json_encode($answers));
        $this->assertSame($failures[0], $thrown, 'the very exception of the first failed write');
        $this->assertNotSame($failures[0], $failures[1] ?? $own, 'what came after it is another exception');
        $this->assertSame(['transaction', 'rolled_back', $failures[0]->getMessage()], [$last['op'], $last['outcome'], $last['reason']]);
        $this->assertSame(['a' => $a, 'b' => $b], ['a' => $this->held($db, 'a'), 'b' => $this->held($db, 'b')], 'nothing is applied');
        foreach (['a', 'b'] as $name) {
            $this->assertTrue($db->checkIntegrity($name)['ok'], $name);
        }
    }

    /**
     * @test A refused write throws inside a transaction what findOneAndUpdate() throws outside one (API.md "Error
     * codes", 3312): a RuntimeException itself, no class of the engine's own, with the code WRITE_REJECTED and the
     * message "noneDB: " and the text `error` carries outside
     */
    public function aRefusedWriteThrowsTheExceptionOfTheApi(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $this->assertSame(['ok' => true], $db->setRules('a', ['unique' => ['v']]));
        $calls = [
            'update' => function (\noneDB $d) {
                return $d->update('a', [['key' => 0], ['inc' => ['v' => 1]]]); // "v" is a string
            },
            'increment' => function (\noneDB $d) {
                return $d->increment('a', ['key' => 0], 'v');
            },
            'insert' => function (\noneDB $d) {
                return $d->insert('a', self::rec(1)); // "v1" is taken
            },
            'bulkWrite' => function (\noneDB $d) {
                return $d->bulkWrite('a', [['update', ['key' => 0], ['inc' => ['v' => 1]]]]);
            },
            'query.modify' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->modify(['inc' => ['v' => 1]]);
            },
            'query.findOneAndUpdate' => function (\noneDB $d) {
                return $d->query('a')->where(['key' => 0])->findOneAndUpdate(['inc' => ['v' => 1]]);
            },
        ];
        foreach ($calls as $what => $call) {
            try {
                $outside = $call($db);
                $this->assertIsString($outside['error'] ?? null, "$what outside a transaction: " . json_encode($outside));
                $message = 'noneDB: ' . $outside['error'];
            } catch (\RuntimeException $e) {
                $this->assertSame('query.findOneAndUpdate', $what, get_class($e) . ': ' . $e->getMessage());
                $this->assertSame([\RuntimeException::class, \noneDB::WRITE_REJECTED], [get_class($e), $e->getCode()]);
                $this->assertStringStartsWith('noneDB: ', $e->getMessage());
                $message = $e->getMessage();
            }
            $caught = null;
            $answer = null;
            try {
                $db->transaction(['a'], function (\noneDB $t) use ($call, &$caught, &$answer) {
                    try {
                        $answer = $call($t);
                    } catch (\RuntimeException $e) {
                        $caught = $e;
                    }
                });
            } catch (\RuntimeException $e) {
            }
            $this->assertNotNull($caught, "$what inside a transaction answered " . json_encode($answer));
            $this->assertSame([\RuntimeException::class, \noneDB::WRITE_REJECTED, $message], [get_class($caught), $caught->getCode(), $caught->getMessage()], $what);
        }
        $this->assertSame($a, $this->held($db, 'a'));
    }

    /**
     * @test SPEC §13.6 "A refused write is every write that answers `error` outside", also one whose input is wrong:
     * increment() and decrement() with a filter or a field they can't use answer `error` outside; inside a transaction
     * they throw WRITE_REJECTED with that text, and the transaction can only be rolled back
     */
    public function incrementAndDecrementWithParametersTheyCannotUseEndTheTransaction(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $a = $this->seed($db, 'a', 3);
        $calls = [
            'increment, a filter that is no array' => function (\noneDB $d) {
                return $d->increment('a', 'key 0', 'n');
            },
            'decrement, a filter that is no array' => function (\noneDB $d) {
                return $d->decrement('a', 7, 'n');
            },
            'increment, a field that is no name' => function (\noneDB $d) {
                return $d->increment('a', ['key' => 0], ['n']);
            },
            'decrement, a field that is no name' => function (\noneDB $d) {
                return $d->decrement('a', ['key' => 0], 1.5);
            },
        ];
        foreach ($calls as $what => $call) {
            $outside = $call($db);
            $this->assertIsString($outside['error'] ?? null, "$what outside a transaction: " . json_encode($outside));
            $this->assertSame($a, $this->held($db, 'a'), $what);
            $caught = null;
            $answer = null;
            $thrown = null;
            try {
                $db->transaction(['a'], function (\noneDB $t) use ($call, &$caught, &$answer) {
                    $t->insert('a', self::rec(9));
                    try {
                        $answer = $call($t);
                    } catch (\RuntimeException $e) {
                        $caught = $e;
                    }
                    return 'the callback returned';
                });
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($caught, "$what inside a transaction answered " . json_encode($answer) . ' where it has to throw');
            $this->assertSame(\noneDB::WRITE_REJECTED, $caught->getCode(), $what);
            $this->assertStringContainsString($outside['error'], $caught->getMessage(), $what);
            $this->assertSame($caught, $thrown, "$what: the transaction can only be rolled back");
            $this->assertSame($a, $this->held($db, 'a'), "$what: nothing is applied");
        }
    }

    // ------------------------------------------------------------------ what a transaction refuses, whatever it is given

    /** One call of each thing a transaction refuses with LogicException: [method => fn(noneDB, database, backup directory)] */
    private static function refusedCalls(): array
    {
        return [
            'setRules' => function (\noneDB $db, $name) {
                return $db->setRules($name, ['unique' => ['v']]);
            },
            'rebuildIndex' => function (\noneDB $db, $name) {
                return $db->rebuildIndex($name);
            },
            'createFieldIndex' => function (\noneDB $db, $name) {
                return $db->createFieldIndex($name, 'n');
            },
            'dropFieldIndex' => function (\noneDB $db, $name) {
                return $db->dropFieldIndex($name, 'v');
            },
            'rebuildFieldIndex' => function (\noneDB $db, $name) {
                return $db->rebuildFieldIndex($name, 'v');
            },
            'createSpatialIndex' => function (\noneDB $db, $name) {
                return $db->createSpatialIndex($name, 'place');
            },
            'dropSpatialIndex' => function (\noneDB $db, $name) {
                return $db->dropSpatialIndex($name, 'loc');
            },
            'rebuildSpatialIndex' => function (\noneDB $db, $name) {
                return $db->rebuildSpatialIndex($name, 'loc');
            },
            'compact' => function (\noneDB $db, $name) {
                return $db->compact($name);
            },
            'convertToSharded' => function (\noneDB $db, $name) {
                return $db->convertToSharded($name);
            },
            'dropDB' => function (\noneDB $db, $name) {
                return $db->dropDB($name);
            },
            'backup' => function (\noneDB $db, $name, string $backup) {
                return $db->backup($name, $backup . '-new');
            },
            'restore' => function (\noneDB $db, $name, string $backup) {
                return $db->restore($backup, $name);
            },
        ];
    }

    /**
     * @test SPEC §13.1 "LogicException", ARCHITECTURE.md (Core\Transaction): what a transaction refuses is refused at
     * the facade, before its arguments are looked at. Whatever database the call is given (one the transaction named,
     * one it named that does not exist, one it did not name, a name that is none, a database of another store), it
     * throws LogicException itself with the message that names the call, nothing changes anywhere, and the
     * transaction goes on.
     */
    public function whatATransactionRefusesIsRefusedWhateverItIsGiven(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $this->seed($db, 'a', 4);
        $this->seed($db, 'other', 4);
        $this->assertTrue($db->createFieldIndex('a', 'v')['success']);
        $backup = $this->outsideDir('backup');
        $this->outside[] = $backup . '-new';
        $db->backup('other', $backup);
        $nothing = $this->outsideDir('nothing');
        $elsewhere = $this->outsideDir('store');
        mkdir($nothing);
        mkdir($elsewhere);
        $foreign = new \noneDB(['secretKey' => self::SECRET . '-of-another-store', 'dbDir' => $elsewhere . '/', 'autoCreateDB' => true]);
        $statics = [
            'migrateKey' => function (string $dir) {
                return \noneDB::migrateKey($dir, self::SECRET, self::SECRET . '-next');
            },
            'registerKey' => function (string $dir) {
                return \noneDB::registerKey($dir, self::SECRET, self::SECRET . '-second');
            },
            'repairStore' => function (string $dir) {
                return \noneDB::repairStore($dir, [self::SECRET], ['confirmManualRebuild' => true]);
            },
        ];

        $files = function () use ($elsewhere, $nothing, $backup) {
            return [$this->tree(), scandir($elsewhere), scandir($nothing), hash_file('sha256', $backup . '/manifest.json')];
        };
        $before = null;
        $after = null;
        $seen = [];
        $expected = [];
        $value = $db->transaction(['a', 'ghost'], function (\noneDB $t) use ($foreign, $backup, $nothing, $elsewhere, $statics, $files, &$before, &$after, &$seen, &$expected) {
            // (the locks are held: the location of the database that does not exist has its LOCK, §8.3 "Absent")
            $before = $files();
            $try = function (string $method, string $case, callable $call) use (&$seen, &$expected) {
                $expected["$method, $case"] = 'LogicException: noneDB: ' . $method . "() can't be called inside a transaction";
                try {
                    $seen["$method, $case"] = 'answered ' . json_encode($call());
                } catch (\Throwable $e) {
                    $seen["$method, $case"] = get_class($e) . ': ' . $e->getMessage();
                }
            };
            foreach (self::refusedCalls() as $method => $call) {
                foreach ([
                    'a database the transaction named' => [$t, 'a'],
                    'one it named that does not exist' => [$t, 'ghost'],
                    'one it did not name' => [$t, 'other'],
                    'a name that is no database name' => [$t, '../a'],
                    'a database of another store' => [$foreign, 'a'],
                ] as $case => [$instance, $name]) {
                    $try($method, $case, function () use ($call, $instance, $name, $backup) {
                        return $call($instance, $name, $backup);
                    });
                }
            }
            $try('restore', 'a directory that holds no backup', function () use ($t, $nothing) {
                return $t->restore($nothing, 'a');
            });
            foreach ($statics as $method => $call) {
                foreach (['the store of the transaction' => $this->testDbDir, 'a directory that holds no store' => $elsewhere . '/'] as $case => $dir) {
                    $try($method, $case, function () use ($call, $dir) {
                        return $call($dir);
                    });
                }
            }
            $after = $files();
            return 'the transaction goes on';
        });
        $this->assertSame($expected, $seen);
        $this->assertCount(13 * 5 + 1 + 3 * 2, $seen);
        $this->assertSame('the transaction goes on', $value);
        $this->assertSame($before, $after, 'no byte of any file changed, and nothing was made');
        $this->assertSame($before, $files(), 'and the transaction, which wrote nothing, left the files as they were');
        $this->assertFileDoesNotExist($backup . '-new');
        $this->assertSame(['a', 'other'], $db->getDBs(false));
    }

    /**
     * @test The cost review finding 5b named: a journaled write notes each shard it appends to with that shard's
     * deleted counter, found at the shard's own position of the list the engine wrote (STORAGE_FORMAT.md §5: shard N
     * is entry N), never by searching the list: a write to every shard of a database costs no search per shard
     */
    public function aJournaledWriteToEveryShardSearchesNoShardList(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 2]);
        $this->seed($db, 'a', 12); // shards 0 … 5
        $before = Testing::get('indexStats')['shardListScans'];
        $answer = $db->bulkWrite('a', [['update', [], ['set' => ['touched' => true]]]]);
        $this->assertSame(['results' => [['n' => 12]]], $answer);
        $this->assertSame(0, Testing::get('indexStats')['shardListScans'] - $before, 'six shards, no search of the list');
        $this->assertSame(12, $db->count('a', ['touched' => true]));
    }
    /**
     * The counter of deleted records a shard's line keeps is that very shard's (§4.2.1: `f` … deleted), also when the
     * list of shards.json does not hold shard N at position N: the next session undoes a killed transaction by its
     * lines and leaves every counter as it was (docs/STORAGE_FORMAT.md §7.4).
     * @test
     */
    public function theDeletedCounterOfAShardIsItsOwnWhereverTheListHoldsIt(): void
    {
        $db = $this->db(['shardingEnabled' => true, 'shardSize' => 2]);
        $this->seed($db, 'a', 6); // shards 0, 1, 2
        $this->assertSame(2, $db->delete('a', ['key' => [3, 4]])['n']); // shards 1 and 2: one deleted each
        $path = $this->dbPath('a', 'shards');
        $meta = json_decode((string)file_get_contents($path), true);
        $this->assertSame([0, 1, 2], array_column($meta['shards'], 'id'));
        $meta['shards'] = array_reverse($meta['shards']); // shard 2 at position 0, shard 0 at position 2
        file_put_contents($path, $this->sealRecord($meta) . "\n");
        \noneDB::clearStaticCache();
        unset($db);
        $model = ['deletedCount' => 2, 'deleted' => [2 => 1, 1 => 1, 0 => 0]];
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('needs POSIX signals');
        }
        // Killed inside: the next session undoes it by the lines (§7.4), the counters as each shard's line says
        // (started without a shell: a shell would report the kill of its child)
        $config = ['shardingEnabled' => true, 'shardSize' => 2];
        $script = $this->childScript('$db = ' . $this->childDb($config) . ';
            $db->transaction(["a"], function ($t) {
                echo json_encode($t->delete("a", ["key" => [1, 2, 5]])["n"]); // shard 0 at position 2, 1 at its own, 2 at 0
                posix_kill(getmypid(), SIGKILL);
            });');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->assertSame('3', $out);
        $this->assertContains('m', $this->lockState('a')['flags'], 'the database is pending');
        $db = $this->db($config);
        foreach ([1, 2, 5] as $key) {
            $this->assertSame(self::rec($key) + ['key' => $key], $db->find('a', ['key' => $key])[0] ?? null);
        }
        $meta = json_decode((string)file_get_contents($path), true);
        $this->assertSame($model['deletedCount'], $meta['deletedCount']);
        $this->assertSame($model['deleted'], array_column($meta['shards'], 'deleted', 'id'));
    }
}
