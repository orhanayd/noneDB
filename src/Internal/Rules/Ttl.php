<?php

// TTL rules: purging expired records, on request and after writes, and when the next purge is due (ttl.next)

namespace noneDB\Internal\Rules;

use noneDB\Internal\Query\Values;

use function array_slice, count, file_get_contents, is_file, is_finite, is_float, is_int, json_encode, time;

use const JSON_PRESERVE_ZERO_FRACTION, PHP_INT_MAX;

/**
 * A record expires when its TTL field holds an int or a finite float t with t + seconds <= now. ttl.next
 * (STORAGE_FORMAT.md §5.1) says when the next purge is due, for every process: lowered before data that expires
 * earlier is appended, set after a purge to the earliest expiry left.
 * @internal
 */
final class Ttl
{
    /** Records a purge after a write deletes at most (the rest: the next write's purge) */
    public const PER_RUN = 10000;

    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $buffer;
    private $cache;
    private $fieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $rules;
    private $scope;
    private $segments;
    private $transaction;
    private $writer;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->buffer, $this->cache, $this->fieldIndex, $this->io, $this->layout, $this->locks, $this->records, $this->rules, $this->scope, $this->segments, $this->transaction, $this->writer);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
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
        $this->fieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->rules = null;
        $this->scope = null;
        $this->segments = null;
        $this->transaction = null;
        $this->writer = null;
        $this->k = null;
        $this->rt = null;
    }

    /**
     * Delete every expired record of a database (no TTL rule: none)
     * @return array ['n' => deleted]
     */
    public function purgeExpired($dbname)
    {
        if ($this->rt->txn !== null && !$this->rt->txn['in']) {
            // Inside a transaction: one of its writes
            return $this->transaction->write($dbname, function () use ($dbname) {
                return $this->purgeExpired($dbname);
            });
        }
        $dbname = $this->layout->normalizeDbName($dbname);
        return $this->locks->withLock($dbname, true, function () use ($dbname) {
            if (!$this->segments->dbExists($dbname)) {
                return ['n' => 0];
            }
            $ttl = $this->rules->rulesOf($dbname)['ttl'];
            if ($ttl === null) {
                return ['n' => 0];
            }
            $this->buffer->flushPendingBuffers($dbname);
            return ['n' => $this->purge($dbname, $ttl, PHP_INT_MAX)];
        }, 'purgeExpired');
    }

    /**
     * Before records are appended (Rules::checkWrite()): when one expires before ttl.next says, ttl.next is lowered
     * first; the purge after the write's commit is registered (it looks at ttl.next then)
     */
    public function noteWrites($dbname, array $ttl, array $records): void
    {
        $earliest = null;
        foreach ($records as $record) {
            $at = self::expiry($record, $ttl);
            if ($at !== null && ($earliest === null || $at < $earliest)) {
                $earliest = $at;
            }
        }
        if ($earliest !== null) {
            $due = $this->due($dbname);
            if ($due !== false && ($due === null || $earliest < $due)) {
                $this->writeDue($dbname, $earliest);
            }
        }
        $this->purgeAfterCommit($dbname);
    }

    /** After the commit of the write that is running: a purge, when ttl.next says one is due by then */
    private function purgeAfterCommit($dbname): void
    {
        $this->scope->deferAfterCommit($dbname, 'ttl', function () use ($dbname) {
            $ttl = $this->rules->rulesOf($dbname)['ttl'];
            $due = $this->due($dbname);
            if ($ttl !== null && ($due === false || ($due !== null && $due <= time()))) {
                $this->purge($dbname, $ttl, self::PER_RUN);
            }
        });
    }

    /**
     * When a record expires: its TTL field + seconds; null when the field isn't an int or a finite float
     * @return int|float|null
     */
    private static function expiry(array $record, array $ttl)
    {
        $at = Values::fieldValue($record, $ttl['field'], $found);
        return $found && (is_int($at) || (is_float($at) && is_finite($at))) ? $at + $ttl['seconds'] : null;
    }

    /**
     * Delete up to $limit expired records, segment by segment through the TTL field's index, then set ttl.next: the
     * earliest expiry left, or now when the limit stopped it (not inside a transaction that has written: the purge
     * after its commit does). Caller holds the exclusive lock.
     * @return int Records deleted
     */
    private function purge($dbname, array $ttl, $limit)
    {
        $this->buffer->flushPendingBuffers($dbname); // buffered records expire too
        $now = time();
        $bound = $now - $ttl['seconds']; // a value at most this has expired
        $deleted = 0;
        $next = null; // the smallest TTL value left above the bound
        $stopped = false;
        $done = false;
        foreach ($this->segments->listSegments($dbname) as $segment) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $view = $this->fieldIndex->numbersAtMost($dbname, $segment, $ttl['field'], $bound);
            if ($view === null) {
                // Only a read-only operation can't build an index; a purge holds the exclusive lock
                throw new \LogicException("noneDB: the index of the TTL field of database '{$dbname}' can't be used");
            }
            [$keys, $segmentNext] = $view;
            if ($segmentNext !== null && ($next === null || $segmentNext < $next)) {
                $next = $segmentNext;
            }
            // A batch of the segment's records at a time (RecordIO::BATCH), each deleted before the next is read:
            // what is held never grows with the segment
            foreach ($keys === [] ? [] : $this->records->eachSegmentBatch($dbname, $segment, $keys) as $batch) {
                $expired = [];
                foreach ($batch as $key => $record) {
                    // Read again before it is deleted: a delete trusts no derived file alone
                    $at = self::expiry($record, $ttl);
                    if ($at !== null && $at <= $now) {
                        $expired[$key] = $record;
                    }
                }
                if ($deleted + count($expired) > $limit) {
                    $expired = array_slice($expired, 0, $limit - $deleted, true);
                    $stopped = true;
                }
                if (!empty($expired)) {
                    $deleted += $this->writer->deleteSegmentRecords($dbname, $segment, $expired);
                }
                if ($stopped) {
                    break 2;
                }
            }
        }
        if ($this->scope->journalOpen($dbname)) {
            // Inside a transaction that has written: it may be taken back, and what it deleted or changed expires as
            // it did before. ttl.next keeps its time (right or early), and the purge after the commit sets it.
            $this->purgeAfterCommit($dbname);
        } else {
            $this->writeDue($dbname, $stopped ? $now : ($next === null ? null : $next + $ttl['seconds']));
        }
        return $deleted;
    }

    /**
     * What ttl.next says: the time a purge is due (int or float), null when nothing can expire, false when the file
     * is missing or invalid (due now)
     * @return int|float|null|false
     */
    private function due($dbname)
    {
        $path = $this->layout->genPath($dbname, 'ttl.next');
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $header = $raw === false ? null : \noneDB\Internal\Storage\KeyIndex::openHeader($raw);
        if ($header === null || ($header['kind'] ?? null) !== 'ttlnext' || ($header['v'] ?? null) !== 1
            || !(($header['due'] ?? null) === null || is_int($header['due']) || is_float($header['due']))) {
            return false;
        }
        return $header['due'];
    }

    /**
     * Write ttl.next (a derived file: never synced, a lost one means "due now")
     */
    private function writeDue($dbname, $due): void
    {
        $json = (string)json_encode(['kind' => 'ttlnext', 'v' => 1, 'due' => $due], JSON_PRESERVE_ZERO_FRACTION);
        $this->io->writeDerivedFile($this->layout->genPath($dbname, 'ttl.next'), \noneDB\Internal\Storage\KeyIndex::sealHeader($json) . "\n");
    }
}
