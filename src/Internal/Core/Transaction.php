<?php

// transaction(): the writes of several databases, all or nothing (docs/API.md "Transactions"; docs/STORAGE_FORMAT.md
// §7.4; docs/DURABILITY.md §3.1)

namespace noneDB\Internal\Core;

use noneDB\Internal\Cache\Runtime;

use function array_keys, array_values, count, is_array, ksort, microtime;

use const LOCK_SH, SORT_STRING;

/**
 * The coordinator of a transaction. It takes the exclusive lock of every database the caller named, in the order
 * of their lock paths, each as a write of that database whose appends are journaled (Recovery\TxnJournal), runs
 * the callback, and commits: nothing for a database that was only read, the End write of the one database that
 * was written, or, for several, the marker whose creation commits them all at once.
 *
 * The transaction belongs to the process (Runtime::$txn), not to an instance: every instance of the store reads
 * and writes inside it. While it is set, a session of a database it did not name is refused (LockManager::withLock()),
 * a write of records that fails makes it rollback-only (write()), and the calls of refuse() are refused.
 * @internal
 */
final class Transaction
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $durable;
    private $lockRegistry;
    private $lockTimeout;
    private $txn;
    private $buffer;
    private $layout;
    private $locks;
    private $store;
    private $sync;
    private $txnJournal;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->layout, $this->locks, $this->store, $this->sync, $this->txnJournal);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->durable = &$k->durable;
        $this->lockRegistry = &$rt->lockRegistry;
        $this->lockTimeout = &$k->lockTimeout;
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
        $this->buffer = null;
        $this->layout = null;
        $this->locks = null;
        $this->store = null;
        $this->sync = null;
        $this->txnJournal = null;
        $this->k = null;
        $this->rt = null;
    }

    /**
     * Run $fn($facade) with every database of $databases locked exclusively: what it writes to them is committed
     * together or not at all, also when the process is killed. Returns what $fn returns.
     * @throws \InvalidArgumentException for the list of names, before anything is locked or made
     * @throws \LogicException inside a transaction, or while the process holds a database lock
     * @throws \Throwable what $fn threw, or the first failure of a write inside it: everything was undone
     */
    public function run(\noneDB $facade, array $databases, callable $fn)
    {
        // One order for every process (the lock paths), so that two transactions never wait for each other in a
        // circle, whatever order their callers named the databases in
        $locks = [];
        foreach ($databases as $name) {
            $name = $this->layout->normalizeDbName($name);
            $lock = $this->locks->getLockPath($name);
            if (isset($locks[$lock])) {
                throw new \InvalidArgumentException("noneDB: transaction() names database '{$name}' twice");
            }
            $locks[$lock] = $name;
        }
        if ($locks === []) {
            throw new \InvalidArgumentException('noneDB: transaction() needs the name of at least one database');
        }
        $declared = array_values($locks);
        ksort($locks, SORT_STRING);
        if (!empty($this->lockRegistry)) { // (a transaction holds the locks of its databases as long as it runs)
            throw new \LogicException("noneDB: transaction() can't be called inside a transaction, or while the process holds a database lock");
        }
        // The store is made by its first use, as outside a transaction: before its lock is held shared (a shared
        // hold can't make it)
        if (!$this->store->storeExists()) {
            $this->store->openStore(true);
        }
        $this->txn = [
            'id' => \noneDB\Internal\Recovery\TxnJournal::transactionId(array_keys($locks)), 'locks' => $locks, 'dbs' => $declared, 'durable' => $this->durable,
            // open, or committed: the one database that was written has its End write, or the marker of several exists
            'state' => 'open',
            'failed' => null,   // the first failure of a write of records: the transaction can only be rolled back
            'in' => false,      // inside a write of records (write())
            'writers' => [],    // lock path => name of the databases it has a journal open in (TxnJournal::noteFile())
            'ended' => [],      // lock path => true of those that got their End write after the marker
            'syncs' => [], 'pending' => false, // of its databases, for the report (RollbackScope::finishOperation())
            // one lockTimeout for all the locks together (0: as long as it takes)
            'deadline' => $this->lockTimeout > 0 ? microtime(true) + $this->lockTimeout : null,
        ];
        $thrown = null;
        $value = null;
        try {
            // STORE.LOCK shared for the whole call: no key maintenance runs while a transaction does
            $value = $this->store->withStoreLock(LOCK_SH, function () use ($facade, $fn) {
                return $this->enter(array_values($this->txn['locks']), 0, $facade, $fn);
            });
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            $txn = $this->txn;
            $this->txn = null;
        }
        if ($txn['ended'] !== [] && count($txn['ended']) === count($txn['writers'])) {
            $this->txnJournal->removeMarker($txn['id']); // every database it committed has its End write
        }
        $this->report($txn, $thrown);
        if ($thrown !== null) {
            throw $thrown;
        }
        return $value;
    }

    /**
     * Take the lock of the database at $i as a write of it, then of the next; with all of them held, run the
     * callback and commit
     */
    private function enter(array $names, int $i, \noneDB $facade, callable $fn)
    {
        if ($i === count($names)) {
            try {
                $value = $fn($facade);
            } catch (\Throwable $e) {
                throw $this->txn['failed'] ?? $e; // the first failure of a write is what the transaction throws
            }
            if ($this->txn['failed'] !== null) {
                throw $this->txn['failed']; // rollback only, whatever the callback did with the exception
            }
            if (count($this->txn['writers']) > 1) {
                // Several databases were written: the marker commits them together, and each then gets its End
                // write as its write ends (RollbackScope::runWriteScope()). One database: its End write is the commit.
                $this->txnJournal->commitTogether($this->txn['id'], $this->txn['writers']);
            }
            return $value;
        }
        return $this->locks->withLock($names[$i], true, function () use ($names, $i, $facade, $fn) {
            // Buffered records were acknowledged: they are committed on their own, before the transaction's writes
            if ($this->locks->bufferFlagged($names[$i])) {
                $this->buffer->flushPendingBuffers($names[$i]);
            }
            return $this->enter($names, $i + 1, $facade, $fn);
        }, 'transaction');
    }

    /**
     * getDurability()['lastOperation'] of a transaction: one operation of all its databases. One that wrote nothing
     * leaves the report as it was.
     */
    private function report(array $txn, ?\Throwable $thrown): void
    {
        if ($txn['writers'] === []) {
            return;
        }
        if ($thrown !== null && $thrown->getCode() === \noneDB::OUTCOME_UNKNOWN) {
            $outcome = 'unknown';
        } else {
            // (an exception after the commit point is none of the commit: what was written stays)
            $outcome = $thrown === null || $txn['state'] === 'committed' ? 'committed' : 'rolled_back';
        }
        $this->sync->finishOperation('transaction', $txn['dbs'][0], $txn['syncs'], $outcome, $thrown === null ? null : $thrown->getMessage(), ['dbs' => $txn['dbs'], 'pendingRecovery' => $txn['pending']]);
    }

    /**
     * A write of records to $dbname inside a transaction (Crud, Ttl and the query builder call it at their
     * entries): an answer with an error is thrown (WRITE_REJECTED, the message that "error" carries outside), and
     * whatever the write throws makes the transaction rollback-only: its first failure is what transaction()
     * throws in the end. $answers false: the write returns a record (findOneAndUpdate(), findOneAndDelete()), whose
     * fields are data; only a refusal (WriteRejected) is thrown then.
     * @throws \LogicException before the write begins, and without ending the transaction: for a database that was
     *                         not named (or of another store), and through an instance of another durability
     */
    public function write($dbname, callable $write, bool $answers = true)
    {
        $dbname = $this->layout->normalizeDbName($dbname);
        if (!isset($this->txn['locks'][$this->locks->getLockPath($dbname)])) {
            throw self::notNamed($dbname);
        }
        if ($this->durable !== $this->txn['durable']) {
            throw new \LogicException("noneDB: an instance of another durability can't write inside a transaction");
        }
        $this->txn['in'] = true;
        $refused = null;
        try {
            $result = $write();
        } catch (WriteRejected $e) {
            $refused = $e->getMessage();
        } catch (\Throwable $e) {
            $this->txn['failed'] = $this->txn['failed'] ?? $e;
            throw $e;
        } finally {
            $this->txn['in'] = false;
        }
        if ($refused === null && $answers && is_array($result) && isset($result['error'])) {
            $refused = $result['error'];
        }
        if ($refused !== null) {
            $e = new \RuntimeException('noneDB: ' . $refused, \noneDB::WRITE_REJECTED);
            $this->txn['failed'] = $this->txn['failed'] ?? $e;
            throw $e;
        }
        return $result;
    }

    /** What a session of a database the transaction did not name is refused with (nothing was read or written) */
    public static function notNamed(string $dbname): \LogicException
    {
        return new \LogicException("noneDB: database '{$dbname}' was not named by the transaction (or belongs to another store)");
    }

    /**
     * A call that can't be part of a transaction (it replaces files, or changes what every write is checked
     * against): refused inside one, and nothing changes
     * @throws \LogicException
     */
    public static function refuse(string $method): void
    {
        if (Runtime::get()->txn !== null) {
            throw new \LogicException("noneDB: {$method}() can't be called inside a transaction");
        }
    }
}
