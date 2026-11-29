<?php

// Database locks, lock sessions, the state record and epochs (docs/STORAGE_FORMAT.md §4.2)

namespace noneDB\Internal\Concurrency;

use function array_key_exists, array_keys, array_shift, basename, bin2hex, clearstatcache, count, dirname, explode, fclose, fflush, flock,
fopen, fread, fseek, fstat, fwrite, getmypid, implode, in_array, is_dir, is_file, is_link, key, max,
microtime, min, mkdir, preg_match, random_bytes, reset, stat, str_pad, strlen, strncmp, strpos, strstr, substr,
trim, usleep;

use const INF, LOCK_EX, LOCK_NB, LOCK_SH, LOCK_UN;

/**
 * @internal
 */
final class LockManager
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $dataEpochs;
    private $dataSizes;
    private $dbDir;
    private $fieldIndexCache;
    private $formatRecords;
    private $durable;
    private $generations;
    private $globalSkip;
    private $globalSpatialIndexCache;
    private $lockPaths;
    private $lockRetryDelay;
    private $lockTimeout;
    private $ownCaches;
    private $segWrites;
    private $cacheGrew;
    private $decodeDue;
    private $keptHandles;
    private $lockHandles;
    private $lockRegistry;
    private $maintenanceDepth;
    private $metrics;
    private $multiLock;
    private $noWrites;
    private $parsedLockStates;
    private $secondaryChecked;
    private $sessionCounter;
    private $sessionLimit;
    private $sessionNear;
    private $staticCacheEnabled;
    private $storeLocks;
    private $storeState;
    private $unlockedLooks;
    private $tailCache;
    private $turnstiles;
    private $writerPriority;
    private $buffer;
    private $cache;
    private $checkpoints;
    private $globalFieldIndex;
    private $io;
    private $layout;
    private $recovery;
    private $rtree;
    private $scope;
    private $store;
    private $sync;
    private $txn;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->checkpoints, $this->globalFieldIndex, $this->io, $this->layout, $this->recovery, $this->rtree, $this->scope, $this->store, $this->sync, $this->txnJournal);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dataEpochs = &$k->dataEpochs;
        $this->dataSizes = &$k->dataSizes;
        $this->dbDir = &$k->dbDir;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->formatRecords = &$k->formatRecords;
        $this->durable = &$k->durable;
        $this->generations = &$k->generations;
        if (empty($k->linked)) {
            $this->ownCaches = true; // made while the static cache was off: nothing is shared
            $rt->ownCacheLocks++;
        } else {
            // Shares the process's caches: it compares when it enters a session only while an instance with caches of
            // its own lives (their number)
            $this->ownCaches = &$rt->ownCacheLocks;
        }
        $this->globalSkip = &$k->globalSkip;
        $this->globalSpatialIndexCache = &$k->globalSpatialIndexCache;
        $this->lockPaths = &$k->lockPaths;
        $this->lockRetryDelay = &$k->lockRetryDelay;
        $this->lockTimeout = &$k->lockTimeout;
        $this->segWrites = &$k->segWrites;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->decodeDue = &$rt->decodeDue;
        $this->lockHandles = &$rt->lockHandles;
        $this->writerPriority = &$k->writerPriority;
        if ($this->writerPriority) {
            // lockFile() finds no kept handle where it looks first: it takes the turnstile with every LOCK (§4.2.2)
            $this->keptHandles = [];
            $this->turnstiles = &$rt->turnstiles;
        } else {
            $this->keptHandles = &$rt->lockHandles;
        }
        $this->lockRegistry = &$rt->lockRegistry;
        $this->maintenanceDepth = &$rt->maintenanceDepth;
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->txn = &$rt->txn;
        $this->noWrites = &$rt->noWrites;
        $this->parsedLockStates = &$rt->parsedLockStates;
        $this->secondaryChecked = &$rt->secondaryChecked;
        $this->sessionCounter = &$rt->sessionCounter;
        $this->sessionLimit = &$rt->sessionLimit;
        $this->sessionNear = &$rt->sessionNear;
        $this->staticCacheEnabled = &$rt->staticCacheEnabled;
        $this->storeLocks = &$rt->storeLocks;
        $this->storeState = &$rt->storeState;
        $this->unlockedLooks = &$rt->unlockedLooks;
        $this->tailCache = &$rt->tailCache;
    }

    /**
     * A handle to another service, bound on first use
     */
    public function __get(string $name)
    {
        return $this->$name = $this->k->$name;
    }

    /**
     * Drop the handles to the kernel and the other services (the instance is gone)
     */
    public function unbind(): void
    {
        $this->buffer = null;
        $this->cache = null;
        $this->checkpoints = null;
        $this->globalFieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->recovery = null;
        $this->rtree = null;
        $this->scope = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        if ($this->ownCaches === true) {
            $this->rt->ownCacheLocks--;
            $this->ownCaches = false;
        }
        $this->k = null;
        $this->rt = null;
    }


    // Rollback scope. The outermost exclusive withLock() call of a database opens one scope; nested
    // exclusive calls on the same database join it. There are no nested scopes: cutting a file back to an
    // earlier size can't drop an earlier outer append and keep a later inner one. Every append to a data or
    // buffer file records the size the file had before the scope's first append to it (a "mark"). When an
    // exception leaves the outermost call, every marked file is cut back to its mark.
    // Work that must not depend on the caller's success (buffer flush, the switch to shards) runs in place only
    // while the scope has no appends yet, committing its own appends step by step (runIndependent);
    // requested later, it is deferred until the scope committed, like compaction, which replaces whole files.
    // A deferred job that fails doesn't fail the operation that committed before it: it is logged and runs
    // again on a later operation.

    public function getLockPath($dbname)
    {
        if (!isset($this->lockPaths[$dbname])) {
            $this->layout->dbHome($dbname);
        }
        return $this->lockPaths[$dbname];
    }

    /**
     * Run $fn while holding the database lock: shared for reads, exclusive for writes.
     *
     * The lock is process-wide and re-entrant. A nested exclusive request upgrades a shared lock.
     *
     * @param string $dbname Database name (already normalized)
     * @param bool $exclusive
     * @param callable $fn
     * @param string $op The operation an exclusive call is (getDurability()['lastOperation'])
     * @return mixed Whatever $fn returns
     */
    public function withLock($dbname, $exclusive, callable $fn, $op = 'write')
    {
        $path = $this->getLockPath($dbname);
        if ($exclusive && $this->multiLock > 0) {
            // A snapshot holds shared locks of several databases: waiting for an exclusive one here could
            // deadlock with another snapshot. withSnapshot() does that work alone first and tries again.
            throw new \RuntimeException("noneDB: database '{$dbname}' needs maintenance before the snapshot", self::SNAPSHOT_RETRY);
        }

        if (isset($this->lockRegistry[$path])) {
            if (!empty($this->lockRegistry[$path]['lost'])) {
                throw new \RuntimeException("noneDB: the lock on database '{$dbname}' was lost (timed out while upgrading)", \noneDB::LOCK_FAILED);
            }
            if ($exclusive && $this->lockRegistry[$path]['mode'] !== LOCK_EX) {
                // flock can't upgrade atomically. On BSD/macOS a failed non-blocking upgrade keeps the shared
                // lock, so two processes upgrading at once would wait for each other until lockTimeout: release
                // first, then wait for the exclusive lock. Another writer may run in between, so the state is
                // read again and whatever it left half-done is recovered.
                $this->flushPendingGlobals($dbname, $path); // while what they describe still holds
                flock($this->lockRegistry[$path]['fp'], LOCK_UN);
                $this->recovery->fault('upgrade:released', ['db' => $dbname]); // @test
                try {
                    if ($this->writerPriority) {
                        $this->acquireGated($this->lockRegistry[$path]['fp'], $path, LOCK_EX, $dbname);
                    } else {
                        $this->acquireFlock($this->lockRegistry[$path]['fp'], LOCK_EX, $dbname);
                    }
                } catch (\Throwable $e) {
                    $this->lockRegistry[$path]['lost'] = true; // never continue reading without a lock
                    throw $e;
                }
                $this->lockRegistry[$path]['mode'] = LOCK_EX;
                $this->loadLockState($dbname, $path);
                $this->prepareDb($dbname, $path);
                if ($this->rt->sessionHook !== null) { // @test
                    ($this->rt->sessionHook)('upgrade', $dbname, $path, null); // @test
                } // @test
            }
            if ($this->ownCaches) {
                return $this->joinSession($dbname, $path, $exclusive, $fn, $op);
            }
            $this->lockRegistry[$path]['depth']++;
            try {
                if ($exclusive && $this->lockRegistry[$path]['scope'] === null) {
                    return $this->scope->runWriteScope($dbname, $path, $fn, $op);
                }
                if ($op === 'read' && ($this->lockRegistry[$path]['epoch'] === null || !empty($this->lockRegistry[$path]['flags']['b']))) {
                    $this->buffer->flushPendingBuffers($dbname); // a read sees what the buffer holds (withReadLock())
                }
                return $fn();
            } finally {
                $this->lockRegistry[$path]['depth']--;
            }
        }

        if ($this->txn !== null && !isset($this->txn['locks'][$path])) {
            // A transaction holds every database it named before its callback runs: this one is none of them
            throw \noneDB\Internal\Core\Transaction::notNamed($dbname);
        }
        // Outermost call. A database this process doesn't know to be present takes the missing-database
        // path (STORAGE_FORMAT.md §3.3): store re-validated, dbDir listed for foreign entries, STORE.LOCK
        // held shared, so no maintenance can run while it is created or answered as missing.
        if (!isset($this->formatRecords[$path]) && !isset($this->storeLocks[$this->dbDir])) {
            $this->store->openStore(false);
            clearstatcache(true, dirname($path) . '/FORMAT');
            if (!is_file(dirname($path) . '/FORMAT')) {
                return $this->withMissingDatabase($dbname, $exclusive, $fn, $op);
            }
        }
        try {
            return $this->lockSession($dbname, $path, $exclusive, $fn, !isset($this->storeLocks[$this->dbDir]), $op);
        } catch (\RuntimeException $e) {
            if ($e->getCode() !== self::DB_GONE && $e->getCode() !== self::DB_ABSENT) {
                throw $e;
            }
            return $this->withMissingDatabase($dbname, $exclusive, $fn, $op);
        }
    }

    /**
     * The missing-database path: under STORE.LOCK (shared) after the store was re-read and dbDir checked
     * for foreign entries. A read of a database without a directory runs $fn without any lock (nothing is
     * created); a write creates the directory and locks it.
     */
    private function withMissingDatabase($dbname, $exclusive, callable $fn, $op)
    {
        $path = $this->getLockPath($dbname);
        return $this->store->withStoreRevalidated($exclusive, function () use ($dbname, $exclusive, $fn, $path, $op) {
            clearstatcache(true, dirname($path));
            if (!is_dir(dirname($path))) {
                if (!$exclusive || !$this->store->storeExists()) {
                    // absent: reads create nothing. What this call keeps of the name (no shards, no indexes) is
                    // checked against no lock state: the name is noted, so that the first session of a database
                    // of that name drops it (loadLockState()). More names than are kept: every first look drops.
                    if ($this->unlockedLooks !== false) {
                        if (count($this->unlockedLooks) >= \noneDB\Internal\Storage\StoreRecord::NAMES_KEPT) {
                            $this->unlockedLooks = false;
                        } else {
                            $this->unlockedLooks[$path] = true;
                        }
                    }
                    return $fn();
                }
                if (!@mkdir(dirname($path), 0750) && !is_dir(dirname($path))) {
                    throw new \RuntimeException("noneDB: cannot create the directory of database '{$dbname}'");
                }
                $this->io->setPermissions(dirname($path), true);
            }
            return $this->lockSession($dbname, $path, $exclusive, $fn, false, $op);
        });
    }

    /**
     * One lock session of a database (outermost withLock call). $recheck: the session didn't come through
     * the missing-database path, so finding the database absent means going there (DB_ABSENT).
     */
    private function lockSession($dbname, $path, $exclusive, callable $fn, $recheck, $op)
    {
        $mode = $exclusive ? LOCK_EX : LOCK_SH;
        $fp = $this->lockFile($path, $mode, $dbname);
        $this->sessionLimit = null;
        $this->sessionNear = null;
        $this->lockRegistry[$path] = [
            'fp' => $fp, 'mode' => $mode, 'depth' => 1, 'dbname' => $dbname,
            'gen' => 0, 'epoch' => null, 'flags' => [], 'bumped' => false, 'pending' => [],
            'scope' => null, 'rolledBack' => false, 'sid' => ++$this->sessionCounter, 'globals' => [], 'wrote' => false,
        ];
        // 14 members, and a write session adds two (state, touched): 16, the size a PHP array holds without growing
        // again. A member more here costs every write session a second table (and a refusal sets its own: refused)

        $ok = false;
        try {
            $this->loadLockState($dbname, $path);
            try {
                $this->prepareDb($dbname, $path);
            } catch (\RuntimeException $e) {
                // restore() is the way out of a damaged database (STORAGE_FORMAT.md §10.3 step 2): what recovery
                // can't resolve is handed to it instead of failing
                if ($op !== 'restore' || $e->getCode() !== \noneDB::FORMAT_DAMAGED) {
                    throw $e;
                }
                if ($this->txnJournal->unsettled($path)) {
                    // A transaction that can't be undone, or one beside a lost state record: no write of this
                    // session moves the generation first (noteWrite()). The state record is written once CURRENT
                    // names the restored generation, and closes the header: until then the database stays stopped.
                    $this->lockRegistry[$path]['bumped'] = true;
                }
            }
            if (isset($this->decodeDue[$path]) && $op !== 'rebuildIndex') {
                // §6.4: loaded by an earlier operation, decoded now (not by one that makes them again)
                $this->checkpoints->decodeDueIndexes($path);
            }
            if ($recheck && !isset($this->formatRecords[$path]) && !$this->layout->dbPresent($dbname)) { // a cached FORMAT: present
                throw new \RuntimeException("noneDB: database '{$dbname}' is absent", self::DB_ABSENT);
            }
            if ($this->rt->sessionHook !== null) { // @test
                ($this->rt->sessionHook)('begin', $dbname, $path, null); // @test
            } // @test
            if ($op === 'read' && ($this->lockRegistry[$path]['epoch'] === null || !empty($this->lockRegistry[$path]['flags']['b']))) {
                $this->buffer->flushPendingBuffers($dbname); // a read sees what the buffer holds (withReadLock())
            }
            $result = $exclusive ? $this->scope->runWriteScope($dbname, $path, $fn, $op) : $fn();
            $ok = true;
            return $result;
        } finally {
            try {
                if ($this->lockRegistry[$path]['mode'] === LOCK_EX) {
                    $this->finishWriteSession($dbname, $path, $ok);
                }
                $this->flushPendingGlobals($dbname, $path, $ok);
            } finally {
                if ($this->rt->sessionHook !== null) { // @test
                    ($this->rt->sessionHook)('end', $dbname, $path, $ok); // @test
                } // @test
                $fp = $this->lockRegistry[$path]['fp'];
                unset($this->lockRegistry[$path]);
                flock($fp, LOCK_UN);
                $this->keepLockHandle($path, $fp);
                // The cache size is looked at only after something new was cached
                if ($this->cacheGrew && empty($this->lockRegistry)) {
                    $this->cacheGrew = false;
                    if ($this->staticCacheEnabled && \noneDB\Internal\Cache\CacheManager::cacheLimitBytes() > 0) {
                        $this->cache->evictCaches();
                    }
                }
            }
        }
    }

    /**
     * End of an exclusive session: write pending spatial indexes, close the journal entries of this
     * session, and make sure the generation moved so other processes drop their caches
     */
    private function finishWriteSession($dbname, $path, $ok)
    {
        if ($ok) {
            if (empty($this->lockRegistry[$path]['rolledBack'])) {
                $this->checkpoints->checkpointTouchedSegments($dbname, $path);
            }
            // After a rollback (of a deferred job) the journal stays: the next lock holder rebuilds
            if (!empty($this->lockRegistry[$path]['flags']['j']) && empty($this->lockRegistry[$path]['rolledBack'])) {
                // Data, indexes and meta of every journaled segment are written
                unset($this->lockRegistry[$path]['flags']['j']);
                $this->saveLockState($path);
            }
        } elseif (empty($this->lockRegistry[$path]['refused']) && empty($this->lockRegistry[$path]['undone'])) {
            // Partial failure: forget in-memory state, the files are the source of truth.
            // A journal entry stays, so the next lock holder rebuilds what may be half-written.
            // (A write that ended before it wrote anything keeps them, and one whose undo finished keeps what the undo
            // left: RollbackScope::rollbackScope().)
            $this->cache->invalidateDbCaches($dbname);
        }
    }

    /**
     * Open (or reuse) a lock file and lock it.
     * A kept handle is only used in the process that opened it (a forked child would share the parent's
     * locks), and any handle is only trusted while the path still names the same file: if the file was
     * deleted or replaced meanwhile, the file the path names now is locked instead.
     * @return resource
     */
    private function lockFile($path, $mode, $dbname)
    {
        $pid = getmypid();
        for ($attempt = 0; ; $attempt++) {
            $kept = $this->keptHandles[$path] ?? null;
            unset($this->keptHandles[$path]);
            if ($kept !== null && $kept['pid'] === $pid) {
                $fp = $kept['fp'];
                try {
                    $this->acquireFlock($fp, $mode, $dbname);
                } catch (\Throwable $e) {
                    fclose($fp);
                    throw $e;
                }
            } else {
                if ($this->writerPriority) {
                    // The kept handles of an instance with writer priority: looked up here, beside the turnstile
                    $kept = $this->lockHandles[$path] ?? null;
                    unset($this->lockHandles[$path]);
                }
                if ($kept !== null && $kept['pid'] === $pid) {
                    $fp = $kept['fp'];
                } else {
                    if ($kept !== null) {
                        @fclose($kept['fp']);
                    }
                    // A database directory that is a link is no database: no link is followed (§3.4)
                    if (is_link(dirname($path))) {
                        throw new \RuntimeException("noneDB: the directory of database '{$dbname}' is a symbolic link, not a database (docs/STORAGE_FORMAT.md §3.4)", \noneDB::UNSUPPORTED_FORMAT);
                    }
                    // "e": close-on-exec. A kept handle must not leak into programs this process starts:
                    // an inherited copy would keep a lock alive after this process died holding it.
                    $created = !is_file($path);
                    $fp = is_dir(dirname($path)) ? @fopen($path, 'c+be') : false;
                    if ($fp !== false && $created) {
                        $this->io->setPermissions($path);
                    }
                    if ($fp === false) {
                        clearstatcache(true, dirname($path));
                        if (!is_dir(dirname($path))) {
                            // The database directory is gone (dropped store, rotated key): the caller takes
                            // the missing-database path, which re-validates the store
                            throw new \RuntimeException("noneDB: database '{$dbname}' has no directory", self::DB_GONE);
                        }
                        throw new \RuntimeException("noneDB: cannot open lock file for database '{$dbname}'", \noneDB::LOCK_FAILED);
                    }
                }
                try {
                    if ($this->writerPriority) {
                        $this->acquireGated($fp, $path, $mode, $dbname);
                    } else {
                        $this->acquireFlock($fp, $mode, $dbname);
                    }
                } catch (\Throwable $e) {
                    fclose($fp);
                    throw $e;
                }
            }
            $own = fstat($fp);
            clearstatcache(true, $path);
            $named = @stat($path);
            if ($named !== false && ($own === false || !$own['ino'] || !$named['ino']
                || ($own['ino'] === $named['ino'] && $own['dev'] === $named['dev']))) {
                return $fp;
            }
            flock($fp, LOCK_UN);
            fclose($fp);
            if ($attempt >= 10) {
                throw new \RuntimeException("noneDB: the lock file of database '{$dbname}' keeps being replaced", \noneDB::LOCK_FAILED);
            }
        }
    }

    /**
     * writerPriority (STORAGE_FORMAT.md §4.2.2): the database's turnstile in $mode, then its LOCK in $mode, then the
     * turnstile released. A waiting writer holds the turnstile exclusively, so no new reader gets the LOCK before it.
     * One deadline for both (lockTimeout; a transaction's: what is left of it).
     * @throws \RuntimeException LOCK_FAILED at the deadline (the turnstile released)
     */
    private function acquireGated($fp, $path, $mode, $dbname)
    {
        $this->metrics['locks']++;
        $until = $this->lockTimeout <= 0 ? INF : min(microtime(true) + $this->lockTimeout, $this->txn['deadline'] ?? INF);
        $gate = $this->turnstile($path, $dbname);
        $this->waitFlock($gate, $mode, $until, $dbname);
        $this->rt->turnstileFlocks++; // @test
        try {
            $this->waitFlock($fp, $mode, $until, $dbname);
        } finally {
            flock($gate, LOCK_UN);
            $this->rt->turnstileFlocks++; // @test
        }
    }

    /**
     * flock until $until (INF: as long as it takes), tried every lockRetryDelay
     * @throws \RuntimeException LOCK_FAILED at $until
     */
    private function waitFlock($fp, $mode, $until, $dbname)
    {
        if (flock($fp, $mode | LOCK_NB)) {
            return;
        }
        $this->metrics['lockWaits']++;
        $start = microtime(true);
        try {
            while (!flock($fp, $mode | LOCK_NB)) {
                if (microtime(true) >= $until) {
                    $this->metrics['lockTimeouts']++;
                    throw new \RuntimeException("noneDB: timed out after {$this->lockTimeout}s waiting for the lock on database '{$dbname}'", \noneDB::LOCK_FAILED);
                }
                usleep($this->lockRetryDelay); // @prod
                $this->rt->sleepFn !== null ? ($this->rt->sleepFn)($this->lockRetryDelay) : usleep($this->lockRetryDelay); // @test
            }
        } finally {
            $this->metrics['lockWaitSeconds'] += microtime(true) - $start;
        }
    }

    /**
     * The turnstile of a database (STORAGE_FORMAT.md §4.2.2): a kept handle while it is this process's and the path
     * still names its file, else the file opened (created on first use, with its directories)
     * @return resource
     */
    private function turnstile($path, $dbname)
    {
        $kept = $this->turnstiles[$path] ?? null;
        $file = dirname($path, 2) . '/.nonedb-maintenance/turnstile/' . basename(dirname($path), '.ndb4');
        if ($kept !== null) {
            $own = fstat($kept['fp']);
            clearstatcache(true, $file);
            $named = @stat($file);
            if ($kept['pid'] === getmypid() && $named !== false && ($own === false || !$own['ino'] || !$named['ino']
                || ($own['ino'] === $named['ino'] && $own['dev'] === $named['dev']))) {
                return $kept['fp'];
            }
            @fclose($kept['fp']);
            unset($this->turnstiles[$path]);
        }
        $fp = $this->openTurnstile($file);
        if ($fp === false) {
            throw new \RuntimeException("noneDB: cannot open the turnstile of database '{$dbname}' ({$file})", \noneDB::LOCK_FAILED);
        }
        $this->turnstiles[$path] = ['fp' => $fp, 'pid' => getmypid()];
        if (count($this->turnstiles) > self::LOCK_HANDLE_LIMIT) {
            reset($this->turnstiles);
            $oldest = key($this->turnstiles);
            @fclose($this->turnstiles[$oldest]['fp']);
            unset($this->turnstiles[$oldest]);
        }
        return $fp;
    }

    /**
     * Open (create on first use) a turnstile file: empty, never written, a file of no database (§4.2.2)
     * @return resource|false
     */
    private function openTurnstile($file)
    {
        if (!is_dir(dirname($file)) && !$this->io->makeDirectory(dirname($file), false)) {
            return false;
        }
        $created = !is_file($file);
        $fp = @fopen($file, 'c+be'); // close-on-exec, as a LOCK handle
        if ($fp !== false && $created) {
            $this->io->setPermissions($file);
        }
        return $fp;
    }

    /**
     * Close the handle this process keeps open for a lock file, if it keeps one: before the file's directory moves
     * (Windows moves no directory with an open file in it)
     */
    public function closeKeptHandle($path)
    {
        if (isset($this->lockHandles[$path])) {
            fclose($this->lockHandles[$path]['fp']);
            unset($this->lockHandles[$path]);
        }
    }

    /**
     * Keep an unlocked lock file handle open for the next operation (the oldest is closed past the limit)
     */
    private function keepLockHandle($path, $fp)
    {
        $this->lockHandles[$path] = ['fp' => $fp, 'pid' => getmypid()];
        if (count($this->lockHandles) > self::LOCK_HANDLE_LIMIT) {
            reset($this->lockHandles);
            $oldest = key($this->lockHandles);
            @fclose($this->lockHandles[$oldest]['fp']);
            unset($this->lockHandles[$oldest]);
        }
    }

    /**
     * Parse a state record by the grammar of STORAGE_FORMAT.md §4.2: [state, flags, damaged]. An empty
     * record is a new one (state ''); anything that doesn't match the grammar is damaged and read as J.
     */
    private static function parseLockState($raw)
    {
        $tokens = explode(' ', trim($raw, " \0"));
        $state = (string)array_shift($tokens); // "{generation}:{epoch}"
        $flags = [];
        $damaged = false;
        if ($state === '') {
            $tokens = []; // a new record: written with an epoch by the next exclusive session
        } elseif (preg_match('/^[0-9]{1,18}:[0-9a-f]{8}$/', $state) !== 1) {
            $damaged = true;
        }
        foreach ($tokens as $token) {
            if ($token === 'b' || $token === 'c' || $token === 'd' || $token === 'm') {
                $flags[$token] = true;
            } elseif ($token === 'J') {
                $flags['j']['*'] = true;
            } elseif (strncmp($token, 'j=', 2) === 0 && preg_match('/^j=(main|s[0-9]{1,9})(,(main|s[0-9]{1,9}))*$/', $token) === 1) {
                foreach (explode(',', substr($token, 2)) as $segment) {
                    $flags['j'][$segment] = true;
                }
            } elseif (preg_match('/^g=([0-9]{1,9})>([0-9]{1,9})$/', $token, $m) === 1) {
                $flags['g'] = [(int)$m[1], (int)$m[2]];
            } else {
                $damaged = true;
            }
        }
        if ($damaged) {
            // Not a record of this format: everything it could have said is recovered from the data (J);
            // a generation that isn't CURRENT is never removed on this path (STORAGE_FORMAT.md §4.2)
            $state = 'damaged';
            $flags = ['j' => ['*' => true], 'damaged' => true];
        }
        return [$state, $flags, $damaged];
    }

    /**
     * Read the state record (caller holds the lock). If another process wrote the database since this
     * process last looked, all cached state of the database is dropped.
     */
    private function loadLockState($dbname, $path)
    {
        $fp = $this->lockRegistry[$path]['fp'];
        fseek($fp, 0);
        $raw = (string)fread($fp, self::LOCK_STATE_SIZE);
        // The last record parsed per lock file: an unchanged record (the usual case) is not parsed again
        $parsed = $this->parsedLockStates[$path] ?? null;
        if ($parsed !== null && $parsed[0] === $raw) {
            [, $state, $flags, $damaged] = $parsed;
        } else {
            [$state, $flags, $damaged] = self::parseLockState($raw);
            if ($parsed === null && count($this->parsedLockStates) >= 4096) {
                $this->parsedLockStates = [];
            }
            $this->parsedLockStates[$path] = [$raw, $state, $flags, $damaged];
        }
        // The caches were checked against this exact state: nothing to do (the usual case, one comparison;
        // the epoch is parsed when needed: false = the valid one of the state)
        $seen = $this->generations[$path] ?? null;
        $epoch = false;
        if ($seen !== $state) {
            $colon = strpos($state, ':');
            $epoch = $colon === false ? null : substr($state, $colon + 1);
            $seenEpoch = $seen === null || strpos($seen, ':') === false ? null : substr($seen, strpos($seen, ':') + 1);
            if ($seen === null || $epoch === null || $seenEpoch !== $epoch) {
                // A database the process looks at for the first time has nothing in its caches: nothing is searched
                // (the search reads every key the process keeps, of every database). A name it asked while there
                // was no database is not such a first time (withMissingDatabase() noted it). An instance with
                // caches of its own searches: what the process keeps by path beside them may be another instance's.
                if ($this->ownCaches === true || array_key_exists($path, $this->generations) || $this->unlockedLooks === false || isset($this->unlockedLooks[$path])) {
                    $this->cache->invalidateDbCaches($dbname);
                    if ($this->unlockedLooks !== false) {
                        unset($this->unlockedLooks[$path]);
                    }
                }
                $this->layout->forgetDatabaseLayout($dbname);
                // Another process replaced files or ran maintenance: the store is read again (§3.3)
                unset($this->storeState[$this->dbDir]);
                if ($seen !== null && $this->maintenanceDepth === 0) {
                    $this->checkStoreAfterEpochChange();
                }
            } else {
                $this->cache->refreshDbCaches($dbname); // same epoch, another generation: the files only grew
            }
            $this->generations[$path] = $epoch === null ? null : $state;
        }
        $this->lockRegistry[$path]['gen'] = $damaged ? 0 : (int)$state;
        $this->lockRegistry[$path]['state'] = $state;
        $this->lockRegistry[$path]['epoch'] = $epoch;
        $this->lockRegistry[$path]['flags'] = $flags;
        if ($this->durable) {
            // Durable mode: flags read from the record are synced again with this session's first record
            // (another process may have written them unsynced); the epoch protects nothing of this session
            $current = $this->registryEpoch($path);
            $this->lockRegistry[$path]['synced'] = $current === null ? [] : ['e' . $current => true];
        }
    }

    /**
     * An instance enters a lock session that is open, in a process where not every instance shares its caches (one
     * with caches of its own lives: disableStaticCache()). Another instance of the process may have opened the
     * session (a transaction() callback, code of the application that runs inside one), or written inside it. The
     * state record is no version of that: it moves with a session's first write only. So:
     *
     *  - At the entry, what loadLockState() does for the instance that opens a session is done for this one when it
     *    was checked against another state: another epoch (or a record without one) drops what it holds, the same
     *    epoch keeps what only grew (it is compared with the files when it is used).
     *  - While it runs, the session's `wrote` says what this call wrote: every write to a file of the database notes
     *    it (noteWrite(): data, buffer, rules, index lists, shards.json, replaced files) and so does every write of the
     *    state record (saveLockState(): a new epoch too). The session's is put back when the call leaves (a scope
     *    reads it at its end only, and a scope this call opens sets it itself).
     *  - When it leaves and other caches of the process hold the database, a call that wrote is told to them at once,
     *    as a write of another process is: a new epoch drops what they hold, the same epoch keeps what only grew; and
     *    the state they and this instance were checked against is marked (`~`): believed by none of their next entries
     *    and sessions, since an operation on its way may write after the call has left, and nothing tells. (This
     *    instance's only once the session's state record has moved, its `bumped`: before that, the session's first
     *    write moves it, and that tells.)
     *  - An undo of a journaled write cuts back what every instance may hold (dropElsewhere(), called by RollbackScope).
     *
     * (An instance alone with caches of its own, the only holder of the database, compares and tells nothing.)
     */
    private function joinSession($dbname, $path, $exclusive, callable $fn, $op)
    {
        $state = $this->lockRegistry[$path]['state'];
        $seen = $this->generations[$path] ?? null;
        if ($seen !== $state) {
            // ":epoch" of each, false without one
            if (strstr((string)$seen, ':') !== strstr($state, ':')) {
                $this->cache->invalidateDbCaches($dbname);
                $this->layout->forgetDatabaseLayout($dbname);
            } else {
                $this->cache->refreshDbCaches($dbname);
            }
            $this->generations[$path] = $state;
        }
        $wrote = $this->lockRegistry[$path]['wrote'];
        $this->lockRegistry[$path]['wrote'] = false;
        $this->lockRegistry[$path]['depth']++;
        try {
            if ($exclusive && $this->lockRegistry[$path]['scope'] === null) {
                return $this->scope->runWriteScope($dbname, $path, $fn, $op);
            }
            if ($op === 'read' && ($this->lockRegistry[$path]['epoch'] === null || !empty($this->lockRegistry[$path]['flags']['b']))) {
                $this->buffer->flushPendingBuffers($dbname); // a read sees what the buffer holds (withReadLock())
            }
            return $fn();
        } finally {
            $this->lockRegistry[$path]['depth']--;
            $did = $this->lockRegistry[$path]['wrote'];
            // What the call wrote is the session's too: its scope undoes it, and its operation reports it
            $this->lockRegistry[$path]['wrote'] = $wrote || $did;
            $others = $this->otherHolders($path);
            if ($others !== []) {
                $now = $this->lockRegistry[$path]['state'];
                if ($did) {
                    $epoch = strstr($now, ':') !== strstr($state, ':');
                    foreach ($others as $kernel) {
                        if ($epoch) {
                            $kernel->cache->invalidateDbCaches($dbname);
                            $kernel->layout->forgetDatabaseLayout($dbname);
                        } else {
                            $kernel->cache->refreshDbCaches($dbname);
                        }
                        if (($kernel->generations[$path] ?? null) === $now) {
                            $kernel->generations[$path] = '~' . $now;
                        }
                    }
                }
                // Only once the session's state record has moved: until then its first write moves it, and so every
                // next entry and session compares (a call that wrote nothing in a session that wrote nothing keeps all)
                if ($this->lockRegistry[$path]['bumped'] && ($this->generations[$path] ?? null) === $now) {
                    $this->generations[$path] = '~' . $now;
                }
            }
        }
    }

    /**
     * The kernels of the other caches of the process that hold something of a database (a state they were checked
     * against): every instance with caches of its own, and one of the instances that share the process's caches
     * @return \noneDB\Internal\Core\Kernel[]
     */
    private function otherHolders($path): array
    {
        $holders = [];
        $shared = $this->ownCaches !== true; // this instance's caches are the shared ones
        foreach (\noneDB\Internal\Core\Kernel::$instances as $kernel) {
            if ($kernel !== $this->k && array_key_exists($path, $kernel->generations) && (empty($kernel->linked) || !$shared)) {
                $holders[] = $kernel;
                $shared = $shared || !empty($kernel->linked);
            }
        }
        return $holders;
    }

    /**
     * An undo of this instance cut lines of a database back: no other instance of the process goes on with what it
     * holds of the database (RollbackScope; nothing to do while every instance shares its caches)
     */
    public function dropElsewhere($dbname, $path): void
    {
        if (!$this->ownCaches) {
            return;
        }
        foreach ($this->otherHolders($path) as $kernel) {
            $kernel->cache->invalidateDbCaches($dbname);
            $kernel->layout->forgetDatabaseLayout($dbname);
        }
    }

    /**
     * A database's epoch changed under its lock: re-read the store (read only; no repair, which would
     * take STORE.LOCK after a database lock) and re-check the key and the maintenance journal
     */
    private function checkStoreAfterEpochChange()
    {
        $this->store->checkMaintenanceJournal();
        [, $copy1] = $this->store->readStoreCopy('STORE');
        [, $copy2] = $this->store->readStoreCopy('STORE.2');
        $record = $copy1 ?? $copy2;
        if ($record === null || ($copy1 !== null && $copy2 !== null && $copy1 !== $copy2)) {
            throw new \RuntimeException("noneDB: the store record in {$this->dbDir} is damaged", \noneDB::FORMAT_DAMAGED);
        }
        if (!in_array($this->store->keyCheck(), $record['keys'], true)) {
            throw new \RuntimeException("noneDB: the configured secretKey is not registered for the store in {$this->dbDir}", \noneDB::KEY_NOT_REGISTERED);
        }
        $this->storeState[$this->dbDir][$this->store->keyCheck()] = true;
    }

    /**
     * Write the state record of a database held exclusively. $bump: a file is about to be written, so the
     * generation moves (once per session; noteWrite()): even a writer that dies half-way makes other
     * processes check their caches. A record without epoch gets one.
     * Durable mode (DURABILITY.md §3): a flag or an epoch that protects the change that follows is synced
     * before the record returns (clearing one needs no sync); $sync forces a sync.
     * @param string $tail Bytes of the transaction area (§4.2.1) that go out with the record in the same write:
     *                     the header, the header and the first line, or a header of spaces
     * @throws \RuntimeException DURABILITY_FAILED when that sync fails
     */
    public function saveLockState($path, $bump = false, $sync = false, $tail = '')
    {
        if ($bump && !$this->lockRegistry[$path]['bumped']) {
            $this->lockRegistry[$path]['gen']++;
            $this->lockRegistry[$path]['bumped'] = true;
        }
        $this->lockRegistry[$path]['wrote'] = true;
        $epoch = $this->registryEpoch($path);
        if ($epoch === null) {
            $epoch = $this->lockRegistry[$path]['epoch'] = bin2hex(random_bytes(4));
        }
        $gen = max(1, (int)$this->lockRegistry[$path]['gen']);
        $this->lockRegistry[$path]['gen'] = $gen;
        $state = $gen . ':' . $epoch;
        $this->generations[$path] = $state;
        $this->lockRegistry[$path]['state'] = $state;
        $flags = $this->lockRegistry[$path]['flags'];
        unset($this->lockRegistry[$path]['flags']['damaged']);
        foreach (['b', 'c', 'd', 'm'] as $flag) {
            if (!empty($flags[$flag])) {
                $state .= ' ' . $flag;
            }
        }
        if (!empty($flags['g'])) {
            $state .= ' g=' . $flags['g'][0] . '>' . $flags['g'][1];
        }
        if (!empty($flags['j'])) {
            $segments = ' j=' . implode(',', array_keys($flags['j']));
            $state .= (isset($flags['j']['*']) || strlen($state . $segments) > self::LOCK_STATE_SIZE) ? ' J' : $segments;
        }
        $fp = $this->lockRegistry[$path]['fp'];
        $raw = str_pad($state, self::LOCK_STATE_SIZE);
        fseek($fp, 0);
        $written = fwrite($fp, $raw . $tail); // @prod
        $written = $this->rt->writeFn !== null ? ($this->rt->writeFn)($fp, $raw . $tail, $path) : fwrite($fp, $raw . $tail); // @test
        if ($written !== self::LOCK_STATE_SIZE + strlen($tail) || !fflush($fp)) {
            unset($this->parsedLockStates[$path]);
            throw new \RuntimeException("noneDB: cannot write the lock file of database '" . $this->lockRegistry[$path]['dbname'] . "'");
        }
        // The next session of this process reads this record: parsed already (what parseLockState() would
        // return; "J" alone stands for all segments, so such a record is parsed again)
        if (strpos($state, ' J') === false) {
            unset($flags['damaged']);
            $this->parsedLockStates[$path] = [$raw, $gen . ':' . $epoch, $flags, false];
        } else {
            unset($this->parsedLockStates[$path]);
        }
        if ($this->durable) {
            // What this record protects: its epoch and flags; what is durable already needs no new sync
            $tokens = ['e' . $epoch => true];
            foreach (explode(' ', $state) as $i => $token) {
                if ($i > 0) {
                    $tokens[$token] = true;
                }
            }
            $synced = $this->lockRegistry[$path]['synced'] ?? [];
            if (!$sync) {
                foreach ($tokens as $token => $unused) {
                    if (!isset($synced[$token]) && !($token[0] === 'j' && isset($synced['J']))) {
                        $sync = true;
                        break;
                    }
                }
            }
            if ($sync) {
                if (!$this->sync->trySync($fp, $path)) {
                    throw $this->sync->failure('file', $path, false);
                }
                $this->lockRegistry[$path]['synced'] = $tokens;
            }
        }
    }

    /**
     * Write bytes into the transaction area of a database held exclusively (a journal line, §4.2.1); durable mode
     * syncs them before the write they stand for begins
     * @throws \RuntimeException DURABILITY_FAILED when that sync fails
     */
    public function writeLockArea($path, $offset, $bytes)
    {
        $fp = $this->lockRegistry[$path]['fp'];
        fseek($fp, $offset);
        $written = fwrite($fp, $bytes); // @prod
        $written = $this->rt->writeFn !== null ? ($this->rt->writeFn)($fp, $bytes, $path) : fwrite($fp, $bytes); // @test
        if ($written !== strlen($bytes) || !fflush($fp)) {
            throw new \RuntimeException("noneDB: cannot write the lock file of database '" . $this->lockRegistry[$path]['dbname'] . "'");
        }
        $this->sync->requireSync($fp, $path);
    }

    /**
     * Durable mode: sync the lock file of a database held exclusively after the write that committed a transaction
     * (the record without "m": the mark is not durable any more, whatever becomes of this sync)
     * @throws \RuntimeException OUTCOME_UNKNOWN when the sync fails
     */
    public function syncLockState($path)
    {
        unset($this->lockRegistry[$path]['synced']['m']);
        if (!$this->sync->trySync($this->lockRegistry[$path]['fp'], $path)) {
            throw $this->sync->failure('file', $path, true);
        }
    }

    /**
     * Change the state flag 'b' (write buffer may hold records); caller holds the exclusive lock
     */
    public function setBufferFlag($dbname, $on)
    {
        $path = $this->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]) || !empty($this->lockRegistry[$path]['flags']['b']) === $on) {
            return;
        }
        if ($on) {
            $this->lockRegistry[$path]['flags']['b'] = true;
        } else {
            unset($this->lockRegistry[$path]['flags']['b']);
        }
        $this->saveLockState($path);
    }

    /**
     * After taking the lock: maintenance, an interrupted generation switch, creation or drop, a damaged
     * directory and a crashed writer's journal are handled before any data is returned (STORAGE_FORMAT.md
     * §4.2, §5.2, §8.3). The usual case (a present database, no flag but b) costs one isset.
     */
    private function prepareDb($dbname, $path)
    {
        $flags = $this->lockRegistry[$path]['flags'];
        if (!empty($flags['m']) && $this->maintenanceDepth === 0) {
            if (!$this->pendingTransaction($dbname, $path)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' is under maintenance", \noneDB::MAINTENANCE_IN_PROGRESS);
            }
            $flags = $this->lockRegistry[$path]['flags']; // undone or completed (a read-only check: as it was)
        }
        $quiet = empty($flags['g']) && empty($flags['c']) && empty($flags['d']) && empty($flags['j'])
            && $this->lockRegistry[$path]['epoch'] !== null;
        if ($quiet && isset($this->formatRecords[$path])) {
            return;
        }
        if ($this->lockRegistry[$path]['epoch'] === null && $this->txnJournal->headerOf($path) !== null && $this->layout->restoreTargetState($dbname) !== 'absent') {
            // A new or damaged state record over an open transaction (§4.2.1): nothing says whether it was undone.
            // (An absent database has none, §7.4 step 0: its new record is written with a header of spaces, below.)
            throw new \RuntimeException("noneDB: database '{$dbname}' is damaged: its state record is lost and a transaction is open (docs/STORAGE_FORMAT.md §7.4)", \noneDB::FORMAT_DAMAGED);
        }
        if ($this->noWrites > 0) {
            // checkIntegrity(), explain(): nothing is recovered or written; a state that can't be read is reported
            if (!empty($flags['g'])) {
                throw new \RuntimeException("noneDB: database '{$dbname}' has an interrupted generation switch (recovered by the next write)", \noneDB::FORMAT_DAMAGED);
            }
            $this->layout->resolveDatabaseState($dbname, $path);
            return;
        }
        if ($quiet) {
            $this->layout->resolveDatabaseState($dbname, $path);
            return;
        }
        $this->withLock($dbname, true, function () use ($dbname, $path) {
            // Re-read under the exclusive lock: another process may have done it meanwhile
            if (!empty($this->lockRegistry[$path]['flags']['g'])) {
                $this->layout->recoverGenerationSwitch($dbname, $path);
            }
            $this->layout->resolveDatabaseState($dbname, $path);
            if ($this->lockRegistry[$path]['epoch'] === null) {
                // A new lock record: whatever the lost one said is recovered from the data
                if ($this->layout->dbPresent($dbname)) {
                    $this->lockRegistry[$path]['flags']['j']['*'] = true;
                    // ... and from the write buffer: the records in its files were acknowledged, and nothing but
                    // "b" has a session flush them (STORAGE_FORMAT.md §4.2)
                    if ($this->layout->bufferHoldsFile($this->layout->genDir($dbname))) {
                        $this->lockRegistry[$path]['flags']['b'] = true;
                    }
                }
                $this->saveLockState($path, false, true, $this->txnJournal->headerOf($path) === null ? '' : \noneDB\Internal\Recovery\TxnJournal::closedHeader());
                // 1:{new epoch} (§4.2): no cache can match a new epoch, so this session's writes need no
                // further generation
                $this->lockRegistry[$path]['bumped'] = true;
            }
            if (!empty($this->lockRegistry[$path]['flags']['j']) && $this->layout->dbPresent($dbname)) {
                $this->recovery->recoverPendingIndexes($dbname, $path);
            } elseif (!empty($this->lockRegistry[$path]['flags']['j'])) {
                unset($this->lockRegistry[$path]['flags']['j']);
                $this->saveLockState($path);
            }
        }, 'recovery');
    }

    /**
     * "m" in the state record of a database this process is not maintaining: true when it marks a pending
     * transaction (the header of the transaction area is open and has the record's epoch, §4.2.1), which is undone
     * or completed here, under the exclusive lock, before anything else; a read-only check (checkIntegrity(),
     * explain(), getMetrics()) leaves it and reports it. False: maintenance.
     */
    private function pendingTransaction($dbname, $path)
    {
        $state = $this->txnJournal->state($path);
        if ($state === null || $state['state'] !== 'pending') {
            return false;
        }
        if ($this->noWrites === 0) {
            $this->withLock($dbname, true, function () use ($dbname, $path) {
                $this->txnJournal->recover($dbname, $path); // it looks again: another process may have done it
            }, 'recovery');
        }
        return true;
    }

    /**
     * Called before a segment's data changes. The journal is needed only for shard meta counters (sharded)
     * and switches to shards ($always): field and spatial indexes follow the data by themselves.
     * @param bool $reserving The caller writes counters of the shard before its first append to the shard's file (an
     *                        insert reserves its keys in shards.json first)
     */
    public function markIndexesPending($dbname, $shardId, $always = false, $reserving = false)
    {
        $path = $this->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path])) {
            return;
        }
        if (!$always && $shardId === null) {
            return;
        }
        if (!$always && isset($this->lockRegistry[$path]['scope']['journal']) && !$this->lockRegistry[$path]['scope']['independent']
            && (!$reserving || $this->scope->noteSegment($dbname, $shardId))) {
            // A journaled write (bulkWrite(), a transaction): the line of the shard's file in its journal stands for
            // the flag, and its recovery counts the shard again (STORAGE_FORMAT.md §7.4). The line is written before
            // the first append to the file; where counters are written before that, it has been written just now.
            return;
        }
        $segment = \noneDB\Internal\Storage\Layout::segmentName($shardId);
        if (isset($this->lockRegistry[$path]['pending'][$segment])) {
            return;
        }
        $this->lockRegistry[$path]['pending'][$segment] = true;
        $this->lockRegistry[$path]['flags']['j'][$segment] = true;
        $this->saveLockState($path, true); // the data write follows
    }

    /**
     * A refused write is undone completely (RollbackScope::rollbackScope()): the shards it had noted before it
     * changed their data need no recovery. (The session ends with the refusal; what it remembers of having noted
     * them, `pending`, ends with it.)
     */
    public function closePendingIndexes($path)
    {
        unset($this->lockRegistry[$path]['flags']['j']);
        $this->saveLockState($path);
    }

    /**
     * flock with timeout (lockTimeout seconds; 0 waits forever)
     * @throws \RuntimeException on timeout
     */
    public function acquireFlock($fp, $mode, $dbname)
    {
        $this->metrics['locks']++;
        if (flock($fp, $mode | LOCK_NB)) {
            return;
        }
        // Held by another process: wait, up to lockTimeout (0: as long as it takes)
        $this->metrics['lockWaits']++;
        $start = microtime(true);
        try {
            if ($this->lockTimeout <= 0) {
                if (!flock($fp, $mode)) {
                    throw new \RuntimeException("noneDB: could not lock database '{$dbname}'", \noneDB::LOCK_FAILED);
                }
                return;
            }
            // A transaction has one lockTimeout for all its locks together: what is left of it
            $until = min($start + $this->lockTimeout, $this->txn['deadline'] ?? INF);
            while (!flock($fp, $mode | LOCK_NB)) {
                if (microtime(true) >= $until) {
                    $this->metrics['lockTimeouts']++;
                    throw new \RuntimeException("noneDB: timed out after {$this->lockTimeout}s waiting for the lock on database '{$dbname}'", \noneDB::LOCK_FAILED);
                }
                usleep($this->lockRetryDelay); // @prod
                $this->rt->sleepFn !== null ? ($this->rt->sleepFn)($this->lockRetryDelay) : usleep($this->lockRetryDelay); // @test
            }
        } finally {
            $this->metrics['lockWaitSeconds'] += microtime(true) - $start;
        }
    }

    /**
     * What $read() reads of a lock file that another process may hold exclusively (on Windows no other handle reads it
     * then): read again after lockRetryDelay while it can't be (false), as a lock is waited for, up to lockTimeout, and
     * 5 s when that is 0: the caller holds a lock of its own, which the holder may wait for. LOCK_FAILED when it never
     * could be read.
     */
    public function readWhileHeld(callable $read, string $what)
    {
        $until = microtime(true) + ($this->lockTimeout > 0 ? $this->lockTimeout : 5.0);
        while (($value = $read()) === false) {
            if (microtime(true) >= $until) {
                $this->metrics['lockTimeouts']++;
                throw new \RuntimeException("noneDB: timed out reading {$what}: another process holds it, or it can't be read", \noneDB::LOCK_FAILED);
            }
            usleep($this->lockRetryDelay); // @prod
            $this->rt->sleepFn !== null ? ($this->rt->sleepFn)($this->lockRetryDelay) : usleep($this->lockRetryDelay); // @test
        }
        return $value;
    }

    /**
     * A file is about to be written: the first write of an exclusive session bumps the generation of the
     * database the file belongs to (see saveLockState). A database file written without its database's
     * exclusive lock is a bug: LogicException. Files of no database (dbDir housekeeping) pass.
     * @param bool $append The caller is FileIO::appendToFile() with a database: the scope's mark follows at once.
     *                     When that mark begins the journal of a journaled write, the Begin write carries the
     *                     generation (TxnJournal::noteFile()): one write to the lock file, not two.
     * @throws \LogicException
     */
    public function noteWrite($file, $append = false)
    {
        $file = (string)$file;
        unset($this->dataSizes[$file]); // a size cached for global index checks
        $owner = null;
        foreach ($this->lockRegistry as $path => $entry) {
            // Files of a database are inside its directory: the lock path without "LOCK"
            $prefix = substr($path, 0, -4);
            if (strncmp($file, $prefix, strlen($prefix)) === 0) {
                $owner = $path;
                break;
            }
        }
        if ($owner !== null) {
            if (substr($file, -6) === '.jsonl' && strpos($file, '/segments/') !== false) {
                // A data file: global index lookups check its shard's newer lines (globalCheckShards)
                $writes = &$this->segWrites[$owner];
                $writes['seq'] = ($writes['seq'] ?? 0) + 1;
                $writes['paths'][$file] = $writes['seq'];
                unset($writes);
            }
            if ($this->lockRegistry[$owner]['mode'] !== LOCK_EX) {
                throw new \LogicException("noneDB: write to " . basename($file) . " under a shared lock of database '" . $this->lockRegistry[$owner]['dbname'] . "'");
            }
            $this->lockRegistry[$owner]['wrote'] = true;
            // (a journal that is open has moved the generation: only the Begin write is ever waited for here)
            if (!$this->lockRegistry[$owner]['bumped']
                && !($append && isset($this->lockRegistry[$owner]['scope']['journal']) && !$this->lockRegistry[$owner]['scope']['independent'])) {
                $this->saveLockState($owner, true);
            }
        } elseif (preg_match('#/[0-9a-f]{32}\.ndb4/#', $file) === 1) {
            throw new \LogicException("noneDB: write to " . basename($file) . " without the lock of its database");
        }
    }

    /**
     * Epoch of a locked database's state record (null: none or invalid)
     */
    public function registryEpoch($path)
    {
        $epoch = $this->lockRegistry[$path]['epoch'] ?? null;
        if ($epoch === false) {
            $state = $this->lockRegistry[$path]['state'];
            $epoch = substr($state, strpos($state, ':') + 1); // a state with a valid epoch (see loadLockState)
            $this->lockRegistry[$path]['epoch'] = $epoch;
        }
        return $epoch;
    }

    /**
     * A data file of the database is about to be replaced or removed (compaction, the switch to shards, drop): new
     * epoch, so every other process drops all its caches of the database (caller holds the exclusive lock)
     */
    /**
     * Global field and spatial index files changed in memory during this lock session (a checkpoint per
     * shard updates them): written once here, at the end of the session, at an epoch change or before the
     * lock is upgraded, instead of once per shard (O(shards²) for an operation that checkpoints every
     * shard). Not written when the session failed or the epoch changed since: a missing entry only means
     * the shard is never skipped.
     */
    private function flushPendingGlobals($dbname, $path, $ok = true)
    {
        $pending = $this->lockRegistry[$path]['globals'] ?? [];
        if (empty($pending)) {
            return;
        }
        $this->lockRegistry[$path]['globals'] = [];
        $epoch = $this->registryEpoch($path);
        foreach ($pending as $file => [$kind, $field, $deferredAt]) {
            $global = $kind === 'gfx' ? ($this->fieldIndexCache[$file] ?? null) : ($this->globalSpatialIndexCache[$file] ?? null);
            if (!$ok || !empty($this->lockRegistry[$path]['rolledBack']) || $deferredAt !== $epoch || $global === null) {
                unset($this->fieldIndexCache[$file], $this->globalSpatialIndexCache[$file]);
                continue;
            }
            try {
                if ($kind === 'gfx') {
                    $this->globalFieldIndex->writeGlobalFieldIndex($dbname, $field, $global);
                } else {
                    $this->rtree->writeGlobalSpatialIndex($dbname, $field, $global);
                }
            } catch (\Throwable $e) {
                unset($this->fieldIndexCache[$file], $this->globalSpatialIndexCache[$file]);
                if ($e->getCode() === \noneDB::LOCK_FAILED) {
                    throw $e;
                }
                // never needed for correctness: a shard without a fitting entry is never skipped
            }
        }
    }

    public function bumpEpoch($dbname)
    {
        $path = $this->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]) || $this->lockRegistry[$path]['mode'] !== LOCK_EX) {
            throw new \LogicException("noneDB: new epoch of database '{$dbname}' without its exclusive lock");
        }
        $this->flushPendingGlobals($dbname, $path); // under the epoch their entries belong to
        // "m" beside an open header of the record's epoch is a pending transaction (STORAGE_FORMAT.md §4.2.1): the one
        // this write has open, one its undo is taking back, one the recovery of this session found. Its header goes
        // out with the new epoch, in the same write: "m" with a header of another epoch would be maintenance, and
        // stay so when the process dies before the End write
        $header = empty($this->lockRegistry[$path]['flags']['m']) ? null : $this->txnJournal->headerOf($path);
        $pending = $header !== null && $header['epoch'] === $this->registryEpoch($path);
        $epoch = $this->lockRegistry[$path]['epoch'] = bin2hex(random_bytes(4));
        $this->saveLockState($path, true, false, $pending ? \noneDB\Internal\Recovery\TxnJournal::headerBytes($header['id'], $epoch, $header['generation']) : '');
        unset($this->globalSkip[$path], $this->segWrites[$path]);
        // What this process remembers of the data files no longer holds for the one being replaced: its epoch (the
        // only thing that tells an entry of the old file from the new one, which may be as long and end in the same
        // bytes; the checkpoint that would bring the new epoch may fail to be written), the checks made under it,
        // its parsed lines. Not the sizes: noteWrite() drops the size of every file as it is written.
        $prefix = $this->layout->dbHome($dbname);
        foreach ([&$this->dataEpochs, &$this->secondaryChecked, &$this->tailCache] as &$cache) {
            foreach (array_keys($cache) as $key) {
                if (strncmp((string)$key, $prefix, strlen($prefix)) === 0) {
                    unset($cache[$key]);
                }
            }
        }
        unset($cache);
    }

    /**
     * Run a read operation: shared lock while the database exists, no lock (and no files created)
     * when it doesn't (withLock's missing-database path). Buffered records are flushed first.
     */
    public function withReadLock($dbname, callable $fn)
    {
        return $this->withLock($dbname, false, $fn, 'read');
    }

    /**
     * Inside a lock session of the database: true when its write buffer may hold records. The state record says so
     * (flag b: set before a buffer gets records, cleared after they are flushed; the session that replaces a lost
     * record sets it from the buffer's files, prepareDb()). A record that is still new or damaged here belongs to a
     * session that writes nothing (checkIntegrity()): it says nothing, and the buffer looks at its files. False
     * without a session. A caller inside a session asks this before it asks the buffer: the usual operation then
     * never touches the buffer service.
     */
    public function bufferFlagged($dbname)
    {
        $entry = $this->lockRegistry[$this->lockPaths[$dbname] ?? ''] ?? null;
        return $entry !== null && ($entry['epoch'] === null || !empty($entry['flags']['b']));
    }
    // ==========================================
    // DATABASE LOCKING AND STATE
    // ==========================================
    //
    // Every database has a lock file {locator}.ndb4/LOCK. Besides being the flock target it holds a small
    // state record (docs/STORAGE_FORMAT.md §4.2). It is read on every lock acquisition anyway, so the
    // checks below cost no extra I/O:
    //
    //   "{generation}:{epoch}[ b][ c][ d][ m][ g=N>X][ j=main,s0,s3 | J]"   space padded to LOCK_STATE_SIZE bytes
    //
    //   generation  bumped by the first file write of a write session (sessions that write nothing keep
    //               it). A value other than the one this process last saw means another process changed
    //               the database: its caches are checked again (key indexes: only the new data).
    //   epoch       8 hex digits, new before a file a process may have cached is replaced or removed
    //               (compaction, generation switch, drop, maintenance) and for a new lock record: another
    //               epoch drops every cache of the database and makes the process read the store again.
    //   b           the write buffer may hold records; they are flushed before the next read or write.
    //   c / d       creation / drop in progress (completed or undone by the next exclusive session).
    //   m           maintenance in progress: MAINTENANCE_IN_PROGRESS.
    //   g=N>X       generation switch from N to X in progress: recovered before any data is returned.
    //   j=... / J   journal: shard counters of these segments (J: all) may lag behind the data because a
    //               writer died; the next lock holder recounts them. Key, field and spatial indexes need
    //               none: they replay the data after their checkpoint.
    //
    // The record is overwritten in place with a fixed size (one small write: no truncate, no rename).
    // Lock files are never deleted (dropDB keeps them), and their handles stay open between operations.

    public const LOCK_STATE_SIZE = 128;
    public const LOCK_HANDLE_LIMIT = 64;
    /** Exception code (internal): an exclusive lock was needed while a snapshot holds several shared ones */
    public const SNAPSHOT_RETRY = 3303;
    public const DB_GONE = 3399;      // internal: the database directory vanished under a kept path
    public const DB_ABSENT = 3398;    // internal: found absent without the missing-database path
}
