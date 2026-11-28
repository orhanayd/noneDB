<?php

// Field indexes

namespace noneDB\Internal\Index;

use noneDB\Internal\Storage\Segments;

use function abs, array_fill_keys, array_flip, array_intersect, array_intersect_key, array_key_exists, array_keys,
array_map, array_merge, array_multisort, array_slice, array_sum, array_unique, array_values, bin2hex,
clearstatcache, count, fclose, fgets, file_exists, file_get_contents, filesize, fopen, fread, fseek, fstat, hex2bin,
in_array, intdiv, is_array, is_float, is_int, is_nan, is_null, is_numeric, is_scalar, is_string, json_decode,
ksort, max, random_bytes, sort, strcmp, strlen, strpos, substr, time, unpack;

use const SORT_NUMERIC, SORT_STRING;

/**
 * @internal
 */
final class FieldIndex
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $fieldIndexCache;
    private $fieldIndexEnabled;
    private $indexCache;
    private $verifiedIndexes;
    private $cacheGrew;
    private $cacheTick;
    private $cacheTouch;
    private $indexStats; // @test
    private $metrics;
    private $multiLock;
    private $noWrites;
    private $sessionCounter;
    private $cache;
    private $checkpoints;
    private $globalFieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $records;
    private $rtree;
    private $secondary;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->globalFieldIndex, $this->io, $this->layout, $this->locks, $this->records, $this->rtree, $this->secondary, $this->segments);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $k = $this->k;
        $rt = $this->rt;
        $this->fieldIndexCache = &$k->fieldIndexCache;
        $this->fieldIndexEnabled = &$k->fieldIndexEnabled;
        $this->indexCache = &$k->indexCache;
        $this->verifiedIndexes = &$k->verifiedIndexes;
        $this->cacheGrew = &$rt->cacheGrew;
        $this->sessionCounter = &$rt->sessionCounter;
        $this->cacheTick = &$rt->cacheTick;
        $this->cacheTouch = &$rt->cacheTouch;
        $this->indexStats = &$rt->indexStats; // @test
        $this->metrics = &$rt->metrics;
        $this->multiLock = &$rt->multiLock;
        $this->noWrites = &$rt->noWrites;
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
        $this->globalFieldIndex = null;
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->records = null;
        $this->rtree = null;
        $this->secondary = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }

    // ==========================================
    // FIELD INDEXES
    // ==========================================
    // Which fields are indexed is recorded in indexes.json of the active generation
    // ({"kind":"indexes","v":1,"fields","spatial","spatialOptions"}). A segment's field index
    // indexes/{seg}.{token}.fx (paged, docs/STORAGE_FORMAT.md §6.5.1) maps the exact identity of a value
    // (valueKey(): "n", "t", "f", "i42", "d<hex double>", "sAnkara") to the keys that hold it; in memory:
    //   ['b' => ['n' => [2, 4], 'f' => 10, 'i-3' => [1, 9], 'i42' => 7, 'sAnkara' => 3, 'sIstanbul' => [0, 5, 9]], 's', 'e', ...]
    // Buckets are exact (1, 1.0, "1" and true are different values, as for ===) and don't depend on the
    // precision, serialize_precision or locale settings. Values that are arrays are not indexed. The
    // global field index indexes/{token}.gfx of a sharded database (GlobalFieldIndex) holds a filter of each
    // shard's values as of its covered bytes (§6.5.2); a shard's newer lines are checked directly.


    public function getIndexManifestPath($dbname)
    {
        return $this->layout->genPath($dbname, 'indexes.json');
    }

    /**
     * Indexed fields of a database: ['fields', 'spatial', 'spatialOptions']. No file: no indexes; a file
     * that doesn't decode (zero-length after a power loss) is derived from the index files' headers.
     */
    public function getIndexManifest($dbname)
    {
        $path = $this->getIndexManifestPath($dbname);
        if (isset($this->fieldIndexCache[$path])) {
            $this->cacheTouch[$path] = ++$this->cacheTick;
            return $this->fieldIndexCache[$path];
        }
        // Whether the file is there is what the generation's optional files say (looked for once, Segments::has())
        $content = $this->segments->has($dbname, Segments::INDEXES) ? @file_get_contents($path) : false;
        $manifest = $content === false ? [] : json_decode($content, true);
        if (!is_array($manifest) || ($content !== false && ($manifest['kind'] ?? null) !== 'indexes')) {
            $manifest = $this->deriveIndexManifest($dbname);
        }
        $manifest = [
            'fields' => array_values(array_unique(array_map('strval', $manifest['fields'] ?? []))),
            'spatial' => array_values(array_unique(array_map('strval', $manifest['spatial'] ?? []))),
            'spatialOptions' => is_array($manifest['spatialOptions'] ?? null) ? $manifest['spatialOptions'] : [],
        ];
        $this->fieldIndexCache[$path] = $manifest;
        $this->cacheGrew = true;
        return $manifest;
    }

    public function saveIndexManifest($dbname, array $manifest)
    {
        $file = [
            'kind' => 'indexes',
            'v' => 1,
            'fields' => array_values(array_unique($manifest['fields'] ?? [])),
            'spatial' => array_values(array_unique($manifest['spatial'] ?? [])),
        ];
        $file['spatialOptions'] = array_intersect_key($manifest['spatialOptions'] ?? [], array_flip($file['spatial']));
        $path = $this->getIndexManifestPath($dbname);
        if (empty($file['fields']) && empty($file['spatial'])) {
            if (!$this->io->fsUnlink($path) && file_exists($path)) {
                // still there: it would go on listing indexes whose files are gone
                throw new \RuntimeException("noneDB: failed to remove the index list of database '{$dbname}'");
            }
        } elseif (!$this->io->atomicWrite($path, $file, false, 'durable')) {
            throw new \RuntimeException("noneDB: failed to write index list of database '{$dbname}'");
        }
        $this->fieldIndexCache[$path] = ['fields' => $file['fields'], 'spatial' => $file['spatial'],
            'spatialOptions' => $file['spatialOptions']];
        $this->segments->noteFile($dbname, Segments::INDEXES, !empty($file['fields']) || !empty($file['spatial']));
    }

    /**
     * An index list that doesn't decode: the fields named in the headers of the generation's .fx/.rx files
     */
    public function deriveIndexManifest($dbname)
    {
        $fields = [];
        $spatial = [];
        $options = [];
        $gen = $this->layout->genDir($dbname);
        foreach (array_merge($this->segments->listFilesWithPrefix($gen . 'indexes/', '/\.fx$/'), $this->segments->listFilesWithPrefix($gen . 'spatial/', '/\.rx$/')) as $file) {
            $header = $this->secondary->readSecondaryHeader($file);
            if (!is_array($header) || !isset($header['field']) || !is_string($header['field'])) {
                continue;
            }
            if (substr($file, -3) === '.fx') {
                $fields[] = $header['field'];
            } else {
                $spatial[] = $header['field'];
                if (isset($header['ns'])) {
                    $options[$header['field']] = ['nodeSize' => (int)$header['ns']];
                }
            }
        }
        return ['fields' => array_values(array_unique($fields)), 'spatial' => array_values(array_unique($spatial)), 'spatialOptions' => $options];
    }

    /**
     * Path of a segment's field index
     */
    public function getFieldIndexPath($dbname, $field, $shardId = null)
    {
        return $this->secondary->secondaryPath($dbname, 'fx', $field, $shardId);
    }

    /**
     * True if a value can be stored in a field index
     */
    public function isIndexableValue($value)
    {
        return is_scalar($value) || is_null($value);
    }

    /**
     * An empty field index. Besides its buckets 'b' (covering the data bytes [0, s)): 'file', the write token of
     * the .fx file whose body is exactly these buckets (null: none); 'idsAt', the data bytes since which the set
     * of bucket ids is this one (null: unknown)
     */
    public function newFieldIndex($field)
    {
        return ['kind' => 'fx', 'field' => (string)$field, 's' => 0, 'ck' => -1, 'e' => null, 'b' => [], 'mk' => -1,
            'rev' => null, 'views' => null, 'bytes' => 0, 'file' => null, 'idsAt' => null];
    }

    /**
     * Build a segment's field index from its data (covers the key index's bytes)
     * @return array
     */
    public function buildSegmentFieldIndex($dbname, $shardId, $field)
    {
        $key = $this->secondary->keyIndexWithEpoch($dbname, $shardId);
        $index = $this->newFieldIndex($field);
        // fieldIndexApply() inlined: every key occurs once, so a value is only ever added. A value of one key costs
        // no array: when every value differs, those would be most of the memory
        $field = (string)$field;
        $path = strpos($field, '.') !== false; // read as a path (Values::fieldValue()); other names: the top-level key
        $buckets = [];
        $lists = [];
        foreach ($this->records->eachSegmentBatch($dbname, $shardId) as $batch) {
            foreach ($batch as $k => $record) {
                $k = (int)$k;
                if ($k > $index['mk']) {
                    $index['mk'] = $k;
                }
                if ($path) {
                    $value = \noneDB\Internal\Query\Values::fieldValue($record, $field, $has);
                    if (!$has) {
                        continue;
                    }
                } elseif (!isset($record[$field]) && !array_key_exists($field, $record)) {
                    continue;
                } else {
                    $value = $record[$field];
                }
                if (is_string($value)) {
                    $bucket = 's' . $value;
                } elseif (is_scalar($value) || $value === null) {
                    $bucket = \noneDB\Internal\Query\Values::valueKey($value);
                } else {
                    continue;
                }
                if (isset($lists[$bucket])) {
                    $lists[$bucket][] = $k;
                } elseif (isset($buckets[$bucket])) {
                    $lists[$bucket] = [$buckets[$bucket], $k];
                } else {
                    $buckets[$bucket] = $k;
                }
            }
        }
        foreach ($lists as $bucket => $keys) {
            $buckets[$bucket] = $keys;
        }
        $index['b'] = $buckets;
        $index['mk'] = $key === null ? -1 : max($index['mk'], \noneDB\Internal\Storage\KeyIndex::maxKey($key));
        $index['s'] = $key === null ? 0 : (int)$key['s'];
        $index['e'] = $key === null ? null : $key['e'];
        $index['rev'] = null;
        return $index;
    }

    /**
     * Apply one data line to a field index: the key now holds $record (null: deleted). A key leaving a bucket list
     * is noted in $drop (bucket => key => true) and stays in the list until dropKeys() (the end of the replay)
     * takes the noted keys out of each list at once: k keys out of a list of n cost n + k, not k × n. Until then
     * a list only grows, so a noted key that comes back to its bucket is still there.
     */
    private function fieldIndexApply(array &$index, $key, $record, array &$drop)
    {
        $field = $index['field'];
        $value = $record === null ? null : \noneDB\Internal\Query\Values::fieldValue($record, $field, $has);
        $new = $record !== null && $has && $this->isIndexableValue($value) ? \noneDB\Internal\Query\Values::valueKey($value) : null;
        if ($key > $index['mk']) {
            // A key never seen: nothing to remove
            $index['mk'] = $key;
            if ($new !== null) {
                $this->fieldIndexAdd($index, $new, $key);
                if ($index['rev'] !== null) {
                    $index['rev'][$key] = $new;
                }
            }
            return;
        }
        if ($index['rev'] === null) {
            $rev = [];
            foreach ($index['b'] as $bucket => $keys) {
                foreach ((array)$keys as $k) {
                    $rev[$k] = (string)$bucket;
                }
            }
            $index['rev'] = $rev;
        }
        $old = $index['rev'][$key] ?? null;
        if ($old === $new) {
            return; // the value didn't change: nothing to do
        }
        if ($old !== null) {
            $index['file'] = null;
            $keys = $index['b'][$old];
            if (is_int($keys)) {
                unset($index['b'][$old]);
                $index['views'] = null;
                $index['idsAt'] = null;
            } else {
                $drop[$old][$key] = true;
                if (count($drop[$old]) === count($keys)) {
                    $index['idsAt'] = null; // every key of the list is gone: the bucket ids changed on the way
                }
            }
            unset($index['rev'][$key]);
        }
        if ($new !== null) {
            if (isset($drop[$new][$key])) {
                unset($drop[$new][$key]); // back in the list it never left
            } else {
                $this->fieldIndexAdd($index, $new, $key);
            }
            $index['rev'][$key] = $new;
        }
    }

    /**
     * Take the keys a replay noted (fieldIndexApply()) out of their bucket lists, each list once: a bucket of one key
     * is the key itself, an empty one goes
     */
    private function dropKeys(array &$index, array $drop)
    {
        foreach ($drop as $bucket => $gone) {
            $this->indexStats['bucketMoves'] += count($index['b'][$bucket]); // @test
            $keys = []; // a loop: array_flip() would hold about five times the list's memory for a moment
            foreach ($index['b'][$bucket] as $key) {
                if (!isset($gone[$key])) {
                    $keys[] = $key;
                }
            }
            if (count($keys) > 1) {
                $index['b'][$bucket] = $keys;
            } elseif ($keys !== []) {
                $index['b'][$bucket] = $keys[0];
            } else {
                unset($index['b'][$bucket]);
                $index['views'] = null;
                $index['idsAt'] = null;
            }
        }
    }

    private function fieldIndexAdd(array &$index, $bucket, $key)
    {
        $index['file'] = null;
        if (!isset($index['b'][$bucket])) {
            $index['b'][$bucket] = $key;
            $index['views'] = null;
            $index['idsAt'] = null;
        } elseif (is_int($index['b'][$bucket])) {
            $index['b'][$bucket] = [$index['b'][$bucket], $key];
        } else {
            $index['b'][$bucket][] = $key;
        }
    }

    /**
     * A segment's field index, current (the data lines after the bytes it covers are replayed). Null when
     * there is none that fits the segment (missing, of another epoch, damaged): see ensureSegmentFieldIndex.
     * @return array|null
     */
    private function readFieldIndex($dbname, $field, $shardId = null, $path = null, $key = null)
    {
        // The segment's key index (currentKeyIndex() inlined: this is the hot path of every lookup)
        if ($key === null) {
            $dataPath = $this->segments->segDataPath($dbname, $shardId);
            $key = isset($this->verifiedIndexes[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)]) ? ($this->indexCache[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)] ?? null) : null;
            if ($key !== null) {
                $this->metrics['hits']++;
            } elseif (($key = $this->checkpoints->readJsonlIndex($dbname, $shardId)) === null) {
                return null;
            }
        }
        $path = $path ?? $this->getFieldIndexPath($dbname, $field, $shardId);
        $this->cacheTouch[$path] = ++$this->cacheTick;
        if (isset($this->fieldIndexCache[$path])) {
            $index = $this->fieldIndexCache[$path];
            if ($index['s'] === (int)$key['s'] && $index['e'] === $key['e'] && $index['e'] !== null) {
                $this->metrics['hits']++;
                if (isset($index['due']) && $this->noWrites === 0 && $this->multiLock === 0) {
                    unset($index['due'], $this->fieldIndexCache[$path]['due']); // a checkpoint a read-only load put off
                    if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'fx', $field, $index)) {
                        $this->fieldIndexCache[$path]['due'] = true;
                    }
                    return $this->fieldIndexCache[$path];
                }
                return $index; // the usual case: nothing written since
            }
            if ($index['e'] !== null && $index['e'] === $key['e'] && $index['s'] <= (int)$key['s']) {
                $this->metrics['hits']++;
                if ($index['s'] < (int)$key['s']) {
                    unset($this->fieldIndexCache[$path], $index['due']); // sole owner while it changes
                    $this->replayFieldIndex($dbname, $shardId, $index, (int)$key['s']);
                    $this->fieldIndexCache[$path] = $index;
                    if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'fx', $field, $index)) {
                        $this->fieldIndexCache[$path]['due'] = true;
                    }
                }
                return $this->fieldIndexCache[$path];
            }
            unset($this->fieldIndexCache[$path]);
        }
        $this->metrics['misses']++;
        $file = $this->secondary->readSecondaryFile($path);
        if ($file === null || ($file[0]['v'] ?? null) !== self::version($field) || !$this->secondary->secondaryFits($dbname, $shardId, $file[0], 'fx', $field)) {
            return null;
        }
        $buckets = $this->decodeFieldIndexBody($file[0], $file[1]);
        if ($buckets === null) {
            return null;
        }
        unset($this->fieldIndexCache[$path . '#pg']); // the whole index replaces its pages
        $index = $this->newFieldIndex($field);
        $index['b'] = $buckets;
        $index['s'] = $file[0]['s'];
        $index['ck'] = $file[0]['s'];
        $index['e'] = $file[0]['e'];
        $index['mk'] = (int)($file[0]['mk'] ?? -1);
        $index['bytes'] = strlen($file[1]);
        $index['file'] = $file[0]['w'];
        $index['idsAt'] = $file[0]['s'];
        $this->replayFieldIndex($dbname, $shardId, $index, (int)$key['s']);
        $this->fieldIndexCache[$path] = $index;
        $this->cacheGrew = true;
        if ($this->secondary->maybeSecondaryReaderCheckpoint($dbname, $shardId, 'fx', $field, $index)) {
            $this->fieldIndexCache[$path]['due'] = true;
        }
        return $this->fieldIndexCache[$path];
    }

    public function replayFieldIndex($dbname, $shardId, array &$index, $to)
    {
        $drop = [];
        foreach ($this->secondary->segmentTail($dbname, $shardId, $index['s'], $to) as [$k, $record]) {
            $this->indexStats['tailRows']++; // @test
            $this->fieldIndexApply($index, $k, $record, $drop);
        }
        $this->dropKeys($index, $drop);
        $index['s'] = $to;
    }

    /**
     * Write a field index checkpoint (exclusive lock or a reader: the content is the data's)
     */
    public function writeFieldIndex($dbname, $field, array &$index, $shardId = null)
    {
        if ($index['e'] === null) {
            return false;
        }
        $path = $this->getFieldIndexPath($dbname, $field, $shardId);
        $crc = $this->checkpoints->segmentCrc($this->segments->segDataPath($dbname, $shardId), (int)$index['s']);
        if ($crc === null) {
            return false;
        }
        // Buckets that are still those of the file: its body (canonical, checked when it was read) is theirs
        $old = $index['file'] === null ? null : $this->secondary->readSecondaryFile($path);
        if ($old !== null && ($old[0]['w'] ?? null) === $index['file']) {
            $body = $old[1];
            [$pg, $c, $n] = [$old[0]['pg'], $old[0]['c'], $old[0]['n']];
        } else {
            $this->indexStats['bodiesBuilt']++; // @test
            self::canonicalBuckets($index['b']);
            $c = count($index['b']);
            $n = 0;
            foreach ($index['b'] as $keys) {
                $n += is_int($keys) ? 1 : count($keys);
            }
            [$body, $pg] = PagedFile::build($index['b']);
        }
        $header = ['kind' => 'fx', 'v' => self::version($field), 'field' => (string)$field, 'w' => bin2hex(random_bytes(8)), 's' => (int)$index['s'], 'e' => $index['e'], 'h' => $crc,
            'mk' => (int)$index['mk'], 'c' => $c, 'n' => $n, 'created' => time(), 'pg' => $pg];
        $this->secondary->writeSecondaryFile($dbname, $path, $header, $body);
        unset($this->fieldIndexCache[$path . '#pg']);
        $index['file'] = $header['w'];
        $index['idsAt'] = $index['idsAt'] ?? (int)$index['s'];
        $index['ck'] = (int)$index['s'];
        $index['bytes'] = strlen($body);
        $index['views'] = null;
        $this->fieldIndexCache[$path] = $index;
        $this->cacheGrew = true;
        return true;
    }

    /**
     * Buckets in the fixed order of an index file, so the file is the same whoever writes it: bucket ids
     * in byte order (ksort, in C), keys of a bucket ascending. Range queries sort their own views
     * (fieldIndexViews), so no order by value is needed here.
     */
    public static function canonicalBuckets(array &$buckets)
    {
        ksort($buckets, SORT_STRING);
        $lists = [];
        foreach ($buckets as $bucket => $keys) {
            if (is_array($keys)) {
                $lists[] = $bucket;
            }
        }
        foreach ($lists as $bucket) {
            sort($buckets[$bucket]);
        }
    }

    /**
     * The number of an "i…" or "d…" bucket
     */
    private static function bucketNumber($bucket)
    {
        if ($bucket[0] === 'i') {
            return (int)substr($bucket, 1);
        }
        $unpacked = unpack('E', (string)hex2bin(substr($bucket, 1)));
        return $unpacked === false ? 0.0 : $unpacked[1];
    }

    /**
     * Delete a field's index file of a segment. What the process holds of it is the caller's: each of them puts
     * another index in its place or drops what it holds of the database right after.
     */
    public function deleteFieldIndexFile($dbname, $field, $shardId = null)
    {
        $path = $this->getFieldIndexPath($dbname, $field, $shardId);
        clearstatcache(true, $path);
        return !file_exists($path) || $this->io->fsUnlink($path);
    }

    /**
     * Get list of indexed fields for a database
     * @return array
     */
    public function getIndexedFields($dbname)
    {
        return $this->getIndexManifest($dbname)['fields'];
    }

    /**
     * Check if a field has an index
     * @return bool
     */
    public function isFieldIndexed($dbname, $field)
    {
        return in_array((string)$field, $this->getIndexedFields($dbname), true);
    }

    /**
     * Invalidate field index cache for a database
     */
    public function invalidateFieldIndexCache($dbname)
    {
        $prefix = $this->layout->dbHome($dbname);
        foreach (array_keys($this->fieldIndexCache) as $key) {
            if (strpos($key, $prefix) === 0) {
                unset($this->fieldIndexCache[$key]);
            }
        }
    }

    /**
     * A segment's field index: the current one, or built from the data (exclusive lock). Null when none
     * can be used (the caller scans).
     * @return array|null
     */
    public function ensureSegmentFieldIndex($dbname, $shardId, $field, $path = null, $key = null)
    {
        $index = $this->readFieldIndex($dbname, $field, $shardId, $path, $key);
        if ($index !== null) {
            return $index;
        }
        if ($this->noWrites > 0 || $this->multiLock > 0) {
            return null; // checkIntegrity(), explain(), a snapshot: nothing is built, the segment is scanned
        }
        return $this->locks->withLock($dbname, true, function () use ($dbname, $shardId, $field) {
            $index = $this->readFieldIndex($dbname, $field, $shardId);
            if ($index === null) {
                $index = $this->buildSegmentFieldIndex($dbname, $shardId, $field);
                $this->writeFieldIndex($dbname, $field, $index, $shardId);
                if ($shardId !== null) {
                    $this->globalFieldIndex->updateGlobalFieldShard($dbname, $field, $shardId, $index);
                }
            }
            return $index;
        }, 'buildFieldIndex');
    }

    /**
     * Keys of a field index with exactly this value
     * @return array
     */
    public function fieldIndexKeys(array $index, $value)
    {
        $keys = $index['b'][is_string($value) ? 's' . $value : \noneDB\Internal\Query\Values::valueKey($value)] ?? [];
        return is_int($keys) ? [$keys] : $keys;
    }

    /**
     * Keys of a segment with this value through a point lookup in its paged file (§6.5.1): the pages on the
     * path to the value and the data lines after the bytes the file covers, without loading the index.
     * Null when the index is loaded, its tail is long (loading it writes a new checkpoint), or there is no
     * file that fits.
     * @return array|null
     */
    private function pointKeys($dbname, $shardId, $field, $value, $path, $key = null)
    {
        $key = $key ?? $this->checkpoints->readJsonlIndex($dbname, $shardId);
        if ($key === null) {
            return null;
        }
        $pk = $path . '#pg';
        $paged = $this->fieldIndexCache[$pk] ?? null;
        if ($paged !== null && $key['e'] !== null && ($paged['fit'] ?? null) === $key['e']) {
            $this->cacheTouch[$pk] = ++$this->cacheTick; // kept, and checked against this epoch: openPagedIndex() in short
            $this->metrics['hits']++;
        } elseif (($paged = $this->openPagedIndex($dbname, $shardId, $path, $field, $key)) === null) {
            return null;
        }
        // A long tail is replayed by loading the index, which writes a new checkpoint of it (§6.5): point
        // lookups don't leave the same lines to every new process. An index in repeated use is loaded too
        // (decided once per operation).
        $end = (int)$key['s'];
        if ($end < $paged['h']['s']
            || ($end !== $paged['h']['s'] && $this->secondary->secondaryTailIsLong($paged['h']['s'], $end, $paged['size']))) {
            return null;
        }
        if ($paged['ses'] !== $this->sessionCounter) {
            // One more operation on the pages, counted in place (the entry isn't copied); loadWholeNow() only
            // once the operations may have paid for the load
            $entries = (int)($paged['h']['c'] ?? intdiv($paged['size'], 16));
            $paged = null;
            $this->fieldIndexCache[$pk]['ses'] = $this->sessionCounter;
            $uses = ++$this->fieldIndexCache[$pk]['uses'];
            if ($uses >= 2 && $uses * self::ENTRIES_PER_LOOKUP >= $entries && $this->loadWholeNow($pk)) {
                unset($this->fieldIndexCache[$pk]);
                return null;
            }
        }
        $bucket = is_string($value) ? 's' . $value : \noneDB\Internal\Query\Values::valueKey($value);
        $found = $this->pagedLookup($path, $bucket);
        if ($found === false) {
            // Another reader replaced the file since its header was read here: once more from the new one
            $paged = $this->openPagedIndex($dbname, $shardId, $path, $field, $key);
            $found = $paged === null ? null : $this->pagedLookup($path, $bucket);
        }
        if (!is_array($found)) {
            unset($this->fieldIndexCache[$pk]); // a damaged page: the whole file is read (and rebuilt)
            return null;
        }
        $this->indexStats['pointLookups']++; // @test
        $covered = $this->fieldIndexCache[$pk]['h']['s']; // the file the pages came from (a new one after a retry)
        if ($end < $covered) {
            return null;
        }
        if ($end === $covered) {
            return $found;
        }
        // The lines after the file: the newest bucket of each key in them (null: tombstone or no indexable
        // value) and the keys of each bucket. A key in them leaves the file's answer; the keys whose newest
        // line holds this value join it. Kept with the pages and changed in place: a lookup after a write
        // takes in the lines that write added.
        $paged = null; // no copy of the entry while its tail changes
        $tail = &$this->fieldIndexCache[$pk]['tail'];
        $known = count($tail['last'] ?? []);
        if ($tail === null || $tail['to'] > $end) {
            // none yet (a file opened anew has none); or lines it took in are gone, which the dropping of a
            // database's caches at every cut rules out: never an answer from such lines
            $tail = ['to' => $covered, 'last' => [], 'by' => []];
        }
        if ($tail['to'] !== $end) {
            foreach ($this->secondary->segmentTail($dbname, $shardId, $tail['to'], $end) as [$k, $record]) {
                $this->indexStats['tailRows']++; // @test
                $held = $record === null ? null : \noneDB\Internal\Query\Values::fieldValue($record, $field, $has);
                $now = $record !== null && $has && $this->isIndexableValue($held) ? \noneDB\Internal\Query\Values::valueKey($held) : null;
                $before = $tail['last'][$k] ?? null;
                if ($before !== $now) {
                    if ($before !== null) {
                        unset($tail['by'][$before][$k]);
                        if ($tail['by'][$before] === []) {
                            unset($tail['by'][$before]);
                        }
                    }
                    if ($now !== null) {
                        $tail['by'][$now][$k] = true;
                    }
                }
                $tail['last'][$k] = $now;
            }
            $tail['to'] = $end;
            $this->fieldIndexCache[$pk]['bytes'] += 96 * (count($tail['last']) - $known);
            $this->cacheGrew = true;
        }
        $keys = [];
        foreach ($found as $k) {
            if (!array_key_exists($k, $tail['last'])) {
                $keys[] = $k;
            }
        }
        foreach ($tail['by'][$bucket] ?? [] as $k => $unused) {
            $keys[] = $k;
        }
        sort($keys);
        return $keys;
    }

    /** Entries of an .fx whose whole load costs about one paged lookup more than an array lookup (§6.5.1) */
    private const ENTRIES_PER_LOOKUP = 20;

    /** The body of an .fx in use (from its second operation) of at most this many bytes is read whole on a page miss (§6.5.1) */
    private const RAW_BODY = 262144;

    /** An .fx file of at most this many bytes is loaded whole at its first use (§6.5.1) */
    public const WHOLE_AT_FIRST_USE = 65536;

    /**
     * True when an .fx file not loaded whole is small enough to be loaded at this use, and memory allows (its
     * decoded form estimated at 16 bytes per byte of the file). Not in the process's first operation (lock
     * session): a single cold operation reads the pages it needs, decoding pays off only when more follow.
     * The size: the pages kept of it (header and body), else the file's.
     */
    private function wholeAtFirstUse($path)
    {
        if ($this->sessionCounter < 2) {
            return false;
        }
        $kept = $this->fieldIndexCache[$path . '#pg'] ?? null;
        $size = $kept === null ? @filesize($path) : $kept['at'] + $kept['size'];
        return $size !== false && $size <= self::WHOLE_AT_FIRST_USE && \noneDB\Internal\Cache\CacheManager::decodeFits(16 * $size);
    }

    /**
     * True when an .fx in repeated use should be loaded whole now, while memory allows (plan D6: hot segments
     * decoded within the budget): once its operations have paid for the load (at least two, one per
     * ENTRIES_PER_LOOKUP entries). A query that runs once, an index used now and then and a process near its
     * cache limit keep the pages.
     */
    private function loadWholeNow($key)
    {
        $entry = &$this->fieldIndexCache[$key];
        if ($entry['ses'] !== $this->sessionCounter) {
            $entry['ses'] = $this->sessionCounter;
            $entry['uses']++;
        }
        $uses = $entry['uses'];
        $size = $entry['size'];
        $header = $entry['h'];
        unset($entry);
        $entries = (int)($header['c'] ?? intdiv($size, 16));
        if ($uses < 2 || $uses * self::ENTRIES_PER_LOOKUP < $entries) {
            return false;
        }
        $held = (int)($header['n'] ?? 4 * $size);
        return \noneDB\Internal\Cache\CacheManager::decodeFits(128 + 48 * $entries + 24 * $held);
    }

    /**
     * The header of an .fx file that fits its segment, kept with its pages in fieldIndexCache[path#pg]; null
     * when there is none
     */
    private function openPagedIndex($dbname, $shardId, $path, $field, $key = null)
    {
        $entry = $this->fieldIndexCache[$path . '#pg'] ?? null;
        if ($entry !== null) {
            $this->metrics['hits']++;
        } else {
            $this->metrics['misses']++;
            $fp = @fopen($path, 'rb');
            if ($fp === false) {
                return null;
            }
            $line = fgets($fp);
            $this->cache->noteIndexRead($line === false ? 0 : strlen($line));
            $header = $line === false ? null : \noneDB\Internal\Storage\KeyIndex::openHeader($line);
            if (!is_array($header) || ($header['kind'] ?? null) !== 'fx' || ($header['v'] ?? null) !== self::version($field) || ($header['field'] ?? null) !== (string)$field
                || !PagedFile::validTree($header['pg'] ?? null)
                || !is_string($header['w'] ?? null) || ($w = strpos($line, '"w":"' . $header['w'] . '"')) === false) {
                fclose($fp);
                return null;
            }
            // 'id': the header up to the end of its write token, read again before each page (§6.5.1)
            // 'size': the body's bytes (the root is its last page)
            $entry = ['h' => $header, 'id' => substr($line, 0, $w + 6 + strlen($header['w'])), 'at' => strlen($line), 'pages' => [], 'dirs' => [],
                'size' => (int)$header['pg']['root'][0] + (int)$header['pg']['root'][1], 'bytes' => 2 * strlen($line), 'uses' => 0, 'ses' => -1];
            if ((fstat($fp)['size'] ?? null) !== $entry['at'] + $entry['size']) {
                fclose($fp);
                return null; // the root is the file's last page: a body the file doesn't hold is never asked for
            }
            // Every lookup starts at the root: read with the header, from the same file
            [$offset, $length] = $header['pg']['root'];
            fseek($fp, $entry['at'] + (int)$offset);
            $root = PagedFile::open((string)fread($fp, (int)$length));
            $this->cache->noteIndexRead((int)$length, 1);
            $children = $root === null || $header['pg']['levels'] === 0 ? null : PagedFile::directory($root);
            if ($root !== null && ($header['pg']['levels'] === 0 || $children !== null)) {
                $this->indexStats['pagesRead']++; // @test
                if ($children === null) {
                    $entry['pages'][(int)$offset] = $root;
                } else {
                    $entry['dirs'][(int)$offset] = $children;
                }
                $entry['bytes'] += 2 * (int)$length;
            }
            fclose($fp);
            $this->fieldIndexCache[$path . '#pg'] = $entry;
            $this->cacheGrew = true;
        }
        $this->cacheTouch[$path . '#pg'] = ++$this->cacheTick;
        // A segment index fits while its key index keeps the epoch it was checked against (the bytes it
        // covers can't change within an epoch): checked once, not at every lookup
        if ($key === null || $key['e'] === null || ($entry['fit'] ?? null) !== $key['e']) {
            if (!$this->secondary->secondaryFits($dbname, $shardId, $entry['h'], 'fx', $field)) {
                unset($this->fieldIndexCache[$path . '#pg']);
                return null;
            }
            if ($key !== null && $key['e'] !== null) {
                $this->fieldIndexCache[$path . '#pg']['fit'] = $entry['fit'] = $key['e'];
            }
        }
        return $entry;
    }

    /**
     * The keys of a bucket in an opened .fx ([] when the value isn't in it); null when a page on the path is
     * damaged; false when another process replaced the file since its header was read (a reader's checkpoint):
     * its pages are dropped, they don't fit the new file. Pages are kept as they are; a data page is searched
     * where it is (§6.5.1 lookup step 3).
     */
    private function pagedLookup($path, $bucket)
    {
        // Every page on the path kept: answered from them, no handle and no header read
        $kept = $this->fieldIndexCache[$path . '#pg'];
        $pg = $kept['h']['pg'];
        [$offset, $length] = $pg['root'];
        for ($level = $pg['levels']; $level > 0 && isset($kept['dirs'][$offset]); $level--) {
            $child = PagedFile::child($kept['dirs'][$offset], $bucket);
            if ($child === []) {
                return [];
            }
            [$offset, $length] = $child;
        }
        if ($level === 0 && isset($kept['pages'][$offset])) {
            return PagedFile::fxMember($kept['pages'][$offset], $bucket);
        }
        if ($level === 0 && isset($kept['ok'][$offset])) {
            // The page inside the body read whole, its crc checked: searched where it is
            return PagedFile::fxMember($kept['raw'], $bucket, $offset, $offset + $length - 4);
        }
        unset($kept);
        $entry = &$this->fieldIndexCache[$path . '#pg'];
        [$offset, $length] = $pg['root'];
        $fp = null; // one handle for the pages of this lookup, opened when a page isn't kept
        try {
            for ($level = (int)$pg['levels']; $level > 0; $level--) {
                // Directory pages are kept decoded (few, reused by every lookup)
                $children = $entry['dirs'][$offset] ?? null;
                if ($children === null) {
                    $page = $this->readPage($path, $entry, $fp, $offset, $length);
                    if (!is_string($page)) {
                        return $page;
                    }
                    $children = PagedFile::directory($page);
                    if ($children === null) {
                        return null;
                    }
                    $entry['dirs'][$offset] = $children;
                    $entry['bytes'] += 3 * $length;
                }
                $child = PagedFile::child($children, $bucket);
                if ($child === []) {
                    return [];
                }
                [$offset, $length] = $child;
            }
            // A data page is kept as it is, and searched where it is
            $page = $entry['pages'][$offset] ?? null;
            if ($page === null) {
                $page = $this->readPage($path, $entry, $fp, $offset, $length);
                if (!is_string($page)) {
                    return $page;
                }
                if (isset($entry['raw'])) {
                    $entry['ok'][$offset] = true; // checked once; searched inside the body from now on
                    return PagedFile::fxMember($entry['raw'], $bucket, $offset, $offset + $length - 4);
                }
                $entry['pages'][$offset] = $page;
                $entry['bytes'] += $length;
            }
            return PagedFile::fxMember($page, $bucket);
        } finally {
            unset($entry);
            if ($fp !== null && $fp !== false) {
                fclose($fp);
            }
        }
    }

    /**
     * Read one page of an opened paged file through the lookup's handle (opened on first use, its header
     * checked against the one the entry holds): the page without its crc; null when it is damaged or the
     * file can't be opened; false when the file was replaced (the entry is dropped)
     */
    private function readPage($path, array &$entry, &$fp, $offset, $length)
    {
        if ($length < 1 || $offset + $length > $entry['size']) {
            return null; // a child outside the body
        }
        if (isset($entry['raw'])) {
            return PagedFile::open(substr($entry['raw'], $offset, $length));
        }
        if ($fp === null) {
            $fp = @fopen($path, 'rb');
            if ($fp === false) {
                return null;
            }
            $this->cache->noteIndexRead(strlen($entry['id']), 0);
            if (fread($fp, strlen($entry['id'])) !== $entry['id']) {
                unset($this->fieldIndexCache[$path . '#pg']);
                return false;
            }
        }
        if ($entry['uses'] >= 2 && $entry['size'] <= self::RAW_BODY
            && \noneDB\Internal\Cache\CacheManager::decodeFits(2 * $entry['size'])) {
            // An .fx in use in a later operation: its body read whole from this handle (header checked), and
            // every page of it answered from those bytes; the pages kept so far are in them
            fseek($fp, $entry['at']);
            $raw = (string)fread($fp, $entry['size']);
            $this->cache->noteIndexRead(strlen($raw));
            if (strlen($raw) === $entry['size']) {
                $this->indexStats['bodiesRead']++; // @test
                $entry['raw'] = $raw;
                $entry['bytes'] += $entry['size'] - array_sum(array_map('strlen', $entry['pages']));
                $entry['pages'] = [];
                $entry['ok'] = [];
                $this->cacheGrew = true;
                return PagedFile::open(substr($raw, $offset, $length));
            }
        }
        fseek($fp, $entry['at'] + $offset);
        $page = PagedFile::open((string)fread($fp, $length));
        $this->cache->noteIndexRead($length, 1);
        if ($page !== null) {
            $this->indexStats['pagesRead']++; // @test
            $this->cacheGrew = true;
        }
        return $page;
    }

    /**
     * Every bucket of a paged .fx body: [bucket => key | [keys]]; null when the file is damaged
     */
    public function decodeFieldIndexBody(array $header, $body)
    {
        $this->indexStats['bodiesDecoded']++; // @test
        $pg = $header['pg'] ?? null;
        if (!is_array($pg)) {
            return null;
        }
        $pages = PagedFile::dataPages((string)$body, $pg);
        if ($pages === null) {
            return null;
        }
        $buckets = [];
        foreach ($pages as [$offset, $length]) {
            $data = PagedFile::open(substr((string)$body, $offset, $length));
            if ($data === null || !PagedFile::fxMembersInto($data, $buckets)) {
                return null;
            }
        }
        return $buckets;
    }

    /**
     * The equality filters field indexes can answer: [field => value], empty when there are none. A query works
     * this out once, not per segment.
     * @return array
     */
    public function indexedFilters($dbname, array $filters)
    {
        $usable = [];
        if (!$this->fieldIndexEnabled || empty($filters)) {
            return $usable;
        }
        $indexed = $this->getIndexedFields($dbname);
        foreach ($filters as $field => $value) {
            if ($this->isIndexableValue($value) && in_array((string)$field, $indexed, true)) {
                $usable[$field] = $value;
            }
        }
        return $usable;
    }


    /**
     * Candidate keys of a segment for filters of indexedFilters()
     * @param array|null $key The segment's key index, when the caller just read it
     * @return array
     */
    public function segmentCandidates($dbname, $shardId, array $usable, $key = null)
    {
        $candidates = null;
        foreach ($usable as $field => $value) {
            // Loaded whole (or small enough to be at its first use): answered from memory, readFieldIndex()
            // replays newer lines; else a point lookup
            $path = $this->getFieldIndexPath($dbname, (string)$field, $shardId);
            $keys = isset($this->fieldIndexCache[$path]) || $this->wholeAtFirstUse($path)
                ? null : $this->pointKeys($dbname, $shardId, (string)$field, $value, $path, $key);
            if ($keys === null) {
                try {
                    $index = $this->ensureSegmentFieldIndex($dbname, $shardId, $field, $path, $key);
                } catch (\Throwable $e) {
                    if ($e->getCode() === \noneDB::LOCK_FAILED) {
                        throw $e; // never read without the lock
                    }
                    $index = null; // can't be built: scan
                }
                $keys = $index === null ? null : $this->fieldIndexKeys($index, $value);
            }
            if ($keys === null) {
                continue;
            }
            $candidates = $candidates === null ? $keys : array_values(array_intersect($candidates, $keys));
            if (empty($candidates)) {
                return [];
            }
        }
        return $candidates;
    }

    // ==================== RANGE VIEWS (I3) ====================

    /**
     * Candidate keys of a segment whose field value may satisfy every range condition ($gt, $gte, $lt,
     * $lte => operand): a superset, the caller checks every record. Null: no usable index (scan).
     * @param array $conditions [operator => operand]
     * @return array|null
     */
    public function fieldIndexRangeCandidates($dbname, $shardId, $field, array $conditions)
    {
        if (!$this->fieldIndexEnabled || !$this->isFieldIndexed($dbname, $field)) {
            return null;
        }
        try {
            $index = $this->ensureSegmentFieldIndex($dbname, $shardId, $field);
        } catch (\Throwable $e) {
            if ($e->getCode() === \noneDB::LOCK_FAILED) {
                throw $e;
            }
            return null;
        }
        if ($index === null) {
            return null;
        }
        $path = $this->getFieldIndexPath($dbname, $field, $shardId);
        $views = $this->fieldIndexViews($index);
        if (isset($this->fieldIndexCache[$path])) {
            $this->fieldIndexCache[$path]['views'] = $views;
        }
        $buckets = null; // bucket => true
        foreach ($conditions as $op => $operand) {
            if (!in_array($op, ['$gt', '$gte', '$lt', '$lte'], true)) {
                return null;
            }
            $found = $this->rangeBuckets($views, $op, $operand);
            if ($found === null) {
                return null; // an operand nothing compares with: no help from the index
            }
            $buckets = $buckets === null ? $found : array_intersect_key($buckets, $found);
            if (empty($buckets)) {
                return [];
            }
        }
        if ($buckets === null) {
            return null;
        }
        $keys = [];
        foreach (array_keys($buckets) as $bucket) {
            $bucketKeys = $index['b'][$bucket] ?? [];
            if (is_int($bucketKeys)) {
                $keys[] = $bucketKeys;
            } else {
                foreach ($bucketKeys as $k) {
                    $keys[] = $k;
                }
            }
        }
        return $keys;
    }

    /**
     * The `v` of a field's .fx and .gfx files (STORAGE_FORMAT.md §6.5): 1 for a name without ".", 2 for one with "."
     * (its values read as a path); a file of another `v` is built again
     */
    public static function version($field): int
    {
        return strpos((string)$field, '.') === false ? 1 : 2;
    }

    /**
     * A TTL rule's view of a segment (exclusive lock; the index built if missing, whatever fieldIndexEnabled says):
     * the keys whose field holds an int or a float of at most $bound, and the smallest int or float above it (null:
     * none). Null when no index can be used (the caller scans).
     * @return array|null [keys, next]
     */
    public function numbersAtMost($dbname, $shardId, $field, $bound)
    {
        $index = $this->ensureSegmentFieldIndex($dbname, $shardId, $field);
        if ($index === null) {
            return null;
        }
        $views = $this->fieldIndexViews($index);
        $keys = [];
        $next = null;
        foreach ($views['numIds'] as $bucket) {
            if ($bucket[0] === 's') {
                continue; // a numeric string: no time
            }
            $number = self::bucketNumber($bucket);
            if ($number <= $bound) {
                $held = $index['b'][$bucket];
                foreach (is_int($held) ? [$held] : $held as $key) {
                    $keys[] = $key;
                }
            } elseif ($next === null || $number < $next) {
                $next = $number;
            }
        }
        sort($keys, SORT_NUMERIC);
        return [$keys, $next];
    }

    /**
     * Sorted views of a field index's buckets: numbers (ints, floats and numeric strings, by value) and
     * strings (byte order)
     * @return array ['num' => [float values], 'numIds' => [their buckets], 'str' => [strings], 'strIds' => [their buckets]]
     */
    private function fieldIndexViews(array $index)
    {
        if ($index['views'] !== null) {
            return $index['views'];
        }
        // Sort keys first, then one array_multisort per view (a comparator per pair is far slower)
        $numValues = [];
        $numIds = [];
        $strValues = [];
        $strIds = [];
        foreach (array_keys($index['b']) as $bucket) {
            $bucket = (string)$bucket;
            $type = $bucket[0];
            if ($type === 'i' || $type === 'd') {
                $numValues[] = (float)self::bucketNumber($bucket);
                $numIds[] = $bucket;
            } elseif ($type === 's') {
                $s = substr($bucket, 1);
                $strValues[] = $s;
                $strIds[] = $bucket;
                if (is_numeric($s)) {
                    $numValues[] = (float)$s;
                    $numIds[] = $bucket;
                }
            }
        }
        array_multisort($numValues, SORT_NUMERIC, $numIds, SORT_STRING);
        array_multisort($strValues, SORT_STRING, $strIds, SORT_STRING);
        return ['num' => $numValues, 'numIds' => $numIds, 'str' => $strValues, 'strIds' => $strIds];
    }

    /**
     * Buckets whose values may compare as $op with $operand (\noneDBQuery::compareValues semantics: numbers
     * and numeric strings numerically, other strings by byte order; null, booleans and arrays compare
     * with nothing). Ties of different types are included (rechecked by the caller).
     * @return array|null bucket => true; null when the operand can't be compared
     */
    private function rangeBuckets(array $views, $op, $operand)
    {
        if (is_float($operand) && is_nan($operand)) {
            return []; // NAN matches nothing
        }
        if (is_int($operand) || is_float($operand) || (is_string($operand) && is_numeric($operand))) {
            $x = (float)$operand;
            // A wider band at the boundary: values above 2^53 compare as floats here and as ints there
            $slack = abs($x) >= 9007199254740992.0 ? max(1.0, abs($x) * 4.0e-16) : 0.0;
            [$from, $length] = $this->rangeSlice($views['num'], $op, $x, $slack);
            $found = array_fill_keys(array_slice($views['numIds'], $from, $length), true);
            if (is_string($operand)) {
                // A numeric string operand compares with non-numeric strings by byte order too
                [$from, $length] = $this->rangeSliceStrings($views['str'], $op, $operand);
                $found += array_fill_keys(array_slice($views['strIds'], $from, $length), true);
            }
            return $found;
        }
        if (is_string($operand)) {
            [$from, $length] = $this->rangeSliceStrings($views['str'], $op, $operand);
            return array_fill_keys(array_slice($views['strIds'], $from, $length), true);
        }
        return null;
    }

    /**
     * Where the entries of a sorted numeric view on the operator's side of $x are, [from, length] (binary search; $slack widens it).
     * Without slack ($x below 2^53, where these floats are exact) a strict operator leaves out the values
     * equal to $x: compareValues() finds them equal too, so they never match
     */
    private function rangeSlice(array $list, $op, $x, $slack)
    {
        $n = count($list);
        $strict = $slack == 0.0 && ($op === '$gt' || $op === '$lt');
        if ($op === '$gt' || $op === '$gte') {
            $bound = $x - $slack;
            $lo = 0;
            $hi = $n;
            while ($lo < $hi) {
                $mid = ($lo + $hi) >> 1;
                if ($strict ? $list[$mid] <= $bound : $list[$mid] < $bound) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            return [$lo, $n - $lo];
        }
        $bound = $x + $slack;
        $lo = 0;
        $hi = $n;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($strict ? $list[$mid] < $bound : $list[$mid] <= $bound) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return [0, $lo];
    }

    /**
     * Where the entries of the sorted string view on the operator's side of $x are, [from, length] (the string
     * $x itself only for $gte and $lte)
     */
    private function rangeSliceStrings(array $list, $op, $x)
    {
        $n = count($list);
        $lo = 0;
        $hi = $n;
        $strict = $op === '$gt' || $op === '$lt';
        if ($op === '$gt' || $op === '$gte') {
            while ($lo < $hi) {
                $mid = ($lo + $hi) >> 1;
                $cmp = strcmp($list[$mid], $x);
                if ($strict ? $cmp <= 0 : $cmp < 0) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            return [$lo, $n - $lo];
        }
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            $cmp = strcmp($list[$mid], $x);
            if ($strict ? $cmp < 0 : $cmp <= 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        return [0, $lo];
    }

    /** A shard's field index for the global one: as it is, or built from the data (and written) when there is none */
    public function shardFieldIndex($dbname, $shardId, $field)
    {
        $index = $this->readFieldIndex($dbname, $field, $shardId);
        if ($index === null) {
            $index = $this->buildSegmentFieldIndex($dbname, $shardId, $field);
            $this->writeFieldIndex($dbname, $field, $index, $shardId);
        }
        return $index;
    }

    /**
     * After the switch to the sharded layout: the single layout's index files go; every shard's field and
     * spatial indexes are built from the data
     */
    public function rebuildIndexesAfterSwitch($dbname)
    {
        $manifest = $this->getIndexManifest($dbname);
        foreach ($manifest['fields'] as $field) {
            $this->deleteFieldIndexFile($dbname, $field, null);
            $this->globalFieldIndex->deleteGlobalFieldIndex($dbname, $field);
            foreach ($this->segments->listSegments($dbname) as $shardId) {
                $index = $this->buildSegmentFieldIndex($dbname, $shardId, $field);
                $this->writeFieldIndex($dbname, $field, $index, $shardId);
                unset($index);
                $this->cache->evictBetweenSegments();
            }
            $this->globalFieldIndex->rebuildGlobalFieldIndex($dbname, $field);
        }
        foreach ($manifest['spatial'] as $field) {
            $this->rtree->rebuildSpatialIndexForDb($dbname, $field);
        }
    }
}
