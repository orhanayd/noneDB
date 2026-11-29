<?php

// noneDBQuery: cursor(), chunk()
// Built into noneDB.php by tools/build.php: edit here, never noneDB.php
trait noneDBQuery_Cursor
{
    // ==========================================
    // CURSORS
    // ==========================================

    /**
     * The records of the query a batch at a time, key => record (projected as get() projects), without a lock held
     * while the caller runs: each batch is read under a shared lock of its own, so the caller may write meanwhile and
     * other processes too. Without sort() and a key list: ascending keys, up to the highest key when the cursor
     * started (records inserted later are not returned); each key at most once; a record changed between batches as
     * it is when its batch is read, one deleted before its batch not at all. With sort() or a key list: the keys come
     * first (one shared lock, in that order), then the records a batch at a time, each checked against the filters
     * again. Not a snapshot.
     * @return \Generator
     * @throws \InvalidArgumentException for a batch below 1
     * @throws \LogicException with groupBy(), join() or a spatial filter (get() reads those)
     */
    public function cursor(int $batch = 1000): \Generator
    {
        if ($batch < 1) {
            throw new \InvalidArgumentException('noneDB: cursor() needs a batch of at least 1');
        }
        if ($this->groupByField !== null || !empty($this->joinConfigs) || !empty($this->spatialFilters)) {
            throw new \LogicException('noneDB: cursor() and chunk() read the records of one database: with groupBy(), join() or a spatial filter use get()');
        }
        $kernel = $this->kernel();
        $dbname = $kernel->layout->normalizeDbName($this->dbname);
        if (!empty($this->sortKeys) || $this->keyOrderLookup()) {
            yield from $this->cursorOfKeys($dbname, $batch);
            return;
        }
        $top = $kernel->locks->withReadLock($dbname, function () use ($kernel, $dbname) {
            $info = $kernel->segments->dbExists($dbname) ? $kernel->shardInfo->getShardInfoUnlocked($dbname) : false;
            return $info === false ? -1 : $info['nextKey'] - 1;
        });
        // Windows of keys: each one costs its width, so the whole cursor costs the keys once
        $width = max(4096, $batch);
        $offset = $this->offsetCount;
        $left = $this->limitCount ?? PHP_INT_MAX;
        $from = 0;
        while ($left > 0 && $from <= $top) {
            $to = $top - $from < $width ? $top : $from + $width - 1;
            $want = min($batch, $left);
            $rows = [];
            $last = null;
            $kernel->locks->withReadLock($dbname, function () use ($from, $to, $want, &$rows, &$last, &$offset) {
                $this->eachMatch(function ($key, array $record) use ($want, &$rows, &$last, &$offset) {
                    $last = $key;
                    if ($offset > 0) {
                        $offset--;
                        return true;
                    }
                    $rows[$key] = $record;
                    return count($rows) < $want;
                }, false, 0, null, [$from, $to]);
            });
            // A full batch: the next one starts after its last key; else the window is done
            $from = count($rows) === $want ? $last + 1 : $to + 1;
            foreach ($rows as $key => $record) {
                yield $key => $this->projectOne($record);
            }
            $left -= count($rows);
        }
    }

    /**
     * cursor() with sort() or a key list: the target keys under one shared lock, then their records a batch at a time.
     * A sort of every match (no small limit, no key list) takes only each match's sort columns and key, in runs that
     * go to temporary files past their budget (SortRuns): the memory is a run and a batch, not every match.
     */
    private function cursorOfKeys(string $dbname, int $batch): \Generator
    {
        $kernel = $this->kernel();
        $sorted = !empty($this->sortKeys) && !$this->keyOrderLookup() && $this->topKSize(true) === null;
        $keys = $kernel->locks->withReadLock($dbname, function () use ($kernel, $dbname, $sorted) {
            if (!$kernel->segments->dbExists($dbname)) {
                return [];
            }
            return $sorted ? $this->sortedKeys() : $this->targetKeys();
        });
        [$single, $where, $orWhere, $needWhere, $needAdvanced] = $this->compiledFilters();
        foreach (self::chunksOf($keys, $batch) as $chunk) {
            $records = $kernel->locks->withReadLock($dbname, function () use ($kernel, $dbname, $chunk) {
                return $kernel->segments->dbExists($dbname) ? $kernel->findFilter->selectRecords($dbname, ['key' => $chunk]) : [];
            });
            foreach ($records as $key => $record) {
                // Changed since the keys were taken: still a match?
                if ($single !== null ? !\noneDB\Internal\Query\Matcher::matchesGroup($record, $single)
                    : $needWhere && !\noneDB\Internal\Query\Matcher::matchesWhereLogic($record, $where, $orWhere)) {
                    continue;
                }
                if ($needAdvanced && !$this->matchesAdvancedFilters($record)) {
                    continue;
                }
                yield $key => $this->projectOne($record);
            }
        }
    }

    /**
     * The order of every match: the matches stream through SortRuns, which holds their sort columns (applySort()'s)
     * and keys, now, under the shared lock the caller holds (a generator would scan once its first key is asked for,
     * after the lock is gone). The keys come after it is released, through the runs, after offset() and limit().
     */
    private function sortedKeys(): \Generator
    {
        $runs = new \noneDB\Internal\Storage\SortRuns(array_column($this->sortKeys, 'order'));
        $fields = array_column($this->sortKeys, 'field');
        $this->eachMatch(function ($key, array $record) use ($runs, $fields) {
            if ($this->distanceConfig !== null) {
                $record = $this->applyDistanceCalculation([$record])[0];
            }
            $columns = [];
            foreach ($fields as $field) {
                [$columns[], $columns[]] = \noneDB\Internal\Query\Values::sortKey($record[$field] ?? \noneDB\Internal\Query\Values::fieldValue($record, $field));
            }
            $runs->add($columns, $key);
        }, true);
        return self::keysOfRuns($runs, $this->offsetCount, $this->limitCount);
    }

    /**
     * The keys of a sort's runs in order, the first $offset left out, at most $limit: no database file is read
     * @return \Generator
     */
    private static function keysOfRuns(\noneDB\Internal\Storage\SortRuns $runs, int $offset, ?int $limit): \Generator
    {
        $left = $limit ?? PHP_INT_MAX;
        foreach ($runs->keys() as $key) {
            if ($left <= 0) {
                return;
            }
            if ($offset > 0) {
                $offset--;
                continue;
            }
            $left--;
            yield $key;
        }
    }

    /**
     * Lists of up to $size keys from a list or a generator of keys
     * @return \Generator
     */
    private static function chunksOf(iterable $keys, int $size): \Generator
    {
        $chunk = [];
        foreach ($keys as $key) {
            $chunk[] = $key;
            if (count($chunk) === $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * One record as get() returns it (withDistance()'s _distance, select()/except())
     */
    private function projectOne(array $record): array
    {
        return $this->applyProjection($this->applyDistanceCalculation([$record]))[0];
    }

    /**
     * Run $fn with the records of the query, up to $size at a time (a list, in cursor() order); $fn returning false
     * stops. No lock is held while $fn runs (cursor()).
     * @throws \InvalidArgumentException for a size below 1
     */
    public function chunk(int $size, callable $fn): void
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('noneDB: chunk() needs a size of at least 1');
        }
        $records = [];
        foreach ($this->cursor($size) as $record) {
            $records[] = $record;
            if (count($records) === $size) {
                if ($fn($records) === false) {
                    return;
                }
                $records = [];
            }
        }
        if ($records !== []) {
            $fn($records);
        }
    }
}
