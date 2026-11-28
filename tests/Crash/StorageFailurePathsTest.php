<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;
use noneDB\Tests\Support\Testing;

/**
 * Failure paths of the storage layer that no test had run (the coverage scan of every PHP process of the suite,
 * build/evidence/V4.1/scan/coverage.md): a file that can't be written, renamed or removed where the engine cuts,
 * removes or replaces files. What each failure must leave behind comes from the documents named beside it.
 */
class StorageFailurePathsTest extends RegressionTestCase
{
    protected function tearDown(): void
    {
        foreach (['syncFn', 'flushFn', 'writeFn', 'renameFn', 'osFamily'] as $hook) {
            Testing::set($hook, null);
        }
        parent::tearDown();
    }

    /** The newest events of a database's recovery log: their actions */
    private function actions(\noneDB $db, string $name): array
    {
        return array_column($db->getRecoveryLog($name, 100), 'action');
    }

    /**
     * @test docs/API.md "getRecoveryLog()": `index-dropped` = "An index that couldn't be rebuilt was dropped
     * (queries scan; it is made again later)". The disk has no room for the field index while rebuildIndex()
     * makes the indexes again: the call succeeds, the index file is gone, the event names the index, every
     * answer is the scan's, and the index is there again once it can be written.
     */
    public function anIndexThatCannotBeRebuiltIsDroppedLoggedAndMadeAgain(): void
    {
        foreach (['single' => ['shardingEnabled' => false], 'sharded' => ['shardSize' => 10]] as $layout => $config) {
            $name = 'drop' . $layout;
            $db = $this->db($config);
            $cities = ['Ankara', 'Bursa', 'Izmir'];
            $model = [];
            for ($i = 0; $i < 30; $i++) {
                $model[$i] = ['city' => $cities[$i % 3], 'n' => $i];
            }
            $db->insert($name, array_values($model));
            $this->assertTrue($db->createFieldIndex($name, 'city')['success']);
            $files = $layout === 'single' ? [$this->dbPath($name, 'fx', 'city')]
                : [$this->dbPath($name, 'fx', 'city', 0), $this->dbPath($name, 'fx', 'city', 1), $this->dbPath($name, 'fx', 'city', 2)];
            foreach ($files as $file) {
                $this->assertFileExists($file, $layout);
            }
            $expected = function (string $city) use (&$model): array {
                return array_keys(array_filter($model, function ($record) use ($city) {
                    return $record['city'] === $city;
                }));
            };

            // No .fx can be written (a full disk for those files only)
            Testing::set('writeFn', function ($fp, $bytes, $path) {
                return substr((string)$path, -3) === '.fx' ? false : fwrite($fp, $bytes);
            });
            try {
                $result = $db->rebuildIndex($name);
            } finally {
                Testing::set('writeFn', null);
            }
            $this->assertTrue($result['success'], "$layout: one index that can't be built does not fail the repair");
            $this->assertSame(30, $result['totalRecords'], $layout);
            clearstatcache();
            foreach ($files as $file) {
                $this->assertFileDoesNotExist($file, "$layout: the index that couldn't be written is dropped");
            }
            $events = array_values(array_filter($db->getRecoveryLog($name, 100), function ($event) {
                return $event['action'] === 'index-dropped';
            }));
            // One event per index that couldn't be made: every segment's, and in the sharded layout the global
            // index, which is made of the shards' index files (STORAGE_FORMAT.md §6.5.2)
            $indexes = array_column($events, 'index');
            sort($indexes);
            $this->assertSame(array_merge(array_fill(0, count($files), 'field city'), $layout === 'sharded' ? ['global field city'] : []), $indexes, $layout);
            foreach ($events as $event) {
                $this->assertStringContainsString('failed to write index', $event['error'], $layout);
            }
            if ($layout === 'sharded') {
                $this->assertFileDoesNotExist($this->dbPath($name, 'gfx', 'city'), 'the global index that could not be made is dropped too');
            }

            // Queries scan: this process and a new one give the records' own answer
            foreach (['the process that dropped it', 'a new process'] as $who) {
                foreach ($cities as $city) {
                    $this->assertSame($expected($city), array_column($db->find($name, ['city' => $city]), 'key'), "$layout, $who, $city");
                }
                \noneDB::clearStaticCache();
                $db = $this->db($config);
            }
            // ... and it is made again later (the queries above did, or the next write does)
            $db->insert($name, ['city' => 'Ankara', 'n' => 30]);
            $model[30] = ['city' => 'Ankara', 'n' => 30];
            $this->assertSame($expected('Ankara'), array_column($db->find($name, ['city' => 'Ankara']), 'key'), $layout);
            clearstatcache();
            foreach ($files as $file) {
                $this->assertFileExists($file, "$layout: made again");
            }
            $integrity = $db->checkIntegrity($name);
            $this->assertTrue($integrity['ok'], $layout . ': ' . json_encode($integrity));
            $this->assertSame([], $integrity['indexMismatches'], $layout);
        }
    }

    /**
     * @test docs/DURABILITY.md §3: "Checkpoints and secondary indexes are derived files … losing or corrupting one
     * only costs a rebuild"; docs/STORAGE_FORMAT.md §6.5: "A shard without an entry is never skipped". The global
     * spatial index is written once when a session ends: when it can't be written then, the session's work stands
     * (here: rebuildIndex()), every spatial answer is the records' own, and the file is made again once it can be.
     */
    public function aGlobalSpatialIndexThatCannotBeWrittenWhenASessionEndsCostsNoAnswer(): void
    {
        $config = ['shardSize' => 10];
        $db = $this->db($config);
        $points = [];
        for ($i = 0; $i < 30; $i++) {
            $points[$i] = [28.0 + $i / 10, 41.0];
        }
        $db->insert('sp', array_map(function ($p) {
            return ['loc' => ['type' => 'Point', 'coordinates' => $p]];
        }, $points));
        $this->assertTrue($db->createSpatialIndex('sp', 'loc')['success']);
        $global = $this->dbPath('sp', 'grx', 'loc');
        $inBox = function (float $minLon, float $maxLon) use (&$points): array {
            return array_keys(array_filter($points, function ($p) use ($minLon, $maxLon) {
                return $p[0] >= $minLon && $p[0] <= $maxLon;
            }));
        };
        $this->assertSame($inBox(28.95, 29.25), array_column($db->withinBBox('sp', 'loc', 28.95, 40.9, 29.25, 41.1), 'key'));
        $this->assertFileExists($global);

        Testing::set('writeFn', function ($fp, $bytes, $path) {
            return substr((string)$path, -4) === '.grx' ? false : fwrite($fp, $bytes);
        });
        try {
            $result = $db->rebuildIndex('sp');
            $this->assertTrue($result['success']);
            $this->assertSame(30, $result['totalRecords']);
            $this->assertSame($inBox(28.95, 29.25), array_column($db->withinBBox('sp', 'loc', 28.95, 40.9, 29.25, 41.1), 'key'), 'while it still can not be written');
            $this->assertSame($inBox(30.05, 30.95), array_column($db->withinBBox('sp', 'loc', 30.05, 40.9, 30.95, 41.1), 'key'));
        } finally {
            Testing::set('writeFn', null);
        }
        foreach (['the process that could not write it', 'a new process'] as $who) {
            $this->assertSame($inBox(28.95, 29.25), array_column($db->withinBBox('sp', 'loc', 28.95, 40.9, 29.25, 41.1), 'key'), $who);
            $this->assertSame($inBox(28.0, 31.0), array_column($db->withinBBox('sp', 'loc', 27.0, 40.0, 32.0, 42.0), 'key'), $who);
            \noneDB::clearStaticCache();
            $db = $this->db($config);
        }
        $this->assertSame(['n' => 1, 'keys' => [30]], $db->insert('sp', ['loc' => ['type' => 'Point', 'coordinates' => [29.05, 41.0]]]));
        $points[30] = [29.05, 41.0];
        $this->assertSame($inBox(28.95, 29.25), array_column($db->withinBBox('sp', 'loc', 28.95, 40.9, 29.25, 41.1), 'key'));
        $report = $db->checkIntegrity('sp');
        $this->assertTrue($report['ok'], json_encode($report));
    }

    // ------------------------------------------------------------------ the store record

    private const NEW = 'second_registered_key_0123456789';

    /** A valid sealed record of dbDir (STORAGE_FORMAT.md §2), or null */
    private function storeFile(string $file): ?array
    {
        $raw = @file_get_contents($this->testDbDir . $file);
        return $raw === false ? null : $this->openSealedRecord($raw, $file === '.nonedb-maintenance/journal.json' ? 'journal' : 'store');
    }

    private function codeOf(callable $fn): ?int
    {
        try {
            $fn();
        } catch (\RuntimeException $e) {
            return $e->getCode();
        }
        return null;
    }

    /** Files of dbDir that an atomic replacement leaves when it fails half-way: "{target}.tmp{8 hex}" (§2) */
    private function tempFiles(): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->testDbDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/\.tmp[0-9a-f]{8}$/', (string)$file) === 1) {
                $found[] = substr((string)$file, strlen($this->testDbDir));
            }
        }
        sort($found);
        return $found;
    }

    /**
     * @test docs/STORAGE_FORMAT.md §9.2 "On re-run": "A failure while applying step 7 is not reported as success:
     * MAINTENANCE_IN_PROGRESS … The journal stays open, so the store stays closed until the re-run." Step 7.1 is the
     * write of the STORE copies (§3.1: STORE.2, then STORE, each by atomic replacement): here the rename of a copy
     * fails. Nothing is left of the replacement that failed (§2: its temp file), the re-run completes the
     * maintenance, and both copies are then valid and identical.
     */
    public function aStoreCopyThatCannotBeReplacedLeavesTheMaintenanceCommittedAndNotCompleted(): void
    {
        foreach (['STORE.2', 'STORE'] as $failing) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $this->db()->insert('users', [['n' => 1], ['n' => 2]]);
            $before = $this->storeFile('STORE');
            $this->assertSame($before, $this->storeFile('STORE.2'));
            \noneDB::clearStaticCache();
            Testing::set('renameFn', function ($from, $to) use ($failing) {
                return basename($to) === $failing ? false : rename($from, $to);
            });
            try {
                $result = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW);
            } finally {
                Testing::set('renameFn', null);
            }
            $this->assertFalse($result['success'], "$failing: committed, not completed");
            $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $result['code'], (string)$result['error']);
            $journal = $this->storeFile('.nonedb-maintenance/journal.json');
            $this->assertSame(['register', 'COMMITTED'], [$journal['op'] ?? null, $journal['state'] ?? null], "$failing: the journal stays open");
            $this->assertSame([], $this->tempFiles(), "$failing: the replacement that failed left no file");
            // STORE.2 is written first: when it fails, neither copy changed; when STORE fails, STORE.2 has the new record
            $this->assertSame($before, $this->storeFile('STORE'), "$failing: STORE is the record before");
            $second = $this->storeFile('STORE.2');
            if ($failing === 'STORE.2') {
                $this->assertSame($before, $second);
            } else {
                $this->assertSame([$before['seq'] + 1, $journal['store']['keys']], [$second['seq'], $second['keys']]);
            }
            // The store stays closed: to a new process and to one that was running
            \noneDB::clearStaticCache();
            $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $this->codeOf(function () {
                $this->db()->find('users', 0);
            }), $failing);
            $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $this->codeOf(function () {
                $this->db()->insert('fresh', ['n' => 1]);
            }), $failing);

            // The re-run rolls forward
            \noneDB::clearStaticCache();
            $again = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW);
            $this->assertTrue($again['success'], (string)$again['error']);
            $store = $this->storeFile('STORE');
            $this->assertSame($store, $this->storeFile('STORE.2'), "$failing: both copies valid and identical");
            $keys = [$this->keyCheckOf(self::SECRET), $this->keyCheckOf(self::NEW)];
            sort($keys);
            $this->assertSame([$before['seq'] + 1, $keys], [$store['seq'], $store['keys']], $failing);
            $this->assertFileDoesNotExist($this->testDbDir . '.nonedb-maintenance/journal.json');
            \noneDB::clearStaticCache();
            $this->assertSame([1, 2], array_column($this->db()->find('users', 0), 'n'), $failing);
            $this->assertSame([], (new \noneDB(['secretKey' => self::NEW, 'dbDir' => $this->testDbDir]))->find('users', 0), "$failing: the new key has databases of its own");
        }
    }

    /**
     * @test docs/DURABILITY.md §3 "Atomic replacement (… STORE copies, journal)": "Write the temp file → sync file →
     * rename ⇒ committed in the process". In durable mode a STORE copy whose temp file can't be synced is not
     * renamed: the copy keeps its record, the temp file is removed, and the maintenance (committed by its journal
     * before) is not reported as success (STORAGE_FORMAT.md §9.2: MAINTENANCE_IN_PROGRESS, the journal stays open).
     */
    public function aStoreCopyWhoseTempFileCannotBeSyncedIsNotReplaced(): void
    {
        $this->needsDirectorySyncs();
        Testing::set('osFamily', 'Linux');
        $this->db()->insert('users', ['n' => 1]);
        $before = $this->storeFile('STORE');
        \noneDB::clearStaticCache();
        $synced = [];
        Testing::set('syncFn', function ($handle, string $kind, $path) use (&$synced) {
            $synced[] = [$kind, basename((string)$path)];
            return !($kind === 'file' && preg_match('/^STORE\.2\.tmp[0-9a-f]{8}$/', basename((string)$path)) === 1);
        });
        try {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW, ['durability' => 'durable']);
        } finally {
            Testing::set('syncFn', null);
        }
        $this->assertFalse($result['success']);
        $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $result['code'], (string)$result['error']);
        $this->assertNotEmpty(array_filter($synced, function ($sync) {
            return $sync[0] === 'file' && strncmp($sync[1], 'STORE.2.tmp', 11) === 0;
        }), 'the temp file of the copy was synced (and that failed)');
        $this->assertSame($before, $this->storeFile('STORE.2'), 'not replaced');
        $this->assertSame($before, $this->storeFile('STORE'));
        $this->assertSame([], $this->tempFiles(), 'the temp file is removed');
        $this->assertSame('COMMITTED', $this->storeFile('.nonedb-maintenance/journal.json')['state'] ?? null);
        $again = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW, ['durability' => 'durable']);
        $this->assertTrue($again['success'], (string)$again['error']);
        $this->assertSame($this->storeFile('STORE'), $this->storeFile('STORE.2'));
        $this->assertSame($before['seq'] + 1, $this->storeFile('STORE')['seq']);
    }

    /**
     * @test The same replacement, of the maintenance journal: its COMMITTED record is the commit point of a
     * registerKey() (STORAGE_FORMAT.md §9.2 step 6, §9.3), "committed in the process" by the rename. A temp file
     * that can't be synced is not renamed: the maintenance did not commit. DURABILITY_FAILED (docs/DURABILITY.md
     * §2: a required sync failed before the commit point), no journal, the store as it was and open.
     */
    public function aJournalWhoseTempFileCannotBeSyncedCommitsNothing(): void
    {
        $this->needsDirectorySyncs();
        Testing::set('osFamily', 'Linux');
        $this->db()->insert('users', ['n' => 1]);
        $before = [$this->storeFile('STORE'), $this->storeFile('STORE.2')];
        \noneDB::clearStaticCache();
        Testing::set('syncFn', function ($handle, string $kind, $path) {
            return !($kind === 'file' && preg_match('/^journal\.json\.tmp[0-9a-f]{8}$/', basename((string)$path)) === 1);
        });
        try {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW, ['durability' => 'durable']);
        } finally {
            Testing::set('syncFn', null);
        }
        $this->assertFalse($result['success']);
        $this->assertSame(\noneDB::DURABILITY_FAILED, $result['code'], (string)$result['error']);
        $this->assertFileDoesNotExist($this->testDbDir . '.nonedb-maintenance/journal.json', 'nothing committed');
        $this->assertSame([], $this->tempFiles(), 'the temp file is removed');
        $this->assertSame($before, [$this->storeFile('STORE'), $this->storeFile('STORE.2')]);
        \noneDB::clearStaticCache();
        $this->assertSame([1], array_column($this->db()->find('users', 0), 'n'), 'the store is open');
        $this->assertSame(\noneDB::KEY_NOT_REGISTERED, $this->codeOf(function () {
            (new \noneDB(['secretKey' => self::NEW, 'dbDir' => $this->testDbDir]))->find('users', 0);
        }), 'the new key was not registered');
        $this->assertTrue(\noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW, ['durability' => 'durable'])['success']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §9.2 step 6: the commit of a key operation is the write of its journal with state
     * COMMITTED, an atomic replacement (§2: a temp file, then its rename). A journal whose rename fails is not in
     * place: nothing is committed. registerKey() answers without success, no journal and no temp file are left,
     * both STORE copies are as they were, the store is open and the new key is not registered; the next run
     * registers it.
     */
    public function aJournalThatCannotBeRenamedIntoPlaceCommitsNothing(): void
    {
        $this->db()->insert('users', ['n' => 1]);
        $before = [$this->storeFile('STORE'), $this->storeFile('STORE.2')];
        \noneDB::clearStaticCache();
        Testing::set('renameFn', function ($from, $to) {
            return basename($to) === 'journal.json' ? false : rename($from, $to);
        });
        try {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW);
        } finally {
            Testing::set('renameFn', null);
        }
        $this->assertFalse($result['success']);
        $this->assertIsString($result['error']);
        $this->assertFileDoesNotExist($this->testDbDir . '.nonedb-maintenance/journal.json', 'nothing committed');
        $this->assertSame([], $this->tempFiles(), 'the temp file is removed');
        $this->assertSame($before, [$this->storeFile('STORE'), $this->storeFile('STORE.2')]);
        \noneDB::clearStaticCache();
        $this->assertSame([1], array_column($this->db()->find('users', 0), 'n'), 'the store is open');
        $this->assertSame(\noneDB::KEY_NOT_REGISTERED, $this->codeOf(function () {
            (new \noneDB(['secretKey' => self::NEW, 'dbDir' => $this->testDbDir]))->find('users', 0);
        }), 'the new key was not registered');
        $again = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW);
        $this->assertTrue($again['success'], (string)$again['error']);
        \noneDB::clearStaticCache();
        $this->assertSame([], (new \noneDB(['secretKey' => self::NEW, 'dbDir' => $this->testDbDir]))->find('users', 0));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §9.2 "On re-run": "A failure while applying step 7 is not reported as success:
     * MAINTENANCE_IN_PROGRESS … (a failed directory sync of a STORE copy: OUTCOME_UNKNOWN). The journal stays open,
     * so the store stays closed until the re-run"; "From COMMITTED on: only roll forward (idempotent)". Durable
     * mode: the directory of the STORE copies can't be synced once the journal is committed.
     */
    public function aDirectorySyncThatFailsAfterAStoreCopyIsAnUnknownOutcomeUntilTheReRun(): void
    {
        $this->needsDirectorySyncs();
        Testing::set('osFamily', 'Linux');
        $this->db()->insert('users', ['n' => 1]);
        $before = $this->storeFile('STORE');
        \noneDB::clearStaticCache();
        $journal = $this->testDbDir . '.nonedb-maintenance/journal.json';
        $failed = 0;
        Testing::set('syncFn', function ($handle, string $kind, $path) use ($journal, &$failed) {
            clearstatcache(true, $journal);
            if ($kind === 'dir' && rtrim((string)$path, '/') === rtrim($this->testDbDir, '/') && is_file($journal)) {
                $failed++;
                return false;
            }
            return true;
        });
        try {
            $result = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW, ['durability' => 'durable']);
        } finally {
            Testing::set('syncFn', null);
        }
        $this->assertGreaterThan(0, $failed, 'the directory of a STORE copy was synced after the commit (and that failed)');
        $this->assertFalse($result['success']);
        $this->assertSame(\noneDB::OUTCOME_UNKNOWN, $result['code'], (string)$result['error']);
        $open = $this->storeFile('.nonedb-maintenance/journal.json');
        $this->assertSame(['register', 'COMMITTED'], [$open['op'] ?? null, $open['state'] ?? null], 'the journal stays open');
        \noneDB::clearStaticCache();
        $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $this->codeOf(function () {
            $this->db()->find('users', 0);
        }), 'the store stays closed');

        \noneDB::clearStaticCache();
        $again = \noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW, ['durability' => 'durable']);
        $this->assertTrue($again['success'], (string)$again['error']);
        $store = $this->storeFile('STORE');
        $this->assertSame($store, $this->storeFile('STORE.2'));
        $keys = [$this->keyCheckOf(self::SECRET), $this->keyCheckOf(self::NEW)];
        sort($keys);
        $this->assertSame([$before['seq'] + 1, $keys], [$store['seq'], $store['keys']]);
        $this->assertFileDoesNotExist($journal);
        \noneDB::clearStaticCache();
        $this->assertSame([1], array_column($this->db()->find('users', 0), 'n'));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §9.1: while the journal exists "opening a store fails with
     * MAINTENANCE_IN_PROGRESS"; docs/OPERATIONS.md §4: "A key operation or a migration is running or was
     * interrupted (the journal … exists) | Wait, or run the interrupted operation again with the same arguments".
     * Another key operation is no way out: it is refused with the same code and changes nothing, whether the
     * journal is a registration's (committed) or a rotation's (started); the operation that was interrupted
     * completes when it is run again.
     */
    public function anotherKeyOperationIsRefusedWhileAJournalIsOpen(): void
    {
        $other = 'third_key_for_a_rotation_0123456789';
        $journalFile = $this->testDbDir . '.nonedb-maintenance/journal.json';
        $state = function () use ($journalFile): array {
            clearstatcache();
            return [file_get_contents($journalFile), file_get_contents($this->testDbDir . 'STORE'), file_get_contents($this->testDbDir . 'STORE.2'), scandir($this->testDbDir)];
        };
        $refused = function (array $result, string $what): void {
            $this->assertFalse($result['success'], $what);
            $this->assertSame(\noneDB::MAINTENANCE_IN_PROGRESS, $result['code'], $what . ': ' . $result['error']);
        };

        // A registration that is committed and not completed
        $this->db()->insert('users', [['n' => 1], ['n' => 2]]);
        \noneDB::clearStaticCache();
        Testing::set('renameFn', function ($from, $to) {
            return basename($to) === 'STORE.2' ? false : rename($from, $to);
        });
        try {
            $refused(\noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW), 'the registration');
        } finally {
            Testing::set('renameFn', null);
        }
        $before = $state();
        $this->assertSame('register', $this->storeFile('.nonedb-maintenance/journal.json')['op'] ?? null);
        $refused(\noneDB::migrateKey($this->testDbDir, self::SECRET, $other), 'a rotation beside a registration');
        $refused(\noneDB::repairStore($this->testDbDir, [self::SECRET], ['confirmManualRebuild' => true]), 'a repair beside a registration');
        $this->assertSame($before, $state(), 'nothing changed');
        $this->assertTrue(\noneDB::registerKey($this->testDbDir, self::SECRET, self::NEW)['success']);
        $this->assertFileDoesNotExist($journalFile);

        // A rotation whose process died after its first rename
        $out = $this->runChild('
            noneDB\Tests\Support\Testing::setFaultHook(function ($point) { if ($point === "rotate:renamed") { exit(0); } });
            noneDB::migrateKey(' . var_export($this->testDbDir, true) . ', ' . var_export(self::SECRET, true) . ', ' . var_export($other, true) . ');
            echo "completed";
        ');
        $this->assertSame('', $out, 'stopped inside the rotation');
        $this->assertSame('rotate', $this->storeFile('.nonedb-maintenance/journal.json')['op'] ?? null);
        $before = $state();
        $refused(\noneDB::registerKey($this->testDbDir, self::NEW, 'a_fourth_key_0123456789_abcdef'), 'a registration beside a rotation');
        $refused(\noneDB::repairStore($this->testDbDir, [self::SECRET, self::NEW], ['confirmManualRebuild' => true]), 'a repair beside a rotation');
        $this->assertSame($before, $state(), 'nothing changed');
        $rotated = \noneDB::migrateKey($this->testDbDir, self::SECRET, $other);
        $this->assertTrue($rotated['success'], (string)$rotated['error']);
        $this->assertFileDoesNotExist($journalFile);
        \noneDB::clearStaticCache();
        $this->assertSame([1, 2], array_column((new \noneDB(['secretKey' => $other, 'dbDir' => $this->testDbDir]))->find('users', 0), 'n'));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §3.3: the STORE record is read again "after a database's lock epoch changed";
     * §3.2 step 1: a key that is not listed is KEY_NOT_REGISTERED; §3.1: two valid copies that differ are
     * FORMAT_DAMAGED ("Nothing is guessed"), no valid copy too. A process that has the store open and a database
     * in use meets each of them at its next operation after another process replaced files of the database.
     */
    public function anEpochChangeReadsTheStoreAgain(): void
    {
        $cases = [
            'the key is no longer registered' => [function (array $store) {
                return [['keys' => [$this->keyCheckOf(self::NEW)], 'seq' => $store['seq'] + 1] + $store, null];
            }, \noneDB::KEY_NOT_REGISTERED],
            'two valid copies that differ' => [function (array $store) {
                return [$store, ['seq' => $store['seq'] + 1] + $store];
            }, \noneDB::FORMAT_DAMAGED],
            'no valid copy' => [function (array $store) {
                return ['damaged', 'damaged'];
            }, \noneDB::FORMAT_DAMAGED],
        ];
        foreach ($cases as $label => [$change, $code]) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $db = $this->db(['shardingEnabled' => false]);
            $db->insert('e', [['n' => 1], ['n' => 2]]);
            $this->assertCount(2, $db->find('e', 0), 'the store is open, the database in use');
            $store = $this->storeFile('STORE');
            unset($store['checksum']);
            [$first, $second] = $change($store);
            $second = $second ?? $first;
            // Another process: the store record replaced, then a file of the database (its lock epoch is new)
            foreach (['STORE' => $first, 'STORE.2' => $second] as $file => $record) {
                file_put_contents($this->testDbDir . $file, is_array($record) ? $this->sealRecord($record) : $record);
            }
            $state = $this->lockState('e');
            file_put_contents($this->dbPath('e', 'lock'), str_pad($state['gen'] . ':' . substr(md5($label), 0, 8), 128));
            $files = $this->dbFiles('e');
            foreach (['a read' => function () use ($db) {
                return $db->find('e', 0);
            }, 'a write' => function () use ($db) {
                return $db->insert('e', ['n' => 3]);
            }] as $what => $operation) {
                $this->assertSame($code, $this->codeOf($operation), "$label, $what");
            }
            $this->assertSame($files, $this->dbFiles('e'), "$label: no file of the database changed");
        }
    }

    /**
     * @test docs/STORAGE_FORMAT.md §9.3 "Running processes … After the rotation: a process that still uses the old
     * locator finds the path gone … takes the missing-database path (§3.3), which re-validates the store and fails
     * with KEY_NOT_REGISTERED … It never gets an empty result and never creates a directory." A process that was
     * idle during the whole rotation (it never saw the journal) is that process.
     */
    public function aProcessThatSleptThroughARotationIsRefusedByItsNextOperation(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('a process keeps the handle of the LOCK it used, and no directory with an open file in it moves there');
        }
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('users', [['n' => 1], ['n' => 2]]);
        $this->assertCount(2, $db->find('users', 0));
        $out = $this->runChild('$r = \noneDB::migrateKey(' . var_export($this->testDbDir, true) . ', ' . var_export(self::SECRET, true) . ', ' . var_export(self::NEW, true) . '); echo json_encode([$r["success"], $r["error"]]);');
        $this->assertSame('[true,null]', $out);
        $entries = scandir($this->testDbDir);
        foreach (['a read' => function () use ($db) {
            return $db->find('users', 0);
        }, 'a count' => function () use ($db) {
            return $db->count('users');
        }, 'a write' => function () use ($db) {
            return $db->insert('users', ['n' => 3]);
        }, 'a read of a database that never was' => function () use ($db) {
            return $db->find('never', 0);
        }, 'the creation of a database' => function () use ($db) {
            return $db->insert('fresh', ['n' => 1]);
        }] as $what => $operation) {
            $this->assertSame(\noneDB::KEY_NOT_REGISTERED, $this->codeOf($operation), $what);
        }
        $this->assertSame($entries, scandir($this->testDbDir), 'nothing was created');
        $this->assertSame([1, 2], array_column((new \noneDB(['secretKey' => self::NEW, 'dbDir' => $this->testDbDir, 'shardingEnabled' => false]))->find('users', 0), 'n'));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §3.3: the STORE record is read again "every time the engine is about to answer
     * 'this database does not exist', or to create a database". A process that has the store open and has only
     * asked for a database that isn't there holds nothing but that: after its key was rotated away, the same
     * question is KEY_NOT_REGISTERED, not "missing", and a write creates nothing (§9.3).
     */
    public function aMissingDatabaseIsNotAnsweredOnceTheKeyIsGone(): void
    {
        $create = '$db = ' . $this->childDb() . '; $db->insert("users", [["n" => 1], ["n" => 2]]); echo "made";';
        $this->assertSame('made', $this->runChild($create));
        $db = $this->db();
        $this->assertSame([], $db->find('never', 0), 'the store is open: a database that is not there');
        $this->assertFalse($db->query('never')->exists());
        $out = $this->runChild('$r = \noneDB::migrateKey(' . var_export($this->testDbDir, true) . ', ' . var_export(self::SECRET, true) . ', ' . var_export(self::NEW, true) . '); echo json_encode([$r["success"], $r["error"]]);');
        $this->assertSame('[true,null]', $out);
        $entries = scandir($this->testDbDir);
        foreach (['the same read' => function () use ($db) {
            return $db->find('never', 0);
        }, 'the creation of a database' => function () use ($db) {
            return $db->insert('fresh', ['n' => 1]);
        }, 'a read of the database that was rotated' => function () use ($db) {
            return $db->find('users', 0);
        }] as $what => $operation) {
            $this->assertSame(\noneDB::KEY_NOT_REGISTERED, $this->codeOf($operation), $what);
        }
        $this->assertSame($entries, scandir($this->testDbDir), 'nothing was created');
    }

    // ------------------------------------------------------------------ maintenance, restore, creation

    /**
     * @test docs/STORAGE_FORMAT.md §9.2 step 2: "Lock every target database's LOCK in locator order … If any lock
     * fails: release all, MAINTENANCE_BUSY. No journal, epoch or m flag has been written." The database that is in
     * use is the last in locator order, so the locks of the others are held when it is found: they are released
     * (another process takes each at once), and nothing is written.
     */
    public function aRotationThatFindsItsLastDatabaseInUseReleasesTheOthers(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('the test holds a lock through a handle of its own');
        }
        $db = $this->db(['shardingEnabled' => false]);
        $names = ['alpha', 'beta', 'gamma'];
        foreach ($names as $name) {
            $db->insert($name, ['n' => 1]);
        }
        \noneDB::clearStaticCache();
        usort($names, function ($a, $b) {
            return strcmp($this->locatorOf($a), $this->locatorOf($b));
        });
        $last = $names[2];
        $held = fopen($this->dbPath($last, 'lock'), 'c+b');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $files = [];
        foreach ($names as $name) {
            $files[$name] = $this->dbFiles($name);
        }
        $store = [$this->storeFile('STORE'), $this->storeFile('STORE.2')];
        try {
            $result = \noneDB::migrateKey($this->testDbDir, self::SECRET, self::NEW);
            $this->assertFalse($result['success']);
            $this->assertSame(\noneDB::MAINTENANCE_BUSY, $result['code'], (string)$result['error']);
            $this->assertStringContainsString("'$last'", (string)$result['error']);
            // The locks of the first two are free again, while the third is still held here
            foreach ([$names[0], $names[1]] as $name) {
                $other = fopen($this->dbPath($name, 'lock'), 'c+b');
                $this->assertTrue(flock($other, LOCK_EX | LOCK_NB), "$name: released");
                flock($other, LOCK_UN);
                fclose($other);
            }
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        foreach ($names as $name) {
            $this->assertSame($files[$name], $this->dbFiles($name), "$name: no epoch, no m");
        }
        $this->assertSame($store, [$this->storeFile('STORE'), $this->storeFile('STORE.2')]);
        $this->assertFileDoesNotExist($this->testDbDir . '.nonedb-maintenance/journal.json', 'no journal');
        $result = \noneDB::migrateKey($this->testDbDir, self::SECRET, self::NEW);
        $this->assertTrue($result['success'], (string)$result['error']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §10.3: a damaged database is handed to restore(), which prepares generation X = 1
     * + the highest number under generations/ and verifies it before CURRENT names it; a copy that doesn't read back
     * stops the restore, "X is removed, and the database stays as it was". Here the database is damaged and the copy
     * of its data file fails: no generation X is left, the database is as damaged as before, and the next restore
     * takes the same number.
     */
    public function aRestoreIntoADamagedDatabaseThatFailsLeavesNoGeneration(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $db->insert('u', [['v' => 0], ['v' => 1], ['v' => 2]]);
        $backup = sys_get_temp_dir() . '/nonedb_backup_' . bin2hex(random_bytes(6));
        try {
            $db->backup('u', $backup);
            $db->insert('u', ['v' => 'later']);
            file_put_contents($this->dbPath('u', 'current'), 'x'); // CURRENT invalid, no proof: damaged (§8.3)
            \noneDB::clearStaticCache();
            $db = $this->db($config);
            $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($db) {
                $db->find('u', 0);
            }));
            $generations = $this->testDbDir . $this->locatorOf('u') . '.ndb4/generations';
            $this->assertSame(['.', '..', '1'], scandir($generations));
            $files = $this->dbFiles('u');
            // The disk keeps other bytes than it was given for the copy of the data file
            Testing::set('writeFn', function ($fp, $bytes, $path) {
                if (strpos((string)$path, '/generations/2/segments/main.jsonl') !== false) {
                    $bytes[0] = $bytes[0] === '{' ? '[' : '{';
                }
                return fwrite($fp, $bytes);
            });
            $thrown = null;
            try {
                $db->restore($backup, 'u');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            } finally {
                Testing::set('writeFn', null);
            }
            $this->assertNotNull($thrown, 'the copy does not read back');
            $this->assertStringContainsString('main.jsonl', $thrown->getMessage());
            clearstatcache();
            $this->assertSame(['.', '..', '1'], scandir($generations), 'X is removed');
            $this->assertSame($files, $this->dbFiles('u'), 'the database stays as it was');
            $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf(function () use ($db) {
                $db->find('u', 0);
            }), 'still damaged');

            $result = $db->restore($backup, 'u');
            $this->assertSame(['damaged', 2], [$result['target'], $result['generation']]);
            \noneDB::clearStaticCache();
            $this->assertSame([0, 1, 2], array_column($this->db($config)->find('u', 0), 'v'));
        } finally {
            $this->removeDirectoryTree($backup);
        }
    }

    /** The numbers under generations/ of a database */
    private function generationsOf(string $db): array
    {
        clearstatcache();
        return array_values(array_diff(scandir($this->testDbDir . $this->locatorOf($db) . '.ndb4/generations'), ['.', '..']));
    }

    /**
     * @test docs/STORAGE_FORMAT.md §10.2 step 2: "Lock STORE.LOCK shared and check the store: an open maintenance
     * journal is MAINTENANCE_IN_PROGRESS, an unregistered key KEY_NOT_REGISTERED"; docs/BACKUP_RESTORE.md §6: nothing
     * is changed. A backup holds the STORE record of its moment (§10.1 store.json): a process whose key that record
     * no longer lists gets none, although it has the store open and the database in use. Two ways there: the
     * record was replaced while the database's directory stayed, and another process rotated the key away.
     */
    public function aBackupIsRefusedOnceTheKeyOfTheProcessIsGone(): void
    {
        $backup = sys_get_temp_dir() . '/nonedb_backup_' . bin2hex(random_bytes(6));
        try {
            // The STORE record replaced (both copies valid, the key of this process not among its keys)
            $db = $this->db(['shardingEnabled' => false]);
            $db->insert('users', [['n' => 1], ['n' => 2]]);
            $this->assertSame(2, $db->count('users'), 'the store is open, the database in use');
            $store = $this->storeFile('STORE');
            unset($store['checksum']);
            $replaced = $this->sealRecord(['keys' => [$this->keyCheckOf(self::NEW)], 'seq' => $store['seq'] + 1] + $store);
            file_put_contents($this->testDbDir . 'STORE', $replaced);
            file_put_contents($this->testDbDir . 'STORE.2', $replaced);
            $files = $this->dbFiles('users');
            $this->assertSame(\noneDB::KEY_NOT_REGISTERED, $this->codeOf(function () use ($db, $backup) {
                $db->backup('users', $backup);
            }), 'the record no longer lists the key');
            clearstatcache();
            $this->assertFileDoesNotExist($backup, 'no backup directory');
            $this->assertSame($files, $this->dbFiles('users'), 'the database is not written');

            // The key rotated away by another process
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $this->assertSame('made', $this->runChild('$db = ' . $this->childDb() . '; $db->insert("users", [["n" => 1], ["n" => 2]]); echo "made";'));
            $db = $this->db();
            $this->assertSame(2, $db->count('users'));
            $out = $this->runChild('$r = \noneDB::migrateKey(' . var_export($this->testDbDir, true) . ', ' . var_export(self::SECRET, true) . ', ' . var_export(self::NEW, true) . '); echo json_encode([$r["success"], $r["error"]]);');
            if (PHP_OS_FAMILY === 'Windows') {
                // docs/OPERATIONS.md §4 "Rotating a key": on Windows this process keeps the LOCK of "users" open, and a
                // directory with an open file in it can't be renamed: the rotation stops, and the second way can't happen
                $this->assertSame('[false,"noneDB: could not rename the directory of database \'users\'; run migrateKey() again"]', $out);
                return;
            }
            $this->assertSame('[true,null]', $out);
            $entries = scandir($this->testDbDir);
            $this->assertSame(\noneDB::KEY_NOT_REGISTERED, $this->codeOf(function () use ($db, $backup) {
                $db->backup('users', $backup);
            }), 'the key was rotated away');
            clearstatcache();
            $this->assertFileDoesNotExist($backup, 'no backup directory');
            $this->assertSame($entries, scandir($this->testDbDir), 'nothing is created under the key that is gone');
            // The key that is registered backs the database up
            $result = (new \noneDB(['secretKey' => self::NEW, 'dbDir' => $this->testDbDir]))->backup('users', $backup);
            $this->assertSame(2, $result['records']);
        } finally {
            if (is_dir($backup)) {
                $this->removeDirectoryTree($backup);
            }
        }
    }

    /**
     * @test docs/STORAGE_FORMAT.md §10.2: "5. Write manifest.json by atomic replacement"; "A failure removes what the
     * call created, then rethrows. An interrupted backup has no manifest.json, and restore() refuses it";
     * docs/BACKUP_RESTORE.md §6: "a copy failed or didn't read back (the backup is removed)", the database
     * unchanged. The manifest can't be renamed into place: into a directory the call made (it is gone afterwards)
     * and into an empty one that was there (it is empty again).
     */
    public function aBackupWhoseManifestCannotBePutInPlaceIsRemoved(): void
    {
        $config = ['shardSize' => 4];
        $db = $this->db($config);
        $db->insert('a', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 5)));
        $this->assertTrue($db->createFieldIndex('a', 'n')['success']);
        $files = $this->dbFiles('a');
        foreach (['a directory the call makes' => false, 'an empty directory' => true] as $what => $exists) {
            $backup = sys_get_temp_dir() . '/nonedb_backup_' . bin2hex(random_bytes(6));
            if ($exists) {
                mkdir($backup, 0700);
            }
            Testing::set('renameFn', function ($from, $to) {
                return basename($to) === 'manifest.json' ? false : rename($from, $to);
            });
            $thrown = null;
            try {
                $db->backup('a', $backup);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            } finally {
                Testing::set('renameFn', null);
            }
            try {
                $this->assertNotNull($thrown, $what);
                $this->assertStringContainsString('manifest', $thrown->getMessage(), $what);
                clearstatcache();
                if ($exists) {
                    $this->assertSame(['.', '..'], scandir($backup), "$what: what the call created is removed");
                } else {
                    $this->assertFileDoesNotExist($backup, "$what: what the call created is removed");
                }
                $this->assertSame($files, $this->dbFiles('a'), "$what: the database is not written");
                // The same directory takes the backup once the manifest can be written
                $this->assertSame(6, $db->backup('a', $backup)['records'], $what);
                $this->assertFileExists($backup . '/manifest.json');
            } finally {
                if (is_dir($backup)) {
                    $this->removeDirectoryTree($backup);
                }
            }
        }
    }

    /**
     * @test docs/STORAGE_FORMAT.md §5.2 PREPARE: "A PREPARE that fails (an exception) removes X before it rethrows.
     * CURRENT still names N"; §10.3 step 4. The disk takes no bytes for a file of X: the copy of a data file (step
     * 4.1), and the shard list when it gets the next key T, which is above the manifest's here (step 4.3). The
     * restore fails, X is gone, and the database answers as before, with the keys it had handed out.
     */
    public function aRestoreThatCannotWriteAFileOfItsGenerationRemovesIt(): void
    {
        $config = ['shardSize' => 4];
        $db = $this->db($config);
        $db->insert('a', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 5)));
        $backup = sys_get_temp_dir() . '/nonedb_backup_' . bin2hex(random_bytes(6));
        try {
            $this->assertSame([6, 6], [$db->backup('a', $backup)['records'], $db->getShardInfo('a')['nextKey']]);
            $db->insert('a', [['n' => 6], ['n' => 7], ['n' => 8]]); // the next key is 9: above the manifest's 6
            $n = (int)$this->generationsOf('a')[0];
            $x = $n + 1;
            $failures = [
                'the copy of a data file' => function ($fp, $bytes, $path) use ($x) {
                    return strpos((string)$path, "/generations/$x/segments/s1.jsonl") !== false ? false : fwrite($fp, $bytes);
                },
                'the shard list with the next key' => function ($fp, $bytes, $path) use ($x) {
                    static $writes = 0;
                    // (its copy from the backup is the first write of the file, the next key the second)
                    return strpos((string)$path, "/generations/$x/shards.json") !== false && ++$writes === 2 ? false : fwrite($fp, $bytes);
                },
            ];
            foreach ($failures as $what => $hook) {
                Testing::set('writeFn', $hook);
                $thrown = null;
                try {
                    $db->restore($backup, 'a');
                } catch (\RuntimeException $e) {
                    $thrown = $e;
                } finally {
                    Testing::set('writeFn', null);
                }
                $this->assertNotNull($thrown, $what);
                $this->assertNotSame(\noneDB::RESTORE_REFUSED, $thrown->getCode(), "$what: the backup is in order");
                $this->assertSame([(string)$n], $this->generationsOf('a'), "$what: X is removed");
                foreach (['the process that tried', 'a new process'] as $who) {
                    $this->assertSame(range(0, 8), array_column($db->find('a', 0), 'n'), "$what, $who: as it was");
                    $this->assertSame(9, $db->getShardInfo('a')['nextKey'], "$what, $who");
                    \noneDB::clearStaticCache();
                    $db = $this->db($config);
                }
            }
            // The same restore with a disk that writes: the backup's records, and no key goes back
            $result = $db->restore($backup, 'a');
            $this->assertSame([6, 9], [$result['records'], $result['nextKey']]);
            $this->assertSame(range(0, 5), array_column($db->find('a', 0), 'n'));
            $this->assertSame(['n' => 1, 'keys' => [9]], $db->insert('a', ['n' => 'next']));
        } finally {
            $this->removeDirectoryTree($backup);
        }
    }

    /**
     * @test docs/DURABILITY.md §3 "Performance mode syncs nothing for its own guarantee, with four exceptions …: a
     * quarantine copy is synced; a failed sync is reported in the recovery log (powerLossDurable), the cut goes
     * ahead". The torn end of a data file is cut by the next write while the quarantine copy can't be synced: the
     * write succeeds, the cut bytes are in their quarantine file, and the event says the copy is not known to
     * survive a power loss.
     */
    public function aQuarantineCopyThatCannotBeSyncedIsReportedAndTheCutGoesAhead(): void
    {
        $config = ['shardingEnabled' => false];
        $db = $this->db($config);
        $db->insert('torn', ['v' => 'first']);
        $fragment = '{"uncommitted":"fragment"';
        clearstatcache();
        $offset = filesize($this->dbPath('torn', 'data'));
        file_put_contents($this->dbPath('torn', 'data'), $fragment, FILE_APPEND);
        $failed = 0;
        Testing::set('syncFn', function ($handle, string $kind, $path) use (&$failed) {
            if ($kind === 'file' && strpos((string)$path, '/recovery/') !== false) {
                $failed++;
                return false;
            }
            return true;
        });
        try {
            $this->assertSame(['n' => 1, 'keys' => [1]], $db->insert('torn', ['v' => 'second']));
        } finally {
            Testing::set('syncFn', null);
        }
        $this->assertSame(1, $failed, 'the quarantine copy was synced (and that failed)');
        $name = 'q.main.' . $offset . '.' . strlen($fragment) . '.' . hash('sha256', $fragment) . '.bin';
        $this->assertSame($fragment, file_get_contents($this->dbPath('torn', 'quarantine') . $name), 'the cut bytes are kept');
        $log = $db->getRecoveryLog('torn');
        $this->assertSame(['cut-tail', $name, true, false], [$log[0]['action'], $log[0]['quarantine'], $log[0]['bytesVerified'], $log[0]['powerLossDurable']]);
        \noneDB::clearStaticCache();
        $this->assertSame(['first', 'second'], array_column($this->db($config)->find('torn', 0), 'v'));
        $this->assertTrue($this->db($config)->checkIntegrity('torn')['ok']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §5.2 PREPARE: "Build generations/X completely (X = N+1) and verify it … CURRENT
     * still names N. A PREPARE that fails (an exception) removes X before it rethrows." The switch to shards can't
     * write a file of X that is no shard: the shard list, the copy of the rules, the list of indexes. Each time the
     * call fails, X is gone, and the database is the single-layout one it was, with its rules and its index; then
     * the switch is made.
     */
    public function aSwitchToShardsThatCannotWriteAFileOfItsGenerationRemovesIt(): void
    {
        $config = ['shardSize' => 10];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($n) {
            return ['n' => $n, 'e' => 'e' . $n];
        }, range(0, 5)));
        $this->assertSame(['ok' => true], $db->setRules('t', ['unique' => ['e']]));
        $this->assertFalse($db->getShardInfo('t')['sharded'], 'six keys of ten: one segment');
        foreach (['shards.json', 'rules', 'indexes.json'] as $file) {
            Testing::set('writeFn', function ($fp, $bytes, $path) use ($file) {
                return strpos((string)$path, '/generations/2/' . $file) !== false ? false : fwrite($fp, $bytes);
            });
            $thrown = null;
            try {
                $db->convertToSharded('t');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            } finally {
                Testing::set('writeFn', null);
            }
            $this->assertNotNull($thrown, $file);
            $this->assertSame(['1'], $this->generationsOf('t'), "$file: X is removed");
            foreach (['the process that tried', 'a new process'] as $who) {
                $this->assertFalse($db->getShardInfo('t')['sharded'], "$file, $who");
                $this->assertSame(range(0, 5), array_column($db->find('t', 0), 'n'), "$file, $who");
                $this->assertSame([3], array_column($db->find('t', ['e' => 'e3']), 'n'), "$file, $who: the index of the unique field");
                $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "e3"'], $db->insert('t', ['n' => 9, 'e' => 'e3']), "$file, $who: the rules hold");
                \noneDB::clearStaticCache();
                $db = $this->db($config);
            }
        }
        $this->assertSame(['success' => true, 'status' => 'converted'], $db->convertToSharded('t'));
        $this->assertTrue($db->getShardInfo('t')['sharded']);
        $this->assertSame(range(0, 5), array_column($db->find('t', 0), 'n'));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "e3"'], $db->insert('t', ['n' => 9, 'e' => 'e3']));
        $this->assertSame(['e'], $db->getFieldIndexes('t')['fields']);
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §8.1: creation writes generation 1 and CURRENT, then "FORMAT (atomic). Its
     * existence means 'creation complete'"; §8.3: without FORMAT "Nothing was committed … Remove the partial
     * CURRENT/generations, clear c, then treat as Absent", and of an absent database "Reads return empty results and
     * create nothing; writes create the database". The write that would create a database can't write CURRENT, or
     * FORMAT: it fails, the database is absent to the process that tried and to a new one, and the next write
     * creates it with its first key.
     */
    public function aCreationThatCannotWriteCurrentOrFormatLeavesNoDatabase(): void
    {
        foreach (['CURRENT', 'FORMAT'] as $file) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $config = ['shardingEnabled' => false];
            $db = $this->db($config);
            $db->insert('other', ['n' => 1]); // the store exists
            Testing::set('writeFn', function ($fp, $bytes, $path) use ($file) {
                return basename((string)$path) === $file ? false : fwrite($fp, $bytes);
            });
            $thrown = null;
            try {
                $db->insert('fresh', ['n' => 1]);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            } finally {
                Testing::set('writeFn', null);
            }
            $this->assertNotNull($thrown, $file);
            $this->assertStringContainsString($file, $thrown->getMessage());
            clearstatcache();
            $this->assertFileDoesNotExist($this->testDbDir . $this->locatorOf('fresh') . '.ndb4/FORMAT', "$file: not created");
            foreach (['the process that tried', 'a new process'] as $who) {
                $this->assertSame([], $db->find('fresh', 0), "$file, $who: absent");
                $this->assertSame(0, $db->count('fresh'), "$file, $who");
                $this->assertNotContains('fresh', array_column($db->getDBs(true), 'name'), "$file, $who");
                \noneDB::clearStaticCache();
                $db = $this->db($config);
            }
            $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('fresh', ['n' => 'made']), $file);
            $this->assertSame(['made'], array_column($db->find('fresh', 0), 'n'), $file);
            $this->assertSame(['1'], $this->generationsOf('fresh'), $file);
            $this->assertTrue($db->checkIntegrity('fresh')['ok'], $file);
        }
    }

    /**
     * @test docs/STORAGE_FORMAT.md §5.2: PUBLISH is "Replace CURRENT atomically with generation X. Commit point", and
     * the recovery of a switch that did not get there: "CURRENT valid and names N → X was never published: remove
     * X, then clear g … the recovery log gets generation-recovered". The switch to shards can't replace CURRENT: the
     * call fails, and the database is the one it was to the next read, with one generation and the event.
     */
    public function aSwitchToShardsThatCannotReplaceCurrentIsUndoneByTheNextSession(): void
    {
        $config = ['shardSize' => 10];
        $db = $this->db($config);
        $db->insert('t', array_map(function ($n) {
            return ['n' => $n];
        }, range(0, 5)));
        Testing::set('writeFn', function ($fp, $bytes, $path) {
            return basename((string)$path) === 'CURRENT' ? false : fwrite($fp, $bytes);
        });
        $thrown = null;
        try {
            $db->convertToSharded('t');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            Testing::set('writeFn', null);
        }
        $this->assertNotNull($thrown);
        $this->assertStringContainsString('CURRENT', $thrown->getMessage());
        foreach (['the process that tried', 'a new process'] as $who) {
            $this->assertSame(range(0, 5), array_column($db->find('t', 0), 'n'), $who);
            $this->assertFalse($db->getShardInfo('t')['sharded'], $who);
            $this->assertSame(['1'], $this->generationsOf('t'), "$who: X is removed");
            $this->assertNotContains('g', array_keys($this->lockState('t')['flags']), $who);
            \noneDB::clearStaticCache();
            $db = $this->db($config);
        }
        $this->assertContains('generation-recovered', $this->actions($db, 't'));
        $this->assertSame(['success' => true, 'status' => 'converted'], $db->convertToSharded('t'));
        $this->assertSame(range(0, 5), array_column($db->find('t', 0), 'n'));
        $this->assertTrue($db->checkIntegrity('t')['ok']);
    }

    /**
     * @test docs/STORAGE_FORMAT.md §10.3: a damaged database "is handed to restore() instead of failing. This is the
     * documented way out of FORMAT_DAMAGED", and "a refusal leaves the store byte for byte as it was". A restore that
     * is refused is no way out: the database is as damaged afterwards as before, to the process that tried too.
     * Every read and write of it still fails with FORMAT_DAMAGED (never the records of a generation nothing
     * proves, never an empty database, never a write), whichever generation was the active one.
     */
    public function aDamagedDatabaseStaysDamagedToTheProcessWhoseRestoreWasRefused(): void
    {
        foreach (['generation 1 was active' => false, 'generation 2 was active' => true] as $label => $switched) {
            $this->cleanTestDirectory();
            \noneDB::clearStaticCache();
            $config = ['shardingEnabled' => false, 'shardSize' => 2];
            $db = $this->db($config);
            $db->insert('u', [['v' => 0], ['v' => 1], ['v' => 2]]);
            $db->insert('other', ['o' => 1]);
            $backup = sys_get_temp_dir() . '/nonedb_backup_' . bin2hex(random_bytes(6));
            try {
                $db->backup('other', $backup);
                if ($switched) {
                    $this->assertSame(['success' => true, 'status' => 'converted'], $db->convertToSharded('u'));
                }
                file_put_contents($this->dbPath('u', 'current'), 'x'); // CURRENT invalid, no proof: damaged (§8.3)
                \noneDB::clearStaticCache();
                $db = $this->db($config);
                $operations = [
                    'find' => function () use ($db) {
                        return $db->find('u', 0);
                    },
                    'count' => function () use ($db) {
                        return $db->count('u');
                    },
                    'the builder' => function () use ($db) {
                        return $db->query('u')->where(['v' => 1])->get();
                    },
                    'insert' => function () use ($db) {
                        return $db->insert('u', ['v' => 'new']);
                    },
                    'update' => function () use ($db) {
                        return $db->update('u', [['v' => 0], ['set' => ['v' => 9]]]);
                    },
                    'delete' => function () use ($db) {
                        return $db->delete('u', ['v' => 0]);
                    },
                ];
                foreach ($operations as $what => $operation) {
                    $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf($operation), "$label, before the restore: $what");
                }
                $files = $this->dbFiles('u');
                // The backup is of another database: refused without force, before anything is written
                $this->assertSame(\noneDB::RESTORE_REFUSED, $this->codeOf(function () use ($db, $backup) {
                    $db->restore($backup, 'u');
                }), $label);
                foreach ($operations as $what => $operation) {
                    $this->assertSame(\noneDB::FORMAT_DAMAGED, $this->codeOf($operation), "$label, after the refused restore: $what");
                }
                $this->assertSame($files, $this->dbFiles('u'), "$label: byte for byte as it was");
                $this->assertSame([1], array_column($db->find('other', 0), 'o'), "$label: the other database is read as before");
            } finally {
                $this->removeDirectoryTree($backup);
            }
        }
    }

    /**
     * @test docs/API.md "Errors": "Other I/O failures are plain RuntimeExceptions", never an error array.
     * The directory of a new database can't be made (dbDir takes no new entry): the write that would create the
     * database throws, a read of it still answers that nothing is there, and once the directory can be made the
     * same write creates the database.
     */
    public function aDatabaseDirectoryThatCannotBeMadeFailsTheWriteThatCreatesIt(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            $this->markTestSkipped('needs a directory an unprivileged process can make read-only');
        }
        $db = $this->db();
        $db->insert('first', ['n' => 1]); // the store exists
        $entries = scandir($this->testDbDir);
        chmod($this->testDbDir, 0555);
        try {
            $thrown = null;
            try {
                $db->insert('second', ['n' => 1]);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertStringContainsString("cannot create the directory of database 'second'", $thrown->getMessage());
            $this->assertSame([], $db->find('second', 0), 'a read creates nothing and finds nothing');
            $this->assertSame([1], array_column($db->find('first', 0), 'n'), 'the other database is read as before');
        } finally {
            chmod($this->testDbDir, 0755);
        }
        clearstatcache();
        $this->assertSame($entries, scandir($this->testDbDir));
        $this->assertSame(['n' => 1, 'keys' => [0]], $db->insert('second', ['n' => 1]));
        $this->assertSame([1], array_column($db->find('second', 0), 'n'));
    }
}
