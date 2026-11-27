<?php

// Secondary index files: names, headers, checkpoints, data tails (docs/STORAGE_FORMAT.md §6.5)

namespace noneDB\Internal\Index;

use noneDB\Internal\Query\Values;

use function array_merge, array_slice, basename, clearstatcache, count, fclose, fgets, file_get_contents, fopen, hash,
intdiv, is_array, is_int, is_string, json_decode, max, preg_match, preg_replace, stream_get_contents,
strlen, strpos, strtolower, substr;

use const LOCK_EX, LOCK_SH, PHP_INT_MAX;

/**
 * @internal
 */
final class SecondaryFiles
{
    /** @var \noneDB\Internal\Core\Kernel */
    private $k;
    /** @var \noneDB\Internal\Cache\Runtime */
    private $rt;

    private $currentGenerations;
    private $fieldIndexCache;
    private $genPaths;
    private $indexCache;
    private $lockPaths;
    private $spatialIndexCache;
    private $verifiedIndexes;
    private $cacheTick;
    private $indexTokens;
    private $lockRegistry;
    private $metrics;
    private $multiLock;
    private $noWrites;
    private $secondaryChecked;
    private $tailCache;
    private $indexStats; // @test
    private $cache;
    private $checkpoints;
    private $fieldIndex;
    private $globalFieldIndex;
    private $io;
    private $layout;
    private $locks;
    private $rtree;
    private $segments;

    public function __construct(\noneDB\Internal\Core\Kernel $k)
    {
        $this->k = $k;
        $this->rt = $k->rt;
        unset($this->cache, $this->checkpoints, $this->fieldIndex, $this->globalFieldIndex, $this->io, $this->layout, $this->locks, $this->rtree, $this->segments);
    }

    /**
     * Bind what this service uses: the instance's values and the process-wide ones by reference, the
     * other services by handle (Kernel calls it once every service exists)
     */
    public function bind(): void
    {
        $this->currentGenerations = &$this->k->currentGenerations;
        $this->fieldIndexCache = &$this->k->fieldIndexCache;
        $this->genPaths = &$this->k->genPaths;
        $this->indexCache = &$this->k->indexCache;
        $this->lockPaths = &$this->k->lockPaths;
        $this->spatialIndexCache = &$this->k->spatialIndexCache;
        $this->verifiedIndexes = &$this->k->verifiedIndexes;
        $this->cacheTick = &$this->rt->cacheTick;
        $this->indexTokens = &$this->rt->indexTokens;
        $this->lockRegistry = &$this->rt->lockRegistry;
        $this->metrics = &$this->rt->metrics;
        $this->multiLock = &$this->rt->multiLock;
        $this->noWrites = &$this->rt->noWrites;
        $this->secondaryChecked = &$this->rt->secondaryChecked;
        $this->tailCache = &$this->rt->tailCache;
        $this->indexStats = &$this->rt->indexStats; // @test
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
        $this->io = null;
        $this->layout = null;
        $this->locks = null;
        $this->rtree = null;
        $this->segments = null;
        $this->k = null;
        $this->rt = null;
    }


    /**
     * File name part of an index on $field (at most 40 bytes)
     */
    public function indexToken($field)
    {
        $field = (string)$field;
        if (isset($this->indexTokens[$field])) {
            return $this->indexTokens[$field];
        }
        $token = preg_match('/^[a-z0-9_]{1,40}$/D', $field) === 1 ? $field
            : substr(strtolower(preg_replace('/[^A-Za-z0-9_]/', '_', $field)), 0, 24) . '-' . substr(hash('sha256', $field), 0, 12);
        if (count($this->indexTokens) > 4096) {
            $this->indexTokens = [];
        }
        return $this->indexTokens[$field] = $token;
    }

    /**
     * Path of a secondary index file: 'fx' / 'rx' per segment, 'gfx' / 'grx' per database
     */
    public function secondaryPath($dbname, $kind, $field, $shardId = null)
    {
        $k = $shardId ?? -1;
        $paths = $this->genPaths[$dbname] ?? null;
        if (isset($paths['x'][$kind][$field][$k]) && $paths['gen'] === ($this->currentGenerations[$this->lockPaths[$dbname]] ?? null)) {
            return $paths['x'][$kind][$field][$k];
        }
        $dir = $this->layout->genDir($dbname);
        if (isset($this->genPaths[$dbname]['x'][$kind][$field][$k])) {
            return $this->genPaths[$dbname]['x'][$kind][$field][$k];
        }
        $dir .= ($kind === 'fx' || $kind === 'gfx' ? 'indexes/' : 'spatial/');
        $path = $kind === 'gfx' || $kind === 'grx' ? $dir . $this->indexToken($field) . '.' . $kind
            : $dir . \noneDB\Internal\Storage\Layout::segmentName($shardId) . '.' . $this->indexToken($field) . '.' . $kind;
        return $this->genPaths[$dbname]['x'][$kind][$field][$k] = $path;
    }

    /**
     * The key index of a segment for a secondary index check: the cached one when it is known to cover
     * the data file (no function call chain on the hot path), else readJsonlIndex()
     */
    public function currentKeyIndex($dbname, $shardId)
    {
        $path = $this->checkpoints->getJsonlIndexPath($dbname, $shardId);
        if (isset($this->verifiedIndexes[$path], $this->indexCache[$path])) {
            $this->metrics['hits']++;
            return $this->indexCache[$path];
        }
        return $this->checkpoints->readJsonlIndex($dbname, $shardId);
    }

    /**
     * [header, body] of a secondary index file; null when it is missing or its header is unreadable
     */
    public function readSecondaryFile($path)
    {
        clearstatcache(true, $path);
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return null;
        }
        $line = fgets($fp);
        $body = $line === false ? '' : (string)stream_get_contents($fp);
        fclose($fp);
        $this->cache->noteIndexRead(($line === false ? 0 : strlen($line)) + strlen($body));
        $header = $line === false ? null : \noneDB\Internal\Storage\KeyIndex::openHeader($line);
        return is_array($header) ? [$header, $body] : null;
    }

    /**
     * Only the header line of a secondary index file (null: missing or unreadable)
     */
    public function readSecondaryHeader($path)
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return null;
        }
        $line = fgets($fp);
        fclose($fp);
        $this->cache->noteIndexRead($line === false ? 0 : strlen($line));
        return $line === false ? null : \noneDB\Internal\Storage\KeyIndex::openHeader($line);
    }

    /**
     * Write a secondary index file (header line + body). A checkpoint: no generation bump, its content is
     * the same whoever writes it.
     * @throws \RuntimeException
     */
    public function writeSecondaryFile($dbname, $path, array $header, $body)
    {
        $line = $this->io->encodeHeader($header);
        if ($line === false || !$this->io->writeDerivedFile($path, $line . "\n" . $body)) {
            throw new \RuntimeException("noneDB: failed to write index " . basename($path) . " of database '{$dbname}'");
        }
    }

    /**
     * The segment's key index, with an epoch: an index without one (rebuilt without a checkpoint) gets its
     * checkpoint written first (exclusive lock), since secondary indexes name the epoch they belong to
     * @return array|null
     */
    public function keyIndexWithEpoch($dbname, $shardId)
    {
        $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
        if ($index === null || $index['e'] !== null) {
            return $index;
        }
        $lock = $this->locks->getLockPath($dbname);
        if (!isset($this->lockRegistry[$lock]) || $this->lockRegistry[$lock]['mode'] !== LOCK_EX) {
            return $index;
        }
        $this->checkpoints->writeCheckpoint($dbname, $shardId, $index);
        return $this->checkpoints->readJsonlIndex($dbname, $shardId);
    }

    /**
     * True when a secondary index header belongs to the segment as it is: same field, the epoch of its
     * key index, and the bytes it covers unchanged (checked once per epoch and offset)
     */
    public function secondaryFits($dbname, $shardId, array $header, $kind, $field)
    {
        if (($header['kind'] ?? null) !== $kind || ($header['field'] ?? null) !== (string)$field
            || !isset($header['s'], $header['e'], $header['h']) || !is_int($header['s']) || $header['s'] < 0 || !is_string($header['e']) || !is_string($header['h'])) {
            return false;
        }
        $index = $this->checkpoints->readJsonlIndex($dbname, $shardId);
        if ($index === null || $index['e'] === null || $header['e'] !== $index['e'] || $header['s'] > (int)$index['s']) {
            return false;
        }
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        $checked = $index['e'] . ':' . $header['s'] . ':' . $header['h']; // the checksum too: another file may cover the same bytes
        if (($this->secondaryChecked[$dataPath] ?? null) === $checked) {
            return true;
        }
        // The bytes the key index checkpoint covers had their crc checked when it was loaded or written
        $known = $header['s'] === (int)$index['ck'] ? ($index['ckh'] ?? null) : null;
        if (($known ?? $this->checkpoints->segmentCrc($dataPath, $header['s'])) !== $header['h']) {
            return false;
        }
        $this->secondaryChecked[$dataPath] = $checked;
        return true;
    }

    /** After this many calls for lines of a data file, the rows before the lowest start asked for in them are dropped */
    private const TAIL_WINDOW = 32;

    /**
     * Records of the complete data lines [$from, $to) of a segment, in file order: [[key, record or null
     * for a tombstone], ...]. Lines that are neither are skipped (salvaged ones count, as in the key index).
     *
     * The lines decoded last are kept per data file as one range of rows (tailCache): a call for lines in it decodes
     * nothing, a call that reaches further decodes the lines it adds. Callers that follow the data (an index that
     * replays what was written since its last use, the tail of a lookup by pages, tailHolds()) so decode a line once
     * between them (docs/ARCHITECTURE.md "Tails").
     */
    public function segmentTail($dbname, $shardId, $from, $to)
    {
        if ($to <= $from) {
            return [];
        }
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        $range = $this->holdTail($dbname, $shardId, $dataPath, $from, $to);
        if ($range === null) {
            return $this->parseTail($dbname, $shardId, $dataPath, $from, $to)[0]; // what the file gives, kept nowhere
        }
        return $range[1] === count($this->tailCache[$dataPath][2])
            ? $this->tailCache[$dataPath][2] : array_slice($this->tailCache[$dataPath][2], $range[0], $range[1]);
    }

    /**
     * True when a complete data line of [$from, $to) of a segment may give $field the value of bucket id $bucket
     * (Values::valueKey): never false for a value one of those lines holds. The bucket ids of the lines since $from
     * are a set per field that takes each line in once: the answer is one lookup, whatever the number of lines.
     */
    public function tailHolds($dbname, $shardId, $from, $to, $field, $bucket)
    {
        if ($to <= $from) {
            return false;
        }
        $dataPath = $this->segments->segDataPath($dbname, $shardId);
        // The field's set: [the byte its lines begin at, the byte they end at, bucket id => true]
        $known = isset($this->tailCache[$dataPath][4][$field]) && $this->tailCache[$dataPath][4][$field][0] === $from
            ? $this->tailCache[$dataPath][4][$field][1] : null;
        if ($known !== null && $known >= $to) {
            $this->tailCache[$dataPath][7] = ++$this->cacheTick;
            return isset($this->tailCache[$dataPath][4][$field][2][$bucket]);
        }
        $range = $this->holdTail($dbname, $shardId, $dataPath, $known ?? $from, $to);
        if ($range === null) {
            return true; // unknown: the caller looks into the segment
        }
        $entry = &$this->tailCache[$dataPath];
        if ($known === null) {
            $entry[4][$field] = [$from, $from, []]; // none, or of lines from another byte on (a new global entry)
        }
        for ($i = $range[0], $end = $range[0] + $range[1]; $i < $end; $i++) {
            $this->indexStats['tailRows']++; // @test
            $record = $entry[2][$i][1];
            if ($record !== null) {
                $value = Values::fieldValue($record, $field, $has);
                if ($has && $this->fieldIndex->isIndexableValue($value)) {
                    $entry[4][$field][2][Values::valueKey($value)] = true;
                }
            }
        }
        $entry[4][$field][1] = $to;
        return isset($entry[4][$field][2][$bucket]);
    }

    /**
     * Make tailCache hold the rows of the lines [$from, $to) of a data file: [first row, number of rows] of them, or
     * null when the file doesn't give those bytes (nothing of the file is kept then). An entry is [from, to, rows,
     * the offset of each row's line, the sets of tailHolds() per field, the lowest start asked for and the calls of
     * the running window, the tick of its last use]. The entry is changed in place, never copied: an append costs
     * what it adds. An entry that is there keeps its sets whatever happens to its rows (they have their own bytes).
     * Over the cache limit the entries go with the least recently used ones (CacheManager::evictCaches()).
     */
    private function holdTail($dbname, $shardId, $dataPath, $from, $to): ?array
    {
        if (!isset($this->tailCache[$dataPath])) {
            if (count($this->tailCache) > 64) {
                $this->tailCache = [];
            }
            $this->tailCache[$dataPath] = [$from, $from, [], [], [], PHP_INT_MAX, 0, 0];
        }
        $entry = &$this->tailCache[$dataPath];
        $entry[7] = ++$this->cacheTick;
        if ($to < $entry[0] || $from > $entry[1]) {
            // Lines apart from the ones held: the rows start over
            $entry[0] = $entry[1] = $from;
            $entry[2] = $entry[3] = [];
        }
        if ($from < $entry[0]) {
            [$rows, $offsets, $whole] = $this->parseTail($dbname, $shardId, $dataPath, $from, $entry[0]);
            if (!$whole) {
                unset($entry, $this->tailCache[$dataPath]);
                return null;
            }
            $entry[2] = array_merge($rows, $entry[2]);
            $entry[3] = array_merge($offsets, $entry[3]);
            $entry[0] = $from;
        }
        $end = $entry[1];
        $had = count($entry[2]);
        if ($to > $end) {
            [$rows, $offsets, $whole] = $this->parseTail($dbname, $shardId, $dataPath, $end, $to);
            if (!$whole) {
                unset($entry, $this->tailCache[$dataPath]);
                return null;
            }
            foreach ($rows as $i => $row) {
                $entry[2][] = $row;
                $entry[3][] = $offsets[$i];
            }
            $entry[1] = $to;
        }
        // The rows asked for: most calls begin where the rows ended before (the lines written since) or with the first
        $first = $from === $end ? $had : ($from === $entry[0] ? 0 : self::rowAt($entry[3], $from));
        $count = ($to === $entry[1] ? count($entry[2]) : self::rowAt($entry[3], $to)) - $first;
        if ($from < $entry[5]) {
            $entry[5] = $from;
        }
        if (++$entry[6] >= self::TAIL_WINDOW) {
            if ($entry[5] > $entry[0]) {
                // No call of the window began before: the rows before it are behind everyone who asks
                $cut = self::rowAt($entry[3], $entry[5]);
                $entry[2] = array_slice($entry[2], $cut);
                $entry[3] = array_slice($entry[3], $cut);
                $entry[0] = $entry[5];
                $first -= $cut;
            }
            $entry[5] = PHP_INT_MAX;
            $entry[6] = 0;
        }
        return [$first, $count];
    }

    /** The first row whose line begins at or after $offset (the number of rows when none does) */
    private static function rowAt(array $offsets, int $offset): int
    {
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($offsets[$middle] < $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        return $low;
    }

    /**
     * Decode the complete lines of bytes [$from, $to) of a data file: [rows, the offset of each row's line, whether
     * the file gave all of those bytes]
     */
    private function parseTail($dbname, $shardId, $dataPath, $from, $to): array
    {
        $bytes = @file_get_contents($dataPath, false, null, $from, $to - $from);
        if ($bytes === false) {
            return [[], [], false];
        }
        $rows = [];
        $offsets = [];
        $pos = 0;
        $bounds = null; // the keys of the segment [first, the one after the last], for a line that doesn't decode
        while (($newline = strpos($bytes, "\n", $pos)) !== false) {
            $json = substr($bytes, $pos, $newline - $pos);
            $start = $from + $pos;
            $pos = $newline + 1;
            $this->indexStats['tailLines']++; // @test
            $record = json_decode($json, true);
            if (is_array($record) && count($record) === 1 && isset($record['__nonedb_deleted']) && is_int($record['__nonedb_deleted'])) {
                $rows[] = [$record['__nonedb_deleted'], null];
                $offsets[] = $start;
                continue;
            }
            if (is_array($record) && isset($record['key']) && is_int($record['key'])) {
                $rows[] = [$record['key'], $record];
                $offsets[] = $start;
                continue;
            }
            if ($bounds === null) {
                $size = $shardId === null ? null : $this->segments->shardSizeOf($dbname);
                $bounds = $size === null ? [0, null] : [$shardId * $size, $shardId * $size + $size];
            }
            $entry = $this->checkpoints->salvageLine($json, $start, [], $bounds[0], $bounds[1]);
            if ($entry !== null) {
                $rows[] = $entry[0] === 't' ? [$entry[1], null] : [$entry[1], json_decode(substr($json, $entry[2], $entry[3]), true)];
                $offsets[] = $start;
            }
        }
        return [$rows, $offsets, strlen($bytes) === $to - $from];
    }

    /**
     * A global index (gfx / grx) about to be rewritten, which stamps it with the current lock epoch: when
     * it was written under another epoch (a data file may have been replaced since), only the entries that
     * still fit their shard are kept, so the new stamp vouches for no stale entry
     */
    public function freshGlobalEntries($dbname, array $global)
    {
        $lockPath = $this->locks->getLockPath($dbname);
        if ($global['le'] !== null && isset($this->lockRegistry[$lockPath]) && $global['le'] === $this->locks->registryEpoch($lockPath)) {
            return $global;
        }
        foreach ($global['sh'] as $shardId => $entry) {
            if ($this->globalFieldIndex->globalEntryFits($dbname, $shardId, $entry, null)) {
                continue;
            }
            unset($global['sh'][$shardId], $global['cols'][$shardId]);
        }
        return $global;
    }

    /**
     * True when the tail of a secondary index (data after the bytes it covers) is long enough to write a
     * new checkpoint of it
     */
    public function secondaryTailIsLong($covered, $end, $fileBytes)
    {
        return $end - $covered >= max(self::SECONDARY_TAIL_BYTES, intdiv((int)$fileBytes, 4));
    }

    /**
     * True for an entry of a global index: it names the bytes of a shard's segment index that it describes (§6.5)
     */
    public static function isEntry($entry)
    {
        return is_int($entry['s'] ?? null) && $entry['s'] >= 0 && is_string($entry['e'] ?? null) && is_string($entry['h'] ?? null);
    }

    /**
     * A reader that loaded a secondary index and replayed a long tail writes a new checkpoint of it (and of
     * its shard's global entry), so the next process doesn't replay the same lines again. Under the shared
     * lock only: never inside a write session (whose appends a rollback may still cut), not for
     * checkIntegrity(), explain() or a snapshot. Best effort, no generation bump: the content is a function
     * of the data.
     * @return bool True when one is due but was put off (checkIntegrity(), explain(), a join): the caller
     *              marks the cached index ("due") and the next plain read of this process writes it
     */
    public function maybeSecondaryReaderCheckpoint($dbname, $shardId, $kind, $field, array $index)
    {
        $lock = $this->locks->getLockPath($dbname);
        if ($index['e'] === null
            || !$this->secondaryTailIsLong((int)$index['ck'], (int)$index['s'], (int)$index['bytes'])) {
            return false;
        }
        if ($this->noWrites > 0 || $this->multiLock > 0) {
            return true; // explain(), checkIntegrity(), a join: due, the next plain read of this process writes it
        }
        if (!isset($this->lockRegistry[$lock]) || $this->lockRegistry[$lock]['mode'] !== LOCK_SH) {
            return false; // a write session: checkpointSegmentSecondaries() at its end
        }
        try {
            if ($kind === 'fx') {
                $this->fieldIndex->writeFieldIndex($dbname, $field, $index, $shardId);
                if ($shardId !== null) {
                    $this->globalFieldIndex->updateGlobalFieldShard($dbname, $field, $shardId, $index);
                }
            } else {
                $this->rtree->writeSpatialIndex($dbname, $field, $index, $shardId);
                if ($shardId !== null) {
                    $this->rtree->updateGlobalSpatialShard($dbname, $field, $shardId, $index);
                }
            }
        } catch (\Throwable $e) {
            if ($e->getCode() === \noneDB::LOCK_FAILED) {
                throw $e;
            }
            // never needed for correctness: the next load replays the lines again
        }
        return false;
    }

    /**
     * End of a write session: write new checkpoints of the field and spatial indexes of a changed segment
     * that this process has loaded and whose tail is long, and their global shard summaries (exclusive
     * lock, best effort). An index nobody here uses isn't loaded for it: a writer that only writes keeps
     * no secondary index in memory, and the next reader that loads it writes the checkpoint.
     */
    public function checkpointSegmentSecondaries($dbname, $shardId)
    {
        $manifest = $this->fieldIndex->getIndexManifest($dbname);
        if (empty($manifest['fields']) && empty($manifest['spatial'])) {
            return;
        }
        $key = $this->keyIndexWithEpoch($dbname, $shardId);
        if ($key === null || $key['e'] === null) {
            return;
        }
        foreach (['fx' => $manifest['fields'], 'rx' => $manifest['spatial']] as $kind => $fields) {
            foreach ($fields as $field) {
                $path = $this->secondaryPath($dbname, $kind, $field, $shardId);
                $cached = $kind === 'fx' ? ($this->fieldIndexCache[$path] ?? null) : ($this->spatialIndexCache[$path] ?? null);
                if ($cached === null && $kind === 'fx' && isset($this->fieldIndexCache[$path . '#pg'])) {
                    // used here through point lookups (pages of its file): in use like a loaded one
                    $paged = $this->fieldIndexCache[$path . '#pg'];
                    $cached = ['e' => $paged['h']['e'] ?? null, 'ck' => (int)$paged['h']['s'], 'bytes' => $paged['size']];
                }
                if ($cached === null || $cached['e'] !== $key['e']) {
                    continue; // not used here (or of another epoch): the reader that uses it checkpoints it
                }
                $covered = (int)$cached['ck'];
                $bytes = (int)$cached['bytes'];
                if (!$this->secondaryTailIsLong($covered, (int)$key['s'], $bytes)) {
                    continue;
                }
                try {
                    if ($kind === 'fx') {
                        $index = $this->fieldIndex->ensureSegmentFieldIndex($dbname, $shardId, $field);
                        if ($index !== null) {
                            $this->fieldIndex->writeFieldIndex($dbname, $field, $index, $shardId);
                            if ($shardId !== null) {
                                $this->globalFieldIndex->updateGlobalFieldShard($dbname, $field, $shardId, $index);
                            }
                        }
                    } else {
                        $index = $this->rtree->ensureSegmentSpatialIndex($dbname, $field, $shardId);
                        $this->rtree->writeSpatialIndex($dbname, $field, $index, $shardId);
                        if ($shardId !== null) {
                            $this->rtree->updateGlobalSpatialShard($dbname, $field, $shardId, $index);
                        }
                    }
                } catch (\Throwable $e) {
                    if ($e->getCode() === \noneDB::LOCK_FAILED) {
                        throw $e;
                    }
                    // never needed for correctness: the next load replays a longer tail
                }
            }
        }
    }
    // ==========================================
    // SECONDARY INDEX FILES
    // ==========================================
    // A field index (.fx), an R-tree (.rx) and the global shard summaries (.gfx, .grx) are checkpoints
    // of their segment's data, like the key index: line 1 of the file is a header with the field, the
    // data bytes "s" it covers, the crc32b "h" of the bytes before s and the epoch "e" of the key index it
    // was made with; the body follows. An index is a function of the data alone: loading it replays the
    // data lines after s (in memory), so writes never touch it, and a crash, a rollback or another
    // process's writes can't leave it stale. Once its tail reached 64 KiB (or a quarter of the index file),
    // the process that uses it writes a new checkpoint: a reader that loaded it, or a write session that
    // has it loaded (a process that only writes never loads it). An index whose epoch or bytes don't fit
    // the segment is rebuilt from the data (exclusive lock).
    // Names (in the active generation): indexes/{seg}.{token}.fx, indexes/{token}.gfx,
    // spatial/{seg}.{token}.rx, spatial/{token}.grx; the token is the field when it is [a-z0-9_]{1,40},
    // else a lower-case prefix and 12 hex digits of its sha256: at most 40 bytes, and fields that differ
    // only in case ("city", "City") never share a file.

    public const SECONDARY_TAIL_BYTES = 65536;
}
