<?php

// Coherence of what the engine caches and derives with the data files: a check that runs while a lock session
// holds its lock (the test build's session hook), in tests only

namespace noneDB\Tests\Support;

/**
 * Everything the engine keeps about a database besides its data (key indexes, field indexes, global indexes, counters,
 * cached sizes) has to say what the data files say. This class works that out from the data files alone, with the
 * independent codecs of Formats, and compares:
 *
 *  - in memory: a key index, a field index and a cached size or record must describe the bytes they cover;
 *  - on disk: a derived file the engine would use (it fits its data by the rules of docs/STORAGE_FORMAT.md §6.4,
 *    §6.5) must describe those bytes, and shards.json must count what the shards hold;
 *  - a session that wrote nothing keeps the key indexes it found;
 *  - the state record: what a process parsed of the lock file, and what a session holds of it, say what its bytes
 *    say; a session that may recover begins and ends well with no transaction pending in the file (§4.2.1, §7.4).
 *
 * It never calls the engine's read or write paths (a second handle on LOCK would wait for the session's own lock)
 * and writes nothing: a check leaves the files and the caches as they are. A difference is a finding, collected and
 * returned by take(); nothing is thrown into the engine.
 */
final class CacheCoherence
{
    /** @var array<string, true> finding => true (each is reported once) */
    private static $findings = [];
    /** @var array<string, array> lock path => what the session held when it began */
    private static $begun = [];
    /** @var int sessions checked */
    private static $checked = 0;
    /** @var int checks left out: the database's data files are larger than $limit */
    private static $skipped = 0;
    /** @var int data bytes of a database above which it is not checked (a check reads every data file) */
    private static $limit = 4194304;
    /** @var string|null a file every finding is appended to as it is found (the process may not live to report it) */
    private static $sink = null;
    private static $busy = false;

    public static function enable(int $limit = 4194304, ?string $sink = null): void
    {
        self::$limit = $limit;
        self::$sink = $sink;
        Testing::set('sessionHook', [self::class, 'session']);
    }

    public static function disable(): void
    {
        Testing::set('sessionHook', null);
        self::$begun = [];
        self::$sink = null;
    }

    private static function found(string $finding): void
    {
        if (!isset(self::$findings[$finding]) && self::$sink !== null) {
            file_put_contents(self::$sink, json_encode($finding) . "\n", FILE_APPEND | LOCK_EX);
        }
        self::$findings[$finding] = true;
    }

    /** The findings so far (and forget them) */
    public static function take(): array
    {
        $findings = array_keys(self::$findings);
        self::$findings = [];
        return $findings;
    }

    /** [sessions checked, checks left out for their size] since the last call */
    public static function counts(): array
    {
        $counts = [self::$checked, self::$skipped];
        self::$checked = self::$skipped = 0;
        return $counts;
    }

    /** The session hook: 'begin' and 'upgrade' after the state record was read, 'end' before the lock is released */
    public static function session(string $at, string $dbname, string $lockPath, ?bool $ok): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            $entry = Testing::get('lockRegistry')[$lockPath] ?? null;
            if ($at === 'begin') {
                self::$begun[$lockPath] = self::held($lockPath);
            }
            foreach (self::check($lockPath, $entry) as $finding) {
                self::found("$dbname [$at]: $finding");
            }
            // A session undoes or completes a pending transaction before it does anything else (§7.4), and one that
            // ends well has closed its own journal. checkIntegrity(), explain() and getMetrics() recover nothing; a
            // session that failed may leave its undo to the next one.
            if (($at !== 'end' || $ok === true) && Testing::get('noWrites') === 0 && is_file($lockPath)) {
                $area = Formats::transactionArea($lockPath);
                if (in_array('m', $area['flags'], true) && $area['header'] !== null && $area['header']['epoch'] === $area['epoch']) {
                    self::found("$dbname [$at]: a transaction is pending in the lock file inside a session that " . ($at === 'end' ? 'ended well' : 'has begun'));
                }
            }
            if ($at === 'end') {
                $begun = self::$begun[$lockPath] ?? null;
                unset(self::$begun[$lockPath]);
                // A session that wrote nothing and ended well (or as a refusal) has no reason to drop a key index
                if ($begun !== null && $entry !== null && empty($entry['wrote']) && ($ok === true || !empty($entry['refused']))
                    && $begun['evictions'] === Testing::get('metrics')['evictions']) {
                    foreach (array_diff_key($begun['indexes'], self::held($lockPath)['indexes']) as $path => $unused) {
                        self::found("$dbname [end]: a session that wrote nothing dropped the key index " . basename($path));
                    }
                }
            }
        } catch (\Throwable $e) {
            self::found("$dbname [$at]: the check itself failed: " . get_class($e) . ': ' . $e->getMessage()
                . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        } finally {
            self::$busy = false;
        }
    }

    /** What the process holds of a database that a session without a write must keep: its verified key indexes */
    private static function held(string $lockPath): array
    {
        $home = dirname($lockPath) . '/';
        $indexes = [];
        $verified = Testing::get('staticVerifiedIndexes');
        foreach (Testing::get('staticIndexCache') as $path => $index) {
            if (strncmp((string)$path, $home, strlen($home)) === 0 && isset($verified[$path])) {
                $indexes[$path] = true;
            }
        }
        return ['indexes' => $indexes, 'evictions' => Testing::get('metrics')['evictions']];
    }

    /**
     * STORAGE_FORMAT.md "rules": `unique` a list of field names, `ttl` null or a field name and a whole number of
     * seconds >= 0, `schema` null or the schema setRules() was given (an object)
     */
    private static function rulesShape(array $record): bool
    {
        $unique = $record['unique'] ?? null;
        if (!is_array($unique) || $unique !== array_values($unique)) {
            return false;
        }
        foreach ($unique as $field) {
            if (!is_string($field) || $field === '') {
                return false;
            }
        }
        $ttl = $record['ttl'] ?? null;
        if ($ttl !== null && !(is_array($ttl) && isset($ttl['field'], $ttl['seconds']) && is_string($ttl['field'])
            && is_int($ttl['seconds']) && $ttl['seconds'] >= 0)) {
            return false;
        }
        $schema = $record['schema'] ?? null;
        return $schema === null || is_array($schema);
    }
    /**
     * The state record (§4.2): the flags a process parsed of the lock file's bytes, and those a session holds, are
     * the flags of those bytes. A flag that is lost here is a recovery that never happens: "m" over an open header
     * is a transaction to undo (§4.2.1). And a session over such a pending transaction holds the record's epoch:
     * the record it would write carries the epoch it holds, and "m" with a header of another epoch is maintenance,
     * which no session ends.
     * @return string[] findings
     */
    private static function stateRecord(string $lockPath, ?array $entry): array
    {
        $raw = (string)file_get_contents($lockPath, false, null, 0, 128);
        $tokens = array_values(array_filter(explode(' ', trim($raw, " \0")), 'strlen'));
        $state = (string)array_shift($tokens);
        $names = function (array $list): array {
            $names = [];
            foreach ($list as $token) {
                $names[$token === 'J' ? 'j' : (strpos((string)$token, '=') === false ? (string)$token : substr((string)$token, 0, strpos((string)$token, '=')))] = true;
            }
            ksort($names);
            return array_keys($names);
        };
        $onDisk = $names($tokens);
        $findings = [];
        $parsed = Testing::get('parsedLockStates')[$lockPath] ?? null;
        if ($parsed !== null && $parsed[0] === $raw && empty($parsed[3])
            && ($parsed[1] !== $state || $names(array_keys(array_filter($parsed[2]))) !== $onDisk)) {
            $findings[] = 'the state record the process parsed of these very bytes says ' . $parsed[1] . ' ' . implode(' ', $names(array_keys(array_filter($parsed[2]))))
                . ', the bytes say ' . $state . ' ' . implode(' ', $onDisk);
        }
        if ($entry !== null && isset($entry['flags']) && empty($entry['flags']['damaged'])) {
            $held = $names(array_keys(array_filter($entry['flags'])));
            if ($held !== $onDisk) {
                $findings[] = 'the session holds the flags [' . implode(' ', $held) . '] of its state record, the lock file has [' . implode(' ', $onDisk) . ']';
            }
            $area = Formats::transactionArea($lockPath);
            $epoch = $entry['epoch'] ?? null;
            if ($epoch === false) {
                $epoch = substr((string)$entry['state'], strpos((string)$entry['state'], ':') + 1); // not parsed yet
            }
            if (!empty($entry['flags']['m']) && in_array('m', $area['flags'], true) && $area['header'] !== null
                && $area['header']['epoch'] === $area['epoch'] && is_string($epoch) && $epoch !== $area['epoch']) {
                $findings[] = "the session holds the epoch $epoch of its state record over a pending transaction, the lock file has {$area['epoch']}";
            }
        }
        return $findings;
    }

    /**
     * Compare what the engine holds and derived of the database of a lock file with its data files.
     * @param array|null $entry The lock registry's entry of the session (null: outside a session; the state record
     *                          is then read from the file)
     * @return string[] findings
     */
    public static function check(string $lockPath, ?array $entry = null): array
    {
        $home = dirname($lockPath) . '/';
        $current = is_file($home . 'CURRENT') ? Formats::openSealedRecord((string)file_get_contents($home . 'CURRENT'), 'current') : null;
        if ($current === null || !is_file($home . 'FORMAT')) {
            return []; // absent, being created or dropped, damaged: there is no data to compare with
        }
        $gen = $home . 'generations/' . $current['generation'] . '/';
        if ($entry !== null) {
            $state = $entry['state'] ?? '';
            $flags = $entry['flags'] ?? [];
        } else {
            // Outside a session: the state record as the file has it (§4.2)
            $tokens = explode(' ', trim((string)file_get_contents($lockPath, false, null, 0, 128), " \0"));
            $state = (string)array_shift($tokens);
            $flags = [];
            foreach (array_filter($tokens, 'strlen') as $token) {
                if ($token === 'J' || strncmp($token, 'j=', 2) === 0) {
                    $flags['j'] = ($flags['j'] ?? []) + ($token === 'J' ? ['*' => true] : array_fill_keys(explode(',', substr($token, 2)), true));
                } else {
                    $flags[strncmp($token, 'g=', 2) === 0 ? 'g' : $token] = true;
                }
            }
        }
        // J: the next session recovers the whole database before it does anything else, and removes the global
        // indexes (§7.3): they decide nothing until then
        $full = isset($flags['j']['*']);
        $lockEpoch = is_string($state) && strpos($state, ':') !== false ? substr($state, strpos($state, ':') + 1) : null;
        $record = self::stateRecord($lockPath, $entry);
        if (!empty($flags['g']) || !empty($flags['c']) || !empty($flags['d']) || !empty($flags['m'])) {
            return $record; // a recovery is pending: the next session does it first
        }
        $shardsPath = $gen . 'shards.json';
        $meta = is_file($shardsPath) ? json_decode((string)file_get_contents($shardsPath), true) : null;
        if (is_file($shardsPath) && (!is_array($meta) || !is_array($meta['shards'] ?? null))) {
            return []; // a counter file that is no record (§5.1: a power-loss artefact): the engine makes it again from the data
        }
        $shardSize = is_array($meta) ? (int)($meta['shardSize'] ?? 0) : 0;
        $files = glob($gen . 'segments/*.jsonl') ?: [];
        $bytes = 0;
        foreach ($files as $file) {
            $bytes += (int)filesize($file);
        }
        if ($bytes > self::$limit) {
            self::$skipped++;
            return [];
        }
        self::$checked++;
        // An instance's caches are compared when it checked them against this very state record: one with caches of
        // its own that hasn't looked since another instance wrote will look at its next session, before it uses them
        $kernels = array_values(array_filter(Testing::kernels(), function ($kernel) use ($lockPath, $state) {
            return ($kernel->generations[$lockPath] ?? null) === $state;
        }));
        $findings = $record;
        $segments = []; // shard id (or 'main') => what is known of the segment
        foreach ($files as $data) {
            $name = basename($data, '.jsonl');
            if ($name !== 'main' && preg_match('/^s(0|[1-9][0-9]*)$/', $name) !== 1) {
                continue; // set aside (an orphan): no segment
            }
            if (($name === 'main') !== ($meta === null) || ($name !== 'main' && $shardSize < 1)) {
                continue; // not a segment of this layout
            }
            $id = $name === 'main' ? null : (int)substr($name, 1);
            $base = $id === null ? 0 : $id * $shardSize;
            $limit = $id === null ? null : $base + $shardSize;
            unset($models); // each segment its own: the closure below is kept for the rules of the global indexes
            $models = []; // bytes covered => the model of those bytes (worked out once per check)
            $modelAt = function (?int $upTo) use (&$models, $data, $base, $limit) {
                return $models[$upTo ?? -1] ?? ($models[$upTo ?? -1] = Formats::segmentOfData($data, $upTo, $base, $limit));
            };
            $model = $modelAt(null);
            if (!$model['clean']) {
                continue; // a line the salvage rule decides about: not a case of this check
            }
            $size = (int)filesize($data);
            $lineEnd = function (int $offset) use ($data, $size): bool {
                return $offset === 0 || ($offset <= $size && file_get_contents($data, false, null, $offset - 1, 1) === "\n");
            };
            $kixPath = substr($data, 0, -6) . '.kix';

            // The checkpoint on disk (§6.4): one that fits its data file holds the keys of the bytes it covers
            $epoch = null;
            try {
                $kix = is_file($kixPath) ? Formats::readKeyIndexFile($kixPath) : null;
            } catch (\UnexpectedValueException $e) {
                $kix = null;
            }
            if ($kix !== null && $kix['header']['s'] <= $size && $lineEnd($kix['header']['s'])
                && Formats::crcBefore($data, $kix['header']['s']) === ($kix['header']['h'] ?? null)) {
                $epoch = $kix['header']['e'] ?? null;
                $at = $modelAt($kix['header']['s']);
                $what = "$name.kix (covers {$kix['header']['s']} bytes)";
                $findings = array_merge($findings, self::differences(
                    $what,
                    $at,
                    $kix['entries'],
                    $kix['header']['live'] ?? null,
                    $kix['header']['n'] ?? null,
                    $kix['header']['d'] ?? null,
                    $kix['header']['t'] ?? null,
                    $limit === null ? null : $limit - $base
                ));
            }

            // The key index in memory: a verified one covers the data file as it is, any other the bytes it says.
            // It names the epoch its checkpoint has (§6.4: a segment has one epoch within a lock epoch), or none
            $onDisk = $epoch;
            foreach ($kernels as $kernel) {
                $index = $kernel->indexCache[$kixPath] ?? null;
                if (!is_array($index)) {
                    continue;
                }
                if (is_string($onDisk) && is_string($index['e'] ?? null) && $index['e'] !== $onDisk) {
                    $findings[] = "the key index of $name in memory has the epoch {$index['e']}, its checkpoint says $onDisk";
                }
                $covered = (int)$index['s'];
                if (isset($kernel->verifiedIndexes[$kixPath])) {
                    $epoch = $index['e'] ?? $epoch;
                    if ($covered !== $model['s']) {
                        $findings[] = "the verified key index of $name covers $covered bytes, the data file's complete lines are {$model['s']}";
                        continue;
                    }
                } elseif ($covered > $size || !$lineEnd($covered)) {
                    $findings[] = "the cached key index of $name covers $covered bytes, which is no line end of its data file ($size bytes)";
                    continue;
                }
                [$offsets, $lengths] = Testing::callStatic('KeyIndex::locate', $index, null);
                $entries = [];
                foreach ($offsets as $key => $offset) {
                    $entries[(int)$key] = [(int)$offset, (int)$lengths[$key]];
                }
                ksort($entries);
                $findings = array_merge($findings, self::differences(
                    "the key index of $name in memory (covers $covered bytes)",
                    $modelAt($covered),
                    $entries,
                    Testing::callStatic('KeyIndex::count', $index),
                    $index['n'] ?? null,
                    $index['d'] ?? null,
                    $index['t'] ?? null,
                    $limit === null ? null : $limit - $base
                ));
            }

            // Field indexes of the segment (§6.5, §6.5.1): the file when it fits, the index in memory
            foreach (glob($gen . 'indexes/' . $name . '.*.fx') ?: [] as $fxPath) {
                try {
                    [$header, $map] = Formats::readFieldIndexFile($fxPath);
                } catch (\UnexpectedValueException $e) {
                    $header = null;
                }
                if (is_array($header) && $epoch !== null && ($header['e'] ?? null) === $epoch && is_int($header['s'] ?? null)
                    && $header['s'] <= $model['s'] && $lineEnd($header['s']) && Formats::crcBefore($data, $header['s']) === ($header['h'] ?? null)
                    && ($header['v'] ?? null) === Formats::fieldIndexVersion((string)$header['field'])) {
                    $findings = array_merge($findings, self::bucketDifferences(
                        basename($fxPath) . " (covers {$header['s']} bytes)",
                        Formats::bucketsOf($modelAt($header['s'])['records'], (string)$header['field']),
                        $map
                    ));
                }
            }
            foreach ($kernels as $kernel) {
                foreach ($kernel->fieldIndexCache as $path => $index) {
                    if (!is_array($index) || ($index['kind'] ?? null) !== 'fx' || !isset($index['b'])
                        || dirname((string)$path) . '/' !== $gen . 'indexes/' || strncmp(basename((string)$path), $name . '.', strlen($name) + 1) !== 0
                        || substr((string)$path, -3) !== '.fx') {
                        continue;
                    }
                    if ($index['e'] === null || $index['e'] !== $epoch || (int)$index['s'] > $model['s'] || !$lineEnd((int)$index['s'])) {
                        continue; // not the segment's epoch, or ahead of the data: the engine reads the file again
                    }
                    $findings = array_merge($findings, self::bucketDifferences(
                        'the field index ' . basename((string)$path) . " in memory (covers {$index['s']} bytes)",
                        Formats::bucketsOf($modelAt((int)$index['s'])['records'], (string)$index['field']),
                        $index['b']
                    ));
                }
            }

            // Spatial indexes of the segment (§6.5): the file when it fits, the tree in memory
            foreach (glob($gen . 'spatial/' . $name . '.*.rx') ?: [] as $rxPath) {
                try {
                    [$header, $nodes] = Formats::readRTreeFile($rxPath);
                } catch (\UnexpectedValueException $e) {
                    $header = null;
                }
                if (is_array($header) && is_array($nodes) && $epoch !== null && ($header['e'] ?? null) === $epoch && is_int($header['s'] ?? null)
                    && $header['s'] <= $model['s'] && $lineEnd($header['s']) && Formats::crcBefore($data, $header['s']) === ($header['h'] ?? null)) {
                    $findings = array_merge($findings, self::treeDifferences(
                        basename($rxPath) . " (covers {$header['s']} bytes)",
                        $modelAt($header['s'])['records'],
                        (string)$header['field'],
                        $nodes
                    ));
                }
            }
            foreach ($kernels as $kernel) {
                foreach ($kernel->spatialIndexCache as $path => $tree) {
                    if (!is_array($tree) || !isset($tree['nodes'], $tree['field']) || dirname((string)$path) . '/' !== $gen . 'spatial/'
                        || strncmp(basename((string)$path), $name . '.', strlen($name) + 1) !== 0 || substr((string)$path, -3) !== '.rx') {
                        continue;
                    }
                    if (($tree['e'] ?? null) === null || $tree['e'] !== $epoch || (int)$tree['s'] > $model['s'] || !$lineEnd((int)$tree['s'])) {
                        continue; // not the segment's epoch, or ahead of the data: the engine reads the file again
                    }
                    $findings = array_merge($findings, self::treeDifferences(
                        'the spatial index ' . basename((string)$path) . " in memory (covers {$tree['s']} bytes)",
                        $modelAt((int)$tree['s'])['records'],
                        (string)$tree['field'],
                        $tree['nodes']
                    ));
                }
            }

            // What a process remembers of the data file besides its indexes: its size, its epoch, the lines it parsed
            // last, the bytes a derived file was checked against
            foreach ($kernels as $kernel) {
                if (isset($kernel->dataSizes[$data]) && $kernel->dataSizes[$data] !== $size) {
                    $findings[] = "the cached size of $name.jsonl is {$kernel->dataSizes[$data]}, the file has $size bytes";
                }
                $known = $kernel->dataEpochs[$data] ?? null;
                $held = $kernel->indexCache[$kixPath] ?? null;
                $says = is_array($held) ? $held['e'] : ($kix['header']['e'] ?? null);
                if (is_string($known) && is_string($says) && $known !== $says) {
                    $findings[] = "the cached epoch of $name is $known, its key index says $says";
                }
            }
            $tail = Testing::get('tailCache')[$data] ?? null;
            if (is_array($tail)) {
                [$from, $to, $rows] = $tail;
                if ($from > $to || $to > $size || !$lineEnd($from) || !$lineEnd($to)) {
                    $findings[] = "the parsed lines of $name are those of bytes $from to $to, which are no lines of its data file ($size bytes)";
                } elseif ($rows !== Formats::linesOfData($data, $from, $to)) {
                    $findings[] = "the parsed lines of $name (bytes $from to $to) are not what the data file holds there";
                }
            }
            $findings = array_merge($findings, self::tailFindings($name, $data, $size, $epoch, $lineEnd, $tail, $kernels, $gen));
            $checked = Testing::get('secondaryChecked')[$data] ?? null;
            if (is_string($checked) && $epoch !== null) {
                [$of, $covered, $crc] = explode(':', $checked) + [null, '0', null];
                if ($of === $epoch && ((int)$covered > $size || Formats::crcBefore($data, (int)$covered) !== $crc)) {
                    $findings[] = "a derived file of $name was checked against $covered bytes with checksum $crc, which the data file doesn't have";
                }
            }
            $segments[$id ?? 'main'] = ['data' => $data, 'model' => $model, 'size' => $size, 'epoch' => $epoch, 'base' => $base, 'name' => $name, 'at' => $modelAt, 'lineEnd' => $lineEnd];
        }

        // The records of the generation a process holds: the layout, the generation, the identity, the rules
        foreach ($kernels as $kernel) {
            // What the process knows of the generation's optional files: for each of them a bit that says it was
            // looked for and the next one that it is there (1 shards.json, 4 rules, 16 indexes.json)
            $known = $kernel->generationFiles[$gen] ?? 0;
            if (!is_int($known) || ($known & ~63) !== 0 || ($known & 42 & ~(($known & 21) << 1)) !== 0) {
                $findings[] = 'what the process knows of the generation\'s files is ' . json_encode($known) . ': a file that was not looked for is there';
            } else {
                foreach ([1 => 'shards.json', 4 => 'rules', 16 => 'indexes.json'] as $bit => $file) {
                    $there = ($known & ($bit << 1)) !== 0;
                    clearstatcache(true, $gen . $file);
                    if (($known & $bit) !== 0 && $there !== file_exists($gen . $file)) {
                        $findings[] = 'the process takes the generation to have ' . ($there ? 'a' : 'no') . " $file, it has " . ($there ? 'none' : 'one');
                    }
                }
            }
            if (isset($kernel->currentGenerations[$lockPath]) && $kernel->currentGenerations[$lockPath] !== $current['generation']) {
                $findings[] = "the cached generation is {$kernel->currentGenerations[$lockPath]}, CURRENT says {$current['generation']}";
            }
            if (isset($kernel->formatRecords[$lockPath])) {
                $format = Formats::openSealedRecord((string)file_get_contents($home . 'FORMAT'), 'database');
                unset($format['checksum']);
                if ($kernel->formatRecords[$lockPath] != $format) {
                    $findings[] = 'the cached FORMAT record is ' . json_encode($kernel->formatRecords[$lockPath]) . ', the file holds ' . json_encode($format);
                }
            }
            if (array_key_exists($gen . 'rules', $kernel->metaCache)) {
                $cached = $kernel->metaCache[$gen . 'rules'];
                $record = is_file($gen . 'rules') ? Formats::openSealedRecord((string)file_get_contents($gen . 'rules'), 'rules') : false;
                if ($record === false) {
                    $expected = ['unique' => [], 'ttl' => null, 'schema' => null];
                } elseif ($record === null) {
                    $expected = 'invalid';
                } elseif (($record['v'] ?? null) !== 1) {
                    $expected = 'unsupported';
                } elseif (!self::rulesShape($record)) {
                    $expected = 'invalid'; // sealed, but not what STORAGE_FORMAT.md "rules" says its members hold
                } else {
                    $expected = ['unique' => $record['unique'] ?? null, 'ttl' => $record['ttl'] ?? null, 'schema' => $record['schema'] ?? null];
                }
                if ($cached != $expected) {
                    $findings[] = 'the cached rules are ' . json_encode($cached) . ', the rules file says ' . json_encode($expected);
                }
            }
        }
        $buffer = $gen . 'buffer/pending.jsonl';
        $counted = Testing::get('bufferCounts')[$buffer] ?? null;
        if (is_array($counted) && is_file($buffer) && $counted[0] === filesize($buffer) && $counted[1] !== substr_count((string)file_get_contents($buffer), "\n")) {
            $findings[] = "the buffer is counted as {$counted[1]} records, its file holds " . substr_count((string)file_get_contents($buffer), "\n") . ' lines';
        }
        // Where the process remembers its last append to the buffer to have ended: it buffers on from there without a
        // look at the file (no torn tail is looked for), so the file ends there, or is gone when that is 0
        $end = Testing::get('bufferEnds')[$buffer] ?? null;
        clearstatcache(true, $buffer);
        if ($end !== null && $end !== (is_file($buffer) ? filesize($buffer) : 0)) {
            $findings[] = "the buffer is remembered to end at $end, its file has " . (is_file($buffer) ? filesize($buffer) . ' bytes' : 'gone');
        }

        if ($meta !== null) {
            // The global field indexes (§6.5, §6.5.2): a shard whose entry the engine trusts is never ruled out for
            // a value one of its records holds in the bytes the entry covers
            foreach ($full ? [] : (glob($gen . 'indexes/*.gfx') ?: []) as $gfxPath) {
                try {
                    [$header, $filters] = Formats::readGlobalFieldFile($gfxPath);
                } catch (\UnexpectedValueException $e) {
                    continue;
                }
                $findings = array_merge($findings, self::hidden(
                    basename($gfxPath),
                    (array)$header['sh'],
                    $header['le'] ?? null,
                    $lockEpoch,
                    $segments,
                    (string)$header['field'],
                    function (int $id, $value) use ($filters) {
                        return isset($filters[$id]) ? Formats::filterMayHold($filters[$id], $value) : null;
                    }
                ));
            }
            // The same for what a process holds of them: the filters it replaced and hasn't written yet, the rows of a
            // file it loaded whole, the exact map of values to shards
            $fields = [];
            $manifest = is_file($gen . 'indexes.json') ? json_decode((string)file_get_contents($gen . 'indexes.json'), true) : null;
            foreach ((array)($manifest['fields'] ?? []) as $field) {
                $fields[$gen . 'indexes/' . Formats::indexToken((string)$field) . '.gfx'] = (string)$field;
            }
            $spatialFields = []; // file name => field
            foreach ((array)($manifest['spatial'] ?? []) as $field) {
                $spatialFields[Formats::indexToken((string)$field) . '.grx'] = (string)$field;
            }
            foreach ($full ? [] : $kernels as $kernel) {
                foreach ($fields as $path => $field) {
                    $global = $kernel->fieldIndexCache[$path] ?? null;
                    if (is_array($global) && isset($global['sh'], $global['bits'])) {
                        $findings = array_merge($findings, self::hidden(
                            'the global index ' . basename($path) . ' in memory',
                            $global['sh'],
                            $global['le'] ?? null,
                            $lockEpoch,
                            $segments,
                            $field,
                            function (int $id, $value) use ($global) {
                                if (isset($global['cols'][$id])) {
                                    return Formats::filterMayHold($global['cols'][$id], $value);
                                }
                                return isset($global['body']) ? in_array($id, (array)Testing::callStatic('ShardFilters::holdersIn', $global['body'], $global['bits'], $global['width'] >> 3, Formats::bucketIdOf($value)), true) : null;
                            }
                        ));
                    }
                    $hot = $kernel->fieldIndexCache[$path . '#hot'] ?? null;
                    if (is_array($hot) && isset($hot['sh'], $hot['map'])) {
                        $findings = array_merge($findings, self::hidden(
                            'the map of ' . basename($path) . ' in memory',
                            $hot['sh'],
                            $hot['le'] ?? null,
                            $lockEpoch,
                            $segments,
                            $field,
                            function (int $id, $value) use ($hot) {
                                return in_array($id, (array)($hot['map'][Formats::bucketIdOf($value)] ?? []), true);
                            }
                        ));
                    }
                }
            }

            // The global spatial indexes (§6.5): the box of a shard whose entry the engine trusts holds every point
            // the shard's records have in the bytes the entry covers
            foreach ($full ? [] : (glob($gen . 'spatial/*.grx') ?: []) as $grxPath) {
                try {
                    $header = Formats::openHeaderLine($grxPath, (string)strtok((string)file_get_contents($grxPath), "\n"));
                } catch (\UnexpectedValueException $e) {
                    $header = null;
                }
                if (is_array($header) && ($header['kind'] ?? null) === 'grx' && ($header['v'] ?? null) === 1 && is_array($header['sh'] ?? null)) {
                    // its lock epoch vouches for the entries only in a file that says so (`lv` 2; 4.0.0 wrote none)
                    $le = ($header['lv'] ?? null) === 2 ? ($header['le'] ?? null) : null;
                    $findings = array_merge($findings, self::boxes(basename($grxPath), $header['sh'], $le, $lockEpoch, $segments, (string)$header['field']));
                }
            }
            foreach ($full ? [] : $kernels as $kernel) {
                foreach ($kernel->globalSpatialIndexCache as $path => $global) {
                    if (is_array($global) && is_array($global['sh'] ?? null) && dirname((string)$path) . '/' === $gen . 'spatial/' && isset($spatialFields[basename((string)$path)])) {
                        $findings = array_merge($findings, self::boxes(
                            'the global index ' . basename((string)$path) . ' in memory',
                            $global['sh'],
                            $global['le'] ?? null,
                            $lockEpoch,
                            $segments,
                            $spatialFields[basename((string)$path)]
                        ));
                    }
                }
            }

            // shards.json counts what the shards hold (§5.1); its counters are protected by the journal (§7.3)
            if (empty($flags['j'])) {
                $total = 0;
                $all = true; // every listed shard was compared, and every segment is listed
                $listed = [];
                foreach ((array)($meta['shards'] ?? []) as $shard) {
                    $id = (int)$shard['id'];
                    $listed[$id] = true;
                    $segment = $segments[$id] ?? null;
                    if ($segment === null && is_file($gen . 'segments/s' . $id . '.jsonl')) {
                        $all = false; // a data file this check doesn't model (a line for the salvage rule)
                        continue;
                    }
                    $live = $segment === null ? 0 : count($segment['model']['live']);
                    $total += $live;
                    if ((int)$shard['count'] !== $live) {
                        $findings[] = "shards.json counts {$shard['count']} records in shard $id, its data holds $live";
                    }
                    if ($segment !== null && (int)$meta['nextKey'] < $segment['base'] + $segment['model']['n']) {
                        $findings[] = "shards.json has nextKey {$meta['nextKey']}, shard $id holds a line of key " . ($segment['base'] + $segment['model']['n'] - 1);
                    }
                }
                foreach ($segments as $id => $segment) {
                    if (!isset($listed[$id]) && $segment['model']['live'] !== []) {
                        $all = false;
                        $findings[] = "shards.json doesn't list shard $id, whose data holds " . count($segment['model']['live']) . ' records';
                    }
                }
                if ($all && (int)$meta['totalRecords'] !== $total) {
                    $findings[] = "shards.json counts {$meta['totalRecords']} records in all, the shards hold $total";
                }
            }
            foreach ($kernels as $kernel) {
                $cached = $kernel->metaCache[$shardsPath] ?? null;
                if (is_array($cached) && $cached != $meta) {
                    $findings[] = 'the cached shards.json is ' . json_encode($cached) . ', the file is ' . json_encode($meta);
                }
            }
        }

        return array_values(array_unique($findings));
    }

    /**
     * [longitude, latitude] of a value that is a GeoJSON Point of two numbers on the globe (a geometry every reader
     * of the format takes for valid), else null
     */
    private static function pointOf($value): ?array
    {
        $at = is_array($value) && ($value['type'] ?? null) === 'Point' && count($value) === 2 ? ($value['coordinates'] ?? null) : null;
        if (!is_array($at) || array_keys($at) !== [0, 1] || !(is_int($at[0]) || is_float($at[0])) || !(is_int($at[1]) || is_float($at[1]))
            || abs($at[0]) > 180 || abs($at[1]) > 90) {
            return null;
        }
        return [$at[0], $at[1]];
    }

    /** True when a box of integers (degrees × 10^7, rounded outwards: §6.5) holds a point */
    private static function boxHolds($box, array $point): bool
    {
        return is_array($box) && count($box) === 4 && $box[0] <= $point[0] * 1e7 && $box[2] >= $point[0] * 1e7 && $box[1] <= $point[1] * 1e7 && $box[3] >= $point[1] * 1e7;
    }

    /**
     * An R-tree against the records of the bytes it covers: every key it holds is a live record whose field is a
     * geometry (an array), every live record whose field is a point is in it, inside its entry's box, and the box
     * of a node holds what is below it
     * @param array $records key => record
     * @param array $nodes id => [level, box, entries or child ids]
     * @return string[]
     */
    private static function treeDifferences(string $what, array $records, string $field, array $nodes): array
    {
        $findings = [];
        $held = [];
        foreach ($nodes as $id => $node) {
            foreach ($node[2] as $item) {
                if ($node[0] > 0) {
                    $child = $nodes[$item] ?? null;
                    if ($child === null || !self::boxWithin($child[1], $node[1])) {
                        $findings[] = "$what: node $id doesn't hold its child $item";
                    }
                    continue;
                }
                $key = $item[0];
                $box = is_array($item[1] ?? null) ? $item[1] : array_slice($item, 1, 4);
                $held[$key] = $box;
                if (!self::boxWithin($box, $node[1])) {
                    $findings[] = "$what: leaf $id doesn't hold the box of its key $key";
                }
            }
        }
        foreach ($held as $key => $box) {
            if (!isset($records[$key]) || !is_array($records[$key][$field] ?? null)) {
                $findings[] = "$what: holds key $key, which is no record with a geometry in the data";
            }
        }
        foreach ($records as $key => $record) {
            $point = self::pointOf($record[$field] ?? null);
            if ($point !== null && !isset($held[$key])) {
                $findings[] = "$what: the point of record $key is missing";
            } elseif ($point !== null && !self::boxHolds($held[$key], $point)) {
                $findings[] = "$what: the box of key $key doesn't hold its point " . json_encode($point);
            }
        }
        return array_slice($findings, 0, 6);
    }

    /** True when box $inner lies within box $outer (a node without entries has no box) */
    private static function boxWithin($inner, $outer): bool
    {
        if ($inner === null) {
            return true;
        }
        return is_array($inner) && is_array($outer) && count($inner) === 4 && count($outer) === 4
            && $inner[0] >= $outer[0] && $inner[1] >= $outer[1] && $inner[2] <= $outer[2] && $inner[3] <= $outer[3];
    }

    /**
     * A global spatial index: the box of an entry the engine would use (the index was written under the current
     * lock epoch, or the entry fits its shard) holds every point of the shard's records in the bytes it covers
     * @param array $entries shard id => ['s' => bytes, 'e' => segment epoch, 'h' => checksum, 'b' => box or null]
     * @return string[]
     */
    private static function boxes(string $what, array $entries, ?string $le, ?string $lockEpoch, array $segments, string $field): array
    {
        $findings = [];
        foreach ($entries as $id => $entry) {
            $segment = $segments[(int)$id] ?? null;
            if ($segment === null || !is_array($entry) || !is_int($entry['s'] ?? null) || $entry['s'] < 0 || !is_string($entry['e'] ?? null)
                || !is_string($entry['h'] ?? null) || !array_key_exists('b', $entry)) {
                continue; // no entry (§6.5): the engine takes none of it
            }
            $fresh = $le !== null && $le === $lockEpoch;
            $fits = $segment['epoch'] !== null && $entry['e'] === $segment['epoch'] && $entry['s'] <= $segment['size']
                && Formats::crcBefore($segment['data'], $entry['s']) === $entry['h'];
            if (!$fresh && !$fits) {
                continue;
            }
            $how = $fresh ? 'trusted by its lock epoch' : 'its entry fits the data';
            if ($entry['s'] > $segment['size'] || !($segment['lineEnd'])($entry['s'])) {
                $findings[] = "$what: the entry of shard $id covers {$entry['s']} bytes, which is no line end of the shard's {$segment['size']} bytes ($how)";
                continue;
            }
            foreach (($segment['at'])($entry['s'])['records'] as $key => $record) {
                $point = self::pointOf($record[$field] ?? null);
                if ($point !== null && !self::boxHolds($entry['b'] ?? null, $point)) {
                    $findings[] = "$what: the box of shard $id doesn't hold the point " . json_encode($point) . " of its record $key ($how, entry covers {$entry['s']} bytes)";
                    break;
                }
            }
        }
        return $findings;
    }

    /**
     * A global index never rules a shard out for a value one of the shard's records holds in the bytes the shard's
     * entry covers (§6.5: such a shard would be skipped by a lookup). An entry counts when the engine would use it:
     * the index was written under the current lock epoch, or the entry fits the shard's data.
     * @param array $entries shard id => ['s' => bytes, 'e' => segment epoch, 'h' => checksum]
     * @param callable $mayHold (shard id, value): bool, or null when the index can't be asked here
     * @return string[]
     */
    private static function hidden(string $what, array $entries, ?string $le, ?string $lockEpoch, array $segments, string $field, callable $mayHold): array
    {
        $findings = [];
        foreach ($entries as $id => $entry) {
            $segment = $segments[(int)$id] ?? null;
            if ($segment === null || !is_array($entry)) {
                continue;
            }
            $fresh = $le !== null && $le === $lockEpoch;
            $fits = $segment['epoch'] !== null && ($entry['e'] ?? null) === $segment['epoch'] && $entry['s'] <= $segment['size']
                && Formats::crcBefore($segment['data'], (int)$entry['s']) === ($entry['h'] ?? null);
            if (!$fresh && !$fits) {
                continue;
            }
            foreach ($segment['model']['live'] as $key => [$offset, $length]) {
                if ($offset + $length + 1 > $entry['s']) {
                    continue; // a newer line: the lookup reads it
                }
                $value = Formats::fieldValue($segment['model']['records'][$key], $field, $has);
                if ($has && (is_scalar($value) || $value === null) && $mayHold((int)$id, $value) === false) {
                    $findings[] = "$what rules shard $id out for " . json_encode($value) . ", which its record $key holds"
                        . ' (' . ($fresh ? 'trusted by its lock epoch' : 'its entry fits the data') . ", entry covers {$entry['s']} bytes)";
                }
            }
        }
        return $findings;
    }

    /**
     * A key index against the model of the bytes it covers: the live keys with the offset and length of their lines,
     * and the counters of §6.4 (null: not compared)
     * @param int|null $room The keys of a shard (§6.4 `n`: a shard's next local key is at least what its lines say
     *                       and at most this: 4.0.0 wrote the whole range for a shard it made by a switch); null: main
     * @return string[]
     */
    private static function differences(string $what, array $model, array $entries, $live, $n, $d, $t, ?int $room = null): array
    {
        $findings = [];
        if ($entries !== $model['live']) {
            $missing = array_diff_key($model['live'], $entries);
            $extra = array_diff_key($entries, $model['live']);
            $moved = [];
            foreach (array_intersect_key($entries, $model['live']) as $key => $entry) {
                if ($entry !== $model['live'][$key]) {
                    $moved[$key] = true;
                }
            }
            $findings[] = "$what: " . implode('; ', array_filter([self::some('lacks the live keys', array_keys($missing)),
                self::some('has the dead keys', array_keys($extra)), self::some('points elsewhere for the keys', array_keys($moved))]));
        }
        foreach (['live keys' => [$live, count($model['live'])], 'next local key' => [$n, $model['n']], 'garbage lines' => [$d, $model['d']],
                  'tombstones' => [$t, $model['t']]] as $name => [$has, $expected]) {
            if ($has === null || (int)$has === $expected) {
                continue;
            }
            if ($name !== 'next local key' || $room === null || (int)$has < $expected) {
                $findings[] = "$what: $name $has, the data says $expected";
            } elseif ((int)$has > $room) {
                $findings[] = "$what: $name $has, the shard has $room keys";
            }
        }
        return $findings;
    }

    /**
     * A field index's buckets (bucket id => key or keys, in any order) against the model's
     * @return string[]
     */
    private static function bucketDifferences(string $what, array $expected, array $buckets): array
    {
        $actual = [];
        foreach ($buckets as $id => $keys) {
            $keys = array_map('intval', (array)$keys);
            sort($keys);
            $actual[(string)$id] = $keys;
        }
        ksort($actual, SORT_STRING);
        if ($actual === $expected) {
            return [];
        }
        $wrong = [];
        foreach ($expected + $actual as $id => $unused) {
            if (($expected[$id] ?? null) !== ($actual[$id] ?? null)) {
                $wrong[] = $id . ' => ' . json_encode($actual[$id] ?? null) . ' (the data: ' . json_encode($expected[$id] ?? null) . ')';
            }
        }
        return ["$what: " . self::some('wrong buckets', $wrong)];
    }

    /**
     * What the engine keeps of the lines after an index besides their rows (docs/ARCHITECTURE.md "Tails"): the
     * offset of each row's line; per field, the bucket ids of the lines after a global entry (a set that lacks an id
     * a line holds would hide a record); and, for a lookup by pages, the newest bucket of each key in the lines after
     * its file with the keys of each bucket.
     * @param array|null $tail the entry of tailCache
     * @return string[]
     */
    private static function tailFindings(string $name, string $data, int $size, ?string $epoch, callable $lineEnd, ?array $tail, array $kernels, string $gen): array
    {
        $findings = [];
        // What each line of [$from, $to) gives a field: [[key, bucket id or null (deleted, no value an index takes)], ...]
        $given = function (int $from, int $to, string $field) use ($data): array {
            $ids = [];
            foreach (Formats::linesOfData($data, $from, $to) as [$key, $record]) {
                $value = $record === null ? null : Formats::fieldValue($record, $field, $has);
                $ids[] = [$key, $record !== null && $has && (is_scalar($value) || $value === null) ? Formats::bucketIdOf($value) : null];
            }
            return $ids;
        };
        if (is_array($tail) && isset($tail[3]) && $tail[0] <= $tail[1] && $tail[1] <= $size && $lineEnd($tail[0]) && $lineEnd($tail[1])) {
            $bytes = $tail[1] > $tail[0] ? (string)file_get_contents($data, false, null, $tail[0], $tail[1] - $tail[0]) : '';
            $offsets = [];
            $at = 0;
            while (($end = strpos($bytes, "\n", $at)) !== false) {
                $record = json_decode(substr($bytes, $at, $end - $at), true);
                if (is_array($record) && (is_int($record['key'] ?? null) || (count($record) === 1 && is_int($record['__nonedb_deleted'] ?? null)))) {
                    $offsets[] = $tail[0] + $at; // a line linesOfData() keeps
                }
                $at = $end + 1;
            }
            if ($tail[3] !== $offsets) {
                $findings[] = "the offsets of the parsed lines of $name (bytes {$tail[0]} to {$tail[1]}) are not those of its data file";
            }
        }
        foreach ($tail[4] ?? [] as $field => [$from, $to, $ids]) {
            if ($from > $to || $to > $size || !$lineEnd($from) || !$lineEnd($to)) {
                $findings[] = "the values of '$field' in the lines of $name are those of bytes $from to $to, which are no lines of its data file ($size bytes)";
                continue;
            }
            $missing = [];
            foreach ($given($from, $to, (string)$field) as [$key, $id]) {
                if ($id !== null && !isset($ids[$id])) {
                    $missing[$id] = true;
                }
            }
            if ($missing !== []) {
                $findings[] = "the values of '$field' in the lines of $name (bytes $from to $to) lack " . self::some('the ids', array_keys($missing));
            }
        }
        foreach ($kernels as $kernel) {
            foreach ($kernel->fieldIndexCache as $path => $paged) {
                if (substr((string)$path, -6) !== '.fx#pg' || !is_array($paged) || !is_array($paged['tail'] ?? null)
                    || dirname((string)$path) . '/' !== $gen . 'indexes/' || strncmp(basename((string)$path), $name . '.', strlen($name) + 1) !== 0
                    || $epoch === null || ($paged['fit'] ?? null) !== $epoch) {
                    continue; // not of this segment, without a tail, or of another epoch: the engine opens the file again
                }
                $what = 'the lines after ' . basename((string)$path, '#pg') . ' that its lookups by pages took in';
                $from = (int)$paged['h']['s'];
                $to = $paged['tail']['to'];
                if ($to < $from || $to > $size || !$lineEnd($from) || !$lineEnd($to)) {
                    $findings[] = "$what end at byte $to, which is no end of a line after byte $from of its data file ($size bytes)";
                    continue;
                }
                $last = [];
                foreach ($given($from, $to, (string)$paged['h']['field']) as [$key, $id]) {
                    $last[$key] = $id;
                }
                $by = [];
                foreach ($last as $key => $id) {
                    if ($id !== null) {
                        $by[$id][$key] = true;
                    }
                }
                [$held, $has] = [$paged['tail']['last'], $paged['tail']['by']];
                foreach ([&$has, &$by] as &$buckets) {
                    foreach ($buckets as &$keys) {
                        ksort($keys);
                    }
                    unset($keys);
                    ksort($buckets, SORT_STRING);
                }
                unset($buckets);
                ksort($held);
                ksort($last);
                if ($held !== $last) {
                    $findings[] = "$what (bytes $from to $to) don't give each key its newest value";
                } elseif ($has !== $by) {
                    $findings[] = "$what (bytes $from to $to) don't list the keys of each value";
                }
            }
        }
        return $findings;
    }

    private static function some(string $label, array $items): string
    {
        return $items === [] ? '' : $label . ' ' . implode(', ', array_slice($items, 0, 5)) . (count($items) > 5 ? ', … (' . count($items) . ')' : '');
    }

    // The caches of tests/Support/CacheRegistry.php: each has a rule above (RULES: what it is compared with; the code
    // above names it) or the reason it has none (NO_RULE). tests/Integration/CacheRegistryTest.php holds the two
    // lists to the registry. (They stay at the end of the class: the test looks for each cache of RULES in the code
    // before them.)

    public const RULES = [
        'staticIndexCache' => 'a key index in memory holds the keys of the bytes it covers and names the epoch of its checkpoint',
        'staticVerifiedIndexes' => 'a verified key index covers the complete lines of its data file',
        'staticFieldIndexCache' => 'a field index in memory holds the buckets of the bytes it covers; a global field index and its exact map rule out no shard that holds the value',
        'staticSpatialIndexCache' => 'an R-tree in memory holds the boxes of the bytes it covers',
        'staticGlobalSpatialIndexCache' => 'a global spatial index boxes out no shard that holds the point',
        'tailCache' => 'the parsed lines are those of the data file, at line ends',
        'staticMetaCache' => 'the cached shard list and rules are what their files say',
        'staticGenerationFiles' => 'an optional file of the generation that was looked for is there as the bits say',
        'staticDataSizes' => 'the cached size is the size of the data file',
        'staticDataEpochs' => 'the cached epoch is the one of the segment\'s key index',
        'secondaryChecked' => 'the bytes a derived file was checked against are the data file\'s',
        'bufferCounts' => 'the counted records are the lines of the buffer of that size',
        'bufferEnds' => 'the buffer ends where the process remembers its last append to have ended',
        'staticCurrentGenerations' => 'the cached generation is what CURRENT says',
        'staticFormatRecords' => 'the cached FORMAT record is what the file holds',
        'parsedLockStates' => 'the state record parsed of the bytes of the lock file is what they say',
    ];

    public const NO_RULE = [
        'staticWritableIndexes' => 'what a writer saw once: every append compares the size of the data file with its key index again',
        'cacheTouch' => 'an order of use, which says nothing of a file',
        'staticShardFilesUpTo' => 'the highest shard with files at the last listing of the directory: above it only this process creates shard files (another process\'s write drops it)',
        'staticGlobalSkip' => 'the shards a lookup in a global field index checks, worked out from the global index within one epoch: the rule of the global index covers it',
        'staticSegWrites' => 'what this process did (the data files it wrote, in their order): no file says it',
        'decodeDue' => 'work for the next session of the database: each entry is looked at when it is used',
        'uncheckpointed' => 'work for the next write session of the database: each entry is looked at when it is used',
        'staticGenerations' => 'the state the caches were checked against: the check compares an instance\'s caches only when it is the state of the session',
        'unlockedLooks' => 'a note that a name was asked while it had no database: no file says it',
        'lockHandles' => 'open files: each is compared with the file its path names (pid and inode) before it is locked',
        'turnstiles' => 'open files: each is compared with the file its path names (pid and inode) before it is locked',
        'staticHashCache' => 'a function of the name and the key alone',
        'staticSanitizeCache' => 'a function of the name alone',
        'dbHomes' => 'a function of the name, the key and dbDir, which are fixed for an instance',
        'lockPaths' => 'a function of the name, the key and dbDir, which are fixed for an instance',
        'genPaths' => 'a function of the name and the generation it names, compared with the active generation at every use',
        'keyFingerprint' => 'a function of the instance\'s key',
        'storeState' => 'that the store was opened with the key: read again whenever a database shows a new epoch',
        'indexTokens' => 'a function of the field name alone',
        'configLoaded' => 'the configuration file, read once per process (clearConfigCache())',
        'configData' => 'the configuration file, read once per process (clearConfigCache())',
        'configFilePath' => 'the configuration file, read once per process (clearConfigCache())',
        'configFileDir' => 'the configuration file, read once per process (clearConfigCache())',
        'memoryLimitSetting' => 'the memory_limit the half below was worked out from, compared with it at every use',
        'memoryLimitHalf' => 'worked out from memory_limit, compared with it at every use',
    ];
}
