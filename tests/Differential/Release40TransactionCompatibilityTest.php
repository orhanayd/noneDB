<?php

namespace noneDB\Tests\Differential;

/**
 * Transactions and the released 4.0.0 on one store (docs/OPERATIONS.md §9 "noneDB 4.0.0 on the same store",
 * docs/STORAGE_FORMAT.md §4.2.1): 4.0.0 knows nothing of the journal after byte 128 of LOCK. What keeps it out of a
 * database a killed transaction left is the flag "m" of the state record; a finished transaction leaves it nothing
 * to trip over; its key rotation is the one operation that harms (the transaction is abandoned, and reported).
 *
 * Both engines run in processes of their own (Release40TestCase). A process that is to die inside a transaction
 * prints its line from inside the callback and waits there: the test kills it, no fault point of the engine is
 * used. Expected values come from the model of the test. Written from the documents before the engine had
 * transaction(); what 4.0.0 itself does with a state record that has "m" was looked at with the released file.
 */
class Release40TransactionCompatibilityTest extends Release40TestCase
{
    private const NEW_KEY = 'a_rotated_secret_key_for_unit_tests';

    /** @var resource[] processes still to be ended */
    private $running = [];
    /** @var string[] directories made outside the store */
    private $outside = [];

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
        foreach ($this->outside as $dir) {
            $this->removeDirectoryTree($dir);
        }
        $this->outside = [];
        $this->model = [];
        $this->next = [];
        parent::tearDown();
    }

    /**
     * What a process can do besides the operations every process knows:
     * - ['transaction', names, [[database, insert|update|delete operation], ...], end]: a transaction of this engine;
     *   end "commit", "throw" (the callback throws at its end), "hold" (it prints its line inside the callback and
     *   waits to be killed), or "wait" with a file as the next member (it prints, waits for the file, then commits)
     * - ['bulk', [operations]]: the operations as one bulkWrite()
     * - ['report'], ['metrics'], ['explain'], ['logged', action]: what this engine reports
     * - ['find'], ['count'], ['backup', dir], ['checkIntegrity'], ['dropDB']: calls of both engines
     * - ['migrateKey', dir, old, new], ['registerKey', dir, registered, new]: key maintenance of both engines
     */
    protected static function moreOperations(): string
    {
        return <<<'PHP'
function ($db, $name, $op) {
    $write = function ($t, $to, $w) {
        if ($w[0] === 'insert') {
            return $t->insert($to, $w[1]);
        }
        return $w[0] === 'update' ? $t->update($to, [$w[1], ['set' => $w[2]]]) : $t->delete($to, $w[1]);
    };
    $maintained = function (array $r) {
        return ['n' => ['success' => $r['success'], 'code' => $r['code'] ?? null]];
    };
    switch ($op[0]) {
        case 'transaction':
            try {
                $db->transaction($op[1], function ($t) use ($op, $name, $write) {
                    foreach ($op[2] as [$to, $w]) {
                        $r = $write($t, $to, $w);
                        if (isset($r['error'])) {
                            throw new LogicException('a write of the scenario was refused: ' . $r['error']);
                        }
                    }
                    if ($op[3] === 'throw') {
                        throw new DomainException('back');
                    }
                    if ($op[3] === 'hold' || $op[3] === 'wait') {
                        echo json_encode(['version' => noneDB::VERSION, 'n' => [$name => ['inside']], 'views' => []]), "\n";
                        fflush(STDOUT);
                        $until = microtime(true) + 300; // "hold": the test kills this process inside its transaction
                        while (microtime(true) < $until && ($op[3] === 'hold' || !is_file($op[4]))) {
                            usleep(10000);
                        }
                    }
                });
                return ['n' => 'committed'];
            } catch (DomainException $e) {
                return ['n' => 'rolled back'];
            }
        case 'bulk':
            $entries = [];
            foreach ($op[1] as $w) {
                $entries[] = $w[0] === 'update' ? ['update', $w[1], ['set' => $w[2]]] : [$w[0], $w[1]];
            }
            $r = $db->bulkWrite($name, $entries);
            return isset($r['error']) ? ['error' => $r['error']] : ['n' => count($r['results'])];
        case 'report':
            $r = $db->checkIntegrity($name);
            return ['n' => ['ok' => $r['ok'], 'pendingRecovery' => $r['pendingRecovery'], 'transaction' => $r['transaction']['state'] ?? null,
                'member' => array_key_exists('transaction', $r)]];
        case 'metrics':
            return ['n' => $db->getMetrics($name)['database']['state']['recoveryPending']];
        case 'explain':
            return ['n' => is_array($db->query($name)->where(['v' => 'v1'])->explain())];
        case 'logged':
            return ['n' => in_array($op[1], array_column($db->getRecoveryLog($name, 200), 'action'), true)];
        case 'find':
            return ['n' => count($db->find($name, 0))];
        case 'count':
            return ['n' => $db->count($name)];
        case 'backup':
            return ['n' => $db->backup($name, $op[1])['success']];
        case 'checkIntegrity':
            return ['n' => $db->checkIntegrity($name)['ok']];
        case 'dropDB':
            return ['n' => $db->dropDB($name)];
        case 'migrateKey':
            return $maintained(noneDB::migrateKey($op[1], $op[2], $op[3]));
        case 'registerKey':
            return $maintained(noneDB::registerKey($op[1], $op[2], $op[3]));
    }
    throw new LogicException('no operation ' . $op[0]);
}
PHP;
    }

    /** What the operations of this class do to the model: their answers */
    protected function applyOther(string $name, array $op)
    {
        if ($op[0] === 'transaction') {
            if ($op[3] !== 'commit') {
                return 'rolled back';
            }
            foreach ($op[2] as [$to, $write]) {
                $this->apply($to, [$write]);
            }
            return 'committed';
        }
        if ($op[0] === 'bulk') {
            $this->apply($name, $op[1]);
            return count($op[1]);
        }
        return true;
    }

    protected function probes(string $name): array
    {
        return ['by' => [['v', 'v1'], ['v', 'v5'], ['v', 'new'], ['v', 'nobody']], 'box' => [], 'near' => []];
    }

    // ------------------------------------------------------------------ helpers

    private static function records(int $count, string $tag = 'v'): array
    {
        $records = [];
        for ($i = 0; $i < $count; $i++) {
            $records[] = ['v' => "$tag$i", 'n' => $i];
        }
        return $records;
    }

    /** [database => [config, sharded]]: "one" and "two" in one file each, "shd" in shards of four */
    private function specs(array $names, string $key = self::SECRET): array
    {
        $base = ['secretKey' => $key, 'dbDir' => $this->testDbDir, 'autoCreateDB' => true, 'shardSize' => 4];
        $specs = [];
        foreach ($names as $name) {
            $specs[$name] = [$base + ['shardingEnabled' => $name === 'shd'], $name === 'shd'];
        }
        return $specs;
    }

    /** 4.0.0 makes the databases: nine records each and an index of "v" */
    private function madeBy40(array $specs): void
    {
        $build = [];
        foreach (array_keys($specs) as $name) {
            $build[$name] = [['insert', self::records(9)], ['fieldIndex', 'v']];
        }
        $this->assertSees(self::release(), $specs, 'which made the databases', $build);
        $this->assertSees(null, $specs, 'opening what 4.0.0 made');
    }

    /** A process of this engine starts a transaction over $names, makes $writes in it and is killed inside its callback */
    private function killedInside(array $specs, array $names, array $writes): void
    {
        $first = $names[0];
        $out = $this->engine(null, [$first => ['config' => $specs[$first][0], 'ops' => [['transaction', $names, $writes, 'hold']], 'probes' => null]], true);
        $this->assertSame([$first => ['inside']], $out['n'], 'the process was killed inside its callback, after its writes');
    }

    /**
     * Every file of the store: [relative path => hash of its bytes]. $locked: a process holds the databases' locks
     * (on Windows a lock keeps every other handle from reading the file: the lock files are left out there)
     */
    private function allFiles(bool $locked = false): array
    {
        clearstatcache();
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !($locked && PHP_OS_FAMILY === 'Windows' && in_array($file->getFilename(), ['LOCK', 'STORE.LOCK'], true))) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($this->testDbDir)))] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    private function lockBytes(string $name, string $key = self::SECRET): string
    {
        return (string)file_get_contents($this->testDbDir . $this->locatorOf($name, $key) . '.ndb4/LOCK');
    }

    /** The flags of a state record (the first 128 bytes of LOCK) */
    private static function flags(string $lock): array
    {
        return array_slice(array_values(array_filter(explode(' ', trim(substr($lock, 0, 128), " \0\n")), 'strlen')), 1);
    }

    /** One answer of every database of $specs to the same operations ($ops: per database, or the same list for all) */
    private function answers(?string $release, array $specs, array $ops): array
    {
        $dbs = [];
        foreach ($specs as $name => [$config]) {
            $dbs[$name] = ['config' => $config, 'ops' => $ops[$name] ?? $ops, 'probes' => null];
        }
        return $this->engine($release, $dbs)['n'];
    }

    /** What an engine sees against the model, with the verdict of checkIntegrity() the test names for each database */
    private function assertView(?string $release, array $specs, string $when, array $integrity): void
    {
        $dbs = [];
        foreach ($specs as $name => [$config]) {
            $dbs[$name] = ['config' => $config, 'ops' => [], 'probes' => $this->probes($name)];
        }
        $out = $this->engine($release, $dbs);
        foreach ($specs as $name => [$config, $sharded]) {
            foreach (['integrity' => $integrity[$name]] + $this->expected($name, $this->probes($name), $sharded) as $member => $value) {
                $this->assertSame($value, $out['views'][$name][$member], ($release === null ? 'the current engine' : '4.0.0') . ", $when: $name, $member");
            }
        }
    }

    // ------------------------------------------------------------------ U4: a killed transaction

    /**
     * @test OPERATIONS.md §9: a database a killed transaction left answers every call of 4.0.0 with
     * MAINTENANCE_IN_PROGRESS, and 4.0.0 changes no byte of any file. The reports of this engine show the pending
     * transaction and change nothing either. Its next session undoes the transaction; then 4.0.0 reads what was
     * there before it, and both go on writing.
     */
    public function aKilledTransactionKeepsFourZeroOutUntilItIsUndone(): void
    {
        $old = self::release();
        $specs = $this->specs(['one', 'two', 'shd']);
        $this->madeBy40($specs);

        // No insert into the sharded database: there the keys of inserts that are taken back stay unused
        $this->killedInside($specs, ['one', 'two', 'shd'], [
            ['one', ['update', ['key' => 1], ['n' => 100]]],
            ['one', ['insert', ['v' => 'new', 'n' => 50]]],
            ['two', ['delete', ['key' => 2]]],
            ['two', ['insert', [['v' => 'x', 'n' => 1], ['v' => 'y', 'n' => 2]]]],
            ['shd', ['update', ['key' => 5], ['n' => 500]]],
            ['shd', ['delete', ['key' => 0]]],
            ['shd', ['update', ['key' => 8], ['n' => 800]]],
        ]);
        foreach (array_keys($specs) as $name) {
            $lock = $this->lockBytes($name);
            $this->assertContains('m', self::flags($lock), "$name: the state record keeps every engine out");
            $this->assertSame('T1 ', substr($lock, 128, 3), "$name: the header of the transaction is open");
        }
        $this->assertSame([], glob($this->testDbDir . '.nonedb-maintenance/txn/*') ?: [], 'it was not committed: no marker');
        $pending = $this->allFiles();

        // 4.0.0 tries everything it has
        $backup = $this->outside[] = realpath(sys_get_temp_dir()) . '/nonedb_txn40_backup_' . bin2hex(random_bytes(6));
        $attempts = [['find'], ['count'], ['insert', ['v' => 'z', 'n' => 0]], ['update', ['key' => 3], ['n' => 33]], ['delete', ['key' => 4]],
            ['fieldIndex', 'n'], ['compact'], ['toShards'], ['backup', $backup], ['checkIntegrity'], ['dropDB']];
        $refused = array_fill(0, count($attempts), ['code' => \noneDB::MAINTENANCE_IN_PROGRESS, 'class' => 'RuntimeException']);
        $answers = $this->answers($old, $specs, array_map(function ($attempt) {
            return ['fails', $attempt];
        }, $attempts));
        foreach (array_keys($specs) as $name) {
            $this->assertSame($refused, $answers[$name], "4.0.0 on $name: " . json_encode(array_column($attempts, 0)));
        }
        $this->assertSame($pending, $this->allFiles(), '4.0.0 changed no byte of any file');

        // The reports of this engine: the transaction is shown, nothing is changed
        $answers = $this->answers(null, $specs, [['report'], ['metrics'], ['explain']]);
        foreach (array_keys($specs) as $name) {
            $this->assertSame([['ok' => false, 'pendingRecovery' => true, 'transaction' => 'pending', 'member' => true], true, true], $answers[$name], $name);
        }
        $this->assertSame($pending, $this->allFiles(), 'checkIntegrity(), getMetrics() and explain() changed no byte of any file');

        // The next session of this engine undoes it, in every database
        $this->assertSees(null, $specs, 'whose next session undid the transaction');
        $answers = $this->answers(null, $specs, [['logged', 'txn-undo'], ['logged', 'transaction-rolled-back'], ['report']]);
        foreach (array_keys($specs) as $name) {
            $this->assertSame([true, true, ['ok' => true, 'pendingRecovery' => false, 'transaction' => null, 'member' => true]], $answers[$name], $name);
        }
        foreach (array_keys($specs) as $name) {
            $this->assertNotContains('m', self::flags($this->lockBytes($name)), $name);
        }

        // 4.0.0 reads what was there before the transaction, and both go on
        $this->assertSees($old, $specs, 'after the transaction was undone');
        $more = [];
        foreach (array_keys($specs) as $name) {
            $more[$name] = [['insert', self::records(2, 'later')], ['update', ['key' => 3], ['n' => 33]], ['delete', ['key' => 4]]];
        }
        $this->assertSees($old, $specs, 'writing again', $more);
        $this->assertSees(null, $specs, 'reading what 4.0.0 wrote', ['one' => [['transaction', ['one', 'two', 'shd'], [
            ['one', ['update', ['key' => 0], ['n' => 1000]]],
            ['two', ['insert', ['v' => 'both', 'n' => 7]]],
            ['shd', ['update', ['key' => 6], ['n' => 600]]],
        ], 'commit']]]);
        $this->assertSees($old, $specs, 'reading what the transaction committed');
    }

    // ------------------------------------------------------------------ U5: finished transactions

    /**
     * @test STORAGE_FORMAT.md §4.2.1: after transactions that were committed and taken back LOCK is longer than the
     * 128 bytes 4.0.0 knows. 4.0.0 reads and writes as ever and leaves the bytes after its record as they are; this
     * engine goes on after it.
     */
    public function fourZeroWorksBesideTheAreaOfFinishedTransactions(): void
    {
        $old = self::release();
        $specs = $this->specs(['one', 'shd']);
        $this->madeBy40($specs);

        $this->assertSees(null, $specs, 'after a committed transaction and one that was taken back', ['one' => [
            ['transaction', ['one', 'shd'], [
                ['one', ['update', ['key' => 1], ['n' => 100]]],
                ['one', ['insert', ['v' => 'new', 'n' => 50]]],
                ['shd', ['insert', self::records(3, 'more')]],
                ['shd', ['delete', ['key' => 2]]],
            ], 'commit'],
            ['transaction', ['one', 'shd'], [
                ['one', ['insert', ['v' => 'never', 'n' => 0]]],
                ['one', ['delete', ['key' => 0]]],
                ['shd', ['update', ['key' => 5], ['n' => 500]]],
                ['shd', ['delete', ['key' => 7]]],
            ], 'throw'],
            ['bulk', [['update', ['key' => 3], ['n' => 300]], ['insert', ['v' => 'bulk', 'n' => 1]]]],
        ], 'shd' => [
            ['bulk', [['update', ['key' => 4], ['n' => 400]], ['update', ['key' => 8], ['n' => 808]]]],
        ]]);
        $areas = [];
        foreach (array_keys($specs) as $name) {
            $lock = $this->lockBytes($name);
            $this->assertGreaterThanOrEqual(256, strlen($lock), "$name: the state record and the header of the transactions");
            $this->assertSame(str_repeat(' ', 128), substr($lock, 128, 128), "$name: no transaction is open");
            $this->assertNotContains('m', self::flags($lock), $name);
            $areas[$name] = substr($lock, 128);
        }

        // 4.0.0 reads, writes and maintains
        $this->assertSees($old, $specs, 'reading after the transactions');
        $ops = [];
        foreach (array_keys($specs) as $name) {
            $ops[$name] = [['insert', self::records(2, 'old')], ['update', ['key' => 6], ['n' => 66]], ['delete', ['key' => 1]], ['fieldIndex', 'n'], ['compact']];
        }
        $this->assertSees($old, $specs, 'writing after the transactions', $ops);
        foreach (array_keys($specs) as $name) {
            $lock = $this->lockBytes($name);
            $this->assertSame($areas[$name], substr($lock, 128), "$name: 4.0.0 left the bytes after its record as they were");
        }

        // and this engine after it: reads, a transaction, a bulkWrite()
        $this->assertSees(null, $specs, 'after 4.0.0 wrote', ['one' => [
            ['transaction', ['shd', 'one'], [
                ['shd', ['update', ['key' => 6], ['n' => 6000]]],
                ['one', ['insert', ['v' => 'last', 'n' => 9]]],
            ], 'commit'],
        ], 'shd' => [
            ['bulk', [['delete', ['key' => 3]]]],
        ]]);
        $this->assertSees($old, $specs, 'at the end');
    }

    // ------------------------------------------------------------------ U6: a key rotation of 4.0.0 over a killed transaction

    /**
     * @test OPERATIONS.md §9, STORAGE_FORMAT.md §4.2.1: the key rotation of 4.0.0 clears "m" of a database a killed
     * transaction left, without undoing anything. This engine then finds the transaction abandoned: it is never
     * undone (what it wrote is data), checkIntegrity() says so with ok false, reads and single writes leave it, and
     * the next bulkWrite() or transaction logs transaction-abandoned and closes it.
     */
    public function aKeyRotationOfFourZeroOverAKilledTransactionLeavesItAbandoned(): void
    {
        $old = self::release();
        $specs = $this->specs(['one', 'shd']);
        $this->madeBy40($specs);

        // The sharded database is only updated: nothing in the documents says what its counters hold of lines that
        // were neither committed nor undone
        $writes = [
            ['one', ['update', ['key' => 1], ['n' => 100]]],
            ['one', ['insert', ['v' => 'new', 'n' => 50]]],
            ['one', ['delete', ['key' => 7]]],
            ['shd', ['update', ['key' => 5], ['n' => 500]]],
            ['shd', ['update', ['key' => 2], ['n' => 200]]],
        ];
        $this->killedInside($specs, ['one', 'shd'], $writes);

        $rotated = $this->answers($old, ['one' => $specs['one']], [['migrateKey', $this->testDbDir, self::SECRET, self::NEW_KEY]]);
        $this->assertSame([['success' => true, 'code' => null]], $rotated['one'], 'the key rotation of 4.0.0 goes through');
        $specs = $this->specs(['one', 'shd'], self::NEW_KEY);
        foreach (array_keys($specs) as $name) {
            $lock = $this->lockBytes($name, self::NEW_KEY);
            $this->assertNotContains('m', self::flags($lock), "$name: 4.0.0 cleared the flag");
            $this->assertSame('T1 ', substr($lock, 128, 3), "$name: and knows nothing of the header");
        }

        // What the transaction wrote is data now
        foreach ($writes as [$to, $write]) {
            $this->apply($to, [$write]);
        }
        $abandoned = ['ok' => false, 'transaction' => 'abandoned', 'member' => true];
        $report = function (array $answer) {
            return array_intersect_key($answer, ['ok' => 1, 'transaction' => 1, 'member' => 1]);
        };
        $answers = $this->answers(null, $specs, [['report']]);
        foreach (array_keys($specs) as $name) {
            $this->assertSame($abandoned, $report($answers[$name][0]), $name);
        }
        $this->assertView(null, $specs, 'finding the transaction abandoned: nothing is undone', ['one' => false, 'shd' => false]);

        // reads and single writes leave it as it is
        $this->apply('one', [['insert', ['v' => 'single', 'n' => 1]]]);
        $this->apply('shd', [['update', ['key' => 6], ['n' => 60]]]);
        $answers = $this->answers(null, $specs, ['one' => [['insert', ['v' => 'single', 'n' => 1]], ['find'], ['report']], 'shd' => [['update', ['key' => 6], ['n' => 60]], ['find'], ['report']]]);
        $this->assertSame([1, count($this->model['one']), $abandoned], [$answers['one'][0], $answers['one'][1], $report($answers['one'][2])]);
        $this->assertSame([1, count($this->model['shd']), $abandoned], [$answers['shd'][0], $answers['shd'][1], $report($answers['shd'][2])]);

        // the next bulkWrite() logs it and closes it
        $this->apply('one', [['update', ['key' => 0], ['n' => 1000]]]);
        $this->apply('shd', [['update', ['key' => 8], ['n' => 8000]]]);
        $answers = $this->answers(null, $specs, ['one' => [['bulk', [['update', ['key' => 0], ['n' => 1000]]]], ['logged', 'transaction-abandoned'], ['report']],
            'shd' => [['bulk', [['update', ['key' => 8], ['n' => 8000]]]], ['logged', 'transaction-abandoned'], ['report']]]);
        foreach (array_keys($specs) as $name) {
            $this->assertSame([1, true, ['transaction' => null, 'member' => true]], [$answers[$name][0], $answers[$name][1], array_intersect_key($answers[$name][2], ['transaction' => 1, 'member' => 1])], $name);
            $this->assertSame(str_repeat(' ', 128), substr($this->lockBytes($name, self::NEW_KEY), 128, 128), "$name: a header of spaces");
        }
        $this->assertTrue($answers['one'][2]['ok'], 'one file: nothing else is left of the transaction');
        $this->assertFalse($this->answers(null, $specs, [['logged', 'transaction-rolled-back']])['one'][0], 'it was never undone');

        // both engines read the same from now on
        $this->assertSees(null, $specs, 'after the abandoned transaction was closed');
        $this->assertSees($old, $specs, 'with the new key');
    }

    // ------------------------------------------------------------------ U7: a key rotation of 4.0.0 beside a running transaction

    /**
     * @test The key rotation of 4.0.0 while a transaction of this engine runs finds the store in use:
     * MAINTENANCE_BUSY, no byte of any file changed. The transaction commits as if nothing had been asked.
     */
    public function aKeyRotationOfFourZeroBesideARunningTransactionIsBusy(): void
    {
        $old = self::release();
        $specs = $this->specs(['one', 'two']);
        $this->madeBy40($specs);

        $go = $this->files[] = sys_get_temp_dir() . '/nonedb_txn40_go_' . bin2hex(random_bytes(6));
        $writes = [['one', ['update', ['key' => 1], ['n' => 100]]], ['two', ['insert', ['v' => 'new', 'n' => 50]]], ['two', ['delete', ['key' => 3]]]];
        $dbs = [];
        foreach ($specs as $name => [$config]) {
            $dbs[$name] = ['config' => $config, 'ops' => $name === 'one' ? [['transaction', ['one', 'two'], $writes, 'wait', $go]] : [], 'probes' => $this->probes($name)];
        }
        $job = $this->files[] = sys_get_temp_dir() . '/nonedb_release_job_' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($job, json_encode(['dbs' => $dbs, 'hold' => false], JSON_PRESERVE_ZERO_FRACTION));
        $script = $this->childScript("ini_set('serialize_precision', '-1');\n\$more = " . self::moreOperations() . ";\n" . self::BODY);
        $proc = proc_open([PHP_BINARY, $script, $job], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $this->running[] = $proc;
        $first = (string)fgets($pipes[1]);
        $inside = json_decode($first, true);
        if (!is_array($inside)) {
            proc_terminate($proc, 9); // nothing is read from a process that still runs: it would never end
            $this->fail('the process of the transaction never got inside its callback: ' . $first . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
        }
        $this->assertSame(['one' => ['inside']], $inside['n']);

        $during = $this->allFiles(true);
        $answers = $this->answers($old, ['one' => $specs['one']], [['migrateKey', $this->testDbDir, self::SECRET, self::NEW_KEY]]);
        $this->assertSame([['success' => false, 'code' => \noneDB::MAINTENANCE_BUSY]], $answers['one']);
        $this->assertTrue(proc_get_status($proc)['running'], 'the transaction was still running');
        $this->assertSame($during, $this->allFiles(true), '4.0.0 changed no byte of any file');

        // the transaction commits
        file_put_contents($go, '1');
        $line = (string)fgets($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($proc);
        $this->running = [];
        $out = json_decode($line, true);
        $this->assertIsArray($out, "the process of the transaction gave no answer: $line$errors");
        $this->assertSame(['committed'], $out['n']['one']);
        foreach ($writes as [$to, $write]) {
            $this->apply($to, [$write]);
        }
        foreach ($specs as $name => [$config, $sharded]) {
            foreach ($this->expected($name, $this->probes($name), $sharded) as $member => $value) {
                $this->assertSame($value, $out['views'][$name][$member], "the process of the transaction: $name, $member");
            }
        }
        $this->assertSees($old, $specs, 'with the key it always had');
    }

    // ------------------------------------------------------------------ U8: the directory of the markers

    /**
     * @test OPERATIONS.md §9: the directory of the commit markers (.nonedb-maintenance/txn) is nothing 4.0.0 knows.
     * With it there, and a file left at a marker's name (made by the test: empty, it holds no record and commits
     * nothing, STORAGE_FORMAT.md §7.4), 4.0.0 opens the store, creates a database, registers a key and rotates the
     * key as ever, and touches neither the directory nor the file. This engine goes on after it.
     */
    public function fourZeroLeavesTheDirectoryOfTheMarkersAlone(): void
    {
        $old = self::release();
        $specs = $this->specs(['one', 'two']);
        $this->madeBy40($specs);
        $this->assertSees(null, $specs, 'after a transaction over both', ['one' => [['transaction', ['one', 'two'], [
            ['one', ['update', ['key' => 1], ['n' => 100]]],
            ['two', ['insert', ['v' => 'new', 'n' => 50]]],
        ], 'commit']]]);
        $markers = $this->testDbDir . '.nonedb-maintenance/txn';
        $this->assertDirectoryExists($markers, 'a transaction over several databases made the directory of the markers');
        $this->assertSame([], array_values(array_diff(scandir($markers), ['.', '..'])), 'and removed its marker');
        $left = str_repeat('5a', 16);
        file_put_contents("$markers/$left", '');

        // 4.0.0: reads and writes, a database that was not there, a second key, the rotation
        $this->assertSees($old, $specs, 'with the directory of the markers there', ['one' => [['insert', self::records(2, 'old')]], 'two' => [['delete', ['key' => 0]]]]);
        $fresh = $this->specs(['fresh']);
        $this->assertSees($old, $fresh, 'creating a database', ['fresh' => [['insert', self::records(3)], ['fieldIndex', 'v']]]);
        $specs += $fresh;
        $answers = $this->answers($old, ['one' => $specs['one']], [
            ['registerKey', $this->testDbDir, self::SECRET, 'a_second_secret_key_for_unit_tests'],
            ['migrateKey', $this->testDbDir, self::SECRET, self::NEW_KEY],
        ]);
        $this->assertSame([['success' => true, 'code' => null], ['success' => true, 'code' => null]], $answers['one']);
        clearstatcache();
        $this->assertSame([$left], array_values(array_diff(scandir($markers), ['.', '..'])), '4.0.0 touched nothing in the directory');
        $this->assertSame('', file_get_contents("$markers/$left"));

        // both engines with the new key; this one commits over several databases again
        $specs = $this->specs(['one', 'two', 'fresh'], self::NEW_KEY);
        $this->assertSees($old, $specs, 'with the new key');
        $this->assertSees(null, $specs, 'after the rotation of 4.0.0', ['one' => [['transaction', ['fresh', 'two', 'one'], [
            ['fresh', ['update', ['key' => 1], ['n' => 11]]],
            ['two', ['update', ['key' => 4], ['n' => 44]]],
            ['one', ['delete', ['key' => 2]]],
        ], 'commit']]]);
        $this->assertSees($old, $specs, 'at the end');
    }
}
