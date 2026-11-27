<?php

// Global field indexes: the shards of a sharded database a value may be in

namespace noneDB\Internal\Index;

use function array_fill_keys, array_flip, array_intersect, array_key_exists, array_keys, array_merge, array_values,
basename, bin2hex, chr, clearstatcache, count, end, fclose, fgets, file_exists, filesize, fopen, fread, fseek, fstat,
hash, in_array, intdiv, is_array, is_int, is_resource, is_scalar, is_string, ksort, max, memory_get_usage, min,
preg_match, random_bytes, sort, str_repeat, strlen, strncmp, strpos, substr, unpack;

use const PHP_SAPI;

/**
 * @internal
 */
final class GlobalFieldIndex
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $dataEpochs;
    private $dataSizes;
    private $fieldIndexCache;
    private $fieldIndexEnabled;
    private $globalSkip;
    private $globalSpatialIndexCache;
    private $indexCache;
    private $segWrites;
    private $verifiedIndexes;
    private $cacheGrew;
    private $cacheTick;
    private $cacheTouch;
    private $indexStats; // @test
    private $indexTokens;
    private $lockRegistry;
    private $metrics;
    private $multiLock;
    private $noWrites;
    private $secondaryChecked;
    private $sessionCounter;
    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $rtree;
    private $secondary;
    private $segments;
    private $shardMeta;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->fieldIndex, $this->io, $this->layout, $this->locks, $this->rtree, $this->secondary, $this->segments, $this->shardMeta);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $this->dataEpochs = &$this->k->dataEpochs;
        $this->dataSizes = &$this->k->dataSizes;
        $this->fieldIndexCache = &$this->k->fieldIndexCache;
        $this->fieldIndexEnabled = &$this->k->fieldIndexEnabled;
        $this->globalSkip = &$this->k->globalSkip;
        $this->globalSpatialIndexCache = &$this->k->globalSpatialIndexCache;
        $this->indexCache = &$this->k->indexCache;
        $this->segWrites = &$this->k->segWrites;
        $this->verifiedIndexes = &$this->k->verifiedIndexes;
        $this->cacheGrew = &$this->rt->cacheGrew;
        $this->sessionCounter = &$this->rt->sessionCounter;
        $this->cacheTick = &$this->rt->cacheTick;
        $this->cacheTouch = &$this->rt->cacheTouch;
        $this->indexStats = &$this->rt->indexStats; // @test
        $this->indexTokens = &$this->rt->indexTokens;
        $this->lockRegistry = &$this->rt->lockRegistry;
        $this->metrics = &$this->rt->metrics;
        $this->multiLock = &$this->rt->multiLock;
        $this->noWrites = &$this->rt->noWrites;
        $this->secondaryChecked = &$this->rt->secondaryChecked;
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
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->rtree = null;
        $this->secondary = null;
        $this->segments = null;
        $this->shardMeta = null;
        $this->k = null;
        $this->rt = null;
    }

    // ==================== GLOBAL FIELD INDEX (shard skip) ====================
    // indexes/{token}.gfx (docs/STORAGE_FORMAT.md §6.5.2): per shard, a filter of the bucket ids of its field
    // index at the bytes [0, s) its entry {"s","e","h"} names, bit-sliced: row r holds bit r of every shard's
    // filter, one bit per shard, rows in pages with a crc. While the lock epoch is the one recorded (le), no data
    // file was replaced, so every entry still describes its shard; otherwise each entry is checked against its
    // shard (epoch and checksum). A shard is skipped only when it has an entry that fits, its filter rules the
    // value out, and its lines after s don't have it either. No entry: never skipped. A shard's filter is
    // replaced when its field index is checkpointed, never per write. In memory: the header ('le', 'sh', 'bits',
    // 'width'; 'id' and 'at': the header bytes through w and where the pages start, of the file it was read
    // from; 'uses', 'ses': its operations; 'body': the pages, once loaded whole) and 'cols', the filters this
    // session changed and hasn't written yet ('grow': one of them needs larger sizes, the file is made again).

    public function getGlobalFieldIndexPath($dbname, $field)
    {
        return $this->secondary->secondaryPath($dbname, 'gfx', $field);
    }

    /**
     * The global field index of a field: its header, checked (§6.5.2); null when there is no valid file
     * @return array|null
     */
    private function readGlobalFieldIndex($dbname, $field, $path = null)
    {
        $path = $path ?? $this->getGlobalFieldIndexPath($dbname, $field);
        $this->cacheTouch[$path] = ++$this->cacheTick;
        if (array_key_exists($path, $this->fieldIndexCache)) {
            $this->metrics['hits']++;
            return $this->fieldIndexCache[$path]; // the header, or null (no valid file)
        }
        $this->metrics['misses']++;
        $global = $this->globalFieldHeader($path, $field);
        $this->fieldIndexCache[$path] = $global;
        unset($this->globalSkip[$this->locks->getLockPath($dbname)][$path]);
        $this->cacheGrew = true;
        return $global;
    }

    /**
     * What the header of a global field index file says (§6.5.2), checked; null when there is no valid file
     * @return array|null
     */
    private function globalFieldHeader($path, $field)
    {
        clearstatcache(true, $path);
        $fp = @fopen($path, 'rb');
        $line = $fp === false ? false : fgets($fp);
        $this->cache->noteIndexRead($line === false ? 0 : strlen($line));
        $size = $fp === false ? 0 : (int)(fstat($fp)['size'] ?? 0);
        if ($fp !== false) {
            fclose($fp);
        }
        $header = $line === false ? null : \noneDB\Internal\Storage\KeyIndex::openHeader($line);
        $global = null;
        if (is_array($header) && ($header['kind'] ?? null) === 'gfx' && ($header['v'] ?? null) === FieldIndex::version($field) && ($header['field'] ?? null) === (string)$field
            && is_string($header['w'] ?? null) && ($w = strpos($line, '"w":"' . $header['w'] . '"')) !== false
            && self::isSize($header['bits'] ?? null, 64) && self::isSize($header['width'] ?? null, 8) && is_array($header['sh'] ?? null)
            && $size === strlen($line) + self::globalBodyBytes($header['bits'], $header['width'])) {
            $global = ['le' => $header['le'] ?? null, 'sh' => [], 'bits' => $header['bits'], 'width' => $header['width'],
                'id' => substr($line, 0, $w + 6 + strlen($header['w'])), 'at' => strlen($line), 'cols' => [], 'uses' => 0, 'ses' => -1];
            foreach ($header['sh'] as $shardId => $entry) {
                if (SecondaryFiles::isEntry($entry) && (int)$shardId < $header['width']) {
                    $global['sh'][(int)$shardId] = $entry;
                }
            }
        }
        return $global;
    }

    /**
     * For checkIntegrity(): a field's global index as its file has it now, with the file's 'path'; null when
     * there is no valid file (it is made when it is used). The cache is neither asked nor changed.
     * @return array|null
     */
    public function globalFieldFile($dbname, $field)
    {
        $path = $this->getGlobalFieldIndexPath($dbname, $field);
        $global = $this->globalFieldHeader($path, $field);
        return $global === null ? null : $global + ['path' => $path];
    }

    /**
     * For checkIntegrity(): the lowest key of $covered (bucket id => key) whose bucket id the filter of a shard in a
     * global field index file rules out: one of its six probe rows has not the shard's bit (§6.5.2). Null when it
     * rules none out; also when the file is no longer the one whose header was read, or a page of it is damaged (the
     * lookups read such a file again or make it again: they take nothing from it).
     *
     * Every probe of every value is asked, in row order: the pages that hold one are read from the file once, one
     * after the other (16 bytes of memory a probe, six a value). $verified keeps, from shard to shard, the pages whose
     * checksum was checked.
     * @param array $global globalFieldFile()
     * @return int|null
     */
    public function globalFilterLacks(array $global, int $shardId, array $covered, array &$verified)
    {
        $rb = $global['width'] >> 3;
        $per = ShardFilters::pageRows($global['bits'], $global['width']); // a power of two
        $stored = $per * $rb + 4;
        $inPage = $per - 1;
        $shift = 0;
        while ((1 << $shift) < $per) {
            $shift++;
        }
        $keys = array_values($covered);
        $fp = @fopen($global['path'], 'rb');
        if ($fp === false) {
            return null;
        }
        try {
            if (fread($fp, strlen($global['id'])) !== $global['id']) {
                return null;
            }
            $at = $shardId >> 3;
            $bit = chr(1 << ($shardId & 7));
            $lacks = null;
            $read = -1; // the page that is held
            $page = '';
            foreach (ShardFilters::probeList(array_keys($covered), $global['bits']) as $probe) {
                $row = $probe >> 31;
                if ($row >> $shift !== $read) {
                    $read = $row >> $shift;
                    fseek($fp, $global['at'] + $read * $stored);
                    $page = (string)fread($fp, $stored);
                    if (!isset($verified[$read])) {
                        if (ShardFilters::open($page, $stored - 4) === null) {
                            return null;
                        }
                        $verified[$read] = true;
                    }
                }
                if (($page[($row & $inPage) * $rb + $at] & $bit) === "\0" && ($lacks === null || $keys[$probe & 0x7FFFFFFF] < $lacks)) {
                    $lacks = $keys[$probe & 0x7FFFFFFF];
                }
            }
            return $lacks;
        } finally {
            fclose($fp);
        }
    }

    /** A size of a global field index: a power of two of at least $min */
    private static function isSize($n, $min)
    {
        return is_int($n) && $n >= $min && ($n & ($n - 1)) === 0;
    }

    /** Bytes of the pages of a global field index of these sizes */
    private static function globalBodyBytes($bits, $width)
    {
        $per = ShardFilters::pageRows($bits, $width);
        return intdiv($bits, $per) * ($per * ($width >> 3) + 4);
    }

    /**
     * The shards whose filter may hold a bucket id (§6.5.2), with the filters this session changed and hasn't
     * written yet: the AND of its six probe rows. The rows come from the body when it is loaded; else from the
     * pages that hold them, read from the file after its header (read again from the same handle). The body is
     * loaded whole at the file's second operation, when memory allows (every page's crc checked). Null when the
     * file is damaged or gone; false when another process replaced it since its header was read.
     * @return int[]|null|false ascending
     */
    private function globalHolders($path, $bucket)
    {
        $global = $this->fieldIndexCache[$path];
        $probes = ShardFilters::probes($bucket, $global['bits']);
        $held = [];
        if ($global['id'] !== null) {
            $rb = $global['width'] >> 3;
            $per = ShardFilters::pageRows($global['bits'], $global['width']);
            $stored = $per * $rb + 4;
            $rows = [];
            if (!isset($global['body'])) {
                $pages = intdiv($global['bits'], $per);
                $whole = $global['uses'] >= 2 && \noneDB\Internal\Cache\CacheManager::decodeFits($pages * $stored);
                $fp = @fopen($path, 'rb');
                if ($fp === false) {
                    return null;
                }
                try {
                    $this->cache->noteIndexRead(strlen($global['id']), 0);
                    if (fread($fp, strlen($global['id'])) !== $global['id']) {
                        return false;
                    }
                    if ($whole) {
                        fseek($fp, $global['at']);
                        $body = (string)fread($fp, $pages * $stored);
                        $this->cache->noteIndexRead(strlen($body), $pages);
                        for ($p = 0; $p < $pages; $p++) {
                            if (ShardFilters::open(substr($body, $p * $stored, $stored), $stored - 4) === null) {
                                return null;
                            }
                        }
                        $global['body'] = $this->fieldIndexCache[$path]['body'] = $body;
                        $this->cacheGrew = true;
                    } else {
                        $read = [];
                        foreach ($probes as $r) {
                            $p = intdiv($r, $per);
                            if (!isset($read[$p])) {
                                fseek($fp, $global['at'] + $p * $stored);
                                $read[$p] = ShardFilters::open((string)fread($fp, $stored), $stored - 4);
                                $this->cache->noteIndexRead($stored, 1);
                                if ($read[$p] === null) {
                                    return null;
                                }
                            }
                            $rows[] = substr($read[$p], ($r % $per) * $rb, $rb);
                        }
                    }
                } finally {
                    fclose($fp);
                }
            }
            $this->indexStats['pointLookups']++; // @test
            $held = isset($global['body']) ? ShardFilters::holdersIn($global['body'], $global['bits'], $rb, $bucket) : ShardFilters::holders($rows);
        }
        if (empty($global['cols'])) {
            return $held;
        }
        $held = array_fill_keys($held, true);
        foreach ($global['cols'] as $shardId => $filter) {
            if (ShardFilters::mayHold($filter, $probes)) {
                $held[$shardId] = true;
            } else {
                unset($held[$shardId]);
            }
        }
        $held = array_keys($held);
        sort($held);
        return $held;
    }

    /**
     * Write the global field index (exclusive lock, or a reader: the content is a function of the shards' field
     * indexes): its pages copied from the file it was read from, with the bits of the filters of 'cols' in place
     * of the old ones. Made again from every shard's field index when the sizes must grow, there was no valid
     * file, or the old one can't be copied (replaced or gone since, a damaged page).
     */
    public function writeGlobalFieldIndex($dbname, $field, array $global)
    {
        $path = $this->getGlobalFieldIndexPath($dbname, $field);
        $source = empty($global['grow']) ? @fopen($path, 'rb') : false;
        if ($source !== false) {
            $this->cache->noteIndexRead(strlen($global['id']), 0);
        }
        if ($source === false || fread($source, strlen($global['id'])) !== $global['id']) {
            if ($source !== false) {
                fclose($source);
            }
            $this->rebuildGlobalFieldIndex($dbname, $field);
            return;
        }
        fseek($source, $global['at']);
        $pages = function () use ($source, $global) {
            $rb = $global['width'] >> 3;
            $per = ShardFilters::pageRows($global['bits'], $global['width']);
            for ($p = 0, $n = intdiv($global['bits'], $per); $p < $n; $p++) {
                $rows = ShardFilters::open((string)fread($source, $per * $rb + 4), $per * $rb);
                $this->cache->noteIndexRead($per * $rb + 4, 1);
                if ($rows === null) {
                    throw new \UnexpectedValueException('damaged page');
                }
                foreach ($global['cols'] as $shardId => $filter) {
                    $rows = ShardFilters::withColumn($rows, $p * $per, $rb, $shardId, $filter);
                }
                yield ShardFilters::seal($rows);
            }
            fclose($source); // before the rename: Windows doesn't replace a file that is open
        };
        $damaged = false;
        try {
            $this->writeGlobalFile($dbname, $field, $path, $global['sh'], $global['bits'], $global['width'], $pages());
        } catch (\UnexpectedValueException $e) {
            $damaged = true;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
        }
        if ($damaged) {
            $this->rebuildGlobalFieldIndex($dbname, $field);
        }
    }

    /**
     * Write a global field index file ($pages: its sealed pages, in order) and keep its header as the cached one
     */
    private function writeGlobalFile($dbname, $field, $path, array $sh, $bits, $width, iterable $pages)
    {
        $lockPath = $this->locks->getLockPath($dbname);
        $le = isset($this->lockRegistry[$lockPath]) ? $this->locks->registryEpoch($lockPath) : null;
        ksort($sh);
        $header = ['kind' => 'gfx', 'v' => FieldIndex::version($field), 'field' => (string)$field, 'w' => bin2hex(random_bytes(8)), 'le' => $le,
            'bits' => $bits, 'width' => $width, 'sh' => (object)$sh];
        $line = $this->io->encodeHeader($header);
        $content = (function () use ($line, $pages) {
            yield $line . "\n";
            yield from $pages;
        })();
        if ($line === false || !$this->io->writeDerivedFile($path, $content)) {
            throw new \RuntimeException("noneDB: failed to write index " . basename($path) . " of database '{$dbname}'");
        }
        $w = strpos($line, '"w":"' . $header['w'] . '"');
        $this->fieldIndexCache[$path] = ['le' => $le, 'sh' => $sh, 'bits' => $bits, 'width' => $width,
            'id' => substr($line, 0, $w + 6 + strlen($header['w'])), 'at' => strlen($line) + 1, 'cols' => [], 'uses' => 0, 'ses' => -1];
        unset($this->globalSkip[$lockPath][$path], $this->lockRegistry[$lockPath]['globals'][$path]);
    }

    /**
     * A shard's field index checkpointed: its filter and entry replace the old ones in the global field index
     * (written when the lock session ends)
     */
    public function updateGlobalFieldShard($dbname, $field, $shardId, array $index)
    {
        $entry = $this->globalEntry($dbname, $shardId, $index);
        $hotKey = $this->getGlobalFieldIndexPath($dbname, $field) . '#hot';
        if (isset($this->fieldIndexCache[$hotKey])) {
            // This process's exact map follows: the shard's entry replaced, its values added (a value it no longer
            // holds stays listed: the shard is read for it)
            $hot = &$this->fieldIndexCache[$hotKey];
            if ($entry === null) {
                unset($hot['sh'][$shardId]);
            } else {
                if (!self::sameIdsSince($index, $hot['sh'][$shardId] ?? null)) {
                    foreach (array_keys($index['b']) as $bucket) {
                        if (!isset($hot['map'][$bucket])) {
                            $hot['map'][$bucket] = $shardId;
                        } elseif (is_int($hot['map'][$bucket])) {
                            if ($hot['map'][$bucket] !== $shardId) {
                                $hot['map'][$bucket] = [min($hot['map'][$bucket], $shardId), max($hot['map'][$bucket], $shardId)];
                            }
                        } elseif (!in_array($shardId, $hot['map'][$bucket], true)) {
                            $hot['map'][$bucket][] = $shardId;
                            sort($hot['map'][$bucket]); // holders in shard order: the order of the records read
                        }
                    }
                }
                $hot['sh'][$shardId] = $entry;
            }
            unset($hot, $this->globalSkip[$this->locks->getLockPath($dbname)][$hotKey]);
        }
        $global = $this->readGlobalFieldIndex($dbname, $field);
        if ($global === null) {
            // No valid file: made from every shard when the session ends, as a lookup would
            $this->deferGlobalWrite($dbname, 'gfx', $field, ['le' => null, 'sh' => [], 'bits' => 64, 'width' => 8, 'id' => null, 'cols' => [], 'grow' => true]);
            return;
        }
        $global = $this->secondary->freshGlobalEntries($dbname, $global);
        if ($entry === null) {
            unset($global['sh'][$shardId], $global['cols'][$shardId]); // never skipped
        } elseif (self::sameIdsSince($index, $global['sh'][$shardId] ?? null)) {
            $global['sh'][$shardId] = $entry; // the bucket ids its bits were made from: they stay
        } elseif (32 * count($index['b']) > $global['bits'] || $shardId >= $global['width']) {
            // No room for the shard's filter: the file is made again from every shard when the session ends. Until
            // then the shard keeps the entry its filter in the file was made for (its lines since are checked), or
            // has none (it is read): the new entry without its filter would rule the shard out for every value
            $global['grow'] = true;
        } else {
            $this->indexStats['filtersBuilt']++; // @test
            $global['cols'][$shardId] = ShardFilters::filter(array_keys($index['b']), $global['bits']);
            $global['sh'][$shardId] = $entry;
        }
        $this->deferGlobalWrite($dbname, 'gfx', $field, $global);
    }

    /**
     * True when a shard's entry in the global index (or in the exact map) is of a checkpoint of its field index
     * since which the index's bucket ids haven't changed: the filter and the values listed with it are the index's.
     * Of the same epoch: offsets of a replaced data file (this process's compaction keeps its map) say nothing.
     */
    private static function sameIdsSince(array $index, ?array $entry)
    {
        return $entry !== null && $index['idsAt'] !== null && $entry['e'] === $index['e'] && $entry['s'] >= $index['idsAt'];
    }

    /**
     * Keep a changed global field or spatial index in the cache and write it when the lock session ends
     * (flushPendingGlobals()); without a lock at once
     */
    public function deferGlobalWrite($dbname, $kind, $field, array $global)
    {
        $lock = $this->locks->getLockPath($dbname);
        if (!isset($this->lockRegistry[$lock])) {
            if ($kind === 'gfx') {
                $this->writeGlobalFieldIndex($dbname, $field, $global);
            } else {
                $this->rtree->writeGlobalSpatialIndex($dbname, $field, $global);
            }
            return;
        }
        if ($kind === 'gfx') {
            $path = $this->getGlobalFieldIndexPath($dbname, $field);
            $this->fieldIndexCache[$path] = $global;
            unset($this->globalSkip[$lock][$path]);
        } else {
            $path = $this->rtree->getGlobalSpatialIndexPath($dbname, $field);
            $this->globalSpatialIndexCache[$path] = $global;
        }
        $this->lockRegistry[$lock]['globals'][$path] = [$kind, $field, $this->locks->registryEpoch($lock)];
    }

    /**
     * The global entry of a shard's field index (the bytes it covers, its epoch and their checksum); null when
     * it can't have one (no epoch, data file gone)
     * @return array|null
     */
    private function globalEntry($dbname, $shardId, array $index)
    {
        if ($index['e'] === null) {
            return null;
        }
        $crc = $this->checkpoints->segmentCrc($this->segments->segDataPath($dbname, $shardId), (int)$index['s']);
        return $crc === null ? null : ['s' => (int)$index['s'], 'e' => $index['e'], 'h' => $crc];
    }

    /**
     * Make the global field index again from every shard's field index (exclusive lock, or a reader): the sizes and
     * the shards' entries from a first pass, then the rows in parts of whole pages, each part one more pass over the
     * shards that sets the probe bits falling into it. A part holds at most a quarter of the cache limit (all rows
     * at once without a limit); the cache evicts between the shards: the process holds a part and one shard's index.
     * @return array|null The header, as readGlobalFieldIndex() returns it
     */
    public function rebuildGlobalFieldIndex($dbname, $field)
    {
        $path = $this->getGlobalFieldIndexPath($dbname, $field);
        $lockPath = $this->locks->getLockPath($dbname);
        unset($this->fieldIndexCache[$path], $this->fieldIndexCache[$path . '#hot'], $this->globalSkip[$lockPath][$path],
            $this->globalSkip[$lockPath][$path . '#hot'], $this->lockRegistry[$lockPath]['globals'][$path]);
        $shards = $this->segments->listSegments($dbname);
        sort($shards);
        $largest = 0;
        $sh = [];
        foreach ($shards as $shardId) {
            // The sizes need each shard's count of values and its entry: a file that fits its data gives them by its
            // header (its bucket ids are read once, below); a missing or stale one by the index built for it
            $header = $this->secondary->readSecondaryHeader($this->fieldIndex->getFieldIndexPath($dbname, $field, $shardId));
            if ($header !== null && ($header['v'] ?? null) === FieldIndex::version($field) && $this->secondary->secondaryFits($dbname, $shardId, $header, 'fx', $field)) {
                $count = (int)$header['c'];
                $entry = $this->globalEntry($dbname, $shardId, ['e' => $header['e'], 's' => (int)$header['s']]);
            } else {
                $index = $this->fieldIndex->shardFieldIndex($dbname, $shardId, $field);
                $count = count($index['b']);
                $entry = $this->globalEntry($dbname, $shardId, $index);
                unset($index);
            }
            $largest = max($largest, $count);
            if ($entry !== null) {
                $sh[$shardId] = $entry; // a shard without one is never skipped: no bits
            }
            $this->cache->evictBetweenSegments();
        }
        $bits = ShardFilters::size(32 * $largest, 64);
        $width = ShardFilters::size(empty($shards) ? 1 : end($shards) + 1, 8);
        $rb = $width >> 3;
        $per = ShardFilters::pageRows($bits, $width);
        $pages = intdiv($bits, $per);
        $limit = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes();
        $part = $limit > 0 ? max(1, intdiv(intdiv($limit, 4), $per * $rb)) : $pages; // pages per part
        // ShardFilters::probes() inline, per part the places of the first bucket ids kept (about 256 bytes each): at
        // most 16 384, and within a quarter of the cache limit. A value that many shards hold is hashed once
        $keep = $limit > 0 ? min(16384, intdiv($limit, 1024)) : 16384;
        $this->writeGlobalFile($dbname, $field, $path, $sh, $bits, $width, (function () use ($dbname, $field, $sh, $bits, $rb, $per, $pages, $part, $keep) {
            $mask = ($bits - 1) & 0xFFFFFFFF;
            // A byte with one bit set, per bit: an array lookup where chr(ord() | bit) makes two calls per probe
            $withBit = [];
            for ($bit = 0; $bit < 8; $bit++) {
                for ($byte = 0; $byte < 256; $byte++) {
                    $withBit[$bit][chr($byte)] = chr($byte | (1 << $bit));
                }
            }
            for ($first = 0; $first < $pages; $first += $part) {
                $lo = $first * $per;
                $hi = min($pages, $first + $part) * $per;
                $rows = str_repeat("\0", ($hi - $lo) * $rb); // rows [lo, hi), one after the other
                $seen = [];
                $kept = 0;
                foreach (array_keys($sh) as $shardId) {
                    // The shard's filter written straight into its column: bit r of the filter is its bit in row r
                    $index = $this->fieldIndex->shardFieldIndex($dbname, $shardId, $field);
                    $byte = $shardId >> 3;
                    $set = $withBit[$shardId & 7];
                    foreach (array_keys($index['b']) as $id) {
                        $id = (string)$id;
                        $places = $seen[$id] ?? null;
                        if ($places === null) {
                            $d = unpack('N2', hash('xxh3', $id, true));
                            $y = $d[2] | 1;
                            $places = [];
                            foreach ([$d[1] & $mask, ($d[1] + $y) & $mask, ($d[1] + 2 * $y) & $mask,
                                ($d[1] + 3 * $y) & $mask, ($d[1] + 4 * $y) & $mask, ($d[1] + 5 * $y) & $mask] as $r) {
                                if ($r >= $lo && $r < $hi) {
                                    $places[] = ($r - $lo) * $rb;
                                }
                            }
                            if ($kept < $keep) {
                                $seen[$id] = $places;
                                $kept++;
                            }
                        }
                        foreach ($places as $at) {
                            $at += $byte;
                            $rows[$at] = $set[$rows[$at]];
                        }
                    }
                    unset($index);
                    $this->cache->evictBetweenSegments();
                }
                for ($p = 0, $n = intdiv($hi - $lo, $per); $p < $n; $p++) {
                    yield ShardFilters::seal(substr($rows, $p * $per * $rb, $per * $rb));
                }
                unset($rows);
            }
        })());
        return $this->fieldIndexCache[$path];
    }

    /**
     * True when a global entry still describes its shard's data bytes [0, s)
     */
    public function globalEntryFits($dbname, $shardId, array $entry, $lockEpoch)
    {
        $lock = $this->lockRegistry[$this->locks->getLockPath($dbname)] ?? null;
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        if ($lockEpoch !== null && $lock !== null && $this->locks->registryEpoch($this->locks->getLockPath($dbname)) === $lockEpoch) {
            return true; // no data file was replaced since the entry was written
        }
        if (($this->dataEpochs[$dataPath] ?? null) === null) {
            $this->dataEpochs[$dataPath] = $this->segmentEpochOnDisk($dbname, $shardId);
        }
        if ($this->dataEpochs[$dataPath] !== $entry['e']) {
            return false;
        }
        $checked = $entry['e'] . ':' . $entry['s'] . ':' . $entry['h']; // the checksum too: another file may cover the same bytes
        if (($this->secondaryChecked[$dataPath] ?? null) === $checked) {
            return true;
        }
        if ($this->checkpoints->segmentCrc($dataPath, (int)$entry['s']) !== $entry['h']) {
            return false;
        }
        $this->secondaryChecked[$dataPath] = $checked;
        return true;
    }

    /**
     * A segment's data epoch without loading its key index: the cached index, else the checkpoint header
     */
    private function segmentEpochOnDisk($dbname, $shardId)
    {
        $path = $this->checkpoints->getJsonlIndexPath($dbname, $shardId);
        if (isset($this->indexCache[$path])) {
            return $this->indexCache[$path]['e'];
        }
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return false;
        }
        $head = (string)fread($fp, 512);
        fclose($fp);
        $this->cache->noteIndexRead(strlen($head));
        return preg_match('/"e":"([0-9a-f]{8})"/', $head, $m) === 1 ? $m[1] : false;
    }

    /**
     * Current data size of a shard: its key index's when this process has it verified (its own writes
     * keep it current), else the file's (cached until a write)
     */
    private function shardDataSize($dbname, $shardId, $dataPath = null)
    {
        $dataPath = $dataPath ?? $this->segments->segDataPath($dbname, $shardId);
        if (isset($this->verifiedIndexes[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)], $this->indexCache[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)])) {
            return (int)$this->indexCache[\noneDB\Internal\Storage\Checkpoints::ckptPath($dataPath)]['s'];
        }
        if (!isset($this->dataSizes[$dataPath])) {
            clearstatcache(true, $dataPath);
            $this->dataSizes[$dataPath] = (int)@filesize($dataPath);
        }
        return $this->dataSizes[$dataPath];
    }

    /**
     * The shards a lookup in a global field index looks at besides the value's holders: [shard => false]
     * has no entry that fits its data (always read), [shard => true] has lines after its entry (read when
     * they may hold the value). Worked out over all shards once per state of the data (another process's
     * write or a new epoch starts over: invalidateDbCaches(), bumpEpoch()) and kept current with this
     * process's own writes (noteWrite()), so a lookup costs O(holders + such shards), not O(shards).
     * @return array shard id => bool
     */
    private function globalCheckShards($dbname, array $global, $path, $lockPath)
    {
        $seq = $this->segWrites[$lockPath]['seq'] ?? 0;
        $state = $this->globalSkip[$lockPath][$path] ?? null;
        if ($state !== null && $state['seq'] === $seq) {
            return $state['check'];
        }
        if ($state === null) {
            // While the lock epoch is the recorded one no data file was replaced: every entry fits
            $fresh = $global['le'] !== null && isset($this->lockRegistry[$lockPath]) && $global['le'] === $this->locks->registryEpoch($lockPath);
            $check = [];
            $prefix = $this->layout->genDir($dbname) . 'segments/s';
            foreach ($this->segments->listSegments($dbname) as $shardId) {
                $entry = $global['sh'][$shardId] ?? null;
                if ($entry === null || (!$fresh && !$this->globalEntryFits($dbname, $shardId, $entry, null))) {
                    $check[$shardId] = false;
                } elseif ($this->shardDataSize($dbname, $shardId, $prefix . $shardId . '.jsonl') > (int)$entry['s']) {
                    $check[$shardId] = true;
                }
            }
            $state = ['seq' => $seq, 'check' => $check];
        } else {
            // This process appended to some shards since: their entries still fit (the bytes they cover
            // didn't change), their newer lines are checked; a new shard has no entry
            $prefix = $this->layout->genDir($dbname) . 'segments/s';
            $len = strlen($prefix);
            foreach ($this->segWrites[$lockPath]['paths'] as $dataPath => $at) {
                if ($at > $state['seq'] && strncmp($dataPath, $prefix, $len) === 0) {
                    $shardId = (int)substr($dataPath, $len);
                    if (!isset($state['check'][$shardId])) {
                        $state['check'][$shardId] = isset($global['sh'][$shardId]);
                    }
                }
            }
            $state['seq'] = $seq;
        }
        $this->globalSkip[$lockPath][$path] = $state;
        return $state['check'];
    }

    /**
     * True when a shard's data lines after a global entry (whose bytes are covered) may hold a value
     * matching $match (callable(record) => bool)
     */
    public function shardTailMayMatch($dbname, $shardId, array $entry, callable $match)
    {
        if ($this->shardDataSize($dbname, $shardId) <= (int)$entry['s']) {
            return false;
        }
        $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
        if ($index === null) {
            return true;
        }
        foreach ($this->secondary->segmentTail($dbname, $shardId, (int)$entry['s'], (int)$index['s']) as [$k, $record]) {
            $this->indexStats['tailRows']++; // @test
            if ($record !== null && $match($record)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Shards of a sharded database that can contain matches for the equality filters (null = all shards). Whether
     * the database is sharded is asked by the caller.
     * @return array|null
     */
    public function targetShardsFromGlobalIndex($dbname, array $filters, bool $always = false)
    {
        if ((!$this->fieldIndexEnabled && !$always) || empty($filters)) {
            return null; // (the caller asks whether the database is sharded: one without shards makes no service for this)
        }
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        $targets = null;
        $lockPath = null;
        foreach ($filters as $field => $value) {
            if ($field === 'key' || !(is_scalar($value) || $value === null) || !in_array((string)$field, $manifest['fields'], true)) {
                continue;
            }
            // Paths built here, not by the helpers: this runs for every lookup of a sharded database
            $lockPath = $lockPath ?? $this->locks->getLockPath($dbname);
            $path = $this->layout->genDir($dbname) . 'indexes/' . ($this->indexTokens[(string)$field] ?? $this->secondary->indexToken($field)) . '.gfx';
            $bucket = is_string($value) ? 's' . $value : \noneDB\Internal\Query\Values::valueKey($value);
            // The value's holders: by the exact map when this process has one, else by the filters
            $hotKey = $path . '#hot';
            $hot = $this->fieldIndexCache[$hotKey] ?? null;
            $held = null;
            if ($hot === null) {
                $global = $this->fieldIndexCache[$path] ?? null;
                if (isset($global['body']) && empty($global['cols']) && array_key_exists($hotKey, $this->fieldIndexCache)) {
                    // No map will come and the body is held: this is the warm lookup of such a process
                    $this->cacheTouch[$path] = ++$this->cacheTick;
                    $this->metrics['hits']++;
                    $this->indexStats['bodyLookups']++; // @test
                    $held = ShardFilters::holdersIn($global['body'], $global['bits'], $global['width'] >> 3, $bucket);
                } else {
                    $global = $this->readGlobalFieldIndex($dbname, $field, $path);
                    if ($global !== null && isset($global['ses']) && $global['ses'] !== $this->sessionCounter) {
                        $this->fieldIndexCache[$path]['ses'] = $this->sessionCounter; // an operation of the file
                        $global['uses'] = ++$this->fieldIndexCache[$path]['uses'];
                    }
                    $hot = $global === null ? null : $this->globalHotMap($dbname, $field, $hotKey, $global);
                }
            } else {
                $this->cacheTouch[$hotKey] = ++$this->cacheTick;
                $this->metrics['hits']++;
            }
            if ($hot !== null) {
                $held = $hot['map'][$bucket] ?? [];
                $held = is_int($held) ? [$held] : $held;
                $state = $this->globalSkip[$lockPath][$hotKey] ?? null;
                $check = $state !== null && $state['seq'] === ($this->segWrites[$lockPath]['seq'] ?? 0)
                    ? $state['check'] : $this->globalCheckShards($dbname, $hot, $hotKey, $lockPath);
                $shards = empty($check) ? $held : $this->withTailHolders($dbname, $field, $bucket, $hot, $held, $check);
                $targets = $targets === null ? $shards : array_values(array_intersect($targets, $shards));
                continue;
            }
            $held = $held ?? ($global === null ? null : $this->globalHolders($path, $bucket));
            if ($held === false) {
                // Another process replaced the file since its header was read here: read again
                unset($this->fieldIndexCache[$path]);
                $global = $this->readGlobalFieldIndex($dbname, $field, $path);
                $held = $global === null ? null : $this->globalHolders($path, $bucket);
            }
            if (!is_array($held)) {
                // None, damaged (or replaced again): made again from the shards
                if ($this->noWrites > 0 || $this->multiLock > 0) {
                    continue; // checkIntegrity(), a snapshot: build nothing, skip nothing
                }
                try {
                    $global = $this->locks->withLock($dbname, true, function () use ($dbname, $field) {
                        return $this->rebuildGlobalFieldIndex($dbname, $field);
                    }, 'buildFieldIndex');
                } catch (\RuntimeException $e) {
                    if ($e->getCode() !== 0) {
                        throw $e; // the session: no lock (LOCK_FAILED), maintenance, damage, ... (fail-closed)
                    }
                    continue; // the file can't be written (a derived file): no shard is skipped for this field
                }
                $held = $this->globalHolders($path, $bucket);
                if (!is_array($held)) {
                    continue;
                }
            }
            // The shards whose entry can't rule a value out (worked out once per state of the data)
            $state = $this->globalSkip[$lockPath][$path] ?? null;
            $check = $state !== null && $state['seq'] === ($this->segWrites[$lockPath]['seq'] ?? 0)
                ? $state['check'] : $this->globalCheckShards($dbname, $global, $path, $lockPath);
            $shards = empty($check) ? $held : $this->withTailHolders($dbname, $field, $bucket, $global, $held, $check);
            $targets = $targets === null ? $shards : array_values(array_intersect($targets, $shards));
        }
        return $targets;
    }

    /**
     * The shards a lookup reads: the holders by the global index, the shards its entries can't rule the value out
     * for ($check: shard => false, no fitting entry: read; true: its newer lines may hold it) and of those with
     * newer lines the ones whose lines hold it
     * @return int[] ascending
     */
    private function withTailHolders($dbname, $field, $bucket, array $global, array $held, array $check)
    {
        $holds = $held === [] ? [] : array_flip($held);
        $more = [];
        foreach ($check as $shardId => $tail) {
            if (isset($holds[$shardId])) {
                continue;
            }
            if ($tail && isset($global['sh'][$shardId])) {
                // The lines after its entry: asked of the set of values they hold (SecondaryFiles::tailHolds()),
                // not of every line. A shard that has no entry in this index is read
                $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
                if ($index !== null && !$this->secondary->tailHolds($dbname, $shardId, (int)$global['sh'][$shardId]['s'], (int)$index['s'], $field, $bucket)) {
                    continue;
                }
            }
            $more[] = $shardId;
        }
        if ($more === []) {
            return $held; // the holders alone, ascending as they are
        }
        $shards = array_merge($held, $more);
        sort($shards);
        return $shards;
    }

    /** The largest database (records) an exact map is made for: making it reads every shard's `.fx` whole (§6.5.2) */
    private const EXACT_MAP_RECORDS = 1000000;

    /**
     * The exact map of the values of a global field index to the shards that hold them, built from every shard's
     * field index file at the global index's second operation (lock session) when memory allows: warm lookups
     * without the filters (docs/STORAGE_FORMAT.md §6.5.2 "Lookup"). The files are read, not loaded into the cache;
     * a shard whose file doesn't fit its data has no entry (it is read). The map describes each shard at the bytes
     * its file covers, as the global file's entries do: newer lines are checked, a shard whose data was replaced is
     * read. It stays until the cache drops it. ['le', 'sh' => [shard => entry], 'map' => [bucket => shard |
     * [shards]]]; null when there is none: before the second operation, in checkIntegrity() or a snapshot, or
     * when it doesn't fit (cached as null, the filters answer)
     * @param string $key Its cache key (the global file's path and "#hot"); the caller found nothing under it
     * @return array|null
     */
    private function globalHotMap($dbname, $field, $key, array $global)
    {
        if (array_key_exists($key, $this->fieldIndexCache)) {
            return null; // didn't fit (an exact map would have been found by the caller)
        }
        if (!isset($global['uses']) || $global['uses'] < 2 || $this->noWrites > 0 || $this->multiLock > 0) {
            return null;
        }
        // Made where it can pay: a web server's request ends with its statics (§6.5.2), and over a million records the
        // build (every shard's file read whole) costs seconds. Elsewhere the filters answer
        $sapi = PHP_SAPI; // @prod
        $sapi = $this->rt->sapi ?? PHP_SAPI; // @test
        $records = self::EXACT_MAP_RECORDS; // @prod
        $records = $this->rt->exactMapRecords ?? self::EXACT_MAP_RECORDS; // @test
        if ($sapi !== 'cli' || (int)($this->shardMeta->getCachedMeta($dbname)['totalRecords'] ?? 0) > $records) {
            $this->fieldIndexCache[$key] = null;
            return null;
        }
        $limit = \noneDB\Internal\Cache\CacheManager::cacheLimitBytes();
        // The file's sizes bound the map: at most bits / 32 values per shard entry (bits ≥ 32 · the largest c), about
        // 32 bytes a pair. A map whose bound is over the room left under half of the limit is not built, and nothing
        // is read for it (§6.5.2)
        if ($limit > 0 && memory_get_usage() + count($global['sh']) * $global['bits'] > intdiv($limit, 2)) {
            $this->fieldIndexCache[$key] = null;
            return null;
        }
        $lock = $this->locks->getLockPath($dbname);
        $hot = ['le' => isset($this->lockRegistry[$lock]) ? $this->locks->registryEpoch($lock) : null, 'sh' => [], 'map' => []];
        foreach ($this->segments->listSegments($dbname) as $shardId) {
            $path = $this->fieldIndex->getFieldIndexPath($dbname, $field, $shardId);
            $header = $this->secondary->readSecondaryHeader($path);
            $buckets = null;
            if ($header !== null && ($header['v'] ?? null) === FieldIndex::version($field) && $this->secondary->secondaryFits($dbname, $shardId, $header, 'fx', $field)) {
                $held = $this->fieldIndexCache[$path] ?? null;
                if ($held !== null && $held['file'] === $header['w']) {
                    $buckets = $held['b']; // this process holds the file's buckets as they are: no second decode
                } else {
                    $file = $this->secondary->readSecondaryFile($path);
                    // (the file read whole must be the one whose header was checked)
                    $buckets = $file === null || ($file[0]['w'] ?? null) !== $header['w'] ? null : $this->fieldIndex->decodeFieldIndexBody($file[0], $file[1]);
                }
            }
            if ($buckets !== null) {
                $map = &$hot['map'];
                foreach (array_keys($buckets) as $bucket) {
                    if (!isset($map[$bucket])) {
                        $map[$bucket] = $shardId;
                    } elseif (is_int($map[$bucket])) {
                        $map[$bucket] = [$map[$bucket], $shardId];
                    } else {
                        $map[$bucket][] = $shardId;
                    }
                }
                unset($map);
                $hot['sh'][$shardId] = ['s' => (int)$header['s'], 'e' => $header['e'], 'h' => $header['h']];
            }
            unset($file, $buckets, $held);
            $this->cache->evictBetweenSegments();
            if ($limit > 0 && memory_get_usage() > intdiv($limit, 2)) {
                $this->fieldIndexCache[$key] = null; // the map would take more than the cache leaves it
                return null;
            }
        }
        $this->fieldIndexCache[$key] = $hot;
        $this->cacheTouch[$key] = ++$this->cacheTick; // made now: not the first to go
        $this->cacheGrew = true;
        return $hot;
    }

    /**
     * Delete the global field index file
     */
    public function deleteGlobalFieldIndex($dbname, $field)
    {
        $path = $this->getGlobalFieldIndexPath($dbname, $field);
        clearstatcache(true, $path);
        if (file_exists($path)) {
            $this->io->fsUnlink($path);
        }
        $lock = $this->locks->getLockPath($dbname);
        unset($this->fieldIndexCache[$path], $this->fieldIndexCache[$path . '#hot'], $this->globalSkip[$lock][$path], $this->globalSkip[$lock][$path . '#hot']);
    }
}
