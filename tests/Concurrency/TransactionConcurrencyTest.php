<?php

namespace noneDB\Tests\Concurrency;

use noneDB\Tests\RegressionTestCase;

/**
 * Transactions of several processes at once (v4.1 SPEC §13.1 "Locks", §13.3; plan §8.5), in real processes: transfers
 * between databases whose workers are killed at random, readers that must see the sum constant at every moment,
 * declarations in opposite orders, a lock that can't be had in time, key maintenance beside a running transaction.
 *
 * Written from the documents before the engine had transaction(). The expected values are the test's own: the sum
 * that was paid in, and the ledger replayed over the first balances.
 */
class TransactionConcurrencyTest extends RegressionTestCase
{
    private const ACCOUNTS = 8;
    private const BALANCE = 1000;

    /** @var resource[] processes still to be ended */
    private $running = [];
    /** @var string[] */
    private $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('needs proc_open');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->running as $proc) {
            if (is_resource($proc)) {
                @proc_terminate($proc, 9);
                @proc_close($proc);
            }
        }
        $this->running = [];
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->files = [];
        parent::tearDown();
    }

    public static function layouts(): array
    {
        return ['single' => [['shardingEnabled' => false]], 'sharded' => [['shardingEnabled' => true, 'shardSize' => 4]]];
    }

    private function scratch(string $what): string
    {
        return $this->files[] = sys_get_temp_dir() . "/nonedb_txn_conc_{$what}_" . bin2hex(random_bytes(6));
    }

    /** Start a process whose output goes to files: [process, stdout file, stderr file] */
    private function start(string $script, array $args): array
    {
        $out = $this->scratch('out');
        $err = $this->scratch('err');
        $proc = proc_open(array_merge([PHP_BINARY, $script], array_map('strval', $args)), [1 => ['file', $out, 'a'], 2 => ['file', $err, 'a']], $pipes);
        $this->assertIsResource($proc);
        $this->running[] = $proc;
        return [$proc, $out, $err];
    }

    /** Wait for a process to end by itself (it is killed, and the test fails, when it doesn't) */
    private function finish($proc, float $seconds = 60.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (proc_get_status($proc)['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                proc_close($proc);
                $this->fail('a process did not end within ' . $seconds . ' s');
            }
            usleep(10000);
        }
        proc_close($proc);
    }

    /**
     * A process that runs a transaction over $names and stays in its callback (after $inside ran there) until it is
     * killed or $seconds are over: returned once it is inside
     */
    private function holder(array $config, array $names, float $seconds, string $inside = ''): array
    {
        $ready = $this->scratch('ready');
        $script = $this->childScript('$db = ' . $this->childDb($config + ['lockTimeout' => 30]) . ';
            $db->transaction(' . var_export($names, true) . ', function ($t) {
                ' . $inside . '
                file_put_contents(' . var_export($ready, true) . ', "1");
                usleep(' . (int)($seconds * 1000000) . ');
            });
            echo "released\n";');
        [$proc, $out, $err] = $this->start($script, []);
        $deadline = microtime(true) + 20;
        while (!is_file($ready)) {
            if (microtime(true) > $deadline || !proc_get_status($proc)['running']) {
                $this->fail('the process that was to hold ' . implode(', ', $names) . ' never got inside its transaction: ' . trim((string)@file_get_contents($err) . (string)@file_get_contents($out)));
            }
            usleep(5000);
        }
        return [$proc, $out, $err];
    }

    /** [key => balance] of an account database */
    private function balances(\noneDB $db, string $name): array
    {
        $balances = [];
        foreach ($db->find($name, 0) as $account) {
            $balances[$account['key']] = $account['balance'];
        }
        ksort($balances);
        return $balances;
    }

    // ------------------------------------------------------------------ the bank

    /**
     * @test Plan §8.5: transfers between two account databases, written to a ledger in a third, by workers that are
     * killed at random. Every reader, by a join and by a read-only transaction, sees the same sum at every moment.
     * At the end the balances are the first balances plus the ledger's transfers, every transfer a worker saw
     * committed is in the ledger, and none is there twice.
     * (A process of its own: the ledger it reads at the end is not the runner's memory.)
     * @dataProvider layouts
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function transfersUnderRandomKillsKeepTheSum(array $config): void
    {
        $db = $this->db($config);
        $accounts = [];
        for ($i = 0; $i < self::ACCOUNTS; $i++) {
            $accounts[] = ['balance' => self::BALANCE, 'partner' => $i];
        }
        $this->assertSame(self::ACCOUNTS, $db->insert('bankA', $accounts)['n']);
        $this->assertSame(self::ACCOUNTS, $db->insert('bankB', $accounts)['n']);
        $db->createDB('ledger');
        $total = 2 * self::ACCOUNTS * self::BALANCE;
        unset($db);
        \noneDB::clearStaticCache();

        $stop = $this->scratch('stop');
        $child = $this->childDb($config + ['lockTimeout' => 60]);
        $worker = $this->childScript('$db = ' . $child . ';
            [$self, $worker, $stop, $confirmed] = $argv;
            mt_srand((int)$worker * 7919 + 13);
            for ($seq = 0; !is_file($stop) && $seq < 1000000; $seq++) {
                $id = "$worker-$seq";
                $fromDb = mt_rand(0, 1) ? "bankA" : "bankB";
                $toDb = mt_rand(0, 1) ? "bankA" : "bankB";
                $from = mt_rand(0, ' . (self::ACCOUNTS - 1) . ');
                $to = mt_rand(0, ' . (self::ACCOUNTS - 1) . ');
                $amount = mt_rand(1, 400);
                if ($fromDb === $toDb && $from === $to) {
                    continue;
                }
                try {
                    $db->transaction(["ledger", "bankB", "bankA"], function ($t) use ($id, $fromDb, $from, $toDb, $to, $amount) {
                        $t->increment($fromDb, ["key" => $from], "balance", -$amount);
                        if ($t->find($fromDb, ["key" => $from])[0]["balance"] < 0) {
                            throw new DomainException("not enough"); // taken back: it has seen its own write
                        }
                        $t->increment($toDb, ["key" => $to], "balance", $amount);
                        $t->insert("ledger", ["id" => $id, "fromDb" => $fromDb, "from" => $from, "toDb" => $toDb, "to" => $to, "amount" => $amount]);
                    });
                    file_put_contents($confirmed, $id . "\n", FILE_APPEND | LOCK_EX); // the worker saw it committed
                } catch (DomainException $e) {
                    echo "refused\n";
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== noneDB::LOCK_FAILED) {
                        echo "ERROR ", get_class($e), " ", $e->getCode(), ": ", $e->getMessage(), "\n";
                        exit(1);
                    }
                }
            }
            echo "done\n";');
        $reader = $this->childScript('$db = ' . $child . ';
            [$self, $stop, $total] = $argv;
            $seen = 0;
            for ($i = 0; !is_file($stop); $i++) {
                try {
                    if ($i % 2 === 0) {
                        $how = "a read-only transaction";
                        $sum = $db->transaction(["bankA", "bankB"], function ($t) {
                            return $t->sum("bankA", "balance") + $t->sum("bankB", "balance");
                        });
                    } else {
                        $how = "a join";
                        $sum = 0;
                        $rows = $db->query("bankA")->join("bankB", "partner", "key")->get();
                        foreach ($rows as $row) {
                            $sum += $row["balance"] + $row["bankB"]["balance"];
                        }
                        if (count($rows) !== ' . self::ACCOUNTS . ') {
                            echo "ROWS ", count($rows), "\n";
                            exit(1);
                        }
                    }
                } catch (RuntimeException $e) {
                    if ($e->getCode() === noneDB::LOCK_FAILED) {
                        continue;
                    }
                    echo "ERROR ", get_class($e), " ", $e->getCode(), ": ", $e->getMessage(), "\n";
                    exit(1);
                }
                if ($sum !== (int)$total) {
                    echo "SUM $sum by $how at read $i\n";
                    exit(1);
                }
                $seen++;
            }
            echo "ok $seen\n";');

        $confirmed = $this->scratch('confirmed');
        $outputs = [];
        $workers = [];
        $next = 1;
        $startWorker = function () use (&$workers, &$next, &$outputs, $worker, $stop, $confirmed) {
            [$proc, $out, $err] = $this->start($worker, [$next, $stop, $confirmed . '.' . $next]);
            $this->files[] = $confirmed . '.' . $next;
            $workers[$next] = $proc;
            $outputs["worker $next"] = [$out, $err];
            $next++;
        };
        for ($i = 0; $i < 4; $i++) {
            $startWorker();
        }
        $readers = [];
        for ($i = 0; $i < 2; $i++) {
            [$proc, $out, $err] = $this->start($reader, [$stop, $total]);
            $readers[] = [$proc, $out];
            $outputs["reader $i"] = [$out, $err];
        }

        // Kill a worker at a random moment, another one takes its place: forty times at least, and until the
        // workers have seen forty transfers committed (a slow machine, or a run with the cache check, takes longer)
        $committed = function () use ($confirmed): int {
            $lines = 0;
            foreach (glob($confirmed . '.*') ?: [] as $file) {
                $lines += substr_count((string)file_get_contents($file), "\n");
            }
            return $lines;
        };
        mt_srand(4104);
        $killed = [];
        $deadline = microtime(true) + 120;
        for ($round = 0; ($round < 40 || $committed() < 40) && microtime(true) < $deadline; $round++) {
            usleep(mt_rand(40000, 110000));
            foreach ($workers as $id => $proc) {
                if (!proc_get_status($proc)['running']) {
                    // a worker runs until it is killed or told to stop: this one gave up
                    [$out, $err] = $outputs["worker $id"];
                    $this->fail("worker $id ended by itself: " . trim((string)file_get_contents($out) . (string)file_get_contents($err)));
                }
            }
            $id = array_keys($workers)[mt_rand(0, count($workers) - 1)];
            if (proc_get_status($workers[$id])['running']) {
                proc_terminate($workers[$id], 9);
                $killed[] = $id;
            }
            proc_close($workers[$id]);
            unset($workers[$id]);
            $startWorker();
        }
        file_put_contents($stop, '1');
        foreach ($workers as $proc) {
            $this->finish($proc);
        }
        foreach ($readers as [$proc]) {
            $this->finish($proc);
        }
        $this->running = [];

        foreach ($outputs as $who => [$out, $err]) {
            $said = (string)file_get_contents($out) . (string)file_get_contents($err);
            $this->assertStringNotContainsString('ERROR', $said, $who);
            $this->assertStringNotContainsString('SUM', $said, "$who saw another sum than what was paid in");
            $this->assertStringNotContainsString('ROWS', $said, $who);
            $this->assertStringNotContainsString('Fatal', $said, $who);
        }
        foreach ($readers as $i => [$proc, $out]) {
            $this->assertMatchesRegularExpression('/^ok [1-9][0-9]*$/m', (string)file_get_contents($out), "reader $i read the sum at least once");
        }
        $this->assertGreaterThanOrEqual(30, count($killed), 'workers were killed while they ran');

        // What is there now, as a process that holds nothing reads it
        $db = $this->db($config);
        $final = ['bankA' => $this->balances($db, 'bankA'), 'bankB' => $this->balances($db, 'bankB')];
        $this->assertSame($total, array_sum($final['bankA']) + array_sum($final['bankB']), 'no money made or lost');
        $ledger = $db->find('ledger', 0);
        $ids = array_column($ledger, 'id');
        $this->assertGreaterThanOrEqual(40, count($ids), 'transfers happened');
        $this->assertSame(count($ids), count(array_unique($ids)), 'no transfer is in the ledger twice');
        $replayed = ['bankA' => array_fill(0, self::ACCOUNTS, self::BALANCE), 'bankB' => array_fill(0, self::ACCOUNTS, self::BALANCE)];
        foreach ($ledger as $line) {
            $replayed[$line['fromDb']][$line['from']] -= $line['amount'];
            $replayed[$line['toDb']][$line['to']] += $line['amount'];
        }
        $this->assertSame($replayed, $final, 'the balances are the first balances plus the transfers of the ledger');
        $this->assertGreaterThanOrEqual(0, min(array_merge($final['bankA'], $final['bankB'])), 'no transfer that had to be taken back stayed');
        $sawCommitted = [];
        foreach (glob($confirmed . '.*') ?: [] as $file) {
            $sawCommitted = array_merge($sawCommitted, array_filter(explode("\n", (string)file_get_contents($file)), 'strlen'));
        }
        $this->assertNotSame([], $sawCommitted);
        $this->assertSame([], array_values(array_diff($sawCommitted, $ids)), 'every transfer a worker saw committed is in the ledger');
        foreach (['bankA', 'bankB', 'ledger'] as $name) {
            $report = $db->checkIntegrity($name);
            $this->assertTrue($report['ok'], $name . ': ' . json_encode(array_diff_key($report, ['recoveryLog' => 1])));
        }
    }

    /**
     * @test SPEC §13.2: a bulkWrite() is applied as a whole or not at all, also when its process is killed at any
     * moment: of every batch (its inserts and the counter it raises) all is there or nothing, and every batch a
     * worker saw applied is there
     * (A process of its own: the records it reads at the end are not the runner's memory.)
     * @dataProvider layouts
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function aBulkWriteOfAKilledProcessIsAllThereOrNotAtAll(array $config): void
    {
        $size = 150;
        $config = ['shardSize' => 64] + $config; // a batch goes over several shards
        $db = $this->db($config);
        $this->assertSame([0], $db->insert('bulk', ['batches' => 0, 'records' => 0])['keys']);
        unset($db);
        \noneDB::clearStaticCache();

        $stop = $this->scratch('stop');
        $confirmed = $this->scratch('confirmed');
        $worker = $this->childScript('$db = ' . $this->childDb($config + ['lockTimeout' => 60]) . ';
            [$self, $worker, $stop, $confirmed] = $argv;
            for ($b = 0; !is_file($stop) && $b < 1000000; $b++) {
                $batch = "$worker-$b";
                $ops = [];
                for ($i = 0; $i < ' . $size . '; $i++) {
                    $ops[] = ["insert", ["batch" => $batch, "i" => $i, "pad" => str_repeat("x", 48)]];
                    if ($i === ' . intdiv($size, 2) . ') {
                        $ops[] = ["update", ["key" => 0], ["inc" => ["batches" => 1, "records" => ' . $size . ']]];
                    }
                }
                $result = $db->bulkWrite("bulk", $ops);
                if (isset($result["error"]) || count($result["results"]) !== ' . ($size + 1) . ') {
                    echo "ERROR ", json_encode($result), "\n";
                    exit(1);
                }
                file_put_contents($confirmed, $batch . "\n", FILE_APPEND | LOCK_EX); // the worker saw it applied
            }
            echo "done\n";');
        $outputs = [];
        $workers = [];
        $next = 1;
        $startWorker = function () use (&$workers, &$next, &$outputs, $worker, $stop, $confirmed) {
            [$proc, $out, $err] = $this->start($worker, [$next, $stop, $confirmed . '.' . $next]);
            $this->files[] = $confirmed . '.' . $next;
            $workers[$next] = $proc;
            $outputs["worker $next"] = [$out, $err];
            $next++;
        };
        for ($i = 0; $i < 3; $i++) {
            $startWorker();
        }
        $applied = function () use ($confirmed): int {
            $lines = 0;
            foreach (glob($confirmed . '.*') ?: [] as $file) {
                $lines += substr_count((string)file_get_contents($file), "\n");
            }
            return $lines;
        };
        mt_srand(4105);
        $killed = 0;
        $deadline = microtime(true) + 120;
        for ($round = 0; ($round < 40 || $applied() < 20) && microtime(true) < $deadline; $round++) {
            usleep(mt_rand(40000, 110000));
            foreach ($workers as $id => $proc) {
                if (!proc_get_status($proc)['running']) {
                    [$out, $err] = $outputs["worker $id"];
                    $this->fail("worker $id ended by itself: " . trim((string)file_get_contents($out) . (string)file_get_contents($err)));
                }
            }
            $id = array_keys($workers)[mt_rand(0, count($workers) - 1)];
            proc_terminate($workers[$id], 9);
            proc_close($workers[$id]);
            unset($workers[$id]);
            $killed++;
            $startWorker();
        }
        file_put_contents($stop, '1');
        foreach ($workers as $proc) {
            $this->finish($proc);
        }
        $this->running = [];
        foreach ($outputs as $who => [$out, $err]) {
            $said = (string)file_get_contents($out) . (string)file_get_contents($err);
            $this->assertStringNotContainsString('ERROR', $said, $who);
            $this->assertStringNotContainsString('Fatal', $said, $who);
        }
        $this->assertGreaterThanOrEqual(40, $killed);

        // (read a thousand records at a time: how many batches were applied in the time of the kills depends on
        // the machine, and all their records at once are more than a process of PHP's default memory_limit holds.
        // checkIntegrity() of one segment holds about 250 bytes per record, as 4.0.0 does: a fast machine writes
        // 300 000 records to the single file in that time, and their check alone takes 70 MB)
        ini_set('memory_limit', '512M');
        $db = $this->db($config);
        $counter = null;
        $batches = [];
        foreach ($db->query('bulk')->cursor(1000) as $record) {
            if ($record['key'] === 0) {
                $counter = $record;
            } else {
                $batches[$record['batch']][] = $record['i'];
            }
        }
        $this->assertNotNull($counter);
        $this->assertGreaterThanOrEqual(20, count($batches), 'batches were applied');
        $partial = [];
        foreach ($batches as $batch => $entries) {
            sort($entries);
            if ($entries !== range(0, $size - 1)) {
                $partial[$batch] = count($entries);
            }
        }
        $this->assertSame([], $partial, 'batches of which only a part is there (batch => records of ' . $size . ')');
        $this->assertSame([count($batches), $size * count($batches)], [$counter['batches'], $counter['records']], 'the counter is raised by a batch whose records are there, and by no other');
        $sawApplied = [];
        foreach (glob($confirmed . '.*') ?: [] as $file) {
            $sawApplied = array_merge($sawApplied, array_filter(explode("\n", (string)file_get_contents($file)), 'strlen'));
        }
        $this->assertSame([], array_values(array_diff($sawApplied, array_keys($batches))), 'every batch a worker saw applied is there');
        $report = $db->checkIntegrity('bulk');
        $this->assertTrue($report['ok'], json_encode(array_diff_key($report, ['recoveryLog' => 1])));
    }

    // ------------------------------------------------------------------ locks

    /**
     * @test SPEC §13.1 "Locks": the order of declaration means nothing: processes that name the same databases in
     * opposite orders never wait for each other for ever, and no increment is lost
     */
    public function oppositeDeclarationsNeverBlockEachOther(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        foreach (['x', 'y', 'z'] as $name) {
            $db->insert($name, ['n' => 0]);
        }
        unset($db);
        \noneDB::clearStaticCache();
        $outputs = $this->runParallel('$db = ' . $this->childDb($config + ['lockTimeout' => 60]) . ';
            $orders = [["x", "y", "z"], ["z", "y", "x"], ["y", "z", "x"], ["y", "x", "z"]];
            for ($i = 0; $i < 60; $i++) {
                $db->transaction($orders[((int)$argv[1] + $i) % 4], function ($t) {
                    $t->increment("x", ["key" => 0], "n");
                    $t->increment("y", ["key" => 0], "n");
                    $t->increment("z", ["key" => 0], "n");
                });
            }
            echo "ok";', 4);
        $this->assertSame([1 => 'ok', 2 => 'ok', 3 => 'ok', 4 => 'ok'], $outputs);
        $db = $this->db($config);
        $this->assertSame([240, 240, 240], [$db->find('x', 0)[0]['n'], $db->find('y', 0)[0]['n'], $db->find('z', 0)[0]['n']]);
    }

    /**
     * @test SPEC §13.1 "Locks": one lockTimeout for all the locks together; when one can't be had the call throws
     * LOCK_FAILED, nothing was written, and every lock it had taken is free again
     */
    public function aLockThatCannotBeHadInTimeFailsTheWholeTransaction(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config + ['lockTimeout' => 2.5]);
        $names = ['p', 'q'];
        foreach ($names as $name) {
            $db->insert($name, ['n' => 0]);
        }
        // The locks are taken in the order of the lock files' paths
        usort($names, function ($x, $y) {
            return strcmp($this->dbPath($x, 'lock'), $this->dbPath($y, 'lock'));
        });
        [$first, $second] = $names;
        $last = $db->getDurability()['lastOperation'];

        // The second one is held for a long time, the first one for two seconds from now
        [$long] = $this->holder($config, [$second], 60.0);
        [$brief] = $this->holder($config, [$first], 2.0);
        $ran = false;
        $started = microtime(true);
        try {
            $db->transaction(['p', 'q'], function (\noneDB $t) use (&$ran) {
                $ran = true;
                $t->insert('p', ['n' => 1]);
            });
            $this->fail('the transaction ran although ' . $second . ' was held');
        } catch (\RuntimeException $e) {
            $elapsed = microtime(true) - $started;
            $this->assertSame(\noneDB::LOCK_FAILED, $e->getCode(), get_class($e) . ': ' . $e->getMessage());
        }
        $this->assertFalse($ran, 'the callback never ran');
        $this->assertGreaterThanOrEqual(2.4, $elapsed, 'it waited as long as lockTimeout says');
        $this->assertLessThan(3.6, $elapsed, 'one lockTimeout for both locks together: not one for each (which would be more than four seconds here)');
        $this->assertSame($last, $db->getDurability()['lastOperation'], 'nothing was written: no operation');

        // The lock it had taken (the first, once its holder was done) is free: another process writes there at once,
        // while this process lives on and the second database is still held
        $this->finish($brief, 20.0);
        $this->assertSame('{"n":1,"keys":[1]}', $this->runChild('$db = ' . $this->childDb($config + ['lockTimeout' => 1.5]) . '; echo json_encode($db->insert(' . var_export($first, true) . ', ["n" => 5]));'));
        proc_terminate($long, 9);
        proc_close($long);
        $this->running = [];

        \noneDB::clearStaticCache();
        $db = $this->db($config);
        $this->assertSame([['n' => 0], ['n' => 5]], $this->plain($db->find($first, 0)));
        $this->assertSame([['n' => 0]], $this->plain($db->find($second, 0)));
        // ... and the same transaction runs now
        $this->assertSame('ran', $db->transaction(['p', 'q'], function () {
            return 'ran';
        }));
    }

    /**
     * @test Plan §8.5, §5.5: key maintenance beside a running transaction finds the store in use: MAINTENANCE_BUSY,
     * nothing written; the transaction commits as if nothing had been asked
     */
    public function keyMaintenanceBesideARunningTransactionIsBusy(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $db->insert('x', ['n' => 0]);
        $db->insert('y', ['n' => 0]);
        unset($db);
        \noneDB::clearStaticCache();

        [$holder, $out] = $this->holder($config, ['x', 'y'], 3.0, '$t->increment("x", ["key" => 0], "n"); $t->insert("y", ["n" => 1]);');
        $tree = function (): array {
            clearstatcache();
            $files = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                // Windows: a lock keeps every other handle from reading the file, and the transaction holds these
                if ($file->isFile() && (PHP_OS_FAMILY !== 'Windows' || !in_array($file->getFilename(), ['LOCK', 'STORE.LOCK'], true))) {
                    $files[str_replace('\\', '/', substr($file->getPathname(), strlen($this->testDbDir)))] = hash_file('sha256', $file->getPathname());
                }
            }
            ksort($files);
            return $files;
        };
        $before = $tree();
        foreach ([
            'migrateKey' => function () {
                return \noneDB::migrateKey($this->testDbDir, self::SECRET, self::SECRET . '-rotated');
            },
            'registerKey' => function () {
                return \noneDB::registerKey($this->testDbDir, self::SECRET, self::SECRET . '-second');
            },
        ] as $what => $call) {
            $result = $call();
            $this->assertFalse($result['success'], $what);
            $this->assertSame(\noneDB::MAINTENANCE_BUSY, $result['code'], "$what: " . (string)($result['error'] ?? ''));
        }
        $this->assertTrue(proc_get_status($holder)['running'], 'the transaction was still running when the key operations were asked');
        $this->assertSame($before, $tree(), 'nothing was written');

        $this->finish($holder, 30.0);
        $this->running = [];
        $this->assertSame("released\n", (string)file_get_contents($out));
        $db = $this->db($config);
        $this->assertSame([['n' => 1]], $this->plain($db->find('x', 0)), 'the transaction committed');
        $this->assertSame([['n' => 0], ['n' => 1]], $this->plain($db->find('y', 0)));
        $this->assertTrue($db->checkIntegrity('x')['ok']);
        $this->assertTrue($db->checkIntegrity('y')['ok']);
    }

    /**
     * @test STORAGE_FORMAT.md §7.4, §9.2: key maintenance settles the transactions of the databases "that no process
     * holds", and takes its targets without waiting. Beside a bulkWrite() that is running (its database is held, its
     * journal is open) a rotation is busy at once: it does not wait for the write, and so it does not go on, and
     * succeed, when the write is over. The write commits as if nothing had been asked.
     */
    public function aKeyRotationDoesNotWaitForADatabaseThatIsBeingWritten(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $db->insert('x', ['n' => 0]);
        unset($db);
        \noneDB::clearStaticCache();

        // A bulkWrite() that stays right before its commit write for two seconds: "m", an open header, the lock held
        $ready = $this->scratch('ready');
        $script = $this->childScript('
            noneDB\Tests\Support\Testing::setFaultHook(function ($point) {
                if ($point === "txn:commit") {
                    file_put_contents(' . var_export($ready, true) . ', "1");
                    usleep(2000000);
                }
            });
            $db = ' . $this->childDb($config) . ';
            echo json_encode($db->bulkWrite("x", [["insert", ["n" => 1]], ["update", ["key" => 0], ["set" => ["n" => 5]]]])), "\n";');
        [$writer, $out, $err] = $this->start($script, []);
        $deadline = microtime(true) + 20;
        while (!is_file($ready)) {
            if (microtime(true) > $deadline || !proc_get_status($writer)['running']) {
                $this->fail('the bulkWrite() never came to its commit: ' . trim((string)@file_get_contents($err) . (string)@file_get_contents($out)));
            }
            usleep(5000);
        }

        $result = \noneDB::migrateKey($this->testDbDir, self::SECRET, self::SECRET . '-rotated');
        $running = proc_get_status($writer)['running'];
        $this->assertSame([false, \noneDB::MAINTENANCE_BUSY], [$result['success'], $result['code'] ?? null], json_encode($result));
        $this->assertTrue($running, 'the write was still running when the rotation had its answer');

        $this->finish($writer, 30.0);
        $this->running = [];
        $this->assertSame('{"results":[{"n":1,"keys":[1]},{"n":1}]}' . "\n", (string)file_get_contents($out), (string)@file_get_contents($err));
        $db = $this->db($config);
        $this->assertSame([['n' => 5], ['n' => 1]], $this->plain($db->find('x', 0)), 'the write committed, under the key it was made with');
        $this->assertTrue($db->checkIntegrity('x')['ok']);
        // ... and the same rotation runs now
        unset($db);
        \noneDB::clearStaticCache();
        $this->assertTrue(\noneDB::migrateKey($this->testDbDir, self::SECRET, self::SECRET . '-rotated')['success']);
    }
}
