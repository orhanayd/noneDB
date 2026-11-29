<?php

// The journal of a transaction in a database's LOCK file, and its recovery (docs/STORAGE_FORMAT.md §4.2.1, §7.4;
// docs/DURABILITY.md §3.1)

namespace noneDB\Internal\Recovery;

use function array_diff, array_keys, basename, bin2hex, clearstatcache, crc32, dirname, fclose, file_exists,
file_get_contents, filesize, fopen, fflush, fread, fseek, fstat, hash, implode, is_array, is_file, is_string, max, min,
preg_match, random_bytes, scandir, sprintf, str_pad, str_repeat, strlen, strpos, strrpos, substr, unlink;

/**
 * A journaled write (bulkWrite(), every database of a transaction()) writes, before its first append, the state
 * record with "m", a header and a line for the file into LOCK in one write; a line for every further file and for
 * every derived file it writes after that; and ends with one write of the record without "m" and a header of
 * spaces: the commit. A process that dies in between leaves the database pending: its next session, of any
 * process, cuts every file back to the size its line says and removes the derived files (or completes the
 * transaction, when the marker of a transaction over several databases says it committed).
 * @internal
 */
final class TxnJournal
{
    /** The header of the transaction area starts at this byte of LOCK (after the state record) */
    public const HEADER = 128;
    /** The journal lines start here */
    public const LINES = 256;

    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $dbDir;
    private $durable;
    private $faultHook; // @test
    private $indexStats; // @test
    private $lockRegistry;
    private $txn;
    private $cache;
    private $io;
    private $layout;
    private $locks;
    private $recovery;
    private $recoveryLog;
    private $segments;
    private $shardMeta;
    private $sync;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->io, $this->layout, $this->locks, $this->recovery, $this->recoveryLog, $this->segments, $this->shardMeta, $this->sync);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->dbDir = &$k->dbDir;
        $this->durable = &$k->durable;
        $this->faultHook = &$rt->faultHook; // @test
        $this->indexStats = &$rt->indexStats; // @test
        $this->lockRegistry = &$rt->lockRegistry;
        $this->txn = &$rt->txn;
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
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->recovery = null;
        $this->recoveryLog = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->sync = null;
        $this->k = null;
        $this->rt = null;
    }

    // ------------------------------------------------------------------ the format (§4.2.1)

    /** The open header of a transaction: 128 bytes, space padded */
    public static function headerBytes(string $id, string $epoch, int $generation): string
    {
        $text = "T1 {$id} {$epoch} {$generation}";
        return str_pad($text . ' ' . sprintf('%08x', crc32($text)), self::LINES - self::HEADER);
    }

    /**
     * What an open header says: ['id', 'epoch', 'generation']; null for anything else (spaces, NUL bytes, a header
     * whose crc doesn't fit): no open transaction
     */
    public static function parseHeader(string $raw): ?array
    {
        if (preg_match('/^T1 ([0-9a-f]{32}) ([0-9a-f]{8}) ([0-9]{1,9}) ([0-9a-f]{8}) *$/D', $raw, $m) !== 1
            || sprintf('%08x', crc32("T1 {$m[1]} {$m[2]} {$m[3]}")) !== $m[4]) {
            return null;
        }
        return ['id' => $m[1], 'epoch' => $m[2], 'generation' => (int)$m[3]];
    }

    private static function line(string $text): string
    {
        return $text . ' ' . sprintf('%08x', crc32($text)) . "\n";
    }

    /** The line of a data file: its size before the transaction's first append, the checksum before it, the counter */
    public static function fileLine(string $id, string $segment, int $size, string $h, int $deleted): string
    {
        return self::line(substr($id, 0, 8) . " f {$segment} {$size} {$h} {$deleted}");
    }

    /** The line of a derived file written while the transaction had appended to its segment */
    public static function derivedLine(string $id, string $path): string
    {
        return self::line(substr($id, 0, 8) . " d {$path}");
    }

    /**
     * The lines of transaction $id in the bytes after the header: ['f', segment, size, h, deleted] and ['d', path],
     * up to the first that is no line of it (an unfinished one, the empty line that ends them, a line of an
     * earlier transaction)
     */
    public static function lines(string $id, string $bytes): array
    {
        $id8 = substr($id, 0, 8);
        $lines = [];
        $offset = 0;
        while (($end = strpos($bytes, "\n", $offset)) !== false) {
            $line = substr($bytes, $offset, $end - $offset);
            $offset = $end + 1;
            $at = strrpos($line, ' ');
            if ($at === false || sprintf('%08x', crc32(substr($line, 0, $at))) !== substr($line, $at + 1)) {
                break;
            }
            $text = substr($line, 0, $at);
            if (preg_match('/^' . $id8 . ' f (main|s[0-9]{1,9}) ([0-9]{1,18}) ([0-9a-f]{8}) ([0-9]{1,18})$/D', $text, $m) === 1) {
                $lines[] = ['f', $m[1], (int)$m[2], $m[3], (int)$m[4]];
            } elseif (preg_match('#^' . $id8 . ' d (segments/(?:main|s[0-9]{1,9})\.kix|indexes/(?:main|s[0-9]{1,9})\.[a-z0-9_-]{1,40}\.fx'
                . '|indexes/[a-z0-9_-]{1,40}\.gfx|spatial/(?:main|s[0-9]{1,9})\.[a-z0-9_-]{1,40}\.rx|spatial/[a-z0-9_-]{1,40}\.grx)$#D', $text, $m) === 1) {
                $lines[] = ['d', $m[1]];
            } else {
                break;
            }
        }
        return $lines;
    }

    // ------------------------------------------------------------------ the writer (RollbackScope)

    /**
     * A journaled write is about to append to a data file for the first time: its line is in LOCK before the
     * append begins. The first file's line goes with the state record ("m") and the header in one write (Begin).
     * @param resource|null $fp The data file, open (read to its end here, where an append handle then stands again);
     *                          null for a file that is not there yet ($size 0)
     */
    public function noteFile($dbname, $lock, $file, $size, $fp): void
    {
        $name = basename($file);
        if (dirname($file) . '/' !== $this->layout->genDir($dbname) . 'segments/' || substr($name, -6) !== '.jsonl') {
            // A buffer file, a file of another generation: its line would end the journal for every reader
            throw new \LogicException("noneDB: {$name} of database '{$dbname}' is no segment and can't be written in a transaction");
        }
        $segment = substr($name, 0, -6);
        $h = '00000000'; // of no bytes: a file the write creates
        if ($size > 0) {
            // The file's last bytes: read to its end, where the handle then stands again for the append
            $last = min(256, $size);
            if (fseek($fp, $size - $last) !== 0 || strlen($bytes = (string)fread($fp, $last)) !== $last) {
                throw new \RuntimeException("noneDB: cannot read {$name} of database '{$dbname}'");
            }
            $h = sprintf('%08x', crc32($bytes));
        }
        $deleted = 0;
        if ($segment !== 'main') {
            $shardId = (int)substr($segment, 1);
            $shards = $this->shardMeta->getCachedMeta($dbname)['shards'] ?? [];
            // Shard N stands at position N of a list the engine wrote: looked at there first, the list searched only
            // when it is not (a write to every shard would otherwise search the list once per shard)
            if (isset($shards[$shardId]) && (int)$shards[$shardId]['id'] === $shardId) {
                $deleted = (int)$shards[$shardId]['deleted'];
            } else {
                $this->indexStats['shardListScans']++; // @test
                foreach ($shards as $shard) {
                    if ((int)$shard['id'] === $shardId) {
                        $deleted = (int)$shard['deleted'];
                        break;
                    }
                }
            }
        }
        $journal = $this->lockRegistry[$lock]['scope']['journal'];
        if (isset($journal['id'])) {
            $this->extend($dbname, $lock, self::fileLine($journal['id'], $segment, $size, $h, $deleted));
            return;
        }
        if (is_string($journal)) {
            $id = $journal; // a database of transaction(): the transaction's id, and one more database it writes to
            $this->txn['writers'][$lock] = $dbname;
        } else {
            $id = bin2hex(random_bytes(16));
        }
        $line = self::fileLine($id, $segment, $size, $h, $deleted);
        // An open header here was left by an engine that took "m" away without undoing anything (the key maintenance
        // of 4.0.0, §4.2.1): its lines are data by now. It is logged, and this header takes its place.
        $left = $this->headerOf($lock);
        // Open from here on: a Begin that fails half-way is ended by the rollback like one that worked
        $this->lockRegistry[$lock]['scope']['journal'] = ['id' => $id, 'end' => self::LINES + strlen($line)];
        $this->lockRegistry[$lock]['flags']['m'] = true;
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:begin', ['db' => $dbname, 'id' => $id]); // @test
        } // @test
        $this->locks->saveLockState($lock, true, false, $this->ownHeader($dbname, $lock) . $line . "\n");
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:begun', ['db' => $dbname, 'id' => $id]); // @test
        } // @test
        if ($left !== null) {
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'transaction-abandoned', 'id' => 'txn.' . $left['id']], 'txn.' . $left['id']);
        }
    }

    /**
     * A journaled write that has appended to a derived file's segment is about to write the file for the first
     * time: its line first
     */
    public function noteDerived($dbname, $lock, $path): void
    {
        $this->extend($dbname, $lock, self::derivedLine($this->lockRegistry[$lock]['scope']['journal']['id'], substr($path, strlen($this->layout->genDir($dbname)))));
    }

    /** One more line, over the empty line that ended them, with a new empty line after it (durable mode: synced) */
    private function extend($dbname, $lock, string $line): void
    {
        $at = $this->lockRegistry[$lock]['scope']['journal']['end'];
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:line', ['db' => $dbname, 'line' => $line]); // @test
        } // @test
        $this->locks->writeLockArea($lock, $at, $line . "\n");
        $this->lockRegistry[$lock]['scope']['journal']['end'] = $at + strlen($line);
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:lined', ['db' => $dbname, 'line' => $line]); // @test
        } // @test
    }

    /**
     * The header of the journal a write of this process has open in a database, with the lock epoch the state record
     * has now ('' when none is open): what goes out with the state record that begins it, or marks it again (§4.2.1)
     */
    public function ownHeader($dbname, $lock): string
    {
        $journal = $this->lockRegistry[$lock]['scope']['journal'] ?? null;
        return isset($journal['id'])
            ? self::headerBytes($journal['id'], (string)$this->locks->registryEpoch($lock), $this->layout->generationNumber($dbname)) : '';
    }

    /**
     * Commit a journaled write of one database (DURABILITY.md §3.1): durable mode syncs every data file it appended
     * to and the directory of every file it created; then the record without "m" and a header of spaces go out in
     * one write, the commit point. A failure before that write throws and the caller undoes (DURABILITY_FAILED for
     * a sync); the write itself failing throws too, and the caller's undo writes "m" and the header again first;
     * after it only OUTCOME_UNKNOWN can come (the record's own sync), and nothing is cut any more.
     */
    public function commit($dbname, $lock): void
    {
        if ($this->durable) {
            $this->syncData($lock);
        }
        $this->lockRegistry[$lock]['scope']['journal']['committing'] = true;
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:commit', ['db' => $dbname]); // @test
        } // @test
        $this->writeEnd($lock, false);
        $this->committed($lock);
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:committed', ['db' => $dbname]); // @test
        } // @test
        if ($this->durable) {
            $this->locks->syncLockState($lock);
        }
    }

    /** Durable mode: every data file of the write once, and the directory of every file it created */
    public function syncData($lock): void
    {
        $created = [];
        foreach ($this->lockRegistry[$lock]['scope']['marks'] as $file => $mark) {
            $fp = @fopen($file, 'rb'); // a handle to sync through: nothing is written
            if ($fp === false) {
                $this->sync->noteRequired('file', false);
                throw $this->sync->failure('file', $file, false);
            }
            try {
                $this->sync->requireSync($fp, $file);
            } finally {
                fclose($fp);
            }
            if ($mark[0] === 0) {
                $created[dirname($file)] = true;
            }
        }
        foreach ($created as $dir => $unused) {
            $this->sync->requireSync(null, $dir, 'dir');
        }
    }

    /** The commit point is passed: what the write appended is data, nothing of it is cut from here on */
    public function committed($lock): void
    {
        $this->lockRegistry[$lock]['scope']['marks'] = [];
        $this->lockRegistry[$lock]['scope']['derived'] = [];
        $this->lockRegistry[$lock]['scope']['counters'] = null;
        $this->lockRegistry[$lock]['scope']['journal'] = null;
    }

    /**
     * Commit a transaction that wrote to several databases (§7.4; DURABILITY.md §3.1): durable mode syncs every data
     * file of every database, then the marker is made, which commits them all at once, then its directory is synced.
     * A failure before the marker is there throws and the caller undoes every database (DURABILITY_FAILED for a
     * sync); after it only OUTCOME_UNKNOWN can come (the directory's sync), and nothing is cut any more: each database
     * then gets its End write (finish()), or is completed by its next session.
     * @param string[] $writers lock path => name of every database the transaction has a journal open in
     */
    public function commitTogether(string $id, array $writers): void
    {
        if ($this->durable) {
            foreach ($writers as $lock => $dbname) {
                $this->syncData($lock);
            }
        }
        $this->createMarker($id, $writers);
        // The marker is there: every database of the transaction is committed, whatever happens from here on (an
        // undo of a transaction in this state cuts nothing: RollbackScope::rollbackJournaled())
        $this->txn['state'] = 'committed';
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:marked', ['id' => $id]); // @test
        } // @test
        $this->sync->requireSync(null, dirname($this->markerPath($id)), 'dir', true);
    }

    /**
     * Make the marker of a transaction: the commit point of every database it wrote to. Its sealed record (the id, and
     * which databases may still name it) is written whole into a temp file of the marker's directory, synced in
     * durable mode, and renamed to the marker's name: a marker holds its whole record from the moment it is there. A
     * store-level file (STORE.LOCK is held shared by the transaction, and every database of it is locked). When it
     * can't be made nothing is committed: the temp file is removed, and the exception goes to the caller.
     * @throws \RuntimeException DURABILITY_FAILED when the record can't be synced
     */
    private function createMarker(string $id, array $writers): void
    {
        $databases = [];
        foreach ($writers as $lock => $dbname) {
            $databases[] = ['locator' => self::locatorOf($lock), 'databaseId' => $this->layout->readFormatRecord($dbname)['databaseId'] ?? null];
        }
        $declared = [];
        foreach ($this->txn['locks'] as $lock => $dbname) {
            $declared[] = self::locatorOf($lock); // (in the order of the lock paths: sorted)
        }
        $record = \noneDB\Internal\Storage\StoreRecord::sealRecord(['magic' => 'NONEDB4', 'kind' => 'txn', 'id' => $id, 'declared' => $declared, 'databases' => $databases]);
        $path = $this->markerPath($id);
        if (!$this->io->makeDirectory(dirname($path))) {
            throw new \RuntimeException('noneDB: cannot create ' . dirname($path));
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:marker', ['id' => $id]); // @test
        } // @test
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        $fp = @fopen($tmp, 'xb');
        if ($fp === false) {
            throw new \RuntimeException('noneDB: cannot create the marker of a transaction in ' . dirname($path));
        }
        $renamed = false;
        try {
            $this->io->setPermissions($tmp);
            if ($this->faultHook !== null) { // @test
                $this->recovery->fault('txn:marker-write', ['id' => $id]); // @test
            } // @test
            if (!$this->io->writeAll($fp, $record, $path) || !fflush($fp)) {
                throw new \RuntimeException('noneDB: cannot write the marker of a transaction in ' . dirname($path) . ': nothing was committed');
            }
            if (!$this->sync->trySync($fp, $tmp)) {
                throw $this->sync->failure('file', $path, false);
            }
            fclose($fp);
            $fp = null;
            if ($this->faultHook !== null) { // @test
                $this->recovery->fault('txn:marker-rename', ['id' => $id]); // @test
            } // @test
            if (!$this->sync->renameWithRetry($tmp, $path)) {
                throw new \RuntimeException('noneDB: cannot rename the marker of a transaction into place in ' . dirname($path) . ': nothing was committed');
            }
            $renamed = true;
        } finally {
            if ($fp !== null) {
                fclose($fp);
            }
            if (!$renamed) {
                @unlink($tmp);
            }
        }
    }

    /**
     * A database of a transaction its marker has committed: the End write (durable mode: synced). This is cleanup:
     * when it fails the database stays pending, and its next session completes it by the marker.
     * @return bool whether the database has its End write (durably, where that is asked for)
     */
    public function finish($dbname, $lock): bool
    {
        try {
            if ($this->faultHook !== null) { // @test
                $this->recovery->fault('txn:end', ['db' => $dbname]); // @test
            } // @test
            $this->writeEnd($lock, true);
        } catch (\Throwable $e) {
            return false;
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:ended', ['db' => $dbname]); // @test
        } // @test
        return true;
    }

    /**
     * Before an undo in the process, when the commit write was tried and failed: nothing says what it left in the
     * file, so "m" and the header are written again (the lines after them are as they were). A process that dies
     * during the undo then leaves a database its next session undoes.
     */
    public function rearm($dbname, $lock): void
    {
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:rearm', ['db' => $dbname]); // @test
        } // @test
        $this->lockRegistry[$lock]['flags']['m'] = true;
        $this->locks->saveLockState($lock, false, true, $this->ownHeader($dbname, $lock));
    }

    /** After an undo in the process: the record without "m", a header of spaces (durable mode: synced) */
    public function close($dbname, $lock): void
    {
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn:close', ['db' => $dbname]); // @test
        } // @test
        $this->writeEnd($lock, true);
    }

    /**
     * End (§4.2.1): the state record without "m" and a header of spaces, one write. When it fails, the record this
     * process keeps says "m" again: nothing it writes later in the session may take the mark away from a journal
     * that may still be open in the file.
     */
    private function writeEnd($lock, $sync): void
    {
        unset($this->lockRegistry[$lock]['flags']['m']);
        try {
            $this->locks->saveLockState($lock, false, $sync, self::closedHeader());
        } catch (\Throwable $e) {
            $this->lockRegistry[$lock]['flags']['m'] = true;
            throw $e;
        }
    }

    /**
     * Close the header of a transaction that went with the generation it wrote to (a restore() published another
     * one, §10.3): the state record without "m" under a new lock epoch and a header of spaces, one write, logged
     * `transaction-discarded` (not for an absent database, whose transaction went with its files: $logged false).
     * Caller holds the lock exclusively; nothing when no header is open.
     */
    public function discard($dbname, $lock, bool $logged = true): void
    {
        $header = $this->headerOf($lock);
        if ($header === null) {
            return;
        }
        $epoch = $this->lockRegistry[$lock]['epoch'];
        $this->lockRegistry[$lock]['epoch'] = bin2hex(random_bytes(4));
        try {
            $this->writeEnd($lock, true);
        } catch (\Throwable $e) {
            $this->lockRegistry[$lock]['epoch'] = $epoch;
            throw $e;
        }
        if ($logged) {
            $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'transaction-discarded', 'id' => 'txn.' . $header['id']], 'txn.' . $header['id']);
        }
    }

    /**
     * Close an abandoned transaction as it is (§4.2.1: an open header that is not pending; its lines are data): the
     * state record with a header of spaces, logged `transaction-abandoned`. Caller holds the lock exclusively,
     * inside a write of the database: a pending transaction was undone or completed when the lock was taken.
     */
    public function closeAbandoned($dbname, $lock): void
    {
        $header = $this->headerOf($lock);
        if ($header === null) {
            return;
        }
        $this->locks->saveLockState($lock, false, false, self::closedHeader());
        $this->recoveryLog->logRecoveryEvent($dbname, ['action' => 'transaction-abandoned', 'id' => 'txn.' . $header['id']], 'txn.' . $header['id']);
    }

    /** True when the lock file of a locked database has an open header its session could not settle: a pending
     *  transaction that can't be undone, or one beside a state record that is lost (restore() goes on with these) */
    public function unsettled($lock): bool
    {
        return $this->headerOf($lock) !== null && (!empty($this->lockRegistry[$lock]['flags']['m']) || $this->locks->registryEpoch($lock) === null);
    }

    /** A header of spaces: no open transaction (§4.2.1) */
    public static function closedHeader(): string
    {
        return str_repeat(' ', self::LINES - self::HEADER);
    }

    // ------------------------------------------------------------------ what LOCK says, and the recovery (§7.4)

    /** The open transaction header of a locked database: ['id', 'epoch', 'generation'], or null */
    public function headerOf($lock): ?array
    {
        $fp = $this->lockRegistry[$lock]['fp'];
        fseek($fp, self::HEADER);
        return self::parseHeader((string)fread($fp, self::LINES - self::HEADER));
    }

    /**
     * The transaction the lock file of a locked database names: null (none), or ['id', 'state' => 'pending' (the
     * record has "m" and the header its epoch: a process was killed inside it) | 'abandoned' (never undone)]
     */
    public function state($lock): ?array
    {
        $header = $this->headerOf($lock);
        if ($header === null) {
            return null;
        }
        $pending = !empty($this->lockRegistry[$lock]['flags']['m']) && $header['epoch'] === $this->locks->registryEpoch($lock);
        return ['id' => $header['id'], 'state' => $pending ? 'pending' : 'abandoned'];
    }

    /**
     * Recover a pending database (caller holds its lock exclusively, inside a write of its own): the transaction
     * is undone, or completed when the marker of its id holds its sealed record (markerCommits()). Every step can be
     * repeated.
     * @throws \RuntimeException FORMAT_DAMAGED when a file is not what its line says (nothing was changed)
     */
    public function recover($dbname, $lock): void
    {
        $state = $this->state($lock);
        if ($state === null || $state['state'] !== 'pending') {
            return; // recovered meanwhile (a reader that had to wait for the exclusive lock)
        }
        $header = $this->headerOf($lock);
        $id = $header['id'];
        // CURRENT is read again: a restore() of another process may have replaced the generation under this epoch
        $this->layout->forgetDatabaseLayout($dbname);
        if ($this->layout->restoreTargetState($dbname) === 'absent') {
            // Nothing but the lock file is there (§7.4 step 0): the files the transaction wrote to are gone, and it
            // went with them. Not logged: a recovery log would make a damaged database of an absent one
            $this->discard($dbname, $lock, false);
            return;
        }
        $generation = $this->layout->generationNumber($dbname);
        if ($header['generation'] < $generation) {
            // A restore() has replaced the generation the transaction wrote to (§10.3): it went with it
            $this->discard($dbname, $lock);
            return;
        }
        if ($header['generation'] !== $generation) {
            throw new \RuntimeException("noneDB: database '{$dbname}' has a transaction of generation {$header['generation']} to undo, its generation is {$generation}", \noneDB::FORMAT_DAMAGED);
        }
        $committed = $this->markerCommits($dbname, $id, $lock);
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn-recovery:read', ['db' => $dbname, 'committed' => $committed]); // @test
        } // @test
        if ($committed && $this->durable) {
            // The process that made the marker may have died before it synced it (or its syncs failed): no record
            // says "completed" on the disk before the marker that says so is there (§7.4 step 2)
            $this->syncMarker($id);
        }
        $epoch = $this->lockRegistry[$lock]['epoch'];
        if (!$committed) {
            $fp = $this->lockRegistry[$lock]['fp'];
            fseek($fp, self::LINES);
            $bytes = '';
            while (($chunk = (string)fread($fp, 65536)) !== '') {
                $bytes .= $chunk;
            }
            $this->undo($dbname, self::lines($id, $bytes));
            $this->recovery->removeStaleTemps($dbname); // of a replacement the write was killed in (§2): no "j" has a recovery look
            $this->recovery->removeStaleTemp($this->markerPath($id)); // of a marker the process was killed in before its rename
            $epoch = $this->lockRegistry[$lock]['epoch']; // (the undo may have needed a new one itself: the header went with it)
            // No process may keep a cache of the lines that were cut: a new lock epoch, in the same write that takes
            // "m" away (an epoch written before it would leave "m" with a header of another epoch: maintenance)
            $this->lockRegistry[$lock]['epoch'] = bin2hex(random_bytes(4));
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn-recovery:end', ['db' => $dbname]); // @test
        } // @test
        try {
            $this->writeEnd($lock, true);
        } catch (\Throwable $e) {
            $this->lockRegistry[$lock]['epoch'] = $epoch; // the header in the file has this one
            throw $e;
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn-recovery:ended', ['db' => $dbname]); // @test
        } // @test
        $this->recoveryLog->logRecoveryEvent($dbname, ['action' => $committed ? 'transaction-completed' : 'transaction-rolled-back', 'id' => 'txn.' . $id], 'txn.' . $id);
        $this->removeMarkerIfUnused($id, $lock); // (one that commits nothing goes at once)
    }

    /**
     * Undo the appends of a transaction by its lines: checked first (a file that is larger than its line says must
     * hold, before that size, the bytes the line's checksum was taken of; one that is smaller is not the file the
     * transaction wrote), then cut (the bytes go to quarantine first), then the derived files removed and the
     * counters of the shard list put back
     */
    private function undo($dbname, array $lines): void
    {
        $gen = $this->layout->genDir($dbname);
        $cuts = [];
        $files = []; // every data file of the journal that is there
        $deleted = [];
        foreach ($lines as $line) {
            if ($line[0] !== 'f') {
                continue;
            }
            [, $segment, $size, $h, $before] = $line;
            $file = $gen . 'segments/' . $segment . '.jsonl';
            if ($segment !== 'main') {
                $deleted[(int)substr($segment, 1)] = $before;
            }
            clearstatcache(true, $file);
            if (!is_file($file)) {
                continue; // never created: nothing was appended
            }
            $now = (int)filesize($file);
            if ($now < $size || ($now > $size && $this->checksumBefore($file, $size) !== $h)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' has a transaction to undo, and {$segment}.jsonl is not the file it wrote to (docs/STORAGE_FORMAT.md §7.4): restore() is the way out", \noneDB::FORMAT_DAMAGED);
            }
            if ($now > $size) {
                $cuts[] = [$segment === 'main' ? null : (int)substr($segment, 1), $file, $size, $now];
            }
            $files[] = $file;
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn-recovery:checked', ['db' => $dbname]); // @test
        } // @test
        foreach ($cuts as [$shardId, $file, $size, $now]) {
            $this->recovery->quarantineAndCut($dbname, $shardId, $file, $size, $now, 'txn-undo');
            if ($this->faultHook !== null) { // @test
                $this->recovery->fault('txn-recovery:cut', ['db' => $dbname, 'file' => $file]); // @test
            } // @test
        }
        if ($this->durable) {
            // Every file of the journal is synced before the record that closes it, also one found at its size:
            // whoever cut it (this process when its undo failed, a process that was killed, an earlier recovery
            // that was) may not have synced the cut, and the record must not say "no transaction" on the disk
            // while a file may still come back longer
            foreach ($files as $file) {
                $fp = @fopen($file, 'rb'); // a handle to sync through
                if ($fp === false) {
                    throw $this->sync->failure('file', $file, false);
                }
                try {
                    $this->sync->requireSync($fp, $file);
                } finally {
                    fclose($fp);
                }
            }
        }
        foreach ($lines as $line) {
            if ($line[0] !== 'd') {
                continue;
            }
            $file = $gen . $line[1];
            clearstatcache(true, $file);
            if (!$this->io->fsUnlink($file) && file_exists($file)) {
                throw new \RuntimeException("noneDB: database '{$dbname}' has a transaction to undo, and its file " . basename($file) . " can't be removed");
            }
            if ($this->faultHook !== null) { // @test
                $this->recovery->fault('txn-recovery:derived', ['db' => $dbname, 'file' => $file]); // @test
            } // @test
        }
        // What this process holds of the database may describe the lines that are gone: a report on the pending
        // database read them (checkIntegrity(), getMetrics() and explain() recover nothing), and this session saw the
        // state record those reports saw
        $this->cache->invalidateDbCaches($dbname);
        if ($this->segments->isSharded($dbname)) {
            // The counters of deleted records can't be counted from the data: each shard's as its line says, the
            // total less what the transaction's deletes had added to those shards
            $meta = $this->shardMeta->getCachedMeta($dbname, true);
            if ($meta !== null) {
                $total = (int)($meta['deletedCount'] ?? 0);
                foreach ($meta['shards'] as $shard) {
                    if (isset($deleted[(int)$shard['id']])) {
                        $total -= max(0, (int)$shard['deleted'] - $deleted[(int)$shard['id']]);
                    }
                }
                $this->shardMeta->recountMeta($dbname, ['deletedCount' => max(0, $total), 'deleted' => $deleted]);
            }
            if ($this->faultHook !== null) { // @test
                $this->recovery->fault('txn-recovery:counted', ['db' => $dbname]); // @test
            } // @test
        }
    }

    /** crc32 (8 hex digits) of the up to 256 bytes before $size of a file; null when they can't be read */
    private function checksumBefore($file, $size): ?string
    {
        if ($size === 0) {
            return '00000000';
        }
        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return null;
        }
        $start = max(0, $size - 256);
        fseek($fp, $start);
        $bytes = (string)fread($fp, $size - $start);
        fclose($fp);
        return strlen($bytes) === $size - $start ? sprintf('%08x', crc32($bytes)) : null;
    }

    // ------------------------------------------------------------------ the marker of a transaction over several databases

    /**
     * The id of a transaction over the databases whose lock files are $locks, sorted (§7.4): 16 hex digits of its own,
     * then the digest of their locators (in the same order: one directory). Every database of the transaction holds it
     * in its header, and the marker's record has to list what it was made of.
     */
    public static function transactionId(array $locks): string
    {
        $locators = [];
        foreach ($locks as $lock) {
            $locators[] = self::locatorOf($lock);
        }
        return bin2hex(random_bytes(8)) . self::digestOf($locators);
    }

    /** The digest of the sorted locators of the databases named in transaction() */
    private static function digestOf(array $locators): string
    {
        return substr(hash('sha256', 'nonedb4/txn/' . implode(' ', $locators)), 0, 16);
    }

    private static function locatorOf(string $lock): string
    {
        return substr(basename(dirname($lock)), 0, 32);
    }

    /** .nonedb-maintenance/txn/{id}: its record is the commit of every database of the transaction */
    public function markerPath(string $id): string
    {
        return $this->dbDir . '.nonedb-maintenance/txn/' . $id;
    }

    /**
     * Whether the marker of transaction $id commits it (§7.4 step 2): only a marker that holds the sealed record of
     * that transaction does. A marker gets its name when its whole record is written (createMarker()): one that holds
     * anything else was never made so (a power loss in performance mode took its bytes, the file was damaged), and
     * nothing can make it a commit any more. Such a marker goes with the first undo of a database of its transaction
     * (removeMarkerIfUnused()), which may come from another process while this one reads it: a marker that can't be
     * read because it isn't there (any more) commits nothing either.
     * A record of the transaction commits only when it agrees with the databases of the transaction (checkRecord()).
     * @throws \RuntimeException the marker is there and can't be read: nothing is decided; FORMAT_DAMAGED: its record
     *                           contradicts the databases
     */
    private function markerCommits($dbname, string $id, $lock): bool
    {
        $path = $this->markerPath($id);
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('txn-recovery:marker', ['db' => $dbname]); // @test
        } // @test
        $raw = @file_get_contents($path);
        if ($raw === false) {
            clearstatcache(true, $path);
            if (!file_exists($path)) {
                return false;
            }
            throw new \RuntimeException("noneDB: cannot read {$path}, the marker of the transaction database '{$dbname}' has to settle: nothing was changed");
        }
        $record = self::markerRecord($raw, $id);
        if ($record === null) {
            return false;
        }
        $this->checkRecord($dbname, $id, $lock, $record);
        return true;
    }

    /**
     * A record of the marker of transaction $id agrees with the databases of the transaction (§7.4 step 2): its list of
     * the databases named in transaction() is the one the id was made of, it lists the database of $lock among those
     * written to with the databaseId of its FORMAT, it lists no database that was not named, and no named database it
     * does not list holds the transaction in its lock file. Anything else decides nothing.
     * @throws \RuntimeException FORMAT_DAMAGED when the record contradicts the databases; LOCK_FAILED when a lock file
     *                           of a named database it does not list can't be read up to lockTimeout
     */
    private function checkRecord($dbname, string $id, $lock, array $record): void
    {
        $declared = self::declaredOf($record, $id);
        $written = [];
        foreach (is_array($record['databases'] ?? null) ? $record['databases'] : [] as $database) {
            $written[(string)($database['locator'] ?? '')] = $database['databaseId'] ?? null;
        }
        $locator = self::locatorOf($lock);
        $problem = null;
        if ($declared === null) {
            $problem = 'its list of the databases of the transaction is not the one of its id';
        } elseif (array_diff(array_keys($written), $declared) !== []) {
            $problem = 'it lists a database the transaction did not name';
        } elseif (($written[$locator] ?? null) !== ($this->layout->readFormatRecord($dbname)['databaseId'] ?? null)) {
            $problem = 'it does not list this database';
        } else {
            foreach (array_diff($declared, array_keys($written)) as $other) {
                $header = $this->locks->readWhileHeld(function () use ($other) {
                    return $this->lockHeader($this->dbDir . $other . '.ndb4/LOCK');
                }, "the lock file of {$other}.ndb4, a database of the transaction database '{$dbname}' has to settle (nothing was changed)");
                if (($header['id'] ?? null) === $id) {
                    $problem = "{$other}.ndb4 holds the transaction, and it does not list it";
                    break;
                }
            }
        }
        if ($problem !== null) {
            throw new \RuntimeException("noneDB: the marker of the transaction database '{$dbname}' has to settle contradicts the databases: {$problem}; nothing was changed", \noneDB::FORMAT_DAMAGED);
        }
    }

    /**
     * The locators of the databases named in transaction() that a record of transaction $id lists, when they are the
     * ones its id was made of (transactionId()); else null
     */
    private static function declaredOf(array $record, string $id): ?array
    {
        $declared = $record['declared'] ?? null;
        if (!is_array($declared)) {
            return null;
        }
        foreach ($declared as $locator) {
            if (!is_string($locator) || preg_match('/^[0-9a-f]{32}$/D', $locator) !== 1) {
                return null;
            }
        }
        return self::digestOf($declared) === substr($id, 16) ? $declared : null;
    }

    /** The sealed record of transaction $id that the bytes of its marker hold, or null (§7.4) */
    private static function markerRecord(string $raw, string $id): ?array
    {
        $record = \noneDB\Internal\Storage\StoreRecord::openRecord($raw, 'txn');
        return $record !== null && ($record['id'] ?? null) === $id ? $record : null;
    }

    /**
     * Durable mode: the marker a recovery found, its directory and the two above it (§7.4 step 2: the process that
     * made it may have made them in performance mode)
     */
    private function syncMarker(string $id): void
    {
        $path = $this->markerPath($id);
        $fp = @fopen($path, 'rb'); // a handle to sync through: nothing is written
        if ($fp === false) {
            $this->sync->noteRequired('file', false);
            throw $this->sync->failure('file', $path, false);
        }
        try {
            $this->sync->requireSync($fp, $path);
        } finally {
            fclose($fp);
        }
        $this->sync->requireSync(null, dirname($path), 'dir');
        $this->sync->requireSync(null, dirname($path, 2), 'dir');
        $this->sync->requireSync(null, dirname($path, 3), 'dir');
    }

    /**
     * Remove the marker of a transaction once no database needs it any more (§7.4 step 6): none of the databases named
     * in transaction() has an open header of its id, and in durable mode the lock file that says so is synced. The
     * lock files are read without their locks: a database that is being completed right now keeps the marker, and
     * removes it itself. A marker that can't be read stays, and so does one whose list of the named databases is not
     * the one of its id (nothing is decided on it); one that holds no record of its transaction commits nothing
     * (markerCommits()) and goes.
     * @param string|null $done The lock file of the database this session has just completed (its End write is
     *                          synced, where that is asked for)
     */
    public function removeMarkerIfUnused(string $id, ?string $done = null): void
    {
        $raw = @file_get_contents($this->markerPath($id));
        if ($raw === false) {
            return; // gone, or it can't be read: any database may still need it
        }
        $record = self::markerRecord($raw, $id);
        if ($record !== null) {
            $declared = self::declaredOf($record, $id);
            if ($declared === null) {
                return;
            }
            foreach ($declared as $locator) {
                $path = $this->dbDir . $locator . '.ndb4/LOCK';
                if ($path !== $done && !$this->needsNoMarker($id, $path)) {
                    return;
                }
            }
        }
        $this->removeMarker($id);
    }

    /**
     * True when the lock file $path names no transaction $id in an open header and, in durable mode, is synced as it
     * says so (the End write of its database may be written and not yet synced by the session that wrote it). False
     * when it names the transaction, when it can't be opened or read, and when it can't be synced.
     */
    private function needsNoMarker(string $id, string $path): bool
    {
        return $this->throughLockFile($path, true, function ($header, $fp) use ($id, $path) {
            return $header !== false && ($header['id'] ?? null) !== $id && (!$this->durable || $this->sync->syncHandle($fp, $path) === true);
        });
    }

    /** The open transaction header of the lock file $path, read without its lock: null (none, or no file), false (it can't be read) */
    private function lockHeader(string $path)
    {
        return $this->throughLockFile($path, null, function ($header) {
            return $header;
        });
    }

    /**
     * $then(what the lock file $path says, read without its lock (headerThrough()), and the handle it was read through);
     * false and no handle when it can't be opened; $absent when there is no lock file (or what is no file: a directory
     * opens too). A lock this process holds is read through the handle that holds it (no other handle reads it on
     * Windows).
     */
    private function throughLockFile(string $path, $absent, callable $then)
    {
        $fp = $this->lockRegistry[$path]['fp'] ?? null;
        $held = $fp !== null;
        if (!$held) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                return $absent;
            }
            $fp = @fopen($path, 'rb');
            if ($fp === false) {
                return $then(false, null);
            }
        }
        try {
            return $then($this->headerThrough($fp), $fp);
        } finally {
            if (!$held) {
                fclose($fp);
            }
        }
    }

    /**
     * Remove every marker no database needs any more, and every temp file of a marker (key maintenance, while it holds
     * STORE.LOCK exclusively: no transaction runs, and none can begin; a database that is being completed by another
     * process keeps its marker)
     */
    public function removeUnnamedMarkers(): void
    {
        $this->recovery->removeStaleTemp($this->dbDir . '.nonedb-maintenance/txn/');
        foreach (@scandir($this->dbDir . '.nonedb-maintenance/txn') ?: [] as $id) {
            if (preg_match('/^[0-9a-f]{32}$/D', (string)$id) === 1) {
                $this->removeMarkerIfUnused($id);
            }
        }
    }

    /**
     * A lock file opened by its path to read what it says, without its lock (key maintenance); false when the path
     * is no file: a directory opens too, and reading it is a PHP notice
     * @return resource|false
     */
    public static function openLockFile(string $path)
    {
        return is_file($path) ? @fopen($path, 'rb') : false;
    }

    /**
     * What the transaction header of a lock file says, read through a handle that need not hold the file's lock: the
     * open header, null when the file names no transaction, false when that can't be said: fewer bytes come than the
     * file has. (On Windows no other handle reads a file while one holds it locked exclusively: a read that fails
     * there must never read as "no transaction".)
     * @return array|null|false
     */
    public function headerThrough($fp)
    {
        $length = min((int)fstat($fp)['size'], self::LINES) - self::HEADER;
        if ($length <= 0) {
            return null; // a state record alone (all an engine without transactions writes), or a new file
        }
        if ($this->faultHook !== null) { // @test
            $this->recovery->fault('lock:read', ['path' => \stream_get_meta_data($fp)['uri']]); // @test
        } // @test
        $raw = fseek($fp, self::HEADER) === 0 ? (string)@fread($fp, $length) : '';
        return strlen($raw) < $length ? false : self::parseHeader($raw);
    }

    public function removeMarker(string $id): void
    {
        $this->io->fsUnlink($this->markerPath($id));
    }
}
