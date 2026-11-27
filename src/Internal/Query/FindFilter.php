<?php

// Filters of find(), update() and delete(): normalization and the records they select

namespace noneDB\Internal\Query;

use noneDB\Internal\Storage\Segments;

use function array_chunk, array_fill_keys, array_flip, array_key_exists, array_values, count, is_array, is_int, is_string, preg_match,
sort;

/**
 * @internal
 */
final class FindFilter
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $globalFieldIndex;
    private $planner;
    private $records;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->fieldIndex, $this->globalFieldIndex, $this->planner, $this->records, $this->segments);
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
        $this->cache = null;
        $this->checkpoints = null;
        $this->fieldIndex = null;
        $this->globalFieldIndex = null;
        $this->planner = null;
        $this->records = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }


    /**
     * The filter parameter of find(), count(), sum(), ...: 0, null (all records) and arrays are filters,
     * anything else is invalid (null)
     * @return array|null
     */
    public function normalizeFilter($filter)
    {
        if ($filter === null || is_int($filter)) {
            return [];
        }
        return is_array($filter) ? $filter : null;
    }

    // ==========================================
    // FILTER MATCHING (find / update / delete)
    // ==========================================

    /**
     * Normalize a "key" filter value to a list of int keys (invalid values match nothing)
     * @return array
     */
    public static function normalizeKeyFilter($value)
    {
        $values = is_array($value) ? $value : [$value];
        $keys = [];
        foreach ($values as $v) {
            if (is_int($v)) {
                $k = $v;
            } elseif (is_string($v) && preg_match('/\A(0|[1-9][0-9]*)\z/', $v)) { // \z: "5\n" is not 5
                $k = (int)$v;
            } else {
                continue;
            }
            if ($k >= 0 && !isset($keys[$k])) {
                $keys[$k] = $k;
            }
        }
        return array_values($keys);
    }

    /**
     * True when a filter selects by a list of record keys: a plain "key" entry (find() keeps its order). An
     * operator spec on "key" is a condition like any other.
     */
    public static function hasKeyList(array $filters)
    {
        return array_key_exists('key', $filters) && (!is_array($filters['key']) || !Matcher::isOperatorSpec($filters['key']));
    }

    /**
     * Records matching $filters, in key order (or in the order of a "key" filter)
     * @return array [key => record]
     */
    public function selectRecords($dbname, array $filters)
    {
        $result = [];
        foreach ($this->segmentMatches($dbname, $filters) as $records) {
            $result += $records;
        }
        if (count($result) > 1 && self::hasKeyList($filters)) {
            $ordered = [];
            foreach (self::normalizeKeyFilter($filters['key']) as $key) {
                if (isset($result[$key])) {
                    $ordered[$key] = $result[$key];
                }
            }
            return $ordered;
        }
        return $result;
    }

    /**
     * The records matching $filters one segment at a time: yields segment id (null: a single-layout database)
     * => [key => record], in key order (a "key" filter: in its order within the segment). Once the consumer is
     * done with a segment the cache may drop what it loaded (evictBetweenSegments()), so a write by filter
     * over a large database holds one segment's records. Caller holds the lock.
     * One generator per kind of filter: a generator's frame lives on the heap with a slot for every variable and
     * temporary of its function, so each holds what its own path needs and no more.
     * @return \Generator
     */
    public function segmentMatches($dbname, array $filters)
    {
        if (array_key_exists('key', $filters) && self::hasKeyList($filters)) {
            return $this->keyListMatches($dbname, $filters);
        }
        [$plain, $conditions] = Matcher::compileFacade($filters);
        return $conditions === [] ? $this->plainMatches($dbname, $plain) : $this->plannedMatches($dbname, $filters, $plain, $conditions);
    }
    /**
     * segmentMatches() of a filter with a key list
     * @return \Generator
     */
    private function keyListMatches($dbname, array $filters)
    {
        $bySegment = [];
        foreach (self::normalizeKeyFilter($filters['key']) as $key) {
            $segment = $this->segments->segmentForKey($dbname, $key);
            if ($segment !== false) {
                $bySegment[$segment === null ? '' : $segment][] = $key;
            }
        }
        unset($filters['key']);
        $compiled = $filters === [] ? null : Matcher::compileFacade($filters);
        $done = false; // a segment was read: the cache may drop what it loaded before the next one (not after the last)
        foreach ($bySegment as $segment => $keys) {
            if ($done) {
                $this->cache->evictBetweenSegments();
            }
            $done = true;
            $segment = $segment === '' ? null : (int)$segment;
            foreach (array_chunk($keys, \noneDB\Internal\Storage\RecordIO::BATCH) as $chunk) {
                // In the order of the filter's keys
                $found = $this->records->readSegmentRecords($dbname, $segment, $chunk);
                $matches = [];
                foreach ($chunk as $key) {
                    if (isset($found[$key]) && ($compiled === null || Matcher::matches($found[$key], $compiled))) {
                        $matches[$key] = $found[$key];
                    }
                }
                unset($found);
                if (!empty($matches)) {
                    yield $segment => $matches;
                }
            }
        }
    }

    /**
     * segmentMatches() of top-level fields compared with === (the common filter): the shards the global field
     * indexes allow and the usable field indexes, found once; per segment the candidates of those indexes
     * @return \Generator
     */
    private function plainMatches($dbname, array $plain)
    {
        $files = $this->segments->files($dbname, Segments::INDEXES | Segments::SHARDS);
        if (($files & (Segments::INDEXES << 1)) === 0) {
            // No index at all: every segment is read (and no index service is made to learn that)
            $targets = null;
            $usable = [];
        } else {
            // (a database without shards has no global index, and makes no service for one)
            $targets = ($files & (Segments::SHARDS << 1)) !== 0 ? $this->globalFieldIndex->targetShardsFromGlobalIndex($dbname, $plain) : null;
            if ($targets === []) {
                return; // no segment can hold a match: none is listed
            }
            $usable = $this->fieldIndex->indexedFilters($dbname, $plain);
        }
        $done = false;
        foreach ($targets === null ? $this->segments->listSegments($dbname) : $this->allowedSegments($dbname, array_fill_keys($targets, true)) as $segment) {
            if ($done) {
                $this->cache->evictBetweenSegments();
                $done = false;
            }
            $keyIndex = null;
            $candidates = null;
            if ($usable !== []) {
                $keyIndex = $this->checkpoints->readJsonlIndex($dbname, $segment);
                $candidates = $this->fieldIndex->segmentCandidates($dbname, $segment, $usable, $keyIndex);
                if ($candidates === []) {
                    continue;
                }
            }
            foreach ($this->records->eachSegmentBatch($dbname, $segment, $candidates, $keyIndex) as &$batch) {
                $matches = [];
                foreach ($batch as $key => $record) {
                    foreach ($plain as $field => $value) {
                        if (!array_key_exists($field, $record) || $record[$field] !== $value) {
                            continue 2;
                        }
                    }
                    $matches[$key] = $record;
                }
                $batch = null; // the records that don't match go before the caller writes the matches
                if (!empty($matches)) {
                    yield $segment => $matches;
                }
            }
            unset($batch);
            $done = true;
        }
    }

    /**
     * segmentMatches() of a filter with operators, paths or groups: by its plan
     * @return \Generator
     */
    private function plannedMatches($dbname, array $filters, array $plain, array $conditions)
    {
        $plan = Planner::groupPlan($filters);
        // Shards the plan allows (global field indexes, key ranges; null: every segment)
        $shards = $this->planner->planShards($dbname, $plan);
        if ($shards === []) {
            return; // no segment can hold a match: none is listed
        }
        $plan = $this->planner->resolvePlan($dbname, $plan);
        $done = false;
        foreach ($shards === null ? $this->segments->listSegments($dbname) : $this->allowedSegments($dbname, $shards) as $segment) {
            if ($done) {
                $this->cache->evictBetweenSegments();
                $done = false;
            }
            $keyIndex = null;
            $candidates = null;
            if ($plan[0] !== 'any') {
                $keyIndex = $this->checkpoints->readJsonlIndex($dbname, $segment);
                $candidates = $this->planner->planCandidates($dbname, $segment, $plan, $keyIndex);
                if ($candidates === []) {
                    continue;
                }
            }
            foreach ($this->records->eachSegmentBatch($dbname, $segment, $candidates, $keyIndex) as &$batch) {
                $matches = [];
                foreach ($batch as $key => $record) {
                    foreach ($plain as $field => $value) {
                        if (!array_key_exists($field, $record) || $record[$field] !== $value) {
                            continue 2;
                        }
                    }
                    if (Matcher::matchesGroup($record, $conditions)) {
                        $matches[$key] = $record;
                    }
                }
                $batch = null; // the records that don't match go before the caller writes the matches
                if (!empty($matches)) {
                    yield $segment => $matches;
                }
            }
            unset($batch);
            $done = true;
        }
    }

    /**
     * The allowed shards that exist (a global index may still name a removed one), in key order
     * @param array $shards shard id => true
     */
    private function allowedSegments($dbname, array $shards): array
    {
        $present = array_flip($this->segments->listSegments($dbname));
        $segments = [];
        foreach ($shards as $shard => $allowed) {
            if (isset($present[$shard])) {
                $segments[] = $shard;
            }
        }
        sort($segments);
        return $segments;
    }
}
