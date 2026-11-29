<?php

// The rollback scope of a write session: marks, rollback, independent jobs (docs/DURABILITY.md)

namespace noneDB\Internal\Recovery;

use function array_keys, basename, clearstatcache, dirname, fclose, file_exists, fopen, fread, fseek, fstat, ftruncate, strlen, strncmp, strpos, substr;

/**
 * @internal
 */
final class RollbackScope
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $durable;
    private $faultHook; // @test
    private $lockRegistry;
    private $noWrites;
    private $txn;
    private $pendingRecoveryEvents;
    private $cache;
    private $checkpoints;
    private $io;
    private $locks;
    private $recovery; // @test
    private $recoveryLog;
    private $segments;
    private $shardMeta;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->io, $this->locks, $this->recoveryLog, $this->segments, $this->shardMeta, $this->sync, $this->txnJournal);
        unset($this->recovery); // @test
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $rt = $this->rt;
        $this->durable = &$this->k->durable;
        $this->faultHook = &$rt->faultHook; // @test
        $this->lockRegistry = &$rt->lockRegistry;
        $this->noWrites = &$rt->noWrites;
        $this->txn = &$rt->txn;
        $this->pendingRecoveryEvents = &$rt->pendingRecoveryEvents;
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
        $this->cache = null;
        $this->checkpoints = null;
        $this->io = null;
        $this->locks = null;
        $this->recovery = null; // @test
        $this->recoveryLog = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }


    /**
     * Run the outermost exclusive call of a database inside a rollback scope (see above), then the jobs
     * deferred until its commit, each in a scope of its own. The call is one write operation: how it ended
     * goes to the durability report (docs/DURABILITY.md §2): committed when $fn returned (every required
     * sync succeeded, or it would have thrown), unknown for OUTCOME_UNKNOWN, rolled back otherwise.
     * @param string $op Name of the operation; null for a deferred job (not an operation of its own)
     */
    public function runWriteScope($dbname, $path, callable $fn, $op = 'write')
    {
        if ($op !== null) {
            if (!empty($this->pendingRecoveryEvents[$path]) && $this->noWrites === 0) {
                // What readers of this process found (they don't write): logged once, deduplicated by id
                $events = $this->pendingRecoveryEvents[$path];
                unset($this->pendingRecoveryEvents[$path]);
                foreach ($events as $id => $event) {
                    $this->recoveryLog->logRecoveryEvent($dbname, $event, $id);
                }
            }
            $this->lockRegistry[$path]['wrote'] = false;
            if ($this->durable) {
                $this->lockRegistry[$path]['syncs'] = []; // the syncs durable mode requires (Sync::noteRequired)
            }
        }
        $this->lockRegistry[$path]['scope'] = ['marks' => [], 'deferred' => [], 'after' => [], 'independent' => false, 'derived' => [], 'counters' => null];
        if ($op === 'bulkWrite' || $op === 'transaction') {
            // Journaled (TxnJournal): its appends are committed by one write of the state record, and a process
            // that dies before that write leaves a database its next session puts back. A database of a
            // transaction journals under the transaction's id, which names the marker that commits several.
            $this->lockRegistry[$path]['scope']['journal'] = $op === 'bulkWrite' ? true : $this->txn['id'];
        }
        try {
            $result = $fn();
            if (isset($this->lockRegistry[$path]['scope']['journal']['id'])) {
                if ($this->txn === null || $this->txn['state'] === 'open') {
                    $this->txnJournal->commit($dbname, $path); // the commit point (a failure before it is undone below)
                    if ($this->txn !== null) {
                        $this->txn['state'] = 'committed'; // the one database the transaction wrote to
                    }
                } elseif ($this->txnJournal->finish($dbname, $path)) {
                    $this->txn['ended'][$path] = true; // committed by the marker before: this was cleanup
                } else {
                    // ... which failed: the database is pending until its next session completes it by the marker.
                    // Nothing more is written to it here: its state record must stay what that session can read
                    // (no job that follows the write, no checkpoint, no flag taken away at the end of the session)
                    $this->lockRegistry[$path]['scope']['deferred'] = [];
                    $this->lockRegistry[$path]['scope']['after'] = [];
                    $this->lockRegistry[$path]['rolledBack'] = true;
                }
            }
        } catch (\Throwable $e) {
            try {
                $this->rollbackScope($dbname, $path, $e); // rethrows
            } catch (\Throwable $thrown) {
                if ($op !== null) {
                    $this->finishOperation($dbname, $path, $op, $thrown);
                }
                throw $thrown;
            }
        }
        // The jobs deferred until the commit, then those that run after them (deferAfterCommit())
        $deferred = $this->lockRegistry[$path]['scope']['deferred'] + $this->lockRegistry[$path]['scope']['after'];
        $this->lockRegistry[$path]['scope'] = null;
        if ($op !== null) {
            $this->finishOperation($dbname, $path, $op, null);
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('scope:commit', ['db' => $dbname]); // @test
        } // @test
        foreach ($deferred as $job => $work) {
            try {
                $this->runWriteScope($dbname, $path, function () use ($dbname, $job, $work) {
                    $this->recovery->fault('job:' . $job, ['db' => $dbname]); // @test
                    return $this->runIndependent($dbname, $job, $work);
                }, null);
            } catch (\Throwable $e) {
                // The operation itself is committed; the job runs again on a later operation
                $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'deferred-failed', 'job' => $job, 'error' => $e->getMessage()]);
                break;
            }
            $this->cache->evictBetweenSegments(); // a job works on one segment (compaction of a large write's segments)
        }
        return $result;
    }

    /**
     * The outcome of a write operation for getDurability(); an operation that wrote nothing has none
     */
    private function finishOperation($dbname, $path, $op, ?\Throwable $e)
    {
        if ($op === 'transaction') {
            // One operation of all its databases: the coordinator reports it (Core\Transaction::report())
            foreach ($this->lockRegistry[$path]['syncs'] ?? [] as $kind => $ok) {
                $this->txn['syncs'][$kind] = ($this->txn['syncs'][$kind] ?? true) && $ok;
            }
            $this->txn['pending'] = $this->txn['pending'] || !empty($this->lockRegistry[$path]['pendingRecovery']);
            return;
        }
        $syncs = [];
        if (isset($this->lockRegistry[$path]['syncs'])) {
            $syncs = $this->lockRegistry[$path]['syncs'];
            unset($this->lockRegistry[$path]['syncs']);
        }
        if (!$this->lockRegistry[$path]['wrote']) {
            return;
        }
        if ($e === null) {
            $this->sync->finishOperation($op, $dbname, $syncs, 'committed');
        } else {
            // A journaled write whose undo could not finish is rolled back all the same: its journal is still open,
            // and the next session finishes the undo (DURABILITY.md §2)
            $more = empty($this->lockRegistry[$path]['pendingRecovery']) ? [] : ['pendingRecovery' => true];
            $this->sync->finishOperation($op, $dbname, $syncs, $e->getCode() === \noneDB::OUTCOME_UNKNOWN ? 'unknown' : 'rolled_back', $e->getMessage(), $more);
        }
    }

    /**
     * Undo the appends of a failed scope and rethrow; OUTCOME_UNKNOWN when a file can't be cut back
     * (in durable mode: or its cut can't be synced), with the journal "J" so the next session recovers
     */
    private function rollbackScope($dbname, $path, \Throwable $e)
    {
        if (isset($this->lockRegistry[$path]['scope']['journal']['id'])) {
            $this->rollbackJournaled($dbname, $path, $e); // rethrows
        }
        $marks = $this->lockRegistry[$path]['scope']['marks'];
        $derived = $this->lockRegistry[$path]['scope']['derived'];
        $deletedBefore = $this->lockRegistry[$path]['scope']['counters'];
        $ran = isset($this->lockRegistry[$path]['scope']['ran']);
        $this->lockRegistry[$path]['scope'] = null;
        // A write that ends before it wrote anything (an append notes its write first): nothing to undo, and the caches
        // are as the files are, whatever ended it (the data or the rules refused it, the rules can't be read, a
        // transaction named the database and did not write it): the session ends as a refusal does, caches kept.
        $refused = !$this->lockRegistry[$path]['wrote'];
        $this->lockRegistry[$path][$refused ? 'refused' : 'rolledBack'] = true;
        $failed = [];
        $pastCuts = $this->checkpoints->linesPastCuts($marks); // read while they are there
        // What was derived from the appends while they were there (noteDerivedFile()) describes lines that are about
        // to go: removed, and made again from the data at its next use. Before the first cut: a process that dies in
        // between must not leave a file that describes lines which are gone (bytes written there later could make
        // it fit again); what it leaves in the data is what a process killed inside the write leaves.
        foreach ($derived as $file => $unused) {
            try {
                $this->recovery->fault('rollback:derived', ['db' => $dbname, 'file' => $file]); // @test
                clearstatcache(true, $file);
                if (!$this->io->fsUnlink($file) && file_exists($file)) {
                    $failed[] = $file;
                }
            } catch (\Throwable $t) {
                $failed[] = $file;
            }
        }
        foreach ($marks as $file => $mark) {
            try {
                $this->recovery->fault('rollback:truncate', ['db' => $dbname, 'file' => $file]); // @test
                if (!$this->truncateBack($file, $mark)) {
                    $failed[] = $file;
                }
            } catch (\Throwable $t) {
                $failed[] = $file;
            }
        }
        // What the process holds of the segments the write appended to may describe what was cut back (a shard whose
        // keys a failed insert reserved before it came to append there keeps its "j" flag: the next session counts it
        // again); when the outcome is uncertain, everything goes (the next session recovers the whole database), and
        // when work that replaces files ran in the scope (runIndependent(): it marks nothing it replaced)
        $written = !$ran && empty($failed) && $e->getCode() !== \noneDB::OUTCOME_UNKNOWN ? $this->cache->segmentsOf($dbname, array_keys($marks)) : null;
        if (!$refused) {
            $this->checkpoints->dropUndone($dbname, $written, $marks, $pastCuts);
            if ($written !== null) {
                $this->lockRegistry[$path]['undone'] = true; // the end of the session keeps what is left (LockManager)
            }
        }
        if (!empty($failed) || ($e->getCode() === \noneDB::OUTCOME_UNKNOWN && $this->lockRegistry[$path]['wrote'])) {
            // What is on disk is uncertain: the next session recovers the whole database ("J"). (Not a database
            // that wrote nothing: the unknown outcome of a transaction is that of the databases it wrote to.)
            $this->lockRegistry[$path]['flags']['j']['*'] = true;
            try {
                $this->locks->saveLockState($path);
            } catch (\Throwable $ignored) {
            }
            if (!empty($failed)) {
                throw new \RuntimeException("noneDB: a write to database '{$dbname}' failed and could not be undone: the outcome is unknown, the database is recovered on its next access", \noneDB::OUTCOME_UNKNOWN, $e);
            }
        }
        if (!empty($marks) && $this->segments->isSharded($dbname)) {
            try {
                $this->shardMeta->recountMeta($dbname, $deletedBefore, $written); // keys reserved by the failed write stay unused
                if ($e instanceof \noneDB\Internal\Core\WriteRejected) {
                    // A refusal is an answer, not a failure: all it wrote is cut and counted again, so the shards
                    // it had noted are left to no recovery (a write that failed leaves them: the next session looks)
                    $this->locks->closePendingIndexes($path);
                }
            } catch (\Throwable $ignored) {
                // the journal entry stays, recovery recounts
            }
        }
        throw $e;
    }

    /**
     * Undo a journaled write whose journal is open (STORAGE_FORMAT.md §7.4 "Undo in the process") and rethrow:
     * the derived files removed, every file cut back, the counters put back, then the state record without "m" and
     * a header of spaces. A step that fails leaves the journal open: the database is pending, the next session of
     * any process finishes the undo, and nothing of the write is ever seen (reported with `pendingRecovery`).
     */
    private function rollbackJournaled($dbname, $path, \Throwable $e)
    {
        $scope = $this->lockRegistry[$path]['scope'];
        if ($this->txn !== null && $this->txn['state'] !== 'open') {
            // The marker of the transaction exists, and what came after it failed: the mark and the header stay, and
            // the next session of this database completes it by the marker (or, had a power loss taken the marker,
            // undoes it with the others)
            $this->lockRegistry[$path]['scope'] = null;
            throw $e;
        }
        $this->lockRegistry[$path]['rolledBack'] = true;
        if (!empty($scope['journal']['committing'])) {
            // The commit write failed and nothing says what it left in the file: the mark and the header go in again
            // before anything is cut. When that fails too, the file may say committed: nothing is cut, and the
            // outcome is unknown (the next session undoes the write, or finds it committed: never a part of it).
            try {
                $this->txnJournal->rearm($dbname, $path);
            } catch (\Throwable $t) {
                $this->lockRegistry[$path]['scope'] = null;
                $this->cache->invalidateDbCaches($dbname);
                throw new \RuntimeException("noneDB: the commit of a write to database '{$dbname}' failed and its state record could not be written again: the outcome is unknown, read the state again", \noneDB::OUTCOME_UNKNOWN, $e);
            }
        }
        $pastCuts = $this->checkpoints->linesPastCuts($scope['marks']); // read while they are there
        $done = true;
        try {
            foreach ($scope['derived'] as $file => $unused) {
                $this->recovery->fault('rollback:derived', ['db' => $dbname, 'file' => $file]); // @test
                clearstatcache(true, $file);
                $done = ($this->io->fsUnlink($file) || !file_exists($file)) && $done;
            }
            foreach ($scope['marks'] as $file => $mark) {
                $this->recovery->fault('rollback:truncate', ['db' => $dbname, 'file' => $file]); // @test
                $done = $this->truncateBack($file, $mark) && $done;
            }
        } catch (\Throwable $t) {
            $done = false;
        }
        $this->lockRegistry[$path]['scope'] = null;
        // What the process holds of the segments the write touched may describe what was cut back (all of it, when the
        // undo did not finish: the database is pending, and when work that replaces files ran in the scope)
        $written = $done && !isset($scope['ran']) ? $this->cache->segmentsOf($dbname, array_keys($scope['marks'])) : null;
        $this->checkpoints->dropUndone($dbname, $written, $scope['marks'], $pastCuts);
        $this->locks->dropElsewhere($dbname, $path); // ... and other instances of the process may hold what was cut back
        if ($done) {
            try {
                if (!empty($scope['marks']) && $this->segments->isSharded($dbname)) {
                    $this->shardMeta->recountMeta($dbname, $scope['counters'], $written); // keys the write reserved stay unused
                }
                $this->txnJournal->close($dbname, $path);
            } catch (\Throwable $t) {
                $done = false; // pending: its next session finishes the undo, and its recovery drops what is held
            }
        }
        if (!$done) {
            $this->lockRegistry[$path]['pendingRecovery'] = true;
        } elseif ($written !== null) {
            $this->lockRegistry[$path]['undone'] = true; // the end of the session keeps what is left (LockManager)
        }
        throw $e;
    }

    /**
     * Cut a file back to the size recorded in a mark, if it is still the same file
     */
    private function truncateBack($file, array $mark)
    {
        list($size, $dev, $ino) = $mark;
        $this->locks->noteWrite($file);
        $fp = @fopen($file, 'r+b');
        if ($fp === false) {
            clearstatcache(true, $file);
            return $size === 0 && !file_exists($file); // marked before the write created it (noteSegment()), and never created
        }
        try {
            $stat = fstat($fp);
            if ($stat === false || ($ino && ($stat['ino'] !== $ino || $stat['dev'] !== $dev))) {
                return false;
            }
            return $stat['size'] <= $size || (ftruncate($fp, $size) && $this->sync->syncUndo($fp, $file));
        } finally {
            fclose($fp);
            clearstatcache(true, $file);
        }
    }

    /**
     * Record the size a file had before the scope's first append to it. In a journaled write the file's line is in
     * the journal before the append begins (TxnJournal::noteFile(): the first line opens the journal); work that
     * commits on its own (runIndependent()) is never journaled.
     */
    public function markScopeFile($dbname, $file, $size, $fp)
    {
        $lock = $this->locks->getLockPath($dbname);
        if (isset($this->lockRegistry[$lock]['scope']) && !isset($this->lockRegistry[$lock]['scope']['marks'][$file])) {
            if (isset($this->lockRegistry[$lock]['scope']['journal']) && !$this->lockRegistry[$lock]['scope']['independent']) {
                $this->txnJournal->noteFile($dbname, $lock, $file, $size, $fp);
            }
            $stat = fstat($fp);
            $this->lockRegistry[$lock]['scope']['marks'][$file] = [$size, $stat ? $stat['dev'] : 0, $stat ? $stat['ino'] : 0];
        }
    }

    /**
     * A journaled write is about to write counters of a shard before its first append to the shard's file: the
     * file's line goes into the journal now, and the file is marked, as before an append (markScopeFile()).
     * False for a file that ends in an unterminated line: the append cuts that first, and marks the file then.
     */
    public function noteSegment($dbname, $shardId): bool
    {
        $lock = $this->locks->getLockPath($dbname);
        $file = $this->segments->segDataPath($dbname, $shardId);
        if (isset($this->lockRegistry[$lock]['scope']['marks'][$file])) {
            return true;
        }
        clearstatcache(true, $file);
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            if (file_exists($file)) {
                return false;
            }
            // The write creates the file
            $this->txnJournal->noteFile($dbname, $lock, $file, 0, null);
            $this->lockRegistry[$lock]['scope']['marks'][$file] = [0, 0, 0];
            return true;
        }
        try {
            $stat = fstat($fp);
            $size = $stat === false ? -1 : $stat['size'];
            if ($size < 0 || ($size > 0 && (fseek($fp, $size - 1) !== 0 || fread($fp, 1) !== "\n"))) {
                return false;
            }
            $this->txnJournal->noteFile($dbname, $lock, $file, $size, $fp);
            $this->lockRegistry[$lock]['scope']['marks'][$file] = [$size, $stat['dev'], $stat['ino']];
            return true;
        } finally {
            fclose($fp);
        }
    }

    /**
     * True while a write of the database has a journal open: its commit syncs its data files (not each append), and
     * its journal undoes what an append could not cut back itself
     */
    public function journalOpen($dbname)
    {
        $scope = $this->lockRegistry[$this->locks->getLockPath($dbname)]['scope'] ?? null;
        return isset($scope['journal']['id']) && !$scope['independent'];
    }

    /**
     * A derived file (a checkpoint, an index) was written. Inside a write that has appended to the segment the file
     * describes (to any segment, for a global index) it may describe lines a rollback cuts away again: the rollback
     * removes it. One written before the write's first append to its segment describes committed lines only.
     */
    public function noteDerivedFile($path)
    {
        foreach ($this->lockRegistry as $lock => $entry) {
            if (empty($entry['scope']['marks']) || strncmp($path, $lock, strlen($lock) - 4) !== 0) {
                continue; // no write of this file's database has appended anything
            }
            $in = basename(dirname($path));
            $name = basename($path);
            $dot = strpos($name, '.');
            if ($in === 'segments') {
                $data = substr($path, 0, -4) . '.jsonl'; // {seg}.kix
            } elseif (($in === 'indexes' || $in === 'spatial') && strpos($name, '.', $dot + 1) !== false) {
                $data = dirname($path, 2) . '/segments/' . substr($name, 0, $dot) . '.jsonl'; // {seg}.{token}.fx, .rx
            } elseif ($in === 'indexes' || $in === 'spatial') {
                $data = null; // {token}.gfx, .grx: of every segment
            } else {
                return; // no index of data lines (ttl.next: a time, right or early)
            }
            if (($data === null || isset($entry['scope']['marks'][$data])) && !isset($entry['scope']['derived'][$path])) {
                if (isset($entry['scope']['journal']['id'])) {
                    $this->txnJournal->noteDerived($entry['dbname'], $lock, $path); // its line first (§4.2.1), once
                }
                $this->lockRegistry[$lock]['scope']['derived'][$path] = true;
            }
            return;
        }
    }

    /**
     * A sharded delete is about to count its records in shards.json: what the counters of deleted records were
     * before the write's first delete, so that a rollback puts them back (they can't be counted from the data)
     */
    public function noteDeletedCounters($dbname, $shardId, $deleted, $deletedCount)
    {
        $path = $this->locks->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]['scope'])) {
            return;
        }
        if ($this->lockRegistry[$path]['scope']['counters'] === null) {
            $this->lockRegistry[$path]['scope']['counters'] = ['deletedCount' => (int)$deletedCount, 'deleted' => []];
        }
        if (!isset($this->lockRegistry[$path]['scope']['counters']['deleted'][$shardId])) {
            $this->lockRegistry[$path]['scope']['counters']['deleted'][$shardId] = (int)$deleted;
        }
    }

    /**
     * Run work that must not be undone by its caller's failure (buffer flush, the switch to shards): in place while the
     * scope has no appends, else deferred until the scope committed (once per $job). Returns null if deferred.
     */
    public function runIndependent($dbname, $job, callable $work)
    {
        $path = $this->locks->getLockPath($dbname);
        if (!isset($this->lockRegistry[$path]['scope'])) {
            return $work();
        }
        if (!empty($this->lockRegistry[$path]['scope']['marks'])) {
            if (!isset($this->lockRegistry[$path]['scope']['deferred'][$job])) {
                $this->lockRegistry[$path]['scope']['deferred'][$job] = $work;
                $this->recovery->fault('job:deferred', ['db' => $dbname, 'job' => $job]); // @test
            }
            return null;
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('independent:run', ['db' => $dbname, 'job' => $job]); // @test
        } // @test
        $was = $this->lockRegistry[$path]['scope']['independent'];
        $this->lockRegistry[$path]['scope']['independent'] = true;
        $this->lockRegistry[$path]['scope']['ran'] = true; // a failure of the scope forgets everything (rollbackScope())
        try {
            $result = $work();
            $this->commitIndependentStep($dbname);
            return $result;
        } finally {
            if (isset($this->lockRegistry[$path]['scope'])) {
                $this->lockRegistry[$path]['scope']['independent'] = $was;
            }
        }
    }

    /**
     * Work after the write's commit, always (unlike runIndependent(), which runs it in place while the scope has
     * no appends), once, after the jobs runIndependent() deferred: the purge of expired records. Its
     * failure is logged and fails nothing the write did. Caller holds the exclusive lock, inside a write.
     */
    public function deferAfterCommit($dbname, callable $work)
    {
        $path = $this->locks->getLockPath($dbname);
        if (isset($this->lockRegistry[$path]['scope']) && !isset($this->lockRegistry[$path]['scope']['after']['ttl'])) {
            $this->lockRegistry[$path]['scope']['after']['ttl'] = $work;
        }
    }

    /**
     * True while a write of the database is open in this process (its outermost exclusive call hasn't returned)
     */
    public function inWriteScope($dbname)
    {
        return isset($this->lockRegistry[$this->locks->getLockPath($dbname)]['scope']);
    }

    /**
     * Work that replaces or removes data files (dropDB, compact, convertToSharded) can't be undone by a rollback:
     * inside a write of the same database that hasn't committed (a nested call from the caller's own code, which
     * a value's jsonSerialize() can make before the first append) it is refused before it touches any file
     * @throws \LogicException
     */
    public function refuseInUncommittedWrite($dbname, $operation)
    {
        $entry = $this->lockRegistry[$this->locks->getLockPath($dbname)] ?? null;
        $scope = $entry['scope'] ?? null;
        if ($scope !== null && (!empty($scope['marks']) || $entry['depth'] > 1) && empty($scope['independent'])) {
            throw new \LogicException("noneDB: {$operation}() can't run inside a write to database '{$dbname}' that hasn't committed yet (it replaces or deletes data files, which the write's rollback couldn't undo); call it after that write");
        }
    }

    /**
     * Before a file is replaced, renamed or removed: never one that holds appends a rollback may have to cut
     * back (whatever path asks for it)
     * @throws \LogicException
     */
    public function refuseUncommittedFile($file, $operation)
    {
        foreach ($this->lockRegistry as $entry) {
            if (isset($entry['scope']['marks'][$file]) && empty($entry['scope']['independent'])) {
                throw new \LogicException("noneDB: {$operation} of " . basename($file) . " refused: it holds appends of database '{$entry['dbname']}' that aren't committed yet");
            }
        }
    }

    /**
     * Inside independent work: its appends so far are final (the scope had none before it started)
     */
    public function commitIndependentStep($dbname)
    {
        $path = $this->locks->getLockPath($dbname);
        if (!empty($this->lockRegistry[$path]['scope']['independent'])) {
            $this->lockRegistry[$path]['scope']['marks'] = [];
        }
    }
}
