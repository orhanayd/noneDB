<?php

// Unique rules: the values a write brings in, the data a new rule applies to

namespace noneDB\Internal\Rules;

use noneDB\Internal\Core\WriteRejected;
use noneDB\Internal\Query\Values;
use noneDB\Internal\Storage\RecordIO;

use function array_keys, array_slice, ceil, count, crc32, in_array, is_scalar, json_encode, max, preg_match, sort,
strlen, substr;

use const JSON_PRESERVE_ZERO_FRACTION, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, SORT_NUMERIC;

/**
 * @internal
 */
final class Unique
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $globalFieldIndex;
    private $records;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->fieldIndex, $this->globalFieldIndex, $this->records, $this->segments);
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
        $this->records = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }

    /**
     * Refuse records about to be written when they bring a unique field a value another live record holds, or one
     * of them holds too. Values a record keeps are not looked up. Null and missing are not constrained. Caller
     * holds the exclusive lock (what the operation wrote so far is seen).
     * @param array $old [key => the record as read] (updates)
     * @param array $new [key => record] (updates) or [position => record] (an insert)
     * @throws WriteRejected
     */
    public function check($dbname, array $fields, array $old, array $new, bool $insert): void
    {
        foreach ($fields as $field) {
            $values = []; // valueKey => [value, changed]
            foreach ($new as $k => $record) {
                $value = Values::fieldValue($record, $field, $found);
                if (!$found || $value === null) {
                    continue;
                }
                if (!is_scalar($value)) {
                    throw new WriteRejected("unique: '{$field}' of record " . ($insert ? "#{$k}" : $k) . ' must be a scalar');
                }
                $id = Values::valueKey($value);
                if (isset($values[$id])) {
                    throw new WriteRejected("unique: '{$field}' already holds " . self::shown($value));
                }
                $was = $insert || !isset($old[$k]) ? null : Values::fieldValue($old[$k], $field, $had);
                $values[$id] = [$value, $insert || !isset($old[$k]) || !$had || $was === null || Values::valueKey($was) !== $id];
            }
            foreach ($values as $id => [$value, $changed]) {
                if (!$changed) {
                    continue;
                }
                foreach ($this->holders($dbname, $field, $value, $id) as $key) {
                    if ($insert || !isset($new[$key])) { // a record written now holds its new value (in $values)
                        throw new WriteRejected("unique: '{$field}' already holds " . self::shown($value));
                    }
                }
            }
        }
    }

    /**
     * A value as messages show it: its JSON, cut to 100 bytes (never inside a character)
     */
    private static function shown($value): string
    {
        $json = (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($json) > 100) {
            $json = substr($json, 0, 100);
            while ($json !== '' && preg_match('//u', $json) !== 1) {
                $json = substr($json, 0, -1);
            }
        }
        return $json;
    }

    /**
     * Keys of the live records whose field holds exactly this value: the shards the global field index allows,
     * each through its field index (built if missing), every candidate read and compared
     * @return int[]
     */
    private function holders($dbname, $field, $value, string $id): array
    {
        $shards = $this->segments->isSharded($dbname) ? $this->globalFieldIndex->targetShardsFromGlobalIndex($dbname, [$field => $value], true) : null;
        if ($shards === []) {
            return []; // no shard may hold it: the usual answer for a value that comes in
        }
        $present = $this->segments->listSegments($dbname);
        $keys = [];
        foreach ($shards ?? $present as $segment) {
            if ($shards !== null && !in_array($segment, $present, true)) {
                continue; // a global index may still name a removed shard
            }
            $candidates = $this->fieldIndex->segmentCandidates($dbname, $segment, [$field => $value]);
            if ($candidates === []) {
                continue;
            }
            foreach ($this->records->eachSegmentBatch($dbname, $segment, $candidates) as $batch) {
                foreach ($batch as $key => $record) {
                    $held = Values::fieldValue($record, $field, $found);
                    if ($found && $held !== null && Values::valueKey($held) === $id) {
                        $keys[] = $key;
                    }
                }
            }
        }
        return $keys;
    }

    /**
     * The records that break unique rules (setRules()): those after the first holder of each value, and those
     * holding an array. Values are compared a share at a time (by a hash of their identity) so that the values held
     * at once stay within the cache limit (or are those of one batch of records). Caller holds the exclusive lock.
     * @return array|null ['error' => message, 'violations' => count, 'keys' => up to 10 keys, ascending]; null: none
     */
    public function violations($dbname, array $fields): ?array
    {
        $broken = []; // key => true
        $first = null;
        $budget = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes();
        foreach ($fields as $field) {
            $live = 0;
            foreach ($this->segments->listSegments($dbname) as $segment) {
                $index = $this->checkpoints->readJsonlIndex($dbname, $segment);
                $live += $index === null ? 0 : \noneDB\Internal\Storage\KeyIndex::count($index);
            }
            // About 160 bytes a value held (its identity, the hash entry): as many passes as the limit needs. A
            // share is never less than the values of one batch of records: that many records are decoded at once
            // whatever the limit is, and a smaller share would only read the database more often
            $parts = $budget > 0 ? (int)ceil($live / max(RecordIO::BATCH, $budget / 320)) : 1;
            $count = count($broken);
            for ($part = 0; $part < $parts; $part++) {
                $seen = [];
                $done = false;
                foreach ($this->segments->listSegments($dbname) as $segment) {
                    if ($done) {
                        $this->cache->evictBetweenSegments();
                    }
                    $done = true;
                    foreach ($this->records->eachSegmentBatch($dbname, $segment) as $batch) {
                        foreach ($batch as $key => $record) {
                            $value = Values::fieldValue($record, $field, $found);
                            if (!$found || $value === null) {
                                continue;
                            }
                            if (!is_scalar($value)) {
                                if ($part === 0) {
                                    $broken[$key] = true;
                                }
                                continue;
                            }
                            $id = Values::valueKey($value);
                            if ($parts > 1 && crc32($id) % $parts !== $part) {
                                continue;
                            }
                            if (isset($seen[$id])) {
                                $broken[$key] = true;
                            } else {
                                $seen[$id] = true;
                            }
                        }
                    }
                }
                unset($seen);
            }
            if ($first === null && count($broken) > $count) {
                $first = $field;
            }
        }
        if ($first === null) {
            return null;
        }
        $keys = array_keys($broken);
        sort($keys, SORT_NUMERIC);
        return ['error' => "unique: '{$first}' holds a value more than once, or a value that isn't a scalar",
            'violations' => count($keys), 'keys' => array_slice($keys, 0, 10)];
    }
}
