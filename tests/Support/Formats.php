<?php

// The documented formats of noneDB 4 (docs/STORAGE_FORMAT.md), read and written independently of the engine:
// tests check the engine's files against them and craft files with them. Nothing here calls the engine.

namespace noneDB\Tests\Support;

/**
 * Independent codecs of the storage format: sealed records (§2), locators (§1), derived-file headers (§6.5),
 * key-index checkpoints (§6.4), field indexes (§6.5.1), global field indexes (§6.5.2), R-trees (§6.5) and the
 * key index a data file implies (§6.1).
 */
final class Formats
{
    /** Canonical JSON of .fx data pages (STORAGE_FORMAT.md §6.5.1) */
    private const FX_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS;

    /**
     * Locator of a database: the name of its directory {locator}.ndb4 in dbDir (docs/STORAGE_FORMAT.md §1),
     * computed independently of noneDB; $key defaults to the key the test instances use
     */
    public static function locatorOf(string $dbName, string $key = 'test_secret_key_for_unit_tests'): string
    {
        return substr(hash_hmac('sha256', 'nonedb4/db/' . $dbName, $key), 0, 32);
    }

    /**
     * keyCheck of a key: how STORE lists it (docs/STORAGE_FORMAT.md §1), computed independently of noneDB
     */
    public static function keyCheckOf(string $key = 'test_secret_key_for_unit_tests'): string
    {
        return substr(hash_hmac('sha256', 'nonedb4/key', $key), 0, 32);
    }

    /**
     * A sealed record of STORAGE_FORMAT.md §2 read as the format says: the checksum over the bytes before
     * ',"checksum"' plus "}\n", magic and kind; null when it doesn't verify
     */
    public static function openSealedRecord(string $raw, string $kind): ?array
    {
        if (!preg_match('/\A(.*),"checksum":"([0-9a-f]{64})"\}\n\z/s', $raw, $m) || hash('sha256', $m[1] . "}\n") !== $m[2]) {
            return null;
        }
        $record = json_decode($raw, true);
        return is_array($record) && ($record['magic'] ?? null) === 'NONEDB4' && ($record['kind'] ?? null) === $kind ? $record : null;
    }

    /**
     * A record sealed as STORAGE_FORMAT.md §2 says: canonical JSON on one line, `checksum` (sha256 of the bytes
     * without it) as its last member
     */
    public static function sealRecord($record): string
    {
        $record = (array)$record;
        unset($record['checksum']);
        if (array_key_exists('formatOptions', $record) && $record['formatOptions'] === []) {
            $record['formatOptions'] = new \stdClass();
        }
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            $body = json_encode($record, $flags);
            $record['checksum'] = hash('sha256', $body . "\n");
            return json_encode($record, $flags) . "\n";
        } finally {
            ini_set('serialize_precision', (string)$precision);
        }
    }

    /** A derived file's header with its crc as the last member (STORAGE_FORMAT.md §6.5) */
    public static function sealHeaderLine(string $json): string
    {
        return substr($json, 0, -1) . ',"crc":' . (int)hexdec(hash('crc32b', $json)) . '}';
    }

    /**
     * [header, nodes] of an .rx file (STORAGE_FORMAT.md §6.5): id => [level, box, items], a leaf's items as entries of
     * five integers. Throws when a node is no node or the body doesn't hold a leaf's entries.
     */
    public static function readRTreeFile(string $path): array
    {
        $parts = explode("\n", (string)file_get_contents($path), 2);
        if (count($parts) !== 2) {
            throw new \UnexpectedValueException("$path: no header line");
        }
        [$line, $body] = $parts;
        $end = strpos($body, "\n");
        $nodes = $end === false ? null : json_decode(substr($body, 0, $end), true);
        if (is_array($nodes)) {
            $at = $end + 1;
            foreach ($nodes as $id => $node) {
                if (!is_array($node) || array_keys($node) !== [0, 1, 2] || !is_int($node[0]) || $node[0] < 0) {
                    throw new \UnexpectedValueException("$path: node $id is no node");
                }
                if ($node[0] === 0 ? !is_int($node[2]) || $node[2] < 0 || $at + 40 * $node[2] > strlen($body)
                    : !is_array($node[2]) || array_filter($node[2], 'is_int') !== $node[2]) {
                    throw new \UnexpectedValueException("$path: node $id doesn't hold its entries");
                }
                if ($node[0] === 0) {
                    $entries = [];
                    for ($i = 0; $i < $node[2]; $i++, $at += 40) {
                        $entries[] = array_values(unpack('P5', $body, $at));
                    }
                    $nodes[$id][2] = $entries;
                }
            }
        }
        return [self::openHeaderLine($path, $line), $nodes];
    }

    /** Write an .rx file (STORAGE_FORMAT.md §6.5) of readRTreeFile()'s header and nodes, with the crcs that fit */
    public static function writeRTreeFile(string $path, array $header, array $nodes): void
    {
        $entries = '';
        foreach ($nodes as $id => $node) {
            if ($node[0] === 0) {
                foreach ($node[2] as $entry) {
                    $entries .= pack('P5', ...$entry);
                }
                $nodes[$id][2] = count($node[2]);
            }
        }
        $body = json_encode($nodes) . "\n" . $entries;
        $header['bc'] = crc32($body);
        file_put_contents($path, self::sealHeaderLine(json_encode($header)) . "\n" . $body);
    }

    /** The members of a derived file's header; throws when its crc doesn't fit (§6.5) */
    public static function openHeaderLine(string $path, string $line): ?array
    {
        $header = json_decode($line, true);
        if (!is_array($header)) {
            return null;
        }
        if (array_key_last($header) !== 'crc') {
            throw new \UnexpectedValueException("$path: the header's last member is not crc");
        }
        $crc = $header['crc'];
        unset($header['crc']);
        $bare = substr($line, 0, (int)strrpos($line, ',"crc":')) . '}';
        if ($crc !== (int)hexdec(hash('crc32b', $bare))) {
            throw new \UnexpectedValueException("$path: the header's crc doesn't fit");
        }
        return $header;
    }

    /**
     * Decode a .kix file (STORAGE_FORMAT.md §6.4): ['header' => its members, 'entries' => key => [offset, length]].
     * Throws when the file breaks the documented format: header, body length, a block's crc.
     */
    public static function readKeyIndexFile(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false || strlen($raw) < 512 || $raw[511] !== "\n") {
            throw new \UnexpectedValueException("$path: no 512-byte header");
        }
        $header = self::openHeaderLine($path, rtrim(substr($raw, 0, 511), ' '));
        if (!is_array($header) || ($header['kind'] ?? null) !== 'kix' || ($header['v'] ?? null) !== 1) {
            throw new \UnexpectedValueException("$path: not a kix v1 header");
        }
        $body = substr($raw, 512);
        $dense = $header['layout'] === 'dense';
        $per = $dense ? 341 : 255;
        $width = $dense ? 12 : 16;
        $blocks = $header['slots'] === 0 ? 0 : intdiv($header['slots'] - 1, $per) + 1;
        $expected = $blocks === 0 ? 0 : ($blocks - 1) * 4096 + ($dense ? ($header['slots'] - ($blocks - 1) * $per) * 12 + 4 : 4096);
        if (strlen($body) !== $expected) {
            throw new \UnexpectedValueException("$path: body is " . strlen($body) . " bytes, the header says $expected");
        }
        $entries = [];
        for ($b = 0; $b < $blocks; $b++) {
            $block = substr($body, $b * 4096, 4096);
            $data = substr($block, 0, -4);
            if (unpack('V', substr($block, -4))[1] !== (int)hexdec(hash('crc32b', $data))) {
                throw new \UnexpectedValueException("$path: block $b crc mismatch");
            }
            $m = min($per, $header['slots'] - $b * $per);
            for ($i = 0; $i < $m; $i++) {
                if ($dense) {
                    $offset = unpack('P', $data, 8 * $i)[1];
                    $length = unpack('V', $data, 8 * $m + 4 * $i)[1];
                    $key = $header['base'] + $b * $per + $i;
                } else {
                    $key = $header['base'] + unpack('V', $data, 4 * $i)[1];
                    $offset = unpack('P', $data, 4 * $m + 8 * $i)[1];
                    $length = unpack('V', $data, 12 * $m + 4 * $i)[1];
                }
                if ($length > 0) {
                    $entries[$key] = [$offset, $length];
                }
            }
        }
        ksort($entries);
        return ['header' => $header, 'entries' => $entries];
    }

    /**
     * Write a .kix file as the documented format describes it ($header: every member but layout, base and
     * slots, which follow from $entries and $base; layout chosen by the documented rule unless given)
     */
    public static function writeKeyIndexFile(string $path, array $header, array $entries, int $base = 0, ?string $layout = null): void
    {
        ksort($entries);
        $live = count($entries);
        $maxLocal = $live === 0 ? -1 : max(array_keys($entries)) - $base;
        $slots = $maxLocal + 1;
        $layout = $layout ?? ($slots <= max(1024, 4 * $live) ? 'dense' : 'sparse');
        $body = '';
        if ($layout === 'dense') {
            for ($first = 0; $first < $slots; $first += 341) {
                $m = min(341, $slots - $first);
                $offsets = '';
                $lengths = '';
                for ($i = 0; $i < $m; $i++) {
                    [$offset, $length] = $entries[$base + $first + $i] ?? [0, 0];
                    $offsets .= pack('P', $offset);
                    $lengths .= pack('V', $length);
                }
                $chunk = $offsets . $lengths;
                $body .= $chunk . pack('V', (int)hexdec(hash('crc32b', $chunk)));
            }
        } else {
            $slots = $live;
            foreach (array_chunk($entries, 255, true) as $group) {
                $keys = '';
                $offsets = '';
                $lengths = '';
                foreach ($group as $key => [$offset, $length]) {
                    $keys .= pack('V', $key - $base);
                    $offsets .= pack('P', $offset);
                    $lengths .= pack('V', $length);
                }
                $chunk = str_pad($keys . $offsets . $lengths, 4092, "\0");
                $body .= $chunk . pack('V', (int)hexdec(hash('crc32b', $chunk)));
            }
        }
        $header = array_merge(['kind' => 'kix', 'v' => 1], $header, ['layout' => $layout, 'base' => $base, 'slots' => $slots, 'live' => $live]);
        file_put_contents($path, str_pad(self::sealHeaderLine(json_encode($header)), 511, ' ') . "\n" . $body);
    }

    /** STORAGE_FORMAT.md §6.5: the `v` of an .fx/.gfx file: 1 for a field name without ".", 2 with "." (a path) */
    public static function fieldIndexVersion(string $field): int
    {
        return strpos($field, '.') === false ? 1 : 2;
    }

    /**
     * Decode an .fx file: [header, map]. The map has the shape of the values: bucket id => key when there is
     * one, => [keys] (ascending) when there are several. Throws when the file breaks the documented format:
     * header, page crc, directory order and coverage, entry encoding.
     */
    public static function readFieldIndexFile(string $path): array
    {
        $raw = (string)file_get_contents($path);
        $newline = strpos($raw, "\n");
        if ($newline === false) {
            throw new \UnexpectedValueException("$path: no header line");
        }
        $header = self::openHeaderLine($path, substr($raw, 0, $newline));
        if (!is_array($header) || ($header['kind'] ?? null) !== 'fx' || !is_array($header['pg'] ?? null)) {
            throw new \UnexpectedValueException("$path: not a paged field index header");
        }
        if (($header['v'] ?? null) !== self::fieldIndexVersion((string)($header['field'] ?? ''))) {
            throw new \UnexpectedValueException("$path: v " . json_encode($header['v'] ?? null) . " is not the version of its field (§6.5)");
        }
        if (array_slice(array_keys($header), 0, 4) !== ['kind', 'v', 'field', 'w'] || !is_string($header['w']) || !preg_match('/^[0-9a-f]{16}$/', $header['w'])) {
            throw new \UnexpectedValueException("$path: the header doesn't start with kind, v, field and a 16-hex-digit write token w");
        }
        $pg = $header['pg'];
        $members = array_keys($pg);
        sort($members);
        if ($members !== ['data', 'levels', 'pages', 'root']) {
            throw new \UnexpectedValueException("$path: pg holds root, levels, pages and data, nothing else");
        }
        $body = substr($raw, $newline + 1);
        // A page without its crc (checked)
        $page = function (int $offset, int $length) use ($body, $path): string {
            $bytes = substr($body, $offset, $length);
            if (strlen($bytes) !== $length || $length < 6) {
                throw new \UnexpectedValueException("$path: page at $offset is outside the body");
            }
            $data = substr($bytes, 0, -4);
            if (unpack('V', substr($bytes, -4))[1] !== (int)hexdec(hash('crc32b', $data))) {
                throw new \UnexpectedValueException("$path: page at $offset crc mismatch");
            }
            return $data;
        };
        // A page with a table (directory): [entries, table offsets]; the walk below checks that the table names
        // exactly the entries it finds
        $tabled = function (string $data, int $offset) use ($path): array {
            $count = unpack('v', $data, strlen($data) - 2)[1];
            $tableAt = strlen($data) - 2 - 4 * $count;
            if ($tableAt < 0) {
                throw new \UnexpectedValueException("$path: page at $offset has a table larger than the page");
            }
            $table = $count === 0 ? [] : array_values(unpack('V' . $count, $data, $tableAt));
            return [substr($data, 0, $tableAt), $table];
        };
        $checkTable = function (array $starts, array $table, int $offset) use ($path) {
            if ($starts !== $table) {
                throw new \UnexpectedValueException("$path: the table of the page at $offset doesn't name its entries");
            }
        };
        // Walk the directory from the root: every data page once, in order, first ids matching
        $dataPages = [];
        $walk = function (int $offset, int $length, int $level, ?string $first) use (&$walk, &$dataPages, $page, $tabled, $checkTable, $path) {
            if ($level === 0) {
                $dataPages[] = [$offset, $length, $first];
                return;
            }
            [$data, $table] = $tabled($page($offset, $length), $offset);
            $starts = [];
            for ($o = 0, $previous = null; $o < strlen($data);) {
                $starts[] = $o;
                $n = unpack('V', $data, $o)[1];
                $id = substr($data, $o + 4, $n);
                $child = unpack('V2', $data, $o + 4 + $n);
                if ($previous !== null && strcmp($previous, $id) >= 0) {
                    throw new \UnexpectedValueException("$path: directory not ascending");
                }
                $walk($child[1], $child[2], $level - 1, $id);
                $previous = $id;
                $o += 4 + $n + 8;
            }
            $checkTable($starts, $table, $offset);
        };
        $walk($pg['root'][0], $pg['root'][1], $pg['levels'], null);
        $map = [];
        $expected = 0;
        foreach ($dataPages as [$offset, $length, $first]) {
            if ($offset !== $expected) {
                throw new \UnexpectedValueException("$path: data pages not contiguous");
            }
            $expected = $offset + $length;
            $data = $page($offset, $length);
            // [id, keys] of the page's entries, in page order: one JSON object, "id":key, or "id":[keys] for
            // several keys (ascending); canonical JSON
            $entries = [];
            $object = json_decode($data, true);
            if (!is_array($object) || ($object === [] ? $data !== '{}' : json_encode($object, self::FX_JSON) !== $data)) {
                throw new \UnexpectedValueException("$path: the data page at $offset is not a JSON object in canonical form");
            }
            foreach ($object as $id => $keys) {
                $ok = is_int($keys) || (is_array($keys) && count($keys) !== 1 && $keys === array_values($keys));
                foreach (is_array($keys) ? $keys : [] as $i => $key) {
                    $ok = $ok && is_int($key) && ($i === 0 || $keys[$i - 1] < $key);
                }
                if (!$ok) {
                    throw new \UnexpectedValueException("$path: entry $id of the data page at $offset is not a key or a list of keys");
                }
                $entries[] = [(string)$id, is_int($keys) ? [$keys] : $keys];
            }
            foreach ($entries as $i => [$id, $values]) {
                if ($i === 0 && $first !== null && $first !== $id) {
                    throw new \UnexpectedValueException("$path: directory entry doesn't name the first id of its page");
                }
                if ($map !== [] && strcmp((string)array_key_last($map), $id) >= 0) {
                    throw new \UnexpectedValueException("$path: entries not ascending");
                }
                $map[$id] = count($values) === 1 ? $values[0] : $values;
            }
        }
        if ($expected !== $pg['data']) {
            throw new \UnexpectedValueException("$path: data pages end at $expected, the header says {$pg['data']}");
        }
        return [$header, $map];
    }

    /**
     * Write an .fx file as §6.5.1 describes it ($header: kind, field, s, e, h, ...; pg is computed; $map in the shape
     * readFieldIndexFile() returns)
     */
    public static function writeFieldIndexFile(string $path, array $header, array $map): void
    {
        ksort($map, SORT_STRING);
        // A page holds about 4096 bytes in all; an entry larger than that is a page of its own. A data page: its
        // entries as one JSON object, then the crc. A directory page: entries, their table (u32 offset each,
        // then the u16 count), the crc of all that.
        $crc = function (string $data): string {
            return $data . pack('V', (int)hexdec(hash('crc32b', $data)));
        };
        $sealPage = function (array $entries) use ($crc): string {
            $data = implode('', $entries);
            $offsets = [];
            $at = 0;
            foreach ($entries as $entry) {
                $offsets[] = $at;
                $at += strlen($entry);
            }
            return $crc($data . (empty($offsets) ? '' : pack('V*', ...$offsets)) . pack('v', count($offsets)));
        };
        $sealJson = function (array $members) use ($crc): string {
            return $crc('{' . implode(',', $members) . '}');
        };
        $fits = function (array $entries, string $entry): bool {
            return strlen(implode('', $entries)) + strlen($entry) + 4 * (count($entries) + 1) + 2 + 4 <= 4096;
        };
        $fitsJson = function (array $members, string $member): bool {
            return strlen('{' . implode(',', array_merge($members, [$member])) . '}') + 4 <= 4096;
        };
        $body = '';
        $level = [];
        $current = [];
        $first = null;
        foreach ($map as $id => $values) {
            $id = (string)$id;
            $values = (array)$values;
            sort($values);
            $entry = json_encode($id, self::FX_JSON) . ':' . (count($values) === 1 ? (string)$values[0] : json_encode($values));
            if (!empty($current) && !$fitsJson($current, $entry)) {
                $sealed = $sealJson($current);
                $level[] = [$first, strlen($body), strlen($sealed)];
                $body .= $sealed;
                $current = [];
            }
            if (empty($current)) {
                $first = $id;
            }
            $current[] = $entry;
        }
        if (!empty($current) || empty($level)) {
            $sealed = $sealJson($current);
            $level[] = [$first ?? '', strlen($body), strlen($sealed)];
            $body .= $sealed;
        }
        $dataBytes = strlen($body);
        $pages = count($level);
        $levels = 0;
        while (count($level) > 1) {
            $levels++;
            $next = [];
            $current = [];
            $first = null;
            foreach ($level as [$id, $offset, $length]) {
                $entry = pack('V', strlen($id)) . $id . pack('V2', $offset, $length);
                // A directory page holds at least two entries, even above 4096 bytes
                if (count($current) >= 2 && !$fits($current, $entry)) {
                    $sealed = $sealPage($current);
                    $next[] = [$first, strlen($body), strlen($sealed)];
                    $body .= $sealed;
                    $current = [];
                }
                if (empty($current)) {
                    $first = $id;
                }
                $current[] = $entry;
            }
            $sealed = $sealPage($current);
            $next[] = [$first, strlen($body), strlen($sealed)];
            $body .= $sealed;
            $pages += count($next);
            $level = $next;
        }
        // The header starts with kind, v, field and the write token w, in this order; every write has a new
        // token (16 random hex digits), as the engine's
        // v: the version of the field (§6.5) unless the caller gives one (a file of another version)
        $header = ['kind' => $header['kind'], 'v' => $header['v'] ?? self::fieldIndexVersion($header['field']), 'field' => $header['field'],
            'w' => bin2hex(random_bytes(8))] + $header;
        $header['pg'] = ['root' => [$level[0][1], $level[0][2]], 'levels' => $levels, 'pages' => $pages, 'data' => $dataBytes];
        file_put_contents($path, self::sealHeaderLine(json_encode($header)) . "\n" . $body);
    }

    /** The bucket id of an indexable value (§6.5.1): its type letter, then its value */
    public static function bucketIdOf($value): string
    {
        if ($value === null) {
            return 'n';
        }
        if (is_bool($value)) {
            return $value ? 't' : 'f';
        }
        if (is_int($value)) {
            return 'i' . $value;
        }
        if (is_float($value)) {
            return 'd' . bin2hex(pack('E', $value + 0.0));
        }
        return 's' . $value;
    }

    /** The six probe rows of a bucket id in filters of $bits bits */
    public static function filterProbes(string $id, int $bits): array
    {
        $d = hash('xxh3', $id, true);
        $x = unpack('N', substr($d, 0, 4))[1];
        $y = unpack('N', substr($d, 4, 4))[1] | 1;
        $rows = [];
        for ($i = 0; $i < 6; $i++) {
            $rows[] = (($x + $i * $y) % 4294967296) % $bits;
        }
        return $rows;
    }

    /** The filter of a shard holding these values: $bits bits (bit r: byte ⌊r / 8⌋, value 1 << (r mod 8)) */
    public static function shardFilter(array $values, int $bits): string
    {
        return self::shardFilterOfIds(array_map([self::class, 'bucketIdOf'], $values), $bits);
    }

    /** The filter of a shard whose field index holds these bucket ids */
    public static function shardFilterOfIds(array $ids, int $bits): string
    {
        $filter = str_repeat("\0", intdiv($bits, 8));
        foreach ($ids as $id) {
            foreach (self::filterProbes((string)$id, $bits) as $r) {
                $filter[intdiv($r, 8)] = chr(ord($filter[intdiv($r, 8)]) | (1 << ($r % 8)));
            }
        }
        return $filter;
    }

    /** True when a filter may hold the value (its six probe bits are set) */
    public static function filterMayHold(string $filter, $value): bool
    {
        foreach (self::filterProbes(self::bucketIdOf($value), 8 * strlen($filter)) as $r) {
            if ((ord($filter[intdiv($r, 8)]) & (1 << ($r % 8))) === 0) {
                return false;
            }
        }
        return true;
    }

    /** Rows per page of a .gfx (§6.5.2): P = min(M, max(1, 4096 / (W / 8))) */
    public static function globalPageRows(int $bits, int $width): int
    {
        return min($bits, max(1, intdiv(4096, intdiv($width, 8))));
    }

    /** Where shard $shard's bit of row $row is in a .gfx file: [byte offset in the file, bit value] */
    public static function globalBitAt(string $path, array $header, int $row, int $shard): array
    {
        $rb = intdiv($header['width'], 8);
        $per = self::globalPageRows($header['bits'], $header['width']);
        $at = strpos((string)file_get_contents($path), "\n") + 1 + intdiv($row, $per) * ($per * $rb + 4) + ($row % $per) * $rb + intdiv($shard, 8);
        return [$at, 1 << ($shard % 8)];
    }

    /**
     * Decode a .gfx file: [header, filters] (shard id => its filter, $bits bits, for every shard of sh). Throws when
     * the file breaks §6.5.2: header members and their order, sizes, shard ids, body length, page crcs.
     */
    public static function readGlobalFieldFile(string $path): array
    {
        $raw = (string)file_get_contents($path);
        $newline = strpos($raw, "\n");
        if ($newline === false) {
            throw new \UnexpectedValueException("$path: no header line");
        }
        $header = self::openHeaderLine($path, substr($raw, 0, $newline));
        if (!is_array($header) || ($header['kind'] ?? null) !== 'gfx' || ($header['v'] ?? null) !== self::fieldIndexVersion((string)($header['field'] ?? ''))) {
            throw new \UnexpectedValueException("$path: not a global field index header (of its field's version, §6.5)");
        }
        if (array_slice(array_keys($header), 0, 4) !== ['kind', 'v', 'field', 'w'] || !is_string($header['w']) || !preg_match('/^[0-9a-f]{16}$/', $header['w'])) {
            throw new \UnexpectedValueException("$path: the header doesn't start with kind, v, field and a 16-hex-digit write token w");
        }
        $bits = $header['bits'] ?? null;
        $width = $header['width'] ?? null;
        foreach ([[$bits, 64], [$width, 8]] as [$size, $min]) {
            if (!is_int($size) || $size < $min || ($size & ($size - 1)) !== 0) {
                throw new \UnexpectedValueException("$path: bits (at least 64) and width (at least 8) are powers of two");
            }
        }
        if (!is_array($header['sh'] ?? null)) {
            throw new \UnexpectedValueException("$path: no shard entries");
        }
        foreach ($header['sh'] as $shard => $entry) {
            if (!is_int($shard) || $shard < 0 || $shard >= $width || !is_array($entry) || !isset($entry['s'], $entry['e'], $entry['h'])) {
                throw new \UnexpectedValueException("$path: shard entry $shard is not a shard below the width with s, e and h");
            }
        }
        $rb = intdiv($width, 8);
        $per = self::globalPageRows($bits, $width);
        $body = substr($raw, $newline + 1);
        if (strlen($body) !== intdiv($bits, $per) * ($per * $rb + 4)) {
            throw new \UnexpectedValueException("$path: the body is not bits / P pages of P rows of width / 8 bytes and a crc");
        }
        $rows = '';
        for ($p = 0; $p < intdiv($bits, $per); $p++) {
            $page = substr($body, $p * ($per * $rb + 4), $per * $rb);
            if (unpack('V', substr($body, $p * ($per * $rb + 4) + $per * $rb, 4))[1] !== (int)hexdec(hash('crc32b', $page))) {
                throw new \UnexpectedValueException("$path: page $p crc mismatch");
            }
            $rows .= $page;
        }
        $filters = [];
        foreach (array_keys($header['sh']) as $shard) {
            $filter = str_repeat("\0", intdiv($bits, 8));
            for ($r = 0; $r < $bits; $r++) {
                if (ord($rows[$r * $rb + intdiv($shard, 8)]) & (1 << ($shard % 8))) {
                    $filter[intdiv($r, 8)] = chr(ord($filter[intdiv($r, 8)]) | (1 << ($r % 8)));
                }
            }
            $filters[$shard] = $filter;
        }
        return [$header, $filters];
    }

    /**
     * Write a .gfx file as §6.5.2 describes it ($header: field, le, bits, width, sh; $filters: shard => its filter;
     * every other bit zero)
     */
    public static function writeGlobalFieldFile(string $path, array $header, array $filters): void
    {
        $bits = $header['bits'];
        $rb = intdiv($header['width'], 8);
        $rows = str_repeat("\0", $bits * $rb);
        foreach ($filters as $shard => $filter) {
            for ($r = 0; $r < $bits; $r++) {
                if (ord($filter[intdiv($r, 8)]) & (1 << ($r % 8))) {
                    $at = $r * $rb + intdiv($shard, 8);
                    $rows[$at] = chr(ord($rows[$at]) | (1 << ($shard % 8)));
                }
            }
        }
        $per = self::globalPageRows($bits, $header['width']);
        $body = '';
        for ($p = 0; $p < intdiv($bits, $per); $p++) {
            $page = substr($rows, $p * $per * $rb, $per * $rb);
            $body .= $page . pack('V', (int)hexdec(hash('crc32b', $page)));
        }
        $header = ['kind' => 'gfx', 'v' => $header['v'] ?? self::fieldIndexVersion($header['field']), 'field' => $header['field'],
            'w' => bin2hex(random_bytes(8))] + $header;
        $header['sh'] = (object)$header['sh']; // an object, also for shards 0 … n
        file_put_contents($path, self::sealHeaderLine(json_encode($header)) . "\n" . $body);
    }

    /**
     * The key index a data file implies (independent model): live key => [offset, length] of its last line
     */
    public static function keyIndexOfData(string $dataFile): array
    {
        $entries = [];
        $offset = 0;
        foreach (explode("\n", (string)file_get_contents($dataFile)) as $i => $line) {
            $record = json_decode($line, true);
            if (is_array($record) && count($record) === 1 && isset($record['__nonedb_deleted'])) {
                unset($entries[$record['__nonedb_deleted']]);
            } elseif (is_array($record) && isset($record['key'])) {
                $entries[$record['key']] = [$offset, strlen($line)];
            }
            $offset += strlen($line) + 1;
        }
        ksort($entries);
        return $entries;
    }

    /**
     * What the complete lines of bytes [0, $upTo) of a segment's data file say (§6.1, counted as §6.4 counts them):
     *   's'       the bytes of those lines (the end of the last complete one)
     *   'live'    key => [offset, length] of the last line of each live key (the length without its "\n")
     *   'records' key => the record of that line
     *   'n'       the next local key: the highest key of any line (record or tombstone) - $base + 1
     *   'd', 't'  garbage lines (a key's older lines, lines that hold nothing of the segment) and tombstone lines
     *   'clean'   false when a complete line is no record and no tombstone of the segment's key range: the salvage
     *             rule of §6.1 decides about such a line, and this model says nothing more about the file
     * @param int|null $limit The segment's keys are [$base, $limit); null: no upper bound (main)
     */
    public static function segmentOfData(string $dataFile, ?int $upTo = null, int $base = 0, ?int $limit = null): array
    {
        $bytes = (string)file_get_contents($dataFile);
        if ($upTo !== null) {
            $bytes = (string)substr($bytes, 0, $upTo);
        }
        $model = ['s' => 0, 'live' => [], 'records' => [], 'n' => 0, 'd' => 0, 't' => 0, 'clean' => true];
        $offset = 0;
        while (($end = strpos($bytes, "\n", $offset)) !== false) {
            $line = substr($bytes, $offset, $end - $offset);
            $record = json_decode($line, true);
            $key = null;
            $tombstone = false;
            if (is_array($record) && count($record) === 1 && is_int($record['__nonedb_deleted'] ?? null)) {
                $key = $record['__nonedb_deleted'];
                $tombstone = true;
            } elseif (is_array($record) && array_key_last($record) === 'key' && is_int($record['key'])) {
                $key = $record['key'];
            }
            if ($key === null || $key < $base || ($limit !== null && $key >= $limit)) {
                $model['clean'] = false;
                $model['d']++;
            } else {
                if (isset($model['live'][$key])) {
                    $model['d']++; // the key's older line
                }
                if ($tombstone) {
                    unset($model['live'][$key], $model['records'][$key]);
                    $model['t']++;
                } else {
                    $model['live'][$key] = [$offset, strlen($line)];
                    $model['records'][$key] = $record;
                }
                $model['n'] = max($model['n'], $key - $base + 1);
            }
            $offset = $end + 1;
            $model['s'] = $offset;
        }
        ksort($model['live']);
        ksort($model['records']);
        return $model;
    }

    /**
     * The value of a field in a record (docs/QUERY.md "Field paths"): the top-level field of that very name when
     * the record has one; else, for a name with dots and no empty segment, the path through the nested arrays (a
     * digit segment is the index of a list element). $has says whether it is there (null is a value).
     */
    public static function fieldValue(array $record, string $field, &$has)
    {
        $has = true;
        if (array_key_exists($field, $record)) {
            return $record[$field];
        }
        $segments = explode('.', $field);
        if (count($segments) > 1 && !in_array('', $segments, true)) {
            $value = $record;
            foreach ($segments as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    $has = false;
                    return null;
                }
                $value = $value[$segment];
            }
            return $value;
        }
        $has = false;
        return null;
    }

    /**
     * The field index a segment's records imply (§6.5.1): bucket id => its keys, ascending; a record where the
     * field is not found or is an array has no entry
     * @param array $records key => record (segmentOfData()['records'])
     * @return array<string, int[]>
     */
    public static function bucketsOf(array $records, string $field): array
    {
        $buckets = [];
        foreach ($records as $key => $record) {
            $value = self::fieldValue($record, $field, $has);
            if ($has && (is_scalar($value) || $value === null)) {
                $buckets[self::bucketIdOf($value)][] = (int)$key;
            }
        }
        foreach ($buckets as &$keys) {
            sort($keys);
        }
        unset($keys);
        ksort($buckets, SORT_STRING);
        return $buckets;
    }

    /** crc32b (8 hex digits) of the up to 256 bytes before $offset of a file (§6.4 `h`); null when they are not there */
    public static function crcBefore(string $file, int $offset): ?string
    {
        if ($offset < 0) {
            return null;
        }
        $start = max(0, $offset - 256);
        $bytes = $offset === 0 ? '' : (string)file_get_contents($file, false, null, $start, $offset - $start);
        return strlen($bytes) === $offset - $start ? hash('crc32b', $bytes) : null;
    }

    /**
     * The complete lines of bytes [$from, $to) of a data file, in file order (§6.1): [[key, record], ...], a
     * tombstone as [key, null]; a line that is neither is left out
     */
    public static function linesOfData(string $dataFile, int $from, int $to): array
    {
        $bytes = $to > $from ? (string)file_get_contents($dataFile, false, null, $from, $to - $from) : '';
        $rows = [];
        $offset = 0;
        while (($end = strpos($bytes, "\n", $offset)) !== false) {
            $record = json_decode(substr($bytes, $offset, $end - $offset), true);
            if (is_array($record) && count($record) === 1 && is_int($record['__nonedb_deleted'] ?? null)) {
                $rows[] = [$record['__nonedb_deleted'], null];
            } elseif (is_array($record) && is_int($record['key'] ?? null)) {
                $rows[] = [$record['key'], $record];
            }
            $offset = $end + 1;
        }
        return $rows;
    }

    /**
     * The part of an index file's name that stands for its field (§5.1): the field itself when it is 1 to 40 of
     * a-z, 0-9 and _, else its first 24 characters (lower case, every other character as _), "-" and 12 hex digits of
     * its SHA-256
     */
    public static function indexToken(string $field): string
    {
        return preg_match('/^[a-z0-9_]{1,40}$/', $field) === 1 ? $field
            : substr(strtolower((string)preg_replace('/[^A-Za-z0-9_]/', '_', $field)), 0, 24) . '-' . substr(hash('sha256', $field), 0, 12);
    }
    // ------------------------------------------------------------------ the transaction area of LOCK (§4.2.1)

    /** crc32 of a header or line as the area writes it: 8 lowercase hex digits */
    private static function areaCrc(string $text): string
    {
        return hash('crc32b', $text);
    }

    /** The open header of a transaction: bytes 128–255 of LOCK, space padded */
    /**
     * The id of a transaction over the databases of $locators (STORAGE_FORMAT.md §7.4): 16 hex digits of its own, then
     * the first 16 hex digits of the sha256 of "nonedb4/txn/" and the locators, sorted, separated by spaces
     */
    public static function transactionId(array $locators, string $own = '5f1c0a2be7d94c36'): string
    {
        sort($locators, SORT_STRING);
        return $own . substr(hash('sha256', 'nonedb4/txn/' . implode(' ', $locators)), 0, 16);
    }

    public static function transactionHeader(string $id, string $epoch, int $generation): string
    {
        $text = "T1 $id $epoch $generation";
        return str_pad($text . ' ' . self::areaCrc($text), 128);
    }

    /** A journal line of a data file: its size before the transaction's first append, the checksum before it, the counter */
    public static function transactionFileLine(string $id, string $segment, int $size, string $h, int $deleted): string
    {
        $text = substr($id, 0, 8) . " f $segment $size $h $deleted";
        return $text . ' ' . self::areaCrc($text) . "\n";
    }

    /** A journal line of a derived file (its path in the generation) */
    public static function transactionDerivedLine(string $id, string $path): string
    {
        $text = substr($id, 0, 8) . " d $path";
        return $text . ' ' . self::areaCrc($text) . "\n";
    }

    /**
     * The bytes of a lock file (a database's LOCK, STORE.LOCK) from $offset ($length of them, or to its end). Windows
     * locks are mandatory: a file this process holds locked can't be read through any other handle. There it is read
     * through the handle of the engine's lock registry that holds it, whose position is put back; anywhere else, and
     * when this process holds no lock of the file, the file is read as any other.
     */
    public static function lockFileBytes(string $path, int $offset = 0, ?int $length = null): string
    {
        $held = PHP_OS_FAMILY === 'Windows' ? self::heldLockHandle($path) : null;
        if ($held === null) {
            return (string)($length === null ? file_get_contents($path, false, null, $offset) : file_get_contents($path, false, null, $offset, $length));
        }
        $at = ftell($held);
        fseek($held, $offset);
        $bytes = $length === null ? (string)stream_get_contents($held) : ($length > 0 ? (string)fread($held, $length) : '');
        fseek($held, $at === false ? 0 : $at);
        return $bytes;
    }

    /** @return resource|null the handle by which this process holds the lock of $path (paths compared as Windows does) */
    private static function heldLockHandle(string $path)
    {
        $canonical = function (string $p): string {
            return strtolower(str_replace('\\', '/', realpath($p) ?: $p));
        };
        $want = $canonical($path);
        foreach (Testing::get('lockRegistry') as $lockPath => $entry) {
            if (is_resource($entry['fp'] ?? null) && $canonical((string)$lockPath) === $want) {
                return $entry['fp'];
            }
        }
        return null;
    }

    /**
     * What a LOCK file says: ['record' => the state record (bytes 0–127, without its padding), 'flags' => its flags,
     * 'epoch', 'header' => ['id', 'epoch', 'generation'] of an open transaction header or null, 'lines' => the
     * journal lines of that transaction (['f', segment, size, h, deleted] / ['d', path]) up to the first that is none]
     */
    public static function transactionArea(string $lockFile): array
    {
        $bytes = self::lockFileBytes($lockFile);
        $record = trim(substr($bytes, 0, 128), " \0");
        $tokens = explode(' ', $record);
        $state = (string)array_shift($tokens);
        $area = ['record' => $record, 'flags' => array_values(array_filter($tokens, 'strlen')),
            'epoch' => strpos($state, ':') === false ? null : substr($state, strpos($state, ':') + 1), 'header' => null, 'lines' => []];
        $header = (string)substr($bytes, 128, 128);
        if (preg_match('/^(T1 ([0-9a-f]{32}) ([0-9a-f]{8}) ([0-9]{1,9})) ([0-9a-f]{8}) *$/D', $header, $m) !== 1 || self::areaCrc($m[1]) !== $m[5]) {
            return $area;
        }
        $area['header'] = ['id' => $m[2], 'epoch' => $m[3], 'generation' => (int)$m[4]];
        $id8 = substr($m[2], 0, 8);
        foreach (explode("\n", (string)substr($bytes, 256), -1) as $line) {
            $at = strrpos($line, ' ');
            if ($at === false || self::areaCrc(substr($line, 0, $at)) !== substr($line, $at + 1)) {
                break;
            }
            $parts = explode(' ', substr($line, 0, $at));
            if (count($parts) === 6 && $parts[0] === $id8 && $parts[1] === 'f' && preg_match('/^(main|s[0-9]{1,9})$/D', $parts[2]) === 1
                && ctype_digit($parts[3]) && preg_match('/^[0-9a-f]{8}$/D', $parts[4]) === 1 && ctype_digit($parts[5])) {
                $area['lines'][] = ['f', $parts[2], (int)$parts[3], $parts[4], (int)$parts[5]];
            } elseif (count($parts) === 3 && $parts[0] === $id8 && $parts[1] === 'd'
                && preg_match('#^(segments/(main|s[0-9]{1,9})\.kix|indexes/(main|s[0-9]{1,9})\.[a-z0-9_-]{1,40}\.fx|indexes/[a-z0-9_-]{1,40}\.gfx'
                    . '|spatial/(main|s[0-9]{1,9})\.[a-z0-9_-]{1,40}\.rx|spatial/[a-z0-9_-]{1,40}\.grx)$#D', $parts[2]) === 1) {
                $area['lines'][] = ['d', $parts[2]];
            } else {
                break;
            }
        }
        return $area;
    }
}
