<?php

// The order of a sort larger than memory should hold: sorted runs in temporary streams, merged (docs/QUERY.md "Cursors")

namespace noneDB\Internal\Storage;

use function array_fill, array_multisort, array_pop, array_splice, count, fclose, fopen, fread, fwrite, intdiv, is_array,
is_string, max, memory_get_usage, min, pack, restore_error_handler, rewind, serialize, set_error_handler, strlen,
unpack, unserialize;

use const SORT_ASC, SORT_DESC, SORT_NUMERIC, SORT_REGULAR;

/**
 * The keys of a sort in its order, held as rows of sort columns: [kind, value] per sort field (Values::sortKey), then
 * the key; ties are in key order (the rows come in that order: the matches of a scan). Rows are kept up to the run budget: an eighth of
 * what memory_limit leaves the process when the sort starts, at least MIN_RUN_BYTES and at most MAX_RUN_BYTES (the
 * most without a memory_limit). Past it they are sorted and written as one run to a temporary stream of PHP
 * (php://temp: a file in PHP's temporary directory, readable by this user only, removed when it is closed), and the
 * runs are merged at the end, MERGE_WIDTH at a time, through a heap of their first rows. A sort that fits in one run
 * writes nothing. The order is the query builder's applySort(): array_multisort() of the
 * same columns with SORT_REGULAR (the comparison of <=>), each reversed for desc, the key last.
 * @internal
 */
final class SortRuns
{
    /** The least and the most the rows of a run may take before it is written (estimated as PHP holds them) */
    public const MIN_RUN_BYTES = 8388608;
    public const MAX_RUN_BYTES = 268435456;
    /** Runs one merge reads at once (one row and one stream buffer each) */
    public const MERGE_WIDTH = 64;

    /** @var int[] SORT_ASC / SORT_DESC per sort field */
    private $orders;
    /** @var array[] the columns of the rows not written yet: kind and value per field, then keys */
    private $columns;
    private $bytes = 0;
    private $budget;
    /** @var resource[] runs written, each sorted */
    private $runs = [];

    /** @param string[] $orders 'asc' or 'desc' per sort field */
    public function __construct(array $orders)
    {
        $this->orders = [];
        foreach ($orders as $order) {
            $this->orders[] = $order === 'desc' ? SORT_DESC : SORT_ASC;
        }
        $this->columns = array_fill(0, 2 * count($this->orders) + 1, []);
        $this->budget = self::budget(); // @prod
        $this->budget = \noneDB\Internal\Cache\Runtime::get()->sortRunBytes ?? self::budget(); // @test
    }

    /**
     * What the rows of a run may take: an eighth of what memory_limit leaves the process now, within MIN_RUN_BYTES and
     * MAX_RUN_BYTES; MAX_RUN_BYTES without a memory_limit
     */
    public static function budget(): int
    {
        $limit = 2 * \noneDB\Internal\Cache\CacheManager::memoryLimitHalf();
        if ($limit === 0) {
            return self::MAX_RUN_BYTES;
        }
        return min(self::MAX_RUN_BYTES, max(self::MIN_RUN_BYTES, intdiv($limit - memory_get_usage(), 8)));
    }

    /**
     * One row: the sort columns of a record ([kind, value] per field, in the order of the sort) and its key
     */
    public function add(array $columns, int $key): void
    {
        $bytes = 48; // its key, and the slots of its columns
        foreach ($columns as $i => $value) {
            $this->columns[$i][] = $value;
            $bytes += is_string($value) ? 56 + strlen($value) : 16;
        }
        $this->columns[count($columns)][] = $key;
        \noneDB\Internal\Cache\Runtime::get()->indexStats['sortRows']++; // @test
        $this->bytes += $bytes;
        if ($this->bytes >= $this->budget) {
            $this->runs[] = $this->writeRun($this->sortedRows());
        }
    }

    /**
     * The keys in the order of the sort
     * @return \Generator
     */
    public function keys(): \Generator
    {
        if ($this->runs === []) {
            // One run: its keys, sorted in memory
            yield from $this->sortColumns()[2 * count($this->orders)];
            return;
        }
        if ($this->columns[2 * count($this->orders)] !== []) {
            $this->runs[] = $this->writeRun($this->sortedRows());
        }
        while (count($this->runs) > self::MERGE_WIDTH) {
            $merged = array_splice($this->runs, 0, self::MERGE_WIDTH);
            $this->runs[] = $this->writeRun($this->merge($merged));
        }
        foreach ($this->merge($this->runs) as $row) {
            yield $row[count($row) - 1];
        }
    }

    /**
     * The columns of the rows not written yet, sorted (and taken out)
     * @return array[] kind, value, ... per field, then keys
     */
    private function sortColumns(): array
    {
        $columns = $this->columns;
        $this->columns = array_fill(0, count($columns), []);
        $this->bytes = 0;
        $fields = count($this->orders);
        $last = 2 * $fields;
        $arguments = [];
        for ($f = 0; $f < $fields; $f++) {
            $arguments[] = &$columns[2 * $f];
            $arguments[] = $this->orders[$f];
            $arguments[] = SORT_REGULAR;
            $arguments[] = &$columns[2 * $f + 1];
            $arguments[] = $this->orders[$f];
            $arguments[] = SORT_REGULAR;
        }
        $arguments[] = &$columns[$last];
        $arguments[] = SORT_ASC;
        $arguments[] = SORT_NUMERIC;
        array_multisort(...$arguments);
        return $columns;
    }

    /**
     * The rows not written yet, sorted (and taken out)
     * @return \Generator rows [kind, value, ..., key]
     */
    private function sortedRows(): \Generator
    {
        $columns = $this->sortColumns();
        $last = 2 * count($this->orders);
        foreach ($columns[$last] as $i => $key) {
            $row = [];
            for ($c = 0; $c < $last; $c++) {
                $row[] = $columns[$c][$i];
            }
            $row[] = $key;
            yield $row;
        }
    }

    /**
     * Write rows (in order) as one run: each its serialize()d bytes after their length (4 bytes, big-endian)
     * @return resource the run, at its start
     */
    private function writeRun(iterable $rows)
    {
        $run = fopen('php://temp/maxmemory:0', 'w+b');
        if ($run === false) {
            throw new \RuntimeException('noneDB: cannot open a temporary file for a sort');
        }
        $buffer = '';
        try {
            foreach ($rows as $row) {
                $bytes = serialize($row);
                $buffer .= pack('N', strlen($bytes)) . $bytes;
                if (strlen($buffer) >= 65536) {
                    $this->writeBytes($run, $buffer);
                    $buffer = '';
                }
            }
            $this->writeBytes($run, $buffer);
        } catch (\Throwable $e) {
            fclose($run);
            throw $e;
        }
        rewind($run);
        \noneDB\Internal\Cache\Runtime::get()->indexStats['sortRuns']++; // @test
        return $run;
    }

    /** @param resource $run */
    private function writeBytes($run, string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        $written = fwrite($run, $bytes); // @prod
        $written = \noneDB\Internal\Cache\Runtime::get()->writeFn !== null ? (\noneDB\Internal\Cache\Runtime::get()->writeFn)($run, $bytes, 'php://temp') : fwrite($run, $bytes); // @test
        if ($written !== strlen($bytes)) {
            throw new \RuntimeException('noneDB: cannot write a temporary file for a sort (is the disk full?)');
        }
    }

    /**
     * The next row of a run, or null at its end
     * @param resource $run
     */
    private static function readRow($run): ?array
    {
        $length = fread($run, 4);
        if ($length === '' || $length === false) {
            return null;
        }
        $size = strlen($length) === 4 ? unpack('N', $length)[1] : 0;
        $bytes = $size > 0 ? fread($run, $size) : false;
        $row = false;
        if (is_string($bytes)) {
            // Bytes this process wrote: damaged ones are this error, not a notice of unserialize()
            set_error_handler(function () {
                return true;
            });
            try {
                $row = unserialize($bytes, ['allowed_classes' => false]);
            } finally {
                restore_error_handler();
            }
        }
        if (!is_array($row)) {
            throw new \RuntimeException('noneDB: a temporary file of a sort could not be read back');
        }
        return $row;
    }

    /**
     * The rows of sorted runs in one order: a binary heap of the runs by their first rows, so a row costs about
     * log2(runs) comparisons. (A run is closed, and its file removed, when nothing holds it any more.)
     * @param resource[] $runs
     * @return \Generator
     */
    private function merge(array $runs): \Generator
    {
        $heads = [];
        $heap = [];
        foreach ($runs as $i => $run) {
            $heads[$i] = self::readRow($run);
            if ($heads[$i] !== null) {
                $heap[] = $i;
            }
        }
        for ($n = intdiv(count($heap), 2) - 1; $n >= 0; $n--) {
            $this->siftDown($heap, $heads, $n);
        }
        while ($heap !== []) {
            $top = $heap[0];
            yield $heads[$top];
            $heads[$top] = self::readRow($runs[$top]);
            if ($heads[$top] === null) {
                $last = array_pop($heap);
                if ($heap === []) {
                    return;
                }
                $heap[0] = $last;
            }
            $this->siftDown($heap, $heads, 0);
        }
    }

    /** Move the run at $at of the heap down to where its first row belongs */
    private function siftDown(array &$heap, array $heads, int $at): void
    {
        $count = count($heap);
        while (true) {
            $least = $at;
            foreach ([2 * $at + 1, 2 * $at + 2] as $child) {
                if ($child < $count && $this->compare($heads[$heap[$child]], $heads[$heap[$least]]) < 0) {
                    $least = $child;
                }
            }
            if ($least === $at) {
                return;
            }
            [$heap[$at], $heap[$least]] = [$heap[$least], $heap[$at]];
            $at = $least;
        }
    }

    /** array_multisort()'s order of two rows: <=> per column, reversed for desc, then the key */
    private function compare(array $a, array $b): int
    {
        foreach ($this->orders as $f => $order) {
            $c = $a[2 * $f] <=> $b[2 * $f];
            if ($c === 0) {
                $c = $a[2 * $f + 1] <=> $b[2 * $f + 1];
            }
            if ($c !== 0) {
                return $order === SORT_DESC ? -$c : $c;
            }
        }
        $last = 2 * count($this->orders);
        return $a[$last] <=> $b[$last];
    }
}
